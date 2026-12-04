<?php
declare(strict_types=1);
require_once __DIR__ . '/passwords.php';
require_once __DIR__ . '/license.php'; // v1.4.0-pl6

function current_user(): ?array {
    static $loaded = false, $user = null;
    if ($loaded) return $user;
    $loaded = true;
    if (!empty($_SESSION['uid'])) {
        $st=db()->prepare('SELECT id,login,display_name,role,active,must_change_pw,language FROM users WHERE id=?');
        $st->execute([(int)$_SESSION['uid']]); $u=$st->fetch();
        if ($u && (int)$u['active']===1) $user=$u; else { $_SESSION=[]; }
    }
    return $user;
}
/**
 * SaaS foundation: bind a signed-in session to THIS installation. In the hosted model several fnCtrl instances
 * may run on one server; if they ever shared a PHP session.save_path (or a session file leaked between them), a
 * cookie minted on instance A could otherwise be loaded on instance B and sign the visitor into the wrong tenant.
 * The fingerprint is derived from this install's own secret (config app.app_secret), which differs per instance.
 * This is defense in depth on top of the per-site PHP-FPM pool/user/save_path the hosting setup provides.
 *
 * Backward compatible: an unconfigured install (no real secret yet) and a legacy session minted before this
 * existed both keep today's behaviour — the legacy session simply adopts the current stamp on its next request.
 */
