<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';
require_once __DIR__ . '/locks.php';
require_once __DIR__ . '/errors.php';
require_once __DIR__ . '/timezone.php';
/*
 * licence (plans, modules, users, validity).
 *
 * A licence is a small JSON file signed with the author's Ed25519 key (fnAdmin). The public keys are fixed in
 * app/core/product.php; nobody without the private key can create or change a licence (one changed letter = invalid).
 * A licence is bound to this installation (hash of its installation code) and to its domain(s).
 *
 *   no licence      -> 3-day trial with everything, 3 users, then read-only. 2.13.0: the installation registers itself
 *                      with the supplier's fnAdmin (license_register.php), which can deliver a licence or block it.
 *   valid licence   -> plan + modules + users; warning 30 days before the end, 14 days of grace, then read-only
 *   read-only       -> view, search, reprint and export stay available; nothing new, no edits, no scanning.
 *                      Nothing is ever deleted.
 */
require_once __DIR__ . '/product.php';

require_once __DIR__ . '/license_online.php'; // v1.5.0
require_once __DIR__ . '/license_register.php'; // 2.13.0

const FN_LICENSE_TRIAL_DAYS = 3;
const FN_LICENSE_TRIAL_USERS = 3;
const FN_LICENSE_WARN_DAYS = 30;
const FN_LICENSE_GRACE_DAYS = 14;
const FN_LICENSE_PLANS = ['cmr', 'cmr_labels'];
// 2.9.0: 'pod' (proof of delivery) and 'api' (integration API, webhooks, Incoming orders). A licence naming a module this
// version does not know is refused, so a licence with pod/api must only be issued once the installation runs 2.9.0.
const FN_LICENSE_MODULES = ['dock', 'verification', 'analytics', 'pod', 'api'];
/**
 * Permissions that create or change data: refused while read-only. Reprinting (shipments.print) stays allowed.
 * 2.13.1 (owner decision, 2026-12-16): recording a proof of delivery (shipments.pod, and the receiver's page) also
 * stays allowed on purpose, so deliveries already on the road can be closed. pod_record() accepts only a loaded
 * shipment without a POD, and nothing can be loaded while read-only, so this cannot start new work.
 * 2.13.1: shipments.templates added. It depends on shipments.create, but can() lets an admin skip dependencies, so an
 * admin could still save and edit templates while read-only.
 */
const FN_LICENSE_WRITE_PERMS = ['shipments.create', 'shipments.templates', 'shipments.assign_responsible', 'shipments.correct', 'shipments.cancel', 'loading.confirm', 'loading.assign_responsible', 'loading.manual_entry', 'customers.edit', 'customers.review', 'customers.merge', 'carriers.edit'];
/** Never a valid licence domain (characters a domain cannot have): returned when the request's host is not the canonical one. */
const FN_LICENSE_HOST_MISMATCH = '!host-mismatch';
const FN_LICENSE_DOMAIN_RE = '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/';

/** Text that is signed: a fixed prefix keeps a licence signature from ever being valid for anything else. */
function license_signed_message(string $payloadRaw): string
{
    return "fncontrol-license-v1\n" . $payloadRaw;
}

/** Installation code shown on the Licence page, e.g. FNC-7K2P-9XQM-4TDA-H3WN. Created once, never changes. */
function license_install_code(): string
{
    $code = setting('install_id', '');
    if (preg_match('/^FNC(-[0-9A-HJKMNP-TV-Z]{4}){4}$/', $code)) {
        return $code;
    }
    $alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ'; // Crockford base32: no I, L, O, U
    $bytes = random_bytes(10);
    $bits = '';
    foreach (str_split($bytes) as $c) {
        $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    }
    $chars = '';
    foreach (str_split($bits, 5) as $chunk) {
        $chars .= alphabet_char($alphabet, bits_to_int($chunk));
    }
    $new = 'FNC-' . implode('-', str_split($chars, 4));
    db()->prepare('INSERT IGNORE INTO settings(setting_key,setting_value) VALUES(?,?)')->execute(['install_id', $new]);
    $st = db()->prepare('SELECT setting_value FROM settings WHERE setting_key=?');
    $st->execute(['install_id']);
    $stored = (string)$st->fetchColumn();
    if (!preg_match('/^FNC(-[0-9A-HJKMNP-TV-Z]{4}){4}$/', $stored)) {
        throw new FnInternalError('installation code unavailable');
    }
    settings_cache_put('install_id', $stored);
    return $stored;
}
function license_install_hash(string $code): string
{
    return hash('sha256', 'fncontrol-install-v1:' . strtoupper(trim($code)));
}

