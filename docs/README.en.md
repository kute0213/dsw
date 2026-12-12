# DSW (DeepSeekWebAPIChat, PHP + MySQL)

A self-hosted web client based on the official [deepseek-ai/deepseek-demo](https://github.com/deepseek-ai/deepseek-demo) front end. The official look and interaction are preserved, while PHP + MySQL provide accounts, sessions, attachments, and a server-side DeepSeek API proxy so the browser never sees your API key.

## Features

- Account system: registration, sign-in, sign-out, password and username changes; users, sessions, messages, attachments, and share tokens all use the same snowflake generator.
- IDs and message order: every message has a global snowflake ID plus a per-session increasing sequence (`messages.seq`) used for ordering and paging. Undo, paging, and imports rely on that sequence instead of timestamps.
- Attachment storage: physical files on disk are named by snowflake ID with **no extension** (`uploads/attachments/{userId}/{fileId}`). The original name, size, and MIME type live only in the database and are restored on download or preview.
- Concurrency: snowflake batches are reserved under a database row lock (with deadlock retries and clock-rollback protection), saves for one session are serialized by a session row lock, uploads write a random temp file and rename it atomically, history import takes an account-level lock, and undo plus aggregate recomputation happen in one transaction. AI requests and streaming responses use independent connections with no shared state.
- Captcha: registration and sign-in show a unified captcha dialog; the admin login keeps an inline captcha. Answers are hashed, single-use, and expire after 5 minutes.
- Terms of Service: served by the `/docs` page (legacy `/terms` and `/terms.html` redirect to the User Agreement).
- Guest access: you can open the chat without signing in; sending messages or uploading files prompts you to sign in from Settings, and drafts are kept.
- API key: entered in Settings and stored **in plain text on the server** (or encrypted if configured); all DeepSeek requests are proxied server-side.
- Official-like chat experience: streaming replies, deep thinking, web search, branch switching, editing, retries, file uploads with live percentage progress, image previews, speech input, and read-aloud. On touch devices Enter inserts a newline instead of sending, while desktop keeps Enter-to-send; opening a chat switches to it and shows the composer immediately while messages load in the background.
- Server-side history: chat lists are cursor-paginated, with rename, delete, and clear. In the mobile client (`DSWAppClient` UA) session rows hide the three-dot button; long-press the name (~450 ms) instead, and the menu opens exactly at the finger position so scrolling or layout changes cannot move it elsewhere. The web UI and desktop client keep the three-dot button, shown on hover or for the selected session. The conversation title at the top-left is directly editable: hover shows a soft background, Enter or blur saves, and Esc cancels, matching the original client interaction.
- History import/export: import the official ZIP format (which fully replaces server-side chats and attachments) with a progress bar; export always reloads complete sessions from the server instead of reusing partial local windows, then builds the ZIP locally. Export uses one continuous progress bar (0-60% reading sessions, 60-100% writing the ZIP, monotonic, never restarting after a full pass) and uploads nothing to third parties.
- Message paging: the latest 10 messages (5 rounds) load first; an earlier page is prefetched as soon as fewer than 5 question rounds remain above the viewport, without waiting for the very top, while keeping your position. After jumping to a middle window (search or outline), the next 10 newer messages load only when you scroll to the bottom yourself (including when the window is shorter than one screen); the jump alone never pulls in everything below.
- Session URL: selecting a session updates the address bar to `domain/{sessionId}` (for example `/3846415473`) with no full-page reload; refreshing, pasting the URL, or using browser back/forward reopens the same session. Creating a chat, deleting the current session, or importing history returns the address bar to `/`.
- Client detection: the app uses the fixed User-Agent `DSWAppClient/1.0 (DeepSeekWebAPIChat)`, and the desktop client uses the same-style `DSWDesktopClient/1.0 (DeepSeekWebAPIChat)` (as the whole UA or appended to a standard UA). The server matches these tokens and exposes `platform` / `isApp` / `isDesktop` plus version numbers via `/api/site`; the web UI shows a "Download APP" entry above Settings and hides it inside the APP and desktop client. The desktop client currently ships as a detection-only framework for future per-platform capabilities.
- Right-side outline: desktop shows 7 short bars (7 rounds at a time) at the right edge of the message area, 12px from the edge; spacing auto-scales with viewport height (32px normally, 22px minimum). Collapsed and expanded states are the same panel with the same scroll position — collapsing fades out the card background and text while keeping the bars — so every bar aligns one-to-one with its preview row and the highlight/position never resets after collapsing. Hovering fades the card and previews in; leaving fades them out again. Each request loads 20 items from a lightweight outline API; the wheel scrolls the preview list directly (no longer changes the selection), 20 earlier items are prepended automatically when fewer than 5 rounds remain above the list without jumping, and clicking jumps to the message without a highlight animation; the jump loads the window around the target question and always includes the assistant reply that follows it. The outline API returns only question IDs, indexes and previews, never full messages.
- Scroll to bottom: whenever the view leaves the bottom (scrolling back through history or jumping to an earlier message), a circular button (solid background, thin border, soft shadow, matching the official UI) appears above the composer on the right; clicking it jumps to the bottom and resumes auto-follow, then the button fades away.
- Branding: the sidebar header shows the project icon (`static/site/favicon.png`) to the left of the site name, truncated together with the name.
- Self-hosted type: Inter (Latin subset) ships with the project (`static/site/fonts/inter-latin.woff2`, emitted as `static/media/inter-latin.*.woff2` by the front-end build) and is shared by the chat UI and the admin console; CJK still falls back to system fonts. Digits, letters and common symbols render at their real weights instead of being captured by a system emoji font and looking bold. No external CDN is referenced — every asset ships with the project.
- Markdown emphasis compatibility: the parser includes `micromark-extension-cjk-friendly`, relaxing emphasis delimiter rules at the lexer level when `**` is adjacent to Chinese/Japanese/Korean quotation marks or brackets. This fixes `**bold**` occasionally showing literally in CJK text without touching the renderer, for both streaming and historical messages.
- Sharing: click Share to enter selection mode; every message gets a circular checkbox, user/assistant turns are selected as a pair, and the composer is hidden. Select all / clear all sits left of the selected count, and the action bar stays pinned to the bottom. Share links use `/?share={token}` (also compatible with `/share/{token}`) and share the same snowflake ID scheme as messages and sessions. The snapshot keeps both questions and their AI replies. The public page loads messages in segments (20 by default, configurable in the admin console) and auto-loads the next segment near the bottom, with a "Load more messages" fallback button. It shows only the sharer (no conversation title), and the "Continue chat" button sits in the top-right corner; a forked conversation is titled "Session from a share". Revoke links under Settings → Data → My share links.
- Search: search titles and message bodies; results jump to the matching message window with a short highlight. Sessions missing from the loaded sidebar page are added automatically, and the message window is fetched on demand.
- Batch management: the slider icon next to "Recent" enters multi-select with batch pinning and deletion.
- Pin sessions: pinned chats stay at the top.
- Undo a round: a large horizontal return-arrow icon button sits beside copy/edit on user messages only, with no text label and no duplicate on assistant replies. The server deletes that round and everything after it (including other branches) in a single transaction and recomputes session totals, so the client no longer has to load every earlier page first and the chat never jitters or fails to undo.
- Token usage popover: a hollow database icon in the assistant action row opens "This round", listing cache hit, cache miss and output with price, tokens and cost (prices come from the admin site settings), plus "As of this round, context is X% full". Hidden when no usage is recorded.
- Context viewer: a database icon next to the composer caveat opens a popover with the whole chat's cumulative token breakdown (cache hit / miss / output and total cost) and current context usage. The cumulative value covers every branch, so switching branches or continuing generation only increases it, while current context still follows the visible branch. The caveat row keeps a fixed height so the page no longer jumps when the icon appears.
- Docs: `/docs` renders Markdown files with a sidebar that mirrors the session list (same hover transitions, mobile drawer, and responsive behavior). `GET /api/docs` returns metadata only, and `GET /api/docs/{name}` loads each document body on demand and caches it instead of sending every Markdown file at once. Chinese and English versions use the `.md` / `.en.md` naming convention.
- Web-search site icons: icons in AI search results go through `GET /api/site-icon?url=&page=`, which resolves relative paths against the source site first, then the API base, downloads them server-side into `uploads/cache/site-icons`, and caches them for 30 days. Missing icons return a placeholder instead of a `/api/files/{uuid}` 404.
- Favicon: a cute lavender whale (cream belly, black eye with highlight, pink blush) lives at `static/site/favicon.png` / `favicon.ico`. `index.html` declares it, and Nginx / Apache / the PHP entry all send a one-year immutable cache; missing `/favicon.ico` falls back to the static icon.
- Settings: terms and privacy entries, account panels, token usage (entry only), and share management. The usage panel now shows an estimated cost in addition to total/input/output tokens, chats and messages; it is estimated from the cache-miss input price and output price in site settings, with a note that the provider bill is authoritative.
- Software downloads: the "Download APP" entry above Settings opens a dialog styled like Settings (centered on desktop, bottom sheet on mobile). Its sidebar lists platform categories configured in the admin console, and each category shows its versions (Standard, Bundled Runtime, etc.) with version number, size, download count, bilingual notes, and download file name. The admin has separate "Downloads" and "Download categories" pages: categories own their bilingual names, code, and order, and cannot be deleted while versions remain; versions are grouped by category with upload, edit, installer replacement, and delete. Installers are stored in `uploads/apps/` under plain snowflake IDs with **no extension** (existing `snowflake.ext` files are renamed automatically on the first database connection); the displayed file name and extension come from `download_name` / `original_name`. The download file name is editable, or AI can generate a standard `Product-Version-Platform.ext` name. Downloads go through `GET /api/downloads/{id}/file`. Installers larger than 1MB are uploaded in 1MB chunks and merged on the server, so server `post_max_size` / `upload_max_filesize` limits no longer block big packages. The download dialog now has "Download" and "Scan to download" tabs; the scan tab shows a QR code for the standalone `/download` page, which reuses the exact same panel, tabs, and styles as the dialog (the home page still uses the dialog). The admin can generate the English software name, edition, notes, and standard file name with AI using the signed-in administrator's API key (the key can be saved and verified on the downloads page).
- Token accounting: monotonic. Token totals only grow; undoing messages, switching branches, deleting chats or deleting users never reduces them (usage is archived before removal).
- Full admin console: users, user details, roles, status, sessions, shares, site settings, software downloads (platform categories, versions, AI English copy and file names), and CSV export. Pages use path routes (`/admin/sessions/{id}`, `/admin/users/{id}`, `/admin/downloads`, `/admin/download-platforms`, …) instead of `?page=` parameters, and the sidebar highlights the clicked tab immediately without waiting for the request. A collapsible sidebar (same brand area and width animation as the chat page, state remembered) stays pinned to the viewport while the page content scrolls; navigation and detail views switch without a full reload. On mobile it becomes a full-height overlay drawer with a mask that closes after navigation. All writes go through `/admin/api/action` and feedback is shown as a JSON-driven toast; installer upload and replacement use multipart `/admin/api/downloads` with a live XHR upload progress bar. Session details use the same read-only layout as the public share page and load messages in segments (20 per segment by default, auto-loading near the bottom with a "Load more messages" fallback). Settings groups related fields in one card with small headings, including a "Paging and loading" group for message, share, session list and outline page sizes.
- The installer, 404 page, and docs share the `static/site/ui.css` design tokens; the admin console loads `static/site/admin.css` for its layout, navigation, tables, and forms, with interactions in `static/site/admin.js`. Everything follows the site language and light/dark preference.
- Site name is centralized in `app/lang/zh-CN.php` and `app/lang/en-US.php`.

## Directory layout

The top level holds only entry files plus four single-purpose directories: `app/` (backend), `static/` (front-end source plus static assets and build output), `docs/` (documentation and deployment files), and `uploads/` (runtime data). Configuration lives in `uploads/config` (generated by the installer), the schema in `app/Install/schema.sql`, and the front-end project in `static/frontend`. There is no standalone `config/`, `database/`, `admin/`, `install/`, `frontend/`, or `scripts/` directory.

```text
.
├── index.php              # Single PHP entry: SPA shell + API routes + install/docs/admin/404 dispatch
├── index.html             # Front-end build output (generated, do not edit)
├── .htaccess              # Apache rewrite and security rules (only runtime file kept at root)
├── .gitignore             # Runtime data, deps and temporary archives
├── LICENSE                # MIT license
├── app/                   # All backend code; blocked from direct web access
│   ├── Admin/             # Server-rendered admin console (/admin/)
│   ├── Controllers/       # JSON API controllers
│   ├── Services/          # Sessions, files, import, captcha, rendering, admin data
│   ├── Support/           # Config, database, auth, snowflake, request/response, schema migration
│   ├── Views/             # Server-rendered public pages (404.html)
│   ├── Install/           # Installer (install.php) + schema.sql, the single source of the database schema
│   ├── lang/              # Site strings
│   └── Dev/               # PHP built-in server router
├── static/                # Public static assets; frontend/ holds source only and is blocked
│   ├── frontend/          # Front-end project: package.json, rspack.config.ts, tsconfig.json, src/
│   ├── css/ js/ media/    # Front-end build output (produced by static/frontend)
│   └── site/              # Hand-written assets: ui.css, admin.css / admin.js, icons, fonts
├── docs/                  # Documentation and deployment files
│   ├── README.md          # Documentation index
│   ├── guidelines / CHANGELOG / terms / privacy (each with a .en.md twin)
│   └── deploy/            # Deployment and ops (blocked from web, never referenced by PHP)
│       ├── nginx-vhost.conf   # Nginx sample (rewrites, PHP forwarding, caching, security)
│       ├── user.ini           # PHP upload/timeout sample
│       ├── cleanup-legacy.sh  # Removes legacy database/ admin/ install/ config/ frontend/ scripts/
│       └── offline.html       # Static page a client shows when the server is unreachable
└── uploads/               # Runtime data (not committed, must be writable)
    ├── config/            # config.php, installed.lock, schema.version (installer/upgrade output)
    ├── logs/              # Application logs
    ├── cache/site-icons/  # Server-side site icon cache
    ├── apps/              # APP installers (snowflake names, no extension)
    ├── attachments/{userId}/{fileId}
    └── staging/{userId}/  # Import staging
```

### Where things live

| Looking for | Location |
| --- | --- |
| Site config (database credentials, site name) | `uploads/config/config.php` (installer output, not committed) |
| Schema and migrations | `app/Install/schema.sql` + `app/Support/Schema.php` |
| API route table | root `index.php` |
| Backend logic | `app/Controllers` (endpoints), `app/Services` (domain), `app/Support` (infrastructure) |
| Admin console | `app/Admin` (logic) + `static/site/admin.css` / `admin.js` (style and interaction) |
| Front-end pages and components | `static/frontend/src` |
| Front-end build output | `static/css`, `static/js`, `static/media`, root `index.html` |
| Deployment config and ops scripts | `docs/deploy/` |
| Documentation | `docs/` (index: `docs/README.md`) |

> Architecture: one React app, one PHP entry (`index.php`), and one communication style — JSON over `/api/*`. The admin console lives in `app/Admin` and switches pages via partial HTML (`X-Admin-Partial: 1`) without full reloads. `static/frontend/` (front-end source) and `docs/deploy/` (deployment files) are not web-accessible and must never be referenced by PHP.

## Requirements

- PHP 8.1+ with `pdo_mysql`, `curl`, `mbstring`, `zip` (no `fileinfo` needed)
- MySQL 5.7+ / MariaDB 10.4+
- Node.js 20+ and pnpm 9+ (only to build the front end)

## Installation

1. Point the site root at this project root (the directory containing `index.php`).
2. Make `uploads/` writable.
3. Visit `/install` and provide the database settings, then create the administrator account.
4. Visit `/` to chat; administrators sign in at `/admin/`.
5. For large imports or attachments, raise PHP limits: a sample lives at `docs/deploy/user.ini` (copy it to the site root as `.user.ini`), or set the same values in your PHP configuration. Nginx also needs `client_max_body_size 512m;`; `docs/deploy/nginx-vhost.conf` already injects the PHP values.
6. Upgrading an existing install: **just open `/install` (or `/install.php`) once in a browser**. The page runs the schema upgrade and reports the result (the current schema version is tracked in `uploads/config/schema.version`). The upgrade:
   - creates `messages` / `message_files` and splits every `sessions.data` JSON document into rows (old UUID message IDs are reissued as snowflake IDs, with a per-session `seq`);
   - renames legacy attachments (UUID physical names) to snowflake IDs and rewrites references in `files` / `session_files` / `staging_files`;
   - keeps the existing download-record, `utf8mb4`, and missing-column migrations.

   After a fully successful run the obsolete `sessions.data` column is dropped. If the database account lacks `CREATE` / `ALTER`, the page reports the failure and keeps the original data; grant the privileges and reload. The same self-healing pass also runs on the first database connection, so forgetting to visit `/install` will not cause "missing column" 500s.
7. To remove leftovers from older layouts, run `sh docs/deploy/cleanup-legacy.sh`; it deletes root `database/`, `admin/`, `install/`, `config/`, and `.user.ini` (all moved into `app/` or `docs/deploy/` in the latest version).

## Build the front end

```bash
cd static/frontend
pnpm install
pnpm build
```

The build writes `index.html` and `static/` to the project root.

Development:

```bash
# Terminal 1: backend with dev router
php -S 127.0.0.1:8080 app/Dev/router.php

# Terminal 2: front-end hot reload
cd static/frontend && pnpm dev
```

## Security notes

- The API key is verified against DeepSeek `/models` and stored server-side; the front end only receives a masked value.
- All DeepSeek requests are proxied with cURL; the key never reaches the browser.
- Sessions use a random 32-byte token cookie (`ds_token`, HttpOnly + SameSite=Lax); only a SHA-256 digest is stored.
- Write APIs validate `Origin` and `X-CSRF-Token`; failed logins are rate-limited.
- Sign-in, registration, and admin login all require a captcha.
- Sign-in and registration require accepting the Terms of Service.
- Use HTTPS in production and deny direct access to `uploads/`, `app/`, `static/frontend/`, and `docs/deploy/` (Apache handles this in `.htaccess`).

## Docs

Documents are strictly categorized; `docs/` no longer keeps drafts or temporary plans:

- Project guide: [README (Chinese copy)](README.md), [English README](README.en.md)
- Development standard: [Development standard (zh)](开发规范.md), [Development standard](开发规范.en.md)
- Changelog: [Changelog (zh)](CHANGELOG.md), [Changelog](CHANGELOG.en.md)
- Legal: [Terms of Service (zh)](用户协议.md) / [EN](用户协议.en.md), [Privacy Policy (zh)](隐私政策.md) / [EN](隐私政策.en.md)

## Admin console

Visit `/admin/` and sign in with an administrator account.

- Overview: users, sessions, messages, tokens, attachments, and shares.
- Users: search, create, change roles, enable/disable, reset passwords, clear API keys, delete users, and export CSV.
- Sessions: search, inspect messages and raw JSON, delete.
- Shares: search, revoke/restore, delete.
- Settings: site name, announcement, registration, upload size, session limit, DeepSeek API base URL, token prices (cache hit / cache miss / output, CNY per 1M tokens) and max context; a one-click "auto-fetch max context" sits in the same card (requires at least one user with an API key). The form groups related fields under small headings instead of splitting them with hard dividers. Separate "Downloads" and "Download categories" pages manage versions and platform categories. All admin lists — users, sessions, shares, download versions, download categories, and the session/file lists inside a user's detail page — load in pages and refresh only the content fragment.
- Layout: page switches and detail views render locally without full reloads and keep the address bar in sync. The sidebar uses the same width-collapse animation as the chat page (state remembered), and becomes an overlay drawer with a mask on mobile that closes after navigating.

## Error pages

Server-side error pages (such as 404) live in `app/Views/404.html` and are rendered by `index.php` with the `static/site/ui.css` tokens; the admin console adds `static/site/admin.css` on top. Apache uses `ErrorDocument 404 /404` in `.htaccess`, Nginx uses `error_page 404 /404;` with `location = /404` handing off to `index.php`, and the dev router forwards missing paths to `index.php`.

`docs/deploy/offline.html` is the static page a client shows when it cannot reach the server. It is fully self-contained (inline styles and script), sets no status code, and is not a substitute for server-side error pages.

## Common commands

```bash
# PHP syntax check
find app admin -name '*.php' -print0 | xargs -0 -n1 php -l

# Front-end type check and build
cd static/frontend && pnpm run type && pnpm run build
```

## Data tables

`users`, `auth_tokens`, `sessions` (title, root message, counts, token totals, pin flag), `messages` (snowflake ID plus per-session `seq`, branch `parent_id` / `selected_child_id`, role, status, token breakdown, body JSON), `message_files` (attachments referenced by a message), `usage_archives` (deleted-session usage totals so totals never shrink), `files`, `session_files`, `staging_sessions`, `staging_files`, `download_platforms` (download categories), `download_versions` (software versions and installer metadata), `id_sequence`, `login_attempts`, `captchas`, `admin_logs`, and `site_settings`.

Messages are no longer stored as one giant JSON blob: `(session_id, seq)` is the primary key, `seq` is assigned by the server and only increases inside a session, paging reads a `seq` window, and undo deletes one contiguous `seq` range along the visible path. Every file on disk is named by a snowflake ID without an extension; original names are looked up in the database (`files.name`, `download_versions.download_name` / `original_name`).

`download_platforms` and `download_versions` are created automatically by `app/Support/Schema.php` on the first database connection, with Android / iOS / Windows / macOS / Linux / Other seeded initially. Legacy `app_downloads` rows are migrated to the new tables while the old table is kept for rollback. Installers live in `uploads/apps/` under plain snowflake IDs; on upgrade, `app/Support/Schema.php` renames existing `snowflake.ext` files and updates `file_name`. They are served by `/api/downloads/{id}/file`. Chunked uploads are staged in `uploads/apps/.chunks/` and cleaned up after merging or after 24 hours.
