<?php
declare(strict_types=1);

namespace App\Support;

/**
 * APP 客户端识别。
 *
 * 约定：APP 使用固定、不可复用的 User-Agent 标识，必须完整包含下面的 TOKEN。
 * 推荐直接作为完整 UA 使用，也可以追加在标准 UA 末尾（便于排查系统与环境）。
 */
final class AppClient
{
    /** 固定版本与标识：升级协议时同步修改这里。 */
    public const VERSION = '1.0';
    public const TOKEN = 'DSWAppClient/1.0 (DeepSeekWebAPIChat)';

    /** 推荐的完整 User-Agent。 */
    public const USER_AGENT = self::TOKEN;

    /**
     * @return array{platform: 'web'|'app', isApp: bool, appVersion: string|null}
     */
    public static function detect(?string $userAgent = null): array
    {
        $ua = $userAgent ?? (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $isApp = $ua !== '' && str_contains($ua, self::TOKEN);

        return [
            'platform' => $isApp ? 'app' : 'web',
            'isApp' => $isApp,
            'appVersion' => $isApp ? self::VERSION : null,
        ];
    }
}
