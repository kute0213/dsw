<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\Database;
use App\Support\HttpError;
use App\Support\Snowflake;

/**
 * 软件下载：平台分类 + 版本条目。
 * 安装包在磁盘上统一以雪花 ID 命名（不带后缀），保存在 uploads/apps/；
 * 下载时展示的文件名与扩展名由 download_name / original_name 决定。
 */
final class DownloadService
{
    public const DIR = '/uploads/apps';

    /** 分片上传的临时目录：大安装包绕过 post_max_size 限制 */
    private const CHUNK_DIR = '/uploads/apps/.chunks';

    public const EXTENSIONS = [
        'apk', 'aab', 'ipa', 'exe', 'msi', 'dmg', 'pkg',
        'zip', '7z', 'rar', 'tar', 'gz', 'tgz',
        'deb', 'rpm', 'appimage', 'img', 'iso',
    ];

    public static function platforms(): array
    {
        $rows = Database::pdo()
            ->query('SELECT * FROM download_platforms ORDER BY sort ASC, id ASC')
            ->fetchAll();
        return array_map(self::platformRow(...), $rows);
    }

    public static function findPlatform(string $id): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM download_platforms WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ? self::platformRow($row) : null;
    }

    /** @return array<string, int> 平台 ID => 版本数量 */
    public static function platformCounts(): array
    {
        $rows = Database::pdo()
            ->query('SELECT platform_id, COUNT(*) AS total FROM download_versions GROUP BY platform_id')
            ->fetchAll();
        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row['platform_id']] = (int) $row['total'];
        }
        return $counts;
    }

    /** 后台分类列表分页（分段加载） */
    public static function pagePlatforms(int $page, int $perPage): array
    {
        $pdo = Database::pdo();
        $total = (int) $pdo->query('SELECT COUNT(*) FROM download_platforms')->fetchColumn();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $pages);
        $offset = ($page - 1) * $perPage;
        $rows = $pdo->query(
            'SELECT * FROM download_platforms ORDER BY sort ASC, id ASC LIMIT ' . $perPage . ' OFFSET ' . $offset
        )->fetchAll();
        return [
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'offset' => $offset,
            'rows' => array_map(self::platformRow(...), $rows),
        ];
    }

    public static function createPlatform(array $input): string
    {
        $data = self::platformInput($input);
        self::assertPlatformCode($data['code'], null);

        $now = self::now();
        $id = Snowflake::instance()->nextId();
        $stmt = Database::pdo()->prepare(
            'INSERT INTO download_platforms (id, code, name_zh, name_en, sort, created_ms, updated_ms)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$id, $data['code'], $data['name_zh'], $data['name_en'], $data['sort'], $now, $now]);
        return $id;
    }

    public static function updatePlatform(string $id, array $input): void
    {
        self::requirePlatform($id);
        $data = self::platformInput($input);
        self::assertPlatformCode($data['code'], $id);

        $stmt = Database::pdo()->prepare(
            'UPDATE download_platforms SET code = ?, name_zh = ?, name_en = ?, sort = ?, updated_ms = ? WHERE id = ?'
        );
        $stmt->execute([$data['code'], $data['name_zh'], $data['name_en'], $data['sort'], self::now(), $id]);
    }

    public static function deletePlatform(string $id): void
    {
        self::requirePlatform($id);
        if ((self::platformCounts()[$id] ?? 0) > 0) {
            throw new HttpError('该分类下仍有版本，请先删除版本后再删除分类', 422);
        }
        $stmt = Database::pdo()->prepare('DELETE FROM download_platforms WHERE id = ?');
        $stmt->execute([$id]);
    }

    /** @return array<int, array<string, mixed>> */
    public static function listVersions(?string $platformId = null): array
    {
        $sql = 'SELECT v.*, p.code AS platform_code, p.name_zh AS platform_name_zh, p.name_en AS platform_name_en,
                       p.sort AS platform_sort
                FROM download_versions v JOIN download_platforms p ON p.id = v.platform_id';
        $params = [];
        if ($platformId !== null && $platformId !== '') {
            $sql .= ' WHERE v.platform_id = ?';
            $params[] = $platformId;
        }
        $sql .= ' ORDER BY p.sort ASC, p.id ASC, v.sort ASC, v.id ASC';
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($params);
        return array_map(self::versionRow(...), $stmt->fetchAll());
    }

    /** 后台版本列表分页（分段加载） */
    public static function pageVersions(int $page, int $perPage): array
    {
        $pdo = Database::pdo();
        $total = (int) $pdo->query('SELECT COUNT(*) FROM download_versions')->fetchColumn();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $pages);
        $offset = ($page - 1) * $perPage;
        $rows = $pdo->query(
            'SELECT v.*, p.code AS platform_code, p.name_zh AS platform_name_zh, p.name_en AS platform_name_en,
                    p.sort AS platform_sort
             FROM download_versions v JOIN download_platforms p ON p.id = v.platform_id
             ORDER BY p.sort ASC, p.id ASC, v.sort ASC, v.id ASC
             LIMIT ' . $perPage . ' OFFSET ' . $offset
        )->fetchAll();
        return [
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'offset' => $offset,
            'rows' => array_map(self::versionRow(...), $rows),
        ];
    }

    public static function findVersion(string $id): ?array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT v.*, p.code AS platform_code, p.name_zh AS platform_name_zh, p.name_en AS platform_name_en
             FROM download_versions v JOIN download_platforms p ON p.id = v.platform_id
             WHERE v.id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ? self::versionRow($row) : null;
    }

    public static function createVersion(array $input, ?array $file): string
    {
        $platform = self::requirePlatform((string) ($input['platform_id'] ?? ''));
        $data = self::versionInput($input);
        $upload = self::receiveUpload($file, $input);
        $downloadName = self::resolveDownloadName($input, $data, $upload['ext']);

        $id = Snowflake::instance()->nextId();
        // 磁盘文件名固定为雪花 ID，不带后缀
        $fileName = (string) $id;
        $path = self::pathFor($fileName);
        self::ensureDir();

        if (!self::storeFile((string) $upload['tmp'], $path, (bool) ($upload['move'] ?? true))) {
            throw new HttpError('安装包保存失败，请检查 uploads 目录权限', 500);
        }

        $now = self::now();
        try {
            $stmt = Database::pdo()->prepare(
                'INSERT INTO download_versions
                    (id, platform_id, name_zh, name_en, edition_zh, edition_en, version,
                     file_name, download_name, original_name, size, notes_zh, notes_en, downloads, sort, created_ms, updated_ms)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?)'
            );
            $stmt->execute([
                $id, (string) $platform['id'], $data['name_zh'], $data['name_en'],
                $data['edition_zh'], $data['edition_en'], $data['version'],
                $fileName, $downloadName, $upload['original'], (int) filesize($path),
                $data['notes_zh'], $data['notes_en'], $data['sort'], $now, $now,
            ]);
        } catch (\Throwable $error) {
            @unlink($path);
            throw $error;
        }
        return $id;
    }

    public static function updateVersion(string $id, array $input, ?array $file): void
    {
        $row = self::findVersion($id);
        if ($row === null) {
            throw new HttpError('版本不存在', 404);
        }
        $platform = self::requirePlatform((string) ($input['platform_id'] ?? $row['platform_id']));
        $data = self::versionInput($input);

        $fileName = (string) $row['file_name'];
        $originalName = (string) $row['original_name'];
        $size = (int) $row['size'];
        $ext = self::extensionOf($fileName, (string) ($row['download_name'] ?? ''), $originalName);

        $upload = self::optionalUpload($file, $input);
        if ($upload !== null) {
            // 覆盖安装包时沿用同一个雪花 ID 文件名
            $newFileName = (string) $id;
            $newPath = self::pathFor($newFileName);
            self::ensureDir();
            if (!self::storeFile((string) $upload['tmp'], $newPath, (bool) ($upload['move'] ?? true))) {
                throw new HttpError('安装包保存失败，请检查 uploads 目录权限', 500);
            }
            $oldPath = self::pathForSafe($fileName);
            $fileName = $newFileName;
            $originalName = $upload['original'];
            $size = (int) filesize($newPath);
            $ext = $upload['ext'];
            if ($oldPath !== null && $oldPath !== $newPath && is_file($oldPath)) {
                @unlink($oldPath);
            }
        }

        $downloadName = self::resolveDownloadName($input, $data, $ext);

        $stmt = Database::pdo()->prepare(
            'UPDATE download_versions SET platform_id = ?, name_zh = ?, name_en = ?, edition_zh = ?, edition_en = ?,
                    version = ?, file_name = ?, download_name = ?, original_name = ?, size = ?, notes_zh = ?, notes_en = ?,
                    sort = ?, updated_ms = ? WHERE id = ?'
        );
        $stmt->execute([
            (string) $platform['id'], $data['name_zh'], $data['name_en'],
            $data['edition_zh'], $data['edition_en'], $data['version'],
            $fileName, $downloadName, $originalName, $size, $data['notes_zh'], $data['notes_en'],
            $data['sort'], self::now(), $id,
        ]);
    }

    public static function deleteVersion(string $id): void
    {
        $row = self::findVersion($id);
        if ($row === null) {
            throw new HttpError('版本不存在', 404);
        }
        $stmt = Database::pdo()->prepare('DELETE FROM download_versions WHERE id = ?');
        $stmt->execute([$id]);
        $path = self::pathFor((string) $row['file_name']);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    public static function recordDownload(string $id): void
    {
        $stmt = Database::pdo()->prepare('UPDATE download_versions SET downloads = downloads + 1 WHERE id = ?');
        $stmt->execute([$id]);
    }

    public static function filePath(array $row): string
    {
        return self::pathFor((string) $row['file_name']);
    }

    /** 供公开接口使用的分类 + 版本树 */
    public static function publicTree(): array
    {
        $grouped = [];
        foreach (self::listVersions() as $version) {
            $grouped[(string) $version['platform_id']][] = [
                'id' => (string) $version['id'],
                'nameZh' => (string) $version['name_zh'],
                'nameEn' => (string) $version['name_en'],
                'editionZh' => (string) $version['edition_zh'],
                'editionEn' => (string) $version['edition_en'],
                'version' => (string) $version['version'],
                'size' => (int) $version['size'],
                'fileName' => self::downloadName($version),
                'notesZh' => (string) $version['notes_zh'],
                'notesEn' => (string) $version['notes_en'],
                'downloads' => (int) $version['downloads'],
            ];
        }

        $tree = [];
        foreach (self::platforms() as $platform) {
            $tree[] = [
                'id' => (string) $platform['id'],
                'code' => (string) $platform['code'],
                'nameZh' => (string) $platform['name_zh'],
                'nameEn' => (string) $platform['name_en'],
                'versions' => $grouped[(string) $platform['id']] ?? [],
            ];
        }
        return $tree;
    }

    /**
     * 使用当前管理员账号的 API Key，把中文软件名称 / 版本类型 / 说明翻译成英文。
     *
     * @return array{nameEn: string, editionEn: string, notesEn: string}
     */
    public static function aiLocalize(array $user, array $input): array
    {
        $key = trim((string) ($user['api_key'] ?? ''));
        if ($key === '') {
            throw new HttpError(\App\Support\Lang::get(
                'admin.downloads.ai_key_missing',
                '当前管理员账号尚未配置 API Key，请先在下载页保存并校验'
            ), 422);
        }

        $nameZh = trim((string) ($input['name_zh'] ?? ''));
        if ($nameZh === '') {
            throw new HttpError('请先填写软件中文名称', 422);
        }
        $platform = self::findPlatform((string) ($input['platform_id'] ?? ''));
        $editionZh = trim((string) ($input['edition_zh'] ?? ''));
        $version = trim((string) ($input['version'] ?? ''));
        $notesZh = trim((string) ($input['notes_zh'] ?? ''));
        $fileName = trim((string) ($input['download_name'] ?? ''));

        $ext = strtolower(trim((string) ($input['file_ext'] ?? '')));
        if (!in_array($ext, self::EXTENSIONS, true)) {
            $ext = strtolower((string) pathinfo($fileName, PATHINFO_EXTENSION));
        }
        if (!in_array($ext, self::EXTENSIONS, true)) {
            $ext = '';
        }

        $detail = json_encode([
            'platform' => $platform !== null ? $platform['name_zh'] : '',
            'name_zh' => $nameZh,
            'edition_zh' => $editionZh,
            'version' => $version,
            'notes_zh' => $notesZh,
            'current_file_name' => $fileName,
            'file_extension' => $ext !== '' ? $ext : 'unknown',
        ], JSON_UNESCAPED_UNICODE);

        $result = DeepSeekClient::chatJson($key, [
            [
                'role' => 'system',
                'content' => '你是软件发布页的本地化与文件命名助手。把中文软件信息翻译为自然、专业的英文，'
                    . '并生成规范的安装包文件名。只输出 JSON 对象，不要输出 Markdown 或额外说明。',
            ],
            [
                'role' => 'user',
                'content' => '请根据以下软件信息生成英文版本与下载文件名：' . $detail . "\n"
                    . "文件名规范：\n"
                    . "- 仅使用 ASCII 字母、数字、点（.）和短横线（-），不得包含空格、中文、路径、引号、冒号、斜杠等字符；\n"
                    . "- 采用 ProductName-Version[-Edition][-Platform].ext 形式，包含软件名与版本号；\n"
                    . '- 必须保留 file_extension 给出的扩展名；若 file_extension 为 unknown，则不要添加扩展名；\n'
                    . "- 最长 100 个字符，保留品牌原有大小写。\n"
                    . '输出 JSON，且只包含这四个字段：'
                    . '{"name_en":"软件英文名（保留品牌名，不要添加版本号）",'
                    . '"edition_en":"版本类型英文，例如 Standard Edition、Bundled Runtime Edition",'
                    . '"notes_en":"说明的英文翻译，没有说明时为空字符串",'
                    . '"file_name":"规范文件名，包含 file_extension 指定的扩展名"}',
            ],
        ]);

        return [
            'nameEn' => mb_substr(trim((string) ($result['name_en'] ?? '')), 0, 128),
            'editionEn' => mb_substr(trim((string) ($result['edition_en'] ?? '')), 0, 64),
            'notesEn' => mb_substr(trim((string) ($result['notes_en'] ?? '')), 0, 500),
            'fileName' => self::sanitizeFileName((string) ($result['file_name'] ?? ''), 160),
        ];
    }

    private static function platformInput(array $input): array
    {
        $code = strtolower(trim((string) ($input['code'] ?? '')));
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{1,31}$/', $code)) {
            throw new HttpError('分类标识需为 2-32 位小写字母、数字、下划线或连字符', 422);
        }
        $nameZh = mb_substr(trim((string) ($input['name_zh'] ?? '')), 0, 64);
        if ($nameZh === '') {
            throw new HttpError('分类中文名称不能为空', 422);
        }
        return [
            'code' => $code,
            'name_zh' => $nameZh,
            'name_en' => mb_substr(trim((string) ($input['name_en'] ?? '')), 0, 64),
            'sort' => (int) ($input['sort'] ?? 0),
        ];
    }

    private static function assertPlatformCode(string $code, ?string $ignoreId): void
    {
        $sql = 'SELECT id FROM download_platforms WHERE code = ?';
        $params = [$code];
        if ($ignoreId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $ignoreId;
        }
        $stmt = Database::pdo()->prepare($sql . ' LIMIT 1');
        $stmt->execute($params);
        if ($stmt->fetchColumn() !== false) {
            throw new HttpError('分类标识已存在', 409);
        }
    }

    private static function versionInput(array $input): array
    {
        $nameZh = mb_substr(trim((string) ($input['name_zh'] ?? '')), 0, 128);
        if ($nameZh === '') {
            throw new HttpError('软件中文名称不能为空', 422);
        }
        $editionZh = mb_substr(trim((string) ($input['edition_zh'] ?? '')), 0, 64);
        if ($editionZh === '') {
            $editionZh = '标准版';
        }
        $version = mb_substr(trim((string) ($input['version'] ?? '')), 0, 64);
        if ($version === '') {
            throw new HttpError('版本号不能为空', 422);
        }
        return [
            'name_zh' => $nameZh,
            'name_en' => mb_substr(trim((string) ($input['name_en'] ?? '')), 0, 128),
            'edition_zh' => $editionZh,
            'edition_en' => mb_substr(trim((string) ($input['edition_en'] ?? '')), 0, 64),
            'version' => $version,
            'notes_zh' => mb_substr(trim((string) ($input['notes_zh'] ?? '')), 0, 500),
            'notes_en' => mb_substr(trim((string) ($input['notes_en'] ?? '')), 0, 500),
            'sort' => (int) ($input['sort'] ?? 0),
        ];
    }

    /**
     * 保存一个上传分片。前端把大文件切成小块逐个上传，
     * 最终由 consumeStagedUpload 合并，避免触发 post_max_size。
     */
    public static function saveChunk(array $input, ?array $file): int
    {
        $uploadId = self::assertUploadId((string) ($input['upload_id'] ?? ''));
        $index = (int) ($input['index'] ?? -1);
        $total = (int) ($input['total'] ?? 0);
        if ($index < 0 || $total < 1 || $index >= $total) {
            throw new HttpError('上传分片序号无效', 422);
        }
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new HttpError('上传分片超过服务器限制，请减小分片大小', 413);
        }
        if ($error !== UPLOAD_ERR_OK) {
            throw new HttpError('上传分片失败，请重试', 422);
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            throw new HttpError('未收到上传分片', 422);
        }
        $dir = self::chunkDir($uploadId);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new HttpError('无法创建分片目录，请检查 uploads 目录权限', 500);
        }
        if (!move_uploaded_file($tmp, $dir . '/' . $index . '.part')) {
            throw new HttpError('分片保存失败，请检查 uploads 目录权限', 500);
        }
        // 顺手清理一天前的残留分片，避免中断的上传长期占用磁盘
        self::cleanupChunks();
        return $index + 1;
    }

    /** @return array{tmp: string, ext: string, original: string, move: bool} */
    private static function receiveUpload(?array $file, array $input = []): array
    {
        $upload = self::optionalUpload($file, $input);
        if ($upload === null) {
            throw new HttpError('请选择安装包文件', 422);
        }
        return $upload;
    }

    /** @return array{tmp: string, ext: string, original: string, move: bool}|null */
    private static function optionalUpload(?array $file, array $input = []): ?array
    {
        $uploadId = trim((string) ($input['upload_id'] ?? ''));
        $hasFile = $file !== null && isset($file['error']) && (int) $file['error'] !== UPLOAD_ERR_NO_FILE;
        if (!$hasFile) {
            return $uploadId === '' ? null : self::consumeStagedUpload($uploadId, (string) ($input['file_name'] ?? ''));
        }
        if ($file === null || !isset($file['error'])) {
            return null;
        }
        $error = (int) $file['error'];
        if ($error === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new HttpError('安装包超过服务器上传大小限制', 413);
        }
        if ($error !== UPLOAD_ERR_OK) {
            throw new HttpError('安装包上传失败，请重试', 422);
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_file($tmp)) {
            throw new HttpError('未收到安装包文件', 422);
        }
        $original = basename((string) ($file['name'] ?? 'package'));
        $ext = pathinfo($original, PATHINFO_EXTENSION);
        if ($ext === '' || !in_array(strtolower($ext), self::EXTENSIONS, true)) {
            throw new HttpError('不支持该文件格式，请上传安装包或压缩包（apk、ipa、exe、dmg、zip 等）', 422);
        }
        return ['tmp' => $tmp, 'ext' => $ext, 'original' => mb_substr($original, 0, 255), 'move' => true];
    }

    /** 把已上传的分片按序号拼成一个临时文件，供后续保存为雪花 ID 文件。 */
    private static function consumeStagedUpload(string $uploadId, string $originalName): array
    {
        $uploadId = self::assertUploadId($uploadId);
        $dir = self::chunkDir($uploadId);
        if (!is_dir($dir)) {
            throw new HttpError('安装包分片已失效，请重新上传', 422);
        }
        $parts = glob($dir . '/*.part') ?: [];
        $indexes = [];
        foreach ($parts as $part) {
            $key = basename($part, '.part');
            if ($key !== '' && ctype_digit($key)) {
                $indexes[(int) $key] = $part;
            }
        }
        if ($indexes === []) {
            throw new HttpError('安装包分片已失效，请重新上传', 422);
        }
        ksort($indexes);
        // 分片必须从 0 连续编号，缺片时直接要求重传，避免合并出损坏的安装包
        $expected = 0;
        foreach (array_keys($indexes) as $key) {
            if ($key !== $expected) {
                throw new HttpError('安装包分片不完整，请重新上传', 422);
            }
            $expected += 1;
        }

        $original = basename($originalName !== '' ? $originalName : 'package');
        $ext = strtolower((string) pathinfo($original, PATHINFO_EXTENSION));
        if ($ext === '' || !in_array($ext, self::EXTENSIONS, true)) {
            throw new HttpError('不支持该文件格式，请上传安装包或压缩包（apk、ipa、exe、dmg、zip 等）', 422);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'dswpkg');
        if ($tmp === false) {
            throw new HttpError('安装包保存失败，请稍后重试', 500);
        }
        $out = @fopen($tmp, 'wb');
        if ($out === false) {
            @unlink($tmp);
            throw new HttpError('安装包保存失败，请稍后重试', 500);
        }
        $ok = true;
        foreach ($indexes as $part) {
            $in = @fopen($part, 'rb');
            if ($in === false) {
                $ok = false;
                break;
            }
            if (stream_copy_to_stream($in, $out) === false) {
                $ok = false;
            }
            fclose($in);
            if (!$ok) {
                break;
            }
        }
        fclose($out);
        if (!$ok || filesize($tmp) === 0) {
            @unlink($tmp);
            throw new HttpError('安装包分片合并失败，请重新上传', 500);
        }

        self::removeChunkDir($uploadId);
        return [
            'tmp' => $tmp,
            'ext' => $ext,
            'original' => mb_substr($original, 0, 255),
            'move' => false,
        ];
    }

    private static function assertUploadId(string $uploadId): string
    {
        if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $uploadId)) {
            throw new HttpError('上传标识无效', 422);
        }
        return $uploadId;
    }

    private static function chunkDir(string $uploadId): string
    {
        return APP_ROOT . self::CHUNK_DIR . '/' . $uploadId;
    }

    private static function removeChunkDir(string $uploadId): void
    {
        $dir = self::chunkDir($uploadId);
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }

    /** 清理超过 24 小时的残留分片目录。 */
    private static function cleanupChunks(): void
    {
        $root = APP_ROOT . self::CHUNK_DIR;
        if (!is_dir($root)) {
            return;
        }
        $deadline = time() - 86400;
        foreach (scandir($root) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $dir = $root . '/' . $name;
            if (!is_dir($dir) || @filemtime($dir) > $deadline) {
                continue;
            }
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    private static function requirePlatform(string $id): array
    {
        $platform = $id === '' ? null : self::findPlatform($id);
        if ($platform === null) {
            throw new HttpError('请选择有效的平台分类', 422);
        }
        return $platform;
    }

    private static function ensureDir(): void
    {
        $dir = APP_ROOT . self::DIR;
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new HttpError('无法创建安装包目录，请检查 uploads 目录权限', 500);
        }
    }

    /** 兼容旧数据：形如 123 或 123.ext 的文件名都允许，拒绝其它路径。 */
    private static function pathFor(string $fileName): string
    {
        if (!preg_match('/^[0-9]+(?:\.[A-Za-z0-9]+)?$/', $fileName)) {
            throw new HttpError('安装包文件名无效', 500);
        }
        return APP_ROOT . self::DIR . '/' . $fileName;
    }

    private static function pathForSafe(string $fileName): ?string
    {
        return preg_match('/^[0-9]+(?:\.[A-Za-z0-9]+)?$/', $fileName) === 1
            ? APP_ROOT . self::DIR . '/' . $fileName
            : null;
    }

    /** 上传临时文件落盘：真实上传走 move_uploaded_file，分片合并文件走 rename/copy。 */
    private static function storeFile(string $tmp, string $path, bool $uploaded): bool
    {
        if ($uploaded && is_uploaded_file($tmp)) {
            return move_uploaded_file($tmp, $path);
        }
        if (@rename($tmp, $path)) {
            return true;
        }
        if (@copy($tmp, $path)) {
            @unlink($tmp);
            return true;
        }
        return false;
    }

    /** 从多个候选文件名里取一个受支持的扩展名。 */
    private static function extensionOf(string $file, string $download = '', string $original = ''): string
    {
        foreach ([$file, $download, $original] as $candidate) {
            $ext = strtolower((string) pathinfo($candidate, PATHINFO_EXTENSION));
            if ($ext !== '' && in_array($ext, self::EXTENSIONS, true)) {
                return $ext;
            }
        }
        return '';
    }

    /** 下载时展示的文件名：优先自定义名称，其次原始文件名，最后按软件名生成。 */
    public static function downloadName(array $row): string
    {
        $original = trim((string) ($row['original_name'] ?? ''));
        $name = trim((string) ($row['download_name'] ?? ''));
        if ($name === '') {
            $name = $original;
        }
        $ext = self::extensionOf('', $name, $original);
        if ($ext === '') {
            $ext = self::extensionOf((string) ($row['file_name'] ?? ''));
        }
        if ($name === '') {
            $base = trim((string) (($row['name_en'] ?? '') !== '' ? $row['name_en'] : ($row['name_zh'] ?? '')));
            $version = trim((string) ($row['version'] ?? ''));
            $base = self::sanitizeFileName($base !== '' ? $base : 'download', 140);
            if ($version !== '') {
                $base .= '-' . self::sanitizeFileName($version, 20);
            }
            return ($base !== '' ? $base : 'download') . ($ext !== '' ? '.' . $ext : '');
        }
        $given = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
        if ($ext !== '' && !in_array($given, self::EXTENSIONS, true)) {
            $name .= '.' . $ext;
        }
        return $name;
    }

    /** 按实际扩展名规范化自定义文件名；留空时生成「软件名-版本号.扩展名」。 */
    private static function resolveDownloadName(array $input, array $data, string $ext): string
    {
        $ext = strtolower($ext);
        $raw = trim((string) ($input['download_name'] ?? ''));
        $base = '';
        if ($raw !== '') {
            $raw = basename(str_replace('\\', '/', $raw));
            $given = strtolower((string) pathinfo($raw, PATHINFO_EXTENSION));
            if ($given !== '' && ($given === $ext || in_array($given, self::EXTENSIONS, true))) {
                $raw = substr($raw, 0, -(strlen($given) + 1));
            }
            $base = self::sanitizeFileName($raw, 150);
        }
        if ($base === '') {
            $base = self::sanitizeFileName(
                ($data['name_en'] !== '' ? $data['name_en'] : $data['name_zh']) . '-' . $data['version'],
                150
            );
        }
        if ($base === '') {
            $base = 'package';
        }
        return $ext === '' ? $base : $base . '.' . $ext;
    }

    /** 文件名清洗：去掉路径与非法字符，空白转短横线，保留内部点号。 */
    private static function sanitizeFileName(string $name, int $max): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F\/:*?"<>|]+/u', '-', $name) ?? '';
        $name = preg_replace('/\s+/u', '-', $name) ?? '';
        $name = preg_replace('/-{2,}/', '-', $name) ?? '';
        $name = trim($name, " .-_");
        return mb_substr($name, 0, $max);
    }

    private static function platformRow(array $row): array
    {
        $row['id'] = (string) $row['id'];
        $row['sort'] = (int) $row['sort'];
        return $row;
    }

    private static function versionRow(array $row): array
    {
        $row['id'] = (string) $row['id'];
        $row['platform_id'] = (string) $row['platform_id'];
        $row['size'] = (int) $row['size'];
        $row['downloads'] = (int) $row['downloads'];
        $row['sort'] = (int) $row['sort'];
        $row['download_name'] = self::downloadName($row);
        return $row;
    }

    private static function now(): int
    {
        return (int) floor(microtime(true) * 1000);
    }
}
