# Changelog

## 2026-12-12 (further consolidation: front end into static, scripts into docs/deploy)

- `frontend/` moved into `static/frontend/`: the whole front-end project (`src/`, `package.json`, `pnpm-lock.yaml`, `rspack.config.ts`, `tsconfig.json`) now lives there, while the build still writes `index.html` at the project root plus `static/css|js|media`, so the API and deployment stay unchanged.
- `scripts/` moved into `docs/deploy/`: `nginx-vhost.conf`, `user.ini`, `cleanup-legacy.sh`, and `offline.html` all moved; `docs/README.md` gained a "deployment files" section and `docs/deploy/` is blocked from web access.
- The top level is now entry files plus four directories: `app/`, `static/` (front-end source plus static assets and build output), `docs/` (documentation and deployment files), and `uploads/` (runtime data).
- Updated everywhere it matters: the rspack output path (`../..`), the `pnpm build` clean paths, `.gitignore` (node_modules / `.rspack-cache`), Apache `.htaccess` and the Nginx sample deny rules for `static/frontend` and `docs/deploy`, the `cleanup-legacy.sh` root detection and legacy directory list (now also removes old `frontend/` and `scripts/`), and the "front end not built" message on the home page.
- README, `docs/README.en.md`, both development guidelines, and the documentation index were updated with the new commands and paths.

## 2026-12-12 (project structure consolidation)

- Directory responsibilities are now fixed and documented: the top level holds only entry files plus `app/`, `frontend/`, `static/`, `docs/`, `scripts/`, and `uploads/`. Configuration lives in `uploads/config/config.php`, the schema in `app/Install/schema.sql`, the admin console in `app/Admin/`, the installer in `app/Install/`, front-end source in `frontend/`, and build output in `static/`. Standalone `config/`, `database/`, `admin/`, and `install/` directories no longer exist.
- Removed the `docs/index.php` directory fallback: `docs/` now contains Markdown only, and `/docs` is dispatched by the root entry by path like every other page (consistent with the no-query-string, no-directory-fallback rule).
- `scripts/` is now explicitly deployment and operations only: `nginx-vhost.conf` (rewrite sample), `user.ini` (upload/timeout sample), `cleanup-legacy.sh` (removes legacy directories), and `offline.html` (client offline page). It is blocked from web access and must never be referenced by PHP.
- Deleted the stale `trae/agent-Auk3vS` branch locally and on the remote so a workspace can never fall back to the old layout (which still had `config/`, `database/`, `admin/` and no `scripts/`).
- README and the development guidelines gained a "where things live" table covering configuration, schema, front-end source and output, scripts, and documentation.

## 2026-12-12 (message and database rework, undo fix, concurrency hardening)

- Routing: removed the `index.php?_r=...` query-string fallback; the server now dispatches on `REQUEST_URI` only. Front-end requests, `.htaccess`, the Nginx sample, and `app/Dev/router.php` were updated together. A 404 or HTML response under `/api/*` now means rewrites are missing; there is no automatic downgrade.
- Files: every file written to disk (user attachments, import staging, APP installers) is named by a snowflake ID with **no extension**. Original names, sizes, and MIME types live only in the database and are restored on download or preview (`Content-Disposition` sends both an ASCII fallback and an RFC 5987 name). Upgrades rename legacy UUID-named attachments to snowflake IDs and rewrite references in `files` / `session_files` / `staging_files` and inside messages.
- Message IDs: messages, attachments, and sessions all use the project snowflake generator, and messages additionally carry a per-session increasing sequence (`messages.seq`) that drives ordering, paging, and undo. The front-end ID pool is consumed in order, so newer objects get larger IDs.
- Database: messages moved from the single `sessions.data` JSON document to row storage in `messages` / `message_files` (`(session_id, seq)` primary key, branches via `parent_id` / `selected_child_id`, token breakdown in dedicated columns). Session totals are recomputed with SQL and never decrease. Upgrading only needs one visit to `/install` (or `/install.php`), which runs the migration and reports the result; the obsolete `sessions.data` column is dropped after a fully successful run. Schema version is now `2026-12-12.1`.
- Undo: fixed the chat occasionally jittering (endless scrolling) and randomly failing. The old flow looped through every earlier page on the client and then saved the whole window, while the server merged the stored messages back in. The server now deletes that round and everything after it (including derived branches) along the visible path in a single transaction, and the client trims its local state with the same rule, so no paging is involved.
- Concurrency: snowflake IDs are reserved in batches with deadlock/lock-timeout retries and clock-rollback protection; saves for one session are serialized by a row lock and window saves only upsert (never delete); uploads write a random temp file and rename atomically so concurrent uploads of the same ID cannot clash; history import takes an account-level `GET_LOCK`, and schema migrations are serialized with a version-scoped named lock so concurrent requests cannot interleave; session deletion and usage archiving run in one transaction so totals are not double counted; a global message-ID ownership check blocks cross-session overwrites.
- Added `scripts/offline.html`: a static page for the client to show when the server is unreachable. It inlines all styles, references no external assets, sets no status code, and does not replace server-side error pages.

