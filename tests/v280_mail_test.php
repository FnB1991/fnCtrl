<?php

declare(strict_types=1);
/*
 * 2.8.0: outgoing e-mail without a database. Addresses and lists, the MIME message (headers, attachment, no header
 * injection) and the SMTP dialogue against a local one-connection server (tests/support/fake_smtp.php): relay without
 * AUTH (2.11.0: AUTH LOGIN is covered after STARTTLS in tests/v2110_mail_auth_test.php), envelope, dot-stuffing, and a refused recipient.
 */
require __DIR__ . '/_harness.php';
$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/fn-mail-test-' . getmypid() . '-' . bin2hex(random_bytes(4));
define('FN_TEST_TOTP_KEY_PATH', $tmp . '/secrets/totp.key');
require $root . '/app/core/helpers.php';
$GLOBALS['T'] = require $root . '/lang/en.php';
$GLOBALS['_settings_cache'] = [];
require $root . '/app/core/totp.php';
require $root . '/app/core/mailer.php';
register_shutdown_function(static function () use ($tmp): void {
    exec('rm -rf ' . escapeshellarg($tmp));
});
$set = static function (array $values): void {
    foreach ($values as $k => $v) {
        $GLOBALS['_settings_cache'][$k] = $v;
    }
};

check('address: a normal address is valid', mail_valid_address('ops@example.com'));
check('address: header characters are refused', !mail_valid_address("a@example.com\r\nBcc: x@evil.test") && !mail_valid_address('a@example.com,b@example.com') && !mail_valid_address('<a@example.com>'));
check('list: commas, semicolons and spaces separate; duplicates removed', mail_parse_list('a@x.test; b@y.test, A@x.test  c@z.test') === ['a@x.test', 'b@y.test', 'c@z.test']);
$tooMany = false;
try {
    mail_parse_list('a@x.test b@x.test c@x.test', 2);
} catch (RuntimeException $e) {
    $tooMany = true;
}
check('list: more than the maximum is refused', $tooMany);
check('features: off while no server is set', !mail_configured() && !mail_feature('cmr'));

$set(['mail_from' => 'noreply@example.test', 'mail_from_name' => 'Müller Logistics', 'mail_reply_to' => 'office@example.test', 'smtp_host' => '127.0.0.1', 'mail_feature_cmr' => '1']);
check('features: on once server and sender are set and the feature is ticked', mail_configured() && mail_feature('cmr') && !mail_feature('reset'));
$msg = mail_build(['to' => ['a@x.test'], 'subject' => "CMR NL1 \r\nBcc: evil@x.test", 'text' => "Line 1\n.\nLine 3", 'attachments' => [['CMR-NL1.pdf', 'application/pdf', '%PDF-1.4 test']]], 'abc');
[$head] = explode("\r\n\r\n", $msg, 2);
check('MIME: the subject cannot add a header', !preg_match('/^Bcc:/mi', $head) && (bool)preg_match('/^Subject: CMR NL1 +Bcc: evil@x.test\r?$/m', $head));
check('MIME: a non-ASCII sender name is encoded', str_contains($head, 'From: =?UTF-8?B?' . base64_encode('Müller Logistics') . '?= <noreply@example.test>'));
check('MIME: Reply-To, Message-ID and Auto-Submitted are set', str_contains($head, 'Reply-To: <office@example.test>') && str_contains($head, 'Message-ID: <abc@example.test>') && str_contains($head, 'Auto-Submitted: auto-generated'));
check('MIME: the PDF is attached in base64', str_contains($msg, 'Content-Disposition: attachment; filename="CMR-NL1.pdf"') && str_contains($msg, base64_encode('%PDF-1.4 test')));
// 2.8.1: CRLF, lone LF and lone CR each become exactly one CRLF (2.8.0 turned CRLF into CR CR LF)
$plain = mail_build(['to' => ['a@x.test'], 'subject' => 'Test', 'text' => "A\r\n\r\nB\nC\rD\r\n"], 'eol');
$plainBody = base64_decode(str_replace("\r\n", '', explode("\r\n\r\n", $plain, 2)[1]));
check('MIME: line endings are normalised to single CRLF', $plainBody === "A\r\n\r\nB\r\nC\r\nD\r\n");

/** runs one delivery against the fake server; returns [error or '', what the server received] */
function fake_smtp_send(string $mode, array $mail): array
{
    $log = sys_get_temp_dir() . '/fn-fake-smtp-' . bin2hex(random_bytes(4)) . '.log';
    $proc = proc_open([PHP_BINARY, __DIR__ . '/support/fake_smtp.php', $log, $mode], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    $port = (int)trim((string)fgets($pipes[1]));
    $GLOBALS['_settings_cache']['smtp_port'] = (string)$port;
    $error = '';
    try {
        mail_send($mail);
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }
    fclose($pipes[0]);
    fclose($pipes[1]);
    proc_close($proc);
    $seen = (string)@file_get_contents($log);
    @unlink($log);
    return [$error, $seen];
}
// 2.11.0 (R11): AUTH needs encryption, so the plain session here is a relay without sign-in; AUTH LOGIN after STARTTLS
// is tested in tests/v2110_mail_auth_test.php
$set(['smtp_encryption' => 'none', 'smtp_username' => '', 'smtp_password_enc' => totp_encrypt_secret('s3cret-pass')]);
[$err, $seen] = fake_smtp_send('', ['to' => ['a@x.test'], 'bcc' => ['me@x.test'], 'subject' => 'Test', 'text' => "Hello\n.\nEnd"]);
check('SMTP: delivered without an error', $err === '', $err);
check('SMTP: a relay without user name sends no AUTH and never the password', !str_contains($seen, 'AUTH') && !str_contains($seen, base64_encode('s3cret-pass')));
check('SMTP: envelope has the sender and both recipients (Bcc only in the envelope)', str_contains($seen, 'MAIL FROM:<noreply@example.test>') && str_contains($seen, 'RCPT TO:<a@x.test>') && str_contains($seen, 'RCPT TO:<me@x.test>') && !str_contains($seen, 'Bcc:'));
check('SMTP: message ends with CRLF.CRLF and QUIT follows', str_contains($seen, "\r\n.\r\nQUIT"));
[$err, $seen] = fake_smtp_send('reject-rcpt', ['to' => ['a@x.test'], 'subject' => 'Test', 'text' => 'x']);
check('SMTP: a refused recipient is reported, without the password', str_contains($err, '550') && !str_contains($err, base64_encode('s3cret-pass')), $err);
$set(['smtp_port' => '1']);
$e2 = '';
try {
    smtp_deliver('noreply@example.test', ['a@x.test'], 'x');
} catch (RuntimeException $e) {
    $e2 = $e->getMessage();
}
check('SMTP: no server listening -> a clear connection error', str_starts_with($e2, 'No connection to the mail server'), $e2);

fn_harness_finish('v280_mail');