function install_fingerprint(): string {
    $secret = (string)($GLOBALS['CONFIG']['app']['app_secret'] ?? '');
    if (strlen($secret) < 32) return '';
    return hash('sha256', 'fnc-install-fp:' . $secret);
}
function enforce_session_instance(): void {
    if (empty($_SESSION['uid'])) return;
    $fp = install_fingerprint();
    if ($fp === '') return;                                   // not configured yet: nothing to bind to
    $seen = (string)($_SESSION['install_fp'] ?? '');
    if ($seen === '') { $_SESSION['install_fp'] = $fp; return; } // legacy session on this install: adopt the stamp
    if (!hash_equals($fp, $seen)) { $_SESSION = []; }          // foreign session file: drop it, never serve another tenant
}
function session_limits(): array {
    $idle=max(5,min(480,(int)setting('session_idle_minutes','60')))*60;
    $absolute=max(1,min(24,(int)setting('session_max_hours','12')))*3600;
    return [$idle,$absolute];
}
function destroy_user_session(bool $expired=false): void {
    $u=current_user();
    if ($u) { try { add_history(null,$expired?'Session expired':'Logout',null,$expired?'Inactivity/absolute timeout':'User logged out'); } catch(Throwable $e) {} }
    if(!empty($_SESSION['uid']) && session_status()===PHP_SESSION_ACTIVE){try{db()->prepare('DELETE FROM user_sessions WHERE session_hash=?')->execute([hash('sha256',session_id())]);}catch(Throwable $e){}}
    $_SESSION=[];
    if(ini_get('session.use_cookies')) { $p=session_get_cookie_params(); setcookie(session_name(),'',time()-42000,$p['path'],$p['domain'],$p['secure'],$p['httponly']); }
    if(session_status()===PHP_SESSION_ACTIVE) session_destroy();
}
/** 2.3.0 (U3): the page to return to after signing in, as a relative "index.php?..." link (never another site). */
function login_return_target(string $raw): string {
    if ($raw === '' || strlen($raw) > 500 || !preg_match('#^index\.php(\?[A-Za-z0-9_\-.%=&+]*)?$#D', $raw)) return 'index.php';
    parse_str((string)parse_url($raw, PHP_URL_QUERY), $q);
    if (in_array((string)($q['p'] ?? ''), ['session-status', 'keepalive', 'csrf-token', 'loading-data', 'logout'], true) || isset($q['auto'])) return 'index.php';
    return $raw;
}
/** 2.3.0 (U3): "next" parameter for a redirect to the login page, taken from the current GET request. */
function login_return_param(): string {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) !== 'index.php') return '';
    $q = $_GET; unset($q['lang']);
    $target = login_return_target($q ? 'index.php?' . http_build_query($q) : 'index.php');
    return $target === 'index.php' ? '' : '&next=' . rawurlencode($target);
}
function enforce_session_lifetime(): void {
    if (empty($_SESSION['uid'])) return;
    [$idle,$absolute]=session_limits(); $now=time();
    $last=(int)($_SESSION['last_activity']??$now); $login=(int)($_SESSION['login_at']??$now);
    if (($now-$last)>=$idle || ($now-$login)>=$absolute) {
        $lang=(string)($_SESSION['lang']??'en'); destroy_user_session(true);
        if ((($_GET['auto']??'')==='1') || (($_GET['p']??'')==='session-status') || ((($_SERVER['REQUEST_METHOD']??'GET')==='POST') && str_contains((string)($_SERVER['HTTP_ACCEPT']??''),'application/json'))) { http_response_code(401); header('Content-Type: application/json'); echo json_encode(['ok'=>false,'expired'=>true,'remaining_seconds'=>0]); exit; }
        redirect('login.php?expired=1&lang='.rawurlencode(in_array($lang,['en','pt','nl'],true)?$lang:'en').login_return_param());
    }
    $automatic = (($_GET['auto'] ?? '') === '1');
    if (!$automatic) $_SESSION['last_activity']=$now;
    enforce_session_registration();
}
function session_global_version(): int { return max(1,(int)setting('maintenance_session_version','1')); }
function enforce_session_registration(): void {
    if (empty($_SESSION['uid']) || empty($_SESSION['login_at'])) return;
    $u=current_user(); if(!$u) return;
    try {
    $hash=hash('sha256',session_id()); $version=session_global_version();
    if (empty($_SESSION['session_registered'])) {
        $legacyVersion=(int)($_SESSION['session_version']??0);
        db()->prepare('INSERT INTO user_sessions(session_hash,user_id,session_version,created_at,last_seen_at) VALUES(?,?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE user_id=VALUES(user_id),session_version=VALUES(session_version),last_seen_at=UTC_TIMESTAMP()')->execute([$hash,(int)$u['id'],$legacyVersion,gmdate('Y-m-d H:i:s')]);
        $_SESSION['session_registered']=1; $_SESSION['session_version']=$legacyVersion;
        if($u['role']!=='admin' && $legacyVersion!==$version){$lang=(string)($_SESSION['lang']??'en');destroy_user_session(false);redirect('login.php?session_revoked=1&lang='.rawurlencode($lang));}
        return;
    }
    $st=db()->prepare('SELECT user_id,session_version FROM user_sessions WHERE session_hash=?');$st->execute([$hash]);$row=$st->fetch(PDO::FETCH_ASSOC);
    $stale=!$row || (int)$row['user_id']!==(int)$u['id'] || ($u['role']!=='admin' && (int)$row['session_version']!==$version);
    if($stale){$lang=(string)($_SESSION['lang']??'en');destroy_user_session(false);$jsonRequest=str_contains((string)($_SERVER['HTTP_ACCEPT']??''),'application/json')||!empty($_SERVER['HTTP_X_REQUESTED_WITH']);if(maintenance_active()&&$jsonRequest){http_response_code(503);header('Retry-After: 60');header('Content-Type: application/json; charset=utf-8');echo json_encode(['ok'=>false,'error'=>t('maintenance_unavailable')]);exit;}if($jsonRequest){http_response_code(401);header('Content-Type: application/json');echo json_encode(['ok'=>false,'session_revoked'=>true]);exit;}redirect('login.php?session_revoked=1&lang='.rawurlencode($lang));}
    db()->prepare('UPDATE user_sessions SET last_seen_at=UTC_TIMESTAMP() WHERE session_hash=?')->execute([$hash]);
    } catch(PDOException $e) {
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
            if (function_exists('fn_unavailable_response')) { fn_unavailable_response($e, 'session-check'); exit; }
            throw $e; // no global handler available (e.g. a unit test driving this function directly)
        }
    }
}
/**
 * v2.2.3 (security F-02): after a user changes their own password, every other session of that user is revoked and this
 * browser gets a fresh session ID, registered again. Before, a stolen session survived the victim's password change.
 */