## 2026-12-12 (per-client session menus and inline title editing)

- Restored the three-dot session button for the web UI and desktop client. It appears on hover, focus, or for the selected session and opens the same rename / pin / share / batch-select / delete menu as mobile. The mobile client keeps long-press only and hides the three-dot button.
- The conversation title at the top-left is now directly editable: hover shows a soft rounded background, click edits in place, the input grows with its content, Enter or blur saves, and Esc cancels. It still uses `renameSession` for optimistic local updates and server sync.

## 2026-12-12 (long-press menu positioning and client gating)

- The session long-press menu is now positioned from the pointer's viewport coordinates (`useAnchoredPosition` gained a `point` option) instead of measuring the title element in real time. Scrolling, resize, or layout reflow can no longer move it elsewhere; it opens exactly at the finger and flips/clamps near viewport edges.
- Long-press is enabled only in the mobile client (`/api/site` returns `isApp=true`). The web UI and desktop client no longer register the long-press timer; both open the same menu with a right-click to avoid accidental triggers. The APP keeps long-press and suppresses the native context menu.

## 2026-12-11 (shared replies, long-press menu, desktop client token, Markdown fix)

- Shares: fixed public share pages and forked conversations missing AI replies. Snapshots are already stored in their public shape (AI text in `text`), but the paging read path re-converted messages from internal `blocks` and dropped the text. `publicMessage()` is now idempotent for public snapshots, so existing share links are restored too.
- Session list: removed the three-dot button; long-press the session name (~450 ms) to open the rename / pin / share / batch-select / delete menu on mobile and desktop. The click that follows a long press is suppressed so it cannot accidentally open the session.
- Client detection: added the same-style desktop token `DSWDesktopClient/1.0 (DeepSeekWebAPIChat)` alongside the APP token `DSWAppClient/1.0 (DeepSeekWebAPIChat)`. `/api/site` now exposes `platform=desktop`, `isDesktop`, and `desktopVersion`; the desktop client is a detection-only framework for now and also hides the "Download APP" entry.
- Markdown: the parser now includes `micromark-extension-cjk-friendly`, relaxing emphasis delimiter rules at the lexer level when `**` is adjacent to CJK quotation marks or brackets. The renderer and streaming pipeline are unchanged.
- Token usage: session cumulative usage now covers every branch, so switching branches or continuing generation never decreases it; current context still follows the visible branch.
- Token usage page: added "Estimated cost", calculated from the cache-miss input price and output price in site settings, with a note that the provider bill is authoritative.
- Updated front-end dependencies and rebuilt the static assets.

## 2026-12-11 (chunked uploads, standalone download page, paginated admin lists)