/** Lower-case host without port or trailing dot. */
function license_normalize_host(string $h): string
{
    $h = strtolower(trim($h));
    $h = (string)preg_replace('/:\d+$/', '', $h);
    return rtrim($h, '.');
}

/**
 * Domain this installation runs on, from a trusted source: the canonical base URL in config.php (written by the
 * installer). The request's Host header is NOT trusted on its own: a web request whose Host differs from it, or any web
 * request while no base URL is configured, is treated as "another domain" (a value that is in no licence). Installations
 * made before the installer existed must set the base URL before a licence can be installed; the Licence page says so.
 * null = cannot tell (CLI without a base URL).
 */
function license_current_host(): ?string
{
    // CLI: no request, null. Web: the Host header, '' when the request has none (never mistaken for CLI).
    $request = PHP_SAPI === 'cli' ? null : to_str($_SERVER['HTTP_HOST'] ?? '');
    return license_resolve_host(to_str(config_value('app', 'base_url') ?? ''), $request);
}
/**
 * Pure part of license_current_host(). $requestHost null = CLI (no request): the canonical host, or null when none is
 * configured. A web request must carry a Host equal to the canonical one; an empty or different Host, or no canonical
 * base URL at all, gives FN_LICENSE_HOST_MISMATCH, which can never be a licence domain.
 */
function license_resolve_host(string $baseUrl, ?string $requestHost): ?string
{
    $canonical = license_normalize_host((string)parse_url($baseUrl, PHP_URL_HOST));
    if ($requestHost === null) {
        return $canonical !== '' ? $canonical : null;
    }
    $request = license_normalize_host($requestHost);
    if ($request === '' || !preg_match(FN_LICENSE_DOMAIN_RE, $request)) {
        return FN_LICENSE_HOST_MISMATCH;
    }
    // without a canonical base URL the Host header proves nothing: no licensed domain on the web (the trial still works)
    if ($canonical === '') {
        return FN_LICENSE_HOST_MISMATCH;
    }
    return $request === $canonical ? $canonical : FN_LICENSE_HOST_MISMATCH;
}
function license_base_url_configured(): bool
{
    return license_normalize_host(to_str(parse_url(to_str(config_value('app', 'base_url') ?? ''), PHP_URL_HOST))) !== '';
}

/**
 * Check a licence text against the given public keys. Pure function (no database), used by the page and the tests.
 * @param array<string,string> $keys key id => base64 Ed25519 public key
 * @return array{ok:bool,error:string,data:array<string,mixed>}
 */
