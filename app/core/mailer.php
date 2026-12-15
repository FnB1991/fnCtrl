<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';

/*
 * 2.8.0: outgoing e-mail through the customer's own SMTP server (Settings > Email).
 *
 * A small SMTP client: STARTTLS (587), implicit TLS (465) or plain (25, for a relay on the same network only), with
 * AUTH PLAIN/LOGIN. Certificates are always verified. The SMTP password is stored encrypted with the server key in
 * storage/secrets (the same key as the two-step verification secrets, see totp_encrypt_secret()).
 * Nothing is sent unless an administrator switched the feature on.
 */

const FN_MAIL_SETTINGS = ['smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_username', 'mail_from', 'mail_from_name', 'mail_reply_to'];
const FN_MAIL_FEATURES = ['mail_feature_reset', 'mail_feature_invite', 'mail_feature_cmr'];
const FN_MAIL_TIMEOUT = 15;

/**
 * 2.14.0: the SMTP server that sends this installation's e-mail. The installation's own server (Settings > Email)
 * when one is saved; otherwise the platform server from config.php ('mail' section), which a hosting operator sets
 * once for every installation on a server, so that a new installation can send invitations and password links
 * before its administrator sets up anything. 'source' is 'site', 'platform' or 'none'.
 * @return array{source:string,host:string,port:int,encryption:string,username:string,password:string,from:string,from_name:string,reply_to:string}
 */
function mail_server(): array
{
    if (trim(setting('smtp_host', '')) !== '') {
        return ['source' => 'site', 'host' => trim(setting('smtp_host', '')), 'port' => (int)setting('smtp_port', '587'),
            'encryption' => setting('smtp_encryption', 'starttls'), 'username' => setting('smtp_username', ''),
            'password' => '', 'from' => setting('mail_from', ''), 'from_name' => setting('mail_from_name', ''), 'reply_to' => setting('mail_reply_to', '')];
    }
    $config = $GLOBALS['CONFIG'] ?? null;
    $c = is_array($config) && is_array($config['mail'] ?? null) ? $config['mail'] : [];
    $str = static fn (string $k, string $d = ''): string => is_scalar($c[$k] ?? null) ? trim((string)$c[$k]) : $d;
    $host = strtolower($str('host'));
    $enc = $str('encryption', 'starttls');
    if ($host === '' || !preg_match('/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/', $host) || !in_array($enc, ['starttls', 'ssl', 'none'], true)) {
        return ['source' => 'none', 'host' => '', 'port' => 587, 'encryption' => 'starttls', 'username' => '', 'password' => '', 'from' => '', 'from_name' => '', 'reply_to' => ''];
    }
    // the sender name: the company's own sender name when it set one, else the platform's
    $name = trim(setting('mail_from_name', '')) !== '' ? trim(setting('mail_from_name', '')) : (trim(setting('sender_name', '')) !== '' ? trim(setting('sender_name', '')) : $str('from_name', 'fnCtrl'));
    return ['source' => 'platform', 'host' => $host, 'port' => (int)$str('port', '587'), 'encryption' => $enc, 'username' => $str('username'),
        'password' => is_string($c['password'] ?? null) ? $c['password'] : '', 'from' => $str('from'), 'from_name' => $name,
        'reply_to' => mail_valid_address(setting('mail_reply_to', '')) ? setting('mail_reply_to', '') : $str('reply_to')];
}
/** 2.11.0 (R11): the saved settings would send the SMTP user name and password without encryption */
function mail_insecure_auth(): bool
{
    $s = mail_server();
    return $s['encryption'] === 'none' && trim($s['username']) !== '';
}
/** the SMTP server is set up (host and sender address), the installation's own or the platform's */
function mail_configured(): bool
{
    $s = mail_server();
    return $s['host'] !== '' && mail_valid_address($s['from']);
}
/**
 * one use of e-mail is switched on and the server is set up: 'reset', 'invite' or 'cmr'. 2.14.0: with the platform
 * server, password reset and invitations are on unless an administrator switched them off.
 */
