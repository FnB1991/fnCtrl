<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/pages/update-database.php';
/**
 * Set up by app/pages/update-database.php (shared request setup, same scope):
 * @var string $backup
 * @var array<mixed> $u
 * @var array<mixed> $current
 * @var string $error
 * @var list<string> $pending
 */
page_header(t('admin_database'));
admin_fnctrl_tabs('update-database');
$dbName = to_str(config_value('db', 'name') ?? '');
$version = trim((string)@file_get_contents(dirname(__DIR__, 2).'/VERSION'));
$pendingCount = count($pending);
/** @param array<mixed> $snapshot */
function render_migration_details(array $snapshot): void
{
    echo '<div class="tablewrap"><table class="grid stack-table"><thead><tr><th>'.h(t('table')).'</th><th>'.h(t('columns')).'</th></tr></thead><tbody>';
    foreach (to_arr($snapshot['tables']) as $table => $columns) {
        echo '<tr><td data-label="'.h(t('table')).'">'.h($table).'</td><td data-label="'.h(t('columns')).'">'.h(implode(', ', to_str_list($columns))).'</td></tr>';
    }echo '</tbody></table></div><p><strong>'.h(t('applied_migrations')).':</strong> '.h($snapshot['applied'] ? implode(', ', to_str_list($snapshot['applied'])) : t('none')).'</p>';
}
?>
<?php if ($error !== ''):?><div class="alert error"><span class="db-status-dot error"></span><?=h(t('database_last_error', ['error' => $error]))?></div><?php endif;?>
<?php if (!$error && $pendingCount === 0):?><section class="card database-status-card"><p class="database-status-line"><span class="db-status-dot success"></span><strong><?=h(t('database_updated'))?></strong></p><p class="muted"><?=h(t('database_summary', ['name' => $dbName,'tables' => (string)count(to_arr($current['tables'])),'migrations' => (string)count(to_arr($current['applied'])),'version' => $version]))?></p><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="backup"><button class="btn-secondary"><?=h(t('create_backup_now'))?></button></form></section>
<details class="card database-technical"><summary><?=h(t('database_technical_details'))?></summary><?php render_migration_details($current);?></details>
<?php elseif (!$error):?><section class="card database-status-card"><p class="database-status-line"><span class="db-status-dot warn"></span><strong><?=h(t('database_pending_count', ['count' => (string)$pendingCount]))?></strong></p><ol><?php foreach ($pending as $m):?><li><?=h($m)?></li><?php endforeach;?></ol><button type="button" class="btn-primary" id="open-migration-confirm"><?=h(t('database_update_button'))?></button></section>
<dialog id="migrationConfirmDialog" class="admin-dialog"><div class="dialog-content"><div class="dialog-head"><h2><?=h(t('confirm_migrations_title'))?></h2><button type="button" class="icon-btn" data-close-migration aria-label="<?=h(t('close'))?>">×</button></div><p><?=h(t('confirm_migrations_text'))?></p><ul><?php foreach ($pending as $m):?><li><?=h($m)?></li><?php endforeach;?></ul><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="migrate"><input type="hidden" name="confirm" value="yes"><label class="understand-check"><input type="checkbox" id="understand-migrations" name="understand" value="1"> <span><?=h(t('understand_migrations'))?></span></label><div class="dialog-actions"><button type="button" class="btn-secondary" data-close-migration><?=h(t('cancel'))?></button><button class="btn-primary" id="confirm-migration-submit" disabled><?=h(t('confirm_and_update'))?></button></div></form></div></dialog>
<details class="card database-technical"><summary><?=h(t('database_technical_details'))?></summary><?php render_migration_details($current);?></details><?php endif;?>
<?php if ($backup !== ''):?><div class="card"><h2><?=h(t('backup_download'))?></h2><?php if (($u['role'] ?? '') === 'admin'):?><form method="post" action="<?=h(app_url('download-backup'))?>" class="backup-download-form"><?=csrf_field()?><input type="hidden" name="file" value="<?=h($backup)?>"><label><?=h(t('current_password'))?><input type="password" name="confirm_password" autocomplete="current-password" required></label><button class="btn btn-secondary"><?=h(t('download_backup'))?></button><?php if (str_ends_with($backup, '.fncb')):?><small class="field-help"><?=h(t('backup_encrypted_note'))?></small><?php endif;?></form><?php else:?><p class="muted"><?=h(t('backup_download_admin_only'))?></p><?php endif;?></div><?php endif;?>
<script src="<?=h(asset_url('assets/update-database.js'))?>" defer></script><?php page_footer();?>