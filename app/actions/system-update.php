<?php

declare(strict_types=1);

/**
 * Set up by app/pages/system-update.php (shared request setup, same scope):
 * @var mixed $plan
 * @var array<mixed> $u
 */

// ARC-02: POST handling for the 'system-update' page. Runs from public/index.php after the route permission and the central
// CSRF check, with app/pages/system-update.php already loaded. A request that does not redirect or exit here goes on to
// render app/views/system-update.php in the same scope.
csrf_check();
try {
    $action = to_str($_POST['action'] ?? '');
    if ($action === 'upload') {
        if (empty($_FILES['update_zip']) || to_arr($_FILES['update_zip'])['error'] !== UPLOAD_ERR_OK) {
            throw new RuntimeException(t('err_upload_failed'));
        }
        if (to_arr($_FILES['update_zip'])['size'] > min(ini_bytes('upload_max_filesize'), ini_bytes('post_max_size'))) {
            throw new RuntimeException(t('err_zip_size'));
        }
        $dest = update_storage('incoming/'.bin2hex(random_bytes(12)).'.zip');
        if (!move_uploaded_file(to_str(to_arr($_FILES['update_zip'])['tmp_name']), $dest)) {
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
    } elseif ($action === 'download_offer') {
        // 2.7.0: the package fnAdmin offered with the licence check; same validation and confirmation as an upload
        $offer = update_online_offer();
        if ($offer === null) {
            throw new RuntimeException(t('update_online_err_none'));
        }
        $dest = update_online_download($offer);
        try {
            $plan = update_make_plan($dest);
        } catch (Throwable $validationError) {
            update_remove_incoming($dest);
            throw $validationError;
        }
        $manifest = to_arr($plan['manifest']);
        $manifest['notes'] = $offer['notes'];
        $plan['manifest'] = $manifest;
        $_SESSION['update_plan'] = ['zip' => $dest,'manifest' => $plan['manifest'],'create' => $plan['create'],'replace' => $plan['replace'],'delete' => $plan['delete']];
        flash('ok', t('update_online_downloaded'));
        redirect(app_url('system-update'));
    } elseif ($action === 'apply') {
        if (!$plan || !is_file(to_str(to_arr($plan)['zip']))) {
            throw new RuntimeException(t('err_upload_validate_first'));
        }
        $q = db()->prepare('SELECT password_hash FROM users WHERE id=?');
        $q->execute([$u['id']]);
        if (!password_verify(to_str($_POST['password'] ?? ''), to_str($q->fetchColumn()))) {
            throw new RuntimeException(t('err_admin_password'));
        }
        if (empty($_POST['understand'])) {
            throw new RuntimeException(t('err_confirm_update'));
        }
        $m = update_validate(to_str(to_arr($plan)['zip']));
        $zipToDelete = to_arr($plan)['zip'];
        update_history_add('started', trim((string)file_get_contents(update_root().'/VERSION')), to_str($m['version']), 'Package validated');
        update_apply(to_str($zipToDelete), $m);
        update_remove_incoming(to_str($zipToDelete));
        unset($_SESSION['update_plan']);
        flash('ok', t('update_applied'));
        redirect(app_url('system-update'));
    } elseif ($action === 'rollback') {
        if (empty($_POST['understand'])) {
            throw new RuntimeException(t('err_confirm_update'));
        }
        update_rollback_latest(to_str($_POST['password'] ?? ''));
        flash('ok', t('update_rollback_success'));
        redirect(app_url('system-update'));
    } elseif ($action === 'manual_maintenance_toggle') {
        $q = db()->prepare('SELECT password_hash FROM users WHERE id=?');
        $q->execute([$u['id']]);
        if (!password_verify(to_str($_POST['password'] ?? ''), to_str($q->fetchColumn()))) {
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
            save_setting('maintenance_message', trim(to_str($_POST['maintenance_message'] ?? '')));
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
        update_exit_maintenance(to_str($_POST['password'] ?? ''));
        flash('ok', t('maintenance_disabled'));
        redirect(app_url('system-update'));
    }
} catch (Throwable $e) {
    if (isset(to_arr($plan)['zip'])) {
        update_remove_incoming(to_str(to_arr($plan)['zip']));
    }$error = $e->getMessage();
}
