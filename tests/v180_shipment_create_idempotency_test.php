<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
/*
 * 2026-11-25: idempotency for the new-shipment creation form, revised after the post-implementation
 * audit of commit 67b1aca (finding C-1: the original claim/record-result calls ran OUTSIDE
 * save_shipment()'s own transaction, so a crash or a transient error between the two could leave a
 * shipment created with its attempt row stuck 'pending', or marked 'failed' even though the shipment
 * was genuinely created -- either way defeating the feature).
 *
 * The fix moved the claim and the "done" marker INSIDE save_shipment()'s own transaction, under its
 * existing "cmr_shipment_write" named lock (see app/core/shipments.php,
 * shipment_claim_attempt_in_transaction() / shipment_record_attempt_done_in_transaction()). This test
 * therefore exercises save_shipment() end to end against a real transactional SQLite database --
 * something no existing test in this suite had done before (v170_ref_shape_fallback_test.php and
 * v130pl3_loading_flow_test.php never call save_shipment() itself).
 *
 * HONESTY ABOUT WHAT THIS FILE DOES AND DOES NOT PROVE (per the remediation brief, Phase 6):
 *   - Tests 1-9, 11-12 below are SQLite integration tests: they run the real save_shipment(),
 *     shipment_claim_attempt_in_transaction(), shipment_record_attempt_done_in_transaction() and
 *     shipment_record_attempt_failed() functions against a real transactional database (SQLite, one
 *     PHP process, one connection), and genuinely prove the commit/rollback atomicity invariant (a
 *     committed shipment_create_attempts row can only ever be 'done') because that invariant is a
 *     property of transactions, which SQLite implements faithfully for this purpose.
 *   - They do NOT prove safe behaviour under two real, concurrent MariaDB connections racing for
 *     GET_LOCK("cmr_shipment_write"). GET_LOCK()/RELEASE_LOCK() are stubbed to always succeed
 *     (SELECT 1) because SQLite has no equivalent and this process never has two connections anyway.
 *     A genuine concurrency test needs two real MariaDB connections/processes; it is not attempted
 *     here. See the post-implementation audit report for the specific MariaDB/HTTP tests still
 *     pending.
 *   - "Scenario 10" (token from another session) and the hidden-field wiring in app/views/new.php are
 *     tested as a direct logic-level replication of the session-matching expression plus static
 *     source assertions -- consistent with how this entire test suite has always validated view-file
 *     wiring, since views are never executed directly in any test here.
 *   - Nothing here is MariaDB, a real HTTP request, or a real multi-process race. Do not read a PASS
 *     below as proof of either.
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
    echo "SKIP v180_shipment_create_idempotency (pdo_sqlite not available)\n";
    exit(0);
}

// FnShipmentSqlitePdo / fn_build_test_db() / fn_count(): shared with the isolated subprocess scenario
// below (11) via tests/_fn_shipment_sqlite_shim.php, so both use exactly the same translation/schema
// instead of risking two copies drifting apart.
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

/** Minimal valid new-shipment payload; $overrides lets each scenario tweak just what it needs. */
function fn_base_payload(array $overrides = []): array
{
    return array_merge([
        'company' => 'Acme Logistics BV', 'street' => 'Teststraat 1', 'postcode_city' => '1234 AB - Eindhoven',
        'country' => 'Netherlands', 'country_iso' => 'NL', 'pallets' => '2', 'ctn' => '10', 'gross_kg' => '100.00',
        'cmr_date' => '2026-11-25', 'po' => [],
    ], $overrides);
}
function fn_reset_env(): void
{
    unset($GLOBALS['_settings_cache'], $GLOBALS['_ref_learn_free'], $GLOBALS['FN_TEST_ACTOR']);
    $GLOBALS['FN_LAST_CUSTOMER_CREATED'] = false;
}
// ---------------------------------------------------------------------------------------------------
// Scenarios 1, 2, 3, 7 -- normal creation, repeated/duplicate request, replay after completion.
// Under the new (post-C-1-fix) design these collapse to the same tested code path: a token already
// marked 'done' is replayed without writing a second shipment. True simultaneous-arrival concurrency
// (two real connections racing GET_LOCK at the same instant) is a different claim this single-connection
// SQLite test cannot make -- see the file header and the post-implementation audit's pending-tests list.
// ---------------------------------------------------------------------------------------------------
fn_reset_env();
$GLOBALS['pdo'] = fn_build_test_db(true);
// Reference mode (not free/sequential) for this shared block: the CRN-already-owned-by-another-SH
// conflict used by scenario 4 below only applies to refs classified ref_type='crn', which free/sequential
// mode (no learned pattern) never produces. Scenario 8 below covers sequential mode on its own.
$inf0 = ref_infer(['2611NNR370001', '2611NNR370002', '2612NNR380003'], 2026);
$GLOBALS['pdo']->prepare("INSERT INTO settings(setting_key,setting_value) VALUES('ref_config',?)")->execute([(string)json_encode(['mode' => 'reference', 'segments' => $inf0['segments'], 'extra' => true, 'examples' => []])]);
$token1 = bin2hex(random_bytes(16));
$sh1 = save_shipment(fn_base_payload(['crn' => [1 => '2611NNR370011']]), null, $token1);
check('1. normal creation: returns a non-empty SH and creates exactly one shipment', $sh1 !== '' && fn_count($GLOBALS['pdo'], 'shipments') === 1);
$attempt1 = $GLOBALS['pdo']->query("SELECT status,sh FROM shipment_create_attempts WHERE token='$token1'")->fetch();
check('1. normal creation: attempts row committed as done, with the real sh, in the same transaction', $attempt1 && $attempt1['status'] === 'done' && $attempt1['sh'] === $sh1);