- Fixed the `post_max_size` error when uploading an 80MB installer: files larger than 1MB are now sliced into 1MB chunks and posted to `/admin/api/downloads` (`action=download_chunk`), then merged on the server before the version row is written. Chunks are staged in `uploads/apps/.chunks/` and removed after merging, with leftovers older than 24 hours cleaned up automatically, so server `post_max_size` / `upload_max_filesize` no longer need to be raised for installer uploads.
- Physical file names: installers on disk are now plain snowflake IDs with **no extension**; the download name and extension come from `download_name` / `original_name`. Schema version is now `2026-12-11.3`; on upgrade, existing `snowflake.ext` files are renamed to the plain snowflake ID and `file_name` is updated.
- Standalone download page: new `/download` page sharing the same `DownloadPanel` component as the dialog (identical categories, version list, tabs, and mobile styles). The dialog now has "Download" and "Scan to download" tabs; the scan tab renders a `qrcode` QR code pointing at the site's `/download` page. The home page still uses the dialog.
- Admin pagination: download versions, download categories, and the session/file lists inside a user's detail page are now paginated; existing pagination for users, sessions, and shares remains. Page changes still swap only the content fragment via `X-Admin-Partial`.
- Share page: shows only the sharer (no conversation title), moves "Continue chat" to the top-right corner, and titles the forked conversation "Session from a share".
- Docs page: the sidebar now mirrors the session list (structure, hover transitions, mobile drawer, responsive rules). `GET /api/docs` returns metadata only; bodies are loaded on demand through `GET /api/docs/{name}` and cached in the browser.
- Added the `qrcode` and `@types/qrcode` frontend dependencies and rebuilt the static assets.

## 2026-12-11 (upload progress, download file names, export progress)

- Upload progress: installer uploads in the admin console now use XHR and show a live percentage bar under the form before refreshing locally. Chat attachments also use XHR progress; draft cards, message attachment cards, and image overlays show the live percentage, and queued files start at 0%.
- Download file names: `download_versions` now has `download_name`. Admins can type the name used for downloads or generate it with AI. The prompt requires a standard ASCII `Product-Version[-Edition][-Platform].ext` format, the extension always follows the uploaded installer, and the file on disk still uses a snowflake ID to avoid conflicts. The download endpoint sends the custom name via `Content-Disposition`, with RFC 5987 encoding for non-ASCII names.
- Export progress: replaced the staged jumps with one continuous bar. Reading sessions takes 0-60% and writing the ZIP takes 60-100%, monotonic, so the bar never fills once and starts over. ZIP writing reports progress by bytes written.
- Schema version is now `2026-12-11.2`; installed sites get the `download_name` column on the first database connection and existing rows are backfilled from the original file name.

## 2026-12-11 (software downloads rewrite: categories, versions, AI English copy)

- Reworked the download data model: new `download_platforms` (code, bilingual name, order) and `download_versions` (category, bilingual software name, bilingual edition, version, installer metadata, notes, downloads, order) tables. Legacy `app_downloads` rows are migrated automatically on the first database connection, installers are renamed to snowflake ID + original extension, and the old table is kept for rollback.
- Split the admin console into "Downloads" and "Download categories": categories are configured separately and cannot be deleted while versions remain; versions are grouped by platform with upload, edit, installer replacement, and delete.
- Rewrote the download dialog: platform categories in the sidebar and versions (Standard, Bundled Runtime, etc.) on the right, with version number, size, download count, and bilingual notes; mobile uses a bottom sheet with horizontal category tabs.
- Installers are always named "snowflake ID + original extension" under `uploads/apps/`; upload and replacement use multipart `/admin/api/downloads`.
- Added admin AI: save and verify the current administrator's API key, then use it with DeepSeek to generate the English software name, edition, and notes; results fill the form and remain editable.
- Raised the upload limit from 128M to 512M across `.htaccess`, `scripts/user.ini`, `scripts/nginx-vhost.conf`, and the docs.

## 2026-12-10 (APP downloads, charset and Markdown fixes)