function mail_feature(string $feature): bool
{
    $default = $feature !== 'cmr' && mail_server()['source'] === 'platform' ? '1' : '0';
    return mail_configured() && setting('mail_feature_' . $feature, $default) === '1';
}
function mail_valid_address(string $address): bool
{
    $address = trim($address);
    return $address !== '' && strlen($address) <= 190 && filter_var($address, FILTER_VALIDATE_EMAIL) !== false
        && !preg_match('/[\r\n,;<>"]/', $address);
}
/**
 * a list typed by a person ("a@x.com, b@y.com"): every address valid, at most $max, duplicates removed.
 * @return list<string>
 */
function mail_parse_list(string $list, int $max = 10): array
{
    $out = [];
    foreach (preg_split('/[,;\s]+/', trim($list)) ?: [] as $a) {
        $a = trim($a);
        if ($a === '') {
            continue;
        }
        if (!mail_valid_address($a)) {
            throw new RuntimeException(t('mail_err_address', ['address' => mb_substr($a, 0, 80)]));
        }
        $out[strtolower($a)] ??= $a;
    }
    if (count($out) > $max) {
        throw new RuntimeException(t('mail_err_too_many', ['max' => (string)$max]));
    }
    return array_values($out);
}
/**
 * validates and saves the Settings > Email form. An empty password field keeps the saved password.
 * @param array<mixed> $post
 * @return array<string,string> the saved values (password excluded), for History
 */
function mail_settings_save(array $post): array
{
    $host = strtolower(trim(to_str($post['smtp_host'] ?? '')));
    if ($host !== '' && !preg_match('/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/', $host)) {
        throw new RuntimeException(t('mail_err_host'));
    }
    $port = trim(to_str($post['smtp_port'] ?? '587'));
    if (!ctype_digit($port) || (int)$port < 1 || (int)$port > 65535) {
        throw new RuntimeException(t('mail_err_port'));
    }
    $enc = to_str($post['smtp_encryption'] ?? 'starttls');
    if (!in_array($enc, ['starttls', 'ssl', 'none'], true)) {
        throw new RuntimeException(t('mail_err_port'));
    }
    $from = trim(to_str($post['mail_from'] ?? ''));
    if ($host !== '' && !mail_valid_address($from)) {
        throw new RuntimeException(t('mail_err_address', ['address' => $from]));
    }
    $replyTo = trim(to_str($post['mail_reply_to'] ?? ''));
    if ($replyTo !== '' && !mail_valid_address($replyTo)) {
        throw new RuntimeException(t('mail_err_address', ['address' => $replyTo]));
    }
    $name = trim(str_replace(["\r", "\n"], ' ', to_str($post['mail_from_name'] ?? '')));
    $user = trim(str_replace(["\r", "\n"], '', to_str($post['smtp_username'] ?? '')));
    // 2.11.0 (R11): a user name means AUTH, and the password must never cross the network in clear text
    if ($user !== '' && $enc === 'none') {
        throw new RuntimeException(t('mail_err_auth_plain'));
    }
    $values = ['smtp_host' => $host, 'smtp_port' => (string)(int)$port, 'smtp_encryption' => $enc, 'smtp_username' => mb_substr($user, 0, 190),
        'mail_from' => $from, 'mail_from_name' => mb_substr($name, 0, 120), 'mail_reply_to' => $replyTo];
    foreach (FN_MAIL_FEATURES as $f) {
        $values[$f] = !empty($post[$f]) ? '1' : '0';
    }
    $values['mail_cmr_bcc'] = !empty($post['mail_cmr_bcc']) ? '1' : '0';
    foreach ($values as $k => $v) {
        save_setting($k, $v);
    }
    $password = to_str($post['smtp_password'] ?? '');
    if ($password !== '') {
        save_setting('smtp_password_enc', totp_encrypt_secret($password));
    } elseif (!empty($post['smtp_password_clear'])) {
        save_setting('smtp_password_enc', '');
    }
    return $values;
}
function mail_password(): string
{
    $srv = mail_server();
    if ($srv['source'] === 'platform') {
        return $srv['password'];
    }
    $enc = setting('smtp_password_enc', '');
    return $enc === '' ? '' : totp_decrypt_secret($enc);
}
/** RFC 2047 for a header with non-ASCII text */
function mail_header_text(string $text): string
{
    $text = trim(str_replace(["\r", "\n"], ' ', $text));
    return preg_match('/[^\x20-\x7e]/', $text) ? '=?UTF-8?B?' . base64_encode($text) . '?=' : $text;
}
function mail_address_header(string $address, string $name = ''): string
{
    $name = trim($name);
    if ($name === '') {
        return '<' . $address . '>';
    }
    $quoted = preg_match('/[^\x20-\x7e]/', $name) ? mail_header_text($name) : '"' . addcslashes($name, '"\\') . '"';
    return $quoted . ' <' . $address . '>';
}
/**
 * builds the MIME message. $m: to (list), bcc (list), subject, text, attachments (list of [filename, mime, bytes]).
 * @param array{to:list<string>,bcc?:list<string>,subject:string,text:string,attachments?:list<array{0:string,1:string,2:string}>} $m
 */
