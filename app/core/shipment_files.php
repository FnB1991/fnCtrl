<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';

/*
 * 2.9.0 (modules C and D): files of a shipment. Loading photos (taken when the loading is confirmed), delivery photos
 * (taken by the receiver on the proof-of-delivery page) and proof-of-delivery documents uploaded by the office. Files
 * live in storage/shipment-files/ (outside the web root) and are served only through the shipment-file endpoint.
 */

const SHIPMENT_FILE_MAX_BYTES = 8 * 1024 * 1024;
const LOADING_PHOTOS_MAX = 5;
const DELIVERY_PHOTOS_MAX = 5;
const POD_DOCUMENTS_MAX = 5;
/** allowed types per kind: mime => extension */
const SHIPMENT_FILE_TYPES = [
    'loading' => ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'],
    'delivery' => ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'],
    'pod' => ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'],
];

function shipment_files_ready(): bool
{
    return function_exists('db_column_exists') && db_column_exists('shipment_files', 'sha256');
}
function loading_photos_enabled(): bool
{
    return setting('loading_photos_enabled', '0') === '1' && shipment_files_ready();
}
function shipment_files_dir(): string
{
    return dirname(__DIR__, 2) . '/storage/shipment-files';
}
/**
 * The uploaded files of one form field (single or multiple), checked but not stored yet: [tmp path, mime, bytes].
 * No file chosen = empty list. Throws a user message on a wrong type, a too large file or too many files.
 * @param array<mixed> $files $_FILES
 * @return list<array{0:string,1:string,2:int}>
 */
function shipment_file_uploads(array $files, string $field, string $kind, int $max): array
{
    if (!isset($files[$field]) || !isset(SHIPMENT_FILE_TYPES[$kind])) {
        return [];
    }
    $f = to_arr($files[$field]);
    $names = is_array($f['tmp_name'] ?? null) ? to_arr($f['tmp_name']) : [$f['tmp_name'] ?? ''];
    $errors = is_array($f['error'] ?? null) ? to_arr($f['error']) : [$f['error'] ?? UPLOAD_ERR_NO_FILE];
    $sizes = is_array($f['size'] ?? null) ? to_arr($f['size']) : [$f['size'] ?? 0];
    $out = [];
    foreach ($names as $i => $tmp) {
        $error = to_int($errors[$i] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($error !== UPLOAD_ERR_OK || to_int($sizes[$i] ?? 0) > SHIPMENT_FILE_MAX_BYTES || to_int($sizes[$i] ?? 0) <= 0) {
            throw new RuntimeException(t('err_file_upload', ['max' => '8 MB']));
        }
        $tmp = to_str($tmp);
        $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if (!isset(SHIPMENT_FILE_TYPES[$kind][$mime])) {
            throw new RuntimeException(t('err_file_type'));
        }
        $out[] = [$tmp, $mime, to_int($sizes[$i])];
    }
    if (count($out) > $max) {
        throw new RuntimeException(t('err_file_count', ['max' => (string)$max]));
    }
    return $out;
}
/** how many files of a kind a shipment already has */
function shipment_file_count(string $sh, string $kind): int
{
    if (!shipment_files_ready()) {
        return 0;
    }
    $q = db()->prepare('SELECT COUNT(*) FROM shipment_files WHERE sh=? AND kind=?');
    $q->execute([$sh, $kind]);
    return to_int($q->fetchColumn());
}
/**
 * Stores checked files (shipment_file_uploads) for a shipment. The source is copied, so the same upload can be stored
 * for several shipments (a batch loading). Returns the new ids.
 * @param list<array{0:string,1:string,2:int}> $uploads
 * @return list<int>
 */
function shipment_file_store(string $sh, string $kind, array $uploads, string $login): array
{
    if ($uploads === []) {
        return [];
    }
    $max = ['loading' => LOADING_PHOTOS_MAX, 'delivery' => DELIVERY_PHOTOS_MAX, 'pod' => POD_DOCUMENTS_MAX][$kind] ?? 0;
    if (shipment_file_count($sh, $kind) + count($uploads) > $max) {
        throw new RuntimeException(t('err_file_count', ['max' => (string)$max]));
    }
    $sub = gmdate('Y/m');
    $dir = shipment_files_dir() . '/' . $sub;
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException(t('err_file_save'));
    }
    $ids = [];
    foreach ($uploads as [$tmp, $mime, $bytes]) {
        $name = preg_replace('/[^A-Za-z0-9-]/', '', $sh) . '-' . $kind . '-' . bin2hex(random_bytes(8)) . '.' . SHIPMENT_FILE_TYPES[$kind][$mime];
        if (!copy($tmp, $dir . '/' . $name)) {
            throw new RuntimeException(t('err_file_save'));
        }
        @chmod($dir . '/' . $name, 0640);
        db()->prepare('INSERT INTO shipment_files(sh,kind,file_path,mime,bytes,sha256,uploaded_by,created_at) VALUES(?,?,?,?,?,?,?,UTC_TIMESTAMP())')
            ->execute([$sh, $kind, $sub . '/' . $name, $mime, $bytes, (string)hash_file('sha256', $dir . '/' . $name), $login]);
        $ids[] = (int)db()->lastInsertId();
    }
    add_history($sh, match ($kind) {
        'loading' => 'Loading photos added', 'delivery' => 'Delivery photos added', default => 'Proof of delivery uploaded'
    }, null, (string)count($ids), null, $kind . ' x' . count($ids));
    return $ids;
}
/** @return list<array{id:int,kind:string,mime:string,bytes:int,uploaded_by:string,created_at:string}> */
function shipment_file_list(string $sh, string $kind = ''): array
{
    if (!shipment_files_ready()) {
        return [];
    }
    $q = db()->prepare('SELECT id,kind,mime,bytes,uploaded_by,created_at FROM shipment_files WHERE sh=?' . ($kind !== '' ? ' AND kind=?' : '') . ' ORDER BY id');
    $q->execute($kind !== '' ? [$sh, $kind] : [$sh]);
    $out = [];
    foreach (fetch_rows($q) as $r) {
        $out[] = ['id' => to_int($r['id']), 'kind' => to_str($r['kind']), 'mime' => to_str($r['mime']), 'bytes' => to_int($r['bytes']), 'uploaded_by' => to_str($r['uploaded_by']), 'created_at' => to_str($r['created_at'])];
    }
    return $out;
}
/** @return array{id:int,sh:string,kind:string,path:string,mime:string}|null */
function shipment_file_get(int $id): ?array
{
    if ($id <= 0 || !shipment_files_ready()) {
        return null;
    }
    $q = db()->prepare('SELECT id,sh,kind,file_path,mime FROM shipment_files WHERE id=?');
    $q->execute([$id]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    if (!is_array($r)) {
        return null;
    }
    $path = shipment_files_dir() . '/' . to_str($r['file_path']);
    if (str_contains(to_str($r['file_path']), '..') || !is_file($path)) {
        return null;
    }
    return ['id' => to_int($r['id']), 'sh' => to_str($r['sh']), 'kind' => to_str($r['kind']), 'path' => $path, 'mime' => to_str($r['mime'])];
}
/**
 * sends a stored file (inline for images and PDF) and stops
 * @param array<mixed> $file shipment_file_get() result
 */
function shipment_file_send(array $file): never
{
    header('Content-Type: ' . to_str($file['mime']));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=3600');
    header('Content-Disposition: inline; filename="' . basename(to_str($file['path'])) . '"');
    header('Content-Length: ' . (string)filesize(to_str($file['path'])));
    readfile(to_str($file['path']));
    exit;
}
