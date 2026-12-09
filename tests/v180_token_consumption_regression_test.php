<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
/*
 * 2026-11-25: regression test for the critical idempotency race identified in the release-readiness
 * audit of commit c334de5 ("fix(shipments): trust syntactically valid create_token without session
 * gate"). That commit fixed TOKEN MINTING at the top of app/views/new.php (lines ~31-36) but left
 * TOKEN USAGE in the POST handler (originally lines 69-72) unfixed. The usage code required the
 * posted token to still be a key in $_SESSION['_shipment_create_tokens'], AND unset() that key the
 * instant it was used. PHP's default session handler holds an exclusive file lock on the session for
 * a request's whole duration, so two requests sharing one session do not race on $_SESSION -- they
 * run strictly one after another. The first of two near-simultaneous same-token submissions therefore
 * always finished first, removed the token, and released the lock; the second then found the token
 * gone, resolved $sessionToken to null, and called save_shipment($_POST, null, null) -- i.e. with NO
 * token at all, which shipment_claim_attempt_in_transaction() deliberately treats like a caller that
 * never asked for idempotency and lets through unconditionally. On staging this produced two real
 * shipments (NL2611M0002, NL2611M0003) for one shipment_create_attempts row.
 *
 * Fix (this commit): the unset() is removed. The session-presence check still decides PROVENANCE
 * (reject a token this session never issued), but no longer decides SINGLE USE -- single use is left
 * entirely to the atomic UNIQUE KEY claim inside save_shipment()'s own GET_LOCK()+transaction, which
 * was already correct and is unchanged here.
 *
 * WHAT THIS FILE DOES AND DOES NOT PROVE:
 *   - Scenarios 1-5, 7-8 below execute the ACTUAL token-resolution expression from
 *     app/views/new.php (extracted by regex from the live file, not hand-copied, so this test fails
 *     loudly if that expression is ever edited without updating this file) against a real, transactional
 *     SQLite-backed save_shipment(), simulating the exact sequential-due-to-session-locking execution
 *     order PHP itself guarantees. This proves the logic bug is fixed and does not regress.
 *   - Scenario 6 (cross-session rejection) runs the same extracted expression against a session that
 *     never received the token.
 *   - None of this is a substitute for a real test against two independent, genuinely concurrent
 *     MariaDB connections -- SQLite has only one connection in this process and cannot demonstrate
 *     GET_LOCK() contention at all. Scenario "MDB-1" below is that real test: it is SKIPPED here
 *     (this environment has no config.php / MariaDB reachable), and is meant to be run against a real
 *     staging database as its own step -- see the release remediation report for that run's evidence
 *     (connection ids, shipment counts, ledger state). A PASS on scenarios 1-8 below is not evidence
 *     of concurrent-connection correctness; only MDB-1's own run, against a real database, is.
 */
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL') . " $name\n";
    if (!$ok) {
        $fail++;
    }
}
if (!extension_loaded('pdo_sqlite')) {
    echo "SKIP v180_token_consumption_regression (pdo_sqlite not available)\n";
    exit(0);
}

require $root . '/tests/_fn_shipment_sqlite_shim.php';
function current_user(): ?array
{
    return $GLOBALS['FN_TEST_ACTOR'] ?? ['login' => 'joao', 'role' => 'operator'];
}
function db(): PDO
{
    return $GLOBALS['pdo'];
}
$T = require $root . '/lang/en.php';
require $root . '/app/core/helpers.php';
require $root . '/app/core/customer_quality.php';
require $root . '/app/core/references.php';
require $root . '/app/core/shipments.php';