- Added APP downloads: a new "APP downloads" admin page uploads installers for each platform with app name, version, platform, bilingual notes, and a custom file name (the extension is kept from the uploaded file). Files live in `uploads/apps/`; the public endpoints are `GET /api/downloads` and `GET /api/downloads/{id}/file`.
- The web sidebar now shows a "Download APP" entry above Settings. The dialog reuses the Settings dialog style (centered on desktop, bottom sheet on mobile) and lists installers by platform. The entry is hidden inside the APP via `isApp`.
- Fixed some characters being stored as question marks: the database connection now always uses `utf8mb4` (an old `config.php` with `utf8` can no longer downgrade it), and schema self-healing checks both table collation and column charsets, converting the whole table when either is not `utf8mb4`. Content already corrupted to "?" by an old schema cannot be recovered.
- Changed the undo icon to a large horizontal return arrow.
- Fixed Markdown strikethrough being rendered literally as `~~text~~`; it now renders as `<del>`.
- Updated the Chinese/English READMEs and changelog, and rebuilt the front-end assets.

## 2026-12-10 (undo button, session opening, and history export fix)

- The undo button is now a horizontal left-arrow icon with no text label, placed beside copy/edit on user messages only.
- Opening a session restores the original flow: the session and composer appear immediately while messages keep loading in the background; the floating loading dialog is gone.
- Fixed history export failing with a corrupted-structure error: exports now always read the full session from the server instead of reusing a local cache that may only contain a paginated window, which previously left parent messages missing and failed branch validation.
- Updated the README and both documentation languages.

## 2026-12-09 (unified snowflake IDs, admin path routes, share-style session details)

- Share tokens now use the unified snowflake generator shared with messages and sessions; existing random-token links keep working.
- Admin pages use path routes (`/admin/sessions/{id}`, `/admin/users/{id}`, `/admin/shares`, `/admin/settings`, …) instead of `?page=` / `?id=`; legacy links still resolve.
- Admin writes now go through `POST /admin/api/action` and report success/failure via JSON-driven toasts instead of query-string flash messages; CSRF validation is preserved.
- Admin session details now use the same read-only layout as the public share page (user bubble + assistant text) and load in segments via `GET /admin/api/sessions/{id}/messages?limit=&after=` (20 per segment by default, auto-loading near the bottom with a fallback button).
- The admin sidebar reuses the chat sidebar's brand area and width/drawer motion; clicking a tab or session highlights immediately instead of waiting for the request.
- Undo is now a horizontal pill shown only on user messages; assistant replies no longer duplicate it.
- Enter inserts a newline on touch devices (detected with `matchMedia('(hover: none) and (pointer: coarse)')`) while desktop keeps Enter-to-send.
- Fixed the page jumping when the usage button next to the composer caveat appears: the row now has a fixed height.
- Added an APP detection scaffold: the app uses the fixed, unique User-Agent `DSWAppClient/1.0 (DeepSeekWebAPIChat)`, and `/api/site` returns `platform` / `isApp` / `appVersion` from that exact token; the front end exposes `isApp()` without changing the UI yet.
- Modularized the admin console: the entry only handles routing and data assembly, with write actions, the JSON API, CSV export, and view helpers split into dedicated files; interactions moved to `static/site/admin.js` and admin-only styles to `static/site/admin.css`.
- Grouped admin navigation into Overview / Content / Users / System, with an independently scrolling nav and a fixed account area; the top bar now shows the group, title, and page description, and tables plus mobile layout were tightened.
- Documentation cleanup: removed the obsolete implementation plan, turned `docs/README.md` into a documentation index instead of a root README copy, and defined the responsibilities and sync rules for the project guide, development standard, changelog, and legal documents.
- Rebuilt static assets; `index.html` hashes updated.

## 2026-11-29 (portrait layout, share paging, admin paging settings)

