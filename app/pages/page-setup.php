<?php

declare(strict_types=1);

// ARC-02: request setup shared by the POST action (app/actions/page-setup.php) and the page (app/views/page-setup.php)
$u = require_perm('admin.page_setup');
$root = dirname(__DIR__, 2);
$tab = (string)($_GET['tab'] ?? 'cmr');
if (!in_array($tab, ['cmr','label'], true)) {
    $tab = 'cmr';
}
/** @param array<mixed> $allowed */
function page_setup_upload(string $field, string $key, string $prefix, array $allowed): void
{
    if (!isset($_FILES[$field]) || ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return;
    }$f = $_FILES[$field];
    if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > 2 * 1024 * 1024) {
        throw new RuntimeException(t('logo_upload_failed'));
    }$mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $ext = $allowed[$mime] ?? null;
    if (!$ext) {
        throw new RuntimeException(t('logo_unsupported'));
    }$name = $prefix.'-'.bin2hex(random_bytes(8)).'.'.$ext;
    $uploadDir = dirname(__DIR__, 2).'/storage/uploads';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0750, true) && !is_dir($uploadDir)) {
        throw new RuntimeException(t('logo_save_failed'));
    }$dest = $uploadDir.'/'.$name;
    if (!move_uploaded_file($f['tmp_name'], $dest)) {
        throw new RuntimeException(t('logo_save_failed'));
    }upload_setting_replace($key, 'storage/uploads/'.$name);
}