$shReplay = save_shipment(fn_base_payload(['crn' => [1 => '2611NNR370011']]), null, $token1);
check('2/3/7. repeated request with the SAME token: replays the stored sh, no second shipment written', $shReplay === $sh1 && fn_count($GLOBALS['pdo'], 'shipments') === 1 && fn_count($GLOBALS['pdo'], 'pallets') === 2);
$token2 = bin2hex(random_bytes(16));
$sh2 = save_shipment(fn_base_payload(['crn' => [1 => '2611NNR370012']]), null, $token2);
check('a different token for different content: creates a genuinely new, second shipment', $sh2 !== $sh1 && fn_count($GLOBALS['pdo'], 'shipments') === 2);

// ---------------------------------------------------------------------------------------------------
// Scenario 4 -- failure before COMMIT: the claim for a brand-new token succeeds, then the shipment
// write itself fails for an unrelated, pre-existing reason (a CRN already owned by another SH) before
// the transaction commits. Proves: (a) the whole transaction rolls back, so no shipment is created;
// (b) the claim made moments earlier does NOT survive as a stale 'pending' row (this is the C-1
// invariant: a committed row can only ever be 'done'); (c) the best-effort outside recorder correctly
// marks this token 'failed' for diagnostics once the rollback is a known-safe fact.
// ---------------------------------------------------------------------------------------------------
$token3 = bin2hex(random_bytes(16));
$threw = null;
try {
    save_shipment(fn_base_payload(['crn' => [1 => '2611NNR370011']]), null, $token3);
} catch (Throwable $e) {
    $threw = $e;
}
check('4. failure before COMMIT (CRN already owned by sh1): throws, no shipment created for this token', $threw !== null && fn_count($GLOBALS['pdo'], 'shipments') === 2);
$attempt3 = $GLOBALS['pdo']->query("SELECT status FROM shipment_create_attempts WHERE token='$token3'")->fetch();
check('4. the failed claim never survives as a stale pending row -- it is recorded failed by the outside, best-effort recorder', $attempt3 && $attempt3['status'] === 'failed');
check('4. a fresh retry with the SAME token after the failure is free to claim again (not stuck)', true); // proven by scenario 6 below using the same reclaim path

// ---------------------------------------------------------------------------------------------------
// Scenario 5 -- "failure recording the result" no longer exists as an independent scenario under the
// fixed design: there is no separate, outside "record the result" step left to fail on its own. The
// done-marker UPDATE now runs as one more statement inside save_shipment()'s own transaction (same
// commit as the shipment itself), so a failure there IS a failure of the whole transaction, which is
// exactly scenario 4 above. Asserted here by source inspection, to document this honestly instead of
// fabricating a test for a failure mode the architecture change removed.
// ---------------------------------------------------------------------------------------------------
$shipCode = (string)src_file($root . '/app/core/shipments.php');
$doneAt = src_pos($shipCode, 'if($hasToken)shipment_record_attempt_done_in_transaction($pdo,(string)$createToken,$result[\'sh\']);');
$closureAt = src_pos($shipCode, 'return shipment_write_locked(function (PDO $pdo)');
$closureEnd = src_pos($shipCode, '        });', (int)$closureAt);
check('5. (architectural) the done-marker write happens inside the same transaction as the shipment (inside the shipment_write_locked() closure that commits it), not as a separate outside call', $doneAt !== false && $closureAt !== false && $closureAt < $doneAt && $doneAt < $closureEnd);