- Fixed the admin sidebar showing only a small block in the top-left on phones: the mobile drawer now uses an explicit `100dvh` height (with a `100vh` fallback) and its navigation fills the screen.
- Fixed the chat page scrolling horizontally in portrait with a blank strip on the right: the desktop and mobile message scrollers now set `overflow-x: hidden`, while inner code blocks keep their own horizontal scrolling.
- Share pages now load in segments: `GET /api/share/{token}` accepts `limit` + `after` cursors (20 per segment by default). The public page auto-loads the next segment near the bottom and offers a "Load more messages" fallback; paging requests no longer add extra views, and "Continue chat" still copies the full snapshot.
- New "Paging and loading" settings group: message, share, session list and outline page sizes are configurable (defaults 10 / 20 / 20 / 20). The front end requests those sizes and the server clamps them.
- Rebuilt static assets; `index.html` hashes updated.

## 2026-11-29 (digit weight, sticky admin sidebar, self-hosted font)

- Fixed digits, letters and common symbols looking bold: removed `font-variant-emoji: emoji`, which forced those characters onto the system emoji font, and added a self-hosted Inter Latin subset (`static/site/fonts/inter-latin.woff2`, emitted as `static/media/inter-latin.*.woff2`) ahead of the system fonts, so they render at their real weight while CJK still falls back to system fonts.
- Sticky admin sidebar: `.side-slot` is now `position: sticky` and fills the viewport height, so long pages scroll only the content area while the navigation stays pinned; small screens keep the overlay drawer.
- The project references no external CDN; fonts and other static assets ship with the project.
- Rebuilt static assets; `index.html` hashes updated.

## 2026-11-28 (fix loading every later message after a jump)

- Fixed jumps to an unloaded position loading every later message in a loop: removed the layout-phase auto load. A newer page now loads only when the user scrolls to the bottom with the wheel or touch; the programmatic scroll from a jump is ignored, and new content is not auto-followed, so it cannot re-trigger itself down to the end.
- Rebuilt static assets; `index.html` hashes updated.

## 2026-11-28 (load newer, scroll button, outline flicker, admin sidebar)

- Loading newer messages: added `after` paging and `hasNewer` (`SessionStore::pageAfter`). After jumping to a middle window (search or outline), reaching the bottom — even when the window is shorter than one screen — loads the next 10 newer messages and keeps following.
- The scroll-to-bottom button now matches the official style: solid background, thin border and a soft shadow instead of a translucent look.
- Fixed the outline preview text and ellipsis flickering on mouse move: leaving the panel now collapses with a delay, and loading earlier items is triggered only by the user's wheel, not by programmatic centering.
- Admin console: the sidebar now uses the same width-collapse animation as the chat page (collapsible, state restored before first paint); on mobile it becomes an overlay drawer with a mask that closes after navigation. Page switches still render locally and keep the address bar in sync.
- Admin styling cleanup: removed the hard dividers under the top bar and above the sidebar footer; the settings page merges "auto-fetch max context" into the same card and groups site vs. DeepSeek access/billing fields with small headings.
- Rebuilt static assets; `index.html` hashes updated.

## 2026-11-28 (earlier prefetch, session URLs)

- Message list prefetches earlier: when fewer than 5 question rounds remain above the window, the previous 10 messages are requested before the view hits the very top, and the reading position is preserved.
- The right-side outline prefetches too: scrolling its preview to within 5 rounds of the top prepends 20 earlier items with a height compensation, so bars and previews do not jump and the highlight is kept; nothing is requested once the first round is reached.
- Session URLs: selecting a session updates the address bar to `domain/{sessionId}` without a full-page reload; first visits, refreshes, pasted URLs and browser back/forward reopen the session; creating a chat, deleting the current session or importing history returns to `/`.
- Rebuilt static assets; `index.html` hashes updated.

## 2026-11-28 (outline fade, scroll-to-bottom button, sidebar logo)

