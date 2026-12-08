<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$GLOBALS['T'] = require dirname(__DIR__).'/lang/en.php';
function t(string $key, array $vars = []): string
{
    return (string)($GLOBALS['T'][$key] ?? $key);
}
require dirname(__DIR__).'/app/core/totp.php';
$raw = '12345678901234567890';
$secret = totp_base32_encode($raw);
$vectors = [59 => '287082',1111111109 => '081804',1111111111 => '050471',1234567890 => '005924',2000000000 => '279037'];
foreach ($vectors as $time => $expected) {
    $actual = totp_code($secret, (int)floor($time / 30));
    if ($actual !== $expected) {
        fwrite(STDERR, "RFC vector {$time}: expected {$expected}, got {$actual}\n");
        exit(1);
    }
}
$now = 1700000000;
$step = (int)floor($now / 30);
if (totp_verify($secret, totp_code($secret, $step - 1), $now) !== $step - 1) {
    throw new RuntimeException('Previous-step window failed.');
}
if (totp_verify($secret, totp_code($secret, $step + 1), $now) !== $step + 1) {
    throw new RuntimeException('Next-step window failed.');
}
if (totp_verify($secret, totp_code($secret, $step), $now, $step) !== null) {
    throw new RuntimeException('Anti-replay accepted a used step.');
}
if (totp_verify($secret, '12345', $now) !== null) {
    throw new RuntimeException('Accepted a malformed code.');
}
$generated = totp_generate_secret();
if (strlen(totp_base32_decode($generated)) !== 20 || src_has($generated, '=')) {
    throw new RuntimeException('Generated secret is not 20-byte unpadded Base32.');
}
echo "PASS RFC 6238 SHA-1 vectors (6 digits), ±1 window, anti-replay, 20-byte Base32 secret\n";
