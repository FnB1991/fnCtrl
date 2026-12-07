<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.4.0-pl4: configurable reference format and shipment numbering (app/core/references.php).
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
    echo "SKIP references test (pdo_sqlite not available)\n";
    exit(0);
}

// --- a real SQLite database behind db(), translating the few MariaDB-only bits these functions use ---
final class RefSqlitePdo extends PDO
{
    public static function tr(string $q): string
    {
        $q = str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $q);
        $q = str_replace(' FOR UPDATE', '', $q);
        $q = preg_replace('/ON DUPLICATE KEY UPDATE setting_value=VALUES\(setting_value\)/', 'ON CONFLICT(setting_key) DO UPDATE SET setting_value=excluded.setting_value', $q);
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
$pdo = new RefSqlitePdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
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
$setCfg = static function (?string $json): void {
    unset($GLOBALS['_ref_learn_free']);
    $GLOBALS['_settings_cache'] = ['sh_prefix' => 'NL'];
    if ($json !== null) {
        $GLOBALS['_settings_cache']['ref_config'] = $json;
    }
};

// 1) v1.4.0-pl5: no reference format in the code. An installation without "ref_config" learns it ONCE from its own
//    shipments; the first installation (main references AAMM+NNR+number) must end up with exactly the old rules.
$pdo->exec('CREATE TABLE shipments(sh TEXT PRIMARY KEY, sh_mode TEXT NOT NULL DEFAULT "auto")');
$pdo->exec('CREATE TABLE shipment_refs(id INTEGER PRIMARY KEY AUTOINCREMENT, sh TEXT, position INT, ref_type TEXT, ref_value TEXT)');
$setCfg(null);
$free = ref_config();
check('no setting and no earlier main references: free references, sequential numbering', $free['segments'] === [] && $free['mode'] === 'sequential');
check('nothing learned: no setting saved and nothing in the history (a later request can still learn)', $pdo->query("SELECT COUNT(*) FROM settings WHERE setting_key='ref_config'")->fetchColumn() == 0 && (int)$pdo->query("SELECT COUNT(*) FROM history")->fetchColumn() === 0);
$pdo->exec("DELETE FROM settings");
$pdo->exec("DELETE FROM history");
$addShip = static function (string $sh, string $mode, array $refs) use ($pdo): void {
    $pdo->prepare('INSERT INTO shipments(sh,sh_mode) VALUES(?,?)')->execute([$sh, $mode]);
    foreach ($refs as $pos => [$type, $val]) {
        $pdo->prepare('INSERT INTO shipment_refs(sh,position,ref_type,ref_value) VALUES(?,?,?,?)')->execute([$sh, $pos + 1, $type, $val]);
    }
};
$addShip('NL2610370001', 'auto', [['crn', '2610NNR370001']]);
$addShip('NL2611370011', 'auto', [['crn', '2611NNR370011'], ['other', 'PO-777']]);
$addShip('NL2611370012', 'auto', [['crn', '2611NNR370012']]);
$addShip('NL2611M0001', 'manual', [['crn', '2613NNR999'], ['other', 'X']]); // newest: manual, month 13 (old loose rule) -> must not be used
$setCfg(null);
$cfg = ref_config();
check('learned from its own shipments: date + NNR + number of 1 or more digits, SH from the reference, additional references allowed', !$cfg['legacy'] && $cfg['mode'] === 'reference' && $cfg['extra'] && ref_describe($cfg['segments']) === 'year and month (YYMM) + “NNR” + number of 1 or more digits');
check('examples come only from automatically numbered shipments (the manual month-13 one is ignored)', $cfg['examples'] === ['2611NNR370012', '2611NNR370011', '2610NNR370001']);
check('learned once: saved and recorded', $pdo->query("SELECT COUNT(*) FROM settings WHERE setting_key='ref_config'")->fetchColumn() == 1 && (int)$pdo->query("SELECT COUNT(*) FROM history WHERE event_type='Reference format learned'")->fetchColumn() === 1);
mt_srand(11);
$seps = ['', '-', ' ', '/', '.', '_'];
$diff = 0;
$valid = 0;
for ($i = 0; $i < 40000; $i++) {
    $s = str_pad((string)mt_rand(0, 9999), mt_rand(3, 5), '0', STR_PAD_LEFT) . $seps[mt_rand(0, 5)] . ['NNR', 'nnr', 'NR', 'NNRR', 'NNR'][mt_rand(0, 4)] . $seps[mt_rand(0, 5)] . (mt_rand(0, 3) ? str_pad((string)mt_rand(0, 99999999), mt_rand(0, 9), '0', STR_PAD_LEFT) : '') . (mt_rand(0, 9) ? '' : 'X');
    $n = normalize_crn($s);
    $oldIs = (bool)preg_match('/^\d{4}NNR\d+$/', $n);
    $oldFirst = (bool)preg_match('/^\d{2}(0[1-9]|1[0-2])NNR\d+$/', $n);
    $oldSh = preg_match('/^(\d{2})(0[1-9]|1[0-2])NNR(\d+)$/', $n, $mm) ? 'NL' . $mm[1] . $mm[2] . $mm[3] : null;
    $newSh = null;
    try {
        $newSh = sh_from_reference($s, ref_config(), 'NL');
    } catch (RuntimeException $e) {
    }
    if ($oldFirst) {
        $valid++;
    }
    if ($oldIs !== (ref_match($s, $cfg, false) !== null) || $oldFirst !== (ref_match($s, $cfg, true) !== null) || $oldSh !== $newSh) {
        $diff++;
    }
}
check("learned rules identical to the old ones on 40 000 references ($valid valid first references), 0 differences", $diff === 0 && $valid > 500);
[$errors, $refs, $sh] = validate_shipment(['company' => 'X', 'street' => 'S 1', 'postcode_city' => '1000 AA', 'country' => 'Netherlands', 'pallets' => '1', 'ctn' => '1', 'gross_kg' => '1', 'crn' => [1 => '2611NNR370099', 2 => 'PO-777'], 'po' => []]);
check('first installation after learning: SH from the first reference, PO as additional reference', $errors === [] && $sh === 'NL2611370099' && $refs[0]['ref_type'] === 'crn' && $refs[1]['ref_type'] === 'other');
$keepPdo = $pdo;
$GLOBALS['pdo'] = new RefSqlitePdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$setCfg(null);
$noTables = ref_config();
$GLOBALS['pdo'] = $keepPdo;
check('without tables (fresh database): free references for this request, nothing breaks', $noTables['segments'] === [] && $noTables['mode'] === 'sequential');
// v1.4.0-pl5 review: all 60 references are candidates, the winner is checked against the whole sample
$reset = static function () use ($pdo): void {
    foreach (['shipments', 'shipment_refs', 'settings', 'history'] as $t) {
        $pdo->exec("DELETE FROM $t");
    }
};
$fill = static function (int $good, int $junk) use ($addShip): void {
    for ($i = 1; $i <= $good; $i++) {
        $addShip('NLG' . $i, 'auto', [['crn', '2611NNR37' . str_pad((string)$i, 4, '0', STR_PAD_LEFT)]]);
    }
    for ($i = 1; $i <= $junk; $i++) {
        $addShip('NLJ' . $i, 'auto', [['crn', 'J' . str_repeat(chr(65 + $i % 26), 1 + intdiv($i, 26))]]);
    }
};
$reset();
$fill(33, 27);
$setCfg(null);
$late = ref_config();
check('format found after the first 30 references (27 unusable newer ones, 33 usable older ones)', $late['mode'] === 'reference' && ref_describe($late['segments']) === 'year and month (YYMM) + “NNR” + number of 1 or more digits' && src_has((string)$pdo->query("SELECT details FROM history WHERE event_type='Reference format learned'")->fetchColumn(), 'matches 33 of 60'));
$reset();
$fill(3, 40);
$setCfg(null);
$minority = ref_config();
check('a format that accepts less than half of the sample is not imposed (free references, nothing saved or recorded)', $minority['mode'] === 'sequential' && $minority['segments'] === [] && $pdo->query("SELECT COUNT(*) FROM settings")->fetchColumn() == 0 && (int)$pdo->query("SELECT COUNT(*) FROM history")->fetchColumn() === 0);
// windows of 3 not aligned to multiples of 3: newest first J,G,G,G,J,J repeated (groups 0-2, 3-5 never hold 3 usable ones)
$reset();
$order = [];
$g = 0;
$j = 0;
for ($r = 0; $r < 10; $r++) {
    foreach (['J', 'G', 'G', 'G', 'J', 'J'] as $kind) {
        $order[] = $kind === 'G' ? ['NLS' . (++$g), '2611NNR38' . str_pad((string)$g, 4, '0', STR_PAD_LEFT)] : ['NLT' . (++$j), 'T' . str_repeat(chr(65 + $j % 26), 1 + intdiv($j, 26))];
    }
}
foreach (array_reverse($order) as [$sh, $ref]) {
    $addShip($sh, 'auto', [['crn', $ref]]);
}
$setCfg(null);
$shifted = ref_config();
check('every window of 3 consecutive references is tried (usable blocks shifted by one position)', $shifted['mode'] === 'reference' && ref_describe($shifted['segments']) === 'year and month (YYMM) + “NNR” + number of 1 or more digits');

$reset();
$fill(33, 0);
$admin = '{"mode":"sequential","segments":[{"t":"lit","v":"ORD"},{"t":"num","min":4,"max":4}],"extra":false,"examples":["ORD1001","ORD1002","ORD1003"]}';
$pdo->prepare('INSERT INTO settings(setting_key,setting_value) VALUES(?,?)')->execute(['ref_config', $admin]);
$setCfg(null); // this request read the settings before the admin saved: it starts learning
$raced = ref_config_learn_once();
check('learning never overwrites a format saved meanwhile by an admin, and uses the stored one', $pdo->query("SELECT setting_value FROM settings WHERE setting_key='ref_config'")->fetchColumn() === $admin && ref_describe($raced['segments']) === ref_describe(json_decode($admin, true)['segments']) && !$raced['extra']);
check('the request that lost the race records nothing in the history', (int)$pdo->query("SELECT COUNT(*) FROM history WHERE event_type='Reference format learned'")->fetchColumn() === 0);
$setCfg((string)json_encode(['mode' => 'reference', 'segments' => $late['segments'], 'extra' => true, 'examples' => $late['examples']]));
$oldShip = ['company' => 'X', 'street' => 'S 1', 'postcode_city' => '1000 AA', 'country' => 'Netherlands', 'pallets' => '1', 'ctn' => '1', 'gross_kg' => '1', 'crn' => [1 => 'OLDFMT-123'], 'po' => []];
[$newErr] = validate_shipment($oldShip);
[$editErr] = validate_shipment($oldShip, true);
check('a new shipment must follow the format, an edited old one with an older-format reference is accepted', $newErr !== [] && $editErr === []);
$shipCode = (string)file_get_contents($root . '/app/core/shipments.php');
check('editing an existing shipment does not re-check its first reference against the current format', src_has($shipCode, 'validate_shipment($d,$editSh!==null)') && src_has($shipCode, "if(!\$editing&&!\$manual&&\$refCfg['mode']==='reference'"));
$codeHits = [];
foreach (['app', 'public', 'bin'] as $dir) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS)) as $f) {
        if (in_array($f->getExtension(), ['php', 'js', 'csv'], true) && src_has((string)file_get_contents($f->getPathname()), 'NNR')) {
            $codeHits[] = substr($f->getPathname(), strlen($root) + 1);
        }
    }
}
check('no reference format of the first installation written in the application code', $codeHits === []);
$setCfg($pdo->query("SELECT setting_value FROM settings WHERE setting_key='ref_config'")->fetchColumn());

