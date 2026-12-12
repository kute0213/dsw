<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\Database;
use App\Support\HttpError;
use App\Support\Schema;
use App\Support\Snowflake;

final class ImportService
{
    /**
     * 导入历史：清空当前账号的会话，替换为暂存数据。
     * 会话 ID、消息 ID、附件 ID 全部重新分配为雪花 ID，磁盘附件仍然是纯雪花文件名。
     *
     * @return array{sessions: array<int, array>, nextCursor: ?string, total: int} 新会话首页摘要
     */
    public static function commit(string $userId): array
    {
        set_time_limit(0);
        ignore_user_abort(true);
        $pdo = Database::pdo();

        // 同一账号的导入串行执行，避免两次导入互相覆盖暂存数据
        if (!self::lock($pdo, $userId)) {
            throw new HttpError('已有导入任务在进行，请稍后再试', 409);
        }
        try {
            return self::run($pdo, $userId);
        } finally {
            self::unlock($pdo, $userId);
        }
    }

    private static function run(\PDO $pdo, string $userId): array
    {
        $stmt = $pdo->prepare('SELECT id, data, created_ms FROM staging_sessions WHERE user_id = ? ORDER BY created_ms ASC');
        $stmt->execute([$userId]);
        $rows = $stmt->fetchAll();

        $limit = (int) SiteSettings::get('max_sessions_per_user', '0');
        if ($limit > 0 && count($rows) > $limit) {
            throw new HttpError('导入会话数量超过站点上限（' . $limit . '）', 422);
        }

        // 先校验暂存会话，确认数据可用后再动磁盘上的附件
        $parsed = [];
        $messageTotal = 0;
        foreach ($rows as $row) {
            $session = json_decode((string) $row['data'], true);
            if (!is_array($session) || !isset($session['messages']) || !is_array($session['messages'])) {
                throw new HttpError('导入暂存数据损坏，请重新导入', 422);
            }
            $parsed[] = ['session' => $session, 'created_ms' => (int) $row['created_ms']];
            $messageTotal += count($session['messages']);
        }

        $stmt = $pdo->prepare('SELECT id, name, size, is_image, mime_type, created_ms FROM staging_files WHERE user_id = ?');
        $stmt->execute([$userId]);
        $stagingFiles = $stmt->fetchAll();

        // 附件先领取雪花 ID：磁盘文件名与 files 表主键都换成它，原始文件名继续留在数据库
        $filePool = $stagingFiles === [] ? [] : Snowflake::instance()->nextBatch(count($stagingFiles));
        $fileMap = [];
        $files = [];
        foreach ($stagingFiles as $index => $file) {
            $oldId = (string) $file['id'];
            $newId = $filePool[$index];
            $fileMap[$oldId] = $newId;
            $files[] = [
                'id' => $newId,
                'old' => $oldId,
                'name' => (string) $file['name'],
                'size' => (int) $file['size'],
                'is_image' => (int) $file['is_image'],
                'mime_type' => (string) $file['mime_type'],
                'created_ms' => (int) $file['created_ms'],
            ];
        }

        $uploadDir = FileStore::attachmentDir($userId);
        if ($files !== [] && !is_dir($uploadDir) && !mkdir($uploadDir, 0775, true) && !is_dir($uploadDir)) {
            throw new HttpError('无法创建附件目录', 500);
        }
        foreach ($files as $file) {
            $source = FileStore::stagingPath($userId, $file['old']);
            if (!is_file($source)) {
                continue;
            }
            $target = $uploadDir . '/' . $file['id'];
            if (is_file($target)) {
                @unlink($target);
            }
            if (!rename($source, $target)) {
                throw new HttpError('导入附件移动失败', 500);
            }
        }

        // 会话与消息统一从同一个池取号：每个会话 1 个，消息按条数分配
        $pool = Snowflake::instance()->nextBatch(max(1, count($parsed) + $messageTotal));
        $cursor = 0;

        $prepared = [];
        foreach ($parsed as $item) {
            $session = $item['session'];
            $newSessionId = $pool[$cursor++];
            $root = $session['rootMessageId'] ?? null;
            $root = ($root !== null && $root !== '') ? (string) $root : null;
            $messages = self::remapMessages($session['messages'], $pool, $cursor, $root, $fileMap);

            $now = (int) floor(microtime(true) * 1000);
            $createdAt = (int) ($session['createdAt'] ?? $item['created_ms']);
            if ($createdAt < 946684800000 || $createdAt > $now + 86400000) {
                $createdAt = $item['created_ms'];
            }
            $updatedAt = (int) ($session['updatedAt'] ?? $createdAt);
            if ($updatedAt < $createdAt || $updatedAt > $now + 86400000) {
                $updatedAt = $createdAt;
            }
            $title = mb_substr((string) ($session['title'] ?? ''), 0, 200);
            [$inputTokens, $outputTokens] = self::usage($messages);

            $prepared[] = [
                'id' => $newSessionId,
                'title' => $title,
                'root' => $root,
                'messages' => $messages,
                'count' => count($messages),
                'input' => $inputTokens,
                'output' => $outputTokens,
                'created' => $createdAt,
                'updated' => $updatedAt,
            ];
        }

        $stmt = $pdo->prepare('SELECT id FROM files WHERE user_id = ?');
        $stmt->execute([$userId]);
        $oldFileIds = $stmt->fetchAll(\PDO::FETCH_COLUMN);

        // 建表放在事务外，避免 DDL 隐式提交导致导入写入不完整
        SessionStore::prepareArchive();

        Database::tx(function () use ($pdo, $userId, $prepared, $files): void {
            SessionStore::archiveAll($userId);
            $pdo->prepare(
                'DELETE mf FROM message_files mf JOIN sessions s ON s.id = mf.session_id WHERE s.user_id = ?'
            )->execute([$userId]);
            $pdo->prepare(
                'DELETE m FROM messages m JOIN sessions s ON s.id = m.session_id WHERE s.user_id = ?'
            )->execute([$userId]);
            $pdo->prepare('DELETE FROM session_files WHERE user_id = ?')->execute([$userId]);
            $pdo->prepare('DELETE FROM files WHERE user_id = ?')->execute([$userId]);
            $pdo->prepare('DELETE FROM sessions WHERE user_id = ?')->execute([$userId]);

            $insertSession = $pdo->prepare(
                'INSERT INTO sessions
                    (id, user_id, title, root_message_id, messages_count, input_tokens, output_tokens, created_ms, updated_ms)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($prepared as $row) {
                $insertSession->execute([
                    $row['id'],
                    $userId,
                    $row['title'],
                    $row['root'],
                    $row['count'],
                    $row['input'],
                    $row['output'],
                    $row['created'],
                    $row['updated'],
                ]);
                SessionStore::writeMessages($pdo, (string) $row['id'], $row['messages']);
                Schema::syncSessionFiles($pdo, $userId, (string) $row['id']);
            }

            $insertFile = $pdo->prepare(
                'INSERT INTO files (user_id, id, name, size, is_image, mime_type, server_id, image_size_checked, created_ms)
                 VALUES (?, ?, ?, ?, ?, ?, NULL, 0, ?)'
            );
            foreach ($files as $file) {
                $insertFile->execute([
                    $userId,
                    $file['id'],
                    $file['name'],
                    $file['size'],
                    $file['is_image'],
                    $file['mime_type'],
                    $file['created_ms'],
                ]);
            }

            $pdo->prepare('DELETE FROM staging_sessions WHERE user_id = ?')->execute([$userId]);
            $pdo->prepare('DELETE FROM staging_files WHERE user_id = ?')->execute([$userId]);
        });

        $newFileIds = array_fill_keys(array_map(static fn (array $f): string => $f['id'], $files), true);
        foreach ($oldFileIds as $oldId) {
            if (!isset($newFileIds[(string) $oldId])) {
                FileStore::removeFile($userId, (string) $oldId);
            }
        }
        FileStore::removeDir(FileStore::stagingDir($userId));

        return SessionStore::summaries($userId, 30) + ['total' => count($prepared)];
    }

    /**
     * 将归档中的消息 ID 按父节点优先顺序重编号为雪花，并顺带改写附件 ID。
     *
     * @param string[] $pool
     * @param array<string, string> $fileMap
     */
    private static function remapMessages(array $messages, array $pool, int &$cursor, ?string &$rootMessageId, array $fileMap): array
    {
        $byId = [];
        foreach ($messages as $index => $message) {
            if (!is_array($message)) {
                throw new HttpError('导入消息格式错误', 422);
            }
            $oldId = (string) ($message['id'] ?? '');
            if ($oldId === '') {
                throw new HttpError('导入消息缺少 ID', 422);
            }
            $byId[$oldId] = $index;
        }

        $state = [];
        $order = [];
        $visit = function (string $id) use (&$visit, &$byId, &$state, &$order, $messages): void {
            $current = $state[$id] ?? 0;
            if ($current === 2) {
                return;
            }
            if ($current === 1) {
                throw new HttpError('导入消息树存在循环', 422);
            }
            if (!isset($byId[$id])) {
                throw new HttpError('导入消息缺少父节点', 422);
            }
            $state[$id] = 1;
            $index = $byId[$id];
            $parent = (string) ($messages[$index]['parentId'] ?? '');
            if ($parent !== '') {
                $visit($parent);
            }
            $state[$id] = 2;
            $order[] = $index;
        };
        foreach (array_keys($byId) as $id) {
            $visit((string) $id);
        }

        $map = [];
        foreach ($order as $index) {
            $map[(string) $messages[$index]['id']] = $pool[$cursor++];
        }
        if ($rootMessageId !== null) {
            $rootMessageId = $map[$rootMessageId] ?? null;
        }
        foreach ($order as $index) {
            $message = &$messages[$index];
            $message['id'] = $map[(string) $message['id']];
            if (isset($message['parentId']) && $message['parentId'] !== null && $message['parentId'] !== '') {
                $message['parentId'] = $map[(string) $message['parentId']];
            } else {
                unset($message['parentId']);
            }
            if (isset($message['selectedChildId']) && $message['selectedChildId'] !== null && $message['selectedChildId'] !== '') {
                $message['selectedChildId'] = $map[(string) $message['selectedChildId']] ?? null;
            } else {
                unset($message['selectedChildId']);
            }
            if (($message['role'] ?? '') === 'user' && isset($message['files']) && is_array($message['files'])) {
                foreach ($message['files'] as $position => $file) {
                    if (!is_array($file)) {
                        continue;
                    }
                    $oldFileId = (string) ($file['id'] ?? '');
                    $messages[$index]['files'][$position]['id'] = $fileMap[$oldFileId] ?? $oldFileId;
                }
            }
            unset($message);
        }

        return $messages;
    }

    private static function usage(array $messages): array
    {
        $input = 0;
        $output = 0;
        foreach ($messages as $message) {
            if (is_array($message) && ($message['role'] ?? '') === 'assistant' && isset($message['usage']) && is_array($message['usage'])) {
                $usage = $message['usage'];
                $input += (int) ($usage['input_tokens'] ?? 0)
                    + (int) ($usage['cache_creation_input_tokens'] ?? 0)
                    + (int) ($usage['cache_read_input_tokens'] ?? 0);
                $output += (int) ($usage['output_tokens'] ?? 0);
            }
        }
        return [$input, $output];
    }

    /** 账号级导入锁：在同一个数据库连接上申请，结束时释放 */
    private static function lock(\PDO $pdo, string $userId): bool
    {
        $name = 'dsw:import:' . $userId;
        $stmt = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $stmt->execute([$name]);
        return (int) $stmt->fetchColumn() === 1;
    }

    private static function unlock(\PDO $pdo, string $userId): void
    {
        try {
            $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $stmt->execute(['dsw:import:' . $userId]);
        } catch (\Throwable) {
            // 连接断开时锁会自动释放
        }
    }
}