function mail_build(array $m, string $messageId): string
{
    $srv = mail_server();
    $from = $srv['from'];
    $h = [
        'Date: ' . date(DATE_RFC2822),
        'From: ' . mail_address_header($from, $srv['from_name']),
        'To: ' . implode(', ', array_map(static fn ($a) => '<' . $a . '>', $m['to'])),
        'Subject: ' . mail_header_text($m['subject']),
        'Message-ID: <' . $messageId . '@' . (substr(strrchr($from, '@') ?: '@fnctrl.local', 1)) . '>',
        'MIME-Version: 1.0',
        'Auto-Submitted: auto-generated',
        'X-Mailer: fnCtrl',
    ];
    $reply = $srv['reply_to'];
    if (mail_valid_address($reply)) {
        $h[] = 'Reply-To: <' . $reply . '>';
    }
    // one pass: every CRLF, lone CR or lone LF becomes exactly one CRLF (str_replace with a list ran the pairs one after
    // another and turned each CRLF into CR CR LF, which some spam filters score as a malformed message)
    $text = chunk_split(base64_encode((string)preg_replace('/\r\n|\r|\n/', "\r\n", $m['text'])), 76, "\r\n");
    if (empty($m['attachments'])) {
        $h[] = 'Content-Type: text/plain; charset=UTF-8';
        $h[] = 'Content-Transfer-Encoding: base64';
        return implode("\r\n", $h) . "\r\n\r\n" . $text;
    }
    $b = 'fnctrl-' . bin2hex(random_bytes(12));
    $h[] = 'Content-Type: multipart/mixed; boundary="' . $b . '"';
    $body = '--' . $b . "\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . $text;
    foreach ($m['attachments'] as [$name, $mime, $bytes]) {
        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?: 'attachment';
        $body .= '--' . $b . "\r\nContent-Type: " . $mime . '; name="' . $name . "\"\r\nContent-Transfer-Encoding: base64\r\n"
            . 'Content-Disposition: attachment; filename="' . $name . "\"\r\n\r\n" . chunk_split(base64_encode($bytes), 76, "\r\n");
    }
    return implode("\r\n", $h) . "\r\n\r\n" . $body . '--' . $b . "--\r\n";
}
/**
 * sends one message through the configured SMTP server. Throws RuntimeException with a short reason on failure.
 * $transport (tests only) replaces the network: it receives the envelope and the message.
 * @param array{to:list<string>,bcc?:list<string>,subject:string,text:string,attachments?:list<array{0:string,1:string,2:string}>} $m
 */
function mail_send(array $m, ?callable $transport = null): void
{
    if (!mail_configured()) {
        throw new RuntimeException(t('mail_err_not_configured'));
    }
    $to = array_values(array_filter($m['to'], 'mail_valid_address'));
    $bcc = array_values(array_filter($m['bcc'] ?? [], 'mail_valid_address'));
    if ($to === [] || count($to) !== count($m['to'])) {
        throw new RuntimeException(t('mail_err_address', ['address' => implode(', ', $m['to'])]));
    }
    $message = mail_build($m, bin2hex(random_bytes(16)));
    $rcpt = array_values(array_unique(array_merge($to, $bcc)));
    if ($transport !== null) {
        $transport(mail_server()['from'], $rcpt, $message);
        return;
    }
    smtp_deliver(mail_server()['from'], $rcpt, $message);
}
/**
 * the SMTP dialogue. Lines are read until the last line of a multi-line answer.
 * @param list<string> $recipients
 */
