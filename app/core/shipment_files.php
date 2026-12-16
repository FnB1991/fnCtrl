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
/** 2.11.0 (R10, owner decision O3): loading photos are kept 365 days, then housekeeping removes them */
const LOADING_PHOTOS_RETENTION_DAYS = 365;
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
 * 2.10.0: step 1 of storing files: copies checked uploads (shipment_file_uploads) to their final place, with no
 * database write. Undo with shipment_file_discard(); make them part of the shipment with shipment_file_commit() inside
 * the transaction that records the event. The source is copied, so one upload can be staged for several shipments
 * (a batch loading). A failure removes what this call already copied.
 * @param list<array{0:string,1:string,2:int}> $uploads
 * @return list<array{rel:string,mime:string,bytes:int,sha256:string}>
 */
function shipment_file_stage(string $sh, string $kind, array $uploads): array
{
    if ($uploads === []) {
        return [];
    }
    if (!isset(SHIPMENT_FILE_TYPES[$kind])) {
        throw new RuntimeException(t('err_file_type'));
    }
    $sub = gmdate('Y/m');
    $dir = shipment_files_dir() . '/' . $sub;
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException(t('err_file_save'));
    }
    $staged = [];
    try {
        foreach ($uploads as [$tmp, $mime, $bytes]) {
            fn_test_fault('shipment_file_stage');
            $name = preg_replace('/[^A-Za-z0-9-]/', '', $sh) . '-' . $kind . '-' . bin2hex(random_bytes(8)) . '.' . SHIPMENT_FILE_TYPES[$kind][$mime];
            if (!copy($tmp, $dir . '/' . $name)) {
                throw new RuntimeException(t('err_file_save'));
            }
            @chmod($dir . '/' . $name, 0640);
            $staged[] = ['rel' => $sub . '/' . $name, 'mime' => $mime, 'bytes' => $bytes, 'sha256' => (string)hash_file('sha256', $dir . '/' . $name)];
        }
    } catch (Throwable $e) {
        shipment_file_discard($staged);
        throw $e;
    }
    return $staged;
}
/**
 * 2.10.0: step 2: records staged files inside the caller's transaction (the count limit is checked here, under the
 * shipment lock) and writes the history event. Returns the new ids.
 * @param list<array{rel:string,mime:string,bytes:int,sha256:string}> $staged
 * @return list<int>
 */
function shipment_file_commit(PDO $pdo, string $sh, string $kind, array $staged, string $login): array
{
    if ($staged === []) {
        return [];
    }
    // 2.13.1 (INP-01, issue #55): files only for a shipment that exists and is not cancelled (same rule as pod_record())
    $st = $pdo->prepare('SELECT cmr_status FROM shipments WHERE sh=?');
    $st->execute([$sh]);
    $status = $st->fetchColumn();
    if ($sh === '' || $status === false || to_str($status) === 'Cancelled') {
        throw new RuntimeException(t('err_shipment_not_found'));
    }
    $max = ['loading' => LOADING_PHOTOS_MAX, 'delivery' => DELIVERY_PHOTOS_MAX, 'pod' => POD_DOCUMENTS_MAX][$kind] ?? 0;
    $q = $pdo->prepare('SELECT COUNT(*) FROM shipment_files WHERE sh=? AND kind=?');
    $q->execute([$sh, $kind]);
    if (to_int($q->fetchColumn()) + count($staged) > $max) {
        throw new RuntimeException(t('err_file_count', ['max' => (string)$max]));
    }
    $ids = [];
    $ins = $pdo->prepare('INSERT INTO shipment_files(sh,kind,file_path,mime,bytes,sha256,uploaded_by,created_at) VALUES(?,?,?,?,?,?,?,UTC_TIMESTAMP())');
    foreach ($staged as $f) {
        fn_test_fault('shipment_file_commit');
        $ins->execute([$sh, $kind, $f['rel'], $f['mime'], $f['bytes'], $f['sha256'], $login]);
        $ids[] = (int)$pdo->lastInsertId();
    }
    add_history($sh, match ($kind) {
        'loading' => 'Loading photos added', 'delivery' => 'Delivery photos added', default => 'Proof of delivery uploaded'
    }, null, (string)count($ids), null, $kind . ' x' . count($ids));
    return $ids;
}
/**
 * 2.10.0: removes staged files that were not committed (the transaction failed). Never touches anything outside
 * storage/shipment-files.
 * @param list<array{rel:string,mime:string,bytes:int,sha256:string}> $staged
 */