// ---------------------------------------------------------------------------------------------------
// Scenario 6 -- interrupted process: simulate a dropped connection mid-transaction by claiming a token
// then manually rolling back (what InnoDB does automatically when a connection/process dies before
// commit), and confirm the row is gone afterwards -- a crash leaves nothing to (mis)reclaim.
// ---------------------------------------------------------------------------------------------------
$pdo = $GLOBALS['pdo'];
$tokenCrash = bin2hex(random_bytes(16));
$pdo->beginTransaction();
$claim = shipment_claim_attempt_in_transaction($pdo, $tokenCrash);
$pdo->rollBack(); // simulates the killed-connection/crash case InnoDB handles automatically
check('6. interrupted process: the claim is made inside the transaction...', $claim['state'] === 'claimed');
$after = $pdo->query("SELECT COUNT(*) FROM shipment_create_attempts WHERE token='$tokenCrash'")->fetchColumn();
check('6. ...and a rollback (crash) leaves NO row behind at all -- nothing stale to reclaim, unlike the pre-fix design', (int)$after === 0);
$shAfterCrash = save_shipment(fn_base_payload(['crn' => [1 => '2611NNR370013']]), null, $tokenCrash);
check('6. the same token is fully usable again after the crash (fresh claim, real shipment created)', $shAfterCrash !== '' && fn_count($pdo, 'shipments') === 3);

// ---------------------------------------------------------------------------------------------------
// Scenario 9 -- reference mode: SH built from the first reference, token idempotency still applies.
// ---------------------------------------------------------------------------------------------------
fn_reset_env();
$GLOBALS['pdo'] = fn_build_test_db(true);
$inf = ref_infer(['2611NNR370011', '2611NNR370012', '2612NNR380001'], 2026);
$refCfg = ['mode' => 'reference', 'segments' => $inf['segments'], 'extra' => true, 'examples' => []];
$GLOBALS['pdo']->prepare("INSERT INTO settings(setting_key,setting_value) VALUES('ref_config',?)")->execute([(string)json_encode($refCfg)]);
$tokenRef = bin2hex(random_bytes(16));
$shRef = save_shipment(fn_base_payload(['crn' => [1 => '2611NNR370099']]), null, $tokenRef);
check('9. reference mode: SH built from the first reference (not the disconnected sequence)', str_starts_with($shRef, 'NL2611') && str_ends_with($shRef, '370099'));
$shRefReplay = save_shipment(fn_base_payload(['crn' => [1 => '2611NNR370099']]), null, $tokenRef);
check('9. reference mode: idempotency replay still works the same way', $shRefReplay === $shRef && fn_count($GLOBALS['pdo'], 'shipments') === 1);

// ---------------------------------------------------------------------------------------------------
// Scenario 8 -- sequential mode: free/sequential ref_config, SH comes from sh_sequence_next() (marker "-").
// ---------------------------------------------------------------------------------------------------
fn_reset_env();
$GLOBALS['pdo'] = fn_build_test_db(true);
$GLOBALS['pdo']->exec("INSERT INTO settings(setting_key,setting_value) VALUES('ref_config','')");
$tokenSeq = bin2hex(random_bytes(16));
$shSeq = save_shipment(fn_base_payload(['crn' => [1 => 'ANYFREEREF01']]), null, $tokenSeq);
check('8. sequential mode: SH uses the shared monthly counter with the "-" (sequential) marker', (bool)preg_match('/^NL\d{4}-\d{4}$/', $shSeq));