// ---------------------------------------------------------------------------------------------------
// Extract the live token-resolution-AND-submission block straight from app/views/new.php, instead of
// hand-copying it, so this test fails for the RIGHT reason -- actually re-executing whatever the file
// currently does to $_SESSION, including any session mutation after save_shipment() -- rather than
// drifting into a hand-written reimplementation that could silently stop matching production.
// ---------------------------------------------------------------------------------------------------
$viewCode = (string)src_file($root . '/app/views/new.php');
check('0. (static) session-ownership (provenance) check is still present in new.php', src_has($viewCode, 'isset(to_arr($_SESSION[\'_shipment_create_tokens\'] ?? null)[$postedToken])'));
if (!preg_match(
    '/' . src_code_regex('$postedToken=to_str($_POST[\'create_token\']??\'\');')
    . '\s*' . src_code_regex('$sessionToken=($edit===\'\'&&isset(to_arr($_SESSION[\'_shipment_create_tokens\'] ?? null)[$postedToken]))?$postedToken:null;')
    . '\s*' . src_code_regex('$sh=save_shipment($_POST,$edit!==\'\'?$edit:null,$sessionToken);')
    . '(\s*' . src_code_regex('if($sessionToken!==null)unset($_SESSION[\'_shipment_create_tokens\'][$sessionToken]);') . '[^\n]*)?/',
    $viewCode,
    $m
)) {
    echo "FAIL could not extract the token-resolution-and-submission block from app/views/new.php -- aborting\n";
    exit(1);
}
$submitExprSrc = $m[0];
check('0. (static) the destructive consume-on-use unset() is gone from new.php', !isset($m[1]) || $m[1] === '');

/**
 * Runs the extracted new.php block (token resolution through save_shipment(), and whatever it does to
 * $_SESSION afterwards) inside a tightly scoped function. $_SESSION is NOT reset between calls -- the
 * caller passes it by reference and this function mutates it in place -- so running this twice in a
 * row faithfully reproduces two real HTTP requests sharing one PHP session, in the exact order PHP's
 * own session file-locking guarantees (strictly sequential, never interleaved). This is the exact
 * production code, not a reimplementation: if that code is ever rewritten to reintroduce the old
 * consume-on-use bug (or any other session mutation), this harness reintroduces it too.
 */
function fn_run_create_submission(string $exprSrc, array &$session, array $post, string $edit): array
{
    $prevSession = $_SESSION ?? null;
    $prevPost = $_POST ?? null;
    $_SESSION = $session;
    $_POST = $post;
    try {
        $fn = eval('return function(string $edit) { ' . $exprSrc . ' return [$sessionToken, $sh]; };');
        [$sessionToken, $sh] = $fn($edit);
        return ['sessionToken' => $sessionToken, 'sh' => $sh];
    } finally {
        $session = $_SESSION; // propagate whatever the real code did to the session back to the caller,
        // even on a thrown exception (a real request's session write still happens)
        if ($prevSession === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $prevSession;
        }
        if ($prevPost === null) {
            unset($_POST);
        } else {
            $_POST = $prevPost;
        }
    }
}

/** Minimal valid new-shipment payload. */
function fn_base_payload(array $overrides = []): array
{
    return array_merge([
        'company' => 'Acme Logistics BV', 'street' => 'Teststraat 1', 'postcode_city' => '1234 AB - Eindhoven',
        'country' => 'Netherlands', 'country_iso' => 'NL', 'pallets' => '2', 'ctn' => '10', 'gross_kg' => '100.00',
        'cmr_date' => '2026-11-25', 'po' => [],
    ], $overrides);
}

// ---------------------------------------------------------------------------------------------------
// Scenarios 1-4, 7-8 -- the exact staging failure: two requests sharing one session, posting the SAME
// token, resolved one after another (as PHP's session-file-lock guarantees in reality).
// ---------------------------------------------------------------------------------------------------
$GLOBALS['pdo'] = fn_build_test_db(true);
// Reference mode (not free/sequential): the CRN-already-owned-by-another-SH conflict used by the
// failure-before-commit scenario below only applies to refs classified ref_type='crn', which
// free/sequential mode (no learned pattern) never produces -- same reasoning as the existing
// v180_shipment_create_idempotency_test.php suite's shared setup block.
$inf0 = ref_infer(['2611NNR380101', '2611NNR380102', '2612NNR390103'], 2026);
$GLOBALS['pdo']->prepare("INSERT INTO settings(setting_key,setting_value) VALUES('ref_config',?)")->execute([(string)json_encode(['mode' => 'reference', 'segments' => $inf0['segments'], 'extra' => true, 'examples' => []])]);

