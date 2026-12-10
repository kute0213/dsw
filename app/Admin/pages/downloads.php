<?php
/** @var array $downloads */
$platforms = ['android', 'ios', 'windows', 'macos', 'linux', 'other'];
?>
<div class="panel">
    <h2><?= e(t('admin.downloads.upload_title')) ?></h2>
    <form class="form" method="post" enctype="multipart/form-data" data-upload>
        <input type="hidden" name="action" value="download_upload">
        <input type="hidden" name="csrf" value="<?= e($user['csrf_token']) ?>">
        <input type="hidden" name="back" value="downloads">
        <div class="form-grid">
            <label>
                <span><?= e(t('admin.downloads.name')) ?></span>
                <input name="name" maxlength="128" required placeholder="<?= e(t('admin.downloads.name_placeholder')) ?>">
            </label>
            <label>
                <span><?= e(t('admin.downloads.version')) ?></span>
                <input name="version" maxlength="64" placeholder="<?= e(t('admin.downloads.version_placeholder')) ?>">
            </label>
            <label>
                <span><?= e(t('admin.downloads.platform')) ?></span>
                <select name="platform">
                    <?php foreach ($platforms as $platform): ?>
                        <option value="<?= e($platform) ?>"<?= $platform === 'other' ? ' selected' : '' ?>><?= e(t('admin.downloads.platform.' . $platform)) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>
                <span><?= e(t('admin.downloads.file_name')) ?></span>
                <input name="file_name" maxlength="120" placeholder="<?= e(t('admin.downloads.file_name_placeholder')) ?>">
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
            <input name="file" type="file" required accept=".apk,.aab,.ipa,.exe,.msi,.dmg,.pkg,.zip,.7z,.rar,.tar,.gz,.deb,.rpm,.appimage">
        </label>
        <p class="form-hint"><?= e(t('admin.downloads.hint')) ?></p>
        <div class="form-actions">
            <button class="btn primary" type="submit"><?= e(t('admin.downloads.upload')) ?></button>
        </div>
    </form>
</div>

<div class="panel">
    <table>
        <thead>
        <tr>
            <th><?= e(t('admin.downloads.name')) ?></th>
            <th><?= e(t('admin.downloads.version')) ?></th>
            <th><?= e(t('admin.downloads.platform')) ?></th>
            <th><?= e(t('admin.downloads.file_name')) ?></th>
            <th><?= e(t('admin.downloads.size')) ?></th>
            <th><?= e(t('admin.downloads.downloads')) ?></th>
            <th><?= e(t('admin.common.created_at')) ?></th>
            <th><?= e(t('admin.common.actions')) ?></th>
        </tr>
        </thead>
        <tbody>
        <?php if ($downloads === []): ?>
            <tr><td colspan="8" class="muted"><?= e(t('admin.downloads.empty')) ?></td></tr>
        <?php endif; ?>
        <?php foreach ($downloads as $item): ?>
            <tr>
                <td><?= e($item['name']) ?></td>
                <td class="mono"><?= e($item['version'] !== '' ? $item['version'] : '—') ?></td>
                <td><?= e(t('admin.downloads.platform.' . $item['platform'])) ?></td>
                <td class="mono"><?= e($item['fileName']) ?></td>
                <td class="muted"><?= e(fmt_bytes($item['size'])) ?></td>
                <td><?= (int) $item['downloads'] ?></td>
                <td class="muted"><?= e(fmt_ms($item['createdAt'])) ?></td>
                <td class="actions">
                    <form class="mini" method="post" data-confirm="<?= e(t('admin.downloads.confirm_delete')) ?>">
                        <input type="hidden" name="action" value="download_delete">
                        <input type="hidden" name="csrf" value="<?= e($user['csrf_token']) ?>">
                        <input type="hidden" name="id" value="<?= e($item['id']) ?>">
                        <button class="link danger" type="submit"><?= e(t('common.delete')) ?></button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