function session_rotate_after_password_change(int $userId): void {
    db()->prepare('DELETE FROM user_sessions WHERE user_id=?')->execute([$userId]);
    if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
    $version = (int)($_SESSION['session_version'] ?? session_global_version());
    db()->prepare('INSERT INTO user_sessions(session_hash,user_id,session_version,created_at,last_seen_at) VALUES(?,?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE user_id=VALUES(user_id),session_version=VALUES(session_version),last_seen_at=UTC_TIMESTAMP()')
        ->execute([hash('sha256', session_id()), $userId, $version, gmdate('Y-m-d H:i:s')]);
    $_SESSION['session_version'] = $version; $_SESSION['session_registered'] = 1;
}
function require_login(): array {
    enforce_session_lifetime();
    $u=current_user();
    if (!$u) { $next=login_return_param(); redirect('login.php'.($next!==''?'?'.ltrim($next,'&'):'')); }
    // v2.2.3: the background endpoints (session timer poll, keep-alive, CSRF renewal) are exempt, as they already are for
    // the 2FA enrolment check below. Before, the session-status poll on the password page got a 302 every second, the
    // JSON parse failed in the browser and each poll stacked one more "change your temporary password" message.
    if ((int)$u['must_change_pw']===1 && !in_array((string)($_GET['p']??''),['password','keepalive','session-status','csrf-token'],true)) { flash('warn',t('temporary_password_change')); redirect(app_url('password')); }
    if (!in_array((string)($_GET['p']??''),['password','keepalive','session-status','update-database'],true) && admin_2fa_enrollment_required($u)) { flash('warn',t('admin_2fa_required_message')); redirect(app_url('password')); }
    if (($u['role']??'')==='admin' && setting('admin_2fa_required','1')==='1' && empty($_SESSION['admin_2fa_unavailable_warned']) && !totp_storage_available()) { $_SESSION['admin_2fa_unavailable_warned']=1; flash('warn',t('admin_2fa_unavailable')); }
    // v1.4.0-pl1: a new installation opens the first-access wizard for admins until it is completed or skipped
    if (($u['role']??'')==='admin' && setting('setup_wizard_pending','0')==='1' && !in_array((string)($_GET['p']??''),['setup','password','keepalive','session-status','update-database','page-setup'],true)) redirect(app_url('setup'));
    if (function_exists('privacy_housekeeping_daily')) privacy_housekeeping_daily();
    // v1.5.0: online licence check (every ~30 s while in use) and full block of a revoked/suspended/offline installation
    license_online_maybe_check();
    license_block_gate($u);
    return $u;
}

/**
 * v1.2.7-pl22: admins must use two-step verification (setting admin_2fa_required, default on).
 * Only enforced when this server can actually store TOTP secrets, so an admin is never locked out.
 */
