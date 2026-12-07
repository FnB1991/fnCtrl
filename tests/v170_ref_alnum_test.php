<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
/*
 * 2026-11-24 (post-release review, Felipe): the format-analysis wizard rejected the exact sequence
 * 2611NNR700120 / 2512NNR370016 / 2610NNR3D0035 as "inconsistent" because the third example embeds a single
 * letter inside what is otherwise the trailing digit counter ("3D0035" vs "700120"/"370016"). The old tokenizer
 * split that one example into 5 tokens (date, lit, digit, letter, digit) instead of 3, so its shape never matched
 * the other two. Fixed with a new 'alnum' segment type: ref_infer()'s tokenizer now reads a digit run with one
 * embedded letter (e.g. "3D0035") as a single token, and the shape-consistency check treats a plain digit run and
 * an embedded-letter digit run as the same shape class, so all 3 examples are recognised as one consistent pattern
 * (date + "NNR" + a 6-8 char number/letter counter). See app/core/references.php (ref_infer, ref_segments_valid,
 * ref_can_build_sh, ref_regex, ref_describe, ref_example_text) and lang/{en,pt,nl}.php (ref_seg_alnum_*).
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
    echo "SKIP v170_ref_alnum (pdo_sqlite not available)\n";
    exit(0);
}

final class RalnSqlitePdo extends PDO
{
    public static function tr(string $q): string
    {
        $q = str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $q);
        $q = str_replace(' FOR UPDATE', '', $q);
        return (string)$q;
    }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(self::tr($query), $options);
    }
    public function exec(string $statement): int|false
    {
        return parent::exec(self::tr($statement));
    }
}
$pdo = new RalnSqlitePdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE settings(setting_key TEXT PRIMARY KEY, setting_value TEXT, description TEXT)');
$pdo->exec('CREATE TABLE sh_counters(period TEXT PRIMARY KEY, last_no INTEGER NOT NULL DEFAULT 0)');
$pdo->exec('CREATE TABLE history(event_id TEXT, ts TEXT, user_login TEXT, sh TEXT, event_type TEXT, previous_value TEXT, new_value TEXT, revision INT, source TEXT, details TEXT, ip_address TEXT)');
function db(): PDO
{
    return $GLOBALS['pdo'];
}
function current_user(): ?array
{
    return null;
}
$T = require $root . '/lang/en.php';
$Tpt = require $root . '/lang/pt.php';
$Tnl = require $root . '/lang/nl.php';
require $root . '/app/core/helpers.php';
require $root . '/app/core/references.php';
require $root . '/app/core/shipments.php';
$setCfg = static function (?string $json) use ($pdo): void {
    unset($GLOBALS['_ref_learn_free']);
    $GLOBALS['_settings_cache'] = ['sh_prefix' => 'NL'];
    if ($json !== null) {
        $GLOBALS['_settings_cache']['ref_config'] = $json;
    }
};

// 1) ref_infer(): Felipe's exact reported sequence, which used to fail as "inconsistent"
$examples = ['2611NNR700120', '2512NNR370016', '2610NNR3D0035'];
$inf = ref_infer($examples, 2026);
check('ref_infer: the exact reported sequence is now accepted', $inf['ok'] === true);
check('ref_infer: learns date + "NNR" (literal) + an alnum counter', $inf['ok'] && $inf['segments'] === [
    ['t' => 'date'],
    ['t' => 'lit', 'v' => 'NNR'],
    ['t' => 'alnum', 'min' => 6, 'max' => 8],
]);
check('ref_infer: can_reference is true (a shipment number can be built from it)', $inf['ok'] && $inf['can_reference'] === true);
check('ref_infer: every example round-trips through its own regex', $inf['ok'] && array_reduce($examples, static fn ($ok, $e) => $ok && preg_match('/' . ref_regex($inf['segments'], true) . '/', $e) === 1, true));

// 2) a sequence that is genuinely inconsistent (not just a digit/alnum mismatch) is still rejected -- here the
//    third example drops the letter block entirely, so it has fewer tokens than the other two, not just a
//    different kind at the same position
$bad = ref_infer(['2611NNR700120', '2512NNR370016', '2610700035'], 2026);
check('ref_infer: a truly different shape (missing letter block) is still rejected', $bad['ok'] === false && $bad['error'] === 'ref_err_inconsistent');

// 3) downstream helpers accept the new segment type
check('ref_segments_valid: accepts an alnum segment', $inf['ok'] && ref_segments_valid($inf['segments']));
check('ref_can_build_sh: an alnum counter after a date is enough to build an SH', $inf['ok'] && ref_can_build_sh($inf['segments']));
check('ref_describe: mentions a number/letter block, not just numbers', $inf['ok'] && src_has(ref_describe($inf['segments']), 'number/letter'));
check('ref_example_text: produces a digit-padded example for the alnum segment', $inf['ok'] && preg_match('/^\d{4}NNR\d{6}$/', ref_example_text(['segments' => $inf['segments'], 'examples' => []])) === 1);

// 4) lang coverage for the new segment type
check('en has the alnum segment texts', isset($T['ref_seg_alnum_min'], $T['ref_seg_alnum_exact'], $T['ref_seg_alnum_range']));
check('pt has the alnum segment texts', isset($Tpt['ref_seg_alnum_min'], $Tpt['ref_seg_alnum_exact'], $Tpt['ref_seg_alnum_range']));
check('nl has the alnum segment texts', isset($Tnl['ref_seg_alnum_min'], $Tnl['ref_seg_alnum_exact'], $Tnl['ref_seg_alnum_range']));

// 5) end to end through validate_shipment(): every one of the 3 examples gets a correct SH from its own reference,
//    not from the disconnected sh_counters sequence (no "NL2611-0002"-style number for any of them)
$cfg = ['mode' => 'reference', 'segments' => $inf['segments'], 'extra' => true, 'examples' => []];
$setCfg((string)json_encode($cfg));
$base = ['company' => 'X', 'street' => 'S 1', 'postcode_city' => '1000 AA', 'country' => 'Netherlands', 'pallets' => '1', 'ctn' => '1', 'gross_kg' => '1', 'po' => []];
[$e1, $r1, $sh1] = validate_shipment($base + ['crn' => [1 => '2611NNR700120']]);
check('validate_shipment: pure-digit counter example -> SH built from its own reference', $e1 === [] && $sh1 === 'NL2611700120' && $r1[0]['ref_type'] === 'crn');
[$e2, $r2, $sh2] = validate_shipment($base + ['crn' => [1 => '2512NNR370016']]);
check('validate_shipment: second pure-digit example -> SH built from its own reference', $e2 === [] && $sh2 === 'NL2512370016' && $r2[0]['ref_type'] === 'crn');
[$e3, $r3, $sh3] = validate_shipment($base + ['crn' => [1 => '2610NNR3D0035']]);
check('validate_shipment: embedded-letter example -> SH built from its own reference, letter carried through', $e3 === [] && $sh3 === 'NL26103D0035' && $r3[0]['ref_type'] === 'crn');

exit($fail ? 1 : 0);
