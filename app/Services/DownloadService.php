<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\Database;
use App\Support\HttpError;
use App\Support\Snowflake;

/**
 * 软件下载：平台分类 + 版本条目。
 * 安装包统一以「雪花 ID + 原后缀」命名，保存在 uploads/apps/。
 */
final class DownloadService
{
    public const DIR = '/uploads/apps';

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
        $upload = self::receiveUpload($file);
        $downloadName = self::resolveDownloadName($input, $data, $upload['ext']);

        $id = Snowflake::instance()->nextId();
        $fileName = $id . '.' . $upload['ext'];
        $path = self::pathFor($fileName);
        self::ensureDir();

        if (!move_uploaded_file((string) $upload['tmp'], $path)) {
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
        $ext = strtolower((string) pathinfo($fileName, PATHINFO_EXTENSION));

        $upload = self::optionalUpload($file);
        if ($upload !== null) {
            $newFileName = $id . '.' . $upload['ext'];
            $newPath = self::pathFor($newFileName);
            self::ensureDir();
            if (!move_uploaded_file((string) $upload['tmp'], $newPath)) {
                throw new HttpError('安装包保存失败，请检查 uploads 目录权限', 500);
            }
            $oldPath = self::pathFor($fileName);
            $fileName = $newFileName;
            $originalName = $upload['original'];
            $size = (int) filesize($newPath);
            $ext = $upload['ext'];
            if ($oldPath !== $newPath && is_file($oldPath)) {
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

    /** @return array{tmp: string, ext: string, original: string} */
    private static function receiveUpload(?array $file): array
    {
        $upload = self::optionalUpload($file);
        if ($upload === null) {
            throw new HttpError('请选择安装包文件', 422);
        }
        return $upload;
    }

    /** @return array{tmp: string, ext: string, original: string}|null */
    private static function optionalUpload(?array $file): ?array
    {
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
        return ['tmp' => $tmp, 'ext' => $ext, 'original' => mb_substr($original, 0, 255)];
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

    private static function pathFor(string $fileName): string
    {
        if (!preg_match('/^[0-9]+\.[A-Za-z0-9]+$/', $fileName)) {
            throw new HttpError('安装包文件名无效', 500);
        }
        return APP_ROOT . self::DIR . '/' . $fileName;
    }

    /** 下载时展示的文件名：优先自定义名称，其次原始文件名，最后磁盘文件名。 */
    public static function downloadName(array $row): string
    {
        $name = trim((string) ($row['download_name'] ?? ''));
        if ($name === '') {
            $name = trim((string) ($row['original_name'] ?? ''));
        }
        if ($name === '') {
            $name = (string) ($row['file_name'] ?? '');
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
        return $base . '.' . $ext;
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
