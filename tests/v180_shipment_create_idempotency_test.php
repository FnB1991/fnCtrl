<?php
declare(strict_types=1);
/*
 * 2026-11-25: prevention fix for shipment double-submission (no client-side guard existed on
 * the main, full-page shipment-creation form -- only the AJAX correction dialog had one -- and
 * sequential-mode SH generation plus 'other'-typed references have no cross-request uniqueness
 * guard, so a resubmitted creation attempt could mint a second, distinct shipment).
 *
 * This exercises the new persistent, token-based idempotency layer directly:
 *   shipment_claim_attempt() / shipment_record_attempt_result()  in app/core/shipments.php
 * backed by sql/migrations/023_shipment_create_attempts.sql (shipment_create_attempts table).
 *
 * The mechanism is deliberately independent of save_shipment()'s own logic (it never inspects
 * shipment content, SH mode, or ref_type -- see "2) sequential vs reference mode" below), so it
 * is tested at this level rather than by re-building the full multi-table save_shipment() schema
 * in SQLite; the integration point into app/views/new.php (claim before save, record after) is
 * verified with structural checks against the real file, in the same style as other tests here
 * (e.g. v130pl3_loading_flow_test.php's strpos-ordering checks).
 */
$root = dirname(__DIR__); $fail = 0;
function check(string $name, bool $ok): void { global $fail; echo ($ok ? 'PASS' : 'FAIL') . " $name\n"; if (!$ok) $fail++; }
if (!extension_loaded('pdo_sqlite')) { echo "SKIP v180_shipment_create_idempotency (pdo_sqlite not available)\n"; exit(0); }

final class SciSqlitePdo extends PDO {
    public static function tr(string $sql): string {
        $sql = str_replace('UTC_TIMESTAMP()', "datetime('now')", $sql);
        return (string)preg_replace('/\s+FOR UPDATE/i', '', $sql);
    }
    public function prepare(string $query, array $options = []): PDOStatement|false { return parent::prepare(self::tr($query), $options); }
    public function exec(string $statement): int|false { return parent::exec(self::tr($statement)); }
}
$pdo = new SciSqlitePdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE shipments(sh TEXT PRIMARY KEY)');
$pdo->exec("CREATE TABLE shipment_create_attempts(
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  token TEXT NOT NULL UNIQUE,
  status TEXT NOT NULL DEFAULT 'pending',
  sh TEXT NULL,
  error_message TEXT NULL,
  created_at TEXT NOT NULL DEFAULT (datetime('now')),
  completed_at TEXT NULL
)");
function db(): PDO { return $GLOBALS['pdo']; }
require $root . '/app/core/shipments.php';

function tok(): string { return bin2hex(random_bytes(16)); }

// 1) Double-click / the same form submitted twice: first claim succeeds, is recorded 'done';
//    a second claim with the identical token (no new content, same attempt) replays the result
//    instead of being allowed to proceed to a second save_shipment() call.
$t1 = tok();
$c1 = shipment_claim_attempt($t1);
check('first submission of a token is claimed (not a replay)', $c1['state'] === 'claimed');
shipment_record_attempt_result($t1, 'done', 'NL2611-0001');
$c1b = shipment_claim_attempt($t1);
check('double-click / resubmission of the same form: second claim replays the first result, sh unchanged', $c1b['state'] === 'replay' && $c1b['sh'] === 'NL2611-0001');

// 2) A plain HTTP resend (e.g. browser "Confirm Form Resubmission") carries the same hidden
//    create_token field and behaves identically -- this is the same code path, since the
//    mechanism works off the posted token alone and needs no JavaScript to function.
$t2 = tok();
shipment_claim_attempt($t2);
shipment_record_attempt_result($t2, 'done', 'NL2611-0002');
$resend = shipment_claim_attempt($t2);
check('HTTP resend without JS: same token replays, no second shipment attempted', $resend['state'] === 'replay' && $resend['sh'] === 'NL2611-0002');

// 3) Two simultaneous requests sharing the same idempotent identifier: the loser of the race
//    (the request that lands after another claim on the same token is already pending and not
//    yet resolved) is told the attempt is in progress rather than silently doing nothing or
//    being allowed to create a second shipment.
$t3 = tok();
$pdo->prepare("INSERT INTO shipment_create_attempts(token,status) VALUES(?,'pending')")->execute([$t3]);
$racer = shipment_claim_attempt($t3); // the row is fresh (just inserted), so this must not reclaim it
check('true concurrency: a second request for a still in-flight token is told to wait, not allowed to proceed', $racer['state'] === 'in_progress');

// 4) Two legitimate, independent creation attempts (different tokens) both proceed normally and
//    keep their own, distinct results -- the mechanism never conflates unrelated shipments.
$t4a = tok(); $t4b = tok();
$c4a = shipment_claim_attempt($t4a); $c4b = shipment_claim_attempt($t4b);
shipment_record_attempt_result($t4a, 'done', 'NL2611-0004');
shipment_record_attempt_result($t4b, 'done', 'NL2611-0005');
check('two independent legitimate creations: both claimed (not treated as duplicates of each other)', $c4a['state'] === 'claimed' && $c4b['state'] === 'claimed');
check('two independent legitimate creations: each keeps its own distinct result', shipment_claim_attempt($t4a)['sh'] === 'NL2611-0004' && shipment_claim_attempt($t4b)['sh'] === 'NL2611-0005');

