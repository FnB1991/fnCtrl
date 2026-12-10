<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/pages/system-update.php';
/**
 * Set up by app/pages/system-update.php (shared request setup, same scope):
 * @var string $error
 * @var mixed $plan
 */
$history = json_decode((string)@file_get_contents(update_history_file()), true) ?: [];
$version = trim((string)file_get_contents(update_root().'/VERSION'));
page_header(t('admin_updates'));
admin_fnctrl_tabs('system-update');
if ($error !== '') {
    echo '<div class="alert error">'.h(app_relative_path_text($error)).'</div>';
} if (str_contains($version, '-test')) {
    echo '<div class="alert warn">'.h(t('test_package_warning')).'</div>';
}
// 2.7.0: update offered by the supplier's licence server for exactly this version
$offer = update_online_offer();
if ($offer !== null && !$plan) {
    echo '<section class="card update-offer-card"><h2>'.h(t('update_online_title')).': '.h($version).' → '.h($offer['version']).'</h2><p>'.h(t('update_online_intro', ['version' => $offer['version'], 'current' => $version])).'</p>';
    if ($offer['notes'] !== '') {
        echo '<details><summary>'.h(t('update_online_notes')).'</summary><p class="update-offer-notes">'.nl2br(h($offer['notes']), false).'</p></details>';
    }
    echo '<form method="post">'.csrf_field().'<input type="hidden" name="action" value="download_offer"><button class="btn-primary">'.h(t('update_online_download')).'</button></form></section>';
} elseif (setting('license_text', '') !== '' && !$plan) {
    $entitled = update_online_entitlement();
    echo '<p class="muted update-offer-none">'.h(t(match ($entitled) {
        true => 'update_online_latest', false => 'update_online_not_included', default => 'update_online_none'
    }, ['version' => $version])).'</p>';
}
$phpUploadLimit = min(ini_bytes('upload_max_filesize'), ini_bytes('post_max_size'));
$phpUploadLimitLabel = number_format($phpUploadLimit / 1048576, 0).' MB';
echo '<section class="card"><h2>'.h(t('upload_update')).'</h2><p>'.h(t('system_update_intro')).' '.h(t('zip_maximum')).': '.h($phpUploadLimitLabel).' ('.h(t('php_upload_limit')).').</p><p class="muted update-signing-status">'.h(t(update_signing_enabled() ? 'update_signing_on' : 'update_signing_off')).'</p><form method="post" enctype="multipart/form-data">'.csrf_field().'<input type="hidden" name="action" value="upload"><label>'.h(t('update_zip')).'<input type="file" name="update_zip" accept=".zip,application/zip" required></label><button class="btn-secondary">'.h(t('validate_package')).'</button></form></section>';
if ($plan) {
    $m = to_arr(to_arr($plan)['manifest']);
    echo '<section class="card update-plan-card"><h2>'.h(t('update_plan')).'</h2><p><b>'.h($version).' → '.h($m['version']).'</b></p><p>'.h(app_relative_path_text(to_str($m['notes'] ?? ''))).'</p><button type="button" class="btn-primary" data-open-update-dialog>'.h(t('apply_update_dialog')).'</button><dialog class="confirm-dialog" id="apply-update-dialog"><form method="post" class="confirm-dialog-form">'.csrf_field().'<input type="hidden" name="action" value="apply"><div class="dialog-head"><h2>'.h(t('apply_update_dialog')).'</h2><button type="button" data-close-confirm aria-label="'.h(t('close')).'">×</button></div><p><b>'.h($version).' → '.h($m['version']).'</b></p><p>'.h(t('update_backup_reminder')).'</p><h3>'.h(t('migrations')).'</h3><ul>';
    foreach (to_arr($m['migrations']) as $f) {
        echo '<li>'.h($f).'</li>';
    }echo '</ul><details><summary>'.h(t('details')).'</summary><h3>'.h(t('create')).'</h3><ul>';
    foreach (to_arr(to_arr($plan)['create']) as $f) {
        echo '<li>'.h($f).'</li>';
    }echo '</ul><h3>'.h(t('replace')).'</h3><ul>';
    foreach (to_arr(to_arr($plan)['replace']) as $f) {
        echo '<li>'.h($f).'</li>';
    }echo '</ul><h3>'.h(t('delete')).'</h3><ul>';
    foreach (to_arr(to_arr($plan)['delete']) as $f) {
        echo '<li>'.h($f).'</li>';
    }echo '</ul><h3>'.h(t('migrations')).'</h3><ul>';
    foreach (to_arr($m['migrations']) as $f) {
        echo '<li>'.h($f).'</li>';
    }echo '</ul></details><label>'.h(t('confirm_admin_password')).'<input type="password" name="password" autocomplete="current-password" required></label><label class="dialog-check"><input type="checkbox" name="understand" value="1"> '.h(t('confirm_update_understand')).'</label><button class="btn-primary" type="submit" disabled>'.h(t('confirm_caps')).'</button></form></dialog></section>';
}
$manualMaintenance = setting('maintenance_mode', '0') === '1';
$flagMaintenance = is_file(update_storage('maintenance.flag'));
echo '<section class="card manual-maintenance-card"><h2>'.h(t('manual_maintenance_title')).'</h2><p>'.h(t('maintenance_state')).': <strong>'.h($manualMaintenance ? t('maintenance_enabled_state') : ($flagMaintenance ? t('maintenance_update_state') : t('maintenance_disabled_state'))).'</strong></p>';
if (!$manualMaintenance && !$flagMaintenance) {
    echo '<form method="post">'.csrf_field().'<input type="hidden" name="action" value="manual_maintenance_toggle"><label>'.h(t('maintenance_optional_message')).'<textarea name="maintenance_message" rows="2" maxlength="500"></textarea></label><label>'.h(t('maintenance_password')).'<input type="password" name="password" required autocomplete="current-password"></label><button class="btn-primary">'.h(t('maintenance_enable')).'</button></form>';
} elseif ($manualMaintenance) {
    echo '<p>'.h(maintenance_message()).'</p><form method="post">'.csrf_field().'<input type="hidden" name="action" value="manual_maintenance_toggle"><label>'.h(t('maintenance_password')).'<input type="password" name="password" required autocomplete="current-password"></label><button class="btn-danger">'.h(t('maintenance_disable')).'</button></form>';
} else {
    echo '<p>'.h(t('maintenance_update_notice')).'</p><form method="post">'.csrf_field().'<input type="hidden" name="action" value="maintenance_off"><label>'.h(t('maintenance_password')).'<input type="password" name="password" autocomplete="current-password" required></label><button class="btn-secondary">'.h(t('exit_maintenance')).'</button></form>';
}echo '</section>';
echo '<section class="card rollback-card"><h2>'.h(t('revert')).'</h2><p>'.h(t('rollback_intro')).'</p><button type="button" class="btn-danger" data-open-update-dialog="rollback">'.h(t('rollback_dialog')).'</button><dialog class="confirm-dialog" id="rollback-update-dialog"><form method="post" class="confirm-dialog-form">'.csrf_field().'<input type="hidden" name="action" value="rollback"><div class="dialog-head"><h2>'.h(t('rollback_dialog')).'</h2><button type="button" data-close-confirm aria-label="'.h(t('close')).'">×</button></div><p>'.h(t('rollback_intro')).'</p><label>'.h(t('confirm_admin_password')).'<input type="password" name="password" autocomplete="current-password" required></label><label class="dialog-check"><input type="checkbox" name="understand" value="1"> '.h(t('confirm_update_understand')).'</label><button class="btn-danger" type="submit" disabled>'.h(t('confirm_caps')).'</button></form></dialog></section><section class="card"><h2>'.h(t('recent_updates')).'</h2><div class="tablewrap update-history-wrap" tabindex="0" role="region" aria-label="'.h(t('recent_updates')).'"><table class="update-history-table stack-table"><thead><tr><th>'.h(t('date')).'</th><th>'.h(t('status')).'</th><th>'.h(t('from_to')).'</th><th>'.h(t('user')).'</th><th>'.h(t('details')).'</th></tr></thead><tbody>';
$ordered = to_arr($history);
usort($ordered, static fn ($a, $b) => strcmp(to_str(to_arr($b)['at'] ?? ''), to_str(to_arr($a)['at'] ?? '')));
$consumed = [];
$grouped = [];
foreach ($ordered as $i => $entry) {
    $entry = to_arr($entry);
    if (isset($consumed[$i])) {
        continue;
    }$status = to_str($entry['status'] ?? '');
    $from = to_str($entry['from'] ?? '');
    $to = to_str($entry['to'] ?? '');
    $combined = $entry;
    $detail = to_str($entry['detail'] ?? '');
    if (in_array($status, ['applied','failed','migration_failed','rolled back','rollback_incomplete'], true)) {
        $time = strtotime(to_str($entry['at'] ?? ''));
        foreach ($ordered as $j => $candidate) {
            $candidate = to_arr($candidate);
            if ($j <= $i || isset($consumed[$j]) || to_str($candidate['status'] ?? '') !== 'started' || to_str($candidate['from'] ?? '') !== $from || to_str($candidate['to'] ?? '') !== $to) {
                continue;
            }$candidateTime = strtotime(to_str($candidate['at'] ?? ''));
            if ($time !== false && $candidateTime !== false && abs($time - $candidateTime) <= 3600) {
                $consumed[$j] = true;
                $candidateDetail = to_str($candidate['detail'] ?? '');
                $detail = trim($candidateDetail.($candidateDetail !== '' && $detail !== '' ? '; ' : '').$detail);
                break;
            }
        }
    }
    $combined['detail'] = $detail;
    $grouped[] = $combined;
}
foreach (array_slice($grouped, 0, 10) as $h) {
    $rawStatus = to_str($h['status'] ?? '');
    $statusKey = match($rawStatus) {
        'applied' => 'update_status_applied','started' => 'update_status_started','failed','migration_failed' => 'update_status_failed','rolled back' => 'update_status_rolled_back','rollback_incomplete' => 'update_status_rollback_incomplete',default => 'update_status_started'
    };
    $date = '';
    try {
        $dt = new DateTimeImmutable(to_str($h['at'] ?? ''));
        $date = $dt->setTimezone(app_timezone())->format('d-m-Y H:i');
    } catch (Throwable) {
        $date = to_str($h['at'] ?? '');
    }$detail = $h['detail'];
    $migration = '';
    if (preg_match('/(?:migration|migrations)\s*:?\s*([0-9][A-Za-z0-9_.-]+\.sql)/i', $detail, $mm)) {
        $migration = $mm[1];
    }$friendly = str_contains(strtolower($detail), 'backup') ? t('update_backup_created') : '';
    if ($migration !== '') {
        $friendly .= ($friendly !== '' ? ' · ' : '').t('update_migration_label', ['file' => $migration]);
    }if ($friendly === '') {
        $friendly = app_relative_path_text($detail);
    }echo '<tr><td class="date-cell" data-label="'.h(t('date')).'">'.h($date).'</td><td data-label="'.h(t('status')).'"><span class="pill update-status-'.h($rawStatus === 'applied' ? 'success' : (in_array($rawStatus, ['failed','migration_failed'], true) ? 'error' : ($rawStatus === 'rolled back' ? 'muted' : 'warn'))).'">'.h(t($statusKey)).'</span></td><td data-label="'.h(t('from_to')).'">'.h(to_str($h['from'] ?? '').' → '.to_str($h['to'] ?? '')).'</td><td data-label="'.h(t('user')).'">'.h($h['user'] ?? '').'</td><td data-label="'.h(t('details')).'" title="'.h($detail).'">'.h($friendly).'</td></tr>';
}
echo '</tbody></table></div></section>';
update_cleanup_old_backups();
echo '<script src="'.h(asset_url('assets/system-update.js')).'"></script>';
page_footer();
