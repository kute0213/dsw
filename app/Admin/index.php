<?php
declare(strict_types=1);

use App\Bootstrap;
use App\Services\AdminService;
use App\Services\Captcha;
use App\Services\DeepSeekClient;
use App\Services\ShareService;
use App\Services\SiteSettings;
use App\Services\UserService;
use App\Support\Auth;
use App\Support\Database;
use App\Support\Request;
use App\Support\Response;

require_once dirname(__DIR__, 2) . '/app/Bootstrap.php';
Bootstrap::boot();
\App\Support\Lang::setLocale(($_COOKIE['dsw_locale'] ?? '') === 'en-US' ? 'en-US' : 'zh-CN');

const ADMIN_PER_PAGE = 20;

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
        'login' => '/admin/login',
        default => '/admin/',
    };
    $query = [];
    foreach (['q', 'p', 'export', 'ok', 'err'] as $key) {
        if (isset($params[$key]) && (string) $params[$key] !== '') {
            $query[$key] = (string) $params[$key];
        }
    }
    return $path . ($query === [] ? '' : '?' . http_build_query($query));
}

/** 后台写操作统一入口：返回 JSON 结果，前端用 toast 提示并局部刷新。 */
function admin_run_action(string $action, array $input, array $user): array
{
    $id = (string) ($input['id'] ?? '');
    $back = (string) ($input['back'] ?? '');
    $ok = static fn (string $message, string $page = '', array $extra = []): array => [
        'ok' => true,
        'message' => $message,
        'redirect' => $page === '' ? null : admin_url(array_merge(['page' => $page], $extra)),
    ];
    $detailBack = static fn (string $page): array => $back === 'user'
        ? admin_url(['page' => 'user', 'id' => $id])
        : admin_url(['page' => $page]);

    switch ($action) {
        case 'logout':
            Auth::logout();
            return ['ok' => true, 'message' => t('admin.logout'), 'redirect' => '/admin/', 'reload' => true];
        case 'create_user':
            $role = ($input['role'] ?? 'user') === 'admin' ? 'admin' : 'user';
            AdminService::createUser(trim((string) ($input['username'] ?? '')), (string) ($input['password'] ?? ''), $role);
            return $ok(t('admin.flash.user_created'), 'users');
        case 'user_role':
            if ($id === (string) $user['id']) {
                throw new \App\Support\HttpError(t('admin.error.self_role'), 422);
            }
            AdminService::setRole($id, ($input['role'] ?? 'user') === 'admin' ? 'admin' : 'user');
            return ['ok' => true, 'message' => t('admin.flash.role_updated'), 'redirect' => $detailBack('users')];
        case 'user_status':
            AdminService::setStatus($id, ($input['status'] ?? '1') === '1');
            return ['ok' => true, 'message' => t('admin.flash.status_updated'), 'redirect' => $detailBack('users')];
        case 'user_password':
            $password = (string) ($input['password'] ?? '');
            if (strlen($password) < 8) {
                throw new \App\Support\HttpError(t('admin.error.password_min'), 422);
            }
            UserService::updatePassword($id, $password);
            Auth::revokeOtherTokens($id);
            return ['ok' => true, 'message' => t('admin.flash.password_reset'), 'redirect' => $detailBack('users')];
        case 'user_clear_key':
            UserService::deleteApiKey($id);
            return ['ok' => true, 'message' => t('admin.flash.key_cleared'), 'redirect' => $detailBack('users')];
        case 'user_delete':
            if ($id === (string) $user['id']) {
                throw new \App\Support\HttpError(t('admin.error.self_delete'), 422);
            }
            AdminService::deleteUser($id);
            return $ok(t('admin.flash.user_deleted'), 'users');
        case 'session_delete':
            AdminService::deleteSession($id);
            return $ok(t('admin.flash.session_deleted'), 'sessions');
        case 'share_revoke':
            ShareService::setRevoked($id, true);
            return ['ok' => true, 'message' => t('admin.flash.share_revoked'), 'redirect' => admin_url([
                'page' => $back === 'shares' ? 'shares' : 'dashboard',
            ])];
        case 'share_restore':
            ShareService::setRevoked($id, false);
            return $ok(t('admin.flash.share_restored'), 'shares');
        case 'share_delete':
            ShareService::delete($id);
            return $ok(t('admin.flash.share_deleted'), 'shares');
        case 'settings_save':
            $fields = [
                'site_name' => mb_substr(trim((string) ($input['site_name'] ?? '')), 0, 64),
                'announcement' => mb_substr(trim((string) ($input['announcement'] ?? '')), 0, 2000),
                'allow_register' => isset($input['allow_register']) ? '1' : '0',
                'max_upload_mb' => (string) max(1, min(512, (int) ($input['max_upload_mb'] ?? 64))),
                'max_sessions_per_user' => (string) max(0, (int) ($input['max_sessions_per_user'] ?? 0)),
                'api_base_url' => rtrim(trim((string) ($input['api_base_url'] ?? '')), '/'),
                'price_cache_hit' => (string) max(0, (float) ($input['price_cache_hit'] ?? 0.02)),
                'price_cache_miss' => (string) max(0, (float) ($input['price_cache_miss'] ?? 1)),
                'price_output' => (string) max(0, (float) ($input['price_output'] ?? 4)),
                'max_context' => (string) max(1, (int) ($input['max_context'] ?? 128000)),
                'message_page_size' => (string) max(1, min(50, (int) ($input['message_page_size'] ?? 10))),
                'share_page_size' => (string) max(1, min(100, (int) ($input['share_page_size'] ?? 20))),
                'session_page_size' => (string) max(1, min(100, (int) ($input['session_page_size'] ?? 20))),
                'outline_page_size' => (string) max(1, min(100, (int) ($input['outline_page_size'] ?? 20))),
            ];
            if ($fields['site_name'] === '') {
                throw new \App\Support\HttpError(t('admin.error.site_name'), 422);
            }
            foreach ($fields as $key => $value) {
                SiteSettings::set($key, $value);
            }
            return $ok(t('admin.flash.settings_saved'), 'settings');
        case 'settings_fetch_context':
            $key = trim((string) ($user['api_key'] ?? ''));
            if ($key === '') {
                $key = (string) Database::pdo()->query(
                    "SELECT api_key FROM users WHERE api_key IS NOT NULL AND api_key <> '' ORDER BY updated_ms DESC LIMIT 1"
                )->fetchColumn();
            }
            if ($key === '') {
                throw new \App\Support\HttpError(t('admin.error.api_key_required'), 422);
            }
            $context = DeepSeekClient::fetchContextWindow($key);
            SiteSettings::set('max_context', (string) $context);
            return $ok(t('admin.flash.context_fetched', ['value' => number_format($context)]), 'settings');
        default:
            throw new \App\Support\HttpError(t('admin.flash.unknown'), 400);
    }
}

