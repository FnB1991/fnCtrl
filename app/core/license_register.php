<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';
/*
 * 2.13.0: installation registration with the supplier's fnAdmin.
 *
 * An installation WITHOUT a licence reports itself to fnAdmin (POST /api/register.php) from its first minute: by the
 * licence-check cron every minute, or by page requests when cron is not running. The supplier sees every new
 * installation and approves it (trial or paid licence) or blocks it:
 *   pending   -> nothing changes here: the local trial keeps running (FN_LICENSE_TRIAL_DAYS), then read-only.
 *   approved  -> the answer carries the signed licence; it passes the same checks as a pasted one and is installed.
 *                From then on the normal online check (license_online.php) takes over and registration stops.
 *   blocked   -> the installation is blocked (only the Licence page for administrators), like a revoked licence.
 * No contact (no internet, fnAdmin down) changes nothing: the local trial runs as before and registration retries.
 *
 * Identity: the installation code (never changes) plus an Ed25519 key pair made once for this installation and kept in
 * the settings table (install_key). Every request is signed with it, so fnAdmin can tell this installation from someone
 * who only copied the code from the Licence page; a full copy of the database to another server shows up there as the
 * same installation answering from two places.
 *
 * Sent (and nothing else): installation code, public key, domain (canonical base URL), fnCtrl/PHP/database versions,
 * number of active users, company name (sender name) and the first administrator's e-mail address. Never shipments,
 * customers, addresses or user names. The answer is signed with the licence key (L1) over
 * "fncontrol-status-v1\n" + payload and must echo our nonce and installation hash; anything else counts as no contact.
 */

const FN_REGISTER_TTL = 60;          // seconds between page-triggered registration requests
const FN_REGISTER_STATUSES = ['pending', 'approved', 'blocked'];

/** Where registration requests go (fixed, like the check URL). */
function license_register_url(): string
{
    if (defined('FNCONTROL_TEST_BOOTSTRAP') && is_string(getenv('FN_TEST_REGISTER_URL')) && getenv('FN_TEST_REGISTER_URL') !== '') {
        return (string)getenv('FN_TEST_REGISTER_URL');
    }
    return product_license_register_url();
}

/**
 * This installation's own signing key (created once, kept in settings). Returns the 64-byte secret key.
 */
function license_install_secret_key(): string
{
    $have = base64_decode(setting('install_key', ''), true);
    if ($have !== false && strlen($have) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
        return $have;
    }
    $new = base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));
    db()->prepare('INSERT IGNORE INTO settings(setting_key,setting_value) VALUES(?,?)')->execute(['install_key', $new]);
    $st = db()->prepare('SELECT setting_value FROM settings WHERE setting_key=?');
    $st->execute(['install_key']);
    $stored = base64_decode(to_str($st->fetchColumn()), true);
    if ($stored === false || strlen($stored) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
        throw new FnInternalError('installation key unavailable');
    }
    settings_cache_put('install_key', base64_encode($stored));
    return $stored;
}

/**
 * Signed registration request. Pure function.
 * @param array<string,mixed> $fields install_code, nonce, at, host, version, php, db, users, company, email
 */
function license_register_request(array $fields, string $secretKey): string
{
    if ($secretKey === '' || strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
        throw new InvalidArgumentException('installation key has the wrong length');
    }
    $payload = ['v' => 1, 'install_code' => to_str($fields['install_code'] ?? ''), 'pub' => base64_encode(sodium_crypto_sign_publickey_from_secretkey($secretKey)),
        'nonce' => to_str($fields['nonce'] ?? ''), 'at' => to_int($fields['at'] ?? 0), 'host' => to_str($fields['host'] ?? ''), 'version' => to_str($fields['version'] ?? ''),
        'php' => to_str($fields['php'] ?? ''), 'db' => to_str($fields['db'] ?? ''), 'users' => is_int($fields['users'] ?? null) ? $fields['users'] : null,
        'company' => mb_substr(to_str($fields['company'] ?? ''), 0, 190), 'email' => mb_substr(to_str($fields['email'] ?? ''), 0, 190)];
    $raw = (string)json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return (string)json_encode(['format' => 'fncontrol-register', 'v' => 1, 'payload' => base64_encode($raw),
        'sig' => base64_encode(sodium_crypto_sign_detached("fncontrol-register-v1\n" . $raw, $secretKey))], JSON_UNESCAPED_SLASHES);
}

