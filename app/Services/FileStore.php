<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\Database;
use App\Support\HttpError;

/**
 * 附件存储。
 *
 * 磁盘上的物理文件名就是雪花 ID，不带任何扩展名：
 * uploads/attachments/{userId}/{fileId}
 * uploads/staging/{userId}/{fileId}
 * 原始文件名、大小、MIME 都存在 files / staging_files 表里，下载时按记录还原。
 * 写入先落到同名目录下的随机临时文件，写完再 rename，避免并发上传互相覆盖。
 */
final class FileStore
{
    public static function attachmentDir(string $userId): string
    {
        return APP_ROOT . '/uploads/attachments/' . $userId;
    }

    public static function stagingDir(string $userId): string
    {
        return APP_ROOT . '/uploads/staging/' . $userId;
    }

    public static function path(string $userId, string $fileId): string
    {
        return self::attachmentDir($userId) . '/' . $fileId;
    }

    public static function stagingPath(string $userId, string $fileId): string
    {
        return self::stagingDir($userId) . '/' . $fileId;
    }

    /** 文件 ID 只接受纯数字雪花 ID，杜绝路径穿越与带后缀的历史命名 */
    public static function assertId(string $fileId): void
    {
        if (preg_match('/^[0-9]{1,20}$/', $fileId) !== 1) {
            throw new HttpError('附件 ID 非法', 400);
        }
    }

    /**
     * 导入暂存允许归档里的历史 ID（UUID 等），提交时会统一改成雪花 ID；
     * 仍然禁止路径穿越，暂存文件不会对外提供下载。
     */
    public static function assertStagingId(string $fileId): void
    {
        if (preg_match('/^[A-Za-z0-9._-]{1,64}$/', $fileId) !== 1 || str_contains($fileId, '..')) {
            throw new HttpError('附件 ID 非法', 400);
        }
    }

    public static function maxBytes(): int
    {
        return max(1, (int) SiteSettings::get('max_upload_mb', '64')) * 1024 * 1024;
    }

    /** 从请求体写入用户附件目录，返回元数据。 */
    public static function putFromRequest(string $userId, string $fileId, string $name, string $mime, bool $isImage): array
    {
        self::assertId($fileId);
        $size = self::writeStream(self::attachmentDir($userId), $fileId, '无法创建附件目录');

        $now = (int) floor(microtime(true) * 1000);
        $stmt = Database::pdo()->prepare(
            'INSERT INTO files (user_id, id, name, size, is_image, mime_type, server_id, image_size_checked, created_ms)
             VALUES (?, ?, ?, ?, ?, ?, NULL, 0, ?)
             ON DUPLICATE KEY UPDATE name = VALUES(name), size = VALUES(size), is_image = VALUES(is_image), mime_type = VALUES(mime_type)'
        );
        $stmt->execute([$userId, $fileId, $name, $size, $isImage ? 1 : 0, $mime, $now]);

        return [
            'id' => $fileId,
            'name' => $name,
            'size' => $size,
            'isImage' => $isImage,
            'mimeType' => $mime,
        ];
    }

    public static function putStagingFromRequest(string $userId, string $fileId, string $name, string $mime, bool $isImage): array
    {
        self::assertStagingId($fileId);
        $size = self::writeStream(self::stagingDir($userId), $fileId, '无法创建暂存目录');

        $stmt = Database::pdo()->prepare(
            'INSERT INTO staging_files (user_id, id, name, size, is_image, mime_type, created_ms)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE name = VALUES(name), size = VALUES(size), is_image = VALUES(is_image), mime_type = VALUES(mime_type)'
        );
        $stmt->execute([$userId, $fileId, $name, $size, $isImage ? 1 : 0, $mime, (int) floor(microtime(true) * 1000)]);

        return ['id' => $fileId, 'name' => $name, 'size' => $size, 'mimeType' => $mime, 'isImage' => $isImage];
    }

    /**
     * 把请求体落盘到 $dir/$fileId，返回字节数。
     * 临时文件名随机，同一 ID 的并发上传各自写各自的临时文件，写完再原子 rename。
     */
    private static function writeStream(string $dir, string $fileId, string $dirError): int
    {
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new HttpError($dirError, 500);
        }
        $target = $dir . '/' . $fileId;
        $tmp = $target . '.' . bin2hex(random_bytes(8)) . '.part';
        $in = fopen('php://input', 'rb');
        $out = fopen($tmp, 'wb');
        if ($in === false || $out === false) {
            if (is_resource($out)) {
                fclose($out);
            }
            @unlink($tmp);
            throw new HttpError('无法写入附件', 500);
        }
        $size = 0;
        $limit = self::maxBytes();
        $failed = null;
        try {
            while (!feof($in)) {
                $chunk = fread($in, 65536);
                if ($chunk === false) {
                    break;
                }
                $size += strlen($chunk);
                if ($size > $limit) {
                    $failed = new HttpError('文件超过大小限制', 413);
                    break;
                }
                if (fwrite($out, $chunk) === false) {
                    $failed = new HttpError('保存附件失败', 500);
                    break;
                }
            }
        } finally {
            fclose($in);
            fclose($out);
        }
        if ($failed !== null) {
            @unlink($tmp);
            throw $failed;
        }
        if ($size === 0) {
            @unlink($tmp);
            throw new HttpError('文件内容为空', 400);
        }
        if (!rename($tmp, $target)) {
            @unlink($tmp);
            throw new HttpError('保存附件失败', 500);
        }
        return $size;
    }

    public static function load(string $userId, string $fileId): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM files WHERE user_id = ? AND id = ?');
        $stmt->execute([$userId, $fileId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public static function clearStaging(string $userId): void
    {
        $stmt = Database::pdo()->prepare('DELETE FROM staging_sessions WHERE user_id = ?');
        $stmt->execute([$userId]);
        $stmt = Database::pdo()->prepare('DELETE FROM staging_files WHERE user_id = ?');
        $stmt->execute([$userId]);
        self::removeDir(self::stagingDir($userId));
    }

    public static function removeFile(string $userId, string $fileId): void
    {
        @unlink(self::path($userId, $fileId));
        self::pruneDir(self::attachmentDir($userId));
    }

    /** 会话删除后附件目录可能变空，顺手移除，避免留下空壳目录 */
    public static function pruneDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $entries = scandir($dir);
        if ($entries !== false && count($entries) === 2) {
            @rmdir($dir);
        }
    }

    public static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                self::removeDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
