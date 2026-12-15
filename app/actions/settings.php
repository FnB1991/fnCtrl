<?php

declare(strict_types=1);

/**
 * Set up by app/pages/settings.php (shared request setup, same scope):
 * @var string $root
 * @var array<mixed> $u
 */

// ARC-02: POST handling for the 'settings' page. Runs from public/index.php after the route permission and the central
// CSRF check, with app/pages/settings.php already loaded. A request that does not redirect or exit here goes on to
// render app/views/settings.php in the same scope.
csrf_check();
try {
    // 2.14.0: hosted mode keeps the operator's settings exactly as they are, whatever the form posted
    if (hosted_mode()) {
        unset($_POST['backup_public_key'], $_POST['backup_retention_days'], $_POST['backup_include_files']);
        $_POST['trusted_proxies'] = setting('trusted_proxies', '127.0.0.1,::1,10.97.0.1');
        if (client_ip_header_mode() === '') {
            unset($_POST['client_ip_header_cf']);
        } else {
            $_POST['client_ip_header_cf'] = '1';
        }
    }
    /* the same rule as the first-access wizard; any other prefix makes pallet labels unscannable */
    if (array_key_exists('sh_prefix', $_POST)) {
        $_POST['sh_prefix'] = strtoupper(trim(to_str($_POST['sh_prefix'])));
        if (!preg_match('/^[A-Z]{1,4}$/', $_POST['sh_prefix'])) {
            throw new RuntimeException(t('setup_err_sh_prefix'));
        }
    }
    // 2.11.0 (R8): trusted proxies are addresses or CIDR ranges; an invalid entry refuses the save, a valid list is
    // stored in its normal form
    if (array_key_exists('trusted_proxies', $_POST)) {
        $posted = to_str($_POST['trusted_proxies']);
        $bad = trusted_proxy_invalid($posted);
        if ($bad !== []) {
            throw new RuntimeException(t('trusted_proxies_err', ['list' => implode(', ', $bad)]));
        }
        $_POST['trusted_proxies'] = implode(', ', trusted_proxy_list($posted));
    }
    // the admin 2FA policy can be changed only by an Admin, with their password. It is checked first,
    // so a refused change saves nothing. For any other admin.settings holder the posted value is ignored (field disabled).
    $old2fa = setting('admin_2fa_required', '1');
    $new2fa = ($u['role'] ?? '') === 'admin' ? (isset($_POST['admin_2fa_required']) ? '1' : '0') : $old2fa;
    if ($old2fa !== $new2fa) {
        $q = db()->prepare('SELECT password_hash FROM users WHERE id=?');
        $q->execute([to_int($u['id'])]);
        if (!password_verify(to_str($_POST['admin_2fa_confirm_password'] ?? ''), to_str($q->fetchColumn()))) {
            throw new RuntimeException(t('admin_2fa_policy_password_required'));
        }
    }
    if (isset($_POST['remove_system_logo'])) {
        $old = setting('system_logo_path', '');
        if ($old !== '' && str_starts_with($old, 'storage/uploads/')) {
            @unlink($root.'/'.$old);
        }save_setting('system_logo_path', '');
    }
    store_system_brand_upload('system_logo', 'system_logo_path', 'system-logo');
    save_setting('admin_2fa_required', $new2fa);
    if ($old2fa !== $new2fa) {
        add_history(null, 'Security setting changed', $old2fa, $new2fa, null, 'admin_2fa_required', 'web');
    }
    $keys = ['sender_name','sender_street','sender_postcode_city','sender_country','sh_prefix','session_idle_minutes','session_max_hours','trusted_proxies','privacy_authority','reprint_search_days','stale_pending_days','verify_customers_online','customer_auto_normalize','customer_auto_reuse','customer_bulk_verify','customer_reverify_days','csv_separator','loading_photos_enabled','pod_enabled','pod_notify_email','pwa_enabled'];
    foreach ($keys as $k) {
        $oldValue = setting($k, match($k) {
            'customer_auto_normalize','customer_auto_reuse','customer_bulk_verify' => '1','customer_reverify_days' => '365','csv_separator' => ',','loading_photos_enabled' => '0','pod_enabled' => '0','pwa_enabled' => '0',default => ''
        });
        $v = trim(to_str($_POST[$k] ?? ''));
        if ($k === 'sender_country') {
            $v = mb_substr(country_print_name($v), 0, 100);
        }
        if ($k === 'session_idle_minutes' && ((int)$v < 5 || (int)$v > 480)) {
            continue;
        }if ($k === 'session_max_hours' && ((int)$v < 1 || (int)$v > 24)) {
            continue;
        }if ($k === 'reprint_search_days' && !ctype_digit($v)) {
            continue;
        }if ($k === 'stale_pending_days' && (!ctype_digit($v) || (int)$v < 1 || (int)$v > 60)) {
            continue;
        }if ($k === 'csv_separator' && !in_array($v, [',', ';'], true)) {
            continue;
        }if ($k === 'verify_customers_online' && !customer_verification_transport_available()) {
            continue;
        }if ($k === 'pod_notify_email' && $v !== '' && !mail_valid_address($v)) {
            continue;
        }if (in_array($k, ['verify_customers_online','customer_auto_normalize','customer_auto_reuse','customer_bulk_verify','loading_photos_enabled','pod_enabled','pwa_enabled'], true)) {
            $v = isset($_POST[$k]) ? '1' : '0';
        }if ($k === 'customer_reverify_days' && (!ctype_digit($v) || (int)$v < 1 || (int)$v > 3650)) {
            continue;
        }save_setting($k, $v);
        if ($oldValue !== $v) {/* each change is logged under its own kind */$event = in_array($k, ['verify_customers_online','customer_auto_normalize','customer_auto_reuse','customer_bulk_verify','customer_reverify_days'], true) ? 'Customer quality setting changed' : 'Settings changed';
            add_history(null, $event, $oldValue, $v, null, $k, 'web');
        }
    }
    // backup encryption key and retention. Only the Admin role may change the key (it decides who can read backups).
    if (($u['role'] ?? '') === 'admin' && array_key_exists('backup_public_key', $_POST)) {
        $newKey = trim(to_str($_POST['backup_public_key']));
        if (!backup_public_key_valid($newKey)) {
            throw new RuntimeException(t('err_backup_key_invalid'));
        }$oldKey = setting('backup_public_key', '');
        if ($newKey !== $oldKey) {
            save_setting('backup_public_key', $newKey);
            add_history(null, 'Security setting changed', $oldKey === '' ? '0' : '1', $newKey === '' ? '0' : '1', null, 'backup_public_key', 'web');
        }
    }
    if (isset($_POST['backup_retention_days'])) {
        $days = to_int($_POST['backup_retention_days']);
        if ($days >= 1 && $days <= 3650) {
            save_setting('backup_retention_days', (string)$days);
        }
        // 2.10.0: shipment files in the scheduled backup (same form as the retention, so an unticked box means off)
        $oldFiles = setting('backup_include_files', '1');
        $newFiles = isset($_POST['backup_include_files']) ? '1' : '0';
        if ($oldFiles !== $newFiles) {
            save_setting('backup_include_files', $newFiles);
            add_history(null, 'Security setting changed', $oldFiles, $newFiles, null, 'backup_include_files', 'web');
        }
    }
    // use Cloudflare's CF-Connecting-IP only when this installation is really behind Cloudflare
    $oldIpHdr = client_ip_header_mode() === '' ? '0' : '1';
    $newIpHdr = isset($_POST['client_ip_header_cf']) ? '1' : '0';
    if ($oldIpHdr !== $newIpHdr) {
        save_setting('client_ip_header', $newIpHdr === '1' ? 'cf-connecting-ip' : '');
        add_history(null, 'Security setting changed', $oldIpHdr, $newIpHdr, null, 'client_ip_header', 'web');
    }
    add_history(null, 'Settings changed', null, 'System settings updated');
    flash('ok', t('settings_saved'));
} catch (Throwable $e) {
    flash('error', user_error_message($e, 'settings'));
}redirect(app_url('settings'));
