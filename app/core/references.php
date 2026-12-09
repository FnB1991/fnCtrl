<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';
require_once __DIR__ . '/timezone.php';
/*
 * configurable reference format and shipment numbering.
 *
 * Until 1.4.0-pl3 the code only knew the reference format of the first installation and built the shipment number
 * (SH) from it. Each installation now has its own format, learned from 3 example references (ref_infer()), stored in
 * setting "ref_config" (JSON):
 *   mode     "reference"  SH = prefix + AAMM + number taken from the first reference (needs a date and a number)
 *            "sequential" SH = prefix + AAMM + "-" + 4-digit counter (shared counter with manual numbering)
 *   segments the pattern; [] = free references (anything is accepted, SH always sequential)
 *   extra    true = references that do not follow the pattern are accepted as additional references (PO, ...)
 *   examples the 3 examples the admin typed
 * No setting (installations from before 1.4.0-pl5): ref_config_learn_once() learns the format ONCE from the shipments
 * already stored (the same ref_infer() as the wizard, on 3 real first references) and saves it; with no such shipments
 * the installation gets free references. No reference format is written in the code (v1.4.0-pl5).
 *
 * References are compared NORMALIZED (normalize_crn(): upper case, spaces - _ . / removed), as before.
 * Segments: date (YY + MM), lit (fixed text), num (digits, min..max; max null = no limit), alpha (letters, min..max).
 */

/**
 * The free configuration of a new installation until the admin gives examples.
 * @return array{mode:string,segments:list<array<mixed>>,extra:bool,examples:list<string>,legacy:bool}
 */
function ref_config_free(): array
{
    return ['mode' => 'sequential', 'segments' => [], 'extra' => true, 'examples' => [], 'legacy' => false];
}

/** @param mixed $segments */
function ref_segments_valid($segments): bool
{
    if (!is_array($segments) || count($segments) > 12) {
        return false;
    }
    foreach ($segments as $s) {
        if (!is_array($s)) {
            return false;
        }
        $t = $s['t'] ?? '';
        if ($t === 'date') {
            continue;
        }
        if ($t === 'lit') {
            if (!is_string($s['v'] ?? null) || !preg_match('/^[A-Z0-9]{1,20}$/', $s['v'])) {
                return false;
            } continue;
        }
        if ($t === 'num' || $t === 'alpha' || $t === 'alnum') {
            $min = $s['min'] ?? null;
            $max = $s['max'] ?? null;
            if (!is_int($min) || $min < 1 || $min > 40) {
                return false;
            }
            if ($max !== null && (!is_int($max) || $max < $min || $max > 40)) {
                return false;
            }
            continue;
        }
        return false;
    }
    return true;
}

/** @return array{mode:string,segments:list<array<mixed>>,extra:bool,examples:list<string>,legacy:bool} */
function ref_config(): array
{
    $raw = setting('ref_config', '');
    if ($raw === '') {
        return ref_config_learn_once();
    }
    $c = json_decode($raw, true);
    if (!is_array($c) || !ref_segments_valid($c['segments'] ?? null)) {
        return ref_config_free();
    }
    $segments = array_values(array_filter((array)$c['segments'], 'is_array')); // validated above: every segment is an array
    $mode = ($c['mode'] ?? '') === 'reference' && ref_can_build_sh($segments) ? 'reference' : 'sequential';
    $examples = array_values(array_filter(to_str_list(is_array($c['examples'] ?? null) ? $c['examples'] : []), static fn (string $e): bool => $e !== ''));
    return ['mode' => $mode, 'segments' => $segments, 'extra' => !empty($c['extra']), 'examples' => array_slice($examples, 0, 3), 'legacy' => false];
}

/**
 * an installation without "ref_config" (updated from before 1.4.0-pl5) learns its format once from its own
 * data: the 3 most recent FIRST references the old code classified as main references (ref_type 'crn', position 1).
 * The counter keeps the old open length (1 or more digits), so the learned rules accept exactly what was accepted
 * before. No such references (or nothing learnable) = free references. The result is saved and recorded in the history.
 * @return array{mode:string,segments:list<array<mixed>>,extra:bool,examples:list<string>,legacy:bool}
 */
