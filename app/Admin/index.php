<?php
declare(strict_types=1);

use App\Admin\AdminApi;
use App\Admin\AdminAction;
use App\Admin\AdminExport;
use App\Bootstrap;
use App\Services\AdminService;
use App\Services\DownloadService;
use App\Services\Captcha;
use App\Services\ShareService;
use App\Services\SiteSettings;
use App\Services\UserService;
use App\Support\Auth;
use App\Support\Request;

require_once dirname(__DIR__, 2) . '/app/Bootstrap.php';
require_once __DIR__ . '/helpers.php';
Bootstrap::boot();
\App\Support\Lang::setLocale(($_COOKIE['dsw_locale'] ?? '') === 'en-US' ? 'en-US' : 'zh-CN');

const ADMIN_PER_PAGE = 20;

$user = Auth::user();
$isAdmin = $user !== null && $user['role'] === 'admin';

/* ---------------------------------------------------------------- 登录 */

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

/* ---------------------------------------------------------------- 路由与接口 */

// /admin/sessions/{id}、/admin/users/{id} 等路径直接映射到页面
$adminPath = trim(substr(Request::path(), strlen('/admin')), '/');
$segments = $adminPath === '' ? [] : explode('/', $adminPath);
if (($segments[0] ?? '') === 'api') {
    AdminApi::handle($segments, $user);
}

// 非 JS 环境仍可提交表单：走同一套动作处理，然后重定向回来源页
if (Request::method() === 'POST' && ($_POST['action'] ?? '') !== 'login') {
    if (!hash_equals((string) $user['csrf_token'], (string) ($_POST['csrf'] ?? ''))) {
        admin_redirect('dashboard', null, t('admin.flash.csrf'));
    }
    try {
        $result = AdminAction::run((string) ($_POST['action'] ?? ''), $_POST, $user);
        header('Location: ' . (string) ($result['redirect'] ?? admin_url()));
        exit;
    } catch (\App\Support\HttpError $error) {
        admin_redirect('dashboard', null, $error->getMessage());
    }
}

$q = trim((string) ($_GET['q'] ?? ''));

/* ---------------------------------------------------------------- CSV 导出 */

if (($_GET['export'] ?? '') === 'users') {
    AdminExport::users($q);
}

/* ---------------------------------------------------------------- 页面数据 */

$page = 'dashboard';
$detailId = '';
$canonical = null;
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
    case 'downloads':
        $page = 'downloads';
        break;
    case 'download-platforms':
        $page = 'download_platforms';
        break;
    default:
        // 兼容旧链接 /admin/?page=session&id=...
        $legacy = (string) ($_GET['page'] ?? '');
        if (in_array($legacy, ['users', 'user', 'sessions', 'session', 'shares', 'settings', 'downloads', 'download_platforms'], true)) {
            $page = $legacy;
            $detailId = (string) ($_GET['id'] ?? '');
            $canonical = admin_url([
                'page' => $page,
                'id' => $detailId,
                'q' => $q,
                'p' => (string) ($_GET['p'] ?? ''),
                'sp' => (string) ($_GET['sp'] ?? ''),
                'fp' => (string) ($_GET['fp'] ?? ''),
            ]);
        }
}

// 旧版 ?page= 链接统一跳到路径地址，保证地址栏只有一种形式
if ($canonical !== null && Request::method() === 'GET') {
    header('Location: ' . $canonical);
    exit;
}

$pageNo = max(1, (int) ($_GET['p'] ?? 1));
$data = [];
switch ($page) {
    case 'dashboard':
        $data = ['stats' => AdminService::stats()];
        break;
    case 'users':
        $data = ['list' => AdminService::listUsers($q, $pageNo, ADMIN_PER_PAGE)];
        break;
    case 'user':
        $detail = AdminService::userDetail(
            $detailId,
            max(1, (int) ($_GET['sp'] ?? 1)),
            max(1, (int) ($_GET['fp'] ?? 1)),
            ADMIN_PER_PAGE
        );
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
    case 'downloads':
        $data = [
            'platforms' => DownloadService::platforms(),
            'list' => DownloadService::pageVersions($pageNo, ADMIN_PER_PAGE),
        ];
        break;
    case 'download_platforms':
        $data = [
            'list' => DownloadService::pagePlatforms($pageNo, ADMIN_PER_PAGE),
            'counts' => DownloadService::platformCounts(),
        ];
        break;
}

$pageMeta = [
    'dashboard' => ['admin.page.dashboard', 'admin.page.dashboard_desc'],
    'users' => ['admin.page.users', 'admin.page.users_desc'],
    'user' => ['admin.page.user', 'admin.page.user_desc'],
    'sessions' => ['admin.page.sessions', 'admin.page.sessions_desc'],
    'session' => ['admin.page.session', 'admin.page.session_desc'],
    'shares' => ['admin.page.shares', 'admin.page.shares_desc'],
    'settings' => ['admin.page.settings', 'admin.page.settings_desc'],
    'downloads' => ['admin.page.downloads', 'admin.page.downloads_desc'],
    'download_platforms' => ['admin.page.download_platforms', 'admin.page.download_platforms_desc'],
];
[$titleKey, $descKey] = $pageMeta[$page];
$title = t($titleKey);
$description = t($descKey);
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
