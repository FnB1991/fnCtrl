<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
/*
 * 2026-11-24: a first reference that follows the installation's learned format in shape (same block lengths/classes,
 * same date position) but not in the exact text of a literal block no longer blocks the shipment or falls through to
 * the disconnected sh_counters sequence -- it gets an SH from its own tail (ref_shape_match(), sh_from_reference_tail()
 * in app/core/references.php, wired into validate_shipment() in app/core/shipments.php). Reported symptom: a company
 * whose references are always "<date><3-letter code><6-digit number>" (the 3-letter code happened to be the same,
 * "NNR", in the 3 examples given to the format wizard, so it was learned as fixed text) got a shipment numbered from
 * the disconnected sh_counters sequence (e.g. NL2611-0002) instead of its own reference's tail (e.g. NL26113C0009)
 * the moment a reference used a different 3-letter code.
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
    echo "SKIP v170_ref_shape_fallback (pdo_sqlite not available)\n";
    exit(0);
}

final class RsfSqlitePdo extends PDO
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
$pdo = new RsfSqlitePdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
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

// The installation's learned format: date + "NNR" (learned as a fixed literal because all 3 wizard examples used it)
// + a 6-digit counter. Reproduces the real reported shape.
$inf = ref_infer(['2611NNR370011', '2611NNR370012', '2612NNR380001'], 2026);
check('setup: learns date + "NNR" (literal) + number from the 3 examples', $inf['ok'] && $inf['segments'][1] === ['t' => 'lit', 'v' => 'NNR']);
$cfg = ['mode' => 'reference', 'segments' => $inf['segments'], 'extra' => true, 'examples' => []];
$setCfg((string)json_encode($cfg));

// 1) ref_shape_match(): same shape, different literal text -> true; genuinely different shape -> false
check('ref_shape_match: same shape, different 3-letter code -> true', ref_shape_match('2611XYZ370099', $cfg));
check('ref_shape_match: a digit run where a letter run is expected is a different class, not just a different value -> false', ref_shape_match('2611123370099', $cfg) === false);
check('ref_shape_match: no date at all -> false', !ref_shape_match('XYZ370099', $cfg));
check('ref_shape_match: completely different structure -> false', !ref_shape_match('OLDFMT-123', $cfg));
check('ref_shape_match: the exact learned reference also matches (shape is a superset of the exact match)', ref_shape_match('2611NNR370011', $cfg));

// 2) sh_from_reference_tail(): YYMM is today, not from the reference; suffix is the last 6 chars after the date
$today = (new DateTimeImmutable('now', new DateTimeZone('Europe/Amsterdam')))->format('ym');
check('sh_from_reference_tail: date+letters+digits -> prefix+today+last 6 chars after the date', sh_from_reference_tail('2611XYZ370099', 'NL') === 'NL' . $today . '370099');
check('sh_from_reference_tail: matches the reported real-world example (NNR3C0009 -> ...3C0009)', sh_from_reference_tail('2611NNR3C0009', 'NL') === 'NL' . $today . '3C0009');
check('sh_from_reference_tail: short remainder after the date is zero-padded to 6 chars', sh_from_reference_tail('261142', 'NL') === 'NL' . $today . '000042');
check('sh_from_reference_tail: no parseable date -> whole normalized reference is used, still padded/truncated to 6', sh_from_reference_tail('AB12', 'BE') === 'BE' . $today . '00AB12');

// 3) end to end through validate_shipment(): the fallback applies, and only to references that still have the shape
$base = ['company' => 'X', 'street' => 'S 1', 'postcode_city' => '1000 AA', 'country' => 'Netherlands', 'pallets' => '1', 'ctn' => '1', 'gross_kg' => '1', 'po' => []];
[$e1, $r1, $sh1] = validate_shipment($base + ['crn' => [1 => '2611NNR370011']]);
check('exact match: unaffected, SH from sh_from_reference() as before', $e1 === [] && $sh1 === 'NL2611370011' && $r1[0]['ref_type'] === 'crn');
[$e2, $r2, $sh2] = validate_shipment($base + ['crn' => [1 => '2611XYZ370099']]);
check('same shape, different 3-letter code: accepted, SH from the tail (not from the disconnected sh_counters)', $e2 === [] && $sh2 === 'NL' . $today . '370099');
[$e3, , $sh3] = validate_shipment($base + ['crn' => [1 => 'OLDFMT-123']]);
check('genuinely different shape: still refused with the format/example message, SH left empty', count($e3) === 1 && src_has($e3[0], 'manual SH') && $sh3 === '');
[$e4, , $sh4] = validate_shipment($base + ['crn' => [1 => 'ABC']]);
check('no date at all: still refused, no crash', count($e4) === 1 && $sh4 === '');

// 4) the fallback never produces a collision with the normal reference-mode exact-match SH for the same input,
//    and both paths stay inside the save_shipment() uniqueness check (same "sh already exists" guard as before)
$shipCode = (string)file_get_contents($root . '/app/core/shipments.php');
check('save_shipment() still checks "sh already exists" for every path (fallback included -- no new bypass)', src_has($shipCode, "if(\$editSh===null&&\$exists->fetchColumn())throw new RuntimeException(str_replace('{sh}',\$sh,t('err_sh_exists')))"));

exit($fail ? 1 : 0);