$token = bin2hex(random_bytes(16));
$session = ['_shipment_create_tokens' => [$token => time()]];
$post1 = fn_base_payload(['crn' => [1 => '2611NNR380111'], 'create_token' => $token]);

// "Request 1" (the one that wins the race in the old, buggy code too). Runs the REAL new.php block,
// including the real save_shipment() call and whatever it then does to $_SESSION -- $session is
// mutated in place, exactly as the real $_SESSION would be between two real sequential requests.
$r1 = fn_run_create_submission($submitExprSrc, $session, $post1, '');
check('1. request 1 resolves the posted token (session actually issued it)', $r1['sessionToken'] === $token);
$sh1 = $r1['sh'];
check('1/2. request 1: creates exactly one shipment', $sh1 !== '' && fn_count($GLOBALS['pdo'], 'shipments') === 1);
$row1 = $GLOBALS['pdo']->query("SELECT status,sh FROM shipment_create_attempts WHERE token='$token'")->fetch();
check('3. request 1: exactly one completed (done) idempotency record, with the real sh', $row1 && $row1['status'] === 'done' && $row1['sh'] === $sh1);

// "Request 2" -- same token, same (now possibly-mutated-by-request-1) $session array. This is the
// exact staging failure: under the OLD code, request 1 would have unset() the token from $session
// above, so this request would resolve $sessionToken to null here and slip through with no
// idempotency protection at all, creating a second real shipment. Under the fix, $session is
// untouched by a successful resolution/claim, so this correctly replays instead.
$post2 = fn_base_payload(['crn' => [1 => '2611NNR380112'], 'create_token' => $token]);
$r2 = fn_run_create_submission($submitExprSrc, $session, $post2, '');
check('4. (the actual regression) request 2 STILL resolves the same token -- not silently dropped to null by request 1 having used it', $r2['sessionToken'] === $token);
check('4. request 2 with the SAME token: does NOT create a second shipment -- replays request 1\'s sh', $r2['sh'] === $sh1 && fn_count($GLOBALS['pdo'], 'shipments') === 1);
$row2 = $GLOBALS['pdo']->query("SELECT COUNT(*) FROM shipment_create_attempts WHERE token='$token'")->fetchColumn();
check('4. still exactly one idempotency record for this token (no duplicate row either)', (int)$row2 === 1);

// Scenario 7/8 -- a THIRD, later resubmission (e.g. user hits back/refresh) after successful
// completion, same token, same session: must still not create another shipment.
$post3 = fn_base_payload(['crn' => [1 => '2611NNR380113'], 'create_token' => $token]);
$r3 = fn_run_create_submission($submitExprSrc, $session, $post3, '');
check('7/8. retry after successful completion: does not create another shipment', $r3['sh'] === $sh1 && fn_count($GLOBALS['pdo'], 'shipments') === 1);

// ---------------------------------------------------------------------------------------------------
// Scenario 6 -- a token from another session must be rejected (never resolved, never passed through).
// ---------------------------------------------------------------------------------------------------
$foreignToken = bin2hex(random_bytes(16));
$sessionB = ['_shipment_create_tokens' => []]; // sessionB never issued $foreignToken
$postForeign = fn_base_payload(['crn' => [1 => '2611NNR380114'], 'create_token' => $foreignToken]);
$rForeign = fn_run_create_submission($submitExprSrc, $sessionB, $postForeign, '');
check('6. a token from another session resolves to null (rejected, not honoured)', $rForeign['sessionToken'] === null);
check('6. the resulting call (no token) still creates a normal shipment, but with no idempotency guard claimed for it', $rForeign['sh'] !== '' && (int)$GLOBALS['pdo']->query("SELECT COUNT(*) FROM shipment_create_attempts WHERE token='$foreignToken'")->fetchColumn() === 0);