function ref_config_learn_once(): array
{
    $cfg = ref_config_free();
    if (isset($GLOBALS['_ref_learn_free'])) {
        return $cfg;
    } // already found nothing usable during this request
    try {
        // first references of shipments numbered automatically: the old code built their SH from them, so they followed
        // the full rule (valid month included)
        $rows = pdo_query(db(), "SELECT r.ref_value FROM shipment_refs r JOIN shipments s ON s.sh=r.sh WHERE r.ref_type='crn' AND r.position=1 AND s.sh_mode='auto' ORDER BY r.id DESC LIMIT 60")->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        return $cfg; // no tables (yet): free for this request, learn again on the next one
    }
    $refs = array_values(array_unique(to_str_list($rows)));
    // every group of 3 (all 60 references) is a candidate; each candidate is checked against the whole sample
    // and the one that accepts the most references wins (a tie keeps the newer group). It must accept at least half of
    // the sample, so one odd group cannot impose its format on the installation.
    $best = null;
    $bestHits = 0;
    for ($k = 0; $k + 3 <= count($refs); $k++) { // every window of 3 consecutive references
        $examples = array_slice($refs, $k, 3);
        $r = ref_infer($examples);
        if (!$r['ok'] || !$r['can_reference']) {
            continue;
        }
        $segments = $r['segments'];
        for ($i = count($segments) - 1; $i >= 0; $i--) {
            if ($segments[$i]['t'] === 'num') {
                $segments[$i]['min'] = 1;
                $segments[$i]['max'] = null;
                break;
            }
        }
        $candidate = ['mode' => 'reference', 'segments' => $segments, 'extra' => true, 'examples' => $examples, 'legacy' => false];
        $hits = 0;
        foreach ($refs as $ref) {
            if (ref_match($ref, $candidate, true) !== null) {
                $hits++;
            }
        }
        if ($hits > $bestHits) {
            $best = $candidate;
            $bestHits = $hits;
        }
    }
    // nothing usable: free for now, nothing saved and nothing recorded, so a later request learns once shipments exist
    if ($best === null || $bestHits * 2 < count($refs)) {
        return $GLOBALS['_ref_learn_free'] = $cfg;
    }
    $cfg = $best;
    $json = (string)json_encode(['mode' => $cfg['mode'], 'segments' => $cfg['segments'], 'extra' => $cfg['extra'], 'examples' => $cfg['examples']], JSON_UNESCAPED_UNICODE);
    $details = ref_describe($cfg['segments']) . ' · ' . 'from ' . implode(', ', $cfg['examples']) . " (matches $bestHits of " . count($refs) . ')';
    return ref_config_first_save($json, $details) ?? $cfg;
}

/**
 * save a learned format only if no format exists yet (INSERT IGNORE on the unique key: never overwrites a
 * format an admin saved meanwhile, and two parallel requests cannot both write). The history event is written in the
 * same transaction, only by the request that actually inserted. Returns the stored format when another request or an
 * admin was first, or null when this request's format was stored (or nothing could be stored: use it for this request).
 * @return array{mode:string,segments:list<array<mixed>>,extra:bool,examples:list<string>,legacy:bool}|null
 */
function ref_config_first_save(string $json, string $details): ?array
{
    $pdo = db();
    $began = false;
    try {
        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $began = true;
        }
        $st = $pdo->prepare('INSERT IGNORE INTO settings(setting_key,setting_value) VALUES(?,?)');
        $st->execute(['ref_config', $json]);
        $inserted = $st->rowCount() === 1;
        if ($inserted) {
            add_history(null, 'Reference format learned', null, $json, null, $details, 'system');
        }
        if ($began) {
            $pdo->commit();
            $began = false;
        }
    } catch (Throwable $e) {
        if ($began) {
            try {
                $pdo->rollBack();
            } catch (Throwable $ignored) {
            }
        }
        return null; // could not save: use it for this request only, learn again on the next one
    }
    if ($inserted) {
        settings_cache_put('ref_config', $json);
        return null;
    }
    // someone else was first: use what is stored
    $st = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key=?');
    $st->execute(['ref_config']);
    $stored = $st->fetchColumn();
    if (!is_string($stored) || $stored === '') {
        return null;
    }
    settings_cache_put('ref_config', $stored);
    return ref_config();
}

