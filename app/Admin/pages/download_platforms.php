<?php
/** @var array $list */
/** @var array $counts */
$platforms = $list['rows'] ?? [];
$base = ['page' => 'download_platforms'];
?>
<div class="panel">
    <h2><?= e(t('admin.downloads.category.create_title')) ?></h2>
    <form class="form" method="post">
        <input type="hidden" name="action" value="download_platform_create">
        <input type="hidden" name="csrf" value="<?= e($user['csrf_token']) ?>">
        <input type="hidden" name="back" value="download_platforms">
        <div class="form-grid">
            <label>
                <span><?= e(t('admin.downloads.category.code')) ?></span>
                <input name="code" maxlength="32" placeholder="<?= e(t('admin.downloads.category.code_placeholder')) ?>" pattern="[a-z0-9][a-z0-9_-]{1,31}" required>
            </label>
            <label>
                <span><?= e(t('admin.downloads.category.name_zh')) ?></span>
                <input name="name_zh" maxlength="64" placeholder="<?= e(t('admin.downloads.category.name_placeholder')) ?>" required>
            </label>
            <label>
                <span><?= e(t('admin.downloads.category.name_en')) ?></span>
                <input name="name_en" maxlength="64" placeholder="<?= e(t('admin.downloads.category.name_placeholder')) ?>">
            </label>
            <label>
                <span><?= e(t('admin.downloads.sort')) ?></span>
                <input name="sort" type="number" value="0">
            </label>
        </div>
        <p class="form-hint"><?= e(t('admin.downloads.category.code_hint')) ?></p>
        <div class="form-actions">
            <button class="btn primary" type="submit"><?= e(t('admin.downloads.category.create')) ?></button>
        </div>
    </form>
</div>

<div class="panel">
    <h2><?= e(t('admin.downloads.category.list_title')) ?></h2>
    <?php if ($platforms === []): ?>
        <p class="muted"><?= e(t('admin.downloads.category.empty')) ?></p>
    <?php else: ?>
        <table>
            <thead>
            <tr>
                <th><?= e(t('admin.downloads.platform')) ?></th>
                <th><?= e(t('admin.downloads.category.code')) ?></th>
                <th><?= e(t('admin.downloads.category.versions')) ?></th>
                <th><?= e(t('admin.downloads.sort')) ?></th>
                <th><?= e(t('admin.common.actions')) ?></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($platforms as $platform): ?>
                <?php $count = (int) ($counts[(string) $platform['id']] ?? 0); ?>
                <tr>
                    <td>
                        <strong><?= e($platform['name_zh']) ?></strong>
                        <?php if ($platform['name_en'] !== ''): ?>
                            <div class="muted"><?= e($platform['name_en']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td class="mono"><?= e($platform['code']) ?></td>
                    <td><?= $count ?></td>
                    <td><?= (int) $platform['sort'] ?></td>
                    <td>
                        <details class="row-detail">
                            <summary><?= e(t('admin.downloads.edit')) ?></summary>
                            <form class="stack-form" method="post">
                                <input type="hidden" name="action" value="download_platform_update">
                                <input type="hidden" name="csrf" value="<?= e($user['csrf_token']) ?>">
                                <input type="hidden" name="back" value="download_platforms">
                                <input type="hidden" name="id" value="<?= e($platform['id']) ?>">
                                <div class="form-grid">
                                    <label><span><?= e(t('admin.downloads.category.code')) ?></span><input name="code" maxlength="32" value="<?= e($platform['code']) ?>" pattern="[a-z0-9][a-z0-9_-]{1,31}" required></label>
                                    <label><span><?= e(t('admin.downloads.category.name_zh')) ?></span><input name="name_zh" maxlength="64" value="<?= e($platform['name_zh']) ?>" required></label>
                                    <label><span><?= e(t('admin.downloads.category.name_en')) ?></span><input name="name_en" maxlength="64" value="<?= e($platform['name_en']) ?>"></label>
                                    <label><span><?= e(t('admin.downloads.sort')) ?></span><input name="sort" type="number" value="<?= (int) $platform['sort'] ?>"></label>
                                </div>
                                <button class="btn primary" type="submit"><?= e(t('admin.downloads.category.save')) ?></button>
                            </form>
                        </details>
                        <form method="post" data-confirm="<?= e(t('admin.downloads.category.confirm_delete')) ?>">
                            <input type="hidden" name="action" value="download_platform_delete">
                            <input type="hidden" name="csrf" value="<?= e($user['csrf_token']) ?>">
                            <input type="hidden" name="back" value="download_platforms">
                            <input type="hidden" name="id" value="<?= e($platform['id']) ?>">
                            <button class="link danger" type="submit"<?= $count > 0 ? ' disabled title="' . e(t('admin.downloads.category.has_versions')) . '"' : '' ?>><?= e(t('common.delete')) ?></button>
                        </form>
                        <?php if ($count > 0): ?>
                            <div class="muted"><?= e(t('admin.downloads.category.has_versions')) ?></div>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php require __DIR__ . '/_pager.php'; ?>
    <?php endif; ?>
</div>
