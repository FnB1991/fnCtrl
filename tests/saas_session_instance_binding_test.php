<?php
declare(strict_types=1);
/*
 * SaaS foundation: a signed-in session is bound to the installation that minted it (install_fingerprint from
 * config app.app_secret). On the hosted model this stops a session file from one instance being served on
 * another. Backward compatible: unconfigured installs and legacy (unstamped) sessions keep today's behaviour.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
require dirname(__DIR__) . '/app/core/helpers.php';
require dirname(__DIR__) . '/app/core/auth.php';

$failed = 0;
function check(string $name, bool $cond): void { global $failed; printf("%s %s\n", $cond ? 'PASS' : 'FAIL', $name); if (!$cond) $failed++; }

$secretA = str_repeat('a', 64);
$secretB = str_repeat('b', 64);

// Fingerprint shape, and that two installs get different fingerprints.
$GLOBALS['CONFIG'] = ['app' => ['app_secret' => $secretB]]; $fpB = install_fingerprint();
$GLOBALS['CONFIG'] = ['app' => ['app_secret' => $secretA]]; $fpA = install_fingerprint();
check('fingerprint is 64 hex chars', (bool)preg_match('/^[0-9a-f]{64}$/', $fpA));
check('different secrets give different fingerprints', $fpA !== $fpB && $fpB !== '');

// 1. Matching stamp (same install): session kept.
$_SESSION = ['uid' => 7, 'install_fp' => $fpA];
enforce_session_instance();
check('matching stamp keeps the session', ($_SESSION['uid'] ?? null) === 7);

// 2. Foreign stamp (session minted on install B, loaded on install A): dropped entirely.
$_SESSION = ['uid' => 7, 'install_fp' => $fpB, 'lang' => 'en'];
enforce_session_instance();
check('foreign stamp drops the uid', empty($_SESSION['uid']));
check('foreign session is fully cleared', $_SESSION === []);

// 3. Legacy session with no stamp on a configured install: adopts the current stamp, stays logged in.
$_SESSION = ['uid' => 7];
enforce_session_instance();
check('legacy session adopts the current stamp', ($_SESSION['install_fp'] ?? null) === $fpA);
check('legacy session stays logged in', ($_SESSION['uid'] ?? null) === 7);

// 4. Unconfigured install (no real secret yet): no binding, nothing is dropped.
$GLOBALS['CONFIG'] = ['app' => ['app_secret' => 'short']];
check('no fingerprint without a real secret', install_fingerprint() === '');
$_SESSION = ['uid' => 7, 'install_fp' => 'anything'];
enforce_session_instance();
check('unconfigured install never drops a session', ($_SESSION['uid'] ?? null) === 7);

// 5. No user signed in: a no-op.
$GLOBALS['CONFIG'] = ['app' => ['app_secret' => $secretA]];
$_SESSION = [];
enforce_session_instance();
check('no signed-in user is a no-op', $_SESSION === []);

exit($failed > 0 ? 1 : 0);