/**
 * A shipment number can be built from the reference only when the pattern has a date followed later by a number.
 * @param array<mixed> $segments
 */
function ref_can_build_sh(array $segments): bool
{
    $seenDate = false;
    foreach ($segments as $s) {
        $s = to_arr($s);
        if (($s['t'] ?? '') === 'date') {
            $seenDate = true;
        }
        // 2026-11-24: 'alnum' (a digit run with one embedded letter, e.g. "3C0009") works as the counter too -- the
        // SH simply carries that letter along, same as it already carries whatever digits the reference has.
        elseif (in_array($s['t'] ?? '', ['num', 'alnum'], true) && $seenDate) {
            return true;
        }
    }
    return false;
}

/**
 * The pattern as a regular expression that works in PHP (PCRE) and in JavaScript.
 * Named groups: yy, mm (date) and num (the LAST number after the date: the counter used for the SH).
 * $strictDate: month must be 01-12 (the old rule for the first reference); loose = any 2 digits (old "is a CRN" rule).
 * @param array<mixed> $segments
 */
function ref_regex(array $segments, bool $strictDate = true, bool $relaxLiterals = false): string
{
    if ($segments === []) {
        return '';
    }
    $lastNum = -1;
    $seenDate = false;
    foreach ($segments as $i => $s) {
        if ((to_arr($s)['t'] ?? '') === 'date') {
            $seenDate = true;
        } if (in_array(to_arr($s)['t'] ?? '', ['num', 'alnum'], true) && $seenDate) {
            $lastNum = $i;
        }
    }
    $re = '';
    foreach ($segments as $i => $s) {
        $q = static fn (int $min, ?int $max): string => $max === null ? '{' . $min . ',}' : ($min === $max ? '{' . $min . '}' : '{' . $min . ',' . $max . '}');
        switch (to_arr($s)['t']) {
            case 'date': $re .= $strictDate ? '(?<yy>\d{2})(?<mm>0[1-9]|1[0-2])' : '(?<yy>\d{2})(?<mm>\d{2})';
                break;
            case 'lit':
                // 2026-11-24, $relaxLiterals: same length and character class as the learned literal, but any value --
                // used by ref_shape_match() to recognize a reference that otherwise follows the installation's format
                // exactly, when a block the wizard's 3 examples happened to learn as fixed text turns out to vary.
                $v = to_str(to_arr($s)['v']);
                $re .= $relaxLiterals ? (ctype_digit($v) ? '\d' : '[A-Z]') . '{' . strlen($v) . '}' : preg_quote($v, '/');
                break;
            case 'num': $re .= ($i === $lastNum ? '(?<num>\d' : '(?:\d') . $q(to_int(to_arr($s)['min']), to_arr($s)['max'] === null ? null : to_int(to_arr($s)['max'])) . ')';
                break;
            case 'alpha': $re .= '[A-Z]' . $q(to_int(to_arr($s)['min']), to_arr($s)['max'] === null ? null : to_int(to_arr($s)['max']));
                break;
                // 2026-11-24: a digit run with exactly one embedded letter (e.g. "3C0009") -- [A-Z0-9] is loose (it would
                // also accept an all-digit or all-letter value of the same length), which is fine: this segment only
                // ever appears where the 3 learned examples actually needed that flexibility.
            case 'alnum': $re .= ($i === $lastNum ? '(?<num>[A-Z0-9]' : '(?:[A-Z0-9]') . $q(to_int(to_arr($s)['min']), to_arr($s)['max'] === null ? null : to_int(to_arr($s)['max'])) . ')';
                break;
        }
    }
    return '^' . $re . '$';
}

/**
 * 2026-11-24: true when $reference follows $cfg's segments in shape (same block lengths and character classes, same
 * date position) even if a literal block's exact text differs -- see ref_regex()'s $relaxLiterals. Used to decide
 * whether a reference that fails ref_match() strictly is still "the same format" and can get an SH via
 * sh_from_reference_tail(), rather than being refused outright or pushed into the disconnected sh_counters sequence.
 * @param array<mixed> $cfg
 */