function license_verify_text(string $text, array $keys, string $installCode, ?string $host): array
{
    $fail = static fn (string $e): array => ['ok' => false, 'error' => $e, 'data' => []];
    if (!function_exists('sodium_crypto_sign_verify_detached')) {
        return $fail('license_err_sodium');
    }
    $env = json_decode(trim($text), true);
    if (!is_array($env) || ($env['format'] ?? '') !== 'fncontrol-license' || ($env['v'] ?? null) !== 1) {
        return $fail('license_err_format');
    }
    $kid = to_str($env['kid'] ?? '');
    $payloadB64 = to_str($env['payload'] ?? '');
    $sigB64 = to_str($env['sig'] ?? '');
    if (!isset($keys[$kid])) {
        return $fail('license_err_key');
    }
    $pub = base64_decode($keys[$kid], true);
    $payloadRaw = base64_decode($payloadB64, true);
    $sig = base64_decode($sigB64, true);
    if ($pub === false || strlen($pub) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || $payloadRaw === false || $sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
        return $fail('license_err_format');
    }
    if (!sodium_crypto_sign_verify_detached($sig, license_signed_message($payloadRaw), $pub)) {
        return $fail('license_err_signature');
    }
    $p = json_decode($payloadRaw, true);
    if (!is_array($p)) {
        return $fail('license_err_format');
    }
    $date = static fn ($v): bool => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4));
    $modules = $p['modules'] ?? null;
    $domains = $p['domains'] ?? null;
    if (!is_string($p['lic'] ?? null) || $p['lic'] === '' || !is_string($p['customer'] ?? null) || !in_array($p['plan'] ?? null, FN_LICENSE_PLANS, true)
        || !is_array($modules) || array_diff(to_str_list($modules), FN_LICENSE_MODULES) !== [] || !is_int($p['users'] ?? null) || $p['users'] < 1 || $p['users'] > 100000
        || !$date($p['issued'] ?? null) || !$date($p['until'] ?? null) || !is_array($domains) || $domains === [] || !is_string($p['install'] ?? null)) {
        return $fail('license_err_format');
    }
    if (in_array('dock', $modules, true) && $p['plan'] !== 'cmr_labels') {
        return $fail('license_err_format');
    }
    if (!hash_equals((string)$p['install'], license_install_hash($installCode))) {
        return $fail('license_err_install');
    }
    $domains = array_values(array_map(static fn ($d): string => strtolower(trim(to_str($d))), $domains));
    foreach ($domains as $d) {
        if (!preg_match(FN_LICENSE_DOMAIN_RE, $d)) {
            return $fail('license_err_format');
        }
    }
    if ($host !== null && !in_array($host, $domains, true)) {
        return $fail('license_err_domain');
    }
    return ['ok' => true, 'error' => '', 'data' => ['lic' => $p['lic'], 'customer' => $p['customer'], 'plan' => $p['plan'], 'modules' => array_values($modules),
        'users' => $p['users'], 'issued' => $p['issued'], 'until' => $p['until'], 'domains' => $domains]];
}

/**
 * Licence state from a verified licence (or none), the trial start and today's local date. Pure function.
 * @param array<string,mixed>|null $lic
 * @return array<string,mixed>
 */
function license_compute_state(?array $lic, int $trialStart, int $now, string $today): array
{
    $all = ['cmr' => true, 'labels' => true, 'dock' => true, 'verification' => true, 'analytics' => true, 'pod' => true, 'api' => true];
    if ($lic === null) {
        $end = $trialStart + FN_LICENSE_TRIAL_DAYS * 86400;
        $left = (int)ceil(($end - $now) / 86400);
        return ['status' => $now < $end ? 'trial' : 'readonly', 'licensed' => false, 'writable' => $now < $end, 'features' => $all,
            'max_users' => FN_LICENSE_TRIAL_USERS, 'days_left' => max(0, $left), 'until' => gmdate('Y-m-d', $end), 'data' => null];
    }
    $features = ['cmr' => true, 'labels' => $lic['plan'] === 'cmr_labels', 'dock' => in_array('dock', to_arr($lic['modules']), true), 'verification' => in_array('verification', to_arr($lic['modules']), true), 'analytics' => in_array('analytics', to_arr($lic['modules']), true), 'pod' => in_array('pod', to_arr($lic['modules']), true), 'api' => in_array('api', to_arr($lic['modules']), true)];
    $days = (int)floor((strtotime(to_str($lic['until']) . ' 00:00:00 UTC') - strtotime($today . ' 00:00:00 UTC')) / 86400);
    // 2.13.1: a short licence (for example the 14-day evaluation licence issued on approval) is not "expiring" from its
    // first day: the warning window is at most a quarter of the licence term, at least 3 days, at most 30 days
    $termDays = isset($lic['issued']) ? (int)floor((strtotime(to_str($lic['until']) . ' 00:00:00 UTC') - strtotime(to_str($lic['issued']) . ' 00:00:00 UTC')) / 86400) : 0;
    $warnDays = $termDays > 0 ? max(3, min(FN_LICENSE_WARN_DAYS, intdiv($termDays, 4))) : FN_LICENSE_WARN_DAYS;
    $status = $days > $warnDays ? 'licensed' : ($days >= 0 ? 'expiring' : ($days >= -FN_LICENSE_GRACE_DAYS ? 'grace' : 'readonly'));
    return ['status' => $status, 'licensed' => true, 'writable' => $status !== 'readonly', 'features' => $features,
        'max_users' => to_int($lic['users']), 'days_left' => $days, 'until' => $lic['until'], 'data' => $lic];
}