/**
 * Check a signed registration answer. Pure function.
 * @param array<string,string> $keys
 * @return array{ok:bool,error:string,data:array{status:string,license:?string}}
 */
function license_register_verify(string $body, array $keys, string $installHash, string $nonce, int $now): array
{
    $fail = static fn (string $e): array => ['ok' => false, 'error' => $e, 'data' => ['status' => '', 'license' => null]];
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
    if (!is_array($p) || ($p['v'] ?? null) !== 1 || ($p['kind'] ?? null) !== 'register') {
        return $fail('format');
    }
    if (!is_string($p['install'] ?? null) || !hash_equals($installHash, $p['install']) || !is_string($p['nonce'] ?? null) || !hash_equals($nonce, $p['nonce'])) {
        return $fail('mismatch');
    }
    if (!is_int($p['at'] ?? null) || abs($now - $p['at']) > FN_LICENSE_ONLINE_SKEW) {
        return $fail('time');
    }
    if (!in_array($p['status'] ?? null, FN_REGISTER_STATUSES, true)) {
        return $fail('format');
    }
    $lic = $p['license'] ?? null;
    if ($lic !== null && (!is_string($lic) || strlen($lic) > 20000)) {
        return $fail('format');
    }
    return ['ok' => true, 'error' => '', 'data' => ['status' => to_str($p['status']), 'license' => $p['status'] === 'approved' ? $lic : null]];
}

/**
 * Registration state on top of a computed licence state. Pure function: only an installation without a licence can be
 * blocked by its registration (a licensed one follows the online check of its licence).
 * @param array<string,mixed> $state
 * @return array<string,mixed>
 */
function license_apply_register(array $state, string $registerStatus): array
{
    $state['registration'] = in_array($registerStatus, FN_REGISTER_STATUSES, true) ? $registerStatus : '';
    if (empty($state['licensed']) && $registerStatus === 'blocked') {
        $state['status'] = 'blocked';
        $state['writable'] = false;
        $state['block_reason'] = 'registration';
    }
    return $state;
}

/**
 * What the request reports besides the identity. Each value is best effort: a failure leaves it empty.
 * @return array<string,mixed>
 */
function license_register_fields(): array
{
    $dbv = '';
    $users = null;
    $email = '';
    try {
        $dbv = mb_substr(to_str(pdo_query(db(), 'SELECT VERSION()')->fetchColumn()), 0, 80);
    } catch (Throwable $e) {
    }
    try {
        $users = license_active_users(db());
    } catch (Throwable $e) {
    }
    try {
        $email = to_str(pdo_query(db(), "SELECT email FROM users WHERE role='admin' AND active=1 AND deleted_at IS NULL AND email<>'' ORDER BY id LIMIT 1")->fetchColumn());
    } catch (Throwable $e) {
    }
    return ['host' => to_str(license_resolve_host(to_str(config_value('app', 'base_url') ?? ''), null) ?? ''), 'version' => product_version(),
        'php' => PHP_VERSION, 'db' => $dbv, 'users' => $users, 'company' => trim(setting('sender_name', '')), 'email' => $email];
}

/**
 * Register now (when due). $force: ignore the page TTL (cron, "Check now"). Returns a short result:
 * licensed | pending | blocked | activated:<licence> | skipped | error:<reason>
 */
