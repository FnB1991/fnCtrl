<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$fail = [];
$checks = 0;
$expect = static function (bool $ok, string $label) use (&$checks, &$fail): void {
    $checks++;
    if (!$ok) {
        $fail[] = $label;
    }
};
$totp = file_get_contents($root.'/app/core/totp.php');
$auth = file_get_contents($root.'/app/core/auth.php');
$login = file_get_contents($root.'/public/login.php');
$index = file_get_contents($root.'/public/index.php');
$password = file_get_contents($root.'/app/views/password.php');
$users = file_get_contents($root.'/app/views/users.php');
$cli = file_get_contents($root.'/bin/fncontrol-2fa-reset.php');
$expect(src_has($totp, 'hash_equals') && src_has($totp, "hash_hmac('sha1'") && src_has($totp, 'random_bytes(20)'), 'TOTP SHA-1 / constant-time comparison');
$expect(src_has($totp, 'random_bytes(32)') && src_has($totp, 'sodium_crypto_secretbox') && src_has($totp, 'SODIUM_CRYPTO_SECRETBOX_NONCEBYTES'), 'Encrypted secret and random key/cookie material');
$expect(src_has($totp, "'__Host-fnc_td'") && src_has($totp, "'secure'=>true") && src_has($totp, "'httponly'=>true") && src_has($totp, "'samesite'=>'Lax'"), 'Trusted device cookie flags');
$expect(src_has($auth, 'totp_trusted_device_valid') && src_has($auth, "'pending_2fa'") && src_has($auth, 'totp_complete_login'), 'Password-first 2FA gate');
$expect(src_has($login, 'inputmode="numeric"') && src_has($login, 'autocomplete="one-time-code"') && src_has($login, 'remember_device'), '2FA login form controls');
$expect(src_has($index, "pending_2fa") && src_has($index, "redirect('login.php?step=2fa')"), 'Pending 2FA cannot access protected routes');
$expect(src_has($password, 'totp_start') && src_has($password, 'totp_confirm') && src_has($password, 'totp_disable') && src_has($password, 'totp_remove_device') && src_has($password, 'totp_remove_all'), 'Account activation/disable/device actions');
$expect(src_has($users, 'totp_enabled_at') && src_has($users, 'totp_admin_column'), 'Read-only admin 2FA status');
$expect(src_has($cli, "PHP_SAPI !== 'cli'") && src_has($cli, '--list') && src_has($cli, '2FA reset via CLI'), 'CLI-only recovery command');
$expect(src_has($auth, "PHP_SAPI==='cli'") && src_has($auth, "'fncontrol-2fa-reset.php'"), 'CLI recovery remains usable during web maintenance mode');
// TST-01: expired trusted-device clean-up is checked by behaviour in tests/v127pl22_security_integration_test.php (privacy_housekeeping)
$expect(src_has($login, '$pending[\'attempts\']') && src_has($login, '>=5') && src_has($login, 'unset($_SESSION[\'pending_2fa\'])'), 'Five failed 2FA attempts discard the pending login');
$expect(src_has($password, 'DELETE FROM trusted_devices WHERE user_id=?') && src_has($users, 'DELETE FROM trusted_devices WHERE user_id=?') && src_has($users, 'totp_secret_enc=NULL'), 'Password changes, user deactivation/deletion and anonymization revoke trusted devices');
$maintenance = file_get_contents($root.'/app/views/system-update.php');
$expect(src_has($maintenance, "DELETE FROM trusted_devices"), 'Maintenance session-version revocation clears trusted devices');
foreach ([$login,$password,$users] as $htmlSource) {
    $expect(!preg_match('/<script\b(?![^>]*\bsrc=)[^>]*>/i', $htmlSource), 'No inline executable scripts in 2FA-related pages');
}
$expect(is_file($root.'/sql/migrations/015_totp_2fa.sql') && is_file($root.'/sql/migrations/014_user_sessions_maintenance.sql'), '015 migration exists and 014 remains');
$expect(src_has((string)file_get_contents($root.'/app/core/totp.php'), "/storage/secrets/totp.key"), 'TOTP key is kept under runtime storage/ (never packaged)');
if ($fail) {
    foreach ($fail as $x) {
        fwrite(STDERR,"FAIL {$x}\n");
    }exit(1);
}echo "PASS TOTP static security contract {$checks}/{$checks}\n";