/**
 * Current state of this installation (cached per request).
 * @return array<mixed>
 */
function license_state(): array
{
    if (isset($GLOBALS['_license_state'])) {
        return to_arr($GLOBALS['_license_state']);
    }
    try {
        $code = license_install_code();
        $lic = null;
        $error = '';
        $text = setting('license_text', '');
        if ($text !== '') {
            $r = license_verify_text($text, product_license_public_keys(), $code, license_current_host());
            if ($r['ok']) {
                $lic = $r['data'];
            } else {
                $error = $r['error'];
            }
        }
        $start = (int)setting('license_trial_started', '0');
        if ($start <= 0) {
            db()->prepare('INSERT IGNORE INTO settings(setting_key,setting_value) VALUES(?,?)')->execute(['license_trial_started', (string)time()]);
            $st = db()->prepare('SELECT setting_value FROM settings WHERE setting_key=?');
            $st->execute(['license_trial_started']);
            $start = (int)$st->fetchColumn();
            settings_cache_put('license_trial_started', (string)$start);
            if ($start <= 0) {
                throw new FnInternalError('trial start unavailable');
            }
        }
        $today = (new DateTimeImmutable('now', app_timezone()))->format('Y-m-d');
        $state = license_compute_state($lic, $start, time(), $today) + ['install_code' => $code, 'error' => $error];
        if ($lic !== null) {
            $state = license_apply_online($state, license_online_stored(), time());
        } else {
            $state = license_apply_register($state, setting('license_register_status', ''));
        } // v1.5.0 / 2.13.0
    } catch (Throwable $e) {
        // A-09 (owner decision: block immediately on licence-check failure). Only one failure here is
        // legitimate and harmless: the settings table itself does not exist yet because the installer
        // or an update-database screen is running before migrations have applied (SQLSTATE 42S02 /
        // driver code 1146) — that case keeps the old permissive "do not get in the way" state, or the
        // installer and the update screens could never run at all. Any other failure (DB connection
        // lost, a deadlock, a corrupt trial-start value, ...) is NOT a "not configured yet" situation;
        // it is a real licence-check failure, so it must fail CLOSED like every other licence problem,
        // never silently grant unlimited, unlicensed access.
        $sqlstate = ($e instanceof PDOException && is_array($e->errorInfo)) ? ($e->errorInfo[0] ?? null) : null;
        $driverCode = ($e instanceof PDOException && is_array($e->errorInfo)) ? ($e->errorInfo[1] ?? null) : null;
        $notConfiguredYet = $sqlstate === '42S02' || $driverCode === 1146;
        if ($notConfiguredYet) {
            $state = ['status' => 'unknown', 'licensed' => false, 'writable' => true, 'features' => ['cmr' => true, 'labels' => true, 'dock' => true, 'verification' => true, 'analytics' => true, 'pod' => true, 'api' => true],
                'max_users' => PHP_INT_MAX, 'days_left' => 0, 'until' => '', 'data' => null, 'install_code' => '', 'error' => ''];
        } else {
            error_log('[fnControl][license] state check failed, blocking immediately: ' . get_class($e) . ': ' . $e->getMessage());
            $state = ['status' => 'readonly', 'licensed' => false, 'writable' => false, 'features' => ['cmr' => false, 'labels' => false, 'dock' => false, 'verification' => false, 'analytics' => false, 'pod' => false, 'api' => false],
                'max_users' => 0, 'days_left' => 0, 'until' => '', 'data' => null, 'install_code' => '', 'error' => 'license_err_check_failed'];
        }
    }
    return $GLOBALS['_license_state'] = $state;
}
function license_reset_cache(): void
{
    unset($GLOBALS['_license_state']);
}
// Guarded (unlike most functions in this file) so a test harness that has no real database can define
// its own license_feature()/license_writable() before requiring a file that pulls this one in, and
// exercise that file's logic without going through the real DB-backed license_state() at all.
// Production never pre-declares these, so the real implementations always load there.
if (!function_exists('license_feature')) {
    function license_feature(string $feature): bool
    {
        return (bool)(to_arr(license_state()['features'])[$feature] ?? false);
    }
}
if (!function_exists('license_writable')) {
    function license_writable(): bool
    {
        return (bool)license_state()['writable'];
    }
}

