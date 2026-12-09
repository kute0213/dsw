<?php
/** @var array $session */
/** @var array $sessionPage */
/** @var int $sessionPageSize */
$messages = is_array($sessionPage['messages'] ?? null) ? $sessionPage['messages'] : [];
$hasMore = !empty($sessionPage['hasMore']);
?>
<div class="panel">
    <div class="session-head">
        <div class="session-head-main">
            <h2 class="session-title"><?= e($session['title'] !== '' ? $session['title'] : t('common.unnamed')) ?></h2>
            <div class="session-meta">
                <?= e($session['username']) ?>
                <span>·</span>
                <?= e(fmt_ms((int) $session['created_ms'])) ?>
                <span>·</span>
                <?= e(t('admin.common.messages')) ?> <?= (int) $session['messages_count'] ?>
            </div>
        </div>
        <div class="quick session-head-actions">
            <a class="btn" href="<?= e(admin_url(['page' => 'sessions'])) ?>"><?= e(t('common.back')) ?></a>
            <form class="mini" method="post" data-confirm="<?= e(t('admin.session.confirm_delete')) ?>">
                <input type="hidden" name="action" value="session_delete">
                <input type="hidden" name="csrf" value="<?= e($user['csrf_token']) ?>">
                <input type="hidden" name="back" value="sessions">
                <input type="hidden" name="id" value="<?= e($session['id']) ?>">
                <button class="btn danger" type="submit"><?= e(t('admin.session.delete')) ?></button>
            </form>
        </div>
    </div>
    <dl class="meta">
        <dt><?= e(t('admin.common.session_id')) ?></dt><dd class="mono"><?= e($session['id']) ?></dd>
        <dt><?= e(t('admin.session.owner')) ?></dt><dd><?= e($session['username']) ?></dd>
        <dt><?= e(t('admin.common.token')) ?></dt><dd><?= e(t('admin.dashboard.input')) ?> <?= number_format((int) $session['input_tokens']) ?> / <?= e(t('admin.dashboard.output')) ?> <?= number_format((int) $session['output_tokens']) ?></dd>
        <dt><?= e(t('admin.common.updated')) ?></dt><dd><?= e(fmt_ms((int) $session['updated_ms'])) ?></dd>
    </dl>
</div>

<div class="panel">
    <div class="session-preview-head">
        <h2><?= e(t('admin.session.messages')) ?></h2>
        <span class="muted"><?= e(t('admin.session.loaded_count', [
            'loaded' => count($messages),
            'total' => (int) ($sessionPage['total'] ?? 0),
        ])) ?></span>
    </div>
    <div class="share-preview" id="admin-session-preview"
         data-session-id="<?= e($session['id']) ?>"
         data-page-size="<?= (int) $sessionPageSize ?>"
         data-has-more="<?= $hasMore ? '1' : '0' ?>"
         data-cursor="<?= e((string) ($sessionPage['nextCursor'] ?? '')) ?>">
        <div class="sp-messages" id="admin-session-messages">
            <?php if ($messages === []): ?>
                <div class="muted"><?= e(t('admin.session.empty_messages')) ?></div>
            <?php endif; ?>
            <?php foreach ($messages as $message): ?>
                <?php if (($message['role'] ?? '') === 'user'): ?>
                    <div class="sp-row sp-user">
                        <div class="sp-bubble">
                            <?php if (($message['content'] ?? '') !== ''): ?>
                                <div class="sp-text"><?= e($message['content']) ?></div>
                            <?php endif; ?>
                            <?php foreach (is_array($message['files'] ?? null) ? $message['files'] : [] as $file): ?>
                                <span class="sp-file"><?= e($file['name'] ?? '') ?><?= (int) ($file['size'] ?? 0) > 0 ? ' · ' . e(fmt_bytes((int) $file['size'])) : '' ?></span>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="sp-row sp-assistant">
                        <div class="sp-text sp-assistant-text"><?= e((string) ($message['text'] ?? '')) ?></div>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
        <div class="sp-more">
            <button class="btn" id="admin-session-more" type="button"<?= $hasMore ? '' : ' hidden' ?>>
                <?= e(t('admin.session.load_more')) ?>
            </button>
        </div>
    </div>
</div>

<details class="panel">
    <summary><?= e(t('admin.session.raw_json')) ?></summary>
    <pre class="json"><?= e(json_encode($session['data'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '') ?></pre>
</details>