function admin_2fa_policy_active(): bool {
    $required = setting('admin_2fa_required','1')==='1';
    $storageOk = totp_storage_available();
    // F-07: the on-screen "2FA unavailable" warning only reaches whoever happens to be looking at an admin
    // screen at that moment. Also put this in the server log (throttled to at most once an hour) so it shows
    // up in monitoring/alerting even when no admin is logged in to see it.
    if ($required && !$storageOk) {
        try {
            $last = (int)setting('admin_2fa_unavailable_logged_at','0');
            if ($last <= time()-3600) {
                save_setting('admin_2fa_unavailable_logged_at',(string)time());
                error_log('[fnControl][security] admin 2FA is required by policy but cannot be enforced right now (sodium or the TOTP key storage is unavailable) -- admin sign-ins are refused until this is fixed (unless admin_2fa_fail_open is set in config.php)');
            }
        } catch (Throwable $e) { /* logging this must never block login */ }
    }
    return $required && $storageOk;
}
/** v2.2.3 (security F-03): true when an admin sign-in must be refused: 2FA is required by policy, the keys are unavailable, and config.php does not opt out. */
function admin_2fa_fail_closed_refusal(): bool {
    if (setting('admin_2fa_required','1')!=='1' || totp_storage_available()) return false;
    return empty($GLOBALS['CONFIG']['app']['admin_2fa_fail_open']);
}
/** True when this server can create/read the TOTP encryption key (sodium + storage/secrets usable). Cached per request. */
function totp_storage_available(): bool {
    if (array_key_exists('FN_TOTP_STORAGE_AVAILABLE',$GLOBALS)) return (bool)$GLOBALS['FN_TOTP_STORAGE_AVAILABLE'];
    $ok=false;
    if (extension_loaded('sodium') && function_exists('sodium_crypto_secretbox') && function_exists('totp_encryption_key')) {
        try { $ok=strlen(totp_encryption_key())===SODIUM_CRYPTO_SECRETBOX_KEYBYTES; } catch (Throwable $e) { $ok=false; }
    }
    return $GLOBALS['FN_TOTP_STORAGE_AVAILABLE']=$ok;
}
function admin_2fa_enrollment_required(array $u): bool {
    if (($u['role']??'')!=='admin' || !admin_2fa_policy_active()) return false;
    if (!array_key_exists('totp_enabled_at',$u)) {
        try { $q=db()->prepare('SELECT totp_enabled_at FROM users WHERE id=?'); $q->execute([(int)($u['id']??0)]); $u['totp_enabled_at']=$q->fetchColumn(); }
        catch (Throwable $e) { return true; /* fail closed: the 2FA state cannot be read; the admin can still reach the database update */ }
    }
    return empty($u['totp_enabled_at']);
}