function smtp_deliver(string $from, array $recipients, string $message): void
{
    $srv = mail_server();
    $host = $srv['host'];
    $port = $srv['port'];
    $enc = $srv['encryption'];
    // 2.11.0 (R11): a configuration saved before 2.11.0 with a user name and no encryption is refused before connecting
    if (mail_insecure_auth()) {
        throw new RuntimeException(t('mail_err_auth_plain'));
    }
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'SNI_enabled' => true]]);
    $remote = ($enc === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $errno = 0;
    $errstr = '';
    $fp = @stream_socket_client($remote, $errno, $errstr, FN_MAIL_TIMEOUT, STREAM_CLIENT_CONNECT, $ctx);
    if (!is_resource($fp)) {
        throw new RuntimeException(t('mail_err_connect', ['detail' => mb_substr(($errstr ?? '') !== '' ? (string)$errstr : 'connection failed', 0, 120)]));
    }
    stream_set_timeout($fp, FN_MAIL_TIMEOUT);
    $read = static function () use ($fp): array {
        $all = '';
        while (($line = fgets($fp, 1024)) !== false) {
            $all .= $line;
            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }
        return [(int)substr($all, 0, 3), trim($all)];
    };
    $cmd = static function (string $line, array $ok) use ($fp, $read): string {
        fwrite($fp, $line . "\r\n");
        [$code, $text] = $read();
        if (!in_array($code, $ok, true)) {
            // never echo the credentials back
            $shown = str_starts_with($line, 'AUTH') || !preg_match('/^[A-Z]/', $line) ? 'AUTH' : strtok($line, ' ');
            throw new RuntimeException(t('mail_err_server', ['detail' => $shown . ': ' . mb_substr($text, 0, 160)]));
        }
        return $text;
    };
    try {
        [$code, $greet] = $read();
        if ($code !== 220) {
            throw new RuntimeException(t('mail_err_server', ['detail' => mb_substr($greet, 0, 160)]));
        }
        $helo = 'fnctrl.local';
        $ehlo = $cmd('EHLO ' . $helo, [250]);
        if ($enc === 'starttls') {
            $cmd('STARTTLS', [220]);
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                throw new RuntimeException(t('mail_err_tls'));
            }
            $ehlo = $cmd('EHLO ' . $helo, [250]);
        }
        $user = $srv['username'];
        if ($user !== '') {
            $pass = mail_password();
            if (preg_match('/AUTH[ =][^\r\n]*PLAIN/i', $ehlo)) {
                $cmd('AUTH PLAIN ' . base64_encode("\0" . $user . "\0" . $pass), [235]);
            } else {
                $cmd('AUTH LOGIN', [334]);
                $cmd(base64_encode($user), [334]);
                $cmd(base64_encode($pass), [235]);
            }
        }
        $cmd('MAIL FROM:<' . $from . '>', [250]);
        foreach ($recipients as $r) {
            $cmd('RCPT TO:<' . $r . '>', [250, 251]);
        }
        $cmd('DATA', [354]);
        // dot-stuffing (RFC 5321 4.5.2)
        $data = preg_replace('/^\./m', '..', $message) ?? $message;
        $cmd($data . "\r\n.", [250]);
        @fwrite($fp, "QUIT\r\n");
    } finally {
        fclose($fp);
    }
}
/** an absolute link to a page of this installation (config base_url) */
function mail_link(string $path): string
{
    $base = rtrim(to_str(config_value('app', 'base_url') ?? ''), '/');
    return $base . '/' . ltrim($path, '/');
}
/** the company name used in e-mail text (the sender name, else the company name from Settings) */
function mail_site_name(): string
{
    $name = trim(setting('mail_from_name', ''));
    return $name !== '' ? $name : (trim(setting('sender_name', '')) !== '' ? trim(setting('sender_name', '')) : 'fnCtrl');
}
/**
 * the addresses the "Email CMR" dialog suggests: the customer's and the carrier's (loaded carrier, else planned).
 * @param array<string,mixed> $s get_shipment() row
 * @return array{customer:string,carrier:string,carrier_name:string}
 */