function shipment_file_discard(array $staged): void
{
    foreach ($staged as $f) {
        $rel = $f['rel'];
        if ($rel !== '' && !str_contains($rel, '..')) {
            @unlink(shipment_files_dir() . '/' . $rel);
        }
    }
}
/**
 * Stores checked files (shipment_file_uploads) for a shipment: staged first, then recorded in one transaction under
 * the shipment lock (2.10.0: all files and the history event, or nothing; no file is left behind on failure).
 * @param list<array{0:string,1:string,2:int}> $uploads
 * @return list<int>
 */
function shipment_file_store(string $sh, string $kind, array $uploads, string $login): array
{
    if ($uploads === []) {
        return [];
    }
    $staged = shipment_file_stage($sh, $kind, $uploads);
    try {
        return shipment_write_locked(static fn (PDO $pdo): array => shipment_file_commit($pdo, $sh, $kind, $staged, $login));
    } catch (Throwable $e) {
        shipment_file_discard($staged);
        throw $e;
    }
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

/** 2.10.0: a file under storage/shipment-files that no row refers to is left alone for a day (an upload in progress) */
const SHIPMENT_FILES_ORPHAN_GRACE = 86400;
/** 2.10.0: orphan files are kept this long in storage/shipment-files/.orphaned/ before they are deleted */
const SHIPMENT_FILES_QUARANTINE_DAYS = 30;

/**
 * every relative path the database refers to (shipment_files rows and POD signatures)
 * @return array<string,true>
 */
function shipment_files_referenced(): array
{
    $refs = [];
    foreach (pdo_query(db(), 'SELECT file_path FROM shipment_files')->fetchAll(PDO::FETCH_COLUMN) as $p) {
        $refs[to_str($p)] = true;
    }
    if (function_exists('db_column_exists') && db_column_exists('shipment_pod', 'signature_path')) {
        foreach (pdo_query(db(), "SELECT signature_path FROM shipment_pod WHERE signature_path<>''")->fetchAll(PDO::FETCH_COLUMN) as $p) {
            $refs[to_str($p)] = true;
        }
    }
    return $refs;
}

/**
 * 2.10.0: housekeeping of storage/shipment-files. Files older than a day that no row refers to (left by an interrupted
 * request) are MOVED to .orphaned/<date>/ (quarantine, approved policy: 30 days), and quarantine folders older than 30
 * days are deleted. A file a row refers to is never touched; symbolic links are never followed. $dryRun only lists.
 * @return array{moved: list<string>, quarantine_deleted: int}
 */
function shipment_files_orphan_sweep(bool $dryRun = false, ?int $now = null): array
{
    $now ??= time();
    $out = ['moved' => [], 'quarantine_deleted' => 0];
    $base = shipment_files_dir();
    // 2.10.1: nothing is moved or deleted during maintenance (an update is running); a dry run still lists
    if (!shipment_files_ready() || !is_dir($base) || (!$dryRun && function_exists('maintenance_active') && maintenance_active())) {
        return $out;
    }
    $refs = shipment_files_referenced();
    $quarantine = $base . '/.orphaned/' . gmdate('Ymd', $now);
    foreach (glob($base . '/[0-9][0-9][0-9][0-9]/[0-9][0-9]/*') ?: [] as $file) {
        if (!is_file($file) || is_link($file)) {
            continue;
        }
        $rel = substr($file, strlen($base) + 1);
        if (isset($refs[$rel]) || (int)filemtime($file) > $now - SHIPMENT_FILES_ORPHAN_GRACE) {
            continue;
        }
        $out['moved'][] = $rel;
        if ($dryRun) {
            continue;
        }
        $dest = $quarantine . '/' . $rel;
        if (!is_dir(dirname($dest)) && !mkdir(dirname($dest), 0750, true) && !is_dir(dirname($dest))) {
            throw new RuntimeException(t('err_file_save'));
        }
        if (!rename($file, $dest)) {
            throw new RuntimeException(t('err_file_save'));
        }
    }
    foreach (glob($base . '/.orphaned/[0-9]*', GLOB_ONLYDIR) ?: [] as $day) {
        $d = DateTimeImmutable::createFromFormat('!Ymd', basename($day), new DateTimeZone('UTC'));
        if ($d === false || is_link($day) || $d->getTimestamp() > $now - SHIPMENT_FILES_QUARANTINE_DAYS * 86400) {
            continue;
        }
        if (!$dryRun) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($day, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                /** @var SplFileInfo $f */
                $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($day);
        }
        $out['quarantine_deleted']++;
    }
    if (!$dryRun && $out['moved'] !== [] && function_exists('add_history')) {
        add_history(null, 'Orphan files moved', null, (string)count($out['moved']), null, 'storage/shipment-files/.orphaned/' . gmdate('Ymd', $now), 'system');
    }
    return $out;
}

/**
 * 2.10.0: rows whose file is missing on disk (reported on System health; rows are never deleted for this)
 * @return list<string> relative paths
 */
function shipment_files_missing(): array
{
    if (!shipment_files_ready()) {
        return [];
    }
    $missing = [];
    foreach (array_keys(shipment_files_referenced()) as $rel) {
        $rel = (string)$rel;
        if ($rel === '' || str_contains($rel, '..') || !is_file(shipment_files_dir() . '/' . $rel)) {
            $missing[] = $rel;
        }
    }
    return $missing;
}

/**
 * 2.11.0 (R10): deletes one stored shipment file by the relative path kept in its row, only when that path is a plain
 * relative path (at most 4 segments, none starting with a dot) that resolves inside storage/shipment-files and is a
 * regular file, never a link.
 * A missing file counts as gone. Returns false when the file exists but could not be deleted (the caller logs it; the
 * orphan sweep moves it to quarantine later).
 */
function shipment_file_unlink_safe(string $rel): bool
{
    // the paths this application writes: <yyyy>/<mm>/<file name>; no segment may start with a dot (.orphaned, ..)
    if ($rel === '' || str_contains($rel, '..') || !preg_match('#^[A-Za-z0-9_-][A-Za-z0-9._-]*(/[A-Za-z0-9_-][A-Za-z0-9._-]*){0,3}$#', $rel)) {
        return true; // not a path this application wrote: left alone
    }
    $base = realpath(shipment_files_dir());
    $file = shipment_files_dir() . '/' . $rel;
    if ($base === false || is_link($file) || !file_exists($file)) {
        return true;
    }
    $real = realpath($file);
    if ($real === false || !str_starts_with($real, $base . DIRECTORY_SEPARATOR) || !is_file($real)) {
        return true;
    }
    fn_test_fault('shipment_file_unlink');
    return @unlink($real);
}
/**
 * 2.11.0 (R10, O3): housekeeping removes loading photos older than LOADING_PHOTOS_RETENTION_DAYS. For each photo the
 * database row is deleted first and the file after it, so a failure never leaves a row that points to nothing; a file
 * that cannot be deleted is logged and later moved to quarantine by the orphan sweep. Never during maintenance.
 * Returns [photos removed, files that could not be deleted].
 * @return array{removed:int,file_errors:int}
 */
function loading_photos_purge_old(): array
{
    $out = ['removed' => 0, 'file_errors' => 0];
    if (!shipment_files_ready() || (function_exists('maintenance_active') && maintenance_active())) {
        return $out;
    }
    $old = db()->prepare("SELECT id,sh,file_path FROM shipment_files WHERE kind='loading' AND created_at < UTC_TIMESTAMP() - INTERVAL " . LOADING_PHOTOS_RETENTION_DAYS . ' DAY ORDER BY id');
    $old->execute();
    $del = db()->prepare("DELETE FROM shipment_files WHERE id=? AND kind='loading'");
    foreach (fetch_rows($old) as $r) {
        $del->execute([to_int($r['id'])]);
        if ($del->rowCount() !== 1) {
            continue;
        }
        $out['removed']++;
        $rel = to_str($r['file_path']);
        try {
            if (!shipment_file_unlink_safe($rel)) {
                $out['file_errors']++;
                error_log('[fnControl][files] loading photo ' . $rel . ' could not be deleted; the orphan sweep will quarantine it');
            }
        } catch (Throwable $e) {
            $out['file_errors']++;
            error_log('[fnControl][files] loading photo ' . $rel . ': ' . $e->getMessage());
        }
    }
    return $out;
}
