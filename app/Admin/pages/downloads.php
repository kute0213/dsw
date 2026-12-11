<?php
/** @var array $platforms */
/** @var array $list */
/** @var array $user */
$versions = $list['rows'] ?? [];
$base = ['page' => 'downloads'];

$hasAiKey = ($user['api_key'] ?? '') !== '';
$accept = '.apk,.aab,.ipa,.exe,.msi,.dmg,.pkg,.zip,.7z,.rar,.tar,.gz,.tgz,.deb,.rpm,.appimage,.img,.iso';
$groups = [];
foreach ($versions as $version) {
    $groups[(string) $version['platform_id']][] = $version;
}
$aiAttrs = ' data-ai-generate'
    . ' data-ai-label="' . e(t('admin.downloads.ai_generate')) . '"'
    . ' data-ai-busy="' . e(t('admin.downloads.ai_busy')) . '"'
    . ' data-ai-done="' . e(t('admin.downloads.ai_done')) . '"'
    . ' data-ai-failed="' . e(t('admin.downloads.ai_failed')) . '"';
?>
<div class="panel">
    <h2><?= e(t('admin.downloads.api_key_title')) ?></h2>
    <form class="form" method="post">
        <input type="hidden" name="action" value="admin_api_key_save">
        <input type="hidden" name="csrf" value="<?= e($user['csrf_token']) ?>">
        <input type="hidden" name="back" value="downloads">
        <label>
            <span><?= e(t('admin.downloads.api_key_label')) ?></span>
            <input name="api_key" type="password" autocomplete="new-password" placeholder="<?= e(t('admin.downloads.api_key_placeholder')) ?>" required>
        </label>
        <p class="form-hint">
            <?= $hasAiKey
                ? e(t('admin.downloads.api_key_saved', ['mask' => (string) ($user['api_key_mask'] ?? '')]))
                : e(t('admin.downloads.api_key_missing')) ?>
        </p>
        <div class="form-actions">
            <button class="btn" type="submit"><?= e(t('admin.downloads.api_key_save')) ?></button>
        </div>
    </form>
</div>

<?php if ($platforms === []): ?>
    <div class="flash error">
        <?= e(t('admin.downloads.no_platforms')) ?>
        <a href="<?= e(admin_url(['page' => 'download_platforms'])) ?>"><?= e(t('admin.nav.download_platforms')) ?></a>
    </div>
<?php else: ?>
    <div class="panel">
        <h2><?= e(t('admin.downloads.upload_title')) ?></h2>
        <form class="form" method="post" enctype="multipart/form-data" data-upload>
            <input type="hidden" name="action" value="download_version_create">
            <input type="hidden" name="csrf" value="<?= e($user['csrf_token']) ?>">
            <input type="hidden" name="back" value="downloads">
            <div class="form-grid">
                <label>
                    <span><?= e(t('admin.downloads.platform')) ?></span>
                    <select name="platform_id" required>
                        <?php foreach ($platforms as $platform): ?>
                            <option value="<?= e($platform['id']) ?>"><?= e($platform['name_zh']) ?><?= $platform['name_en'] !== '' ? ' / ' . e($platform['name_en']) : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>
                    <span><?= e(t('admin.downloads.name_zh')) ?></span>
                    <input name="name_zh" maxlength="128" required placeholder="<?= e(t('admin.downloads.name_placeholder')) ?>">
                </label>
                <label>
                    <span><?= e(t('admin.downloads.name_en')) ?></span>
                    <input name="name_en" maxlength="128">
                </label>
                <label>
                    <span><?= e(t('admin.downloads.edition_zh')) ?></span>
                    <input name="edition_zh" maxlength="64" value="<?= e(t('admin.downloads.edition_default')) ?>" required>
                </label>
                <label>
                    <span><?= e(t('admin.downloads.edition_en')) ?></span>
                    <input name="edition_en" maxlength="64" value="Standard Edition">
                </label>
                <label>
                    <span><?= e(t('admin.downloads.version')) ?></span>
                    <input name="version" maxlength="64" placeholder="<?= e(t('admin.downloads.version_placeholder')) ?>" required>
                </label>
                <label>
                    <span><?= e(t('admin.downloads.download_name')) ?></span>
                    <input name="download_name" maxlength="160" placeholder="<?= e(t('admin.downloads.download_name_placeholder')) ?>">
                </label>
                <label>
                    <span><?= e(t('admin.downloads.sort')) ?></span>
                    <input name="sort" type="number" value="0">
                </label>
            </div>
            <label>
                <span><?= e(t('admin.downloads.notes_zh')) ?></span>
                <textarea name="notes_zh" rows="2" maxlength="500"></textarea>
            </label>
            <label>
                <span><?= e(t('admin.downloads.notes_en')) ?></span>
                <textarea name="notes_en" rows="2" maxlength="500"></textarea>
            </label>
            <label>
                <span><?= e(t('admin.downloads.file')) ?></span>
                <input name="file" type="file" accept="<?= e($accept) ?>" required>
            </label>
            <p class="form-hint"><?= e(t('admin.downloads.download_name_hint')) ?></p>
            <p class="form-hint"><?= e(t('admin.downloads.hint')) ?></p>
            <div class="ai-row">
                <button class="btn" type="button"<?= $aiAttrs ?><?= $hasAiKey ? '' : ' disabled' ?>><?= e(t('admin.downloads.ai_generate')) ?></button>
                <span class="form-hint" data-ai-status></span>
            </div>
            <div class="form-actions">
                <button class="btn primary" type="submit"><?= e(t('admin.downloads.upload')) ?></button>
            </div>
        </form>
    </div>
<?php endif; ?>

<?php if ($versions === []): ?>
    <div class="panel muted"><?= e(t('admin.downloads.empty')) ?></div>
