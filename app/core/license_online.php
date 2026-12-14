<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';
require_once __DIR__ . '/error_report.php';
/*
 * online licence check against the author's fnAdmin.
 * - While someone works, a page request checks when the last answer is older than 30 s (2 s connect / 3 s total timeout);
 *   cron (bin/fncontrol-license-check.php, every minute) covers idle time.
 * - The answer is signed with the licence key (L1) over "fncontrol-status-v1\n" + payload and echoes our nonce, the
 *   licence number and the installation hash; its time must be within 10 minutes of ours. A forged or replayed answer
 *   is ignored (it counts as "no contact").
 * - revoked / suspended / unknown  -> the installation is blocked completely (only the licence page for admins).
 * - a newer licence replaced ours  -> the answer carries it and it is installed automatically.
 * - the request also carries the error summary (error_report.php): total since installation, time and scrubbed
 *   description of the last one, so fnAdmin can show a notice when an installation starts failing.
 * - 2.7.0: a signed update offered for this version is kept in the setting update_offer and shown on System update,
 *   where an admin downloads it (update_online.php); the package is checked like an uploaded one before anything changes.
 * - no valid contact for 3 days -> warning for admins; for 7 days -> blocked until fnAdmin answers again.
 * - 2.11.0: on day 3 and on day 6 without contact the active administrators with an e-mail address get one e-mail each
 *   (when e-mail is set up), so a broken connection is noticed before the block (license_offline_notify()).
 */

const FN_LICENSE_ONLINE_TTL = 30;           // seconds between page-triggered checks after a good answer
const FN_LICENSE_ONLINE_RETRY = 120;        // seconds between page-triggered checks after a failure (cron keeps trying every minute)
const FN_LICENSE_ONLINE_WARN_DAYS = 3;
const FN_LICENSE_ONLINE_BLOCK_DAYS = 7;
const FN_LICENSE_ONLINE_SKEW = 600;
const FN_LICENSE_BLOCK_STATUSES = ['revoked', 'suspended', 'unknown'];
/** 2.11.0 (R14): administrators get one e-mail after this many days without a valid answer (when e-mail is set up) */
const FN_LICENSE_OFFLINE_MAIL_DAYS = [3, 6];

/** The check URL: fixed by the author (a fake server cannot sign answers anyway). Tests may point it elsewhere. */
function license_online_url(): string
{
    if (defined('FNCONTROL_TEST_BOOTSTRAP') && is_string(getenv('FN_TEST_LICENSE_URL')) && getenv('FN_TEST_LICENSE_URL') !== '') {
        return (string)getenv('FN_TEST_LICENSE_URL');
    }
    return product_license_check_url();
}

/**
 * Check a signed status answer. Pure function.
 * @param array<string,string> $keys
 * @return array{ok:bool,error:string,data:array<string,mixed>}
 */