function cmr_email_defaults(array $s): array
{
    $out = ['customer' => '', 'carrier' => '', 'carrier_name' => ''];
    try {
        if (db_column_exists('customers', 'email') && to_int($s['customer_id'] ?? 0) > 0) {
            $q = db()->prepare('SELECT email FROM customers WHERE id=?');
            $q->execute([to_int($s['customer_id'])]);
            $out['customer'] = (string)$q->fetchColumn();
        }
        $carrier = trim(to_str($s['loaded_carrier'] ?? '')) !== '' ? to_str($s['loaded_carrier']) : to_str($s['planned_carrier'] ?? '');
        if ($carrier !== '' && db_column_exists('carriers', 'email')) {
            $q = db()->prepare('SELECT name,email FROM carriers WHERE LOWER(name)=LOWER(?) LIMIT 1');
            $q->execute([$carrier]);
            $c = $q->fetch(PDO::FETCH_ASSOC);
            if (is_array($c)) {
                $out['carrier'] = to_str($c['email']);
                $out['carrier_name'] = to_str($c['name']);
            }
        }
    } catch (Throwable $e) {
    }
    return $out;
}
/**
 * sends the CMR of a shipment as a PDF (the full form, ready to print on plain paper) to the given addresses.
 * $transport: tests only (see mail_send()).
 */
function cmr_email_send(string $sh, string $toList, string $note, ?callable $transport = null): void
{
    if (!mail_feature('cmr')) {
        throw new RuntimeException(t('mail_err_not_configured'));
    }
    $s = get_shipment($sh);
    if (!$s || ($s['cmr_status'] ?? '') === 'Cancelled') {
        throw new RuntimeException(t('err_cancelled_missing'));
    }
    $to = mail_parse_list($toList, 5);
    $pdf = cmr_pdf_bytes($sh, true);
    if ($pdf === null) {
        throw new RuntimeException(t('err_cancelled_missing'));
    }
    $me = current_user();
    $bcc = [];
    if (setting('mail_cmr_bcc', '0') === '1' && $me !== null) {
        $q = db()->prepare('SELECT email FROM users WHERE id=?');
        $q->execute([to_int($me['id'])]);
        $own = (string)$q->fetchColumn();
        if (mail_valid_address($own)) {
            $bcc[] = $own;
        }
    }
    $note = trim(mb_substr(str_replace("\r", '', $note), 0, 2000));
    $refs = '';
    try {
        $q = db()->prepare("SELECT GROUP_CONCAT(COALESCE(NULLIF(crn_display,''),ref_value) ORDER BY position SEPARATOR ', ') FROM shipment_refs WHERE sh=?");
        $q->execute([$sh]);
        $refs = (string)$q->fetchColumn();
    } catch (Throwable $e) {
    }
    $text = "Dear Sir or Madam,\r\n\r\nPlease find attached the CMR consignment note " . $sh . ' (revision ' . to_int($s['rev']) . ")."
        . "\r\n\r\nConsignee: " . to_str($s['company']) . ', ' . to_str($s['postcode_city']) . ', ' . country_print_name(to_str($s['country']))
        . ($refs !== '' ? "\r\nReference(s): " . $refs : '')
        . "\r\nPallets: " . to_int($s['pallets'])
        . ($note !== '' ? "\r\n\r\n" . str_replace("\n", "\r\n", $note) : '')
        . "\r\n\r\nKind regards,\r\n" . mail_site_name() . "\r\n";
    try {
        mail_send(['to' => $to, 'bcc' => $bcc, 'subject' => 'CMR ' . $sh . ' - ' . to_str($s['company']), 'text' => $text, 'attachments' => [['CMR-' . $sh . '.pdf', 'application/pdf', $pdf]]], $transport);
    } catch (RuntimeException $e) {
        add_history($sh, 'E-mail failed', null, null, to_int($s['rev']), 'CMR to ' . implode(', ', $to) . ': ' . mb_substr($e->getMessage(), 0, 300));
        throw $e;
    }
    add_history($sh, 'CMR e-mailed', null, implode(', ', $to), to_int($s['rev']), 'CMR revision ' . to_int($s['rev']) . ' sent to ' . implode(', ', $to));
}