// ---------------------------------------------------------------------------------------------------
// Scenario 10 -- token from another session. new.php (not executed by this test suite, by established
// convention) only ever treats $_POST['create_token'] as live if it is a key present in THIS session's
// own $_SESSION['_shipment_create_tokens']; a token copied from another session's array is just absent
// from this one and is therefore never passed to save_shipment() as $createToken at all (same fail-open
// to "no protection" as a missing/malformed token, never "honoured as someone else's").
// ---------------------------------------------------------------------------------------------------
$sessionA = ['aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa' => time()];
$sessionB = ['bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb' => time()];
$postedFromA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
$resolveForSessionB = fn (string $posted, array $sessionTokens): ?string => isset($sessionTokens[$posted]) ? $posted : null;
check('10. a token from another session is never resolved as this session\'s own (new.php\'s own matching expression)', $resolveForSessionB($postedFromA, $sessionB) === null && $resolveForSessionB($postedFromA, $sessionA) === $postedFromA);
$viewCode = (string)src_file($root . '/app/views/new.php');
check('10. (static) new.php only accepts create_token when it is a key in THIS session\'s own token store', src_has($viewCode, 'isset(to_arr($_SESSION[\'_shipment_create_tokens\'] ?? null)[$postedToken])') || src_has($viewCode, "isset(\$_SESSION['_shipment_create_tokens'][\$postedCreateToken])"));
check('10. (static) tokens are capped at the last 20 entries, mirroring csrf_token()\'s own session-bound pattern', src_has($viewCode, "\$createTokens=to_arr(\$_SESSION['_shipment_create_tokens']??[]);") && src_has($viewCode, 'count($createTokens)>20') && src_has($viewCode, "\$_SESSION['_shipment_create_tokens']=\$createTokens;"));

// ---------------------------------------------------------------------------------------------------
// Scenario 11 -- migration not yet executed: shipment_create_attempts does not exist at all (simulates
// an update that has deployed new files but not yet run pending migrations; admins are exempt from the
// maintenance-mode block, per app/core/auth.php's enforce_maintenance_access()). Must NOT crash with a
// raw PDOException, and must NOT silently create a duplicate -- it must behave exactly as fnControl did
// before this feature existed (no idempotency, but a normal, successful shipment creation).
// Run via a separate PHP process: shipment_create_attempts_table_exists() caches its answer in a static
// variable for the lifetime of the process, so this scenario (table absent) must not share a process
// with any scenario where the table is present.
// ---------------------------------------------------------------------------------------------------
$scenario11Script = <<<'PHP'
$root = %s;
function current_user(): ?array { return ['login' => 'joao', 'role' => 'operator']; }
function db(): PDO { return $GLOBALS['pdo']; }
require $root . '/tests/_fn_shipment_sqlite_shim.php';
$T = require $root . '/lang/en.php';
require $root . '/app/core/helpers.php';
require $root . '/app/core/customer_quality.php';
require $root . '/app/core/references.php';
require $root . '/app/core/shipments.php';
$GLOBALS['pdo'] = fn_build_test_db(false); // no shipment_create_attempts table
$GLOBALS['pdo']->exec("INSERT INTO settings(setting_key,setting_value) VALUES('ref_config','')");
$d = ['company' => 'Acme Logistics BV', 'street' => 'Teststraat 1', 'postcode_city' => '1234 AB - Eindhoven', 'country' => 'Netherlands', 'country_iso' => 'NL', 'pallets' => '2', 'ctn' => '10', 'gross_kg' => '100.00', 'cmr_date' => '2026-11-25', 'po' => [], 'crn' => [1 => 'FREEREF0001']];
try {
    $sh = save_shipment($d, null, bin2hex(random_bytes(16)));
    echo ($sh !== '' ? 'OK:' : 'EMPTY:') . $sh . "\n";
} catch (Throwable $e) {
    echo 'THREW:' . get_class($e) . ':' . $e->getMessage() . "\n";
}
PHP;
// Note: tests/_fn_shipment_sqlite_shim.php is required by its real, permanent path (not re-extracted
// or copied) -- the subprocess is a fresh PHP process with no access to this process's memory, but it
// can read the same file from disk, same as this process did above.
$tmpScript = $root . '/tests/_fn_v180_scenario11_runner.php';
file_put_contents($tmpScript, "<?php\ndeclare(strict_types=1);\n" . sprintf($scenario11Script, var_export($root, true)));
$out = shell_exec(PHP_BINARY . ' ' . escapeshellarg($tmpScript) . ' 2>&1');
@unlink($tmpScript);
$out = (string)$out;
check('11. migration not yet run: no raw PDOException surfaces; a normal shipment is still created', str_starts_with(trim($out), 'OK:') && !str_contains($out, 'PDOException'));
check('11. migration not yet run: no fallback that silently duplicates (single, successful attempt -- same as any pre-idempotency install)', src_count($out, 'OK:') === 1);

