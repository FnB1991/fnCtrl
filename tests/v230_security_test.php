<?php
declare(strict_types=1);
/*
 * 2.3.0 security hardening (2.2.2 security review phase 2 and the parts of phase 3 that are code).
 * F-04 forwarded IP opt-in (behaviour in client_ip_test.php), F-05 encrypted/pruned backups, F-07 per-user 2FA lock,
 * F-08 password hashing, F-09 manual entry permission, F-14 explicit Admin-role checks, migration 029, audit bug 9.
 */
$root = dirname(__DIR__); $fail = 0;
function check(string $name, bool $ok): void { global $fail; echo ($ok ? 'PASS' : 'FAIL') . " $name\n"; if (!$ok) $fail++; }
$read = static fn(string $p): string => (string)file_get_contents($root . '/' . $p);
require $root . '/app/core/errors.php';
require $root . '/app/core/passwords.php';
require $root . '/app/core/backup_crypto.php';

// F-08
$h = fn_password_hash('Correct-Horse-2026');
check('F-08 new hashes use Argon2id (or bcrypt cost 12 without it)', defined('PASSWORD_ARGON2ID') ? str_starts_with($h, '$argon2id$') : str_starts_with($h, '$2y$12$'));
check('F-08 new hash verifies', password_verify('Correct-Horse-2026', $h));
check('F-08 an old bcrypt cost-10 hash needs a rehash', fn_password_needs_rehash(password_hash('x', PASSWORD_BCRYPT, ['cost' => 10])));
check('F-08 a current hash does not', !fn_password_needs_rehash($h));
check('F-08 dummy hash uses the current algorithm', !fn_password_needs_rehash(fn_password_dummy_hash()));
$auth = $read('app/core/auth.php');
check('F-08 sign-in upgrades old hashes and the dummy hash is current', str_contains($auth, 'fn_password_needs_rehash((string)$u[\'password_hash\'])') && str_contains($auth, 'fn_password_dummy_hash()') && !str_contains($auth, '$2y$10$usesomesillystring'));
check('F-08 no PASSWORD_DEFAULT hashing left in app code', !preg_match('/password_hash\([^)]*PASSWORD_DEFAULT/', $read('app/views/password.php') . $read('app/views/users.php') . $read('app/core/install.php')));
check('F-08 passwords over 128 characters refused', str_contains($read('app/core/helpers.php'), "if (strlen(\$pw) > FN_PASSWORD_MAX_LENGTH) return t('password_too_long'"));

// F-05
if (backup_crypto_available()) {
    $dir = sys_get_temp_dir() . '/fnctrl-bk-' . bin2hex(random_bytes(4)); mkdir($dir);
    $pair = sodium_crypto_box_keypair(); $pub = sodium_crypto_box_publickey($pair);
    $plain = random_bytes(200000) . str_repeat('A', 65536 * 2);
    file_put_contents("$dir/p.gz", $plain);
    backup_encrypt_file("$dir/p.gz", "$dir/p.gz.fncb", $pub);
    $enc = (string)file_get_contents("$dir/p.gz.fncb");
    check('F-05 encrypted file starts with the format marker and hides the content', str_starts_with($enc, 'FNCB1') && !str_contains($enc, str_repeat('A', 64)));
    backup_decrypt_file("$dir/p.gz.fncb", "$dir/out.gz", $pair);
    check('F-05 the private key restores the exact file', file_get_contents("$dir/out.gz") === $plain);
    $other = sodium_crypto_box_keypair(); $wrongOk = true;
    try { backup_decrypt_file("$dir/p.gz.fncb", "$dir/out2.gz", $other); } catch (FnInternalError $e) { $wrongOk = false; }
    check('F-05 another key cannot open it', !$wrongOk && !is_file("$dir/out2.gz"));
    $bad = $enc; $bad[strlen($bad) - 10] = chr(ord($bad[strlen($bad) - 10]) ^ 1); file_put_contents("$dir/t.fncb", $bad); $tamperOk = true;
    try { backup_decrypt_file("$dir/t.fncb", "$dir/out3.gz", $pair); } catch (FnInternalError $e) { $tamperOk = false; }
    check('F-05 a changed byte is detected', !$tamperOk && !is_file("$dir/out3.gz"));
    file_put_contents("$dir/c.fncb", substr($enc, 0, strlen($enc) - 2000)); $cutOk = true;
    try { backup_decrypt_file("$dir/c.fncb", "$dir/out4.gz", $pair); } catch (FnInternalError $e) { $cutOk = false; }
    check('F-05 a truncated backup is detected', !$cutOk);
    // retention: 5 old files and 1 new; newest three always kept, older than 30 days removed
    $now = time();
    foreach ([1, 40, 41, 42, 43, 44] as $i => $age) { $f = "$dir/cmr-before-migrations-2026010$i-000000.sql.gz" . ($i % 2 ? '.fncb' : ''); touch($f, $now - $age * 86400); }
    touch("$dir/unrelated.txt", $now - 400 * 86400);
    $removed = backup_prune($dir, 30, $now);
    check('F-05 retention removes old backups but keeps the newest three and other files', $removed === 3 && count(glob("$dir/cmr-before-migrations-*")) === 3 && is_file("$dir/unrelated.txt"));
    check('F-05 public key validation', backup_public_key_valid(base64_encode($pub)) && backup_public_key_valid('') && !backup_public_key_valid('abc') && !backup_public_key_valid(base64_encode(random_bytes(31))));
    array_map('unlink', glob("$dir/*") ?: []); rmdir($dir);
} else { echo "SKIP F-05 behaviour (no sodium)\n"; }
$mig = $read('app/core/migrations.php'); $idx = $read('public/index.php');
check('F-05 migration_backup encrypts when a key is set, prunes and records history', str_contains($mig, 'backup_encrypt_file($path,$path.\'.fncb\',$publicKey)') && str_contains($mig, 'backup_prune($dir,backup_retention_days())') && str_contains($mig, "add_history(null,'Backup created'"));
check('F-05 download is POST + CSRF, Admin role and password, and logged', str_contains($idx, "if(\$p==='download-backup'){\$dlUser=require_perm('admin.database');require_post();csrf_check();if((\$dlUser['role']??'')!=='admin')") && str_contains($idx, "password_verify((string)(\$_POST['confirm_password']??'')") && str_contains($idx, "add_history(null,'Backup downloaded'"));
check('F-05 key and decrypt tools exist and refuse the web', str_contains($read('bin/fncontrol-backup-key.php'), "PHP_SAPI !== 'cli'") && str_contains($read('bin/fncontrol-backup-decrypt.php'), "PHP_SAPI !== 'cli'"));
check('F-05 only the Admin role may change the backup key', str_contains($read('app/views/settings.php'), "if((\$u['role']??'')==='admin'&&array_key_exists('backup_public_key',\$_POST))"));

