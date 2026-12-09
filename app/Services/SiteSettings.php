<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\Database;
use App\Support\Lang;

final class SiteSettings
{
    private static ?array $cache = null;

    public static function all(): array
    {
        if (self::$cache === null) {
            $rows = Database::pdo()->query('SELECT k, v FROM site_settings')->fetchAll();
            self::$cache = [];
            foreach ($rows as $row) {
                self::$cache[$row['k']] = (string) $row['v'];
            }
        }
        return self::$cache;
    }

    public static function get(string $key, string $default = ''): string
    {
        return self::all()[$key] ?? $default;
    }

    public static function set(string $key, string $value): void
    {
        $stmt = Database::pdo()->prepare(
            'INSERT INTO site_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)'
        );
        $stmt->execute([$key, $value]);
        self::$cache = null;
    }

    /** APP 端通过 User-Agent 末尾的 DSWApp/{版本} 标记识别，例如 DSWApp/1.0.0。 */
    public static function clientInfo(): array
    {
        $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $isApp = (bool) preg_match('/DSWApp\/(\d+(?:\.\d+)*)/i', $ua, $match);
        return [
            'platform' => $isApp ? 'app' : 'web',
            'isApp' => $isApp,
            'appVersion' => $isApp ? $match[1] : null,
        ];
    }

    public static function publicInfo(): array
    {
        $siteName = self::get('site_name', Lang::siteName());
        // 旧安装的默认站点名统一迁移到正式名称
        if (in_array($siteName, ['DeepSeek', 'DeepSeekChat'], true)) {
            $siteName = Lang::siteName();
            self::set('site_name', $siteName);
        }
        return [
            'siteName' => $siteName,
            'allowRegister' => self::get('allow_register', '1') === '1',
            'announcement' => self::get('announcement', ''),
            'maxUploadMb' => (int) self::get('max_upload_mb', '64'),
            // Token 计费与上下文窗口：后台可配置，前端用量浮层据此估算
            'priceCacheHit' => (float) self::get('price_cache_hit', '0.02'),
            'priceCacheMiss' => (float) self::get('price_cache_miss', '1'),
            'priceOutput' => (float) self::get('price_output', '4'),
            'maxContext' => (int) self::get('max_context', '128000'),
            // 分页条数：后台可调，前端按这些值请求，服务端仍会做上下限保护
            'messagePageSize' => (int) self::get('message_page_size', '10'),
            'sharePageSize' => (int) self::get('share_page_size', '20'),
            'sessionPageSize' => (int) self::get('session_page_size', '20'),
            'outlinePageSize' => (int) self::get('outline_page_size', '20'),
            // 客户端标识：APP 端通过特殊 User-Agent 标记，暂只暴露给前端做后续能力铺垫
            ...self::clientInfo(),
        ];
    }
}