function ref_shape_match(string $reference, array $cfg): bool
{
    $re = ref_regex(to_arr($cfg['segments']), false, true);
    if ($re === '') {
        return false;
    }
    $n = normalize_crn($reference);
    return $n !== '' && (bool)preg_match('/' . $re . '/', $n);
}

/**
 * @return array<string,string>|null the named groups when the reference follows the pattern
 * @param array<mixed> $cfg
 */
function ref_match(string $reference, array $cfg, bool $strictDate = true): ?array
{
    $re = ref_regex(to_arr($cfg['segments']), $strictDate);
    if ($re === '') {
        return null;
    }
    $n = normalize_crn($reference);
    if ($n === '' || !preg_match('/' . $re . '/', $n, $m)) {
        return null;
    }
    return array_filter($m, static fn ($k): bool => is_string($k), ARRAY_FILTER_USE_KEY);
}

/**
 * SH from the first reference (mode "reference"). Throws when the reference does not follow the pattern.
 * @param array<mixed> $cfg
 */
function sh_from_reference(string $reference, array $cfg, string $prefix): string
{
    $m = ref_match($reference, $cfg, true);
    if ($m === null || !isset($m['yy'], $m['mm'], $m['num'])) {
        throw new RuntimeException(t('err_invalid_crn', ['example' => ref_example_text($cfg)]));
    }
    return $prefix . $m['yy'] . $m['mm'] . $m['num'];
}

/**
 * 2026-11-24: SH for a reference that looks like a real reference but does not match the installation's learned
 * segments exactly (e.g. a letter block the wizard's 3 examples happened to learn as fixed text turns out to vary
 * in practice). Used only as a fallback when sh_from_reference() would otherwise refuse the reference outright --
 * it keeps the SH in the same prefix+YYMM+6-char family instead of falling through to the unrelated, disconnected
 * sh_counters sequence (sh_sequence_next()/sh_manual_next()), which is what produced the "wrong sequence" symptom.
 * YYMM is always today's date (app timezone) -- same as sh_sequence_next() -- not read from the reference, so
 * this works even for a reference with no date of its own. The last 6 characters of the reference (after the
 * reference's own leading YYMM-looking date is stripped, if there is one) become the suffix, letters included.
 */
function sh_from_reference_tail(string $reference, string $prefix): string
{
    $n = normalize_crn($reference);
    if ($n === '') {
        throw new RuntimeException(t('err_invalid_crn', ['example' => 'ABC2611001']));
    }
    $yyNow = (int)((new DateTimeImmutable('now', app_timezone()))->format('y'));
    if (preg_match('/^(\d{2})(0[1-9]|1[0-2])(.*)$/', $n, $m) && (int)$m[1] >= $yyNow - 5 && (int)$m[1] <= $yyNow + 1) {
        $rest = $m[3];
    } else {
        $rest = $n;
    }
    $tail = mb_substr($rest, -6);
    if ($tail === '') {
        $tail = mb_substr($n, -6);
    }
    if (mb_strlen($tail) < 6) {
        $tail = str_pad($tail, 6, '0', STR_PAD_LEFT);
    }
    $period = (new DateTimeImmutable('now', app_timezone()))->format('ym');
    return $prefix . $period . $tail;
}

/** Next number of the shared monthly counter: prefix + YYMM + marker + 4 digits ("M" manual, "-" sequential mode). */
function sh_sequence_next(PDO $pdo, string $marker): string
{
    if (!$pdo->inTransaction()) {
        throw new LogicException('sh_sequence_next() must run inside the shipment transaction');
    }
    $period = (new DateTimeImmutable('now', app_timezone()))->format('ym');
    $prefix = setting('sh_prefix', 'NL');
    $pdo->prepare('INSERT IGNORE INTO sh_counters(period,last_no) VALUES(?,0)')->execute([$period]);
    $q = $pdo->prepare('SELECT last_no FROM sh_counters WHERE period=? FOR UPDATE');
    $q->execute([$period]);
    $n = (int)$q->fetchColumn() + 1;
    $pdo->prepare('UPDATE sh_counters SET last_no=? WHERE period=?')->execute([$n, $period]);
    return $prefix . $period . $marker . str_pad((string)$n, 4, '0', STR_PAD_LEFT);
}

