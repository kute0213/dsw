<?php
declare(strict_types=1);

namespace App\Support;

use PDO;

/**
 * 轻量级结构自愈：老版本安装升级代码后，补齐新增表与新增列。
 *
 * 所有语句都是幂等的，并且只在版本标记变化后的首次数据库连接时执行。
 * 禁止在事务中调用（MySQL 的 DDL 会隐式提交事务）。
 */
final class Schema
{
    /** 结构版本：新增表或列时递增，触发已安装站点自愈。 */
    private const VERSION = '2026-12-11.3';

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

    public static function ensure(PDO $pdo): void
    {
        if (self::$done) {
            return;
        }
        self::$done = true;

        $marker = APP_ROOT . '/uploads/config/schema.version';
        if (is_file($marker) && trim((string) @file_get_contents($marker)) === self::VERSION) {
            return;
        }

        $ok = self::createTables($pdo);
        $ok = self::seedDownloadPlatforms($pdo) && $ok;
        // 先补齐新增列（如 download_name），旧数据迁移才能直接写入完整字段
        $ok = self::addColumns($pdo) && $ok;
        $ok = self::migrateAppDownloads($pdo) && $ok;
        $ok = self::backfillDownloadNames($pdo) && $ok;
        $ok = self::normalizeDownloadFiles($pdo) && $ok;
        $ok = self::ensureCharset($pdo) && $ok;

        if ($ok) {
            $dir = dirname($marker);
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            @file_put_contents($marker, self::VERSION);
        } else {
            Log::write('schema', '结构自愈未完全成功，请检查数据库账号是否具备 CREATE / ALTER 权限');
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
                'data' => 'LONGTEXT NULL',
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