// 2) learning the format from 3 examples
$inf = ref_infer(['2611NNR370011', '2611NNR370012', '2612NNR380001'], 2026);
check('learns "date + NNR + number" from 3 examples of the old format', $inf['ok'] && $inf['can_reference'] && ref_regex($inf['segments']) === '^(?<yy>\d{2})(?<mm>0[1-9]|1[0-2])NNR(?<num>\d{6,8})$');
$same = ref_infer(['2611NNR370011', '2611NNR370012', '2611NNR370013'], 2026);
check('three examples of the same month still give a date, not fixed text', $same['ok'] && ($same['segments'][0]['t'] ?? '') === 'date');
$po = ref_infer(['PO-12345', 'PO-12346', 'PO-20001'], 2026);
check('PO-12345: "PO" + number, no date, so numbering must be sequential', $po['ok'] && !$po['can_reference'] && ref_regex($po['segments']) === '^PO(?:\d{5,7})$');
check('mixed examples refused', !ref_infer(['2611NNR370011', 'PO-12345', 'ABC'], 2026)['ok']);
check('symbols other than separators refused', ref_infer(['TR#55', 'TR#56', 'TR#57'], 2026)['error'] === 'ref_err_symbols');
// review fix: what ref_infer() accepts must also be accepted by ref_config(), or it would be saved and then ignored
// 2026-11-24: two-letter blocks (not one) between the digits, so the new alnum tokenizer -- which only folds a
// single embedded letter between two digit runs into one token -- doesn't collapse this into fewer than 13 blocks.
$tooMany = ref_infer(['AA1AA1AA1AA1AA1AA1AA1', 'AA2AA2AA2AA2AA2AA2AA2', 'AA3AA3AA3AA3AA3AA3AA3'], 2026);
check('more than 12 blocks refused with a specific message (not saved and then silently ignored)', !$tooMany['ok'] && $tooMany['error'] === 'ref_err_complex');
$long = ref_infer([str_repeat('1', 39) . '1', str_repeat('1', 39) . '2', str_repeat('1', 39) . '3'], 2026);
check('a 40-digit counter keeps its growth room inside the 40-digit limit and stays valid', $long['ok'] && ref_segments_valid($long['segments']) && ($long['segments'][0]['max'] ?? 0) === 40);
$okAll = true;
foreach ([['2611NNR370011', '2611NNR370012', '2612NNR380001'], ['PO-12345', 'PO-12346', 'PO-20001'], ['2611-ABC-01', '2611-ABC-02', '2612-XYZ-77'], ['A1B2C3D4E5F6', 'A1B2C3D4E5F7', 'A1B2C3D4E5F8']] as $ex) {
    $r = ref_infer($ex, 2026);
    if ($r['ok'] && !ref_segments_valid($r['segments'])) {
        $okAll = false;
    }
}
check('every accepted format passes the same check ref_config() uses', $okAll);
check('fewer than 3 examples refused', ref_infer(['PO-1', '', 'PO-3'], 2026)['error'] === 'ref_err_three');
$custom = ref_infer(['2611-ABC-01', '2611-ABC-02', '2612-XYZ-77'], 2026);
check('date + letters + number: SH from the reference = prefix + YYMM + number', $custom['ok'] && sh_from_reference('2611-QQQ-05', ['segments' => $custom['segments']], 'BE') === 'BE261105');

