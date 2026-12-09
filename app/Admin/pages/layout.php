<?php
/** @var string $title */
/** @var string $page */
/** @var array $user */
/** @var array $data */
/** @var string|null $ok */
/** @var string|null $error */
$nav = [
    'dashboard' => t('admin.nav.dashboard'),
    'users' => t('admin.nav.users'),
    'sessions' => t('admin.nav.sessions'),
    'shares' => t('admin.nav.shares'),
    'settings' => t('admin.nav.settings'),
];
$active = static fn (string $key): bool => $page === $key
    || ($page === 'session' && $key === 'sessions')
    || ($page === 'user' && $key === 'users');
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
</head>
<body>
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
                        aria-label="<?= e(t('admin.page.dashboard')) ?>" aria-controls="admin-side-slot">
                    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                        <rect x="1.75" y="2.75" width="12.5" height="10.5" rx="2.25"
                              stroke="currentColor" stroke-width="1.2"/>
                        <path d="M6.25 2.75v10.5" stroke="currentColor" stroke-width="1.2"/>
                    </svg>
                </button>
            </div>
            <nav>
                <?php foreach ($nav as $key => $label): ?>
                    <a class="nav<?= $active($key) ? ' active' : '' ?>" data-page="<?= e($key) ?>"
                       href="<?= e(admin_url(['page' => $key])) ?>"><?= e($label) ?></a>
                <?php endforeach; ?>
            </nav>
            <div class="side-foot">
                <div class="user-chip">
                    <span class="avatar"><?= e(mb_substr((string) $user['username'], 0, 1)) ?></span>
                    <span class="who"><?= e($user['username']) ?></span>
                </div>
                <div class="side-links">
                    <a class="link" href="/" target="_blank" rel="noopener"><?= e(t('admin.open_site')) ?></a>
                    <form method="post" data-api>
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
                        aria-label="<?= e(t('admin.page.dashboard')) ?>" aria-controls="admin-side-slot">
                    <svg width="18" height="18" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                        <rect x="1.75" y="2.75" width="12.5" height="10.5" rx="2.25"
                              stroke="currentColor" stroke-width="1.2"/>
                        <path d="M6.25 2.75v10.5" stroke="currentColor" stroke-width="1.2"/>
                    </svg>
                </button>
                <h1 id="admin-title"><?= e($title) ?></h1>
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
(function () {
    var csrf = (document.querySelector('meta[name="admin-csrf"]') || {}).content || '';
    var mask = document.getElementById('confirm-modal');
    var text = document.getElementById('confirm-text');
    var ok = mask.querySelector('[data-confirm-ok]');
    var cancel = mask.querySelector('[data-confirm-cancel]');
    var toastEl = document.getElementById('admin-toast');
    var toastTimer = 0;
    var pending = null;
    var busy = false;

    /* ------------------------------------------------------------ 轻量提示 */
    function toast(message, type) {
        if (!message) { return; }
        toastEl.textContent = message;
        toastEl.className = 'admin-toast ' + (type === 'error' ? 'error' : 'ok');
        toastEl.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { toastEl.hidden = true; }, 2600);
    }
    window.adminToast = toast;

    /* ------------------------------------------------------------ 确认弹窗 */
    function closeConfirm() {
        mask.hidden = true;
        pending = null;
    }
    function openConfirm(form) {
        text.textContent = form.getAttribute('data-confirm') || mask.getAttribute('data-default') || '';
        mask.hidden = false;
        ok.focus();
        pending = form;
    }
    ok.addEventListener('click', function () {
        var form = pending;
        closeConfirm();
        if (form) { submitForm(form); }
    });
    cancel.addEventListener('click', closeConfirm);
    mask.addEventListener('click', function (event) {
        if (event.target === mask) { closeConfirm(); }
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && !mask.hidden) { closeConfirm(); }
    });

    /* ------------------------------------------------------------ 表单统一走 JSON API */
    function formPayload(form) {
        var data = new FormData(form);
        var body = { csrf: csrf };
        // 未勾选的复选框不会进入 FormData，后端用 isset 判断即可
        data.forEach(function (value, key) { body[key] = value; });
        return body;
    }

    function submitForm(form) {
        if (busy) { return; }
        busy = true;
        var buttons = form.querySelectorAll('button');
        buttons.forEach(function (button) { button.disabled = true; });
        fetch('/admin/api/action', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(formPayload(form))
        })
            .then(function (response) {
                return response.json().catch(function () { return {}; }).then(function (data) {
                    if (!response.ok) {
                        var message = data && data.error ? data.error.message : 'HTTP ' + response.status;
                        throw new Error(message);
                    }
                    return data;
                });
            })
            .then(function (data) {
                if (data.message) { toast(data.message, 'ok'); }
                if (data.reload) {
                    window.location.href = data.redirect || '/admin/';
                    return;
                }
                var target = data.redirect || (location.pathname + location.search);
                var current = location.pathname + location.search;
                navigate(target, target !== current);
            })
            .catch(function (error) {
                toast(error.message || 'Error', 'error');
            })
            .finally(function () {
                busy = false;
                buttons.forEach(function (button) { button.disabled = false; });
            });
    }
    window.adminSubmitForm = submitForm;

    function bindForms() {
        document.querySelectorAll('#admin-content form, .side form').forEach(function (form) {
            if (form.dataset.bound === '1') { return; }
            form.dataset.bound = '1';
            form.addEventListener('submit', function (event) {
                event.preventDefault();
                if ((form.getAttribute('method') || 'get').toLowerCase() === 'get') {
                    // 搜索表单：拼出路径 + 查询串后走局部刷新
                    var url = new URL(form.getAttribute('action') || location.href, location.origin);
                    new FormData(form).forEach(function (value, key) {
                        if (key === 'page') { return; }
                        url.searchParams.set(key, value);
                    });
                    navigate(url.pathname + url.search, true);
                    return;
                }
                if (form.getAttribute('data-confirm')) {
                    openConfirm(form);
                } else {
                    submitForm(form);
                }
            });
        });
    }

    /* ------------------------------------------------------------ 路径路由与局部刷新 */
    var content = document.getElementById('admin-content');
    var title = document.getElementById('admin-title');
    var titles = <?= json_encode([
        'dashboard' => t('admin.page.dashboard'),
        'users' => t('admin.page.users'),
        'user' => t('admin.page.user'),
        'sessions' => t('admin.page.sessions'),
        'session' => t('admin.page.session'),
        'shares' => t('admin.page.shares'),
        'settings' => t('admin.page.settings'),
    ], JSON_UNESCAPED_UNICODE) ?>;
    var fallbackTitle = <?= json_encode(t('admin.page.dashboard'), JSON_UNESCAPED_UNICODE) ?>;

    function pageKeyFromUrl(href) {
        var path = new URL(href, location.origin).pathname.replace(/\/+$/, '');
        if (/^\/admin\/users\/[^/]+$/.test(path)) { return 'user'; }
        if (path === '/admin/users') { return 'users'; }
        if (/^\/admin\/sessions\/[^/]+$/.test(path)) { return 'session'; }
        if (path === '/admin/sessions') { return 'sessions'; }
        if (path === '/admin/shares') { return 'shares'; }
        if (path === '/admin/settings') { return 'settings'; }
        return 'dashboard';
    }

    function markActive(href) {
        var page = pageKeyFromUrl(href);
        document.querySelectorAll('.nav').forEach(function (link) {
            var key = link.getAttribute('data-page');
            var match = key === page || (page === 'session' && key === 'sessions') || (page === 'user' && key === 'users');
            link.classList.toggle('active', match);
        });
        title.textContent = titles[page] || fallbackTitle;
    }

    function initSessionPreview() {
        var preview = document.getElementById('admin-session-preview');
        if (!preview || preview.dataset.bound === '1') { return; }
        preview.dataset.bound = '1';
        var list = document.getElementById('admin-session-messages');
        var more = document.getElementById('admin-session-more');
        var loading = false;

        function append(message) {
            var row = document.createElement('div');
            row.className = 'sp-row ' + (message.role === 'user' ? 'sp-user' : 'sp-assistant');
            if (message.role === 'user') {
                var bubble = document.createElement('div');
                bubble.className = 'sp-bubble';
                if (message.content) {
                    var body = document.createElement('div');
                    body.className = 'sp-text';
                    body.textContent = message.content;
                    bubble.appendChild(body);
                }
                (message.files || []).forEach(function (file) {
                    var chip = document.createElement('span');
                    chip.className = 'sp-file';
                    chip.textContent = (file.name || '') + (file.size ? ' · ' + file.size + ' B' : '');
                    bubble.appendChild(chip);
                });
                row.appendChild(bubble);
            } else {
                var answer = document.createElement('div');
                answer.className = 'sp-text sp-assistant-text';
                answer.textContent = message.text || '';
                row.appendChild(answer);
            }
            list.appendChild(row);
        }

        function next() {
            if (loading || preview.dataset.hasMore !== '1') { return; }
            loading = true;
            more.disabled = true;
            var url = '/admin/api/sessions/' + encodeURIComponent(preview.dataset.sessionId) +
                '/messages?limit=' + encodeURIComponent(preview.dataset.pageSize) +
                '&after=' + encodeURIComponent(preview.dataset.cursor || '');
            fetch(url, { credentials: 'same-origin' })
                .then(function (response) {
                    if (!response.ok) { throw new Error('HTTP ' + response.status); }
                    return response.json();
                })
                .then(function (data) {
                    (data.messages || []).forEach(append);
                    preview.dataset.hasMore = data.hasMore ? '1' : '0';
                    preview.dataset.cursor = data.nextCursor || '';
                    more.hidden = !data.hasMore;
                    if (data.hasMore) { observer.observe(more); } else { observer.disconnect(); }
                })
                .catch(function () { toast('加载失败', 'error'); })
                .finally(function () {
                    loading = false;
                    more.disabled = false;
                });
        }

        var observer = new IntersectionObserver(function (entries) {
            if (entries.some(function (entry) { return entry.isIntersecting; })) { next(); }
        }, { rootMargin: '200px' });

        more.addEventListener('click', next);
        if (preview.dataset.hasMore === '1') {
            more.hidden = false;
            observer.observe(more);
        }
    }
    window.initAdminSessionPreview = initSessionPreview;

    function bindLinks() {
        document.querySelectorAll('.nav, #admin-content a[href*="/admin/"]').forEach(function (link) {
            if (!link.href || link.dataset.navBound === '1' || link.target === '_blank' || link.href.indexOf('export=') !== -1) {
                return;
            }
            link.dataset.navBound = '1';
            link.addEventListener('click', function (event) {
                if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) {
                    return;
                }
                event.preventDefault();
                navigate(link.href, true);
            });
        });
    }

    function navigate(href, push) {
        var url = new URL(href, location.origin);
        if (url.pathname === location.pathname && url.search === location.search && !push) {
            // 同一页面重复刷新时也保留滚动位置
        }
        // 先切换高亮，再加载内容：点击后侧栏立即响应，不等接口返回
        markActive(href);
        content.classList.add('loading');
        fetch(url.pathname + url.search, { headers: { 'X-Admin-Partial': '1' }, credentials: 'same-origin' })
            .then(function (response) {
                if (!response.ok) { throw new Error('HTTP ' + response.status); }
                return response.text();
            })
            .then(function (html) {
                content.innerHTML = html;
                bindForms();
                bindLinks();
                initSessionPreview();
                if (push) {
                    history.pushState({ admin: true }, '', url.pathname + url.search);
                }
                window.scrollTo(0, 0);
                if (window.closeAdminSider) { window.closeAdminSider(); }
            })
            .catch(function () { location.href = url.pathname + url.search; })
            .finally(function () { content.classList.remove('loading'); });
    }
    window.adminNavigate = navigate;

    bindForms();
    bindLinks();
    initSessionPreview();

    window.addEventListener('popstate', function () {
        if (location.pathname.indexOf('/admin') === 0) {
            navigate(location.href, false);
        }
    });

    // 兼容旧版带 ok/err 的跳转：提示后清理地址栏，避免刷新重复提示
    var legacy = new URLSearchParams(location.search);
    if (legacy.get('ok')) { toast(legacy.get('ok'), 'ok'); }
    if (legacy.get('err')) { toast(legacy.get('err'), 'error'); }
    if (legacy.get('ok') || legacy.get('err')) {
        legacy.delete('ok');
        legacy.delete('err');
        var rest = legacy.toString();
        history.replaceState(null, '', location.pathname + (rest ? '?' + rest : ''));
    }

    /* ------------------------------------------------------------ 侧边栏：与聊天页一致 */
    var root = document.documentElement;
    var slot = document.getElementById('admin-side-slot');
    var sideMask = document.getElementById('admin-side-mask');
    var toggle = document.getElementById('admin-side-toggle');
    var collapse = document.getElementById('admin-side-collapse');
    if (!slot || !toggle) { return; }
    var mobile = window.matchMedia('(max-width: 860px)');

    function openMobile() { root.setAttribute('data-mobile-sider', 'open'); }
    function closeMobile() { root.removeAttribute('data-mobile-sider'); }
    window.closeAdminSider = closeMobile;

    function toggleSider() {
        if (mobile.matches) {
            if (root.getAttribute('data-mobile-sider') === 'open') { closeMobile(); } else { openMobile(); }
            return;
        }
        var collapsed = root.getAttribute('data-sider') === 'collapsed';
        var next = collapsed ? 'open' : 'collapsed';
        root.setAttribute('data-sider', next);
        try { localStorage.setItem('ds-admin-sider', next); } catch (e) {}
    }
    toggle.addEventListener('click', toggleSider);
    if (collapse) { collapse.addEventListener('click', toggleSider); }
    if (sideMask) { sideMask.addEventListener('click', closeMobile); }
    mobile.addEventListener('change', closeMobile);
})();
</script>
</body>
</html>