<?php endif; ?>

<?php foreach ($platforms as $platform): ?>
    <?php $rows = $groups[(string) $platform['id']] ?? []; ?>
    <section class="panel">
        <h2>
            <?= e($platform['name_zh']) ?>
            <span class="muted"><?= e($platform['code']) ?></span>
            <span class="muted">· <?= e(t('admin.downloads.group_count', ['count' => count($rows)])) ?></span>
        </h2>
        <?php if ($rows === []): ?>
            <p class="muted"><?= e(t('admin.downloads.category_empty')) ?></p>
        <?php else: ?>
            <table>
                <thead>
                <tr>
                    <th><?= e(t('admin.downloads.name_zh')) ?></th>
                    <th><?= e(t('admin.downloads.file')) ?></th>
                    <th><?= e(t('admin.downloads.size')) ?> / <?= e(t('admin.downloads.downloads')) ?></th>
                    <th><?= e(t('admin.downloads.notes_zh')) ?></th>
                    <th><?= e(t('admin.common.actions')) ?></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $version): ?>
                    <tr>
                        <td>
                            <strong><?= e($version['name_zh']) ?></strong>
                            <?php if ($version['name_en'] !== ''): ?>
                                <div class="muted"><?= e($version['name_en']) ?></div>
                            <?php endif; ?>
                            <div class="muted">
                                <?= e($version['edition_zh']) ?><?= $version['edition_en'] !== '' ? ' / ' . e($version['edition_en']) : '' ?>
                                · <?= e($version['version']) ?>
                            </div>
                        </td>
                        <td>
                            <div class="mono key-cell"><?= e($version['download_name']) ?></div>
                            <div class="muted mono"><?= e($version['file_name']) ?></div>
                        </td>
                        <td>
                            <?= e(fmt_bytes((int) $version['size'])) ?>
                            <div class="muted"><?= (int) $version['downloads'] ?></div>
                        </td>
                        <td class="preview" title="<?= e($version['notes_zh']) ?>"><?= e($version['notes_zh']) ?: '—' ?></td>
                        <td>
                            <details class="row-detail">
                                <summary><?= e(t('admin.downloads.edit')) ?></summary>
                                <form class="stack-form" method="post" enctype="multipart/form-data" data-upload>
                                    <input type="hidden" name="action" value="download_version_update">
                                    <input type="hidden" name="csrf" value="<?= e($user['csrf_token']) ?>">
                                    <input type="hidden" name="back" value="downloads">
                                    <input type="hidden" name="id" value="<?= e($version['id']) ?>">
                                    <div class="form-grid">
                                        <label>
                                            <span><?= e(t('admin.downloads.platform')) ?></span>
                                            <select name="platform_id">
                                                <?php foreach ($platforms as $item): ?>
                                                    <option value="<?= e($item['id']) ?>"<?= $item['id'] === $version['platform_id'] ? ' selected' : '' ?>><?= e($item['name_zh']) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </label>
                                        <label><span><?= e(t('admin.downloads.name_zh')) ?></span><input name="name_zh" maxlength="128" value="<?= e($version['name_zh']) ?>" required></label>
                                        <label><span><?= e(t('admin.downloads.name_en')) ?></span><input name="name_en" maxlength="128" value="<?= e($version['name_en']) ?>"></label>
                                        <label><span><?= e(t('admin.downloads.edition_zh')) ?></span><input name="edition_zh" maxlength="64" value="<?= e($version['edition_zh']) ?>" required></label>
                                        <label><span><?= e(t('admin.downloads.edition_en')) ?></span><input name="edition_en" maxlength="64" value="<?= e($version['edition_en']) ?>"></label>
                                        <label><span><?= e(t('admin.downloads.version')) ?></span><input name="version" maxlength="64" value="<?= e($version['version']) ?>" required></label>
                                        <label><span><?= e(t('admin.downloads.download_name')) ?></span><input name="download_name" maxlength="160" value="<?= e($version['download_name']) ?>"></label>
                                        <label><span><?= e(t('admin.downloads.sort')) ?></span><input name="sort" type="number" value="<?= (int) $version['sort'] ?>"></label>
                                    </div>
                                    <label><span><?= e(t('admin.downloads.notes_zh')) ?></span><textarea name="notes_zh" rows="2" maxlength="500"><?= e($version['notes_zh']) ?></textarea></label>
                                    <label><span><?= e(t('admin.downloads.notes_en')) ?></span><textarea name="notes_en" rows="2" maxlength="500"><?= e($version['notes_en']) ?></textarea></label>
                                    <label><span><?= e(t('admin.downloads.replace_file')) ?></span><input name="file" type="file" accept="<?= e($accept) ?>"></label>
                                    <div class="ai-row">
                                        <button class="btn" type="button"<?= $aiAttrs ?><?= $hasAiKey ? '' : ' disabled' ?>><?= e(t('admin.downloads.ai_generate')) ?></button>
                                        <span class="form-hint" data-ai-status></span>
                                    </div>
                                    <button class="btn primary" type="submit"><?= e(t('admin.downloads.update')) ?></button>
                                </form>
                            </details>
                            <form method="post" data-confirm="<?= e(t('admin.downloads.confirm_delete')) ?>">
                                <input type="hidden" name="action" value="download_version_delete">
                                <input type="hidden" name="csrf" value="<?= e($user['csrf_token']) ?>">
                                <input type="hidden" name="back" value="downloads">
                                <input type="hidden" name="id" value="<?= e($version['id']) ?>">
                                <button class="link danger" type="submit"><?= e(t('common.delete')) ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
<?php endforeach; ?>
<?php require __DIR__ . '/_pager.php'; ?>