// 3) shipments with a configured format
$setCfg((string)json_encode(['mode' => 'sequential', 'segments' => $po['segments'], 'extra' => false, 'examples' => ['PO-12345', 'PO-12346', 'PO-20001']]));
[$e1, $r1, $sh1] = validate_shipment(['company' => 'X', 'street' => 'S 1', 'postcode_city' => '1000 AA', 'country' => 'Netherlands', 'pallets' => '1', 'ctn' => '1', 'gross_kg' => '1', 'crn' => [1 => 'po 12399'], 'po' => []]);
check('sequential format: valid reference accepted, SH left to the transaction', $e1 === [] && $sh1 === '' && $r1[0]['ref_type'] === 'crn' && $r1[0]['ref_value'] === 'PO12399');
[$e2] = validate_shipment(['company' => 'X', 'street' => 'S 1', 'postcode_city' => '1000 AA', 'country' => 'Netherlands', 'pallets' => '1', 'ctn' => '1', 'gross_kg' => '1', 'crn' => [1 => 'PO-12399', 2 => 'XYZ'], 'po' => []]);
check('without additional references, a reference outside the format is refused with the format and an example', count($e2) === 1 && src_has($e2[0], 'Reference 2') && src_has($e2[0], 'PO-12345'));
$setCfg((string)json_encode(['mode' => 'sequential', 'segments' => $po['segments'], 'extra' => true, 'examples' => []]));
[$e3, $r3] = validate_shipment(['company' => 'X', 'street' => 'S 1', 'postcode_city' => '1000 AA', 'country' => 'Netherlands', 'pallets' => '1', 'ctn' => '1', 'gross_kg' => '1', 'crn' => [1 => 'PO-12399', 2 => 'XYZ'], 'po' => []]);
check('with additional references, it is accepted as "other"', $e3 === [] && $r3[1]['ref_type'] === 'other');
$setCfg((string)json_encode(['mode' => 'reference', 'segments' => $custom['segments'], 'extra' => true, 'examples' => []]));
[$e4, , $sh4] = validate_shipment(['company' => 'X', 'street' => 'S 1', 'postcode_city' => '1000 AA', 'country' => 'Netherlands', 'pallets' => '1', 'ctn' => '1', 'gross_kg' => '1', 'crn' => [1 => '2611-ABC-09'], 'po' => []]);
[$e5, , $sh5] = validate_shipment(['company' => 'X', 'street' => 'S 1', 'postcode_city' => '1000 AA', 'country' => 'Netherlands', 'pallets' => '1', 'ctn' => '1', 'gross_kg' => '1', 'crn' => [1 => 'ABC'], 'po' => []]);
check('reference mode: SH from the first reference; wrong first reference = message, no crash', $e4 === [] && $sh4 === 'NL261109' && count($e5) === 1 && $sh5 === '' && src_has($e5[0], 'manual SH'));
$setCfg('{"mode":"sequential","segments":[],"extra":true,"examples":[]}');
[$e6, $r6, $sh6] = validate_shipment(['company' => 'X', 'street' => 'S 1', 'postcode_city' => '1000 AA', 'country' => 'Netherlands', 'pallets' => '1', 'ctn' => '1', 'gross_kg' => '1', 'crn' => [1 => 'anything / 123'], 'po' => []]);
check('free references (new installation): anything accepted, SH sequential', $e6 === [] && $sh6 === '' && $r6[0]['ref_type'] === 'other');
check('broken setting falls back to free references (never to a built-in format)', (static function () use ($setCfg): bool {
    $setCfg('{"mode":"reference","segments":[{"t":"lit","v":"<script>"}]}');
    $c = ref_config();
    return $c['segments'] === [] && $c['mode'] === 'sequential';
})());