function login_attempt_cleanup(): void {
    db()->exec("DELETE FROM login_attempts WHERE created_at < UTC_TIMESTAMP() - INTERVAL 30 DAY");
    try { db()->exec("DELETE FROM trusted_devices WHERE expires_at < UTC_TIMESTAMP()"); } catch (Throwable $e) { /* migration 015 may not have run yet */ }
    if (function_exists('privacy_housekeeping_daily')) privacy_housekeeping_daily(); // history clean-up at most once a day
}
function login_attempt_count(string $where, array $args): int {
    $st=db()->prepare("SELECT COUNT(*) FROM login_attempts WHERE success=0 AND created_at >= UTC_TIMESTAMP() - INTERVAL 15 MINUTE AND $where");
    $st->execute($args); return (int)$st->fetchColumn();
}
function login_block_remaining(string $where, array $args): int {
    $st=db()->prepare("SELECT MAX(UNIX_TIMESTAMP(created_at)) FROM login_attempts WHERE success=0 AND created_at >= UTC_TIMESTAMP() - INTERVAL 15 MINUTE AND $where");
    $st->execute($args); $first=$st->fetchColumn();
    return $first===false||$first===null?0:max(1,900-(time()-(int)$first));
}
function login_attempt_record(string $ip, string $login, bool $success): void {
    db()->prepare('INSERT INTO login_attempts(ip,login,success,created_at) VALUES(?,?,?,UTC_TIMESTAMP())')->execute([$ip,$login,$success?1:0]);
}
function login_security_history(string $login, string $event, string $details, string $ip): void {
    db()->prepare("INSERT INTO history(event_id,ts,user_login,sh,event_type,source,details,ip_address) VALUES(?,UTC_TIMESTAMP(),?,NULL,?,'web',?,?)")
        ->execute([uuidv4(),$login,$event,$details,history_ip_for_storage($ip)]);
}
function login_account_delay_seconds(int $failures): int {
    return min(5, max(1, $failures - 29));
}
function login_account_delay_remaining(string $login, int $delaySeconds): int {
    $st=db()->prepare('SELECT MAX(UNIX_TIMESTAMP(created_at)) FROM login_attempts WHERE success=0 AND login=? AND created_at>=UTC_TIMESTAMP()-INTERVAL 15 MINUTE');
    $st->execute([$login]);$last=$st->fetchColumn();
    if($last===false||$last===null)return 0;
    return max(0,$delaySeconds-(time()-(int)$last));
}
function login_record_threshold_events(string $ip,string $login): void {
    $pair=login_attempt_count('ip=? AND login=?',[$ip,$login]);
    if($pair===5)login_security_history($login,'Login blocked','IP/login threshold reached (5 failures in 15 minutes)',$ip);
    $ipCount=login_attempt_count('ip=?',[$ip]);
    if($ipCount===20)login_security_history($login,'Login blocked','IP threshold reached (20 failures in 15 minutes)',$ip);
    $accountCount=login_attempt_count('login=?',[$login]);
    if($accountCount===50)login_security_history($login,'Login blocked','Account threshold reached (50 failures in 15 minutes, across IPs -- possible distributed credential-stuffing attempt)',$ip);
}
function attempt_login(string $login,string $password,bool $adminOnly=false): ?string {
    $login=mb_strtolower(trim($login));
    if ($login === '' || mb_strlen($login)>64) $login=mb_substr($login,0,64);
    $ip=client_ip() ?? '0.0.0.0';
    login_attempt_cleanup();
    $pairFails=login_attempt_count('ip=? AND login=?',[$ip,$login]);
    $ipFails=login_attempt_count('ip=?',[$ip]);
    $accountFails=login_attempt_count('login=?',[$login]);
    $blockedSeconds=0;
    if ($pairFails>=5) $blockedSeconds=login_block_remaining('ip=? AND login=?',[$ip,$login]);
    if ($ipFails>=20) $blockedSeconds=max($blockedSeconds,login_block_remaining('ip=?',[$ip]));
    // F-09: the per-IP/per-pair blocks above don't stop a credential-stuffing attack spread across many IPs
    // against a single account -- before this, that case only ever got a soft delay capped at 5 seconds
    // (login_account_delay_seconds), however many thousands of attempts came in. A high account-wide failure
    // count, regardless of source IP, now gets the same 15-minute hard block the IP-based cases get.
    if ($accountFails>=50) $blockedSeconds=max($blockedSeconds,login_block_remaining('login=?',[$login]));
    if ($blockedSeconds>0) {
        return t('login_rate_blocked',['minutes'=>(string)max(1,(int)ceil($blockedSeconds/60))]);
    }
    if($accountFails>=30){
        $delay=login_account_delay_seconds($accountFails);
        $remaining=login_account_delay_remaining($login,$delay);
        if($remaining>0)return t('login_rate_delay',['seconds'=>(string)$remaining]);
    }

    $st=db()->prepare('SELECT * FROM users WHERE login=?'); $st->execute([$login]); $u=$st->fetch();
    // 2.3.0 (F-08): the dummy hash uses the current algorithm, so unknown logins take as long as known ones
    $validPassword=password_verify($password,(string)($u['password_hash']??fn_password_dummy_hash()));
    if (!$u || !(int)$u['active'] || !empty($u['deleted_at']) || !$validPassword || ($u['locked_until'] && strtotime($u['locked_until'].' UTC')>time()) || ($adminOnly && ($u['role']??'')!=='admin')) {
        login_attempt_record($ip,$login,false);
        login_record_threshold_events($ip,$login);
        $accountFailsAfter=$accountFails+1;
        if($accountFailsAfter>=30){
            $delay=login_account_delay_seconds($accountFailsAfter);
            return t('login_rate_delay',['seconds'=>(string)$delay]);
        }
        return t('wrong_login_password');
    }
    // 2.3.0 (F-08): upgrade an older hash (bcrypt cost 10) to the current algorithm while the plain password is at hand
    if (fn_password_needs_rehash((string)$u['password_hash'])) { try { db()->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([fn_password_hash($password), (int)$u['id']]); } catch (Throwable $e) { error_log('[fnControl][auth] password rehash failed: ' . $e->getMessage()); } }
    // v2.2.3 (security F-03): admin two-step verification fails closed. When the policy requires it but this server cannot
    // store or read 2FA keys (sodium missing, storage/secrets unreadable), an admin is refused instead of signed in with the
    // password alone. Escape hatch for the server operator only: 'admin_2fa_fail_open' => true under 'app' in config.php.
    if (($u['role']??'')==='admin' && admin_2fa_fail_closed_refusal()) {
        login_security_history($login,'Login refused','Admin 2FA required but 2FA keys are unavailable on this server',$ip);
        return t('admin_2fa_unavailable_login');
    }
    login_attempt_record($ip,$login,true);
    // The failure counter is cleared only when the sign-in is complete. Clearing it after the password alone let
    // wrong 2FA codes (counted in the same table) be reset by re-entering the password, so the limit was never reached.
    if (!empty($u['totp_enabled_at'])) {
        if (totp_trusted_device_valid((int)$u['id'])) { login_failures_clear($ip,$login); totp_complete_login($u,$ip); return null; }
        session_regenerate_id(true);
        $_SESSION['pending_2fa']=['user_id'=>(int)$u['id'],'started_at'=>time(),'attempts'=>0,'login'=>$login];
        return null;
    }
    login_failures_clear($ip,$login);
    totp_complete_login($u,$ip);
    return null;
}