- The right-side outline now fades instead of resizing: the panel keeps a fixed width, collapsing fades out the card background and text while leaving the bars (still clickable), and hovering fades the card and previews in.
- Added a "scroll to bottom" button: a 34px circular button appears above the composer on the right whenever the view leaves the bottom, jumps to the bottom on click and resumes auto-follow, then fades out. Respects `prefers-reduced-motion`.
- The sidebar header now shows the project icon `static/site/favicon.png` to the left of the site name; both truncate together and work in light and dark themes.
- Rebuilt static assets; `index.html` hashes updated.

## 2026-11-28 (outline no longer resets after collapsing)

- Fixed the right-side outline resetting to its initial state (losing the active highlight and position) after the pointer leaves the panel: collapsed and expanded states are now the same panel. Collapsing only hides the text and shrinks the width to the 18px bars, sharing one scroll position and one active item; the active row stays vertically centered, and expanding grows it back to a 228px card to the left.
- Fixed the outline window being overwritten with the first page: when the `around` target is not in the returned page, the current window is kept instead of being replaced by items 1-20 (which pushed the active row out of the window and made the bars look reset).
- Rebuilt static assets; `index.html` hashes updated.

## 2026-11-28 (outline shift, jump includes reply, emoji question-mark fix)

- Moved the right-side outline 6px to the left (`right: 6px → 12px`) and raised the base bar pitch from 28px to 32px; the minimum pitch on short viewports is now 22px (was 20px).
- Fixed jumps landing on a question without its AI reply: `SessionStore::pageAround()` now centers the window on the target message and always includes the following message (shifting one page back when the target would sit at the end). The `MessageList` focus effect also depends on `firstMessageId`, so it re-runs after the window is replaced.
- Fixed emoji rendering as question marks: `Schema::ensureCharset()` converts any non-`utf8mb4` tables with `CONVERT TO CHARACTER SET utf8mb4`, so MySQL can no longer silently store 4-byte emoji as "?". Message wrapping now uses `overflow-wrap` instead of `word-break` so combined emoji are not split, and `body` sets `font-variant-emoji: emoji`. Emoji already corrupted to "?" by an old schema cannot be recovered, but new messages are stored correctly.
- Rebuilt static assets; `index.html` hashes updated.

## 2026-11-28 (outline row alignment, combined-emoji fix)

- Reworked the right-side outline: collapsed and expanded states share the same row height (pitch), so every bar aligns one-to-one with its preview row. When expanded, bars are rendered inside each row and scroll together with the panel; the rail fades out while the card fades in.
- Fixed combined emoji (ZWJ families, skin-tone modifiers, flags): added `Segoe UI Symbol` and `Noto Emoji` to the UI font stack and emoji fonts to the code stack; removed `font-variant-ligatures: no-contextual` from the root and the composer so emoji ligatures are no longer broken.
- Rebuilt static assets; `index.html` hashes updated.

## 2026-11-28 (outline redesign, emoji fix, dead-code cleanup)

- Removed the local `/.pnpm-store` build cache (about 260 MB, never committed).
- Redesigned the right-side outline: 7 rounds at a time; bar spacing auto-scales with viewport height (28px normally, 20px minimum); the hover preview is now a card whose 30px right padding wraps the bars inside it, with the bars drawn above the card.
- Fixed emoji rendering: added `Apple Color Emoji` / `Segoe UI Emoji` / `Noto Color Emoji` to the UI font stack for Windows, macOS, Android and Linux.
- Removed 3 unused exports: `deleteApiKey` in `services/auth.ts`, `getThinkingSeconds` in `services/chat/reply.ts`, and `deleteFile` in `services/api/client.ts`.
- Rebuilt static assets; `index.html` hashes updated.

## 2026-11-28 (entry cache fix, 7-bar outline, project cleanup)