/** 后台 JSON 接口：写操作与会话消息分页。 */
function admin_api(array $segments, array $user): never
{
    $resource = (string) ($segments[1] ?? '');
    if ($resource === 'action' && Request::method() === 'POST') {
        $body = Request::json();
        if (!hash_equals((string) $user['csrf_token'], (string) ($body['csrf'] ?? ''))) {
            Response::error(t('admin.flash.csrf'), 419);
        }
        try {
            Response::json(admin_run_action((string) ($body['action'] ?? ''), $body, $user));
        } catch (\App\Support\HttpError $error) {
            Response::error($error->getMessage(), $error->status);
        }
    }
    if ($resource === 'sessions' && Request::method() === 'GET' && ($segments[3] ?? '') === 'messages') {
        $session = AdminService::getSession((string) ($segments[2] ?? ''));
        if ($session === null) {
            Response::error(t('admin.flash.session_not_found'), 404);
        }
        $limit = (int) (Request::query('limit') ?? SiteSettings::get('session_page_size', '20'));
        $limit = max(1, min(100, $limit));
        $after = (string) (Request::query('after') ?? '');
        Response::json(ShareService::page(
            is_array($session['data'] ?? null) ? $session['data'] : [],
            $limit,
            $after
        ));
    }
    Response::error('接口不存在', 404);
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

$user = Auth::user();
$isAdmin = $user !== null && $user['role'] === 'admin';

/* ---------------------------------------------------------------- 登录 / 退出 */

if (Request::method() === 'POST' && ($_POST['action'] ?? '') === 'login') {
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $ip = Request::ip();
    try {
        Captcha::verify(
            isset($_POST['captcha_id']) ? (string) $_POST['captcha_id'] : '',
            isset($_POST['captcha_code']) ? (string) $_POST['captcha_code'] : ''
        );
        UserService::checkLoginAllowed($username, $ip);
        $row = $username === '' ? null : UserService::findByUsername($username);
        if ($row === null || !password_verify($password, (string) $row['password_hash'])) {
            UserService::recordLoginFailure($username, $ip);
            admin_redirect('login', null, t('admin.flash.bad_credentials'));
        }
        if ((string) $row['role'] !== 'admin') {
            admin_redirect('login', null, t('admin.flash.no_permission'));
        }
        if ((int) $row['status'] !== 1) {
            admin_redirect('login', null, t('admin.flash.disabled'));
        }
        UserService::clearLoginFailures($username, $ip);
        Auth::login((string) $row['id']);
        admin_redirect('dashboard', t('admin.flash.login_success'));
    } catch (\App\Support\HttpError $error) {
        admin_redirect('login', null, $error->getMessage());
    }
}

if (!$isAdmin) {
    $flashError = isset($_GET['err']) ? (string) $_GET['err'] : null;
    $captcha = Captcha::generate(Request::ip());
    require __DIR__ . '/pages/login.php';
    exit;
}

/* ---------------------------------------------------------------- 路径路由与 JSON 接口 */

// /admin/sessions/{id}、/admin/users/{id} 等路径直接映射到页面；API 交给 admin_api
$adminPath = trim(substr(Request::path(), strlen('/admin')), '/');
$segments = $adminPath === '' ? [] : explode('/', $adminPath);
if (($segments[0] ?? '') === 'api') {
    admin_api($segments, $user);
}

// 非 JS 环境仍可提交表单：走同一套动作处理，然后重定向回来源页
if (Request::method() === 'POST' && ($_POST['action'] ?? '') !== 'login') {
    if (!hash_equals((string) $user['csrf_token'], (string) ($_POST['csrf'] ?? ''))) {
        admin_redirect('dashboard', null, t('admin.flash.csrf'));
    }
    try {
        $result = admin_run_action((string) ($_POST['action'] ?? ''), $_POST, $user);
        header('Location: ' . (string) ($result['redirect'] ?? admin_url()));
        exit;
    } catch (\App\Support\HttpError $error) {
        admin_redirect('dashboard', null, $error->getMessage());
    }
}

/* ---------------------------------------------------------------- CSV 导出 */

$export = (string) ($_GET['export'] ?? '');
if ($export !== '') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $export . '-' . date('Ymd-His') . '.csv"');
    $out = fopen('php://output', 'wb');
    fwrite($out, "\xEF\xBB\xBF");
    if ($export === 'users') {
        fputcsv($out, ['ID', t('admin.common.username'), t('admin.common.role'), t('admin.common.status'), 'API Key', t('admin.common.sessions'), t('admin.common.created'), t('admin.common.last_login')]);
        foreach (AdminService::listUsers((string) ($_GET['q'] ?? ''), 1, 10000)['rows'] as $row) {
            fputcsv($out, [
                $row['id'], $row['username'], $row['role'], (int) $row['status'] === 1 ? t('admin.common.enabled') : t('admin.common.disabled'),
                $row['api_key'] ?? '', (int) $row['sessions_count'],
                fmt_ms((int) $row['created_ms']), fmt_ms($row['last_login_ms'] !== null ? (int) $row['last_login_ms'] : null),
            ]);
        }
    }
    fclose($out);
    exit;
}

