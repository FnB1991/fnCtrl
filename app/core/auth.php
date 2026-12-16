<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';
require_once __DIR__ . '/settings_values.php';
require_once __DIR__ . '/passwords.php';
require_once __DIR__ . '/license.php'; // v1.4.0-pl6

/** 2.12.1 (PERF-02): the shortest interval between two last_seen_at writes of one session. */
const FN_SESSION_SEEN_WRITE_SECONDS = 60;
/** @return array<mixed> */
function current_user(): ?array
{
    /** @var bool $loaded */
    static $loaded = false;
    /** @var array<string,mixed>|null $user */
    static $user = null;
    if ($loaded) {
        return $user;
    }
    $loaded = true;
    if (!empty($_SESSION['uid'])) {
        $st = db()->prepare('SELECT id,login,display_name,role,active,must_change_pw,language FROM users WHERE id=?');
        $st->execute([to_int($_SESSION['uid'])]);
        $u = fetch_row($st);
        if ($u !== null && to_int($u['active']) === 1) {
            $user = $u;
        } else {
            $_SESSION = [];
        }
    }
    return $user;
}
function destroy_user_session(bool $expired = false): void
{
    $u = current_user();
    if ($u) {
        try {
            add_history(null, $expired ? 'Session expired' : 'Logout', null, $expired ? 'Inactivity/absolute timeout' : 'User logged out');
        } catch (Throwable $e) {
        }
    }
    if (!empty($_SESSION['uid']) && session_status() === PHP_SESSION_ACTIVE) {
        try {
            db()->prepare('DELETE FROM user_sessions WHERE session_hash=?')->execute([session_id_hash()]);
        } catch (Throwable $e) {
        }
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        $sn = session_name();
        if ($sn !== false) {
            setcookie($sn, '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}
/** the page to return to after signing in, as a relative "index.php?..." link (never another site). */
function login_return_target(string $raw): string
{
    if ($raw === '' || strlen($raw) > 500 || !preg_match('#^index\.php(\?[A-Za-z0-9_\-.%=&+]*)?$#D', $raw)) {
        return 'index.php';
    }
    parse_str((string)parse_url($raw, PHP_URL_QUERY), $q);
    if (in_array(is_string($q['p'] ?? null) ? $q['p'] : '', ['session-status', 'keepalive', 'csrf-token', 'loading-data', 'logout'], true) || isset($q['auto'])) {
        return 'index.php';
    }
    return $raw;
}
/** "next" parameter for a redirect to the login page, taken from the current GET request. */
function login_return_param(): string
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || basename(to_str($_SERVER['SCRIPT_NAME'] ?? '')) !== 'index.php') {
        return '';
    }
    $q = $_GET;
    unset($q['lang']);
    $target = login_return_target($q ? 'index.php?' . http_build_query($q) : 'index.php');
    return $target === 'index.php' ? '' : '&next=' . rawurlencode($target);
}
function enforce_session_lifetime(): void
{
    if (empty($_SESSION['uid'])) {
        return;
    }
    // RX-01: bootstrap and every require_login()/require_perm() call land here; the lifetime and revocation checks
    // (one SELECT + one UPDATE on user_sessions) run once per request and session, not once per call.
    $checkKey = session_id() . '|' . to_int($_SESSION['uid']);
    if (($GLOBALS['FN_SESSION_CHECKED'] ?? '') === $checkKey) {
        return;
    }
    [$idle,$absolute] = session_limits();
    $now = time();
    $last = to_int($_SESSION['last_activity'] ?? $now);
    $login = to_int($_SESSION['login_at'] ?? $now);
    if (($now - $last) >= $idle || ($now - $login) >= $absolute) {
        $lang = to_str($_SESSION['lang'] ?? 'en');
        destroy_user_session(true);
        if ((($_GET['auto'] ?? '') === '1') || (($_GET['p'] ?? '') === 'session-status') || ((($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') && str_contains(to_str($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json'))) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode(['ok' => false,'expired' => true,'remaining_seconds' => 0]);
            exit;
        }
        redirect('login.php?expired=1&lang='.rawurlencode(in_array($lang, ['en','pt','nl'], true) ? $lang : 'en').login_return_param());
    }
    $automatic = (($_GET['auto'] ?? '') === '1');
    if (!$automatic) {
        $_SESSION['last_activity'] = $now;
    }
    enforce_session_registration();
    if (!empty($_SESSION['uid'])) {
        $GLOBALS['FN_SESSION_CHECKED'] = session_id() . '|' . to_int($_SESSION['uid']);
    }
}
/** Registers (or refreshes) this browser session for the user; the single place that writes user_sessions rows. */
function user_session_register(int $userId, int $version): void
{
    db()->prepare('INSERT INTO user_sessions(session_hash,user_id,session_version,created_at,last_seen_at) VALUES(?,?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE user_id=VALUES(user_id),session_version=VALUES(session_version),last_seen_at=UTC_TIMESTAMP()')
        ->execute([session_id_hash(), $userId, $version, gmdate('Y-m-d H:i:s')]);
}
function session_global_version(): int
{
    return max(1, (int)setting('maintenance_session_version', '1'));
}
function enforce_session_registration(): void
{
    if (empty($_SESSION['uid']) || empty($_SESSION['login_at'])) {
        return;
    }
    $u = current_user();
    if (!$u) {
        return;
    }
    try {
        $hash = session_id_hash();
        $version = session_global_version();
        if (empty($_SESSION['session_registered'])) {
            $legacyVersion = to_int($_SESSION['session_version'] ?? 0);
            user_session_register(to_int($u['id']), $legacyVersion);
            $_SESSION['session_registered'] = 1;
            $_SESSION['session_version'] = $legacyVersion;
            $_SESSION['session_seen_at'] = time();
            if ($u['role'] !== 'admin' && $legacyVersion !== $version) {
                $lang = to_str($_SESSION['lang'] ?? 'en');
                destroy_user_session(false);
                redirect('login.php?session_revoked=1&lang='.rawurlencode($lang));
            }
            return;
        }
        $st = db()->prepare('SELECT user_id,session_version FROM user_sessions WHERE session_hash=?');
        $st->execute([$hash]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $stale = !$row || to_int($row['user_id']) !== to_int($u['id']) || ($u['role'] !== 'admin' && to_int($row['session_version']) !== $version);
        if ($stale) {
            $lang = to_str($_SESSION['lang'] ?? 'en');
            destroy_user_session(false);
            $jsonRequest = str_contains(to_str($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') || !empty($_SERVER['HTTP_X_REQUESTED_WITH']);
            if (maintenance_active() && $jsonRequest) {
                http_response_code(503);
                header('Retry-After: 60');
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok' => false,'error' => t('maintenance_unavailable')]);
                exit;
            }if ($jsonRequest) {
                http_response_code(401);
                header('Content-Type: application/json');
                echo json_encode(['ok' => false,'session_revoked' => true]);
                exit;
            }redirect('login.php?session_revoked=1&lang='.rawurlencode($lang));
        }
        // 2.12.1 (PERF-02): last_seen_at only feeds the 2-day housekeeping of abandoned rows, so it is written at most
        // once a minute per session instead of on every request (the revocation check above still runs every time)
        $seenAt = to_int($_SESSION['session_seen_at'] ?? 0);
        if (time() - $seenAt >= FN_SESSION_SEEN_WRITE_SECONDS) {
            db()->prepare('UPDATE user_sessions SET last_seen_at=UTC_TIMESTAMP() WHERE session_hash=?')->execute([$hash]);
            $_SESSION['session_seen_at'] = time();
        }
    } catch (PDOException $e) {
        // A-05: fail closed. The 1.1.1 session migration may still be pending on an older install (the
        // user_sessions table itself does not exist yet: SQLSTATE 42S02 / driver code 1146) — that one
        // case is expected and harmless, so the request proceeds without session-revocation checking,
        // same as before. Any other PDOException (lost connection, deadlock, DB fully down, ...) must
        // NOT be swallowed into "the session is fine": fnControl can no longer prove this session has
        // not been revoked, so it is treated as unverifiable and the request is refused rather than let
        // through on trust. fn_unavailable_response() never includes the exception's own message/trace.
        $sqlstate = is_array($e->errorInfo) && is_string($e->errorInfo[0] ?? null) ? $e->errorInfo[0] : null;
        $driverCode = is_array($e->errorInfo) ? ($e->errorInfo[1] ?? null) : null;
        $migrationPending = $sqlstate === '42S02' || $driverCode === 1146;
        if (!$migrationPending) {
            if (function_exists('fn_unavailable_response')) {
                fn_unavailable_response($e, 'session-check');
                exit;
            }
            throw $e; // no global handler available (e.g. a unit test driving this function directly)
        }
    }
}
/**
 * after a user changes their own password, every other session of that user is revoked and this
 * browser gets a fresh session ID, registered again. Before, a stolen session survived the victim's password change.
 */
function session_rotate_after_password_change(int $userId): void
{
    db()->prepare('DELETE FROM user_sessions WHERE user_id=?')->execute([$userId]);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    $version = to_int($_SESSION['session_version'] ?? session_global_version());
    user_session_register($userId, $version);
    $_SESSION['session_version'] = $version;
    $_SESSION['session_registered'] = 1;
}
/** @return array<mixed> */
function require_login(): array
{
    enforce_session_lifetime();
    $u = current_user();
    if (!$u) {
        $next = login_return_param();
        redirect('login.php'.($next !== '' ? '?'.ltrim($next, '&') : ''));
    }
    // the background endpoints (session timer poll, keep-alive, CSRF renewal) are exempt, as they already are for
    // the 2FA enrolment check below. Before, the session-status poll on the password page got a 302 every second, the
    // JSON parse failed in the browser and each poll stacked one more "change your temporary password" message.
    if (to_int($u['must_change_pw']) === 1 && !in_array(to_str($_GET['p'] ?? ''), ['password','keepalive','session-status','csrf-token'], true)) {
        flash('warn', t('temporary_password_change'));
        redirect(app_url('password'));
    }
    if (!in_array(to_str($_GET['p'] ?? ''), ['password','keepalive','session-status','update-database'], true) && admin_2fa_enrollment_required($u)) {
        flash('warn', t('admin_2fa_required_message'));
        redirect(app_url('password'));
    }
    if (($u['role'] ?? '') === 'admin' && setting('admin_2fa_required', '1') === '1' && empty($_SESSION['admin_2fa_unavailable_warned']) && !totp_storage_available()) {
        $_SESSION['admin_2fa_unavailable_warned'] = 1;
        flash('warn', t('admin_2fa_unavailable'));
    }
    // a new installation opens the first-access wizard for admins until it is completed or skipped
    if (($u['role'] ?? '') === 'admin' && setting('setup_wizard_pending', '0') === '1' && !in_array(to_str($_GET['p'] ?? ''), ['setup','password','keepalive','session-status','update-database','page-setup'], true)) {
        redirect(app_url('setup'));
    }
    // RX-01: the housekeeping, licence check and licence gate run once per request for the same user.
    if (($GLOBALS['FN_LOGIN_GATES_DONE'] ?? null) === to_int($u['id'])) {
        return $u;
    }
    if (function_exists('privacy_housekeeping_daily')) {
        privacy_housekeeping_daily();
    }
    // online licence check (every ~30 s while in use) and full block of a revoked/suspended/offline installation
    license_online_maybe_check();
    license_block_gate($u);
    $GLOBALS['FN_LOGIN_GATES_DONE'] = to_int($u['id']);
    return $u;
}

/**
 * admins must use two-step verification (setting admin_2fa_required, default on).
 * Only enforced when this server can actually store TOTP secrets, so an admin is never locked out.
 */
function admin_2fa_policy_active(): bool
{
    $required = setting('admin_2fa_required', '1') === '1';
    $storageOk = totp_storage_available();
    // F-07: the on-screen "2FA unavailable" warning only reaches whoever happens to be looking at an admin
    // screen at that moment. Also put this in the server log (throttled to at most once an hour) so it shows
    // up in monitoring/alerting even when no admin is logged in to see it.
    if ($required && !$storageOk) {
        try {
            $last = (int)setting('admin_2fa_unavailable_logged_at', '0');
            if ($last <= time() - 3600) {
                save_setting('admin_2fa_unavailable_logged_at', (string)time());
                error_log('[fnControl][security] admin 2FA is required by policy but cannot be enforced right now (sodium or the TOTP key storage is unavailable) -- admin sign-ins are refused until this is fixed (unless admin_2fa_fail_open is set in config.php)');
            }
        } catch (Throwable $e) { /* logging this must never block login */
        }
    }
    return $required && $storageOk;
}
/** true when an admin sign-in must be refused: 2FA is required by policy, the keys are unavailable, and config.php does not opt out. */
function admin_2fa_fail_closed_refusal(): bool
{
    if (setting('admin_2fa_required', '1') !== '1' || totp_storage_available()) {
        return false;
    }
    return empty(config_value('app', 'admin_2fa_fail_open'));
}
/** True when this server can create/read the TOTP encryption key (sodium + storage/secrets usable). Cached per request. */
function totp_storage_available(): bool
{
    if (array_key_exists('FN_TOTP_STORAGE_AVAILABLE', $GLOBALS)) {
        return (bool)$GLOBALS['FN_TOTP_STORAGE_AVAILABLE'];
    }
    $ok = false;
    if (extension_loaded('sodium') && function_exists('sodium_crypto_secretbox') && function_exists('totp_encryption_key')) {
        try {
            $ok = strlen(totp_encryption_key()) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES;
        } catch (Throwable $e) {
            $ok = false;
        }
    }
    return $GLOBALS['FN_TOTP_STORAGE_AVAILABLE'] = $ok;
}
/** @param array<mixed> $u */
function admin_2fa_enrollment_required(array $u): bool
{
    if (($u['role'] ?? '') !== 'admin' || !admin_2fa_policy_active()) {
        return false;
    }
    if (!array_key_exists('totp_enabled_at', $u)) {
        try {
            $q = db()->prepare('SELECT totp_enabled_at FROM users WHERE id=?');
            $q->execute([to_int(($u['id'] ?? 0))]);
            $u['totp_enabled_at'] = $q->fetchColumn();
        } catch (Throwable $e) {
            return true; /* fail closed: the 2FA state cannot be read; the admin can still reach the database update */
        }
    }
    return empty($u['totp_enabled_at']);
}

/**
 * RX-04/DUP-06: the same clean-up (old login attempts, expired trusted devices, abandoned sessions, history retention)
 * lives in privacy_housekeeping(); it runs at most once a day from traffic and from the housekeeping cron, instead of
 * two DELETE statements on every sign-in attempt. The throttle queries only count the last 15 minutes, so keeping
 * older rows a little longer never changes a lockout decision.
 */
function login_attempt_cleanup(): void
{
    if (function_exists('privacy_housekeeping_daily')) {
        privacy_housekeeping_daily();
    }
}
/** @param array<mixed> $args */
function login_attempt_count(string $where, array $args): int
{
    $st = db()->prepare("SELECT COUNT(*) FROM login_attempts WHERE success=0 AND created_at >= UTC_TIMESTAMP() - INTERVAL 15 MINUTE AND $where");
    $st->execute($args);
    return (int)$st->fetchColumn();
}
/** @param array<mixed> $args */
function login_block_remaining(string $where, array $args): int
{
    $st = db()->prepare("SELECT MAX(UNIX_TIMESTAMP(created_at)) FROM login_attempts WHERE success=0 AND created_at >= UTC_TIMESTAMP() - INTERVAL 15 MINUTE AND $where");
    $st->execute($args);
    $first = $st->fetchColumn();
    return $first === false || $first === null ? 0 : max(1, 900 - (time() - (int)$first));
}
function login_attempt_record(string $ip, string $login, bool $success): void
{
    db()->prepare('INSERT INTO login_attempts(ip,login,success,created_at) VALUES(?,?,?,UTC_TIMESTAMP())')->execute([$ip,$login,$success ? 1 : 0]);
}
/** A history row written before a user is signed in (sign-in, lockout, 2FA events): the login is given, not taken from the session. */
function history_insert_raw(string $login, string $event, string $details, string $ip): void
{
    db()->prepare("INSERT INTO history(event_id,ts,user_login,sh,event_type,source,details,ip_address) VALUES(?,UTC_TIMESTAMP(),?,NULL,?,'web',?,?)")
        ->execute([uuidv4(), $login, $event, $details, history_ip_for_storage($ip)]);
}
function login_security_history(string $login, string $event, string $details, string $ip): void
{
    history_insert_raw($login, $event, $details, $ip);
}
function login_account_delay_seconds(int $failures): int
{
    return min(5, max(1, $failures - 29));
}
function login_account_delay_remaining(string $login, int $delaySeconds): int
{
    $st = db()->prepare('SELECT MAX(UNIX_TIMESTAMP(created_at)) FROM login_attempts WHERE success=0 AND login=? AND created_at>=UTC_TIMESTAMP()-INTERVAL 15 MINUTE');
    $st->execute([$login]);
    $last = $st->fetchColumn();
    if ($last === false || $last === null) {
        return 0;
    }
    return max(0, $delaySeconds - (time() - (int)$last));
}
function login_record_threshold_events(string $ip, string $login): void
{
    $pair = login_attempt_count('ip=? AND login=?', [$ip,$login]);
    if ($pair === 5) {
        login_security_history($login, 'Login blocked', 'IP/login threshold reached (5 failures in 15 minutes)', $ip);
    }
    $ipCount = login_attempt_count('ip=?', [$ip]);
    if ($ipCount === 20) {
        login_security_history($login, 'Login blocked', 'IP threshold reached (20 failures in 15 minutes)', $ip);
    }
    $accountCount = login_attempt_count('login=?', [$login]);
    if ($accountCount === 50) {
        login_security_history($login, 'Login blocked', 'Account threshold reached (50 failures in 15 minutes, across IPs -- possible distributed credential-stuffing attempt)', $ip);
    }
}
/** 2.13.1 (LOG-04, issue #57): prefix of the stored value for a sign-in name that is no user's login */
const FN_LOGIN_ATTEMPT_UNKNOWN_PREFIX = '?';
/**
 * The value stored in login_attempts (and in lockout history rows) for a typed sign-in name. A real user's login is
 * kept as typed; anything else (often a password typed into the login field) is replaced by a keyed hash, so it is
 * never stored or shown, while repeated attempts with the same text still count together for the rate limits.
 */
function login_attempt_key(string $login): string
{
    if ($login === '') {
        return '';
    }
    try {
        $st = db()->prepare('SELECT 1 FROM users WHERE login=? LIMIT 1');
        $st->execute([$login]);
        if ($st->fetchColumn() !== false) {
            return $login;
        }
    } catch (Throwable $e) {
    }
    $secret = to_str(config_value('app', 'app_secret') ?? '');
    return FN_LOGIN_ATTEMPT_UNKNOWN_PREFIX . substr(hash_hmac('sha256', $login, $secret !== '' ? $secret : 'fnctrl-login-attempt'), 0, 16);
}
function attempt_login(string $login, string $password, bool $adminOnly = false): ?string
{
    $login = mb_strtolower(trim($login));
    if ($login === '' || mb_strlen($login) > 64) {
        $login = mb_substr($login, 0, 64);
    }
    $ip = client_ip() ?? '0.0.0.0';
    login_attempt_cleanup();
    $attemptKey = login_attempt_key($login);
    $pairFails = login_attempt_count('ip=? AND login=?', [$ip,$attemptKey]);
    $ipFails = login_attempt_count('ip=?', [$ip]);
    $accountFails = login_attempt_count('login=?', [$attemptKey]);
    $blockedSeconds = 0;
    if ($pairFails >= 5) {
        $blockedSeconds = login_block_remaining('ip=? AND login=?', [$ip,$attemptKey]);
    }
    if ($ipFails >= 20) {
        $blockedSeconds = max($blockedSeconds, login_block_remaining('ip=?', [$ip]));
    }
    // F-09: the per-IP/per-pair blocks above don't stop a credential-stuffing attack spread across many IPs
    // against a single account -- before this, that case only ever got a soft delay capped at 5 seconds
    // (login_account_delay_seconds), however many thousands of attempts came in. A high account-wide failure
    // count, regardless of source IP, now gets the same 15-minute hard block the IP-based cases get.
    if ($accountFails >= 50) {
        $blockedSeconds = max($blockedSeconds, login_block_remaining('login=?', [$attemptKey]));
    }
    if ($blockedSeconds > 0) {
        return t('login_rate_blocked', ['minutes' => (string)max(1, (int)ceil($blockedSeconds / 60))]);
    }
    if ($accountFails >= 30) {
        $delay = login_account_delay_seconds($accountFails);
        $remaining = login_account_delay_remaining($attemptKey, $delay);
        if ($remaining > 0) {
            return t('login_rate_delay', ['seconds' => (string)$remaining]);
        }
    }

    $st = db()->prepare('SELECT * FROM users WHERE login=?');
    $st->execute([$login]);
    $u = to_arr($st->fetch());
    // the dummy hash uses the current algorithm, so unknown logins take as long as known ones
    $validPassword = password_verify($password, to_str($u['password_hash'] ?? fn_password_dummy_hash()));
    if (!$u || !to_int($u['active']) || !empty($u['deleted_at']) || !$validPassword || ($u['locked_until'] && strtotime(to_str($u['locked_until']).' UTC') > time()) || ($adminOnly && ($u['role'] ?? '') !== 'admin')) {
        login_attempt_record($ip, $attemptKey, false);
        login_record_threshold_events($ip, $attemptKey);
        $accountFailsAfter = $accountFails + 1;
        if ($accountFailsAfter >= 30) {
            $delay = login_account_delay_seconds($accountFailsAfter);
            return t('login_rate_delay', ['seconds' => (string)$delay]);
        }
        return t('wrong_login_password');
    }
    // upgrade an older hash (bcrypt cost 10) to the current algorithm while the plain password is at hand
    if (fn_password_needs_rehash(to_str($u['password_hash']))) {
        try {
            db()->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([fn_password_hash($password), to_int($u['id'])]);
        } catch (Throwable $e) {
            error_log('[fnControl][auth] password rehash failed: ' . $e->getMessage());
        }
    }
    // admin two-step verification fails closed. When the policy requires it but this server cannot
    // store or read 2FA keys (sodium missing, storage/secrets unreadable), an admin is refused instead of signed in with the
    // password alone. Escape hatch for the server operator only: 'admin_2fa_fail_open' => true under 'app' in config.php.
    if (($u['role'] ?? '') === 'admin' && admin_2fa_fail_closed_refusal()) {
        login_security_history($login, 'Login refused', 'Admin 2FA required but 2FA keys are unavailable on this server', $ip);
        return t('admin_2fa_unavailable_login');
    }
    login_attempt_record($ip, $login, true);
    // The failure counter is cleared only when the sign-in is complete. Clearing it after the password alone let
    // wrong 2FA codes (counted in the same table) be reset by re-entering the password, so the limit was never reached.
    if (!empty($u['totp_enabled_at'])) {
        if (totp_trusted_device_valid(to_int($u['id']))) {
            login_failures_clear($ip, $login);
            totp_complete_login($u, $ip);
            return null;
        }
        session_regenerate_id(true);
        $_SESSION['pending_2fa'] = ['user_id' => to_int($u['id']),'started_at' => time(),'attempts' => 0,'login' => $login];
        return null;
    }
    login_failures_clear($ip, $login);
    totp_complete_login($u, $ip);
    return null;
}

/** Clears the failed attempts of one IP + login pair after a COMPLETE sign-in (password and, when enabled, 2FA). */
function login_failures_clear(string $ip, string $login): void
{
    db()->prepare('DELETE FROM login_attempts WHERE ip=? AND login=? AND success=0')->execute([$ip, $login]);
}

function logout_user(): void
{
    destroy_user_session(false);
    redirect('login.php');
}


/** @return list<string> */
function permission_catalog(): array
{
    return ['dashboard.view','shipments.view','shipments.create','shipments.assign_responsible','shipments.print','shipments.email','shipments.templates','shipments.pod','shipments.correct','shipments.cancel','shipments.export','loading.view','loading.confirm','loading.assign_responsible','loading.manual_entry','customers.view','customers.edit','customers.export','carriers.view','carriers.edit','carriers.export','history.view','reports.view','reports.export','admin.users','admin.settings','admin.updates','admin.database','admin.integrity','admin.page_setup'];
}
function permission_default(string $role, string $perm): bool
{
    if ($role === 'admin') {
        return true;
    }
    if (str_starts_with($perm, 'admin.')) {
        return false;
    }
    // FNCTRL Analytics (reports.*) is Admin-only by default -- Operator and Viewer get neither
    // view nor export unless an admin explicitly grants it per-user. This is a default, not a hard lock:
    // the licence gate in license_perm_allowed() is what cannot be bypassed by role or per-user permission
    // (it runs before any role/user permission is even consulted, see can()).
    if (str_starts_with($perm, 'reports.')) {
        return false;
    }
    if (str_ends_with($perm, '.export')) {
        return false;
    }
    // choosing another user as the responsible person (new CMR) or as "Loaded by" is Admin-only by
    // default; any other role records the signed-in user unless an admin grants it (migration 028).
    if (str_ends_with($perm, '.assign_responsible')) {
        return false;
    }
    // 2.8.0: sending a CMR by e-mail leaves the company; Admin-only by default (migration 030)
    if ($perm === 'shipments.email') {
        return false;
    }
    if ($role === 'viewer') {
        return $perm === 'dashboard.view';
    }
    return $role === 'operator';
}
/** @return list<string> */
function permission_dependencies(string $perm): array
{
    if (in_array($perm, ['shipments.print','shipments.correct','shipments.cancel'], true)) {
        return ['shipments.view'];
    }
    if (in_array($perm, ['customers.edit','customers.export'], true)) {
        return ['customers.view'];
    }
    if (in_array($perm, ['carriers.edit','carriers.export'], true)) {
        return ['carriers.view'];
    }
    if ($perm === 'shipments.export') {
        return ['shipments.view'];
    }
    if ($perm === 'loading.confirm') {
        return ['loading.view'];
    }
    if ($perm === 'shipments.assign_responsible') {
        return ['shipments.create'];
    }
    if ($perm === 'shipments.email') {
        return ['shipments.print'];
    }
    if ($perm === 'shipments.templates') {
        return ['shipments.create'];
    } // 2.9.0
    if ($perm === 'shipments.pod') {
        return ['shipments.view'];
    } // 2.9.0
    if ($perm === 'loading.assign_responsible') {
        return ['loading.confirm'];
    }
    if ($perm === 'loading.manual_entry') {
        return ['loading.confirm'];
    } // 2.3.0 (F-09)
    if ($perm === 'reports.export') {
        return ['reports.view'];
    }
    return [];
}
/** @return array<mixed> */
function roles_all(): array
{
    // RX-07: role_label() asks for this on every page; read the roles once per request (reset with role_permission_matrix_reset()).
    if (isset($GLOBALS['FN_ROLES_ALL'])) {
        return to_arr($GLOBALS['FN_ROLES_ALL']);
    }
    try {
        return $GLOBALS['FN_ROLES_ALL'] = fetch_rows(pdo_query(db(), 'SELECT `key`,name_en,name_pt,name_nl,is_system FROM roles ORDER BY is_system DESC, name_en'));
    } catch (Throwable $e) {
        return [['key' => 'admin','name_en' => 'Admin','name_pt' => 'Administrador','name_nl' => 'Beheerder','is_system' => 1],['key' => 'operator','name_en' => 'Operator','name_pt' => 'Operador','name_nl' => 'Operator','is_system' => 1],['key' => 'viewer','name_en' => 'Viewer','name_pt' => 'Visualizador','name_nl' => 'Kijker','is_system' => 1]];
    }
}
/** @param array<mixed> $role */
function role_name(array $role): string
{
    $lang = current_lang();
    $key = ['en' => 'name_en','pt' => 'name_pt','nl' => 'name_nl'][$lang] ?? 'name_en';
    return to_str($role[$key] ?? $role['key'] ?? '');
}
function role_label(string $key): string
{
    foreach (roles_all() as $role) {
        $role = to_arr($role);
        if (to_str($role['key']) === $key) {
            return role_name($role);
        }
    }return $key;
}
function role_permission_default(string $role, string $perm): bool
{
    if ($role === 'admin') {
        return true;
    }
    // RX-07: one query per role per request (the role matrix), instead of one query per permission checked.
    $matrix = role_permission_matrix($role);
    if (array_key_exists($perm, $matrix)) {
        return $matrix[$perm];
    }
    return permission_default($role, $perm);
}
/** @return array<string,bool> the saved role_permissions rows of one role, cached for the request (reset by role_permission_matrix_reset()). */
function role_permission_matrix(string $role): array
{
    $cached = to_arr($GLOBALS['FN_ROLE_MATRIX'] ?? null)[$role] ?? null;
    if (is_array($cached)) {
        /** @var array<string,bool> $cached written below by this function only */
        return $cached;
    }
    $rows = [];
    try {
        $st = db()->prepare('SELECT perm,allowed FROM role_permissions WHERE role_key=?');
        $st->execute([$role]);
        foreach (fetch_rows($st) as $r) {
            $rows[to_str($r['perm'])] = to_int($r['allowed']) === 1;
        }
    } catch (Throwable $e) {
        return [];
    }
    $cache = to_arr($GLOBALS['FN_ROLE_MATRIX'] ?? []);
    $cache[$role] = $rows;
    $GLOBALS['FN_ROLE_MATRIX'] = $cache;
    return $rows;
}
function role_permission_matrix_reset(): void
{
    unset($GLOBALS['FN_ROLE_MATRIX'], $GLOBALS['FN_ROLES_ALL']);
}
/**
 * true when the role carries at least one admin.* permission (role matrix or default).
 * A non-admin user manager may not hand out such a role: it would give database backups, settings or updates.
 */
function role_grants_admin_permission(string $role): bool
{
    if ($role === 'admin') {
        return true;
    }
    foreach (permission_catalog() as $perm) {
        if (str_starts_with($perm, 'admin.') && role_permission_default($role, $perm)) {
            return true;
        }
    }
    return false;
}
/**
 * true when the user effectively holds at least one admin.* permission, through the role or
 * through a per-user override. A non-admin user manager may not edit, reset, re-permission or delete such a user.
 * @param array<mixed> $user
 */
function user_holds_admin_permission(array $user): bool
{
    $role = to_str($user['role'] ?? '');
    if ($role === 'admin') {
        return true;
    }
    $overrides = [];
    try {
        $q = db()->prepare("SELECT perm,allowed FROM user_permissions WHERE user_id=? AND perm LIKE 'admin.%'");
        $q->execute([to_int($user['id'] ?? 0)]);
        foreach (fetch_rows($q) as $r) {
            $overrides[to_str($r['perm'])] = to_int($r['allowed']) === 1;
        }
    } catch (Throwable $e) {
        return true; /* fail closed: the overrides cannot be read */
    }
    foreach (permission_catalog() as $perm) {
        if (!str_starts_with($perm, 'admin.')) {
            continue;
        }
        if ($overrides[$perm] ?? role_permission_default($role, $perm)) {
            return true;
        }
    }
    return false;
}
function can(string $perm): bool
{
    /** @var array<int,array{role:array<string,bool>,user:array<string,bool>}> $cache */
    static $cache = [];
    $u = current_user();
    if (!$u) {
        return false;
    }
    // the licence only takes permissions away (read-only, modules), for admins too
    if (!license_perm_allowed($perm)) {
        return false;
    }
    if ($u['role'] === 'admin') {
        return true;
    }
    if (!in_array($perm, permission_catalog(), true)) {
        return false;
    }
    $uid = to_int($u['id']);
    if (!isset($cache[$uid])) {
        $cache[$uid] = ['role' => [],'user' => []];
        try {
            $st = db()->prepare('SELECT perm,allowed FROM role_permissions WHERE role_key=?');
            $st->execute([to_str($u['role'])]);
            foreach (fetch_rows($st) as $r) {
                $cache[$uid]['role'][to_str($r['perm'])] = to_int($r['allowed']) === 1;
            }
        } catch (Throwable $e) {
        }
        try {
            $st = db()->prepare('SELECT perm,allowed FROM user_permissions WHERE user_id=?');
            $st->execute([$uid]);
            foreach (fetch_rows($st) as $r) {
                $cache[$uid]['user'][to_str($r['perm'])] = to_int($r['allowed']) === 1;
            }
        } catch (Throwable $e) {
        }
    }
    $allowed = $cache[$uid]['user'][$perm] ?? $cache[$uid]['role'][$perm] ?? role_permission_default(to_str($u['role']), $perm);
    if (!$allowed) {
        return false;
    }
    foreach (permission_dependencies($perm) as $dep) {
        if (!can($dep)) {
            return false;
        }
    }
    return true;
}
/**
 * @param array<mixed> $selected
 * @return array<mixed>
 */
function normalize_permission_selection(array $selected): array
{
    $all = permission_catalog();
    $set = array_fill_keys(array_intersect($all, to_str_list($selected)), true);
    $changed = true;
    while ($changed) {
        $changed = false;
        foreach ($all as $perm) {
            $deps = permission_dependencies($perm);
            if (isset($set[$perm])) {
                foreach ($deps as $dep) {
                    if (!isset($set[$dep])) {
                        $set[$dep] = true;
                        $changed = true;
                    }
                }
            }if (!isset($set[$perm])) {
                continue;
            }
        }
    }
    foreach ($all as $perm) {
        if (!isset($set[$perm])) {
            foreach ($all as $dependent) {
                if (in_array($perm, permission_dependencies($dependent), true)) {
                    unset($set[$dependent]);
                }
            }
        }
    }
    return array_keys($set);
}
function maintenance_active(): bool
{
    $flag = dirname(__DIR__, 2).'/storage/updates/maintenance.flag';
    return setting('maintenance_mode', '0') === '1' || is_file($flag);
}
function maintenance_message(): string
{
    return setting('maintenance_message', '');
}
/**
 * 2.10.1: true when this process is one of the command-line tools in bin/ (cron jobs and admin tools).
 */
function cli_tool_running(): bool
{
    if (PHP_SAPI !== 'cli') {
        return false;
    }
    $script = to_str($_SERVER['SCRIPT_FILENAME'] ?? '');
    $dir = $script !== '' ? realpath(dirname($script)) : false;
    $bin = realpath(dirname(__DIR__, 2) . '/bin');
    return $dir !== false && $bin !== false && $dir === $bin;
}
/**
 * 2.10.1: a command-line tool that does not declare FNCONTROL_CLI_MAINTENANCE_OK stops during maintenance with exit
 * code 4 and the reason on stderr (it used to stop silently with exit code 0, which cron monitoring read as success).
 * The backup, licence check, housekeeping (which decides itself what it may do), 2FA reset and protect-user tools
 * declare it.
 */
function enforce_cli_maintenance(): void
{
    if (!cli_tool_running() || defined('FNCONTROL_CLI_MAINTENANCE_OK') || !maintenance_active()) {
        return;
    }
    fwrite(STDERR, 'skipped: maintenance mode is on; ' . basename(to_str($_SERVER['SCRIPT_FILENAME'] ?? '')) . " does not run during maintenance. Run it again after maintenance ends (exit 4)\n");
    exit(4);
}
function enforce_maintenance_access(): void
{
    if (cli_tool_running()) {
        enforce_cli_maintenance();
        return;
    }
    if ((PHP_SAPI === 'cli' && basename(to_str($_SERVER['SCRIPT_NAME'] ?? '')) === 'fncontrol-2fa-reset.php') || !maintenance_active() || in_array(basename(to_str($_SERVER['SCRIPT_NAME'] ?? '')), ['login.php','logout.php'], true)) {
        return;
    }
    $u = current_user();
    if ($u && $u['role'] === 'admin') {
        return;
    }
    $jsonRequest = str_contains(to_str($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') || !empty($_SERVER['HTTP_X_REQUESTED_WITH']) || str_starts_with(to_str($_GET['p'] ?? ''), 'api-') || in_array(to_str($_GET['p'] ?? ''), ['loading-data','loading-save'], true);
    if ($jsonRequest) {
        http_response_code(503);
        header('Retry-After: 60');
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false,'error' => t('maintenance_unavailable')]);
        exit;
    }
    redirect('login.php?maintenance=1');
}
/**
 * customer review and merge are Admin-role actions. They used to be checked as the permissions
 * customers.review / customers.merge, which are not in permission_catalog() and so worked only because can() denies
 * unknown keys for everyone but Admin. The explicit check below says what is meant and cannot be opened by a catalog change.
 */
const FN_ADMIN_ROLE_ONLY = '@admin-role';
/** @param array<mixed> $u */
function is_admin_role_user(?array $u = null): bool
{
    $u ??= current_user();
    return is_array($u) && ($u['role'] ?? '') === 'admin' && license_perm_allowed('customers.review');
}
/** @return array<mixed> */
function require_perm(string $perm): array
{
    $u = require_login();
    if ($perm === FN_ADMIN_ROLE_ONLY ? !is_admin_role_user($u) : !can($perm)) {
        http_response_code(403);
        // 2.13.1: when the licence is the reason (read-only mode, missing module), say so instead of "no permission"
        $denied = ($perm === FN_ADMIN_ROLE_ONLY || !function_exists('license_denial_message') ? null : license_denial_message($perm)) ?? t('permission_denied');
        if (str_contains(to_str($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false,'error' => $denied]);
            exit;
        }
        page_header(t('forbidden'));
        echo '<div class="alert error">'.h($denied).'</div>';
        page_footer();
        exit;
    }
    return $u;
}