/**
 * Learns the pattern from 3 example references.
 * @param list<string> $examples
 * @return array{ok:false,error:string}|array{ok:true,segments:list<array<mixed>>,can_reference:bool,normalized:list<string>}
 */
function ref_infer(array $examples, ?int $currentYear = null): array
{
    $norm = [];
    foreach ($examples as $e) {
        $n = normalize_crn((string)$e);
        if ($n === '') {
            return ['ok' => false, 'error' => 'ref_err_three'];
        }
        if (mb_strlen($n) > 40) {
            return ['ok' => false, 'error' => 'ref_err_long'];
        }
        $norm[] = $n;
    }
    if (count($norm) !== 3) {
        return ['ok' => false, 'error' => 'ref_err_three'];
    }
    // 2026-11-24 (post-release review): a real reference can embed a single letter inside what is otherwise one
    // digit run (e.g. "3C0009", "3D0035" -- seen in production). Matched as ONE token (the first alternative,
    // tried before the plain digit/letter alternatives) so a reference like "2610xyz3D0035" tokenizes with the
    // same shape (date, lit, counter) as "2611xyz700120" instead of splitting into 5 tokens and failing as
    // "inconsistent". A run of several letters never matches here, only a lone letter directly between two digit
    // runs.
    $tokens = [];
    foreach ($norm as $n) {
        preg_match_all('/[0-9]+[A-Z][0-9]+|[A-Z]+|[0-9]+|[^A-Z0-9]+/u', $n, $m);
        $tokens[] = array_map(static fn (string $tk): array => ['k' => ctype_digit($tk) ? 'd' : (ctype_alpha($tk) ? 'a' : (ctype_alnum($tk) ? 'm' : 's')), 'v' => $tk], $m[0]);
    }
    // 2026-11-24: for the shape check (and for deciding "is this a digit-ish position"), a plain digit run ('d')
    // and a digit run with one embedded letter ('m') count as the same kind -- one example can read "700120" while
    // another reads "3D0035" at the same position, and that's still a consistent shape, not a mismatch.
    $canon = static fn (string $k): string => $k === 'm' ? 'd' : $k;
    $shape = static fn (array $t): string => implode('', array_map(static fn (mixed $tok) => $canon(to_str(to_arr($tok)['k'] ?? '')), $t));
    if ($shape($tokens[0]) !== $shape($tokens[1]) || $shape($tokens[0]) !== $shape($tokens[2])) {
        return ['ok' => false, 'error' => 'ref_err_inconsistent'];
    }
    $yy = ($currentYear ?? (int)date('Y')) % 100;
    $count = count($tokens[0]);
    $digitPositions = [];
    for ($i = 0; $i < $count; $i++) {
        if (in_array($canon($tokens[0][$i]['k']), ['d'], true)) {
            $digitPositions[] = $i;
        }
    }
    $lastDigit = $digitPositions === [] ? -1 : end($digitPositions);
    $segments = [];
    $dateUsed = false;
    for ($i = 0; $i < $count; $i++) {
        $vals = [$tokens[0][$i]['v'], $tokens[1][$i]['v'], $tokens[2][$i]['v']];
        $lens = array_map('strlen', $vals);
        $same = count(array_unique($vals)) === 1;
        // the position's real kind is 'm' if ANY of the 3 examples has an embedded letter there (e.g. only the
        // third example read "3D0035"), otherwise it's whatever the (now-identical-canonical) kind is.
        $kinds = [$tokens[0][$i]['k'], $tokens[1][$i]['k'], $tokens[2][$i]['k']];
        $kind = in_array('m', $kinds, true) ? 'm' : $tokens[0][$i]['k'];
        if ($kind === 's') {
            if (!$same) {
                return ['ok' => false, 'error' => 'ref_err_inconsistent'];
            }
            return ['ok' => false, 'error' => 'ref_err_symbols'];
        }
        if ($kind === 'a') {
            $segments[] = $same ? ['t' => 'lit', 'v' => $vals[0]] : ['t' => 'alpha', 'min' => min($lens), 'max' => max($lens)];
            continue;
        }
        // digits (or a digit run with one embedded letter, kind 'm'): the first PURE-digit block may start with a
        // date (YYMM, year close to today, month 01-12). A mixed block is never a date.
        if ($kind === 'd' && !$dateUsed && min($lens) >= 4) {
            $isDate = true;
            foreach ($vals as $v) {
                $y = (int)substr($v, 0, 2);
                $mo = (int)substr($v, 2, 2);
                if ($mo < 1 || $mo > 12 || $y < $yy - 5 || $y > $yy + 1) {
                    $isDate = false;
                    break;
                }
            }
            if ($isDate) {
                $dateUsed = true;
                $segments[] = ['t' => 'date'];
                $rest = array_map(static fn (string $v): string => substr($v, 4), $vals);
                $restLens = array_map('strlen', $rest);
                if (max($restLens) === 0) {
                    continue;
                }
                if (min($restLens) === 0) {
                    return ['ok' => false, 'error' => 'ref_err_inconsistent'];
                }
                $segments[] = ['t' => 'num', 'min' => min($restLens), 'max' => $i === $lastDigit ? min(40, max($restLens) + 2) : max($restLens)];
                continue;
            }
        }
        if ($same && $i !== $lastDigit) {
            $segments[] = ['t' => 'lit', 'v' => $vals[0]];
            continue;
        }
        // the last number (or mixed digit+single-letter block, kind 'm') is a counter: allow it to grow by 2 chars.
        $segments[] = ['t' => $kind === 'm' ? 'alnum' : 'num', 'min' => min($lens), 'max' => $i === $lastDigit ? min(40, max($lens) + 2) : max($lens)];
    }
    if (!ref_segments_valid($segments)) {
        return ['ok' => false, 'error' => 'ref_err_complex'];
    }
    foreach ($norm as $n) {
        if (!preg_match('/' . ref_regex($segments, true) . '/', $n)) {
            return ['ok' => false, 'error' => 'ref_err_inconsistent'];
        }
    }
    return ['ok' => true, 'segments' => $segments, 'can_reference' => ref_can_build_sh($segments), 'normalized' => $norm];
}