- Fixed whole-site styling loss (including the left sidebar) after deploys: entry HTML is always served with `no-store` so stale HTML can no longer reference deleted hashed assets. `HomePage::render()` now sends `Cache-Control: no-store, must-revalidate`; `.htaccess` disables caching for html/php; the Nginx rewrite block adds `add_header Cache-Control "no-store" always` to `location /`.
- Reworked the right-side outline: a fixed 7 bars spanning 70% of the screen height (pitch recalculated on resize); the hover preview panel now fades in and out and slides over the bar rail.
- Project cleanup: removed the `.trae-html-share-packages/` archive and the redundant `*.module.css.d.ts` declarations (covered by `env.d.ts`); expanded `.gitignore` for dependencies, build caches, temporary archives and OS files.
- Rebuilt static assets and `index.html`; hashes updated.

## 2026-11-28 (pricing settings and right-side outline)

- Removed the "Free" tag from the usage popover.
- Added token price management: admin "Site settings" now configures cache hit / cache miss / output prices (CNY per 1M tokens) and max context; the usage popover estimates from these values.
- Admin can one-click "auto-fetch max context", which reads the DeepSeek models endpoint and saves the value (requires at least one user with an API key).
- The context entry next to the composer is now a database icon matching the assistant action row.
- Right-side outline: wider bar spacing and at most 5 bars; the wheel scrolls the preview list directly (no longer changes the selection); removed the highlight and smooth-scroll jump animation.

## 2026-11-28 (whale favicon, token usage popovers, context viewer)

- Replaced the favicon with a cute lavender whale (cream belly, black eye with highlight, pink blush); regenerated `static/site/favicon.png` and a multi-size `favicon.ico`, referencing `?v=20261128`.
- Added a per-round token usage popover: a hollow database icon in the assistant action row lists cache hit / cache miss / output with price, tokens and cost, plus "As of this round, context is X% full".
- Added a context viewer: a clickable entry next to the composer caveat opens the chat's cumulative token breakdown (cache hit / miss / output and total cost) and current context usage.
- Usage math lives in `frontend/src/services/chat/usage.ts`, estimated at off-peak pricing of 0.02 / 1 / 4 CNY per 1M tokens with a 128K context window.
- Unified icon style: undo is now a large U-turn arrow, and share and other buttons use thin hollow strokes; added a database icon for the usage entry.
- Re-verified the admin entry: `index.php` and `app/Admin/index.php` use `require_once` with a one-shot `Bootstrap::boot()` guard, so `Cannot declare class App\Bootstrap` no longer appears.
- Kept the root slim: Nginx config, `user.ini`, and other samples live in `scripts/`; web-search site icons are cached under `uploads/cache/site-icons`.

## 2026-11-28 (admin entry crash fix, cached web-search site icons, root cleanup)

- Fixed `Cannot declare class App\Bootstrap`: `index.php` and `app/Admin/index.php` now use `require_once`, and `Bootstrap::boot()` is guarded so repeated bootstrapping from `/admin`, `/install`, and the main entry no longer fatals.
- Added `GET /api/site-icon?url=`: site icons from AI web-search results are resolved and downloaded server-side (relative paths resolve against the API base) and cached under `uploads/cache/site-icons` for 30 days. Missing icons return a placeholder instead of a `/api/files/{uuid}` 404.
- Removed `.user.ini` from the root; the sample now lives at `scripts/user.ini`. The Nginx config sets 128M / 900s via `fastcgi_param PHP_VALUE`; panel-hosted sites can mirror the values in their PHP settings.
- Verified the root stays slim: `database/`, `admin/`, `install/`, and `config/` are absent (admin is in `app/Admin`, install in `app/Install`, runtime config in `uploads/config`); deployment samples live in `scripts/` and are never referenced by PHP.

## 2026-11-27 (right-side outline, lightweight API, root cleanup)

