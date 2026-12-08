<?php

declare(strict_types=1);

// ARC-02: POST handling for the 'license' page. Runs from public/index.php after the route permission and the central
// CSRF check, with app/pages/license.php already loaded. A request that does not redirect or exit here goes on to
// render app/views/license.php in the same scope.
csrf_check();
if ((string)($_POST['action'] ?? '') === 'check') {
    $res = license_online_check(true);
    license_reset_cache();
    flash(str_starts_with($res, 'error') ? 'error' : 'ok', t('license_online_result_' . explode(':', $res)[0], ['detail' => (string)(explode(':', $res)[1] ?? '')]));
    redirect(app_url('license'));
}
$text = (string)($_POST['license_text'] ?? '');
if (isset($_FILES['license_file']) && is_array($_FILES['license_file']) && (int)($_FILES['license_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && (int)$_FILES['license_file']['size'] <= 20000) {
    $text = (string)file_get_contents((string)$_FILES['license_file']['tmp_name']);
}
$err = license_install($text);
if ($err === '') {
    flash('ok', t('license_saved'));
    redirect(app_url('license'));
}
flash('error', t($err));
redirect(app_url('license'));