// 4) sequential numbering on a real database: one monthly counter shared with manual numbering
$setCfg(null);
$ym = (new DateTimeImmutable('now', new DateTimeZone('Europe/Amsterdam')))->format('ym');
$pdo->beginTransaction();
$a = sh_manual_next($pdo);
$b = sh_sequence_next($pdo, '-');
$c = sh_sequence_next($pdo, '-');
$pdo->commit();
check('sequential SH = prefix + YYMM + "-" + 4 digits, same counter as manual numbering (never the same number)', $a === "NL{$ym}M0001" && $b === "NL{$ym}-0002" && $c === "NL{$ym}-0003");
$threw = false;
try {
    sh_sequence_next($pdo, '-');
} catch (LogicException $e) {
    $threw = true;
}
check('sequential numbering refuses to run outside the shipment transaction', $threw);
$ship = (string)file_get_contents($root . '/app/core/shipments.php');
check('save_shipment numbers sequential SHs inside the lock, after GET_LOCK', src_pos($ship, 'GET_LOCK("cmr_shipment_write"') < src_pos($ship, "\$sh=sh_sequence_next(\$pdo,'-')") && src_has($ship, "elseif(!\$manual&&ref_config()['mode']!=='reference'){\$needsAutoSequence=true;"));
check('a typed manual SH cannot imitate a sequential number', src_has($ship, "'\\d{4}-\\d{4,}\$/',\$sh)"));

