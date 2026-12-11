# 04 — Session and cookies (fnCtrl 2.12.0, commit 1382fd72c8dfc311bce74d32a9eb91291c5484f5)

Evidence: `evidence/04-session-probe.txt` (live, harness), script `evidence/session_probe.py`.
Every "OK" below is challenged again in 10-refutacao.md.

| # | Question | Result | Status | Evidence |
|---|---|---|---|---|
| S-1 | How is the session id generated? | PHP's native session module (`session_start()` app/core/bootstrap.php:108-110). No custom id generator. Entropy comes from php.ini: harness PHP 8.3 = `session.sid_length=26`, `sid_bits_per_character=5` → 130 bits, observed ids 26 chars `[a-z0-9]`. PHP 8.4+ deprecates these two ini settings and defaults to 32 chars × 4 bits = 128 bits. **Production (PHP 8.5) value NOT VERIFIED.** | VERIFIED (harness) / NOT VERIFIED (prod) | 00-base.txt php-fpm -i; probe §1 |
| S-2 | Strict mode (uninitialised ids refused)? | `ini_set('session.use_strict_mode','1')` app/core/bootstrap.php:89, before `session_start()`. Live: a planted id `attackerchosen…` was replaced by a new server id. | VERIFIED | probe §2 |
| S-3 | Regenerate on login? | Yes. `session_regenerate_id(true)` in `totp_complete_login()` app/core/totp.php:224 (every successful sign-in path ends there), also before the 2FA step app/core/auth.php:460, and after an own password change app/core/auth.php:197-207. Live: id changed at login (`changed=True`). | VERIFIED | probe §1 |
| S-4 | Regenerate on logout? | Not regenerated; the session is **destroyed**: `user_sessions` row deleted (app/core/auth.php:41-46), `$_SESSION=[]`, cookie expired (auth.php:48-54), `session_destroy()` (auth.php:55-57). The next request gets a fresh id (strict mode). | VERIFIED | probe §3: `Set-Cookie: __Host-fnc=deleted` |
| S-5 | Session invalidated on the server at logout? | Yes. Old id replayed after logout → 302 to login. | VERIFIED | probe §3 |
| S-6 | Logout protected against CSRF / GET? | Yes. GET → 405 (public/logout.php:5), POST without token → 419 (public/logout.php:6); session still valid afterwards. | VERIFIED | probe §4 |
| S-7 | Fixation protection? | Strict mode + regenerate at login. Live: (a) unknown planted id refused; (b) a *valid* anonymous id planted in the victim's browser is replaced at login and the attacker's copy only reaches the login page. | VERIFIED | probe §2 |
| S-8 | Cookie Secure / HttpOnly / SameSite? | `__Host-fnc=…; path=/; secure; HttpOnly; SameSite=Lax` (app/core/bootstrap.php:90, 104-106). `__Host-` prefix forces Secure + Path=/ + no Domain in the browser. Trusted-device cookie `__Host-fnc_td`: Secure, HttpOnly, SameSite=Lax, 30 days, 256-bit random, stored as SHA-256 (app/core/totp.php:196-205). | VERIFIED (raw headers) | probe §1; 00-base.txt login.php headers |
| S-9 | Lifetime | Cookie lifetime 0 (browser session). Server-side idle limit `session_idle_minutes` (default 60, 5-480) and absolute limit `session_max_hours` (default 12, 1-24), app/core/settings_values.php:14-19, enforced in `enforce_session_lifetime()` app/core/auth.php:82-116 on every request. `session.gc_maxlifetime` set to the larger of both (bootstrap.php:103). Live: `last_activity` aged 3700 s → 302 `login.php?expired=1`. | VERIFIED (idle) / absolute limit: code only | probe §6 |
| S-10 | Server-side revocation (deactivated user, temporary password, password change) | Every session is registered in `user_sessions` (SHA-256 of the id, app/core/auth.php:118-122) and checked per request (auth.php:127-195). Deleting the rows (deactivate app/actions/users.php:121, temporary password :197, delete :224) ends the session: live 302 `session_revoked=1`. | VERIFIED | probe §5 |
| S-11 | DB failure during the revocation check | Fails closed (503) except when the table does not exist yet (migration pending), app/core/auth.php:177-194. | code only (NOT VERIFIED live) | — |
| S-12 | CSRF token bound to session | 256-bit token in `$_SESSION['_csrf']`, compared with `hash_equals` (app/core/helpers.php:160-205), cleared at login (app/core/totp.php:225). Same token for the whole session (no per-form rotation). | VERIFIED (code + 419 answers) | 03 matrix, probe §4 |

## Findings

* **SES-01 (LOW)** — Admin sessions are exempt from the global session-version revocation used by maintenance
  (`$u['role'] !== 'admin'` app/core/auth.php:144, 154). By design (admins keep working during maintenance), but an
  admin session cannot be ended by the "log everyone out" switch; only by deleting `user_sessions` rows / password change.
* **SES-02 (LOW, NOT VERIFIED)** — Session files are stored where php.ini says (`session.save_path`; harness
  `/var/lib/php/sessions`). The app does not set its own save path. On a shared server the isolation of session files
  between sites depends on CloudPanel's per-site PHP-FPM configuration, which was not inspected.
* **SES-03 (INFO)** — SameSite=Lax (not Strict): top-level cross-site GET navigations carry the session. No state-changing
  GET was found (every write route requires POST + CSRF, see 05-entrada.md CSRF section), so Lax is sufficient today.

## NOT VERIFIED
* Production php.ini session settings (sid length/bits on PHP 8.5, save_path, gc probability).
* Behaviour behind Cloudflare (cookies pass through unchanged is assumed, not tested).
* Absolute session limit (12 h) live; the 2FA pending-step timeout (300 s, public/index.php:28-35) live.
