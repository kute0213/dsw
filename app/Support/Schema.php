<?php
declare(strict_types=1);

namespace App\Support;

use App\Services\FileStore;
use PDO;

/**
 * 轻量级结构自愈：老版本安装升级代码后，补齐新增表与新增列。
 *
 * 所有语句都是幂等的，并且只在版本标记变化后的首次数据库连接时执行；
 * 访问 install.php 会强制再跑一遍，因此升级只需要打开安装入口。
 * 禁止在事务中调用（MySQL 的 DDL 会隐式提交事务）。
 */
final class Schema
{
    /** 结构版本：新增表或列时递增，触发已安装站点自愈。 */
    private const VERSION = '2026-12-12.1';

    /** 旧文件 ID → 雪花 ID 的映射，供中断后重试使用；迁移完成后删除 */
    private const ID_MAP_FILE = '/uploads/config/legacy-file-ids.json';

    private const DOWNLOAD_EXTENSIONS = [
        'apk', 'aab', 'ipa', 'exe', 'msi', 'dmg', 'pkg',
        'zip', '7z', 'rar', 'tar', 'gz', 'tgz',
        'deb', 'rpm', 'appimage', 'img', 'iso',
    ];

    private const DEFAULT_PLATFORMS = [
        ['android', 'Android', 'Android', 10],
        ['ios', 'iOS', 'iOS', 20],
        ['windows', 'Windows', 'Windows', 30],
        ['macos', 'macOS', 'macOS', 40],
        ['linux', 'Linux', 'Linux', 50],
        ['other', '其他', 'Other', 60],
    ];

    private static bool $done = false;

    public static function version(): string
    {
        return self::VERSION;
    }

    /**
     * @param bool $force 忽略版本标记强制执行（install.php 升级入口使用）
     */
    public static function ensure(PDO $pdo, bool $force = false): bool
    {
        if ($force) {
            self::$done = false;
        }
        if (self::$done) {
            return true;
        }
        self::$done = true;

        $marker = APP_ROOT . '/uploads/config/schema.version';
        if (!$force && is_file($marker) && trim((string) @file_get_contents($marker)) === self::VERSION) {
            return true;
        }

        // 迁移可能遍历所有历史会话，临时取消执行时间限制（install.php 与首次连接都会走这里）
        @set_time_limit(0);

        // 多个并发请求同时发现旧版本时，用命名锁串行迁移，避免两套迁移交错写库
        $lockName = 'dsw:schema:' . self::VERSION;
        $acquired = false;
        try {
            $lock = $pdo->prepare('SELECT GET_LOCK(?, 60)');
            $lock->execute([$lockName]);
            $acquired = (int) $lock->fetchColumn() === 1;
        } catch (\Throwable) {
            // 无 GET_LOCK 权限时退化为「谁先跑到算谁的」，仍然靠幂等语句兜底
        }
        if ($acquired && !$force && is_file($marker)
            && trim((string) @file_get_contents($marker)) === self::VERSION) {
            // 等锁期间别的请求已经完成迁移
            self::releaseLock($pdo, $lockName);
            return true;
        }

        try {
            $ok = self::createTables($pdo);
            $ok = self::seedDownloadPlatforms($pdo) && $ok;
            // 先补齐新增列（如 download_name），旧数据迁移才能直接写入完整字段
            $ok = self::addColumns($pdo) && $ok;
            $ok = self::migrateAppDownloads($pdo) && $ok;
            $ok = self::backfillDownloadNames($pdo) && $ok;
            $ok = self::normalizeDownloadFiles($pdo) && $ok;
            // 附件物理名统一为雪花 ID，会话 JSON 迁移时才能顺带改写附件引用
            $ok = self::migrateLegacyFileIds($pdo) && $ok;
            $ok = self::migrateSessionMessages($pdo) && $ok;
            $ok = self::ensureCharset($pdo) && $ok;
        } finally {
            self::releaseLock($pdo, $lockName);
        }

        if ($ok) {
            $dir = dirname($marker);
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            @file_put_contents($marker, self::VERSION);
        } else {
            Log::write('schema', '结构自愈未完全成功，请检查数据库账号是否具备 CREATE / ALTER 权限');
        }
        return $ok;
    }