// 5) the setup form (wizard step and p=references), saving through the real settings table
$pdo->exec("DELETE FROM settings WHERE setting_key='ref_config'");
$setCfg('{"mode":"sequential","segments":[],"extra":true,"examples":[]}');
$res = ref_setup_handle_post(['ref_example_1' => 'PO-12345', 'ref_example_2' => 'PO-12346', 'ref_example_3' => 'PO-20001', 'ref_action' => 'analyze', 'ref_test' => 'PO-55555']);
check('analyze shows the format and tests a reference, saves nothing', !$res['saved'] && $res['state']['analysis']['ok'] && $res['state']['test_ok'] === true && $pdo->query("SELECT COUNT(*) FROM settings WHERE setting_key='ref_config'")->fetchColumn() == 0);
$res = ref_setup_handle_post(['ref_example_1' => 'PO-12345', 'ref_example_2' => 'PO-12346', 'ref_example_3' => 'PO-20001', 'ref_action' => 'save']);
check('save requires the additional-references answer', !$res['saved'] && $res['state']['error'] === t('ref_err_extra'));
$res = ref_setup_handle_post(['ref_example_1' => '2611NNR370011', 'ref_example_2' => '2611NNR370012', 'ref_example_3' => '2612NNR380001', 'ref_extra' => '1', 'ref_mode' => 'reference', 'ref_action' => 'save']);
$saved = json_decode((string)$pdo->query("SELECT setting_value FROM settings WHERE setting_key='ref_config'")->fetchColumn(), true);
check('save learns again on the server and stores mode, format, answer and examples', $res['saved'] && $saved['mode'] === 'reference' && $saved['extra'] === true && count($saved['examples']) === 3 && ref_regex($saved['segments']) === ref_regex($inf['segments']));
check('what was saved is read back as the installation format (not silently replaced by the legacy one)', !ref_config()['legacy'] && ref_config()['mode'] === 'reference' && ref_regex(ref_config()['segments']) === ref_regex($inf['segments']));
$threwSave = false;
try {
    ref_config_save(array_fill(0, 13, ['t' => 'lit', 'v' => 'A']), 'sequential', true, []);
} catch (RuntimeException $e) {
    $threwSave = true;
}
check('ref_config_save refuses a format ref_config() would reject', $threwSave);
check('the change is recorded in the history', (int)$pdo->query("SELECT COUNT(*) FROM history WHERE event_type='Reference format changed'")->fetchColumn() === 1);
$res = ref_setup_handle_post(['ref_example_1' => 'PO-1', 'ref_example_2' => 'PO-2', 'ref_example_3' => 'PO-3', 'ref_extra' => '0', 'ref_mode' => 'reference', 'ref_action' => 'save']);
$saved = json_decode((string)$pdo->query("SELECT setting_value FROM settings WHERE setting_key='ref_config'")->fetchColumn(), true);
check('a format without date is always saved as sequential, even if "reference" was sent', $res['saved'] && $saved['mode'] === 'sequential' && $saved['extra'] === false);
$res = ref_setup_handle_post(['ref_action' => 'free']);
check('"We have no fixed format" saves free references', $res['saved'] && $pdo->query("SELECT setting_value FROM settings WHERE setting_key='ref_config'")->fetchColumn() === '{"mode":"sequential","segments":[],"extra":true,"examples":[]}');