/* ---------------------------------------------------------------- 页面数据 */

$page = 'dashboard';
$detailId = '';
switch ($segments[0] ?? '') {
    case 'users':
        $page = isset($segments[1]) ? 'user' : 'users';
        $detailId = (string) ($segments[1] ?? '');
        break;
    case 'sessions':
        $page = isset($segments[1]) ? 'session' : 'sessions';
        $detailId = (string) ($segments[1] ?? '');
        break;
    case 'shares':
        $page = 'shares';
        break;
    case 'settings':
        $page = 'settings';
        break;
    default:
        // 兼容旧链接 /admin/?page=session&id=...
        $legacy = (string) ($_GET['page'] ?? '');
        if (in_array($legacy, ['users', 'user', 'sessions', 'session', 'shares', 'settings'], true)) {
            $page = $legacy;
            $detailId = (string) ($_GET['id'] ?? '');
        }
}
$pageNo = max(1, (int) ($_GET['p'] ?? 1));
$q = trim((string) ($_GET['q'] ?? ''));

$data = [];
switch ($page) {
    case 'dashboard':
        $data = ['stats' => AdminService::stats()];
        break;
    case 'users':
        $data = ['list' => AdminService::listUsers($q, $pageNo, ADMIN_PER_PAGE)];
        break;
    case 'user':
        $detail = AdminService::userDetail($detailId);
        if ($detail === null) {
            admin_redirect('users', null, t('admin.flash.user_not_found'));
        }
        $data = ['detail' => $detail];
        break;
    case 'sessions':
        $data = ['list' => AdminService::listSessions($q, $pageNo, ADMIN_PER_PAGE)];
        break;
    case 'session':
        $session = AdminService::getSession($detailId);
        if ($session === null) {
            admin_redirect('sessions', null, t('admin.flash.session_not_found'));
        }
        $sessionPageSize = max(1, min(100, (int) SiteSettings::get('session_page_size', '20')));
        $data = [
            'session' => $session,
            'sessionPage' => ShareService::page(
                is_array($session['data'] ?? null) ? $session['data'] : [],
                $sessionPageSize
            ),
            'sessionPageSize' => $sessionPageSize,
        ];
        break;
    case 'shares':
        $data = ['list' => ShareService::listAll($q, $pageNo, ADMIN_PER_PAGE)];
        break;
    case 'settings':
        $data = ['settings' => SiteSettings::all()];
        break;
}

$titles = [
    'dashboard' => t('admin.page.dashboard'),
    'users' => t('admin.page.users'),
    'user' => t('admin.page.user'),
    'sessions' => t('admin.page.sessions'),
    'session' => t('admin.page.session'),
    'shares' => t('admin.page.shares'),
    'settings' => t('admin.page.settings'),
];
$title = $titles[$page];
$ok = isset($_GET['ok']) ? (string) $_GET['ok'] : null;
$error = isset($_GET['err']) ? (string) $_GET['err'] : null;
extract($data);

// 侧边栏切换时只返回内容片段，前端无刷新替换
if (($_SERVER['HTTP_X_ADMIN_PARTIAL'] ?? '') === '1') {
    if ($ok !== null) {
        echo '<div class="flash ok">' . e($ok) . '</div>';
    }
    if ($error !== null) {
        echo '<div class="flash error">' . e($error) . '</div>';
    }
    require __DIR__ . '/pages/' . $page . '.php';
    exit;
}

require __DIR__ . '/pages/layout.php';
