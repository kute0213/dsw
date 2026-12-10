<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\Database;
use App\Support\HttpError;

/**
 * APP 安装包：文件保存在 uploads/apps/，数据库只记录展示信息与文件名。
 * 管理后台可自定义文件名，扩展名始终沿用上传文件本身。
 */
final class AppDownloadService
{
    private const PLATFORMS = ['android', 'ios', 'windows', 'macos', 'linux', 'other'];
    private const EXTENSIONS = [
        'apk', 'aab', 'ipa', 'exe', 'msi', 'dmg', 'pkg',
        'zip', '7z', 'rar', 'tar', 'gz', 'deb', 'rpm', 'appimage',
    ];

    public static function dir(): string
    {
        return APP_ROOT . '/uploads/apps';
    }

    private static function ensureDir(): string
    {
        $dir = self::dir();
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new HttpError('无法创建安装包目录', 500);
        }
        return $dir;
    }

    /** 后台列表：全部安装包，最新在前。 */
    public static function all(): array
    {
        $rows = Database::pdo()->query(
            'SELECT id, name, version, platform, file_name, original_name, size, notes_zh, notes_en, downloads, created_ms
             FROM app_downloads ORDER BY created_ms DESC, id DESC'
        )->fetchAll();
        return array_map(static fn (array $row): array => self::format($row), $rows);
    }

    /** 前台列表：只返回公开字段，中英文说明都带上，由前端按当前语言选择。 */
    public static function publicAll(): array
    {
        return array_map(static fn (array $item): array => [
            'id' => $item['id'],
            'name' => $item['name'],
            'version' => $item['version'],
            'platform' => $item['platform'],
            'fileName' => $item['fileName'],
            'size' => $item['size'],
            'notes' => $item['notes'],
            'notesEn' => $item['notesEn'],
            'createdAt' => $item['createdAt'],
        ], self::all());
    }

    public static function find(string $id): ?array
    {
        if (!preg_match('/^[0-9]{1,20}$/', $id)) {
            return null;
        }
        $stmt = Database::pdo()->prepare(
            'SELECT id, name, version, platform, file_name, original_name, size, notes_zh, notes_en, downloads, created_ms
             FROM app_downloads WHERE id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row === false ? null : self::format($row);
    }

    /** 安装包真实路径：只允许 uploads/apps 下的文件。 */
    public static function path(array $item): string
    {
        $file = (string) ($item['fileName'] ?? '');
        if ($file === '' || basename($file) !== $file) {
            throw new HttpError('安装包不存在', 404);
        }
        $path = self::dir() . '/' . $file;
        $real = realpath($path);
        $root = realpath(self::dir());
        if ($real === false || $root === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            throw new HttpError('安装包不存在', 404);
        }
        return $real;
    }

    /** 上传并创建安装包记录。 */
    public static function create(array $input, ?array $file): void
    {
        $name = mb_substr(trim((string) ($input['name'] ?? '')), 0, 128);
        if ($name === '') {
            throw new HttpError('请填写软件名称', 422);
        }

        $file = is_array($file) ? $file : null;
        if ($file === null || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new HttpError(self::uploadError((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE)), 422);
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            throw new HttpError('安装包上传失败，请重试', 422);
        }

        $original = (string) ($file['name'] ?? '');
        $ext = strtolower((string) pathinfo($original, PATHINFO_EXTENSION));
        if ($ext === '' || !in_array($ext, self::EXTENSIONS, true)) {
            throw new HttpError('不支持的安装包格式', 422);
        }

        $version = mb_substr(trim((string) ($input['version'] ?? '')), 0, 64);
        $platform = (string) ($input['platform'] ?? 'other');
        if (!in_array($platform, self::PLATFORMS, true)) {
            $platform = 'other';
        }
        $notesZh = mb_substr(trim((string) ($input['notes_zh'] ?? '')), 0, 500);
        $notesEn = mb_substr(trim((string) ($input['notes_en'] ?? '')), 0, 500);

        // 手动文件名只保留主体，后缀始终使用上传文件的真实扩展名
        $base = trim((string) ($input['file_name'] ?? ''));
        // 只有用户显式写了安装包后缀时才去掉；版本号里的点（如 1.0.0）要保留
        $inputExt = strtolower((string) pathinfo($base, PATHINFO_EXTENSION));
        if ($inputExt !== '' && in_array($inputExt, self::EXTENSIONS, true)) {
            $base = (string) pathinfo($base, PATHINFO_FILENAME);
        }
        $base = trim((string) preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/u', '-', $base), " .-");
        if ($base === '') {
            $base = (string) pathinfo($original, PATHINFO_FILENAME);
            $base = trim((string) preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/u', '-', $base), " .-");
        }
        if ($base === '') {
            $base = 'app';
        }
        $fileName = self::uniqueName(self::ensureDir(), $base, $ext);

        $target = self::dir() . '/' . $fileName;
        if (!move_uploaded_file($tmp, $target)) {
            throw new HttpError('保存安装包失败', 500);
        }

        $now = (int) floor(microtime(true) * 1000);
        try {
            $stmt = Database::pdo()->prepare(
                'INSERT INTO app_downloads
                    (name, version, platform, file_name, original_name, size, notes_zh, notes_en, downloads, created_ms, updated_ms)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?)'
            );
            $stmt->execute([
                $name,
                $version,
                $platform,
                $fileName,
                mb_substr($original, 0, 255),
                (int) ($file['size'] ?? filesize($target)),
                $notesZh,
                $notesEn,
                $now,
                $now,
            ]);
        } catch (\Throwable $error) {
            @unlink($target);
            throw $error;
        }
    }

    public static function delete(string $id): void
    {
        $item = self::find($id);
        if ($item === null) {
            throw new HttpError('安装包不存在', 404);
        }
        try {
            @unlink(self::path($item));
        } catch (HttpError) {
            // 文件已被手动删除时仍允许清理记录
        }
        $stmt = Database::pdo()->prepare('DELETE FROM app_downloads WHERE id = ?');
        $stmt->execute([$id]);
    }

    public static function recordDownload(string $id): void
    {
        try {
            $stmt = Database::pdo()->prepare('UPDATE app_downloads SET downloads = downloads + 1 WHERE id = ?');
            $stmt->execute([$id]);
        } catch (\Throwable) {
            // 统计失败不影响下载
        }
    }

    private static function uniqueName(string $dir, string $base, string $ext): string
    {
        $name = $base . '.' . $ext;
        $index = 2;
        while (is_file($dir . '/' . $name)) {
            $name = $base . '-' . $index . '.' . $ext;
            $index++;
        }
        return $name;
    }

    private static function format(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'name' => (string) $row['name'],
            'version' => (string) $row['version'],
            'platform' => (string) $row['platform'],
            'fileName' => (string) $row['file_name'],
            'originalName' => (string) $row['original_name'],
            'size' => (int) $row['size'],
            'notes' => (string) $row['notes_zh'],
            'notesEn' => (string) $row['notes_en'],
            'downloads' => (int) $row['downloads'],
            'createdAt' => (int) $row['created_ms'],
        ];
    }

    private static function uploadError(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => '安装包超过服务器允许的上传大小',
            UPLOAD_ERR_PARTIAL => '安装包只上传了一部分，请重试',
            UPLOAD_ERR_NO_FILE => '请选择安装包文件',
            UPLOAD_ERR_NO_TMP_DIR => '服务器缺少临时目录',
            UPLOAD_ERR_CANT_WRITE => '服务器无法写入安装包',
            UPLOAD_ERR_EXTENSION => '上传被服务器扩展拦截',
            default => '安装包上传失败，请重试',
        };
    }
}