function license_online_verify(string $body, array $keys, string $lic, string $installHash, string $nonce, int $now): array
{
    $fail = static fn (string $e): array => ['ok' => false, 'error' => $e, 'data' => []];
    if (!function_exists('sodium_crypto_sign_verify_detached')) {
        return $fail('sodium');
    }
    $env = json_decode($body, true);
    if (!is_array($env) || ($env['format'] ?? '') !== 'fncontrol-status' || ($env['v'] ?? null) !== 1) {
        return $fail('format');
    }
    $kid = to_str($env['kid'] ?? '');
    if (!isset($keys[$kid])) {
        return $fail('key');
    }
    $pub = base64_decode($keys[$kid], true);
    $raw = base64_decode(to_str($env['payload'] ?? ''), true);
    $sig = base64_decode(to_str($env['sig'] ?? ''), true);
    if ($pub === false || strlen($pub) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || $raw === false || $sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
        return $fail('format');
    }
    if (!sodium_crypto_sign_verify_detached($sig, "fncontrol-status-v1\n" . $raw, $pub)) {
        return $fail('signature');
    }
    $p = json_decode($raw, true);
    if (!is_array($p) || ($p['v'] ?? null) !== 1) {
        return $fail('format');
    }
    if (!is_string($p['lic'] ?? null) || !hash_equals($lic, $p['lic']) || !is_string($p['install'] ?? null) || !hash_equals($installHash, $p['install'])
        || !is_string($p['nonce'] ?? null) || !hash_equals($nonce, $p['nonce'])) {
        return $fail('mismatch');
    }
    if (!is_int($p['at'] ?? null) || abs($now - $p['at']) > FN_LICENSE_ONLINE_SKEW) {
        return $fail('time');
    }
    if (!in_array($p['status'] ?? null, ['active', 'revoked', 'suspended', 'unknown'], true)) {
        return $fail('format');
    }
    $licText = $p['license'] ?? null;
    if ($licText !== null && (!is_string($licText) || strlen($licText) > 20000)) {
        return $fail('format');
    }
    return ['ok' => true, 'error' => '', 'data' => ['status' => $p['status'], 'current' => is_string($p['current'] ?? null) ? $p['current'] : null, 'license' => $licText, 'at' => $p['at'],
        'info' => is_array($p['info'] ?? null) ? license_online_clean_info($p['info']) : null,
        'update' => ($p['status'] === 'active' && is_array($p['update'] ?? null)) ? license_online_clean_update($p['update']) : null]];
}

/**
 * 2.7.0: signed update offered by fnAdmin with the status answer ({version, requires, sha256, notes, signed_update_id}).
 * Only a well-formed offer for a newer version is kept; anything else is ignored (null), never refused, so a bad
 * offer cannot cost the installation its licence answer. Pure function.
 * @param array<mixed> $u
 * @return array{version:string,requires:string,sha256:string,notes:string,signed_update_id:int}|null
 */
