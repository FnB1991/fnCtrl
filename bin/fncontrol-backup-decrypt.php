<?php

declare(strict_types=1);
/*
 * turns an encrypted backup (.sql.gz.fncb) back into the plain .sql.gz.
 *   php bin/fncontrol-backup-decrypt.php /safe/place/fnctrl-backup.key cmr-before-migrations-20261204-101500.sql.gz.fncb
 * Writes the .sql.gz next to the input (never overwrites). Restore it as described in release/production/ROLLBACK.md.
 * Needs only PHP with sodium; no fnCtrl configuration or database.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}
require dirname(__DIR__) . '/app/core/errors.php';
require dirname(__DIR__) . '/app/core/backup_crypto.php';
$args = $argv ?? [];
array_shift($args);
if (count($args) !== 2) {
    fwrite(STDERR, "Usage: php bin/fncontrol-backup-decrypt.php <private-key-file> <backup.sql.gz.fncb>\n");
    exit(2);
}
[$keyFile, $src] = $args;
if (!backup_crypto_available()) {
    fwrite(STDERR, "PHP sodium extension is required.\n");
    exit(3);
}
$lines = preg_split('/\R/', trim((string)@file_get_contents($keyFile))) ?: [];
$pair = base64_decode((string)end($lines), true);
if ($pair === false || strlen($pair) !== SODIUM_CRYPTO_BOX_KEYPAIRBYTES) {
    fwrite(STDERR, "Not a backup private key file: {$keyFile}\n");
    exit(4);
}
if (!str_ends_with($src, '.fncb') || !is_file($src)) {
    fwrite(STDERR, "Not an encrypted backup: {$src}\n");
    exit(5);
}
$dst = substr($src, 0, -5);
if (file_exists($dst)) {
    fwrite(STDERR, "Refusing to overwrite {$dst}\n");
    exit(6);
}
try {
    backup_decrypt_file($src, $dst, $pair);
} catch (Throwable $e) {
    fwrite(STDERR, 'Decryption failed: ' . $e->getMessage() . "\n");
    exit(7);
}
echo "Decrypted to {$dst}\n";
// 2.10.0: a decrypted database dump is checked right away (end marker; manifest hashes and row counts when the
// manifest is next to it). A files archive is checked by bin/fncontrol-restore.php when it is restored.
if (str_ends_with($dst, '.sql.gz')) {
    require_once dirname(__DIR__) . '/app/core/restore.php';
    $check = restore_verify($dst);
    foreach ([...$check['warnings'], ...$check['errors']] as $line) {
        echo $line, "\n";
    }
    echo $check['ok'] ? "VERIFY OK\n" : "VERIFY FAILED\n";
    exit($check['ok'] ? 0 : 8);
}
