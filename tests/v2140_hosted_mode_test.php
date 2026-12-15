<?php

declare(strict_types=1);
/*
 * 2.14.0 hosted mode: operator-only permissions, platform e-mail fallback, the config.php sections an answers file
 * may write, the shared Nominatim folder and the command-line update tool. Pure functions with a fake settings cache.
 */
require __DIR__ . '/_harness.php';
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$GLOBALS['T'] = require $root . '/lang/en.php';
foreach (['typed', 'db', 'helpers', 'auth', 'mailer', 'customer_verification', 'install'] as $f) {
    require_once $root . '/app/core/' . $f . '.php';
}

// hosted_mode() switch
$GLOBALS['CONFIG'] = [];
check('hosted mode is off without the config section', !hosted_mode());
$GLOBALS['CONFIG'] = ['hosted' => ['enabled' => 'yes']];
check('hosted mode needs a real true (no truthy strings)', !hosted_mode());
$GLOBALS['CONFIG'] = ['hosted' => ['enabled' => true]];
check('hosted mode on with enabled => true', hosted_mode());
check('operator permissions are updates, database and integrity', FN_HOSTED_OPERATOR_PERMS === ['admin.updates', 'admin.database', 'admin.integrity']);
$auth = (string)file_get_contents($root . '/app/core/auth.php');
check('can() refuses operator permissions in hosted mode before the admin shortcut', src_pos($auth, 'in_array($perm, FN_HOSTED_OPERATOR_PERMS, true) && hosted_mode()') < src_pos($auth, "if (\$u['role'] === 'admin') {\n        return true;"));

// platform e-mail
$GLOBALS['_settings_cache'] = [];
$GLOBALS['CONFIG'] = [];
check('no mail server without settings or platform config', mail_server()['source'] === 'none' && !mail_configured());
$GLOBALS['CONFIG'] = ['mail' => ['host' => 'smtp.example.eu', 'port' => 465, 'encryption' => 'ssl', 'username' => 'u', 'password' => 'p', 'from' => 'noreply@example.eu', 'from_name' => 'fnCtrl']];
$s = mail_server();
check('platform server used when the installation has none', $s['source'] === 'platform' && $s['host'] === 'smtp.example.eu' && $s['port'] === 465 && mail_configured());
check('platform password comes from config', mail_password() === 'p');
check('invite and reset default on with the platform server', mail_feature('invite') && mail_feature('reset'));
check('CMR e-mail stays off by default', !mail_feature('cmr'));
$GLOBALS['_settings_cache'] = ['mail_feature_invite' => '0', 'sender_name' => 'Airfreight Logistics'];
check('an administrator can still switch invitations off', !mail_feature('invite'));
check('sender name is the company name', mail_server()['from_name'] === 'Airfreight Logistics');
$GLOBALS['_settings_cache'] = ['smtp_host' => 'mail.customer.nl', 'mail_from' => 'it@customer.nl'];
check('the installation\'s own server wins over the platform', mail_server()['source'] === 'site' && mail_server()['host'] === 'mail.customer.nl');
check('own server keeps features off by default', !mail_feature('invite'));
$GLOBALS['_settings_cache'] = [];
$GLOBALS['CONFIG'] = ['mail' => ['host' => 'bad host!', 'from' => 'noreply@example.eu']];
check('an invalid platform host is ignored', mail_server()['source'] === 'none');
$GLOBALS['CONFIG'] = ['mail' => ['host' => 'smtp.example.eu', 'from' => 'noreply@example.eu', 'encryption' => 'none', 'username' => 'u']];
check('platform user name without encryption is refused like a site setting', mail_insecure_auth());
$msg = mail_build(['to' => ['a@b.nl'], 'subject' => 'x', 'text' => 'y'], 'id1');
check('From header uses the platform sender', str_contains($msg, '<noreply@example.eu>'));

// answers -> config.php
$p = install_platform_config(['hosted' => true, 'mail' => ['host' => 'SMTP.Example.EU', 'port' => '587', 'from' => 'noreply@example.eu', 'password' => 's3cr"et', 'from_name' => "fn\nCtrl"], 'verification_shared_dir' => '/var/lib/fnctrl-shared/', 'other' => 1]);
check('platform config keeps hosted, mail and verification only', array_keys($p) === ['hosted', 'mail', 'verification']);
check('mail host lower-cased, port numeric', $p['mail']['host'] === 'smtp.example.eu' && $p['mail']['port'] === 587);
check('from name loses line breaks', !str_contains($p['mail']['from_name'], "\n"));
check('shared dir without trailing slash', $p['verification']['shared_dir'] === '/var/lib/fnctrl-shared');
check('relative or parent shared dir refused', install_platform_config(['verification_shared_dir' => '../x']) === [] && install_platform_config(['verification_shared_dir' => '/a/../b']) === []);
check('mail without valid sender left out', !isset(install_platform_config(['mail' => ['host' => 'smtp.x.eu', 'from' => 'nope']])['mail']));
check('hosted only with a real true', install_platform_config(['hosted' => 1]) === []);
$php = install_config_php(['db_host' => 'h', 'db_port' => 3306, 'db_name' => 'n', 'db_user' => 'u', 'timezone' => 'Europe/Amsterdam', 'base_url' => 'https://a.example.eu/', 'platform' => $p], 'pw', 'sec');
$tmp = tempnam(sys_get_temp_dir(), 'cfg');
file_put_contents($tmp, $php);
$cfg = require $tmp;
unlink($tmp);
check('config.php carries the platform sections and stays valid PHP', ($cfg['hosted']['enabled'] ?? null) === true && ($cfg['mail']['password'] ?? '') === 's3cr"et' && $cfg['app']['base_url'] === 'https://a.example.eu');