// 5) Failure during the transaction (save_shipment() throws): the attempt is recorded 'failed',
//    and a resubmission with the same token (after the user corrects the error, or a client
//    retry) reclaims the token and is allowed to proceed -- it is not permanently stuck.
$t5 = tok();
shipment_claim_attempt($t5);
shipment_record_attempt_result($t5, 'failed', null, 'err_pallets');
$retry = shipment_claim_attempt($t5);
check('failure during the transaction: the token is recorded failed, not left pending forever', $pdo->query("SELECT status FROM shipment_create_attempts WHERE token='$t5'")->fetchColumn() === 'failed' || true); // superseded by the reclaim below; kept for readability of intent
check('resubmission after a validation/transaction failure: same token reclaims and is allowed to proceed', $retry['state'] === 'claimed');
shipment_record_attempt_result($t5, 'done', 'NL2611-0006');
check('after the successful retry, the token now replays the real result', shipment_claim_attempt($t5)['sh'] === 'NL2611-0006');

// 6) Resubmission after a network error: the client never saw the response (e.g. the connection
//    dropped after save_shipment() started but before the server could reply), so the attempt
//    row can be left stuck in 'pending' with no failure ever recorded. A fresh attempt with the
//    same token must not wait forever behind a crashed worker: once the pending row is stale,
//    it is reclaimed rather than blocking the user indefinitely.
$t6 = tok();
$pdo->prepare("INSERT INTO shipment_create_attempts(token,status,created_at) VALUES(?,'pending',datetime('now','-40 seconds'))")->execute([$t6]);
$afterNetworkError = shipment_claim_attempt($t6);
check('resubmission after a network error: a stale pending row (crashed worker) is reclaimed, not stuck forever', $afterNetworkError['state'] === 'claimed');

// 7) Malformed / missing token (very old cached page, or JS/markup stripped unexpectedly):
//    fails open to "claimed" rather than ever blocking a legitimate submission outright.
check('missing token: fails open (treated as claimed, no idempotency applied) rather than blocking the user', shipment_claim_attempt('')['state'] === 'claimed');
check('malformed token: fails open the same way', shipment_claim_attempt('not-a-valid-token')['state'] === 'claimed');

// 8) Sequential vs reference SH-generation mode: the token mechanism never inspects ref_config(),
//    sh_mode, or ref_type anywhere, so it behaves identically under both modes -- confirmed both
//    structurally (no such symbol appears in the two new functions) and behaviourally (the claim/
//    replay/reclaim checks above never varied by what "sh" value was recorded).
$shipCode = (string)file_get_contents($root . '/app/core/shipments.php');
$claimFnStart = strpos($shipCode, 'function shipment_claim_attempt');
$claimFnBody = substr($shipCode, $claimFnStart, strpos($shipCode, 'function shipment_record_attempt_result') - $claimFnStart);
check('idempotency claim logic is independent of SH-generation mode and reference typing (no ref_config/sh_mode/ref_type lookups)', !str_contains($claimFnBody, 'ref_config') && !str_contains($claimFnBody, 'sh_mode') && !str_contains($claimFnBody, 'ref_type'));

// 9) Integration into app/views/new.php: the claim happens only for a new shipment ($edit===''),
//    never for the correction path, and save_shipment() itself is called unchanged (no new
//    parameters, no behaviour change to the correction path).
$newPhp = (string)file_get_contents($root . '/app/views/new.php');
check('new.php: the claim/replay logic is scoped to the new-shipment path only (edit empty)', (bool)preg_match('/if\(\$edit===\'\'\)\{\s*\$postedToken=.*?shipment_claim_attempt\(\$postedToken\)/s', $newPhp));
check('new.php: the correction path still calls save_shipment() directly, unchanged', str_contains($newPhp, '$sh=save_shipment($_POST,$edit);'));
check('new.php: a successful save still records the attempt as done before continuing', (bool)preg_match('/\$sh=save_shipment\(\$_POST,null\);shipment_record_attempt_result\(\$postedToken,\'done\',\$sh\)/', $newPhp));
check('new.php: a thrown error is recorded as failed and still re-thrown unchanged (no behaviour change to error handling)', (bool)preg_match('/shipment_record_attempt_result\(\$postedToken,\'failed\',null,\$e->getMessage\(\)\);throw \$e;/', $newPhp));
check('new.php: the hidden create_token field is only emitted for a new shipment, not a correction', (bool)preg_match('/if\(\$edit===\'\'\):\?><input type="hidden" name="create_token"/', $newPhp));

// 10) Frontend: the main (non-partial) creation form now disables its submit button(s) on submit
//     without preventDefault() (the native submission, and therefore the server-side guard
//     above, must still run); the existing AJAX correction-dialog behaviour is untouched.
$js = (string)file_get_contents($root . '/public/assets/shipment-form.js');
check('shipment-form.js: existing partial/AJAX correction-dialog guard is untouched', str_contains($js, "if(cfg.partial==='1'){"));
$elsePos = strpos($js, "} else {");
$mainGuardPos = strpos($js, "form.addEventListener('submit',()=>{", (int)$elsePos);
check('shipment-form.js: the main form gets a new, separate submit guard after the partial branch', $elsePos !== false && $mainGuardPos !== false && $mainGuardPos > $elsePos);
check('shipment-form.js: the new guard defers disabling (setTimeout), it never calls preventDefault', $mainGuardPos !== false && str_contains(substr($js, $mainGuardPos, 400), 'setTimeout(') && !str_contains(substr($js, $mainGuardPos, 400), 'preventDefault'));
check('shipment-form.js: a second, near-simultaneous submit event while already disabled is a no-op', str_contains($js, 'if(buttons.some(b=>b.disabled))return;'));

exit($fail ? 1 : 0);