/**
 * The pattern in words, e.g. "year and month (YYMM) + ABC + number of 6 digits".
 * @param array<mixed> $segments
 */
function ref_describe(array $segments): string
{
    if ($segments === []) {
        return t('ref_free');
    }
    $parts = [];
    foreach ($segments as $s) {
        $s = to_arr($s);
        switch ($s['t']) {
            case 'date': $parts[] = t('ref_seg_date');
                break;
            case 'lit': $parts[] = '“' . to_str($s['v']) . '”';
                break;
            case 'num': case 'alpha': case 'alnum':
                $min = to_int($s['min']);
                $max = $s['max'];
                $what = $s['t'] === 'num' ? 'ref_seg_num' : ($s['t'] === 'alpha' ? 'ref_seg_alpha' : 'ref_seg_alnum');
                if ($max === null) {
                    $parts[] = t($what . '_min', ['min' => $min]);
                } elseif ($min === to_int($max)) {
                    $parts[] = t($what . '_exact', ['n' => $min]);
                } else {
                    $parts[] = t($what . '_range', ['min' => $min, 'max' => to_int($max)]);
                }
                break;
        }
    }
    return implode(' + ', $parts);
}

/**
 * An example of a valid reference for messages (first saved example, or one generated from the pattern).
 * @param array<mixed> $cfg
 */
function ref_example_text(array $cfg): string
{
    if (!empty($cfg['examples'])) {
        return to_str(to_arr($cfg['examples'])[0]);
    }
    $out = '';
    foreach (to_arr($cfg['segments']) as $s) {
        $s = to_arr($s);
        switch ($s['t']) {
            case 'date': $out .= (new DateTimeImmutable('now', app_timezone()))->format('ym');
                break;
            case 'lit': $out .= to_str($s['v']);
                break;
            case 'num': $out .= str_pad('1', max(1, to_int($s['min'])), '0', STR_PAD_LEFT);
                break;
            case 'alpha': $out .= str_repeat('A', max(1, to_int($s['min'])));
                break;
            case 'alnum': $out .= str_pad('1', max(1, to_int($s['min'])), '0', STR_PAD_LEFT);
                break;
        }
    }
    return $out;
}

