<?php
declare(strict_types=1);

/** 管理后台视图辅助函数：模板与控制器共用，保持后台代码只有一个来源。 */

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** 当前后台语言：前端写入 dsw_locale Cookie，未设置时使用中文。 */
function admin_locale(): string
{
    return ($_COOKIE['dsw_locale'] ?? '') === 'en-US' ? 'en-US' : 'zh-CN';
}

/** 服务端文案，{name} 形式的占位符会被替换。 */
function t(string $key, array $params = []): string
{
    $text = \App\Support\Lang::get($key, $key);
    foreach ($params as $name => $value) {
        $text = str_replace('{' . $name . '}', (string) $value, $text);
    }
    return $text;
}

/** 管理后台统一路径：详情页使用 /admin/sessions/{id}、/admin/users/{id}，搜索与分页保留查询串。 */
function admin_url(array $params = []): string
{
    $page = (string) ($params['page'] ?? 'dashboard');
    $id = isset($params['id']) ? (string) $params['id'] : '';
    $path = match ($page) {
        'users' => '/admin/users',
        'user' => '/admin/users/' . rawurlencode($id),
        'sessions' => '/admin/sessions',
        'session' => '/admin/sessions/' . rawurlencode($id),
        'shares' => '/admin/shares',
        'settings' => '/admin/settings',
        'downloads' => '/admin/downloads',
        'download_platforms' => '/admin/download-platforms',
        'login' => '/admin/login',
        default => '/admin/',
    };
    $query = [];
    foreach (['q', 'p', 'sp', 'fp', 'export', 'ok', 'err'] as $key) {
        if (isset($params[$key]) && (string) $params[$key] !== '') {
            $query[$key] = (string) $params[$key];
        }
    }
    return $path . ($query === [] ? '' : '?' . http_build_query($query));
}

function fmt_ms(?int $ms): string
{
    if ($ms === null || $ms <= 0) {
        return '—';
    }
    return date('Y-m-d H:i:s', (int) floor($ms / 1000));
}

function fmt_bytes(int $bytes): string
{
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $value = (float) $bytes;
    $unit = 0;
    while ($value >= 1024 && $unit < count($units) - 1) {
        $value /= 1024;
        $unit++;
    }
    return ($unit === 0 ? (string) (int) $value : number_format($value, 1)) . ' ' . $units[$unit];
}

function admin_redirect(string $page, ?string $ok = null, ?string $error = null, array $extra = []): never
{
    $params = ['page' => $page] + $extra;
    if ($ok !== null) {
        $params['ok'] = $ok;
    }
    if ($error !== null) {
        $params['err'] = $error;
    }
    header('Location: ' . admin_url($params));
    exit;
}