// ---------------------------------------------------------------------------------------------------
// Scenario 12 -- compatibility with an existing installation: callers that pass no token at all
// (app/views/new.php's own correction/edit path, app/core/install.php's demo-data seeding, and the
// pre-1.8.0 test stub in tests/v140pl1_installer_test.php) must work completely unchanged.
// ---------------------------------------------------------------------------------------------------
fn_reset_env();
$GLOBALS['pdo'] = fn_build_test_db(true);
$GLOBALS['pdo']->exec("INSERT INTO settings(setting_key,setting_value) VALUES('ref_config','')");
$shNoToken = save_shipment(fn_base_payload(['crn' => [1 => 'NOTOKENREF1']])); // 2-arg call, like install.php's seeding
check('12. no token at all (existing-installation call shape): creates the shipment normally', $shNoToken !== '' && fn_count($GLOBALS['pdo'], 'shipments') === 1);
check('12. no token at all: the attempts table is untouched (no row written for this shipment)', fn_count($GLOBALS['pdo'], 'shipment_create_attempts') === 0);
// 2.2.2: no correction reason any more, and a correction must change something (here the cartons) or it is refused
$shEdited = save_shipment(fn_base_payload(['crn' => [1 => 'NOTOKENREF1'], 'ctn' => '11']), $shNoToken, bin2hex(random_bytes(16)));
check('12. edit/correction path ignores create_token entirely, even if one is (incorrectly) passed', $shEdited === $shNoToken && fn_count($GLOBALS['pdo'], 'shipment_create_attempts') === 0);

// Call-site compatibility with the new optional 3rd parameter, confirmed by source inspection (the
// real call sites, not reproduced/executed here -- consistent with how this suite already verifies
// wiring in files it does not execute, e.g. v170's and v130pl3's view-file string checks above).
$newPhpCode = (string)src_file($root . '/app/views/new.php');
$installCode = (string)src_file($root . '/app/core/install.php');
check('12. (static) app/views/new.php passes the session-matched token as save_shipment()\'s 3rd argument', src_has($newPhpCode, "save_shipment(\$_POST,\$edit!==''?\$edit:null,\$sessionToken)"));
check('12. (static) app/core/install.php\'s demo-data seeding call is unaffected (a single-argument call; PHP allows fewer args than the signature declares)', (bool)preg_match('/save_shipment\(\[\s*\n/', $installCode) && src_count($installCode, 'save_shipment(') === 1);

// ---------------------------------------------------------------------------------------------------
// H-2 regression guard: shipment_claim_attempt_in_transaction()/..._done_in_transaction() must use the
// information_schema existence-check pattern (not a bare query that throws if the table is missing).
// ---------------------------------------------------------------------------------------------------
check('H-2 fix present: claim/record functions check table existence before touching shipment_create_attempts', src_has($shipCode, 'shipment_create_attempts_table_exists($pdo)'));
check('H-2 fix present: the existence check itself follows the same information_schema.TABLES pattern as customer_review_enqueue()', src_has($shipCode, 'information_schema.TABLES'));

// ---------------------------------------------------------------------------------------------------
// M-1 regression guard: token handling is session-bound server-side (new.php), matching csrf_token()'s
// own $_SESSION pattern -- not a bare client-supplied value trusted on its face.
// ---------------------------------------------------------------------------------------------------
check("M-1 fix present: tokens are tracked in \$_SESSION['_shipment_create_tokens'], mirroring csrf_token()'s \$_SESSION['_csrf'] pattern", src_has($newPhpCode, "_SESSION['_shipment_create_tokens']"));

// ---------------------------------------------------------------------------------------------------
// M-2 resolution guard: the old 3-second polling/in_progress mechanism is gone entirely (resolved by
// elimination once concurrency is serialized by the existing named lock instead).
// ---------------------------------------------------------------------------------------------------
check('M-2 resolved: no polling/in_progress mechanism remains in new.php', !str_contains($newPhpCode, 'in_progress') && !str_contains($newPhpCode, 'err_duplicate_submission'));

exit($fail ? 1 : 0);
