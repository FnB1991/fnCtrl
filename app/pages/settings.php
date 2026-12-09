<?php

declare(strict_types=1);

// ARC-02: request setup shared by the POST action (app/actions/settings.php) and the page (app/views/settings.php)
$u = require_perm('admin.settings');
require_once dirname(__DIR__).'/core/backup_crypto.php'; // 2.3.0 (F-05)
$root = dirname(__DIR__, 2);
function store_system_brand_upload(string $field, string $settingKey, string $prefix): void
{
    if (!isset($_FILES[$field]) || (to_arr($_FILES[$field] ?? null)['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return;
    }
    $f = to_arr($_FILES[$field]);
    if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > 2 * 1024 * 1024) {
        throw new RuntimeException(t('logo_upload_failed'));
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file(to_str($f['tmp_name']));
    $ext = ['image/png' => 'png','image/jpeg' => 'jpg'][$mime] ?? null;
    if ($ext === null || @getimagesize(to_str($f['tmp_name'])) === false) {
        throw new RuntimeException(t('logo_system_format'));
    }
    $name = $prefix.'-'.bin2hex(random_bytes(8)).'.'.$ext;
    $root = dirname(__DIR__, 2);/* $root was undefined in this function, so the logo went to /storage/uploads */
    $uploadDir = $root.'/storage/uploads';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0750, true) && !is_dir($uploadDir)) {
        throw new RuntimeException(t('logo_save_failed'));
    }$dest = $uploadDir.'/'.$name;
    if (!move_uploaded_file(to_str($f['tmp_name']), $dest)) {
        throw new RuntimeException(t('logo_save_failed'));
    }upload_setting_replace($settingKey, 'storage/uploads/'.$name);
}
