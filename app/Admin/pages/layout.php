<?php
/** @var string $title */
/** @var string $description */
/** @var string $page */
/** @var array $user */
/** @var string|null $ok */
/** @var string|null $error */
$navGroups = [
    t('admin.nav.group.overview') => ['dashboard'],
    t('admin.nav.group.content') => ['sessions', 'shares'],
    t('admin.nav.group.users') => ['users'],
    t('admin.nav.group.system') => ['settings', 'downloads', 'download_platforms'],
];
$navLabels = [
    'dashboard' => t('admin.nav.dashboard'),
    'users' => t('admin.nav.users'),
    'sessions' => t('admin.nav.sessions'),
    'shares' => t('admin.nav.shares'),
    'settings' => t('admin.nav.settings'),
    'downloads' => t('admin.nav.downloads'),
    'download_platforms' => t('admin.nav.download_platforms'),
];
$active = static fn (string $key): bool => $page === $key
    || ($page === 'session' && $key === 'sessions')
    || ($page === 'user' && $key === 'users');
$currentGroup = '';
foreach ($navGroups as $groupLabel => $keys) {
    foreach ($keys as $key) {
        if ($active($key)) {
            $currentGroup = $groupLabel;
        }
    }
}
$pageTitles = [
    'dashboard' => t('admin.page.dashboard'),
    'users' => t('admin.page.users'),
    'user' => t('admin.page.user'),
    'sessions' => t('admin.page.sessions'),
    'session' => t('admin.page.session'),
    'shares' => t('admin.page.shares'),
    'settings' => t('admin.page.settings'),
    'downloads' => t('admin.page.downloads'),
    'download_platforms' => t('admin.page.download_platforms'),
];
$pageDescriptions = [
    'dashboard' => t('admin.page.dashboard_desc'),
    'users' => t('admin.page.users_desc'),
    'user' => t('admin.page.user_desc'),
    'sessions' => t('admin.page.sessions_desc'),
    'session' => t('admin.page.session_desc'),
    'shares' => t('admin.page.shares_desc'),
    'settings' => t('admin.page.settings_desc'),
    'downloads' => t('admin.page.downloads_desc'),
    'download_platforms' => t('admin.page.download_platforms_desc'),
];
$pageGroups = [];
foreach ($navGroups as $groupLabel => $keys) {
    foreach ($keys as $key) {
        $pageGroups[$key] = $groupLabel;
    }
}
$pageGroups['session'] = $pageGroups['sessions'];
$pageGroups['user'] = $pageGroups['users'];
?>
<!doctype html>
<html lang="<?= admin_locale() === 'en-US' ? 'en' : 'zh-CN' ?>" data-locale="<?= e(admin_locale()) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="admin-csrf" content="<?= e($user['csrf_token']) ?>">
    <title><?= e($title) ?> - <?= e(\App\Support\Lang::siteName()) ?></title>
    <script>
    /* 首屏前按站点设置应用明暗与语言，避免闪烁 */
    (function () {
        try {
            var pref = localStorage.getItem('chat-demo:theme-preference');
            var dark = window.matchMedia('(prefers-color-scheme: dark)').matches;
            var theme = pref === 'dark' || (pref !== 'light' && dark) ? 'dark' : 'light';
            document.documentElement.setAttribute('data-theme', theme);
            var saved = localStorage.getItem('chat-demo:locale');
            var locale = saved ? (saved === 'en-US' ? 'en-US' : 'zh-CN') : ((navigator.language || 'zh').toLowerCase().indexOf('zh') === 0 ? 'zh-CN' : 'en-US');
            document.documentElement.setAttribute('data-locale', locale);
            // 侧边栏收起状态要在首屏前生效，避免展开后再收起的闪动
            if (localStorage.getItem('ds-admin-sider') === 'collapsed') {
                document.documentElement.setAttribute('data-sider', 'collapsed');
            }
            if (locale !== <?= json_encode(admin_locale()) ?>) {
                document.cookie = 'dsw_locale=' + locale + '; path=/; max-age=31536000; samesite=lax';
                if (!sessionStorage.getItem('ds-admin-locale-sync')) {
                    sessionStorage.setItem('ds-admin-locale-sync', '1');
                    location.reload();
                    return;
                }
            }
        } catch (e) {}
    })();
    </script>
    <link rel="stylesheet" href="/static/site/ui.css?v=<?= (int) @filemtime(dirname(__DIR__, 3) . '/static/site/ui.css') ?>">
    <link rel="stylesheet" href="/static/site/admin.css?v=<?= (int) @filemtime(dirname(__DIR__, 3) . '/static/site/admin.css') ?>">