/** Called by can(): the licence can only take permissions away, never add them. */
function license_perm_allowed(string $perm): bool
{
    $s = license_state();
    if (!$s['writable'] && in_array($perm, FN_LICENSE_WRITE_PERMS, true)) {
        return false;
    }
    if (str_starts_with($perm, 'loading.') && empty(to_arr($s['features'] ?? null)['dock'])) {
        return false;
    }
    // FNCTRL Analytics is its own licensed module, same mechanism as 'dock' above -- this runs
    // before any role/user permission is consulted (see can()), so no permission override, admin included,
    // can bypass the absence of the licence.
    if (str_starts_with($perm, 'reports.') && empty(to_arr($s['features'] ?? null)['analytics'])) {
        return false;
    }
    return true;
}

/**
 * 2.13.1: why the licence takes $perm away, as a message for the person who was refused, or null when the licence
 * allows it (the refusal then comes from the role or user permissions). Checks the permission and the permissions it
 * depends on, so "Save as template" (needs shipments.create) also explains the read-only mode.
 */
function license_denial_message(string $perm): ?string
{
    $seen = [];
    $queue = [$perm];
    while ($queue !== []) {
        $p = (string)array_shift($queue);
        if (isset($seen[$p])) {
            continue;
        }
        $seen[$p] = true;
        if (!license_perm_allowed($p)) {
            if (!license_writable() && in_array($p, FN_LICENSE_WRITE_PERMS, true)) {
                return t('license_readonly_denied');
            }
            $module = str_starts_with($p, 'reports.') ? 'analytics' : 'dock';
            return t('license_module_missing', ['module' => t('license_module_' . $module)]);
        }
        if (function_exists('permission_dependencies')) {
            foreach (permission_dependencies($p) as $dep) {
                $queue[] = $dep;
            }
        }
    }
    return null;
}

/** Active users (admins included) against the licence limit. */
function license_active_users(PDO $pdo): int
{
    return (int)pdo_query($pdo, 'SELECT COUNT(*) FROM users WHERE active=1 AND deleted_at IS NULL')->fetchColumn();
}
function license_assert_user_slot(PDO $pdo): void
{
    $s = license_state();
    if (!$s['writable']) {
        throw new RuntimeException(t('license_readonly_action'));
    }
    if (license_active_users($pdo) >= to_int($s['max_users'])) {
        throw new RuntimeException(t('license_user_limit', ['max' => to_str($s['max_users'])]));
    }
}

/**
 * Licence seats are counted and taken under one named lock (GET_LOCK), so two parallel creations or reactivations
 * cannot both pass the count. Without the lock the operation is refused (never done unprotected).
 */
function license_user_lock(PDO $pdo): void
{
    // DB-01: schema-scoped name (see db_named_lock()); the old unscoped name is also taken during the update grace period
    if (!db_named_lock($pdo, 'fncontrol_user_slot', 10, 'fncontrol_user_slot')) {
        throw new RuntimeException(t('license_busy'));
    }
}
function license_user_unlock(PDO $pdo): void
{
    db_named_unlock($pdo, 'fncontrol_user_slot');
}
/** Run $create while holding the seat lock, only when a seat is free. */
function license_with_user_slot(PDO $pdo, callable $create): void
{
    license_user_lock($pdo);
    try {
        license_assert_user_slot($pdo);
        $create();
    } finally {
        license_user_unlock($pdo);
    }
}

