<?php
declare(strict_types=1);
$root=dirname(__DIR__);$fail=[];$checks=0;
$expect=static function(bool $ok,string $label)use(&$checks,&$fail):void{$checks++;if(!$ok)$fail[]=$label;};
$totp=file_get_contents($root.'/app/core/totp.php');$auth=file_get_contents($root.'/app/core/auth.php');$login=file_get_contents($root.'/public/login.php');$index=file_get_contents($root.'/public/index.php');$password=file_get_contents($root.'/app/views/password.php');$users=file_get_contents($root.'/app/views/users.php');$cli=file_get_contents($root.'/bin/fncontrol-2fa-reset.php');
$expect(str_contains($totp,'hash_equals')&&str_contains($totp,"hash_hmac('sha1'")&&str_contains($totp,'random_bytes(20)'),'TOTP SHA-1 / constant-time comparison');
$expect(str_contains($totp,'random_bytes(32)')&&str_contains($totp,'sodium_crypto_secretbox')&&str_contains($totp,'SODIUM_CRYPTO_SECRETBOX_NONCEBYTES'),'Encrypted secret and random key/cookie material');
$expect(str_contains($totp,"'__Host-fnc_td'")&&str_contains($totp,"'secure'=>true")&&str_contains($totp,"'httponly'=>true")&&str_contains($totp,"'samesite'=>'Lax'"),'Trusted device cookie flags');
$expect(str_contains($auth,'totp_trusted_device_valid')&&str_contains($auth,"'pending_2fa'")&&str_contains($auth,'totp_complete_login'),'Password-first 2FA gate');
$expect(str_contains($login,'inputmode="numeric"')&&str_contains($login,'autocomplete="one-time-code"')&&str_contains($login,'remember_device'),'2FA login form controls');
$expect(str_contains($index,"pending_2fa")&&str_contains($index,"redirect('login.php?step=2fa')"),'Pending 2FA cannot access protected routes');
$expect(str_contains($password,'totp_start')&&str_contains($password,'totp_confirm')&&str_contains($password,'totp_disable')&&str_contains($password,'totp_remove_device')&&str_contains($password,'totp_remove_all'),'Account activation/disable/device actions');
$expect(str_contains($users,'totp_enabled_at')&&str_contains($users,'totp_admin_column'),'Read-only admin 2FA status');
$expect(str_contains($cli,"PHP_SAPI !== 'cli'")&&str_contains($cli,'--list')&&str_contains($cli,'2FA reset via CLI'),'CLI-only recovery command');
$expect(str_contains($auth,"PHP_SAPI==='cli'")&&str_contains($auth,"'fncontrol-2fa-reset.php'"),'CLI recovery remains usable during web maintenance mode');
// TST-01: expired trusted-device clean-up is checked by behaviour in tests/v127pl22_security_integration_test.php (privacy_housekeeping)
$expect(str_contains($login, '$pending[\'attempts\']')&&str_contains($login,'>=5')&&str_contains($login, 'unset($_SESSION[\'pending_2fa\'])'),'Five failed 2FA attempts discard the pending login');
$expect(str_contains($password,'DELETE FROM trusted_devices WHERE user_id=?')&&str_contains($users,'DELETE FROM trusted_devices WHERE user_id=?')&&str_contains($users,'totp_secret_enc=NULL'),'Password changes, user deactivation/deletion and anonymization revoke trusted devices');
$maintenance=file_get_contents($root.'/app/views/system-update.php');$expect(str_contains($maintenance,"DELETE FROM trusted_devices"),'Maintenance session-version revocation clears trusted devices');
foreach([$login,$password,$users] as $htmlSource)$expect(!preg_match('/<script\b(?![^>]*\bsrc=)[^>]*>/i',$htmlSource),'No inline executable scripts in 2FA-related pages');
$expect(is_file($root.'/sql/migrations/015_totp_2fa.sql')&&is_file($root.'/sql/migrations/014_user_sessions_maintenance.sql'),'015 migration exists and 014 remains');
$expect(str_contains((string)file_get_contents($root.'/app/core/totp.php'),"/storage/secrets/totp.key"),'TOTP key is kept under runtime storage/ (never packaged)');
if($fail){foreach($fail as $x)fwrite(STDERR,"FAIL {$x}\n");exit(1);}echo "PASS TOTP static security contract {$checks}/{$checks}\n";