function license_register_check(bool $force = false, ?string $url = null): string
{
    try {
        if (setting('license_text', '') !== '') {
            return 'licensed';
        }
        if (!license_register_enabled()) {
            return 'disabled';
        }
        if (!function_exists('sodium_crypto_sign_detached')) {
            return 'error:sodium';
        }
        $now = time();
        db()->prepare('INSERT IGNORE INTO settings(setting_key,setting_value) VALUES(?,?)')->execute(['license_register_tried_at', '0']);
        $claim = db()->prepare("UPDATE settings SET setting_value=? WHERE setting_key='license_register_tried_at' AND CAST(setting_value AS UNSIGNED) <= ?");
        $claim->execute([(string)$now, (string)($now - ($force ? 10 : FN_REGISTER_TTL))]);
        if ($claim->rowCount() !== 1) {
            return 'skipped';
        }
        settings_cache_put('license_register_tried_at', (string)$now);
        $code = license_install_code();
        $hash = license_install_hash($code);
        $nonce = bin2hex(random_bytes(16));
        $req = license_register_request(['install_code' => $code, 'nonce' => $nonce, 'at' => $now] + license_register_fields(), license_install_secret_key());
        [$http, $body] = license_online_post($url ?? license_register_url(), $req);
        if ($http !== 200) {
            save_setting('license_register_error', $http === 0 ? 'no connection' : 'HTTP ' . to_str($http));
            return 'error:' . ($http === 0 ? 'connection' : 'http-' . to_str($http));
        }
        $v = license_register_verify(to_str($body), product_license_public_keys(), $hash, $nonce, time());
        if (!$v['ok']) {
            save_setting('license_register_error', 'invalid answer (' . $v['error'] . ')');
            return 'error:' . $v['error'];
        }
        $status = $v['data']['status'];
        $before = setting('license_register_status', '');
        save_setting('license_register_ok_at', (string)time());
        save_setting('license_register_error', '');
        if ($status === 'approved' && is_string($v['data']['license'])) {
            $r = license_verify_text($v['data']['license'], product_license_public_keys(), $code, license_resolve_host(to_str(config_value('app', 'base_url') ?? ''), null));
            if (!$r['ok']) {
                save_setting('license_register_status', 'pending');
                save_setting('license_register_error', 'licence not accepted (' . $r['error'] . ')');
                license_reset_cache();
                return 'error:' . $r['error'];
            }
            save_setting('license_text', trim($v['data']['license']));
            save_setting('license_online_status', '');
            save_setting('license_online_lic', '');
            save_setting('license_register_status', 'approved');
            license_reset_cache();
            add_history(null, 'License activated online', null, $r['data']['lic'], null, to_str($r['data']['customer']) . ' · ' . to_str($r['data']['plan']) . ' · ' . implode('+', to_str_list($r['data']['modules'])) . ' · ' . to_str($r['data']['users']) . ' users · until ' . to_str($r['data']['until']), 'system');
            return 'activated:' . to_str($r['data']['lic']);
        }
        save_setting('license_register_status', $status === 'approved' ? 'pending' : $status);
        if ($before !== $status && ($status === 'blocked' || $before === 'blocked')) {
            add_history(null, 'Installation registration', $before !== '' ? $before : null, $status, null, '', 'system');
        }
        license_reset_cache();
        return $status === 'approved' ? 'pending' : $status;
    } catch (Throwable $e) {
        error_log('[fnControl][license-register] ' . $e->getMessage());
        return 'error:exception';
    }
}

/**
 * 2.13.1 (LIC-06): config.php 'license' => ['register' => false] switches the registration off, for staging, demo and
 * offline installations. Nothing is sent; the installation stays unlicensed (trial, then read-only) until a licence is
 * pasted on the Licence page. Anything other than the boolean false keeps it on.
 */
function license_register_enabled(): bool
{
    return config_value('license', 'register') !== false;
}

/** Page requests: register when due (only without a licence, and only when the cron job is not doing it). */
function license_register_maybe(): void
{
    if (PHP_SAPI === 'cli' || setting('license_text', '') !== '' || !license_register_enabled()) {
        return;
    }
    if ((int)setting('license_online_cron_at', '0') > time() - 900) {
        return;
    }
    if ((int)setting('license_register_tried_at', '0') > time() - FN_REGISTER_TTL) {
        return;
    }
    license_register_check(false);
}
