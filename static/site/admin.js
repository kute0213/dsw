/* 管理后台交互：路径路由、JSON 写操作、toast、会话分页与侧边栏。 */
(function () {
    'use strict';

    var meta = window.__ADMIN__ || {};
    var csrf = (document.querySelector('meta[name="admin-csrf"]') || {}).content || '';
    var content = document.getElementById('admin-content');
    var titleEl = document.getElementById('admin-title');
    var descEl = document.getElementById('admin-desc');
    var groupEl = document.getElementById('admin-group');
    var mask = document.getElementById('confirm-modal');
    var text = document.getElementById('confirm-text');
    var okButton = mask ? mask.querySelector('[data-confirm-ok]') : null;
    var cancelButton = mask ? mask.querySelector('[data-confirm-cancel]') : null;
    var toastEl = document.getElementById('admin-toast');
    var toastTimer = 0;
    var pending = null;
    var busy = false;

    /* ------------------------------------------------------------ 轻量提示 */
    function toast(message, type) {
        if (!message || !toastEl) { return; }
        toastEl.textContent = message;
        toastEl.className = 'admin-toast ' + (type === 'error' ? 'error' : 'ok');
        toastEl.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { toastEl.hidden = true; }, 2600);
    }
    window.adminToast = toast;

    /* ------------------------------------------------------------ 确认弹窗 */
    function closeConfirm() {
        if (!mask) { return; }
        mask.hidden = true;
        pending = null;
    }
    function openConfirm(form) {
        if (!mask) { submitForm(form); return; }
        text.textContent = form.getAttribute('data-confirm') || mask.getAttribute('data-default') || '';
        mask.hidden = false;
        okButton.focus();
        pending = form;
    }
    if (okButton) {
        okButton.addEventListener('click', function () {
            var form = pending;
            closeConfirm();
            if (form) { submitForm(form); }
        });
        cancelButton.addEventListener('click', closeConfirm);
        mask.addEventListener('click', function (event) {
            if (event.target === mask) { closeConfirm(); }
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && !mask.hidden) { closeConfirm(); }
        });
    }

    /* ------------------------------------------------------------ 写操作统一走 JSON API */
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

    /* 文件上传：multipart 表单不能转成 JSON，用 XHR 提交以展示上传进度 */
    function uploadMeter(form) {
        var meter = form.querySelector('[data-upload-progress]');
        if (!meter) {
            meter = document.createElement('div');
            meter.className = 'upload-progress';
            meter.setAttribute('data-upload-progress', '');
            meter.innerHTML = '<div class="upload-progress-track"><div class="upload-progress-fill"></div></div>'
                + '<span class="upload-progress-text"></span>';
            form.appendChild(meter);
        }
        return {
            el: meter,
            fill: meter.querySelector('.upload-progress-fill'),
            text: meter.querySelector('.upload-progress-text')
        };
    }

    function setUploadMeter(meter, percent, label, isError) {
        meter.el.hidden = false;
        meter.el.classList.toggle('error', !!isError);
        meter.fill.style.width = Math.max(0, Math.min(100, percent)) + '%';
        meter.text.textContent = label;
    }

    /* 大文件分片：每片 1MB，绕过服务器的 post_max_size / upload_max_filesize 限制 */
    var UPLOAD_CHUNK_SIZE = 1024 * 1024;

    function uploadId() {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
            return window.crypto.randomUUID();
        }
        var random = '';
        for (var i = 0; i < 4; i += 1) {
            random += Math.random().toString(36).slice(2, 10);
        }
        return random.slice(0, 32);
    }

    function uploadFailed(meter, finish, message) {
        setUploadMeter(meter, 100, message, true);
        toast(message, 'error');
        finish();
    }

    function submitUpload(form) {
        if (busy) { return; }
        busy = true;
        var buttons = form.querySelectorAll('button');
        buttons.forEach(function (button) { button.disabled = true; });
        var meter = uploadMeter(form);
        setUploadMeter(meter, 0, '0%', false);

        var finish = function () {
            busy = false;
            buttons.forEach(function (button) { button.disabled = false; });
        };

        var fileField = form.elements.namedItem('file');
        var file = fileField && fileField.files && fileField.files[0] ? fileField.files[0] : null;
        if (file && file.size > UPLOAD_CHUNK_SIZE) {
            sendChunks(form, file, meter, finish);
            return;
        }

        var xhr = new XMLHttpRequest();
        xhr.open('POST', '/admin/api/downloads');
        xhr.withCredentials = true;
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        xhr.upload.onprogress = function (event) {
            if (!event.lengthComputable || !event.total) { return; }
            var percent = Math.min(99, Math.round(event.loaded / event.total * 100));
            setUploadMeter(meter, percent, percent + '%', false);
        };
        xhr.upload.onload = function () {
            setUploadMeter(meter, 99, '99%', false);
        };
        xhr.onload = function () {
            handleUploadResponse(xhr, meter, finish);
        };
        xhr.onerror = function () {
            uploadFailed(meter, finish, '上传失败，请检查网络后重试');
        };
        xhr.onabort = function () {
            setUploadMeter(meter, 0, '上传已取消', true);
            finish();
        };
        xhr.send(new FormData(form));
    }

    function handleUploadResponse(xhr, meter, finish) {
        var data = {};
        try { data = JSON.parse(xhr.responseText || '{}'); } catch (error) { data = {}; }
        if (xhr.status < 200 || xhr.status >= 300) {
            var message = data && data.error ? data.error.message : 'HTTP ' + xhr.status;
            uploadFailed(meter, finish, message);
            return;
        }
        setUploadMeter(meter, 100, '100%', false);
        if (data.message) { toast(data.message, 'ok'); }
        finish();
        setTimeout(function () {
            navigate(data.redirect || location.pathname, false);
        }, 180);
    }

    function sendChunks(form, file, meter, finish) {
        var fields = new FormData(form);
        fields.delete('file');
        var total = Math.ceil(file.size / UPLOAD_CHUNK_SIZE);
        var id = uploadId();
        var index = 0;
        var sent = 0;

        function failed(message) {
            uploadFailed(meter, finish, message);
        }

        function finalize() {
            setUploadMeter(meter, 99, '99%', false);
            var body = new FormData();
            fields.forEach(function (value, key) { body.append(key, value); });
            body.append('upload_id', id);
            body.append('file_name', file.name);
            body.append('file_size', String(file.size));
            var xhr = new XMLHttpRequest();
            xhr.open('POST', '/admin/api/downloads');
            xhr.withCredentials = true;
            xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
            xhr.onload = function () { handleUploadResponse(xhr, meter, finish); };
            xhr.onerror = function () { failed('上传失败，请检查网络后重试'); };
            xhr.send(body);
        }

        function next() {
            if (index >= total) {
                finalize();
                return;
            }
            var start = index * UPLOAD_CHUNK_SIZE;
            var blob = file.slice(start, Math.min(start + UPLOAD_CHUNK_SIZE, file.size));
            var body = new FormData();
            body.append('action', 'download_chunk');
            body.append('csrf', csrf);
            body.append('upload_id', id);
            body.append('index', String(index));
            body.append('total', String(total));
            body.append('chunk', blob, file.name + '.part');

            var xhr = new XMLHttpRequest();
            xhr.open('POST', '/admin/api/downloads');
            xhr.withCredentials = true;
            xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
            xhr.upload.onprogress = function (event) {
                if (!event.lengthComputable || !event.total) { return; }
                // 按整包字节数累计进度，而不是每片都从 0 走到 100
                var loaded = sent + Math.min(event.total, event.loaded);
                var percent = Math.min(99, Math.round(loaded / file.size * 100));
                setUploadMeter(meter, percent, percent + '%', false);
            };
            xhr.onload = function () {
                var data = {};
                try { data = JSON.parse(xhr.responseText || '{}'); } catch (error) { data = {}; }
                if (xhr.status < 200 || xhr.status >= 300) {
                    failed(data && data.error ? data.error.message : 'HTTP ' + xhr.status);
                    return;
                }
                sent += blob.size;
                index += 1;
                next();
            };
            xhr.onerror = function () { failed('上传失败，请检查网络后重试'); };
            xhr.send(body);
        }

        next();
    }

    function bindForms() {
        var forms = document.querySelectorAll('#admin-content form, .side form');
        forms.forEach(function (form) {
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
                if (form.hasAttribute('data-upload')) {
                    submitUpload(form);
                } else if (form.getAttribute('data-confirm')) {
                    openConfirm(form);
                } else {
                    submitForm(form);
                }
            });
        });
        bindAiButtons();
    }

    /* 后台 AI：使用当前管理员 API Key 生成英文名称、版本类型与说明 */
    function bindAiButtons() {
        content.querySelectorAll('[data-ai-generate]').forEach(function (button) {
            if (button.dataset.aiBound === '1') { return; }
            button.dataset.aiBound = '1';
            button.addEventListener('click', function () {
                var form = button.closest('form');
                if (!form) { return; }
                var status = form.querySelector('[data-ai-status]');
                var idleLabel = button.getAttribute('data-ai-label') || button.textContent;
                var setStatus = function (message, isError) {
                    if (!status) { return; }
                    status.textContent = message || '';
                    status.className = 'form-hint' + (isError ? ' error' : '');
                };
                var payload = { csrf: csrf, action: 'download_ai' };
                ['platform_id', 'name_zh', 'edition_zh', 'version', 'notes_zh', 'download_name'].forEach(function (name) {
                    var field = form.elements.namedItem(name);
                    if (field) { payload[name] = field.value; }
                });
                // AI 需要知道实际后缀，优先取刚选择的安装包，其次取当前文件名
                var fileField = form.elements.namedItem('file');
                var ext = '';
                if (fileField && fileField.files && fileField.files[0]) {
                    var uploadedName = fileField.files[0].name;
                    if (uploadedName.indexOf('.') !== -1) {
                        ext = uploadedName.split('.').pop().toLowerCase();
                    }
                } else if (payload.download_name && payload.download_name.indexOf('.') !== -1) {
                    ext = payload.download_name.split('.').pop().toLowerCase();
                }
                if (ext) { payload.file_ext = ext; }

                button.disabled = true;
                button.textContent = button.getAttribute('data-ai-busy') || idleLabel;
                setStatus(button.getAttribute('data-ai-busy') || idleLabel, false);

                fetch('/admin/api/action', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload)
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
                        [
                            ['name_en', 'nameEn'],
                            ['edition_en', 'editionEn'],
                            ['notes_en', 'notesEn'],
                            ['download_name', 'fileName']
                        ].forEach(function (pair) {
                            var field = form.elements.namedItem(pair[0]);
                            var value = data[pair[1]];
                            if (field && typeof value === 'string' && value !== '') {
                                field.value = value;
                            }
                        });
                        setStatus(button.getAttribute('data-ai-done') || '', false);
                    })
                    .catch(function (error) {
                        setStatus(
                            error.message || button.getAttribute('data-ai-failed') || idleLabel,
                            true
                        );
                    })
                    .finally(function () {
                        button.disabled = false;
                        button.textContent = idleLabel;
                    });
            });
        });
    }

    /* ------------------------------------------------------------ 路径路由与局部刷新 */
    var titles = meta.titles || {};
    var descriptions = meta.descriptions || {};
    var groups = meta.groups || {};
    var fallback = meta.fallback || { title: 'Dashboard', description: '' };

    function pageKeyFromUrl(href) {
        var path = new URL(href, location.origin).pathname.replace(/\/+$/, '');
        if (/^\/admin\/users\/[^/]+$/.test(path)) { return 'user'; }
        if (path === '/admin/users') { return 'users'; }
        if (/^\/admin\/sessions\/[^/]+$/.test(path)) { return 'session'; }
        if (path === '/admin/sessions') { return 'sessions'; }
        if (path === '/admin/shares') { return 'shares'; }
        if (path === '/admin/settings') { return 'settings'; }
        if (path === '/admin/downloads') { return 'downloads'; }
        if (path === '/admin/download-platforms') { return 'download_platforms'; }
        return 'dashboard';
    }

    function markActive(href) {
        var page = pageKeyFromUrl(href);
        document.querySelectorAll('.nav[data-page]').forEach(function (link) {
            var key = link.getAttribute('data-page');
            var match = key === page || (page === 'session' && key === 'sessions') || (page === 'user' && key === 'users');
            link.classList.toggle('active', match);
        });
        titleEl.textContent = titles[page] || fallback.title;
        if (descEl) { descEl.textContent = descriptions[page] || fallback.description; }
        if (groupEl) { groupEl.textContent = groups[page] || fallback.group || ''; }
        document.title = (titles[page] || fallback.title) + (meta.siteName ? ' - ' + meta.siteName : '');
    }

    function initSessionPreview() {
        var preview = document.getElementById('admin-session-preview');
        if (!preview || preview.dataset.bound === '1') { return; }
        preview.dataset.bound = '1';
        var list = document.getElementById('admin-session-messages');
        var more = document.getElementById('admin-session-more');
        var loading = false;
        var observer = null;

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
                .catch(function () { toast(meta.loadFailed || 'Load failed', 'error'); })
                .finally(function () {
                    loading = false;
                    more.disabled = false;
                });
        }

        if (typeof IntersectionObserver === 'function') {
            observer = new IntersectionObserver(function (entries) {
                if (entries.some(function (entry) { return entry.isIntersecting; })) { next(); }
            }, { rootMargin: '200px' });
        } else {
            observer = { observe: function () {}, disconnect: function () {} };
        }

        more.addEventListener('click', next);
        if (preview.dataset.hasMore === '1') {
            more.hidden = false;
            observer.observe(more);
        }
    }

    function bindLinks() {
        var links = document.querySelectorAll('.nav, #admin-content a[href*="/admin/"]');
        links.forEach(function (link) {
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
        // 先切换高亮，再加载内容：点击后侧栏与标题立即响应，不等接口返回
        markActive(href);
        content.classList.add('loading');
        content.setAttribute('aria-busy', 'true');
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
            .finally(function () {
                content.classList.remove('loading');
                content.removeAttribute('aria-busy');
            });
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
