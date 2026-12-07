<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.4.1: running the test suite on a live installation must never touch its secrets (storage/secrets/totp.key).
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL') . " $name\n";
    if (!$ok) {
        $fail++;
    }
}
$bad = [];
foreach (glob("$root/tests/*.php") ?: [] as $f) {
    if (basename($f) === basename(__FILE__)) {
        continue;
    }
    $src = (string)file_get_contents($f);
    // a test that defines its own totp_encryption_key() stub never reaches the real key file
    $stubbed = (bool)preg_match('/function\s+totp_encryption_key\s*\(/', $src);
    $usesKey = !$stubbed && (bool)preg_match('/totp_secret_key_path\(\)|totp_encrypt_secret\(|totp_decrypt_secret\(|totp_encryption_key\(/', $src);
    $realStorageWrite = (bool)preg_match("~dirname\(__DIR__\)\s*\.\s*'/storage(/secrets)?'~", $src) && (bool)preg_match('/\b(unlink|rmdir|file_put_contents)\s*\(/', $src);
    if (($usesKey && !src_has($src, "define('FN_TEST_TOTP_KEY_PATH'")) || $realStorageWrite) {
        $bad[] = basename($f);
    }
}
check('no test uses the real 2FA key or writes into the real storage/ (temporary key via FN_TEST_TOTP_KEY_PATH)', $bad === []);
if ($bad) {
    echo '  offending: ' . implode(', ', $bad) . "\n";
}
$totp = (string)file_get_contents("$root/app/core/totp.php");
check('the test key path is honoured only on the command line (the web always uses the real key)', src_has($totp, "if(PHP_SAPI==='cli'&&defined('FN_TEST_TOTP_KEY_PATH'))return"));
$runner = (string)file_get_contents("$root/bin/run-tests.php");
check('the test runner snapshots storage/secrets and puts back anything a test changed', src_has($runner, '$secretsBefore[$sf] =') && src_has($runner, "changed by a test (restored)"));
exit($fail ? 1 : 0);