// ---------------------------------------------------------------------------------------------------
// Scenario "failure before commit" -- claim succeeds, the shipment write itself fails (CRN already
// owned by sh1 above) before COMMIT. Must not leave a completed record or partial shipment, and a
// later valid retry with the same token must work (covers both remaining mandatory scenarios).
// ---------------------------------------------------------------------------------------------------
$tokenFail = bin2hex(random_bytes(16));
$sessionFail = ['_shipment_create_tokens' => [$tokenFail => time()]];
$postFail = fn_base_payload(['crn' => [1 => '2611NNR380111'], 'create_token' => $tokenFail]); // same CRN as sh1 above -> conflict
$threw = null;
try {
    fn_run_create_submission($submitExprSrc, $sessionFail, $postFail, '');
} catch (Throwable $e) {
    $threw = $e;
}
check('failure before commit: throws, no new shipment created', $threw !== null && fn_count($GLOBALS['pdo'], 'shipments') === 2);
$rowFail = $GLOBALS['pdo']->query("SELECT status FROM shipment_create_attempts WHERE token='$tokenFail'")->fetch();
check('failure before commit: no completed (done) record left behind for this token', $rowFail && $rowFail['status'] === 'failed');

$postRetry = fn_base_payload(['crn' => [1 => '2611NNR380115'], 'create_token' => $tokenFail]);
$rRetry = fn_run_create_submission($submitExprSrc, $sessionFail, $postRetry, '');
check('subsequent valid retry with the same (still-session-registered) token: resolves and behaves correctly', $rRetry['sessionToken'] === $tokenFail);
check('subsequent valid retry: creates a genuine new shipment and records it done', $rRetry['sh'] !== '' && fn_count($GLOBALS['pdo'], 'shipments') === 3);

