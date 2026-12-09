<?php

declare(strict_types=1);
// A-11: this entry point intentionally skips bootstrap.php (no session/DB needed to serve a static upload), so it
// does not inherit bootstrap's ini_set('display_errors','0'). Set it here too rather than trust the server's php.ini
// default alone.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
$root = dirname(__DIR__);
require_once $root . '/app/core/typed.php';
$name = basename(to_str($_GET['name'] ?? ''));
if ($name === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $name)) {
    http_response_code(404);
    exit;
}$path = $root.'/storage/uploads/'.$name;
if (!is_file($path)) {
    http_response_code(404);
    exit;
}$mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
if (!in_array($mime, ['image/png','image/jpeg','image/svg+xml'], true)) {
    http_response_code(404);
    exit;
}header('Content-Type: '.$mime);
header('X-Content-Type-Options: nosniff');/* v2.2.3 (security F-11) */
if ($mime === 'image/svg+xml') {
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox");
    header('Content-Disposition: inline');
}header('Cache-Control: public, max-age=3600');
readfile($path);