- Added a desktop right-side outline: short bars along the message area edge, hover shows 50-character previews, bar count adapts to screen height, the wheel moves the selection smoothly, and clicking jumps to the message.
- Added `GET /api/sessions/{id}/outline?limit=20&offset=&around=` returning only user-message IDs, global indexes, and 50-character previews, at most 20 per request.
- Message pages now load 10 messages at a time (previously 20).
- Fixed search / outline jumps when the target message was not loaded: the containing message window is fetched on demand; sessions missing from the loaded sidebar page are added automatically.
- Fixed the desktop share action bar scrolling with content; it now sticks to the bottom of the message area.
- Sidebar header now shows search then collapse, matching the official spacing.
- Added an original blended favicon: DSH-GO rose pixel blocks as the tail, a DeepSeek whale as the body, and a chat bubble for the creative twist. Output at `static/site/favicon.png` / `favicon.ico`, declared in `index.html`, with one-year immutable caching on Nginx / Apache / the PHP entry and a `/favicon.ico` fallback.
- Merged `assets/` into `static/site/`; the shared admin stylesheet `ui.css` and the site icons now live under the build-managed static directory with long cache headers.
- `GET /api/files/{id}` now sends `Cache-Control: private, max-age=31536000, immutable`; file IDs are one-off UUIDs, so browsers and AI clients no longer re-fetch them repeatedly.
- Root cleanup: removed the `admin/` and `install/` compatibility entries (handled by `index.php`), moved deployment samples to `scripts/` (never referenced by PHP, blocked from direct access), and removed `deploy/`.

## 2026-11-26 (navigation polish, sharing, undo, admin console)

### Right-side navigator

- Wider spacing between the short bars.
- Hover expands the preview on desktop; seven items per page; the active item is smoothly centered when opened.
- Still available on mobile.

### Sidebar

- Mobile drawer now stays mounted and slides with a mask and shadow; the leftover shadow after closing is fixed.
- Selecting a session no longer closes the drawer.
- Search button moved to the left and the collapse toggle to the right.
- Icons: thick-head pin for pinning, slider icon for multi-select, curved arrow for sharing.

### Sharing

- Clicking Share enters selection mode: every message gets a circular checkbox, the composer is hidden, and user/assistant turns are selected as a pair.

### Undo

- Undo uses an arrow icon and is available below user messages and in the assistant's more menu.

### Settings

- Token usage keeps only the entry; totals now include deleted sessions.

### Docs and admin

- Fixed the `/docs` 403 by serving the route through `docs/index.php` instead of exposing the directory.
- Removed the old `terms.html`; `/terms` and `/terms.html` redirect to the User Agreement in `/docs`.
- Admin sidebar can collapse and remembers its state; page and detail switches render without a full reload.
- Admin and docs follow the site language and light/dark preference; docs ship Chinese/English versions named `name.md` / `name.en.md`.

## 2026-11-26 (share selection and pinning)

- Sharing requires selecting messages first; snapshots include the chosen prompts and their replies.
- Share dialog is globally mounted and shared by the chat header, mobile header, and session menu.
- Links use `/?share={token}` and remain compatible with `/share/{token}`.
- Public share pages are read-only; signed-in users can continue the conversation as a new session.

## 2026-11-26 (search and positioning)

- Search returns a window around the matching message, so opening a result jumps straight to it with a short highlight.

## 2026-11-26 (pinning and batch actions)

- Pin/unpin from the session menu; pinned chats stay first.
- Batch mode supports batch pin, unpin, and delete, and a session can be added from its menu.

## 2026-11-26 (navigation, settings, docs)

- Right-side dots became short bars with a wider active bar; 20 items per page with paging buttons; mobile support.
- Touch expands the preview first; desktop clicks jump directly without smooth scrolling.
- Sidebar collapse animates its width.
- Top bar keeps only collapse and search buttons.
- Batch entry moved next to "Recent" with a slider icon; round checkboxes replace the avatar.
- Settings adds a Terms tab, account sub-panels, account deletion, token usage, and share management.
- Docs moved to `/docs` with a collapsible Markdown list.
- Admin console uses the same design system; operation logs removed.
