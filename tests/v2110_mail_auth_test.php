<?php

declare(strict_types=1);
/*
 * 2.11.0 (R11): the SMTP user name and password never cross the network without encryption.
 * - General Settings > Email refuses a user name with encryption "none";
 * - a configuration saved before 2.11.0 (user name + "none") is refused before any connection, and System health shows
 *   it in red; a relay without a user name still works without encryption (no AUTH sent);
 * - AUTH LOGIN still works after STARTTLS (local one-connection server with its own certificate authority; the sending
 *   part runs in a child PHP process started with -d openssl.cafile).
 */
require __DIR__ . '/_harness.php';
$root = dirname(__DIR__);
$child = ($argv[1] ?? '') === 'child';
$tmp = $child ? (string)$argv[2] : sys_get_temp_dir() . '/fn-mail-auth-' . getmypid() . '-' . bin2hex(random_bytes(4));
define('FN_TEST_TOTP_KEY_PATH', $tmp . '/secrets/totp.key');
require $root . '/app/core/helpers.php';
$GLOBALS['T'] = require $root . '/lang/en.php';
$GLOBALS['_settings_cache'] = [];
require $root . '/app/core/totp.php';
require $root . '/app/core/mailer.php';
$set = static function (array $values): void {
    foreach ($values as $k => $v) {
        $GLOBALS['_settings_cache'][$k] = $v;
    }
};
$set(['mail_from' => 'noreply@example.test', 'mail_from_name' => 'Sender', 'smtp_host' => '127.0.0.1', 'mail_feature_cmr' => '1']);
if ($child) {
    // child: send once through STARTTLS + AUTH LOGIN; the parent checks what the server saw
    $set(['smtp_port' => (string)$argv[3], 'smtp_encryption' => 'starttls', 'smtp_username' => 'mailer', 'smtp_password_enc' => totp_encrypt_secret('s3cret-pass')]);
    try {
        mail_send(['to' => ['a@x.test'], 'subject' => 'Test', 'text' => 'Hello']);
        echo "SENT\n";
    } catch (RuntimeException $e) {
        echo 'ERROR ', $e->getMessage(), "\n";
    }
    exit(0);
}
register_shutdown_function(static function () use ($tmp): void {
    exec('rm -rf ' . escapeshellarg($tmp));
});
@mkdir($tmp . '/secrets', 0700, true);

$save = static function (array $post): string {
    try {
        mail_settings_save($post + ['smtp_host' => 'smtp.example.test', 'smtp_port' => '25', 'mail_from' => 'noreply@example.test']);
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }
    return '';
};
check('settings: a user name with encryption "none" is refused before anything is saved', $save(['smtp_encryption' => 'none', 'smtp_username' => 'mailer']) === t('mail_err_auth_plain'));
check('settings: the refusal text names the encrypted choices', str_contains(t('mail_err_auth_plain'), 'STARTTLS') && str_contains(t('mail_err_auth_plain'), 'SSL/TLS'));

// a configuration saved before 2.11.0
$set(['smtp_encryption' => 'none', 'smtp_username' => 'mailer', 'smtp_password_enc' => totp_encrypt_secret('s3cret-pass'), 'smtp_port' => '1']);
check('health: user name + no encryption is reported', mail_insecure_auth() === true);
$err = '';
try {
    smtp_deliver('noreply@example.test', ['a@x.test'], 'x');
} catch (RuntimeException $e) {
    $err = $e->getMessage();
}
check('delivery: refused before connecting (not a connection error), the password is never sent', $err === t('mail_err_auth_plain'), $err);
$health = (string)file_get_contents($root . '/app/views/system-health.php');
check('health page: shows the red line when mail is set up with a user name and no encryption', str_contains($health, "if (mail_configured() && mail_insecure_auth()) {\n    \$add(t('health_mail_auth'), 'error'"));

/** one session against the fake server; returns [error or '', what the server received] */
function fake_session(string $mode, callable $send, array $extra = []): array
{
    $log = sys_get_temp_dir() . '/fn-fake-smtp-' . bin2hex(random_bytes(4)) . '.log';
    $proc = proc_open(array_merge([PHP_BINARY, __DIR__ . '/support/fake_smtp.php', $log, $mode], $extra), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    $port = (int)trim((string)fgets($pipes[1]));
    $error = $send($port);
    fclose($pipes[0]);
    fclose($pipes[1]);
    proc_close($proc);
    $seen = (string)@file_get_contents($log);
    @unlink($log);
    return [$error, $seen];
}
// a relay without sign-in keeps working without encryption
$set(['smtp_username' => '']);
[$err, $seen] = fake_session('', static function (int $port) use ($set): string {
    $set(['smtp_port' => (string)$port]);
    try {
        mail_send(['to' => ['a@x.test'], 'subject' => 'Test', 'text' => 'Hello']);
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }
    return '';
});
check('relay: no user name and no encryption still delivers', $err === '' && str_contains($seen, 'RCPT TO:<a@x.test>'), $err);
check('relay: no AUTH command is sent', !str_contains($seen, 'AUTH'));

// AUTH LOGIN after STARTTLS, certificate checked against a local authority
$ok = true;
foreach (['req -x509 -newkey rsa:2048 -nodes -keyout ca.key -out ca.pem -days 2 -subj "/CN=fnCtrl test CA"', 'req -newkey rsa:2048 -nodes -keyout srv.key -out srv.csr -subj "/CN=127.0.0.1"'] as $a) {
    exec('cd ' . escapeshellarg($tmp) . ' && openssl ' . $a . ' 2>/dev/null', $o, $rc);
    $ok = $ok && $rc === 0;
}
file_put_contents($tmp . '/ext.cnf', "subjectAltName=IP:127.0.0.1\n");
exec('cd ' . escapeshellarg($tmp) . ' && openssl x509 -req -in srv.csr -CA ca.pem -CAkey ca.key -CAcreateserial -out srv.crt -days 2 -extfile ext.cnf 2>/dev/null && cat srv.crt srv.key > srv.pem', $o, $rc);
if (!$ok || $rc !== 0) {
    echo "SKIP STARTTLS session (openssl not available)\n";
    fn_harness_finish('v2110_mail_auth');
}
[$out, $seen] = fake_session('starttls', static function (int $port) use ($tmp): string {
    return (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -d openssl.cafile=' . escapeshellarg($tmp . '/ca.pem') . ' ' . escapeshellarg(__FILE__) . ' child ' . escapeshellarg($tmp) . ' ' . $port . ' 2>&1');
}, [$tmp . '/srv.pem']);
$plainPart = explode('--TLS--', $seen)[0];
check('STARTTLS: delivered', trim($out) === 'SENT', $out);
check('STARTTLS: the session was encrypted before AUTH', str_contains($seen, "STARTTLS\r\n--TLS--\r\n") && !str_contains($plainPart, 'AUTH'));
check('STARTTLS: AUTH LOGIN with the stored (encrypted) password, inside TLS', str_contains($seen, "AUTH LOGIN\r\n" . base64_encode('mailer') . "\r\n" . base64_encode('s3cret-pass') . "\r\n") && !str_contains($plainPart, base64_encode('s3cret-pass')));

fn_harness_finish('v2110_mail_auth');