// ---------------------------------------------------------------------------------------------------
// Scenario MDB-1 -- real concurrency, two INDEPENDENT MariaDB connections. SQLite (used everywhere
// above) has exactly one connection in one process and cannot exercise GET_LOCK() contention at all,
// so this is a genuinely different test, not a stronger version of the ones above. It only runs when
// a real MariaDB config.php is present and reachable (never fabricated, never assumed); otherwise it
// is explicitly SKIPPED, same convention as this suite's own pdo_sqlite guard at the top of this file.
// The authoritative run of this scenario is against the staging database as its own documented step;
// see the release remediation report for that run's connection ids, request ids, and ledger evidence.
// ---------------------------------------------------------------------------------------------------
if (!is_file($root . '/config.php')) {
    echo "SKIP MDB-1 real-concurrency test (no config.php in this environment -- run against staging instead)\n";
} else {
    $workerSrc = <<<'PHP'
<?php
declare(strict_types=1);
$root = %s; $token = %s; $crn = %s;
$GLOBALS['CONFIG'] = require $root . '/config.php'; // config.php only returns the array; the real
                                                      // bootstrap assigns it, which this worker must
                                                      // replicate itself since it bootstraps nothing else
require $root . '/app/core/db.php';
require $root . '/lang/en.php';
// Non-admin, like this file's own default actor (see line ~44): resolve_shipment_responsible()
// only does an active-user DB lookup for an admin actor, and 'regression-test' is a synthetic
// login that doesn't exist in any real environment's users table, so an admin role here would
// throw err_responsible_invalid against a real database (SQLite-shimmed runs never caught this).
function current_user(): ?array { return ['login' => 'regression-test', 'role' => 'operator']; }
require $root . '/app/core/helpers.php';
require $root . '/app/core/customer_quality.php';
require $root . '/app/core/references.php';
require $root . '/app/core/shipments.php';
$pdo = db(); // this process's OWN, independent MariaDB connection
echo 'PID:' . getmypid() . ':CONN:' . (string)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn() . "\n";
try {
    $sh = save_shipment(['company' => 'MDB1 Regression BV', 'street' => 'Teststraat 1', 'postcode_city' => '1234 AB - Eindhoven', 'country' => 'Netherlands', 'country_iso' => 'NL', 'pallets' => '1', 'ctn' => '1', 'gross_kg' => '10.00', 'cmr_date' => '2026-11-25', 'po' => [], 'crn' => [1 => $crn]], null, $token);
    echo 'SH:' . $sh . "\n";
} catch (Throwable $e) {
    echo 'ERR:' . get_class($e) . ':' . $e->getMessage() . "\n";
}
PHP;
    $tokenMdb = bin2hex(random_bytes(16));
    $tmpA = $root . '/tests/_fn_v180_mdb1_a.php';
    $tmpB = $root . '/tests/_fn_v180_mdb1_b.php';
    file_put_contents($tmpA, sprintf($workerSrc, var_export($root, true), var_export($tokenMdb, true), var_export('MDB1REG0001', true)));
    file_put_contents($tmpB, sprintf($workerSrc, var_export($root, true), var_export($tokenMdb, true), var_export('MDB1REG0002', true)));
    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $procA = proc_open(PHP_BINARY . ' ' . escapeshellarg($tmpA), $descriptors, $pipesA);
    $procB = proc_open(PHP_BINARY . ' ' . escapeshellarg($tmpB), $descriptors, $pipesB);
    $outA = stream_get_contents($pipesA[1]);
    $errA = stream_get_contents($pipesA[2]);
    $outB = stream_get_contents($pipesB[1]);
    $errB = stream_get_contents($pipesB[2]);
    foreach ($pipesA as $p) {
        fclose($p);
    } foreach ($pipesB as $p) {
        fclose($p);
    }
    proc_close($procA);
    proc_close($procB);
    @unlink($tmpA);
    @unlink($tmpB);
    echo "MDB-1 worker A: $outA";
    if ($errA !== '') {
        echo "MDB-1 worker A STDERR: $errA";
    }
    echo "MDB-1 worker B: $outB";
    if ($errB !== '') {
        echo "MDB-1 worker B STDERR: $errB";
    }
    preg_match('/CONN:(\d+)/', $outA, $connA);
    preg_match('/CONN:(\d+)/', $outB, $connB);
    check('MDB-1. the two workers used two DIFFERENT MariaDB connection ids (genuine independent connections)', isset($connA[1], $connB[1]) && $connA[1] !== $connB[1]);
    // Build this check's own MariaDB connection directly from config.php's returned array, WITHOUT
    // requiring app/core/db.php: this process already defined its own db() above (the SQLite shim
    // used by the scenarios earlier in this file), and PHP cannot redeclare a function, so calling
    // the real db() here is not possible in-process -- only in the separate worker processes above.
    $realDbConfig = require $root . '/config.php';
    $c = $realDbConfig['db'];
    $pdoCheck = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $c['host'], (int)$c['port'], $c['name'], $c['charset'] ?? 'utf8mb4'),
        $c['user'],
        $c['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $n = (int)$pdoCheck->query("SELECT COUNT(*) FROM shipments WHERE company='MDB1 Regression BV'")->fetchColumn();
    check('MDB-1. exactly one real shipment created for the shared token, despite two independent concurrent connections', $n === 1);
    $ledger = (int)$pdoCheck->query("SELECT COUNT(*) FROM shipment_create_attempts WHERE token='$tokenMdb' AND status='done'")->fetchColumn();
    check('MDB-1. exactly one completed idempotency ledger record for the shared token', $ledger === 1);
}

exit($fail ? 1 : 0);