// Nominatim
$GLOBALS['CONFIG'] = [];
check('Nominatim files stay per installation by default', str_ends_with(customer_nominatim_file('rate'), '/storage/verification/nominatim.rate'));
$dir = sys_get_temp_dir() . '/fnc-shared-' . bin2hex(random_bytes(3));
mkdir($dir);
$GLOBALS['CONFIG'] = ['verification' => ['shared_dir' => $dir]];
check('shared folder used when configured and present', customer_nominatim_file('rate') === $dir . '/nominatim.rate' && customer_nominatim_file('pause') === $dir . '/nominatim.pause');
rmdir($dir);
check('missing shared folder falls back to the installation', str_contains(customer_nominatim_file('rate'), '/storage/verification/'));

// sources
$cli = (string)file_get_contents($root . '/bin/fncontrol-install.php');
check('install sends the invitation only when asked', src_has($cli, "if (!empty(\$in['admin_send_invite'])) {"));
check('temporary password hidden once the invitation went out', src_has($cli, "\$result['admin_password'] = '';"));
$upd = (string)file_get_contents($root . '/bin/fncontrol-update.php');
check('update tool refuses root and web', src_has($upd, 'posix_geteuid() === 0') && src_has($upd, "PHP_SAPI !== 'cli'"));
check('update tool uses the same validation and apply as the web page', src_has($upd, 'update_make_plan($dest)') && src_has($upd, 'update_validate($dest)') && src_has($upd, 'update_apply($dest, $m)'));
$lic = (string)file_get_contents($root . '/app/actions/license.php');
check('licence upload refused in hosted mode', src_pos($lic, 'if (hosted_mode())') < src_pos($lic, 'license_install($text)'));
$set = (string)file_get_contents($root . '/app/actions/settings.php');
check('settings keep operator values in hosted mode', src_has($set, "unset(\$_POST['backup_public_key'], \$_POST['backup_retention_days'], \$_POST['backup_include_files']);"));
foreach (['en', 'pt', 'nl'] as $l) {
    $L = require $root . '/lang/' . $l . '.php';
    $miss = array_filter(['mail_platform_in_use', 'hosted_managed_by_operator', 'install_step_invite', 'install_invite_ok', 'install_invite_failed'], static fn ($k) => ($L[$k] ?? '') === '');
    check("hosted texts present in $l", $miss === []);
}

// invitation and reset e-mails in the user's own language
require_once $root . '/app/core/password_links.php';
$GLOBALS['CONFIG'] = ['app' => ['base_url' => 'https://acme.example.eu']];
$GLOBALS['_settings_cache'] = ['sender_name' => 'Van Dijk Transport B.V.'];
$nl = password_link_mail_text('invite', 'Jan van Dijk', 'admin', 'TOK', 'nl');
check('invite in Dutch, company without a double dot', str_contains($nl, 'Beste Jan van Dijk,') && str_contains($nl, 'in fnCtrl bij Van Dijk Transport B.V.') && !str_contains($nl, 'B.V..')
    && str_contains($nl, 'https://acme.example.eu/password-link.php?token=TOK') && str_contains($nl, 'Gebruikersnaam: admin'));
check('reset in Portuguese, invite in English by default', str_contains(password_link_mail_text('reset', '', 'ana', 'T', 'pt'), 'Olá, ana,') && str_contains(password_link_mail_text('invite', 'Emma', 'admin', 'T'), 'An account was created for you in fnCtrl at Van Dijk Transport B.V.'));
check('unknown language falls back to English', t_lang('xx', 'mail_invite_subject') === 'Your fnCtrl account' && t_lang('nl', 'mail_invite_subject') === 'Uw fnCtrl-account');
$pl = (string)file_get_contents($root . '/app/core/password_links.php');
check('both e-mails use the recipient\'s language', substr_count($pl, "to_str(\$u['language'])") === 4 && substr_count($pl, 'login,display_name,email,language FROM users') === 2);
foreach (['en', 'pt', 'nl'] as $l) {
    $L = require $root . '/lang/' . $l . '.php';
    $ok = true;
    foreach (['mail_invite_subject', 'mail_invite_at', 'mail_invite_body', 'mail_reset_subject', 'mail_reset_body'] as $k) {
        if (($L[$k] ?? '') === '') {
            $ok = false;
        }
    }
    $ok = $ok && str_contains($L['mail_invite_body'], '{link}') && str_contains($L['mail_invite_body'], '{at}') && str_contains($L['mail_reset_body'], '{link}') && str_contains($L['mail_invite_at'], '{company}');
    check("password e-mail texts present in $l", $ok);
}
fn_harness_finish('v2140_hosted_mode_test');
