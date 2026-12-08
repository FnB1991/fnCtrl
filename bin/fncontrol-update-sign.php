<?php

declare(strict_types=1);
/*
 * fnControl update signing tool (v1.2.7-pl22). Run it on YOUR computer, never on the server.
 *
 *   php bin/fncontrol-update-sign.php keygen <secret-key-file>
 *       Creates an Ed25519 key pair. The secret key file stays with you (keep a backup offline).
 *       Prints the public key line to paste into config.php:
 *           'updates' => ['public_key' => '...'],
 *
 *   php bin/fncontrol-update-sign.php sign <patch.zip> <secret-key-file>
 *       Adds manifest.sig (signature of manifest.json) to the patch zip.
 *
 *   php bin/fncontrol-update-sign.php verify <patch.zip> <public-key-base64>
 *       Checks a signed zip the same way the server does.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}
if (!function_exists('sodium_crypto_sign_keypair')) {
    fwrite(STDERR, "The PHP sodium extension is required.\n");
    exit(2);
}
$args = $argv ?? [];
array_shift($args);
$cmd = (string)($args[0] ?? '');
$usage = "Usage:\n  php bin/fncontrol-update-sign.php keygen <secret-key-file>\n  php bin/fncontrol-update-sign.php sign <patch.zip> <secret-key-file>\n  php bin/fncontrol-update-sign.php verify <patch.zip> <public-key-base64>\n";

function fn_sign_read_manifest(string $zipPath): string
{
    if (!class_exists(ZipArchive::class)) {
        fwrite(STDERR, "The PHP zip extension is required.\n");
        exit(2);
    }
    $z = new ZipArchive();
    if ($z->open($zipPath) !== true) {
        fwrite(STDERR, "Cannot open zip: $zipPath\n");
        exit(3);
    }
    $raw = $z->getFromName('manifest.json');
    $z->close();
    if ($raw === false) {
        fwrite(STDERR, "manifest.json not found in $zipPath\n");
        exit(3);
    }
    return $raw;
}

if ($cmd === 'keygen' && count($args) === 2) {
    $file = (string)$args[1];
    if (file_exists($file)) {
        fwrite(STDERR, "Refusing to overwrite existing file: $file\n");
        exit(3);
    }
    $pair = sodium_crypto_sign_keypair();
    $old = umask(0077);
    $ok = file_put_contents($file, base64_encode(sodium_crypto_sign_secretkey($pair)) . "\n", LOCK_EX);
    umask($old);
    if ($ok === false) {
        fwrite(STDERR, "Cannot write $file\n");
        exit(3);
    }
    @chmod($file, 0600);
    echo "Secret key written to $file (keep it private, keep an offline backup).\n";
    echo "Add this to config.php on the server:\n";
    echo "    'updates' => ['public_key' => '" . base64_encode(sodium_crypto_sign_publickey($pair)) . "'],\n";
    exit(0);
}
if ($cmd === 'sign' && count($args) === 3) {
    [$zipPath, $keyFile] = [(string)$args[1], (string)$args[2]];
    $secret = base64_decode(trim((string)@file_get_contents($keyFile)), true);
    if ($secret === false || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
        fwrite(STDERR, "Invalid secret key file: $keyFile\n");
        exit(3);
    }
    $raw = fn_sign_read_manifest($zipPath);
    $sig = base64_encode(sodium_crypto_sign_detached($raw, $secret));
    $z = new ZipArchive();
    if ($z->open($zipPath) !== true || !$z->addFromString('manifest.sig', $sig . "\n") || !$z->close()) {
        fwrite(STDERR, "Cannot write manifest.sig into $zipPath\n");
        exit(3);
    }
    echo "Signed $zipPath\n";
    echo "Public key: " . base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret)) . "\n";
    exit(0);
}
if ($cmd === 'verify' && count($args) === 3) {
    [$zipPath, $pubB64] = [(string)$args[1], (string)$args[2]];
    $pub = base64_decode(trim($pubB64), true);
    if ($pub === false || strlen($pub) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
        fwrite(STDERR, "Invalid public key\n");
        exit(3);
    }
    $raw = fn_sign_read_manifest($zipPath);
    $z = new ZipArchive();
    $z->open($zipPath);
    $sig = $z->getFromName('manifest.sig');
    $z->close();
    $bin = $sig === false ? false : base64_decode(trim($sig), true);
    if ($bin === false || strlen($bin) !== SODIUM_CRYPTO_SIGN_BYTES || !sodium_crypto_sign_verify_detached($bin, $raw, $pub)) {
        echo "INVALID or missing signature\n";
        exit(1);
    }
    echo "OK: signature valid\n";
    exit(0);
}
fwrite(STDERR, $usage);
exit(2);
