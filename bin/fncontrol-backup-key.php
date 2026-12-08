<?php

declare(strict_types=1);
/*
 * creates the key pair for encrypted database backups.
 * Run it on the computer that will KEEP the private key (not on the server):
 *   php bin/fncontrol-backup-key.php /safe/place/fnctrl-backup.key
 * It writes the private key file (mode 0600) and prints the public key. Paste the public key into
 * General Settings > System > "Backup encryption key". Without the private key file, encrypted backups cannot be read.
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
$file = (string)($args[0] ?? '');
if ($file === '' || count($args) !== 1) {
    fwrite(STDERR, "Usage: php bin/fncontrol-backup-key.php <private-key-file>\n");
    exit(2);
}
if (!backup_crypto_available()) {
    fwrite(STDERR, "PHP sodium extension is required.\n");
    exit(3);
}
if (file_exists($file)) {
    fwrite(STDERR, "Refusing to overwrite an existing file: {$file}\n");
    exit(4);
}
$pair = sodium_crypto_box_keypair();
$old = umask(0077);
$ok = file_put_contents($file, "fnCtrl backup private key (keep offline)\n" . base64_encode($pair) . "\n") !== false;
umask($old);
if (!$ok) {
    fwrite(STDERR, "Cannot write {$file}\n");
    exit(5);
}
@chmod($file, 0600);
echo "Private key written to {$file} (keep it off the server, and keep a second copy).\n";
echo "Public key for General Settings:\n" . base64_encode(sodium_crypto_box_publickey($pair)) . "\n";