/** Save a licence after checking it; returns the error key or '' when installed. */
function license_install(string $text): string
{
    $text = trim($text);
    if ($text === '' || strlen($text) > 20000) {
        return 'license_err_format';
    }
    if (!license_base_url_configured()) {
        return 'license_err_base_url';
    }
    $r = license_verify_text($text, product_license_public_keys(), license_install_code(), license_current_host());
    if (!$r['ok']) {
        return $r['error'];
    }
    save_setting('license_text', $text);
    // a new licence starts with a fresh online answer (a revocation of the old one does not stick to it)
    save_setting('license_online_status', '');
    save_setting('license_online_lic', '');
    license_reset_cache();
    if (function_exists('license_online_check') && PHP_SAPI !== 'cli') {
        license_online_check(true);
    }
    add_history(null, 'License installed', null, $r['data']['lic'], null, to_str($r['data']['customer']) . ' · ' . to_str($r['data']['plan']) . ' · ' . implode('+', to_str_list($r['data']['modules'])) . ' · ' . to_str($r['data']['users']) . ' users · until ' . to_str($r['data']['until']), 'web');
    return '';
}

/**
 * Banner for the top of every page (admins: trial/expiry details; everyone: read-only).
 * @param array<mixed> $u
 */
function license_banner_html(?array $u): string
{
    if ($u === null) {
        return '';
    }
    $s = license_state();
    $admin = ($u['role'] ?? '') === 'admin';
    $link = $admin ? ' <a href="' . h(app_url('license')) . '">' . h(t('license_open_page')) . '</a>' : '';
    if ($admin && !empty(to_arr($s['online'] ?? null)['warn'])) {
        return '<div class="alert warn license-banner" role="status">' . h(t('license_banner_offline', ['days' => to_str(to_arr($s['online'])['offline_days']), 'max' => to_str(FN_LICENSE_ONLINE_BLOCK_DAYS)])) . $link . '</div>';
    }
    return match ($s['status']) {
        'blocked' => '<div class="alert error license-banner" role="alert">' . h(t('license_blocked_' . to_str($s['block_reason'] ?? 'revoked'))) . $link . '</div>',
        'readonly' => '<div class="alert error license-banner" role="alert">' . h(t($s['licensed'] ? 'license_banner_readonly' : 'license_banner_trial_over')) . $link . '</div>',
        'grace' => $admin ? '<div class="alert error license-banner" role="alert">' . h(t('license_banner_grace', ['days' => (string)(FN_LICENSE_GRACE_DAYS + to_int($s['days_left']))])) . $link . '</div>' : '',
        'expiring' => $admin ? '<div class="alert warn license-banner" role="status">' . h(t('license_banner_expiring', ['days' => to_str($s['days_left']), 'date' => to_str($s['until'])])) . $link . '</div>' : '',
        'trial' => $admin ? '<div class="alert warn license-banner" role="status">' . h(t('license_banner_trial', ['days' => to_str($s['days_left'])])) . $link . '</div>' : '',
        default => '',
    };
}

/** Stop a request for a module this licence does not include (JSON for API calls, a page otherwise). */
function license_module_denied(string $feature): never
{
    http_response_code(403);
    $msg = t('license_module_missing', ['module' => t('license_module_' . $feature)]);
    if (str_contains(to_str($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') || !empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => $msg]);
        exit;
    }
    page_header(t('forbidden'));
    echo '<div class="alert error">' . h($msg) . '</div>';
    page_footer();
    exit;
}

/** Online customer verification runs only when the setting is on AND the licence includes the module. */
function customer_online_verification_enabled(): bool
{
    return setting('verify_customers_online', '1') === '1' && license_feature('verification');
}