/** Clears the failed attempts of one IP + login pair after a COMPLETE sign-in (password and, when enabled, 2FA). */
function login_failures_clear(string $ip, string $login): void
{
    db()->prepare('DELETE FROM login_attempts WHERE ip=? AND login=? AND success=0')->execute([$ip, $login]);
}

function logout_user(): void { destroy_user_session(false); redirect('login.php'); }


function permission_catalog(): array {
    return ['dashboard.view','shipments.view','shipments.create','shipments.assign_responsible','shipments.print','shipments.correct','shipments.cancel','shipments.export','loading.view','loading.confirm','loading.assign_responsible','loading.manual_entry','customers.view','customers.edit','customers.export','carriers.view','carriers.edit','carriers.export','history.view','reports.view','reports.export','admin.users','admin.settings','admin.updates','admin.database','admin.integrity','admin.page_setup'];
}
function permission_default(string $role, string $perm): bool {
    if ($role === 'admin') return true;
    if (str_starts_with($perm, 'admin.')) return false;
    // v1.9.0: FNCTRL Analytics (reports.*) is Admin-only by default -- Operator and Viewer get neither
    // view nor export unless an admin explicitly grants it per-user. This is a default, not a hard lock:
    // the licence gate in license_perm_allowed() is what cannot be bypassed by role or per-user permission
    // (it runs before any role/user permission is even consulted, see can()).
    if (str_starts_with($perm, 'reports.')) return false;
    if (str_ends_with($perm, '.export')) return false;
    // v2.2.2: choosing another user as the responsible person (new CMR) or as "Loaded by" is Admin-only by
    // default; any other role records the signed-in user unless an admin grants it (migration 028).
    if (str_ends_with($perm, '.assign_responsible')) return false;
    if ($role === 'viewer') return $perm === 'dashboard.view';
    return $role === 'operator';
}
function permission_dependencies(string $perm): array {
    if (in_array($perm, ['shipments.print','shipments.correct','shipments.cancel'], true)) return ['shipments.view'];
    if (in_array($perm, ['customers.edit','customers.export'], true)) return ['customers.view'];
    if (in_array($perm, ['carriers.edit','carriers.export'], true)) return ['carriers.view'];
    if ($perm === 'shipments.export') return ['shipments.view'];
    if ($perm === 'loading.confirm') return ['loading.view'];
    if ($perm === 'shipments.assign_responsible') return ['shipments.create'];
    if ($perm === 'loading.assign_responsible') return ['loading.confirm'];
    if ($perm === 'loading.manual_entry') return ['loading.confirm']; // 2.3.0 (F-09)
    if ($perm === 'reports.export') return ['reports.view'];
    return [];
}
function roles_all(): array {
    try { return db()->query('SELECT `key`,name_en,name_pt,name_nl,is_system FROM roles ORDER BY is_system DESC, name_en')->fetchAll(PDO::FETCH_ASSOC); }
    catch(Throwable $e) { return [['key'=>'admin','name_en'=>'Admin','name_pt'=>'Administrador','name_nl'=>'Beheerder','is_system'=>1],['key'=>'operator','name_en'=>'Operator','name_pt'=>'Operador','name_nl'=>'Operator','is_system'=>1],['key'=>'viewer','name_en'=>'Viewer','name_pt'=>'Visualizador','name_nl'=>'Kijker','is_system'=>1]]; }
}
function role_name(array $role): string { $lang=current_lang();$key=['en'=>'name_en','pt'=>'name_pt','nl'=>'name_nl'][$lang]??'name_en';return (string)($role[$key]??$role['key']??''); }
function role_label(string $key): string { foreach(roles_all() as $role)if((string)$role['key']===$key)return role_name($role);return $key; }
function role_permission_default(string $role, string $perm): bool {
    if($role==='admin')return true;
    try{$st=db()->prepare('SELECT allowed FROM role_permissions WHERE role_key=? AND perm=?');$st->execute([$role,$perm]);$v=$st->fetchColumn();if($v!==false)return (int)$v===1;}catch(Throwable $e){}
    return permission_default($role,$perm);
}
/**
 * v2.2.3 (security F-01): true when the role carries at least one admin.* permission (role matrix or default).
 * A non-admin user manager may not hand out such a role: it would give database backups, settings or updates.
 */
