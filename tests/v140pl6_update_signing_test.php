<?php

declare(strict_types=1);
// Signed update packages (moved from v127pl22_privacy_updates_test in v1.4.0-pl6). Runs WITHOUT helpers.php/product.php
// so the test decides the "fixed author keys" itself: real update_manifest() against real zips.
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL')." $name\n";
    if (!$ok) {
        $fail++;
    }
}
function current_user(): ?array
{
    return null;
}
function add_history(...$a): string
{
    return '';
}
function setting(string $k, string $d = ''): string
{
    return $d;
}
// --- signed updates ---
if (!function_exists('t')) {
    function t(string $k, array $v = []): string
    {
        return $k;
    }
}
// v1.4.0-pl6: the author's keys normally come from product.php; here the test decides them (product.php is not loaded)
$GLOBALS['test_fixed_keys'] = [];
function product_update_public_keys(): array
{
    return $GLOBALS['test_fixed_keys'];
}
require_once "$root/app/core/system_updates.php";
$tmp = sys_get_temp_dir().'/fnc-pl22-'.bin2hex(random_bytes(4));
mkdir($tmp);
$makeZip = function (string $name, ?string $sig, bool $tamper = false) use ($tmp): array {
    $file = "app/data/x.txt";
    $data = "hello\n";
    $manifest = json_encode(['app' => 'fnControl','version' => '1.2.7-pl99','requires' => '1.2.7-pl98','files' => [['path' => $file,'sha256' => hash('sha256', $data)]],'delete' => [],'migrations' => [],'format' => 2,'base' => []], JSON_PRETTY_PRINT);
    $z = new ZipArchive();
    $path = "$tmp/$name.zip";
    $z->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('manifest.json', $tamper ? str_replace('pl99', 'pl97', $manifest) : $manifest);
    $z->addFromString($file, $data);
    if ($sig !== null) {
        $z->addFromString('manifest.sig', $sig);
    }$z->close();
    return [$path,$manifest];
};
$ok = function (string $zip): string {
    try {
        update_manifest($zip);
        return 'ok';
    } catch (Throwable $e) {
        return $e->getMessage();
    }
};
if (!class_exists(ZipArchive::class) || !function_exists('sodium_crypto_sign_keypair')) {
    echo "SKIP signature tests (zip/sodium missing)\n";
} else {
    $pair = sodium_crypto_sign_keypair();
    $secret = sodium_crypto_sign_secretkey($pair);
    $public = base64_encode(sodium_crypto_sign_publickey($pair));
    [$unsigned] = $makeZip('unsigned', null);
    $GLOBALS['CONFIG'] = [];
    check('no key configured: unsigned package still accepted', $ok($unsigned) === 'ok');
    check('no key configured: status says signing is off', update_signing_enabled() === false);
    [$tmpZip,$manifest] = $makeZip('probe', null);
    $sig = base64_encode(sodium_crypto_sign_detached($manifest, $secret));
    [$signed] = $makeZip('signed', $sig);
    check('no key configured: a signed package is accepted too (manifest.sig allowed)', $ok($signed) === 'ok');
    $GLOBALS['CONFIG'] = ['updates' => ['public_key' => $public]];
    check('key configured: status says signing is on', update_signing_enabled() === true);
    check('key configured: valid signature accepted', $ok($signed) === 'ok');
    check('key configured: unsigned package rejected', $ok($unsigned) === 'err_update_unsigned');
    [$tampered] = $makeZip('tampered', $sig, true);
    check('key configured: changed manifest rejected', $ok($tampered) === 'err_update_signature_invalid');
    $other = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
    [$foreign] = $makeZip('foreign', base64_encode(sodium_crypto_sign_detached($manifest, $other)));
    check('key configured: package signed with another key rejected', $ok($foreign) === 'err_update_signature_invalid');
    [$garbage] = $makeZip('garbage', 'not-base64!!');
    check('key configured: garbage signature rejected', $ok($garbage) === 'err_update_signature_invalid');
    $GLOBALS['CONFIG'] = ['updates' => ['public_key' => 'abc']];
    check('broken key in config.php gives a clear error', $ok($signed) === 'err_update_signature_key');
    // CLI tool round trip
    $keyFile = "$tmp/secret.key";
    $cli = PHP_BINARY.' '.escapeshellarg("$root/bin/fncontrol-update-sign.php");
    exec("$cli keygen ".escapeshellarg($keyFile).' 2>&1', $out, $rc);
    $line = implode("\n", $out);
    check('CLI keygen writes a private key file (0600) and prints the config line', $rc === 0 && is_file($keyFile) && (fileperms($keyFile) & 0777) === 0600 && preg_match("/'public_key' => '([A-Za-z0-9+\\/=]+)'/", $line, $pk) === 1);
    [$toSign] = $makeZip('cli', null);
    exec("$cli sign ".escapeshellarg($toSign).' '.escapeshellarg($keyFile).' 2>&1', $o2, $rc2);
    $GLOBALS['CONFIG'] = ['updates' => ['public_key' => $pk[1] ?? '']];
    check('CLI sign produces a package the server accepts', $rc2 === 0 && $ok($toSign) === 'ok');
    exec("$cli verify ".escapeshellarg($toSign).' '.escapeshellarg($pk[1] ?? '').' 2>&1', $o3, $rc3);
    check('CLI verify agrees', $rc3 === 0);
    // v1.4.0-pl6: fixed author keys (product.php) win; config.php can no longer choose the key
    $GLOBALS['test_fixed_keys'] = ['U1' => $public];
    $GLOBALS['CONFIG'] = [];
    check('fixed key: signing is on even without config.php', update_signing_enabled() === true);
    check('fixed key: package signed by the author accepted, unsigned rejected', $ok($signed) === 'ok' && $ok($unsigned) === 'err_update_unsigned');
    $GLOBALS['CONFIG'] = ['updates' => ['public_key' => $pk[1] ?? '']];
    check('fixed key: a key added in config.php is ignored (its packages are rejected)', $ok($toSign) === 'err_update_signature_invalid' && $ok($signed) === 'ok');
    $GLOBALS['CONFIG'] = ['updates' => ['public_key' => 'abc']];
    check('fixed key: a broken config.php key changes nothing', $ok($signed) === 'ok');
    $GLOBALS['test_fixed_keys'] = [];
    exec("$cli keygen ".escapeshellarg($keyFile).' 2>&1', $o4, $rc4);
    check('CLI keygen refuses to overwrite an existing key', $rc4 !== 0);
}
array_map('unlink', glob("$tmp/*") ?: []);
@rmdir($tmp);
exit($fail === 0 ? 0 : 1);