/**
 * Saves a configuration (already validated) and records it in the history.
 * @param array<mixed> $segments
 * @param array<mixed> $examples
 */
function ref_config_save(array $segments, string $mode, bool $extra, array $examples): void
{
    if (!ref_segments_valid($segments)) {
        throw new RuntimeException(t('ref_err_complex'));
    }
    $before = setting('ref_config', '');
    $mode = $mode === 'reference' && ref_can_build_sh($segments) ? 'reference' : 'sequential';
    $json = (string)json_encode(['mode' => $mode, 'segments' => array_values($segments), 'extra' => $extra, 'examples' => array_values(array_slice(to_str_list($examples), 0, 3))], JSON_UNESCAPED_UNICODE);
    save_setting('ref_config', $json);
    add_history(null, 'Reference format changed', $before === '' ? 'none' : $before, $json, null, ref_describe($segments), 'web');
}

/**
 * Values the shipment form script needs (data attributes).
 * @return array<string,string>
 */
function ref_form_config(): array
{
    $c = ref_config();
    return ['refMode' => $c['mode'], 'refRegex' => ref_regex($c['segments'], true)];
}

/**
 * POST handler shared by the first-access wizard and the "Reference format" page (no JavaScript needed):
 *   action=analyze  learn the pattern from the 3 examples and show it (nothing saved)
 *   action=save     learn again on the server and save (never trusts a pattern sent by the browser)
 *   action=free     the company has no fixed format: any reference, shipment numbers always sequential
 * @return array{saved:bool,state:array<string,mixed>}
 * @param array<mixed> $post
 */
function ref_setup_handle_post(array $post): array
{
    $examples = [];
    for ($i = 1; $i <= 3; $i++) {
        $examples[] = mb_substr(trim(to_str($post['ref_example_' . $i] ?? '')), 0, 60);
    }
    $extra = to_str($post['ref_extra'] ?? '') === '1';
    $mode = to_str($post['ref_mode'] ?? 'reference') === 'sequential' ? 'sequential' : 'reference';
    $test = mb_substr(trim(to_str($post['ref_test'] ?? '')), 0, 60);
    $action = to_str($post['ref_action'] ?? 'analyze');
    $state = ['examples' => $examples, 'extra' => $extra, 'extra_answered' => isset($post['ref_extra']), 'mode' => $mode, 'test' => $test, 'analysis' => null, 'error' => '', 'test_ok' => null];
    if ($action === 'free') {
        $before = setting('ref_config', '');
        $json = '{"mode":"sequential","segments":[],"extra":true,"examples":[]}'; // same value the installer writes
        save_setting('ref_config', $json);
        add_history(null, 'Reference format changed', $before === '' ? 'none' : $before, $json, null, ref_describe([]), 'web');
        return ['saved' => true, 'state' => $state];
    }
    $r = ref_infer($examples);
    if (!$r['ok']) {
        $state['error'] = t((string)$r['error']);
        return ['saved' => false, 'state' => $state];
    }
    $state['analysis'] = $r;
    $cfg = ['mode' => $r['can_reference'] ? $mode : 'sequential', 'segments' => $r['segments'], 'extra' => $extra, 'examples' => $examples, 'legacy' => false];
    if ($test !== '') {
        $state['test_ok'] = ref_match($test, $cfg, true) !== null;
    }
    if ($action === 'save') {
        if (!$state['extra_answered']) {
            $state['error'] = t('ref_err_extra');
            return ['saved' => false, 'state' => $state];
        }
        ref_config_save($r['segments'], $cfg['mode'], $extra, $examples);
        return ['saved' => true, 'state' => $state];
    }
    return ['saved' => false, 'state' => $state];
}

/**
 * Initial form state from the saved configuration (for the "Reference format" page).
 * @return array<string,mixed>
 */
function ref_setup_state_from_config(): array
{
    $c = ref_config();
    $ex = $c['examples'];
    while (count($ex) < 3) {
        $ex[] = '';
    }
    return ['examples' => $ex, 'extra' => $c['extra'], 'extra_answered' => true, 'mode' => $c['mode'], 'test' => '', 'analysis' => null, 'error' => '', 'test_ok' => null];
}