function role_grants_admin_permission(string $role): bool {
    if ($role === 'admin') return true;
    foreach (permission_catalog() as $perm) {
        if (str_starts_with($perm, 'admin.') && role_permission_default($role, $perm)) return true;
    }
    return false;
}
/**
 * v2.2.3 (security F-01): true when the user effectively holds at least one admin.* permission, through the role or
 * through a per-user override. A non-admin user manager may not edit, reset, re-permission or delete such a user.
 * @param array{id?:int|string,role?:string} $user
 */
function user_holds_admin_permission(array $user): bool {
    $role = (string)($user['role'] ?? '');
    if ($role === 'admin') return true;
    $overrides = [];
    try {
        $q = db()->prepare("SELECT perm,allowed FROM user_permissions WHERE user_id=? AND perm LIKE 'admin.%'");
        $q->execute([(int)($user['id'] ?? 0)]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $overrides[(string)$r['perm']] = (int)$r['allowed'] === 1;
    } catch (Throwable $e) { return true; /* fail closed: the overrides cannot be read */ }
    foreach (permission_catalog() as $perm) {
        if (!str_starts_with($perm, 'admin.')) continue;
        if ($overrides[$perm] ?? role_permission_default($role, $perm)) return true;
    }
    return false;
}
function can(string $perm): bool {
    static $cache=[];
    $u=current_user(); if(!$u)return false;
    // v1.4.0-pl6: the licence only takes permissions away (read-only, modules), for admins too
    if(!license_perm_allowed($perm))return false;
    if($u['role']==='admin')return true;
    if(!in_array($perm,permission_catalog(),true))return false;
    $uid=(int)$u['id'];
    if(!isset($cache[$uid])){
        $cache[$uid]=['role'=>[],'user'=>[]];
        try{$st=db()->prepare('SELECT perm,allowed FROM role_permissions WHERE role_key=?');$st->execute([(string)$u['role']]);foreach($st->fetchAll(PDO::FETCH_ASSOC) as $r)$cache[$uid]['role'][(string)$r['perm']]=(int)$r['allowed']===1;}catch(Throwable $e){}
        try{$st=db()->prepare('SELECT perm,allowed FROM user_permissions WHERE user_id=?');$st->execute([$uid]);foreach($st->fetchAll(PDO::FETCH_ASSOC) as $r)$cache[$uid]['user'][(string)$r['perm']]=(int)$r['allowed']===1;}catch(Throwable $e){}
    }
    $allowed=$cache[$uid]['user'][$perm]??$cache[$uid]['role'][$perm]??role_permission_default((string)$u['role'],$perm);
    if(!$allowed)return false;
    foreach(permission_dependencies($perm) as $dep)if(!can($dep))return false;
    return true;
}
function normalize_permission_selection(array $selected): array {
    $all=permission_catalog();$set=array_fill_keys(array_intersect($all,array_map('strval',$selected)),true);$changed=true;
    while($changed){$changed=false;foreach($all as $perm){$deps=permission_dependencies($perm);if(isset($set[$perm]))foreach($deps as $dep)if(!isset($set[$dep])){$set[$dep]=true;$changed=true;}if(!isset($set[$perm]))continue;}}
    foreach($all as $perm)if(!isset($set[$perm]))foreach($all as $dependent)if(in_array($perm,permission_dependencies($dependent),true))unset($set[$dependent]);
    return array_keys($set);
}
function maintenance_active(): bool {
    $flag=dirname(__DIR__,2).'/storage/updates/maintenance.flag';
    return setting('maintenance_mode','0')==='1' || is_file($flag);
}
function maintenance_message(): string { return setting('maintenance_message',''); }
function enforce_maintenance_access(): void {
    if((PHP_SAPI==='cli' && basename((string)($_SERVER['SCRIPT_NAME']??''))==='fncontrol-2fa-reset.php') || !maintenance_active() || in_array(basename((string)($_SERVER['SCRIPT_NAME']??'')),['login.php','logout.php'],true))return;
    $u=current_user();
    if($u && $u['role']==='admin')return;
    $jsonRequest=str_contains((string)($_SERVER['HTTP_ACCEPT']??''),'application/json')||!empty($_SERVER['HTTP_X_REQUESTED_WITH'])||str_starts_with((string)($_GET['p']??''),'api-')||in_array((string)($_GET['p']??''),['loading-data','loading-save'],true);
    if($jsonRequest){http_response_code(503);header('Retry-After: 60');header('Content-Type: application/json; charset=utf-8');echo json_encode(['ok'=>false,'error'=>t('maintenance_unavailable')]);exit;}
    redirect('login.php?maintenance=1');
}
/**
 * 2.3.0 (security F-14): customer review and merge are Admin-role actions. They used to be checked as the permissions
 * customers.review / customers.merge, which are not in permission_catalog() and so worked only because can() denies
 * unknown keys for everyone but Admin. The explicit check below says what is meant and cannot be opened by a catalog change.
 */
const FN_ADMIN_ROLE_ONLY = '@admin-role';
function is_admin_role_user(?array $u = null): bool { $u ??= current_user(); return is_array($u) && ($u['role'] ?? '') === 'admin' && license_perm_allowed('customers.review'); }
function require_perm(string $perm): array {
    $u=require_login();
    if ($perm === FN_ADMIN_ROLE_ONLY ? !is_admin_role_user($u) : !can($perm)) {
        http_response_code(403);
        if (str_contains((string)($_SERVER['HTTP_ACCEPT']??''),'application/json')) { header('Content-Type: application/json; charset=utf-8'); echo json_encode(['ok'=>false,'error'=>t('permission_denied')]); exit; }
        page_header(t('forbidden')); echo '<div class="alert error">'.h(t('permission_denied')).'</div>'; page_footer(); exit;
    }
    return $u;
}