function license_online_clean_update(array $u): ?array
{
    $re = '/^\d+\.\d+\.\d+(?:-[A-Za-z0-9.-]+)?$/';
    $version = $u['version'] ?? null;
    $requires = $u['requires'] ?? null;
    $sha = $u['sha256'] ?? null;
    $id = $u['signed_update_id'] ?? null;
    $notes = $u['notes'] ?? '';
    if (!is_string($version) || !preg_match($re, $version) || !is_string($requires) || !preg_match($re, $requires) || version_compare($version, $requires, '<=')
        || !is_string($sha) || !preg_match('/^[a-f0-9]{64}$/', $sha) || !is_int($id) || $id <= 0 || !is_string($notes)) {
        return null;
    }
    $notes = mb_substr(trim((string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', $notes)), 0, 4000);
    return ['version' => $version, 'requires' => $requires, 'sha256' => $sha, 'notes' => $notes, 'signed_update_id' => $id];
}

/**
 * display information sent by fnAdmin (customer record, product names, supplier contact). Only known keys, only
 * short strings/ints/lists, so a stored answer can never inject markup or grow without limit. Pure function.
 * @param array<mixed> $in
 * @return array<string,mixed>
 */
function license_online_clean_info(array $in): array
{
    $s = static fn ($v, int $max = 200): string => is_scalar($v) ? mb_substr(trim((string)$v), 0, $max) : '';
    $grp = static function ($v, array $keys) use ($s): array {
        $o = [];
        foreach (to_str_list($keys) as $k) {
            $o[$k] = is_array($v) ? $s($v[$k] ?? '') : '';
        } return $o;
    };
    return [
        'licence' => $s($in['licence'] ?? '', 40),
        'customer' => $grp($in['customer'] ?? null, ['company', 'contact', 'email', 'phone', 'city', 'country', 'vat_number', 'status']) + ['number' => to_int(is_array($in['customer'] ?? null) ? ($in['customer']['number'] ?? 0) : 0)],
        'plan' => $s($in['plan'] ?? '', 80),
        'modules' => is_array($in['modules'] ?? null) ? array_slice(array_values(array_map(static fn ($m) => $s($m, 80), array_filter($in['modules'], 'is_scalar'))), 0, 10) : [],
        'users' => max(0, to_int($in['users'] ?? 0)), 'issued' => $s($in['issued'] ?? '', 10), 'until' => $s($in['until'] ?? '', 10),
        'billing' => $s($in['billing'] ?? '', 20), 'environment' => $s($in['environment'] ?? '', 20), 'hosting' => $s($in['hosting'] ?? '', 40),
        'supplier' => $grp($in['supplier'] ?? null, ['name', 'email', 'phone', 'website']),
        // 2.7.1: whether the licence includes updates (fnAdmin 1.5.4+); null = not reported by the licence server
        'updates' => is_bool($in['updates'] ?? null) ? $in['updates'] : null,
    ];
}

/**
 * last display information from fnAdmin (empty array until the first answer with it).
 * @return array<mixed>
 */
function license_online_info(): array
{
    $j = json_decode(setting('license_online_info', ''), true);
    return is_array($j) ? license_online_clean_info($j) : [];
}

/**
 * Apply the online state to a computed licence state. Pure function.
 * @param array<string,mixed> $state from license_compute_state()
 * @param array{status:string,lic:string,ok_at:int} $online last verified answer
 * @return array<string,mixed>
 */
function license_apply_online(array $state, array $online, int $now): array
{
    $state['online'] = ['status' => $online['status'], 'ok_at' => $online['ok_at'], 'offline_days' => 0, 'warn' => false];
    if (empty($state['licensed']) || !is_array($state['data'] ?? null)) {
        return $state;
    }
    $reason = '';
    if ($online['lic'] === to_str($state['data']['lic']) && in_array($online['status'], FN_LICENSE_BLOCK_STATUSES, true)) {
        $reason = $online['status'];
    }
    $days = $online['ok_at'] > 0 ? intdiv(max(0, $now - $online['ok_at']), 86400) : 0;
    $state['online']['offline_days'] = $days;
    if ($reason === '' && $online['ok_at'] > 0 && $now - $online['ok_at'] > FN_LICENSE_ONLINE_BLOCK_DAYS * 86400) {
        $reason = 'offline';
    } elseif ($reason === '' && $online['ok_at'] > 0 && $now - $online['ok_at'] > FN_LICENSE_ONLINE_WARN_DAYS * 86400) {
        $state['online']['warn'] = true;
    }
    if ($reason !== '') {
        $state['status'] = 'blocked';
        $state['writable'] = false;
        $state['block_reason'] = $reason;
    }
    return $state;
}

/**
 * Last verified answer as stored in settings (the "no contact yet" clock starts at the first call).
 * @return array{status:string,lic:string,ok_at:int}
 */
function license_online_stored(): array
{
    $okAt = (int)setting('license_online_ok_at', '0');
    if ($okAt <= 0) {
        db()->prepare('INSERT IGNORE INTO settings(setting_key,setting_value) VALUES(?,?)')->execute(['license_online_ok_at', (string)time()]);
        $st = db()->prepare('SELECT setting_value FROM settings WHERE setting_key=?');
        $st->execute(['license_online_ok_at']);
        $okAt = (int)$st->fetchColumn();
        settings_cache_put('license_online_ok_at', (string)$okAt);
    }
    return ['status' => setting('license_online_status', ''), 'lic' => setting('license_online_lic', ''), 'ok_at' => $okAt];
}

/**
 * POST JSON with short timeouts; returns [http code, body] or [0, error].
 * @return array<mixed>
 */
function license_online_post(string $url, string $json): array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 3,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'], CURLOPT_USERAGENT => 'fnControl/' . product_version(), CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        return $body === false ? [0, $err] : [$code, (string)$body];
    }
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\nAccept: application/json\r\n", 'content' => $json, 'timeout' => 3, 'ignore_errors' => true, 'follow_location' => 0]]);
    $http_response_header = [];
    $body = @file_get_contents($url, false, $ctx);
    // PHP 8.4+ has http_get_last_response_headers(); before that PHP fills $http_response_header (left empty here when no
    // connection was made)
    $headers = to_str_list(function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : $http_response_header);
    $code = 0;
    foreach ($headers as $hl) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $hl, $m)) {
            $code = (int)$m[1];
        }
    }
    return $body === false ? [0, 'no connection'] : [$code, $body];
}

