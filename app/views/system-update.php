<?php

declare(strict_types=1);
$u = require_perm('admin.updates');
update_dirs();
update_cleanup_incoming();
$error = '';
$plan = $_SESSION['update_plan'] ?? null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'upload') {
            if (empty($_FILES['update_zip']) || $_FILES['update_zip']['error'] !== UPLOAD_ERR_OK) {
                throw new RuntimeException(t('err_upload_failed'));
            }
            if ($_FILES['update_zip']['size'] > min(ini_bytes('upload_max_filesize'), ini_bytes('post_max_size'))) {
                throw new RuntimeException(t('err_zip_size'));
            }
            $dest = update_storage('incoming/'.bin2hex(random_bytes(12)).'.zip');
            if (!move_uploaded_file($_FILES['update_zip']['tmp_name'], $dest)) {
                throw new RuntimeException(t('err_upload_save'));
            }
            try {
                $plan = update_make_plan($dest);
            } catch (Throwable $validationError) {
                update_remove_incoming($dest);
                throw $validationError;
            }
            $_SESSION['update_plan'] = ['zip' => $dest,'manifest' => $plan['manifest'],'create' => $plan['create'],'replace' => $plan['replace'],'delete' => $plan['delete']];
            flash('ok', t('package_validated'));
            redirect(app_url('system-update'));
        } elseif ($action === 'apply') {
            if (!$plan || !is_file($plan['zip'])) {
                throw new RuntimeException(t('err_upload_validate_first'));
            }
            $q = db()->prepare('SELECT password_hash FROM users WHERE id=?');
            $q->execute([$u['id']]);
            if (!password_verify((string)($_POST['password'] ?? ''), (string)$q->fetchColumn())) {
                throw new RuntimeException(t('err_admin_password'));
            }
            if (empty($_POST['understand'])) {
                throw new RuntimeException(t('err_confirm_update'));
            }
            $m = update_validate($plan['zip']);
            $zipToDelete = $plan['zip'];
            update_history_add('started', trim((string)file_get_contents(update_root().'/VERSION')), $m['version'], 'Package validated');
            update_apply($zipToDelete, $m);
            update_remove_incoming($zipToDelete);
            unset($_SESSION['update_plan']);
            flash('ok', t('update_applied'));
            redirect(app_url('system-update'));
        } elseif ($action === 'rollback') {
            if (empty($_POST['understand'])) {
                throw new RuntimeException(t('err_confirm_update'));
            }
            update_rollback_latest((string)($_POST['password'] ?? ''));
            flash('ok', t('update_rollback_success'));
            redirect(app_url('system-update'));
        } elseif ($action === 'manual_maintenance_toggle') {
            $q = db()->prepare('SELECT password_hash FROM users WHERE id=?');
            $q->execute([$u['id']]);
            if (!password_verify((string)($_POST['password'] ?? ''), (string)$q->fetchColumn())) {
                throw new RuntimeException(t('err_admin_password'));
            }
            $manual = setting('maintenance_mode', '0') === '1';
            $flag = update_storage('maintenance.flag');
            if (!$manual) {
                if (is_file($flag)) {
                    throw new RuntimeException(t('maintenance_update_active'));
                }if (!is_dir(dirname($flag)) && !mkdir(dirname($flag), 0750, true) && !is_dir(dirname($flag))) {
                    throw new RuntimeException(t('maintenance_flag_write_failed'));
                }$previousVersion = session_global_version();
                save_setting('maintenance_message', trim((string)($_POST['maintenance_message'] ?? '')));
                save_setting('maintenance_session_version', (string)($previousVersion + 1));
                try {
                    db()->exec('DELETE FROM trusted_devices');
                } catch (Throwable $e) {
                }if (file_put_contents($flag, 'manual maintenance '.gmdate('c'), LOCK_EX) === false) {
                    save_setting('maintenance_session_version', (string)$previousVersion);
                    save_setting('maintenance_message', '');
                    throw new RuntimeException(t('maintenance_flag_write_failed'));
                }save_setting('maintenance_mode', '1');
                add_history(null, 'Maintenance enabled', null, 'Manual maintenance enabled');
            } else {
                save_setting('maintenance_mode', '0');
                save_setting('maintenance_message', '');
                if (is_file($flag)) {
                    @unlink($flag);
                }add_history(null, 'Maintenance disabled', null, 'Manual maintenance disabled');
            }
            flash('ok', $manual ? t('maintenance_disabled') : t('maintenance_enabled'));
            redirect(app_url('system-update'));
        } elseif ($action === 'maintenance_off') {
            update_exit_maintenance((string)($_POST['password'] ?? ''));
            flash('ok', t('maintenance_disabled'));
            redirect(app_url('system-update'));
        }
    } catch (Throwable $e) {
        if (isset($plan['zip'])) {
            update_remove_incoming((string)$plan['zip']);
        }$error = $e->getMessage();
    }
}
$history = json_decode((string)@file_get_contents(update_history_file()), true) ?: [];
$version = trim((string)file_get_contents(update_root().'/VERSION'));
page_header(t('admin_updates'));
admin_fnctrl_tabs('system-update');
if ($error !== '') {
    echo '<div class="alert error">'.h(app_relative_path_text($error)).'</div>';
} if (str_contains($version, '-test')) {
    echo '<div class="alert warn">'.h(t('test_package_warning')).'</div>';
}
$phpUploadLimit = min(ini_bytes('upload_max_filesize'), ini_bytes('post_max_size'));
$phpUploadLimitLabel = number_format($phpUploadLimit / 1048576, 0).' MB';
echo '<section class="card"><h2>'.h(t('upload_update')).'</h2><p>'.h(t('system_update_intro')).' '.h(t('zip_maximum')).': '.h($phpUploadLimitLabel).' ('.h(t('php_upload_limit')).').</p><p class="muted update-signing-status">'.h(t(update_signing_enabled() ? 'update_signing_on' : 'update_signing_off')).'</p><form method="post" enctype="multipart/form-data">'.csrf_field().'<input type="hidden" name="action" value="upload"><label>'.h(t('update_zip')).'<input type="file" name="update_zip" accept=".zip,application/zip" required></label><button class="btn-secondary">'.h(t('validate_package')).'</button></form></section>';
if ($plan) {
    $m = $plan['manifest'];
    echo '<section class="card update-plan-card"><h2>'.h(t('update_plan')).'</h2><p><b>'.h($version).' → '.h($m['version']).'</b></p><p>'.h(app_relative_path_text((string)($m['notes'] ?? ''))).'</p><button type="button" class="btn-primary" data-open-update-dialog>'.h(t('apply_update_dialog')).'</button><dialog class="confirm-dialog" id="apply-update-dialog"><form method="post" class="confirm-dialog-form">'.csrf_field().'<input type="hidden" name="action" value="apply"><div class="dialog-head"><h2>'.h(t('apply_update_dialog')).'</h2><button type="button" data-close-confirm aria-label="'.h(t('close')).'">×</button></div><p><b>'.h($version).' → '.h($m['version']).'</b></p><p>'.h(t('update_backup_reminder')).'</p><h3>'.h(t('migrations')).'</h3><ul>';
    foreach ($m['migrations'] as $f) {
        echo '<li>'.h($f).'</li>';
    }echo '</ul><details><summary>'.h(t('details')).'</summary><h3>'.h(t('create')).'</h3><ul>';
    foreach ($plan['create'] as $f) {
        echo '<li>'.h($f).'</li>';
    }echo '</ul><h3>'.h(t('replace')).'</h3><ul>';
    foreach ($plan['replace'] as $f) {
        echo '<li>'.h($f).'</li>';
    }echo '</ul><h3>'.h(t('delete')).'</h3><ul>';
    foreach ($plan['delete'] as $f) {
        echo '<li>'.h($f).'</li>';
    }echo '</ul><h3>'.h(t('migrations')).'</h3><ul>';
    foreach ($m['migrations'] as $f) {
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
echo '<section class="card rollback-card"><h2>'.h(t('revert')).'</h2><p>'.h(t('rollback_intro')).'</p><button type="button" class="btn-danger" data-open-update-dialog="rollback">'.h(t('rollback_dialog')).'</button><dialog class="confirm-dialog" id="rollback-update-dialog"><form method="post" class="confirm-dialog-form">'.csrf_field().'<input type="hidden" name="action" value="rollback"><div class="dialog-head"><h2>'.h(t('rollback_dialog')).'</h2><button type="button" data-close-confirm aria-label="'.h(t('close')).'">×</button></div><p>'.h(t('rollback_intro')).'</p><label>'.h(t('confirm_admin_password')).'<input type="password" name="password" autocomplete="current-password" required></label><label class="dialog-check"><input type="checkbox" name="understand" value="1"> '.h(t('confirm_update_understand')).'</label><button class="btn-danger" type="submit" disabled>'.h(t('confirm_caps')).'</button></form></dialog></section><section class="card"><h2>'.h(t('recent_updates')).'</h2><div class="tablewrap update-history-wrap"><table class="update-history-table"><thead><tr><th>'.h(t('date')).'</th><th>'.h(t('status')).'</th><th>'.h(t('from_to')).'</th><th>'.h(t('user')).'</th><th>'.h(t('details')).'</th></tr></thead><tbody>';
$ordered = $history;
usort($ordered, static fn ($a, $b) => strcmp((string)($b['at'] ?? ''), (string)($a['at'] ?? '')));
$consumed = [];
$grouped = [];
foreach ($ordered as $i => $entry) {
    if (isset($consumed[$i])) {
        continue;
    }$status = (string)($entry['status'] ?? '');
    $from = (string)($entry['from'] ?? '');
    $to = (string)($entry['to'] ?? '');
    $combined = $entry;
    $detail = (string)($entry['detail'] ?? '');
    if (in_array($status, ['applied','failed','migration_failed','rolled back','rollback_incomplete'], true)) {
        $time = strtotime((string)($entry['at'] ?? ''));
        foreach ($ordered as $j => $candidate) {
            if ($j <= $i || isset($consumed[$j]) || (string)($candidate['status'] ?? '') !== 'started' || (string)($candidate['from'] ?? '') !== $from || (string)($candidate['to'] ?? '') !== $to) {
                continue;
            }$candidateTime = strtotime((string)($candidate['at'] ?? ''));
            if ($time !== false && $candidateTime !== false && abs($time - $candidateTime) <= 3600) {
                $consumed[$j] = true;
                $candidateDetail = (string)($candidate['detail'] ?? '');
                $detail = trim($candidateDetail.($candidateDetail !== '' && $detail !== '' ? '; ' : '').$detail);
                break;
            }
        }
    }
    $combined['detail'] = $detail;
    $grouped[] = $combined;
}
foreach (array_slice($grouped, 0, 10) as $h) {
    $rawStatus = (string)($h['status'] ?? '');
    $statusKey = match($rawStatus) {
        'applied' => 'update_status_applied','started' => 'update_status_started','failed','migration_failed' => 'update_status_failed','rolled back' => 'update_status_rolled_back','rollback_incomplete' => 'update_status_rollback_incomplete',default => 'update_status_started'
    };
    $date = '';
    try {
        $dt = new DateTimeImmutable((string)($h['at'] ?? ''));
        $date = $dt->setTimezone(app_timezone())->format('d-m-Y H:i');
    } catch (Throwable) {
        $date = (string)($h['at'] ?? '');
    }$detail = (string)($h['detail'] ?? '');
    $migration = '';
    if (preg_match('/(?:migration|migrations)\s*:?\s*([0-9][A-Za-z0-9_.-]+\.sql)/i', $detail, $mm)) {
        $migration = $mm[1];
    }$friendly = str_contains(strtolower($detail), 'backup') ? t('update_backup_created') : '';
    if ($migration !== '') {
        $friendly .= ($friendly !== '' ? ' · ' : '').t('update_migration_label', ['file' => $migration]);
    }if ($friendly === '') {
        $friendly = app_relative_path_text($detail);
    }echo '<tr><td>'.h($date).'</td><td><span class="pill update-status-'.h($rawStatus === 'applied' ? 'success' : (in_array($rawStatus, ['failed','migration_failed'], true) ? 'error' : ($rawStatus === 'rolled back' ? 'muted' : 'warn'))).'">'.h(t($statusKey)).'</span></td><td>'.h(($h['from'] ?? '').' → '.($h['to'] ?? '')).'</td><td>'.h($h['user'] ?? '').'</td><td title="'.h($detail).'">'.h($friendly).'</td></tr>';
}
echo '</tbody></table></div></section>';
update_cleanup_old_backups();
echo '<script src="'.h(asset_url('assets/system-update.js')).'"></script>';
page_footer();