// F-07
$totp = $read('app/core/totp.php'); $login = $read('public/login.php');
check('F-07 10 wrong codes lock 2FA for 15 minutes, stored per user', str_contains($totp, 'const FN_TOTP_MAX_FAILURES = 10;') && str_contains($totp, 'const FN_TOTP_LOCK_MINUTES = 15;') && str_contains($totp, 'UPDATE users SET totp_failed=LEAST(totp_failed+1,1000)'));
check('F-07 wrong code counted, right code clears', str_contains($totp, "\$GLOBALS['totp_now_locked']=totp_register_failure(") && str_contains($totp, "totp_clear_failures((int)\$u['id']);"));
check('F-07 login refuses while locked and logs the lock', str_contains($login, "\$lockLeft=totp_lock_remaining(") && str_contains($login, "t('totp_locked'") && str_contains($totp, "'2FA locked', 'Too many wrong two-step verification codes'"));
check('F-07 CLI 2FA reset also clears the lock', str_contains($read('bin/fncontrol-2fa-reset.php'), 'totp_clear_failures('));

// F-04
check('F-04 header opt-in setting with UI and history', str_contains($read('app/core/helpers.php'), "function client_ip_header_mode(): string") && str_contains($read('app/views/settings.php'), 'name="client_ip_header_cf"') && str_contains($read('app/views/settings.php'), "'client_ip_header','web'"));

// F-09
check('F-09 loading.manual_entry in the catalog, depends on loading.confirm', str_contains($auth, "'loading.manual_entry',") && str_contains($auth, "if (\$perm === 'loading.manual_entry') return ['loading.confirm'];"));
check('F-09 server turns a manual entry without permission into a token-checked scan', str_contains($idx, "\$scanSource=(string)(\$_POST['source']??'camera');if(\$scanSource==='manual'&&!can('loading.manual_entry'))\$scanSource='camera';") && substr_count($idx, '$scanSource') >= 4);
check('F-09 manual form only with the permission', str_contains($read('app/views/loading-scan.php'), "<?php if(can('loading.manual_entry')):"));

// F-14
check('F-14 no uncatalogued customers.review / customers.merge checks left', !preg_match("/(can|require_perm)\\('customers\\.(review|merge)'\\)/", $read('app/views/customers-review.php') . $read('app/views/customers.php') . $read('app/views/history.php') . $idx));

// migration 029 and bug 9
$m29 = $read('sql/migrations/029_security_hardening.sql');
check('029 adds the 2FA lock columns', str_contains($m29, 'ADD COLUMN IF NOT EXISTS totp_failed') && str_contains($m29, 'ADD COLUMN IF NOT EXISTS totp_locked_until'));
check('029 keeps the forwarded IP for existing installs only', str_contains($m29, "'client_ip_header','cf-connecting-ip'") && str_contains($m29, 'WHERE EXISTS(SELECT 1 FROM users)'));
check('029 keeps manual entry for roles and users that confirm loading', str_contains($m29, "SELECT role_key,'loading.manual_entry',allowed FROM role_permissions WHERE perm='loading.confirm'") && str_contains($m29, "SELECT user_id,'loading.manual_entry',allowed FROM user_permissions WHERE perm='loading.confirm'"));
check('bug 9: orphan admin.label_test rows removed and dead view gone', str_contains($m29, "DELETE FROM role_permissions WHERE perm='admin.label_test'") && !is_file($root . '/app/views/label-test.php') && !str_contains($idx, "'integrity','label-test'"));
exit($fail ? 1 : 0);