/**
 * Ask fnAdmin now (when due). $force: ignore the page TTL (cron, "Check now"). Returns a short result for the UI/cron:
 * 'skipped' | 'no-licence' | 'ok:<status>' | 'updated:<lic>' | 'error:<reason>'.
 */
function license_online_check(bool $force = false, ?string $url = null): string
{
    try {
        $text = setting('license_text', '');
        if ($text === '') {
            return 'no-licence';
        }
        $code = license_install_code();
        $r = license_verify_text($text, product_license_public_keys(), $code, null);
        if (!$r['ok']) {
            return 'error:' . $r['error'];
        }
        $lic = to_str($r['data']['lic']);
        $now = time();
        // one check at a time, and not more often than the TTL (atomic claim on license_online_tried_at)
        db()->prepare('INSERT IGNORE INTO settings(setting_key,setting_value) VALUES(?,?)')->execute(['license_online_tried_at', '0']);
        $lastOk = (int)setting('license_online_ok_at', '0');
        $tried = (int)(pdo_query(db(), "SELECT setting_value FROM settings WHERE setting_key='license_online_tried_at'")->fetchColumn() ?: 0);
        $wait = $force ? 10 : ($lastOk >= $tried ? FN_LICENSE_ONLINE_TTL : FN_LICENSE_ONLINE_RETRY);
        $claim = db()->prepare("UPDATE settings SET setting_value=? WHERE setting_key='license_online_tried_at' AND CAST(setting_value AS UNSIGNED) <= ?");
        $claim->execute([(string)$now, (string)($now - $wait)]);
        if ($claim->rowCount() !== 1) {
            return 'skipped';
        }
        settings_cache_put('license_online_tried_at', (string)$now);

        $install = license_install_hash($code);
        $nonce = bin2hex(random_bytes(16));
        $users = null;
        try {
            $users = license_active_users(db());
        } catch (Throwable $e) {
        }
        $req = json_encode(['lic' => $lic, 'install' => $install, 'nonce' => $nonce, 'host' => (string)(license_current_host() ?? ''), 'version' => product_version(), 'users' => $users, 'errors' => error_report_summary()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        [$http, $body] = license_online_post($url ?? license_online_url(), (string)$req);
        if ($http !== 200) {
            save_setting('license_online_error', $http === 0 ? 'no connection' : 'HTTP ' . to_str($http));
            license_offline_notify(time());
            return 'error:' . ($http === 0 ? 'connection' : 'http-' . to_str($http));
        }
        $v = license_online_verify(to_str($body), product_license_public_keys(), $lic, $install, $nonce, time());
        if (!$v['ok']) {
            save_setting('license_online_error', 'invalid answer (' . $v['error'] . ')');
            license_offline_notify(time());
            return 'error:' . $v['error'];
        }
        $d = $v['data'];
        save_setting('license_online_ok_at', (string)time());
        save_setting('license_online_error', '');
        // 2.7.0: the update fnAdmin offers for exactly this version (shown on System update); cleared when none is offered
        $offer = $d['update'];
        save_setting('update_offer', is_array($offer) && $offer['requires'] === product_version() ? (string)json_encode($offer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '');
        if (is_array($d['info'])) {
            save_setting('license_online_info', (string)json_encode($d['info'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        // a newer licence replaced ours: install it (it must pass the same checks as one pasted by an admin)
        if ($d['status'] === 'active' && is_string($d['license']) && $d['current'] !== null && $d['current'] !== $lic) {
            $nr = license_verify_text($d['license'], product_license_public_keys(), $code, license_current_host());
            if ($nr['ok'] && $nr['data']['lic'] === $d['current']) {
                save_setting('license_text', trim($d['license']));
                save_setting('license_online_status', 'active');
                save_setting('license_online_lic', to_str($nr['data']['lic']));
                license_reset_cache();
                add_history(null, 'License updated online', $lic, $nr['data']['lic'], null, to_str($nr['data']['customer']) . ' · ' . to_str($nr['data']['plan']) . ' · ' . implode('+', to_str_list($nr['data']['modules'])) . ' · ' . to_str($nr['data']['users']) . ' users · until ' . to_str($nr['data']['until']), 'system');
                return 'updated:' . to_str($nr['data']['lic']);
            }
            save_setting('license_online_error', 'new licence not accepted (' . ($nr['error'] ?: 'number') . ')');
        }
        $before = setting('license_online_status', '') . '|' . setting('license_online_lic', '');
        save_setting('license_online_status', to_str($d['status']));
        save_setting('license_online_lic', $lic);
        if ($before !== to_str($d['status']) . '|' . $lic && $before !== '|') {
            add_history(null, 'License status online', null, $d['status'], null, $lic, 'system');
        }
        license_reset_cache();
        return 'ok:' . to_str($d['status']);
    } catch (Throwable $e) {
        error_log('[fnControl][license-online] ' . $e->getMessage());
        return 'error:exception';
    }
}

/**
 * 2.11.0 (R14): after a failed licence check, e-mails the active administrators once when the last valid answer is
 * 3 days old and once more at 6 days (the installation is blocked after 7). Sent only when e-mail is set up; nothing is
 * sent again for the same threshold in the same offline period (setting license_offline_mail = "<ok_at>:<days>",
 * claimed with an atomic compare-and-set so parallel checks send one e-mail). A failed send releases the claim, so
 * the next check tries again. Returns what happened (for tests and the cron output): sent:<days>, none, no-mail,
 * no-recipients, failed.
 */
function license_offline_notify(int $now): string
{
    try {
        $okAt = (int)setting('license_online_ok_at', '0');
        if ($okAt <= 0 || setting('license_text', '') === '') {
            return 'none';
        }
        $days = intdiv(max(0, $now - $okAt), 86400);
        $due = 0;
        foreach (FN_LICENSE_OFFLINE_MAIL_DAYS as $d) {
            if ($days >= $d) {
                $due = $d;
            }
        }
        if ($due === 0 || $days >= FN_LICENSE_ONLINE_BLOCK_DAYS) {
            return 'none'; // not yet, or already blocked (the block page says it)
        }
        if (!function_exists('mail_configured') || !mail_configured()) {
            return 'no-mail';
        }
        db()->prepare('INSERT IGNORE INTO settings(setting_key,setting_value) VALUES(?,?)')->execute(['license_offline_mail', '']);
        $q = db()->prepare('SELECT setting_value FROM settings WHERE setting_key=?');
        $q->execute(['license_offline_mail']);
        $stored = to_str($q->fetchColumn());
        [$storedOk, $storedDays] = array_map('intval', array_pad(explode(':', $stored, 2), 2, '0'));
        if ($storedOk === $okAt && $storedDays >= $due) {
            return 'none';
        }
        $claim = db()->prepare('UPDATE settings SET setting_value=? WHERE setting_key=? AND setting_value=?');
        $claim->execute([$okAt . ':' . $due, 'license_offline_mail', $stored]);
        if ($claim->rowCount() !== 1) {
            return 'none'; // another process is sending it
        }
        settings_cache_put('license_offline_mail', $okAt . ':' . $due);
        $to = to_str_list(pdo_query(db(), "SELECT email FROM users WHERE role='admin' AND active=1 AND deleted_at IS NULL AND email<>'' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
        $to = array_values(array_filter($to, static fn (string $a): bool => mail_valid_address($a)));
        if ($to === []) {
            return 'no-recipients';
        }
        $blockAt = gmdate('Y-m-d H:i', $okAt + FN_LICENSE_ONLINE_BLOCK_DAYS * 86400) . ' UTC';
        $host = to_str(license_current_host() ?? '');
        try {
            mail_send([
                'to' => array_slice($to, 0, 10),
                'subject' => 'fnCtrl: licence server not reached for ' . $days . ' days' . ($host !== '' ? ' (' . $host . ')' : ''),
                'text' => "fnCtrl" . ($host !== '' ? ' at ' . $host : '') . ' has not received a valid answer from the licence server for ' . $days . " days.\n\n"
                    . 'Last valid answer: ' . gmdate('Y-m-d H:i', $okAt) . " UTC\n"
                    . 'Last error: ' . (setting('license_online_error', '') !== '' ? setting('license_online_error', '') : 'unknown') . "\n"
                    . 'Without a valid answer the installation becomes read-only on ' . $blockAt . ".\n\n"
                    . "What to do:\n"
                    . "- Check that this server can open HTTPS connections to the licence server (firewall, DNS, proxy).\n"
                    . "- Check that the licence-check cron job runs (General Settings > System health).\n"
                    . "- If the connection cannot be restored in time, contact your fnCtrl supplier.\n\n"
                    . "This message is sent once after 3 days and once after 6 days without contact.\n",
            ]);
        } catch (Throwable $e) {
            // release the claim so the next check tries again
            db()->prepare('UPDATE settings SET setting_value=? WHERE setting_key=? AND setting_value=?')->execute([$stored, 'license_offline_mail', $okAt . ':' . $due]);
            settings_cache_put('license_offline_mail', $stored);
            error_log('[fnControl][license-online] offline warning e-mail failed: ' . $e->getMessage());
            return 'failed';
        }
        add_history(null, 'Licence offline warning sent', null, (string)$days, null, count($to) . ' administrator(s)', 'system');
        return 'sent:' . $due;
    } catch (Throwable $e) {
        error_log('[fnControl][license-online] offline warning: ' . $e->getMessage());
        return 'failed';
    }
}

/** Page requests: check when due, never more than one request at a time. */
function license_online_maybe_check(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }
    if (setting('license_text', '') === '') {
        license_register_maybe(); // 2.13.0: no licence yet -> register with fnAdmin instead
        return;
    }
    // when the cron job (bin/fncontrol-license-check.php) is running, pages never wait for the
    // licence server; they only read the stored state. Without cron, pages keep checking as before.
    if ((int)setting('license_online_cron_at', '0') > time() - 900) {
        return;
    }
    // RX-08: the settings already read for this request say the last check is younger than the TTL: nothing to do,
    // so the licence signature is not verified on every page. license_online_check() keeps its own atomic claim.
    $tried = (int)setting('license_online_tried_at', '0');
    $lastOk = (int)setting('license_online_ok_at', '0');
    if ($tried > time() - ($lastOk >= $tried ? FN_LICENSE_ONLINE_TTL : FN_LICENSE_ONLINE_RETRY)) {
        return;
    }
    license_online_check(false);
}

/**
 * Full-page block (or JSON) for a blocked installation; admins may still open the licence page.
 * @param array<mixed> $u
 */
function license_block_gate(?array $u): void
{
    $s = license_state();
    if (($s['status'] ?? '') !== 'blocked') {
        return;
    }
    $p = to_str($_GET['p'] ?? '');
    $admin = ($u['role'] ?? '') === 'admin';
    if ($admin && in_array($p, ['license', 'password', 'keepalive', 'session-status', 'update-database', 'system-update'], true)) {
        return;
    }
    $msg = t('license_blocked_' . to_str($s['block_reason'] ?? 'revoked'));
    if (str_contains(to_str($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') || !empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'license_blocked' => true, 'error' => $msg]);
        exit;
    }
    if ($admin) {
        redirect(app_url('license'));
    }
    http_response_code(403);
    page_header(t('license_blocked_title'));
    echo '<div class="card"><h2>' . h(t('license_blocked_title')) . '</h2><p>' . h($msg) . '</p><p class="muted">' . h(t('license_blocked_contact')) . '</p></div>';
    page_footer();
    exit;
}