// 6) the same regular expression in the browser (the New CMR preview)
$node = trim((string)shell_exec('command -v node 2>/dev/null'));
if ($node !== '') {
    $re = ref_regex($custom['segments']);
    $js = 'const m=' . json_encode('2611QQQ05') . '.match(new RegExp(' . json_encode($re) . '));process.stdout.write(m&&m.groups?m.groups.yy+m.groups.mm+m.groups.num:"none");';
    $out = trim((string)shell_exec(escapeshellarg($node) . ' -e ' . escapeshellarg($js) . ' 2>&1'));
    check('the PHP pattern works unchanged in JavaScript (same SH parts)', $out === '261105');
} else {
    echo "SKIP JavaScript pattern check (node not available)\n";
}
$jsSrc = (string)file_get_contents($root . '/public/assets/shipment-form.js');
check('form script uses the configured pattern, no fixed NNR rule left', src_has($jsSrc, 'cfg.refRegex') && !str_contains($jsSrc, 'NNR'));

// 7) screens
$setup = (string)file_get_contents($root . '/app/views/setup.php');
check('wizard: 4 steps with References as step 2', src_has($setup, "\$steps = [1 => t('setup_step1'), 2 => t('ref_step'), 3 => t('setup_step2'), 4 => t('setup_step3')];") && src_has($setup, "require __DIR__ . '/partials/reference-form.php';"));
check('reference page asks admin.settings', src_has((string)file_get_contents($root . '/app/views/references.php'), "require_perm('admin.settings')")); // registered route: tests/front_controller_behaviour_test.php
check('settings show the current format with a change button', src_has((string)file_get_contents($root . '/app/views/settings.php'), 'id="references"'));
check('New CMR shows the expected format next to the references', src_has((string)file_get_contents($root . '/app/views/new.php'), 'ref-format-hint'));
$missing = [];
foreach (['en', 'pt', 'nl'] as $l) {
    $L = require "$root/lang/$l.php";
    foreach (['ref_title', 'ref_step', 'ref_intro', 'ref_extra_question', 'ref_mode_reference', 'ref_mode_sequential', 'ref_seg_date', 'ref_seg_num_range', 'ref_err_inconsistent', 'err_ref_pattern', 'ref_hint'] as $k) {
        if (($L[$k] ?? '') === '') {
            $missing[] = "$l:$k";
        }
    } if (!src_has((string)$L['err_sh_format'], '{pattern}')) {
        $missing[] = "$l:err_sh_format";
    }
}
check('texts in en/pt/nl', $missing === []);
exit($fail ? 1 : 0);
