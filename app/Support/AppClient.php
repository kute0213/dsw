<?php
declare(strict_types=1);

namespace App\Support;

/**
 * 客户端识别。
 *
 * 约定：客户端使用固定、不可复用的 User-Agent 标识，必须完整包含对应的 TOKEN。
 * 推荐直接作为完整 UA 使用，也可以追加在标准 UA 末尾（便于排查系统与环境）。
 */
final class AppClient
{
    /** 固定版本与标识：升级协议时同步修改这里。 */
    public const VERSION = '1.0';
    public const TOKEN = 'DSWAppClient/1.0 (DeepSeekWebAPIChat)';

    /** 推荐的完整 User-Agent。 */
    public const USER_AGENT = self::TOKEN;

    /** 桌面客户端标识：与 APP 保持同样的命名风格，后续按端开放能力时复用。 */
    public const DESKTOP_VERSION = '1.0';
    public const DESKTOP_TOKEN = 'DSWDesktopClient/1.0 (DeepSeekWebAPIChat)';
    public const DESKTOP_USER_AGENT = self::DESKTOP_TOKEN;

    /**
     * @return array{
     *   platform: 'web'|'app'|'desktop',
     *   isApp: bool,
     *   isDesktop: bool,
     *   appVersion: string|null,
     *   desktopVersion: string|null
     * }
     */
    public static function detect(?string $userAgent = null): array
    {
        $ua = $userAgent ?? (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $isApp = $ua !== '' && str_contains($ua, self::TOKEN);
        $isDesktop = !$isApp && $ua !== '' && str_contains($ua, self::DESKTOP_TOKEN);

        return [
            'platform' => $isApp ? 'app' : ($isDesktop ? 'desktop' : 'web'),
            'isApp' => $isApp,
            'isDesktop' => $isDesktop,
            'appVersion' => $isApp ? self::VERSION : null,
            'desktopVersion' => $isDesktop ? self::DESKTOP_VERSION : null,
        ];
    }
}