</head>
<body class="admin-body">
<div class="shell">
    <div class="side-mask" id="admin-side-mask"></div>
    <div class="side-slot" id="admin-side-slot">
        <aside class="side">
            <div class="side-top">
                <a class="side-brand" href="/admin/">
                    <img class="side-logo" src="/static/site/favicon.png" alt="" width="22" height="22">
                    <span class="side-brand-text"><?= e(\App\Support\Lang::siteName()) ?></span>
                </a>
                <button class="side-collapse" id="admin-side-collapse" type="button"
                        aria-label="<?= e(t('admin.nav.toggle')) ?>" aria-controls="admin-side-slot">
                    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                        <rect x="1.75" y="2.75" width="12.5" height="10.5" rx="2.25"
                              stroke="currentColor" stroke-width="1.2"/>
                        <path d="M6.25 2.75v10.5" stroke="currentColor" stroke-width="1.2"/>
                    </svg>
                </button>
            </div>
            <nav class="side-nav">
                <?php foreach ($navGroups as $groupLabel => $keys): ?>
                    <div class="nav-group">
                        <div class="nav-group-title"><?= e($groupLabel) ?></div>
                        <?php foreach ($keys as $key): ?>
                            <a class="nav<?= $active($key) ? ' active' : '' ?>" data-page="<?= e($key) ?>"
                               href="<?= e(admin_url(['page' => $key])) ?>"><?= e($navLabels[$key]) ?></a>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </nav>
            <div class="side-foot">
                <div class="user-chip">
                    <span class="avatar"><?= e(mb_substr((string) $user['username'], 0, 1)) ?></span>
                    <span class="who"><?= e($user['username']) ?></span>
                </div>
                <div class="side-links">
                    <a class="link" href="/" target="_blank" rel="noopener"><?= e(t('admin.open_site')) ?></a>
                    <form method="post">
                        <input type="hidden" name="action" value="logout">
                        <input type="hidden" name="csrf" value="<?= e($user['csrf_token']) ?>">
                        <button class="link danger" type="submit"><?= e(t('admin.logout')) ?></button>
                    </form>
                </div>
            </div>
        </aside>
    </div>
    <main class="main">
        <header class="topbar">
            <div class="topbar-left">
                <button class="side-toggle" id="admin-side-toggle" type="button"
                        aria-label="<?= e(t('admin.nav.toggle')) ?>" aria-controls="admin-side-slot">
                    <svg width="18" height="18" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                        <rect x="1.75" y="2.75" width="12.5" height="10.5" rx="2.25"
                              stroke="currentColor" stroke-width="1.2"/>
                        <path d="M6.25 2.75v10.5" stroke="currentColor" stroke-width="1.2"/>
                    </svg>
                </button>
                <div class="topbar-heading">
                    <span class="topbar-eyebrow" id="admin-group"><?= e($currentGroup) ?></span>
                    <h1 id="admin-title"><?= e($title) ?></h1>
                    <p class="topbar-desc" id="admin-desc"><?= e($description) ?></p>
                </div>
            </div>
        </header>
        <div class="content" id="admin-content">
            <?php if ($ok !== null): ?>
                <div class="flash ok"><?= e($ok) ?></div>
            <?php endif; ?>
            <?php if ($error !== null): ?>
                <div class="flash error"><?= e($error) ?></div>
            <?php endif; ?>
            <?php require __DIR__ . '/' . $page . '.php'; ?>
        </div>
    </main>
</div>
<div class="admin-toast" id="admin-toast" role="status" aria-live="polite" hidden></div>
<div class="modal-mask" id="confirm-modal" data-default="<?= e(t('admin.confirm.default')) ?>" hidden>
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="confirm-title">
        <h2 class="modal-title" id="confirm-title"><?= e(t('admin.confirm.title')) ?></h2>
        <p class="modal-body" id="confirm-text"></p>
        <div class="modal-actions">
            <button class="btn" type="button" data-confirm-cancel><?= e(t('common.cancel')) ?></button>
            <button class="btn primary" type="button" data-confirm-ok><?= e(t('common.confirm')) ?></button>
        </div>
    </div>
</div>
<script>
window.__ADMIN__ = <?= json_encode([
    'siteName' => \App\Support\Lang::siteName(),
    'titles' => $pageTitles,
    'descriptions' => $pageDescriptions,
    'groups' => $pageGroups,
    'fallback' => [
        'title' => t('admin.page.dashboard'),
        'description' => t('admin.page.dashboard_desc'),
        'group' => t('admin.nav.group.overview'),
    ],
    'loadFailed' => t('admin.session.load_failed'),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
</script>
<script src="/static/site/admin.js?v=<?= (int) @filemtime(dirname(__DIR__, 3) . '/static/site/admin.js') ?>"></script>
</body>
</html>
