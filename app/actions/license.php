<?php

declare(strict_types=1);

// ARC-02: POST handling for the 'license' page. Runs from public/index.php after the route permission and the central
// CSRF check, with app/pages/license.php already loaded. A request that does not redirect or exit here goes on to
// render app/views/license.php in the same scope.
csrf_check();
if (to_str($_POST['action'] ?? '') === 'check') {
    $res = license_online_check(true);
    license_reset_cache();
    flash(str_starts_with($res, 'error') ? 'error' : 'ok', t('license_online_result_' . explode(':', $res)[0], ['detail' => (string)(explode(':', $res)[1] ?? '')]));
    redirect(app_url('license'));
}
// 2.13.0: register with fnAdmin now (installations without a licence)
if (to_str($_POST['action'] ?? '') === 'register') {
    $res = license_register_check(true);
    license_reset_cache();
    $kind = explode(':', $res)[0];
    flash($kind === 'error' ? 'error' : 'ok', t('license_register_result_' . (in_array($kind, ['pending', 'blocked', 'activated', 'skipped', 'licensed', 'error'], true) ? $kind : 'error'), ['detail' => (string)(explode(':', $res, 2)[1] ?? '')]));
    redirect(app_url('license'));
}
// 2.14.0: in hosted mode the operator issues and installs the licence (the online check above still works)
if (hosted_mode()) {
    flash('error', t('hosted_managed_by_operator'));
    redirect(app_url('license'));
}
$text = to_str($_POST['license_text'] ?? '');
if (isset($_FILES['license_file']) && is_array($_FILES['license_file']) && to_int($_FILES['license_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && to_int(to_arr($_FILES['license_file'])['size']) <= 20000) {
    $text = to_str(file_get_contents(to_str(to_arr($_FILES['license_file'])['tmp_name'])));
}
$err = license_install($text);
if ($err === '') {
    flash('ok', t('license_saved'));
    redirect(app_url('license'));
}
flash('error', t($err));
redirect(app_url('license'));
