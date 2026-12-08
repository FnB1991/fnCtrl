<?php

declare(strict_types=1);
$GLOBALS['T'] = require dirname(__DIR__).'/lang/en.php';
function t(string $key, array $vars = []): string
{
    return (string)($GLOBALS['T'][$key] ?? $key);
}
// v1.4.1: never the installation's real key (running the tests in production used to delete storage/secrets/totp.key)
$root = sys_get_temp_dir().'/fnc-totp-test-'.getmypid().'-'.bin2hex(random_bytes(4));
define('FN_TEST_TOTP_KEY_PATH', $root.'/secrets/totp.key');
require dirname(__DIR__).'/app/core/totp.php';
$path = totp_secret_key_path();
if (!str_starts_with($path, sys_get_temp_dir())) {
    throw new RuntimeException('test key path is not temporary');
}
if (is_file($path)) {
    unlink($path);
}if (is_dir(dirname($path))) {
    rmdir(dirname($path));
}if (is_dir($root)) {
    @rmdir($root);
}
$secret = totp_generate_secret();
$encrypted = totp_encrypt_secret($secret);
if ($encrypted === $secret || totp_decrypt_secret($encrypted) !== $secret) {
    throw new RuntimeException('TOTP encryption round-trip failed.');
}
if (!is_file($path) || strlen((string)file_get_contents($path)) !== 32) {
    throw new RuntimeException('Encryption key was not created as 32 bytes.');
}
$dirPerms = fileperms(dirname($path)) & 0777;
$filePerms = fileperms($path) & 0777;
if ($dirPerms !== 0700 || $filePerms !== 0600) {
    throw new RuntimeException(sprintf('Incorrect permissions: dir=%o file=%o', $dirPerms, $filePerms));
}
if (base64_decode($encrypted, true) === false) {
    throw new RuntimeException('Encrypted secret is not base64.');
}
unlink($path);
rmdir(dirname($path));
@rmdir($root);
echo "PASS sodium secretbox round-trip, 32-byte key, directory 0700, key file 0600\n";