    private static function releaseLock(PDO $pdo, string $name): void
    {
        try {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
        } catch (\Throwable) {
            // 连接结束时命名锁会自动释放
        }
    }

    /** 按 schema.sql 建表；逐条执行，单条失败不影响其他表。 */
    private static function createTables(PDO $pdo): bool
    {
        $file = APP_ROOT . '/app/Install/schema.sql';
        $sql = @file_get_contents($file);
        if ($sql === false) {
            return true;
        }

        $ok = true;
        foreach (preg_split('/;\s*(?:\r?\n|$)/', $sql) ?: [] as $statement) {
            $statement = trim($statement);
            if ($statement === '') {
                continue;
            }
            // 已存在的表不再执行 CREATE，避免无 CREATE 权限的库被误判为升级失败
            $probe = preg_replace('/^\s*(?:--[^\n]*\n\s*)+/', '', $statement) ?? $statement;
            if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i', $probe, $m)) {
                if (self::tableExists($pdo, $m[1])) {
                    continue;
                }
            }
            try {
                $pdo->exec($statement);
            } catch (\Throwable) {
                $ok = false;
            }
        }
        return $ok;
    }

    private static function tableExists(PDO $pdo, string $table): bool
    {
        try {
            $stmt = $pdo->prepare(
                'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1'
            );
            $stmt->execute([$table]);
            return $stmt->fetchColumn() !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function columnExists(PDO $pdo, string $table, string $column): bool
    {
        try {
            $stmt = $pdo->prepare(
                'SELECT 1 FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1'
            );
            $stmt->execute([$table, $column]);
            return $stmt->fetchColumn() !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    /** 首次创建下载分类表时预置常用平台，管理员可在后台增删改。 */
    private static function seedDownloadPlatforms(PDO $pdo): bool
    {
        if (!self::tableExists($pdo, 'download_platforms')) {
            return false;
        }
        try {
            if ((int) $pdo->query('SELECT COUNT(*) FROM download_platforms')->fetchColumn() > 0) {
                return true;
            }
            $now = (int) floor(microtime(true) * 1000);
            $insert = $pdo->prepare(
                'INSERT INTO download_platforms (id, code, name_zh, name_en, sort, created_ms, updated_ms)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            foreach (self::DEFAULT_PLATFORMS as [$code, $nameZh, $nameEn, $sort]) {
                $insert->execute([Snowflake::instance()->nextId(), $code, $nameZh, $nameEn, $sort, $now, $now]);
            }
            return true;
        } catch (\Throwable $error) {
            Log::write('schema', '预置下载分类失败：' . $error->getMessage());
            return false;
        }
    }

    /**
     * 把旧版 app_downloads 记录迁移到「平台分类 + 版本」结构。
     * 安装包同步改名为纯雪花 ID（不带后缀）；旧表保留不删除，便于回滚。
     */
    private static function migrateAppDownloads(PDO $pdo): bool
    {
        if (!self::tableExists($pdo, 'app_downloads')) {
            return true;
        }
        if (!self::tableExists($pdo, 'download_versions') || !self::tableExists($pdo, 'download_platforms')) {
            return false;
        }

        try {
            $legacy = $pdo->query('SELECT * FROM app_downloads ORDER BY id ASC')->fetchAll();
        } catch (\Throwable) {
            return false;
        }
        if ($legacy === []) {
            return true;
        }

        $platforms = [];
        foreach ($pdo->query('SELECT id, code FROM download_platforms') as $row) {
            $platforms[strtolower((string) $row['code'])] = (string) $row['id'];
        }
        $fallback = $platforms['other'] ?? reset($platforms);
        if ($fallback === false || $fallback === '') {
            return false;
        }

        $exists = $pdo->prepare('SELECT 1 FROM download_versions WHERE legacy_id = ? LIMIT 1');
        $insert = $pdo->prepare(
            'INSERT INTO download_versions
                (id, legacy_id, platform_id, name_zh, name_en, edition_zh, edition_en, version,
                 file_name, download_name, original_name, size, notes_zh, notes_en, downloads, sort, created_ms, updated_ms)
             VALUES (?, ?, ?, ?, \'\', \'标准版\', \'Standard Edition\', ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?)'
        );

        $dir = APP_ROOT . '/uploads/apps';
        $ok = true;
        foreach ($legacy as $row) {
            $legacyId = (string) $row['id'];
            $exists->execute([$legacyId]);
            if ($exists->fetchColumn() !== false) {
                continue;
            }

            $oldName = basename((string) $row['file_name']);
            $oldPath = $dir . '/' . $oldName;
            if ($oldName === '' || !is_file($oldPath)) {
                Log::write('schema', '跳过旧下载记录 ' . $legacyId . '：安装包文件不存在');
                continue;
            }

            $ext = strtolower((string) pathinfo($oldName, PATHINFO_EXTENSION));
            if ($ext === '') {
                $ext = strtolower((string) pathinfo((string) $row['original_name'], PATHINFO_EXTENSION));
            }
            if ($ext === '' || !in_array($ext, self::DOWNLOAD_EXTENSIONS, true)) {
                Log::write('schema', '跳过旧下载记录 ' . $legacyId . '：无法识别安装包后缀');
                continue;
            }

            $newId = Snowflake::instance()->nextId();
            // 磁盘文件名只保留雪花 ID，扩展名由原始文件名记录
            $newName = (string) $newId;
            $newPath = $dir . '/' . $newName;
            if (!@rename($oldPath, $newPath)) {
                Log::write('schema', '迁移旧安装包失败：' . $oldName);
                $ok = false;
                continue;
            }

            $createdMs = (int) ($row['created_ms'] ?? 0) ?: (int) floor(microtime(true) * 1000);
            $updatedMs = (int) ($row['updated_ms'] ?? 0) ?: $createdMs;
            $platformId = $platforms[strtolower((string) ($row['platform'] ?? 'other'))] ?? $fallback;
            try {
                $insert->execute([
                    $newId,
                    $legacyId,
                    $platformId,
                    (string) $row['name'],
                    (string) $row['version'],
                    $newName,
                    (string) $row['original_name'],
                    (string) $row['original_name'],
                    (int) ($row['size'] ?? 0) ?: (int) filesize($newPath),
                    (string) $row['notes_zh'],
                    (string) $row['notes_en'],
                    (int) $row['downloads'],
                    $createdMs,
                    $updatedMs,
                ]);
            } catch (\Throwable $error) {
                @rename($newPath, $oldPath);
                Log::write('schema', '迁移旧下载记录失败：' . $error->getMessage());
                $ok = false;
            }
        }
        return $ok;
    }

    /**
     * 老版本升级后为下载记录补一个可编辑的下载文件名；
     * 没有原始文件名的记录由 DownloadService 在读取时兜底。
     */
    private static function backfillDownloadNames(PDO $pdo): bool
    {
        if (!self::tableExists($pdo, 'download_versions')) {
            return true;
        }
        try {
            $pdo->exec(
                "UPDATE download_versions
                 SET download_name = LEFT(original_name, 160)
                 WHERE download_name = '' AND original_name <> ''"
            );
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 把旧版「雪花 ID + 后缀」的安装包改名为纯雪花 ID（不带后缀），
     * 并同步 download_versions.file_name，保证磁盘物理文件名始终一致。
     */
    private static function normalizeDownloadFiles(PDO $pdo): bool
    {
        if (!self::tableExists($pdo, 'download_versions')) {
            return true;
        }
        $dir = APP_ROOT . '/uploads/apps';
        try {
            $rows = $pdo->query('SELECT id, file_name FROM download_versions')->fetchAll();
        } catch (\Throwable) {
            return false;
        }
        $update = $pdo->prepare('UPDATE download_versions SET file_name = ? WHERE id = ?');
        $ok = true;
        foreach ($rows as $row) {
            $id = (string) $row['id'];
            $name = (string) $row['file_name'];
            if ($name === '' || $name === $id) {
                continue;
            }
            if (preg_match('/^[0-9]+(?:\.[A-Za-z0-9]+)?$/', $name) !== 1) {
                continue;
            }
            $old = $dir . '/' . $name;
            $new = $dir . '/' . $id;
            if (is_file($old)) {
                if (is_file($new)) {
                    // 目标文件已存在时删除旧副本，避免重复占用空间
                    @unlink($old);
                } elseif (!@rename($old, $new)) {
                    Log::write('schema', '安装包改名失败：' . $name);
                    $ok = false;
                    continue;
                }
            }
            try {
                $update->execute([$id, $id]);
            } catch (\Throwable) {
                $ok = false;
            }
        }
        return $ok;
    }

    /**
     * 旧附件使用 UUID 之类的非数字 ID，物理文件名同样如此。
     * 这里统一改名为雪花 ID（磁盘仍不带后缀），并同步 files / session_files / staging_files，
     * 映射写入 legacy-file-ids.json，供紧随其后的会话消息迁移改写引用，迁移完成后删除。
     */
    private static function migrateLegacyFileIds(PDO $pdo): bool
    {
        $map = self::loadIdMap();
        $ok = true;
        $sources = [
            ['files', 'attachments'],
            ['staging_files', 'staging'],
        ];
        foreach ($sources as [$table, $kind]) {
            if (!self::tableExists($pdo, $table)) {
                continue;
            }
            try {
                $rows = $pdo->query(
                    "SELECT user_id, id FROM `$table` WHERE id NOT REGEXP '^[0-9]{1,20}$'"
                )->fetchAll();
            } catch (\Throwable) {
                $ok = false;
                continue;
            }
            foreach ($rows as $row) {
                $userId = (string) $row['user_id'];
                $old = (string) $row['id'];
                $key = $userId . ':' . $old;
                $new = $map[$key] ?? '';
                if ($new === '') {
                    $new = Snowflake::instance()->nextId();
                    $map[$key] = $new;
                    self::saveIdMap($map);
                }
                $dir = $kind === 'staging' ? FileStore::stagingDir($userId) : FileStore::attachmentDir($userId);
                $from = $dir . '/' . $old;
                $to = $dir . '/' . $new;
                if (is_file($from) && !is_file($to) && !@rename($from, $to)) {
                    Log::write('schema', '附件改名失败：' . $old);
                    $ok = false;
                    continue;
                }
                try {
                    $pdo->prepare('UPDATE `' . $table . '` SET id = ? WHERE user_id = ? AND id = ?')
                        ->execute([$new, $userId, $old]);
                } catch (\Throwable $error) {
                    Log::write('schema', '附件 ID 更新失败：' . $error->getMessage());
                    $ok = false;
                }
            }
        }

        if (self::tableExists($pdo, 'session_files')) {
            try {
                $rows = $pdo->query(
                    "SELECT DISTINCT user_id, file_id FROM session_files WHERE file_id NOT REGEXP '^[0-9]{1,20}$'"
                )->fetchAll();
                $update = $pdo->prepare('UPDATE session_files SET file_id = ? WHERE user_id = ? AND file_id = ?');
                foreach ($rows as $row) {
                    $new = $map[(string) $row['user_id'] . ':' . (string) $row['file_id']] ?? '';
                    if ($new !== '') {
                        $update->execute([$new, (string) $row['user_id'], (string) $row['file_id']]);
                    }
                }
            } catch (\Throwable) {
                $ok = false;
            }
        }
        return $ok;
    }

    /** @return array<string, string> */
    private static function loadIdMap(): array
    {
        $file = APP_ROOT . self::ID_MAP_FILE;
        if (!is_file($file)) {
            return [];
        }
        $data = json_decode((string) @file_get_contents($file), true);
        return is_array($data) ? $data : [];
    }

    /** @param array<string, string> $map */
    private static function saveIdMap(array $map): void
    {
        $file = APP_ROOT . self::ID_MAP_FILE;
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($file, json_encode($map, JSON_UNESCAPED_UNICODE));
    }

    private static function dropIdMap(): void
    {
        $file = APP_ROOT . self::ID_MAP_FILE;
        if (is_file($file)) {
            @unlink($file);
        }
    }

    /**
     * 会话消息从 sessions.data 的 JSON 迁到 messages / message_files 行存储：
     * - 旧 UUID 消息 ID 重新分配为雪花 ID（含 parentId / selectedChildId / rootMessageId）；
     * - 每条消息分配会话内递增 seq，作为排序与分页依据；
     * - 附件引用按 legacy-file-ids.json 改写；
     * 全部会话迁移成功后删除 sessions.data 列，失败时保留原列以便重新访问 install.php 重试。
     */
    private static function migrateSessionMessages(PDO $pdo): bool
    {
        if (!self::tableExists($pdo, 'messages')) {
            return false;
        }
        if (!self::columnExists($pdo, 'sessions', 'data')) {
            self::dropIdMap();
            return true;
        }
        // 旧列是 NOT NULL 且没有默认值：先放宽，迁移未完成时新会话也能正常插入
        try {
            $pdo->exec('ALTER TABLE sessions MODIFY data LONGTEXT NULL');
        } catch (\Throwable) {
            // 无 ALTER 权限时继续，迁移成功后会直接删除该列
        }

        $fileMap = self::loadIdMap();
        // 分批读取旧会话，避免一次性把全部 JSON 读进内存
        $batch = 50;
        $lastId = '0';

        $insert = $pdo->prepare(
            'INSERT INTO messages
                (session_id, seq, id, parent_id, selected_child_id, role, status, input_tokens, output_tokens, created_ms, payload)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE parent_id = VALUES(parent_id), selected_child_id = VALUES(selected_child_id),
                role = VALUES(role), status = VALUES(status), input_tokens = VALUES(input_tokens),
                output_tokens = VALUES(output_tokens), created_ms = VALUES(created_ms), payload = VALUES(payload)'
        );
        $insertRef = $pdo->prepare(
            'INSERT IGNORE INTO message_files (session_id, seq, file_id) VALUES (?, ?, ?)'
        );
        $updateSession = $pdo->prepare(
            'UPDATE sessions SET root_message_id = ?, messages_count = ?,
                input_tokens = GREATEST(input_tokens, ?), output_tokens = GREATEST(output_tokens, ?)
             WHERE id = ?'
        );

        $ok = true;
        while (true) {
            $stmt = $pdo->prepare(
                "SELECT id, user_id, data FROM sessions
                 WHERE data IS NOT NULL AND data <> '' AND id > ? ORDER BY id ASC LIMIT " . $batch
            );
            $stmt->execute([$lastId]);
            $rows = $stmt->fetchAll();
            if ($rows === []) {
                break;
            }
            foreach ($rows as $row) {
                $lastId = (string) $row['id'];
                $sessionId = (string) $row['id'];
                $userId = (string) $row['user_id'];
                $session = json_decode((string) $row['data'], true);
                if (!is_array($session) || !isset($session['messages']) || !is_array($session['messages'])) {
                    // 旧记录本身已无法解析（旧代码读取时同样会判定会话不存在），跳过即可
                    Log::write('schema', '会话 ' . $sessionId . ' 的数据无法解析，已跳过');
                    continue;
                }
                $messages = array_values(array_filter($session['messages'], 'is_array'));

                // 1) 旧消息 ID → 雪花 ID
                $idMap = [];
                foreach ($messages as $message) {
                    $old = (string) ($message['id'] ?? '');
                    if ($old !== '' && preg_match('/^[0-9]{1,20}$/', $old) !== 1) {
                        $idMap[$old] = '';
                    }
                }
                if ($idMap !== []) {
                    $pool = Snowflake::instance()->nextBatch(count($idMap));
                    $cursor = 0;
                    foreach (array_keys($idMap) as $old) {
                        $idMap[$old] = $pool[$cursor++];
                    }
                }

                // 2) 逐条整理并写入
                $prepared = [];
                $inputTokens = 0;
                $outputTokens = 0;
                $seq = 0;
                foreach ($messages as $message) {
                    $id = (string) ($message['id'] ?? '');
                    $id = $idMap[$id] ?? $id;
                    if (preg_match('/^[0-9]{1,20}$/', $id) !== 1) {
                        $id = Snowflake::instance()->nextId();
                    }
                    $parent = $message['parentId'] ?? null;
                    $parent = is_string($parent) && $parent !== '' ? ($idMap[$parent] ?? $parent) : null;
                    if ($parent !== null && preg_match('/^[0-9]{1,20}$/', $parent) !== 1) {
                        $parent = null;
                    }
                    $child = $message['selectedChildId'] ?? null;
                    $child = is_string($child) && $child !== '' ? ($idMap[$child] ?? $child) : null;
                    if ($child !== null && preg_match('/^[0-9]{1,20}$/', $child) !== 1) {
                        $child = null;
                    }

                    // 附件引用改写为雪花 ID
                    if (($message['role'] ?? '') === 'user' && isset($message['files']) && is_array($message['files'])) {
                        foreach ($message['files'] as $index => $file) {
                            if (!is_array($file)) {
                                continue;
                            }
                            $oldFileId = (string) ($file['id'] ?? '');
                            $newFileId = $fileMap[$userId . ':' . $oldFileId] ?? $oldFileId;
                            $message['files'][$index]['id'] = $newFileId;
                        }
                    }

                    $seq++;
                    $created = (int) ($message['createdAt'] ?? 0);
                    if ($created <= 0) {
                        $created = (int) ($session['createdAt'] ?? 0) ?: (int) floor(microtime(true) * 1000);
                    }
                    $in = 0;
                    $out = 0;
                    if (($message['role'] ?? '') === 'assistant' && isset($message['usage']) && is_array($message['usage'])) {
                        $usage = $message['usage'];
                        $in = (int) ($usage['input_tokens'] ?? 0)
                            + (int) ($usage['cache_creation_input_tokens'] ?? 0)
                            + (int) ($usage['cache_read_input_tokens'] ?? 0);
                        $out = (int) ($usage['output_tokens'] ?? 0);
                    }
                    $inputTokens += $in;
                    $outputTokens += $out;

                    $payload = $message;
                    unset($payload['id'], $payload['parentId'], $payload['selectedChildId'], $payload['seq']);
                    $prepared[] = [
                        'seq' => $seq,
                        'id' => $id,
                        'parent' => $parent,
                        'child' => $child,
                        'role' => (string) ($message['role'] ?? ''),
                        'status' => (string) ($message['status'] ?? ''),
                        'input' => $in,
                        'output' => $out,
                        'created' => $created,
                        'payload' => $payload,
                        'files' => self::messageFileIds($message),
                    ];
                }

                $root = $session['rootMessageId'] ?? null;
                $root = is_string($root) && $root !== '' ? ($idMap[$root] ?? $root) : null;
                if ($root !== null && preg_match('/^[0-9]{1,20}$/', $root) !== 1) {
                    $root = null;
                }

                try {
                    $pdo->beginTransaction();
                    $pdo->prepare('DELETE FROM message_files WHERE session_id = ?')->execute([$sessionId]);
                    $pdo->prepare('DELETE FROM messages WHERE session_id = ?')->execute([$sessionId]);
                    foreach ($prepared as $item) {
                        $json = json_encode($item['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                        if ($json === false) {
                            throw new \RuntimeException('会话消息序列化失败');
                        }
                        $insert->execute([
                            $sessionId,
                            $item['seq'],
                            $item['id'],
                            $item['parent'],
                            $item['child'],
                            $item['role'],
                            $item['status'],
                            $item['input'],
                            $item['output'],
                            $item['created'],
                            $json,
                        ]);
                        foreach ($item['files'] as $fileId) {
                            $insertRef->execute([$sessionId, $item['seq'], $fileId]);
                        }
                    }
                    $updateSession->execute([$root, count($prepared), $inputTokens, $outputTokens, $sessionId]);
                    self::syncSessionFiles($pdo, $userId, $sessionId);
                    $pdo->commit();
                } catch (\Throwable $error) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    Log::write('schema', '会话 ' . $sessionId . ' 消息迁移失败：' . $error->getMessage());
                    $ok = false;
                }
            }
        }

        if ($ok) {
            try {
                $pdo->exec('ALTER TABLE sessions DROP COLUMN data');
            } catch (\Throwable $error) {
                Log::write('schema', '删除 sessions.data 失败：' . $error->getMessage());
                return false;
            }
            self::dropIdMap();
        }
        return $ok;
    }

    /** @return string[] 消息引用的附件 ID */
    private static function messageFileIds(array $message): array
    {
        if (($message['role'] ?? '') !== 'user' || !isset($message['files']) || !is_array($message['files'])) {
            return [];
        }
        $ids = [];
        foreach ($message['files'] as $file) {
            $fileId = is_array($file) ? (string) ($file['id'] ?? '') : '';
            if ($fileId !== '' && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $fileId) === 1) {
                $ids[$fileId] = true;
            }
        }
        return array_keys($ids);
    }

    /** 会话附件引用与消息附件表保持一致 */
    public static function syncSessionFiles(PDO $pdo, string $userId, string $sessionId): void
    {
        $pdo->prepare(
            'DELETE sf FROM session_files sf
             WHERE sf.user_id = ? AND sf.session_id = ?
               AND NOT EXISTS (
                   SELECT 1 FROM message_files mf
                   WHERE mf.session_id = sf.session_id AND mf.file_id = sf.file_id
               )'
        )->execute([$userId, $sessionId]);
        $pdo->prepare(
            'INSERT IGNORE INTO session_files (user_id, session_id, file_id)
             SELECT ?, session_id, file_id FROM message_files WHERE session_id = ?'
        )->execute([$userId, $sessionId]);
    }

    /**
     * 老版本建表时可能使用 utf8mb3，MySQL 会把 4 字节 emoji 静默存成「?」。
     * 这里把非 utf8mb4 的表统一转为 utf8mb4；转换后不再命中，可安全重复执行。
     */
    private static function ensureCharset(PDO $pdo): bool
    {
        try {
            $pdo->exec('SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');
            $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
            if ($database !== '') {
                $pdo->exec(
                    'ALTER DATABASE `' . str_replace('`', '``', $database)
                    . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
                );
            }
        } catch (\Throwable) {
            // 无 ALTER DATABASE 权限时忽略，表级转换仍会继续
        }

        $tables = [
            'users',
            'auth_tokens',
            'sessions',
            'messages',
            'message_files',
            'usage_archives',
            'files',
            'session_files',
            'share_links',
            'staging_sessions',
            'staging_files',
            'id_sequence',
            'login_attempts',
            'captchas',
            'admin_logs',
            'site_settings',
            'download_platforms',
            'download_versions',
            'app_downloads',
        ];
        $ok = true;
        foreach ($tables as $table) {
            try {
                $stmt = $pdo->prepare(
                    'SELECT table_collation FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1'
                );
                $stmt->execute([$table]);
                $collation = (string) ($stmt->fetchColumn() ?: '');
                if ($collation === '') {
                    continue;
                }
                // 表默认排序规则正常、但个别列仍是非 utf8mb4 时也要转换
                $columns = $pdo->prepare(
                    'SELECT COUNT(*) FROM information_schema.columns
                     WHERE table_schema = DATABASE() AND table_name = ?
                       AND character_set_name IS NOT NULL AND character_set_name <> \'utf8mb4\''
                );
                $columns->execute([$table]);
                $badColumns = (int) $columns->fetchColumn();
                if (str_starts_with($collation, 'utf8mb4') && $badColumns === 0) {
                    continue;
                }
                $pdo->exec(
                    'ALTER TABLE `' . $table . '` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
                );
            } catch (\Throwable) {
                $ok = false;
            }
        }
        return $ok;
    }

    /** 补齐历史上新增的列，避免老库因缺列导致接口 500。 */
    private static function addColumns(PDO $pdo): bool
    {
        $columns = [
            'users' => [
                'role' => "VARCHAR(16) NOT NULL DEFAULT 'user'",
                'status' => 'TINYINT NOT NULL DEFAULT 1',
                'api_key' => 'TEXT NULL',
                'api_key_mask' => 'VARCHAR(32) NULL',
                'created_ms' => 'BIGINT NOT NULL DEFAULT 0',
                'updated_ms' => 'BIGINT NOT NULL DEFAULT 0',
                'last_login_ms' => 'BIGINT NULL',
            ],
            'auth_tokens' => [
                'csrf_token' => "CHAR(64) NOT NULL DEFAULT ''",
                'created_ms' => 'BIGINT NOT NULL DEFAULT 0',
                'expires_ms' => 'BIGINT NOT NULL DEFAULT 0',
                'last_used_ms' => 'BIGINT NULL',
                'ip' => 'VARCHAR(45) NULL',
                'ua' => 'VARCHAR(255) NULL',
            ],
            'sessions' => [
                'title' => "VARCHAR(255) NOT NULL DEFAULT ''",
                'root_message_id' => 'BIGINT UNSIGNED NULL',
                'messages_count' => 'INT NOT NULL DEFAULT 0',
                'input_tokens' => 'BIGINT NOT NULL DEFAULT 0',
                'output_tokens' => 'BIGINT NOT NULL DEFAULT 0',
                'pinned' => 'TINYINT NOT NULL DEFAULT 0',
                'created_ms' => 'BIGINT NOT NULL DEFAULT 0',
                'updated_ms' => 'BIGINT NOT NULL DEFAULT 0',
            ],
            'files' => [
                'name' => "VARCHAR(255) NOT NULL DEFAULT ''",
                'size' => 'BIGINT NOT NULL DEFAULT 0',
                'is_image' => 'TINYINT NOT NULL DEFAULT 0',
                'mime_type' => "VARCHAR(128) NOT NULL DEFAULT ''",
                'server_id' => 'VARCHAR(128) NULL',
                'image_size_checked' => 'TINYINT NOT NULL DEFAULT 0',
                'created_ms' => 'BIGINT NOT NULL DEFAULT 0',
            ],
            'usage_archives' => [
                'input_tokens' => 'BIGINT NOT NULL DEFAULT 0',
                'output_tokens' => 'BIGINT NOT NULL DEFAULT 0',
                'messages' => 'BIGINT NOT NULL DEFAULT 0',
                'sessions' => 'BIGINT NOT NULL DEFAULT 0',
            ],
            'share_links' => [
                'title' => "VARCHAR(255) NOT NULL DEFAULT ''",
                'data' => 'LONGTEXT NULL',
                'views' => 'INT NOT NULL DEFAULT 0',
                'revoked' => 'TINYINT NOT NULL DEFAULT 0',
                'created_ms' => 'BIGINT NOT NULL DEFAULT 0',
                'expires_ms' => 'BIGINT NULL',
            ],
            'download_versions' => [
                'download_name' => "VARCHAR(160) NOT NULL DEFAULT ''",
            ],
        ];

        $ok = true;
        foreach ($columns as $table => $defs) {
            try {
                $stmt = $pdo->query('SHOW COLUMNS FROM `' . $table . '`');
                $existing = array_fill_keys(array_map(
                    static fn (array $row): string => (string) $row['Field'],
                    $stmt->fetchAll()
                ), true);
            } catch (\Throwable) {
                // 表不存在时由 createTables 负责，跳过
                $ok = false;
                continue;
            }

            foreach ($defs as $column => $definition) {
                if (isset($existing[$column])) {
                    continue;
                }
                try {
                    $pdo->exec('ALTER TABLE `' . $table . '` ADD COLUMN `' . $column . '` ' . $definition);
                } catch (\Throwable) {
                    $ok = false;
                }
            }
        }
        return $ok;
    }
}
