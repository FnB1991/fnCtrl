<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';
require_once __DIR__ . '/loading_group.php';
require_once __DIR__ . '/locks.php';
require_once __DIR__ . '/authz.php';
require_once __DIR__ . '/settings_values.php';
require_once __DIR__ . '/timezone.php';
require_once __DIR__.'/planned_transport.php'; // planned transport details, automatic CMR date, Outbound rows

/**
 * @param array<mixed> $d
 * @return array<mixed>
 */
function validate_shipment(array $d, bool $editing = false): array
{
    $errors = [];
    // 2.11.x UI-11: the first message for each form field, keyed by the field's name, so the New CMR form can mark
    // the field (aria-invalid) and show the message beside it; $errors keeps every message in order.
    $fields = [];
    $fail = static function (string $message, string $field = '') use (&$errors, &$fields): void {
        $errors[] = $message;
        if ($field !== '' && !isset($fields[$field])) {
            $fields[$field] = $message;
        }
    };
    $company = trim(to_str($d['company'] ?? ''));
    if ($company === '') {
        $fail(t('err_company_required'), 'company');
    }
    // the consignee's full address is required on the server too (CMR Convention art. 6: name and address of
    // the consignee), not only by the browser's "required" attribute
    foreach (['street' => 'street_label','postcode_city' => 'postcode_city_label','country' => 'country_label'] as $addrKey => $addrLabel) {
        if (trim(to_str($d[$addrKey] ?? '')) === '') {
            $fail(t('err_field_required', ['field' => t($addrLabel)]), $addrKey);
        }
    }
    // values longer than their database columns get a field message instead of a database error
    foreach (['company' => [190,'company_label'],'street' => [190,'street_label'],'postcode_city' => [190,'postcode_city_label'],'country' => [100,'country_label'],'goods' => [200,'goods'],'instructions' => [500,'hf_instructions'],'planned_carrier' => [150,'planned_carrier_label']] as $lenKey => [$lenMax,$lenLabel]) {
        if (mb_strlen(trim(to_str($d[$lenKey] ?? ''))) > $lenMax) {
            $fail(t('err_field_too_long', ['field' => t($lenLabel),'max' => $lenMax]), $lenKey);
        }
    }
    $p = filter_var($d['pallets'] ?? null, FILTER_VALIDATE_INT);
    if ($p === false || $p < 1 || $p > 99) {
        $fail(t('err_pallets'), 'pallets');
    }
    $ctn = filter_var($d['ctn'] ?? null, FILTER_VALIDATE_INT);
    if ($ctn === false || $ctn < 0 || $ctn > 9999999) {
        $fail(t('err_qty'), 'ctn');
    }
    // the gross weight is printed on the CMR, so it must be above zero and fit the column (10,2)
    if (!is_numeric($d['gross_kg'] ?? null) || (float)$d['gross_kg'] <= 0 || (float)$d['gross_kg'] > 99999999.99) {
        $fail(t('err_gross'), 'gross_kg');
    }
    $net = trim(to_str($d['net_kg_manual'] ?? ''));
    if ($net !== '' && (!is_numeric($net) || (float)$net < 0 || (float)$net > 99999999.99)) {
        $fail(t('err_net'), 'net_kg_manual');
    } elseif ($net !== '' && is_numeric($d['gross_kg'] ?? null) && (float)$net > (float)$d['gross_kg']) {
        $fail(t('err_net_above_gross'), 'net_kg_manual');
    }
    $lines = array_values(array_filter(array_map('trim', explode("\n", to_str($d['instructions'] ?? '')))));
    if (count($lines) > 4) {
        $fail(t('err_instructions'), 'instructions');
    }
    // optional planned transport details -- only their format is checked, none of them is required
    $planned = shipment_planned_transport($d);
    if ($planned['planned_pickup_date'] !== null) {
        $pd = $planned['planned_pickup_date'];
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $pd, $pm) || !checkdate((int)$pm[2], (int)$pm[3], (int)$pm[1]) || (int)$pm[1] < 2000 || (int)$pm[1] > 2099) {
            $fail(t('err_planned_pickup_date'), 'planned_pickup_date');
        }
    }
    if ($planned['planned_driver_name'] !== null && mb_strlen($planned['planned_driver_name']) > 100) {
        $fail(t('err_driver_name_length'), 'planned_driver_name');
    }
    foreach (['planned_truck_plate','planned_trailer_plate'] as $plateKey) {
        if ($planned[$plateKey] !== null && mb_strlen($planned[$plateKey]) > 40) {
            $fail(t('err_plate_length'), $plateKey);
            break;
        }
    }
    $refs = [];
    $amazon = is_amazon_name($company);
    // the installation's own reference format (ref_config(); learned once from existing shipments in pl5)
    $refCfg = ref_config();
    $refPattern = ref_describe($refCfg['segments']);
    $refExample = ref_example_text($refCfg);
    for ($i = 1;$i <= 10;$i++) {
        $value = mb_strtoupper(trim(to_str(to_arr($d['crn'] ?? null)[$i] ?? '')), 'UTF-8');
        $po = mb_strtoupper(trim(to_str(to_arr($d['po'] ?? null)[$i] ?? '')), 'UTF-8');
        if ($value === '') {
            if ($po !== '') {
                $fail(sprintf(t('err_po_no_ref'), $i), 'crn['.$i.']');
            }continue;
        }
        $normal = normalize_crn($value);
        $isCrn = ref_match($value, $refCfg, false) !== null;
        if (!$isCrn && !$refCfg['extra'] && $refCfg['segments'] !== []) {
            $fail(t('err_ref_pattern', ['n' => $i,'pattern' => $refPattern,'example' => $refExample]), 'crn['.$i.']');
        }
        if (mb_strlen($value) > 40) {
            $fail(sprintf(t('err_ref_length'), $i), 'crn['.$i.']');
        }
        if ($amazon && $po === '') {
            $fail(sprintf(t('err_amazon_po'), $i), 'po['.$i.']');
        }
        $refs[] = ['position' => $i,'ref_type' => $isCrn ? 'crn' : 'other','ref_value' => $isCrn ? $normal : $value,'crn' => $isCrn ? $normal : 'OTHER-'.strtoupper(substr(hash('sha256', $value), 0, 24)),'typed' => $value,'po' => $amazon ? $po : ''];
    }
    $manual = ($d['sh_mode'] ?? 'auto') === 'manual';
    if (!$manual && count($refs) === 0) {
        $fail(t('err_first_ref'), 'crn[1]');
    }
    if ($manual) {
        $reason = trim(to_str($d['manual_reason'] ?? ''));
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 200) {
            $fail(t('err_manual_reason'), 'manual_reason');
        }
    }
    $seen = [];
    foreach ($refs as $r) {
        if ($r['ref_type'] === 'crn') {
            if (isset($seen[$r['ref_value']])) {
                $fail(t('err_duplicate_crn'));
            }$seen[$r['ref_value']] = true;
        }
    }
    $prefix = setting('sh_prefix', 'NL');
    $first = $refs[0]['typed'] ?? '';
    $firstOk = $first !== '' && ref_match($first, $refCfg, true) !== null;
    // 2026-11-24: a first reference that follows the installation's format in shape (same block lengths/classes, same
    // date position) but not in the exact text of a literal block -- e.g. the wizard's 3 examples happened to learn a
    // letter block as fixed text that turns out to vary in practice -- is no longer a hard error. The SH is built from
    // its own tail (sh_from_reference_tail()) instead of refusing the shipment or falling through to the disconnected
    // sh_counters sequence. A reference that does not even match the shape (wrong structure entirely) is still refused.
    $firstShape = $first !== '' && ref_shape_match($first, $refCfg);
    // an existing shipment keeps its SH, so its (possibly older-format) first reference is not re-checked
    if (!$editing && !$manual && $refCfg['mode'] === 'reference' && $first !== '' && !$firstOk && !$firstShape) {
        $fail(t('err_sh_format', ['pattern' => $refPattern,'example' => $refExample]), 'crn[1]');
    }
    // mode "reference": SH from the first reference (exact match, or tail fallback when the shape matches but a
    // literal block's text does not); mode "sequential": numbered in save_shipment() inside the transaction
    $sh = '';
    if (!$manual && $refCfg['mode'] === 'reference' && $first !== '') {
        if ($firstOk) {
            $sh = sh_from_reference($first, $refCfg, $prefix);
        } elseif ($firstShape) {
            $sh = sh_from_reference_tail($first, $prefix);
        }
    }
    if ($manual && ($d['manual_sh_kind'] ?? 'sequence') === 'typed') {
        $sh = strtoupper(trim(to_str($d['manual_sh'] ?? '')));
        if (!preg_match('/^[A-Z0-9-]{3,20}$/', $sh)) {
            $fail(t('err_typed_sh'), 'manual_sh');
        }
        if (preg_match('/^'.preg_quote($prefix, '/').'\d{5,}$/', $sh) || preg_match('/^'.preg_quote($prefix, '/').'\d{4}-\d{4,}$/', $sh)) {
            $fail(t('err_typed_auto'), 'manual_sh');
        }
    }
    return [$errors,$refs,$sh,$amazon,$manual,$fields];
}
/**
 * @param array<mixed> $d
 * @return array<mixed>
 */
function customer_snapshot(array $d): array
{
    $raw = [
        'company' => normalize_address_commas(clean_spaces(to_str($d['company']))),
        'street' => trim(to_str($d['street'] ?? '')),
        'postcode_city' => trim(to_str($d['postcode_city'] ?? '')),
        'country' => trim(to_str($d['country'] ?? '')),
        'country_iso' => strtoupper(trim(to_str($d['country_iso'] ?? country_iso(to_str($d['country'] ?? ''))))),
    ];
    // 2.7.2: a known country or abbreviation ("NL", "Holanda", "D") is saved as its full English name and ISO code
    if (function_exists('country_canonical')) {
        [$raw['country'], $raw['country_iso']] = country_canonical($raw['country'], $raw['country_iso']);
    }
    if (function_exists('customer_normalize') && setting('customer_auto_normalize', '1') === '1') {
        $raw = customer_normalize($raw)['data'];
    }
    return $raw;
}
/**
 * 2.5.0: a New CMR for a customer that is already saved prints the saved details, in their standardized form, not
 * the way they were typed this time ("acme gmbh" typed, "Acme GmbH" printed). If the saved record itself was never
 * standardized (older data), it is standardized now, with a history entry.
 *
 * @param array<mixed> $snapshot
 * @return array<mixed>
 */
function shipment_use_saved_customer(PDO $pdo, int $customerId, array $snapshot, string $sh): array
{
    $q = $pdo->prepare('SELECT * FROM customers WHERE id=? FOR UPDATE');
    $q->execute([$customerId]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return $snapshot;
    }
    $fields = ['company','street','postcode_city','country','country_iso'];
    $saved = array_intersect_key($row, array_flip($fields));
    if (setting('customer_auto_normalize', '1') === '1') {
        $std = customer_normalize($saved)['data'];
        $changed = [];
        foreach ($fields as $f) {
            if (to_str($std[$f] ?? '') !== to_str($row[$f] ?? '')) {
                $changed[$f] = to_str($std[$f] ?? '');
            }
        }
        if ($changed) {
            $sets = [];
            $params = [];
            foreach ($changed as $f => $v) {
                $sets[] = $f.'=?';
                $params[] = $v;
            }$params[] = $customerId;
            $pdo->prepare('UPDATE customers SET '.implode(',', $sets).' WHERE id=?')->execute($params);
            $after = $pdo->prepare('SELECT * FROM customers WHERE id=?');
            $after->execute([$customerId]);
            audit_party_change('customer', $customerId, $row, $after->fetch(PDO::FETCH_ASSOC) ?: null, 'Customer updated', $sh, 'Customer details standardized (SH '.$sh.')');
        }
        $saved = $std;
    }
    foreach ($fields as $f) {
        if (trim(to_str($saved[$f] ?? '')) !== '') {
            $snapshot[$f] = to_str($saved[$f]);
        }
    }
    return $snapshot;
}
/** @param array<mixed> $snapshot */
function find_matching_customer(array $snapshot, ?PDO $pdo = null): ?int
{
    $pdo ??= db();
    // The setting controls only fuzzy/normalized identity-key reuse.
    // The exact legacy lookup below remains enabled for backward compatibility.
    if (setting('customer_auto_reuse', '1') === '1' && db_column_exists('customers', 'identity_key')) {
        $key = customer_identity_key($snapshot);
        $q = $pdo->prepare('SELECT id FROM customers WHERE active=1 AND identity_key=? ORDER BY id LIMIT 1');
        $q->execute([$key]);
        $id = $q->fetchColumn();
        if ($id !== false && $id !== null) {
            return (int)$id;
        }
        // During the 200-row backfill, compare calculated keys for rows not yet populated.
        $q = pdo_query($pdo, "SELECT id,company,street,postcode_city,country_iso FROM customers WHERE active=1 AND (identity_key IS NULL OR identity_key='') ORDER BY id");
        while ($r = $q->fetch(PDO::FETCH_ASSOC)) {
            if (hash_equals($key, customer_identity_key($r))) {
                return to_int($r['id']);
            }
        }
    }
    $rawStreet = to_str($snapshot['street'] ?? '');
    $rawPc = to_str($snapshot['postcode_city'] ?? '');
    $normalizedStreet = normalize_address_commas($rawStreet);
    $normalizedPc = normalize_address_commas($rawPc);
    $legacy = $pdo->prepare('SELECT id FROM customers WHERE active=1 AND company=? AND country_iso=? AND ((street=? AND postcode_city=?) OR (street=? AND postcode_city=?)) ORDER BY id LIMIT 1');
    $legacy->execute([to_str($snapshot['company']),to_str($snapshot['country_iso'] ?? ''),$rawStreet,$rawPc,$normalizedStreet,$normalizedPc]);
    $legacyId = $legacy->fetchColumn();
    if ($legacyId !== false && $legacyId !== null) {
        return (int)$legacyId;
    }
    // Legacy no-match contract: return ($id===false||$id===null||$id==='')?null:(int)$id;
    return null;
}
/**
 * @param array<mixed> $snapshot
 * @param array<mixed> $d
 */
function customer_insert_from_shipment(PDO $pdo, array $snapshot, array $d): int
{
    $cols = ['company','street','postcode_city','country','country_iso'];
    $vals = [$snapshot['company'],normalize_address_commas(to_str($snapshot['street'])),normalize_address_commas(to_str($snapshot['postcode_city'])),$snapshot['country'],$snapshot['country_iso']];
    if (db_column_exists('customers', 'vat_number')) {
        $cols[] = 'vat_number';
        $vals[] = trim(to_str($d['customer_vat_number'] ?? ''));
    }
    if (db_column_exists('customers', 'identity_key')) {
        $cols[] = 'identity_key';
        $vals[] = customer_identity_key($snapshot);
    }
    if (db_column_exists('customers', 'verified_at')) {
        $cols[] = 'verified_at';
        $v = trim(to_str($d['customer_verified_at'] ?? ''));
        $vals[] = $v !== '' ? $v : null;
    }
    if (db_column_exists('customers', 'verified_source')) {
        $cols[] = 'verified_source';
        $v = trim(to_str($d['customer_verified_source'] ?? ''));
        $vals[] = $v !== '' ? $v : null;
    }
    $pdo->prepare('INSERT INTO customers('.implode(',', $cols).') VALUES('.implode(',', array_fill(0, count($cols), '?')).')')->execute($vals);
    $newId = (int)$pdo->lastInsertId();
    if (setting('customer_auto_reuse', '1') === '1') {
        foreach (customer_quality_find_suspects($snapshot, $newId) as $suspect) {
            $suspect = to_arr($suspect);
            customer_review_enqueue($newId, 'duplicate_suspect', $snapshot, $suspect, to_int($suspect['id']));
        }
    }
    return $newId;
}
/**
 * what a correction actually changes, compared with the stored shipment (no free-text reason any more).
 * 'printed' = anything on the printed CMR or the pallet labels (recipient, Amazon flag, pallets, cartons, weights,
 * goods, instructions, planned carrier = box 16, references) plus the customer VAT number, which keeps the full
 * correction behaviour; 'planned' = the four planned transport fields from 2.2.0, which are never printed.
 * Each list is label => [old, new], only for fields whose value differs. Pure function, no database access.
 * @param array<mixed> $old
 * @param array<mixed> $oldRefs
 * @param array<mixed> $snapshot
 * @param array<mixed> $d
 * @param array<mixed> $refs
 * @return array{printed:array<string, array{0:mixed,1:mixed}>, planned:array<string, array{0:mixed,1:mixed}>}
 */
function shipment_correction_diff(array $old, array $oldRefs, array $snapshot, array $d, array $refs, bool $amazon, bool $plannedReady, ?string $oldVat = null): array
{
    $text = static fn (mixed $v): string => trim(str_replace(["\r\n", "\r"], "\n", to_str($v ?? '')));
    $kg = static fn (mixed $v): string => ($v === null || trim(to_str($v)) === '') ? '' : number_format(to_float($v), 2, '.', '');
    $goods = shipment_goods($d);
    $refList = static function (array $rows, string $typedKey): array {
        usort($rows, static fn (mixed $a, mixed $b): int => to_int(to_arr($a)['position'] ?? 0) <=> to_int(to_arr($b)['position'] ?? 0));
        $key = [];
        $shown = [];
        foreach ($rows as $r) {
            $r = to_arr($r);
            $typed = trim(to_str(($r[$typedKey] ?? '')));
            $value = trim(to_str(($r['ref_value'] ?? '')));
            $po = trim(to_str(($r['po'] ?? '')));
            // compared on the canonical value (what the correction form shows and posts back), not on the typed
            // display text: an unchanged reference must not count as a change because its display form differs
            $key[] = to_str(($r['ref_type'] ?? '')).'|'.$value.'|'.$po;
            $shown[] = ($value !== '' ? $value : $typed).($po !== '' ? ' (PO '.$po.')' : '');
        }
        return [implode("\n", $key), implode(', ', $shown)];
    };
    [$oldRefKey, $oldRefText] = $refList($oldRefs, 'crn_display');
    [$newRefKey, $newRefText] = $refList($refs, 'typed');
    $printed = [
        'Company' => [$text($old['company'] ?? ''), $text($snapshot['company'] ?? '')],
        'Street' => [$text($old['street'] ?? ''), $text($snapshot['street'] ?? '')],
        'Postcode / city' => [$text($old['postcode_city'] ?? ''), $text($snapshot['postcode_city'] ?? '')],
        'Country' => [$text($old['country'] ?? ''), $text($snapshot['country'] ?? '')],
        'Country code' => [$text($old['country_iso'] ?? ''), $text($snapshot['country_iso'] ?? '')],
        'Amazon shipment' => [to_int($old['is_amazon'] ?? 0) === 1 ? 'yes' : 'no', $amazon ? 'yes' : 'no'],
        'Pallets' => [(string)to_int($old['pallets'] ?? 0), (string)to_int($d['pallets'] ?? 0)],
        'Cartons' => [(string)to_int($old['ctn'] ?? 0), (string)to_int($d['ctn'] ?? 0)],
        'Gross weight (kg)' => [$kg($old['gross_kg'] ?? null), $kg($d['gross_kg'] ?? null)],
        'Net weight (kg)' => [$kg($old['net_kg_manual'] ?? null), $kg($d['net_kg_manual'] ?? null)],
        'Goods' => [$text($old['goods'] ?? ''), $goods],
        'Instructions' => [$text($old['instructions'] ?? ''), $text($d['instructions'] ?? '')],
        'Planned carrier' => [$text($old['planned_carrier'] ?? ''), $text($d['planned_carrier'] ?? '')],
    ];
    if ($oldVat !== null && array_key_exists('customer_vat_number', $d)) {
        $printed['Customer VAT number'] = [$text($oldVat), $text($d['customer_vat_number'])];
    }
    $printed = array_filter($printed, static fn (array $p): bool => $p[0] !== $p[1]);
    if ($oldRefKey !== $newRefKey) {
        $printed['References'] = [$oldRefText, $newRefText];
    }
    $planned = [];
    if ($plannedReady) {
        $new = shipment_planned_transport($d);
        foreach (['planned_pickup_date' => 'Planned pickup date', 'planned_driver_name' => 'Planned driver', 'planned_truck_plate' => 'Planned truck plate', 'planned_trailer_plate' => 'Planned trailer plate'] as $col => $label) {
            $o = $text($old[$col] ?? '');
            $n = $text($new[$col] ?? '');
            if ($o !== $n) {
                $planned[$label] = [$o, $n];
            }
        }
    }
    return ['printed' => $printed, 'planned' => $planned];
}
/**
 * "Pallets: 2 → 3; Driver: — → J. Smith" for the history log (English, like the rest of the technical log).
 * @param array<string, array{0:mixed,1:mixed}> $changes
 */
function shipment_correction_diff_text(array $changes): string
{
    $show = static function (string $v): string {
        $v = str_replace("\n", ' / ', $v);
        if ($v === '') {
            return '—';
        } return mb_strlen($v) > 120 ? mb_substr($v, 0, 117).'...' : $v;
    };
    $parts = [];
    foreach ($changes as $label => [$o, $n]) {
        $parts[] = $label.': '.$show(to_str($o)).' → '.$show(to_str($n));
    }
    return implode('; ', $parts);
}
/*
 * Shipment writes. Every write (create, correct, load, revert, cancel) runs in one transaction under the
 * schema-scoped named lock "cmr_shipment_write" (DB-01), taken by shipment_write_locked().
 */
const FN_SHIPMENT_LOCK = 'cmr_shipment_write';

/**
 * Runs $work($pdo) in a transaction holding the shipment write lock; commits when it returns, rolls back on any
 * exception. The lock is released only when it was obtained; a lock timeout refuses the write (err_shipment_lock).
 * @template T
 * @param callable(PDO):T $work
 * @return T
 */
function shipment_write_locked(callable $work): mixed
{
    $pdo = db();
    $pdo->beginTransaction();
    $locked = false;
    try {
        $locked = db_named_lock($pdo, FN_SHIPMENT_LOCK, 10, 'cmr_shipment_write');
        if (!$locked) {
            throw new RuntimeException(t('err_shipment_lock'));
        }
        $result = $work($pdo);
        db_named_unlock($pdo, FN_SHIPMENT_LOCK);
        $locked = false;
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($locked) {
            db_named_unlock($pdo, FN_SHIPMENT_LOCK);
        }
        throw $e;
    }
}

/**
 * ARC-03: the outcome of a save as a value. 'sh' = the shipment; 'customer_created' = a new customer was saved from
 * this form; 'correction_kind' = 'planned' after a planned-transport-only correction (no new revision, nothing to
 * reprint), else ''.
 * @param array<mixed> $d
 * @param array<mixed>|null $actor the signed-in user doing the save (ARC-01); null = current_user()
 * @return array{sh:string,customer_created:bool,correction_kind:string}
 */
function shipment_save(array $d, ?string $editSh = null, ?string $createToken = null, ?array $actor = null): array
{
    if ($editSh !== null) {
        $st = db()->prepare('SELECT sh_mode,manual_reason FROM shipments WHERE sh=?');
        $st->execute([$editSh]);
        $existing = to_arr($st->fetch());
        if ($existing) {
            $d['sh_mode'] = $existing['sh_mode'] === 'manual' ? 'manual' : 'auto';
            if ($existing['sh_mode'] === 'manual') {
                $d['manual_reason'] = $d['manual_reason'] ?? $existing['manual_reason'] ?? 'Existing manual shipment';
                $d['manual_sh_kind'] = 'sequence';
            }
        }
    }
    [$errors,$refs,$sh,$amazon,$manual,$fieldErrors] = validate_shipment($d, $editSh !== null);
    if ($errors) {
        throw new ShipmentValidationException(to_str_list($errors), to_arr($fieldErrors));
    }
    $needsManualSequence = false;
    $needsAutoSequence = false;
    if ($editSh !== null) {
        $sh = $editSh;
    } elseif ($manual && ($d['manual_sh_kind'] ?? 'sequence') === 'sequence') {
        $needsManualSequence = true;
        $sh = '';
    } elseif (!$manual && ref_config()['mode'] !== 'reference') {
        $needsAutoSequence = true;
        $sh = '';
    }
    $actor ??= current_user() ?? [];
    $hasToken = $editSh === null && $createToken !== null && $createToken !== '';
    try {
        return shipment_write_locked(function (PDO $pdo) use ($d, $editSh, $createToken, $actor, $hasToken, $refs, $sh, $amazon, $manual, $needsManualSequence, $needsAutoSequence): array {
            // 2026-11-25 (audit fix C-1): the idempotency claim/replay check runs INSIDE this same transaction and under
            // this same named lock: either the shipment (+refs+pallets+history) and the attempt's "done" marker commit
            // together, or -- on any failure, including a dropped connection or a killed PHP worker -- both are rolled
            // back together. See shipment_claim_attempt_in_transaction().
            if ($hasToken) {
                $claim = shipment_claim_attempt_in_transaction($pdo, (string)$createToken);
                if ($claim['state'] === 'replay') {
                    return ['sh' => to_str($claim['sh']),'customer_created' => false,'correction_kind' => ''];
                }
            }
            if ($needsManualSequence) {
                $sh = sh_manual_next($pdo);
            }
            if ($needsAutoSequence) {
                $sh = sh_sequence_next($pdo, '-');
            }
            $result = shipment_save_locked($pdo, $d, $editSh, $actor, to_arr($refs), to_str($sh), (bool)$amazon, (bool)$manual);
            // Same transaction, same commit as the shipment itself -- see the comment at the claim above.
            if ($hasToken) {
                shipment_record_attempt_done_in_transaction($pdo, (string)$createToken, $result['sh']);
            }
            return $result;
        });
    } catch (Throwable $e) {
        // The transaction (shipment + its own 'pending'/reclaimed attempt row) has been rolled back in full, so no
        // shipment was created for this token. Recording 'failed' is best-effort diagnostics and never overwrites a
        // 'done' row (see shipment_record_attempt_failed()).
        if ($hasToken) {
            shipment_record_attempt_failed((string)$createToken, $e->getMessage());
        }
        throw $e;
    }
}

/**
 * Compatibility wrapper: returns the SH and keeps the two request globals older callers read.
 * @param array<mixed> $d
 */
function save_shipment(array $d, ?string $editSh = null, ?string $createToken = null): string
{
    $GLOBALS['FN_LAST_CUSTOMER_CREATED'] = false;
    $GLOBALS['FN_LAST_CORRECTION_KIND'] = '';
    $r = shipment_save($d, $editSh, $createToken);
    $GLOBALS['FN_LAST_CUSTOMER_CREATED'] = $r['customer_created'];
    $GLOBALS['FN_LAST_CORRECTION_KIND'] = $r['correction_kind'];
    // 2.8.0: a CMR printed from an incoming API order is linked to it; the integration is told about the change
    if (function_exists('api_shipment_event')) {
        if ($editSh === null && to_int($d['inbound_id'] ?? 0) > 0) {
            api_inbound_mark_printed(to_int($d['inbound_id']), $r['sh']);
        }
        api_shipment_event($editSh === null ? 'shipment.printed' : 'shipment.corrected', $r['sh']);
    }
    return $r['sh'];
}

/**
 * The body of a save, inside the transaction and the lock.
 * @param array<mixed> $d
 * @param array<mixed> $actor
 * @param array<mixed> $refs
 * @return array{sh:string,customer_created:bool,correction_kind:string}
 */
function shipment_save_locked(PDO $pdo, array $d, ?string $editSh, array $actor, array $refs, string $sh, bool $amazon, bool $manual): array
{
    $recordedBy = to_str($actor['login'] ?? '');
    $responsible = $editSh === null ? resolve_shipment_responsible($d, $actor, 'shipments.assign_responsible') : $recordedBy;
    foreach ($refs as $r) {
        $r = to_arr($r);
        if ($r['ref_type'] !== 'crn') {
            continue;
        }$q = $pdo->prepare('SELECT sh FROM shipment_refs WHERE ref_value=? AND ref_type="crn" LIMIT 1 FOR UPDATE');
        $q->execute([$r['ref_value']]);
        $owner = $q->fetchColumn();
        if ($owner && $owner !== $editSh) {
            throw new RuntimeException(str_replace('{sh}', (string)$owner, t('err_crn_owner')));
        }
    }
    if ($sh === '') {
        throw new RuntimeException(t('err_sh_missing'));
    }
    $exists = $pdo->prepare('SELECT 1 FROM shipments WHERE sh=? LIMIT 1 FOR UPDATE');
    $exists->execute([$sh]);
    if ($editSh === null && $exists->fetchColumn()) {
        throw new RuntimeException(str_replace('{sh}', $sh, t('err_sh_exists')));
    }
    $snapshot = customer_snapshot($d);
    // a correction is compared with the stored shipment BEFORE anything is written (the row and its references are
    // read once, FOR UPDATE, and reused below -- CQ-02). Nothing changed: refused. Only the planned transport fields
    // (never printed): updated in place. Anything printed: the full correction (new revision, CMR date = today).
    $cur = null;
    $curRefs = [];
    $correctionDiff = null;
    if ($editSh !== null) {
        $curQ = $pdo->prepare('SELECT * FROM shipments WHERE sh=? FOR UPDATE');
        $curQ->execute([$editSh]);
        $cur = $curQ->fetch(PDO::FETCH_ASSOC);
        if (!$cur || $cur['cmr_status'] === 'Cancelled') {
            throw new RuntimeException(t('err_cancelled_correct'));
        }if ($cur['loading_status'] === 'Loaded') {
            throw new RuntimeException(t('err_loaded_correct'));
        }
        // optimistic locking: the form posts the revision and last-change time it was opened with
        if (isset($d['expected_rev']) && (to_str($d['expected_rev']) !== to_str($cur['rev']) || to_str($d['expected_change'] ?? '') !== to_str($cur['last_change_at'] ?? ''))) {
            throw new RuntimeException(t('err_correction_conflict', ['user' => display_user_identity(to_str($cur['last_change_by'] ?? ''))['name'] ?: '—','time' => fmt_local(to_str_or_null($cur['last_change_at'] ?? null))]));
        }
        $curRefsQ = $pdo->prepare('SELECT position,crn,crn_display,po,ref_type,ref_value FROM shipment_refs WHERE sh=? AND active=1 ORDER BY position FOR UPDATE');
        $curRefsQ->execute([$editSh]);
        $curRefs = fetch_rows($curRefsQ);
        $curVat = null;
        if (to_int($cur['customer_id'] ?? 0) > 0 && db_column_exists('customers', 'vat_number')) {
            $vq = $pdo->prepare('SELECT vat_number FROM customers WHERE id=?');
            $vq->execute([to_int($cur['customer_id'])]);
            $vv = $vq->fetchColumn();
            $curVat = $vv === false ? null : (string)($vv ?? '');
        }
        $correctionDiff = shipment_correction_diff($cur, $curRefs, $snapshot, $d, $refs, $amazon, shipment_planned_transport_ready(), $curVat);
        if (!$correctionDiff['printed'] && !$correctionDiff['planned']) {
            throw new RuntimeException(t('err_correction_no_changes'));
        }
        if (!$correctionDiff['printed']) {
            shipment_save_planned_only($pdo, $editSh, $cur, $d, $recordedBy, $correctionDiff['planned']);
            return ['sh' => $editSh,'customer_created' => false,'correction_kind' => 'planned'];
        }
    }
    [$customerId,$createdCustomer,$snapshot] = shipment_resolve_customer($pdo, $d, $editSh, $cur, $snapshot, $sh);
    $net = trim(to_str($d['net_kg_manual'] ?? ''));
    $netValue = $net === '' ? null : number_format((float)$net, 2, '.', '');
    $goods = shipment_goods($d);
    $gross = number_format(to_float($d['gross_kg']), 2, '.', '');
    $pallets = to_int($d['pallets']);
    // the CMR date is set here, never taken from the form: creation date, or the date of this valid correction
    $cmrDate = shipment_cmr_date_today();
    $plannedReady = shipment_planned_transport_ready();
    $planned = shipment_planned_transport($d);
    $plannedHistory = $plannedReady ? $planned : [];
    $rev = 1;
    if ($cur !== null) { // set only for a correction
        $rev = to_int($cur['rev']) + 1;
        $sql = 'UPDATE shipments SET customer_id=?,rev=?,company=?,street=?,postcode_city=?,country=?,country_iso=?,is_amazon=?,pallets=?,ctn=?,gross_kg=?,net_kg=0,net_kg_manual=?,goods=?,instructions=?,planned_carrier=?,cmr_date=?'.($plannedReady ? ',planned_pickup_date=?,planned_driver_name=?,planned_truck_plate=?,planned_trailer_plate=?' : '').',last_change_at=UTC_TIMESTAMP(),last_change_by=? WHERE sh=?';
        $pdo->prepare($sql)->execute([$customerId,$rev,$snapshot['company'],$snapshot['street'],$snapshot['postcode_city'],$snapshot['country'],$snapshot['country_iso'],to_int($amazon),$pallets,to_int($d['ctn']),$gross,$netValue,$goods,trim(to_str($d['instructions'] ?? '')),trim(to_str($d['planned_carrier'] ?? '')),$cmrDate,...($plannedReady ? array_values($planned) : []),$recordedBy,$editSh]);
        $pdo->prepare('DELETE FROM shipment_refs WHERE sh=?')->execute([$editSh]);
    } else {
        $columns = 'sh,rev,cmr_status,loading_status,customer_id,company,street,postcode_city,country,country_iso,is_amazon,pallets,ctn,gross_kg,net_kg,net_kg_manual,sh_mode,manual_reason,goods,instructions,planned_carrier,cmr_date,printed_at,printed_by';
        $values = '?,1,"Printed","Pending",?,?,?,?,?,?,?,?,?,?,0,?,?,?,?,?,?,?,UTC_TIMESTAMP(),?';
        $params = [$sh,$customerId,$snapshot['company'],$snapshot['street'],$snapshot['postcode_city'],$snapshot['country'],$snapshot['country_iso'],to_int($amazon),$pallets,to_int($d['ctn']),$gross,$netValue,$manual ? 'manual' : 'auto',$manual ? trim(to_str($d['manual_reason'])) : null,$goods,trim(to_str($d['instructions'] ?? '')),trim(to_str($d['planned_carrier'] ?? '')),$cmrDate,$responsible];
        if (db_column_exists('shipments', 'printed_recorded_by')) {
            $columns .= ',printed_recorded_by';
            $values .= ',?';
            $params[] = $recordedBy;
        }
        if ($plannedReady) {
            foreach ($planned as $plannedColumn => $plannedValue) {
                $columns .= ','.$plannedColumn;
                $values .= ',?';
                $params[] = $plannedValue;
            }
        }
        $pdo->prepare('INSERT INTO shipments('.$columns.') VALUES('.$values.')')->execute($params);
    }
    shipment_write_refs_and_pallets($pdo, $sh, $refs, $pallets, $editSh !== null);
    $newSnapshot = array_merge($snapshot, ['pallets' => $pallets,'ctn' => to_int($d['ctn']),'gross_kg' => $gross,'goods' => $goods,'planned_carrier' => trim(to_str($d['planned_carrier'] ?? '')),'cmr_date' => $cmrDate] + $plannedHistory);
    if ($correctionDiff !== null) { // set only for a correction
        add_history($sh, 'Correction', ['shipment' => $cur,'refs' => $curRefs], ['shipment' => $newSnapshot,'refs' => $refs], $rev, 'Shipment corrected: '.shipment_correction_diff_text(array_merge($correctionDiff['printed'], $correctionDiff['planned'])).'; previous references preserved in history; pallet records reconciled.');
    } else {
        // CQ-03: the pallet count is computed first, not assigned inside the string concatenation
        $details = 'CMR created; '.$pallets.' pallet records created'.($manual ? '; SH Manual Created: '.trim(to_str($d['manual_reason'])) : '').($responsible !== $recordedBy ? '; [responsibility:'.$responsible.'|recorded:'.$recordedBy.']' : '');
        add_history($sh, 'CMR created', null, $newSnapshot, 1, $details);
        if ($manual) {
            add_history($sh, 'SH Manual Created', null, $sh, 1, trim(to_str($d['manual_reason'])));
        }
    }
    return ['sh' => $sh,'customer_created' => $createdCustomer,'correction_kind' => ''];
}

/**
 * Planned-transport-only correction: updated in place, revision and CMR date kept, no reprint.
 * @param array<mixed> $cur
 * @param array<mixed> $d
 * @param array<string, array{0:mixed,1:mixed}> $changes
 */
function shipment_save_planned_only(PDO $pdo, string $editSh, array $cur, array $d, string $recordedBy, array $changes): void
{
    $plannedNew = shipment_planned_transport($d);
    $sets = [];
    $params = [];
    foreach ($plannedNew as $col => $val) {
        $sets[] = $col.'=?';
        $params[] = $val;
    }
    $params[] = $recordedBy;
    $params[] = $editSh;
    $pdo->prepare('UPDATE shipments SET '.implode(',', $sets).',last_change_at=UTC_TIMESTAMP(),last_change_by=? WHERE sh=?')->execute($params);
    $plannedOld = [];
    foreach (array_keys($plannedNew) as $col) {
        $plannedOld[$col] = $cur[$col] ?? null;
    }
    add_history($editSh, 'Planned transport updated', $plannedOld, $plannedNew, to_int($cur['rev']), 'Planned transport updated (not printed; revision and CMR date kept): '.shipment_correction_diff_text($changes));
}

/**
 * Which customer the shipment belongs to: a saved match, a typing-error match (2.5.0), the customer this shipment
 * created itself (updated by a correction), or a new customer.
 * @param array<mixed> $d
 * @param array<mixed>|null $cur
 * @param array<mixed> $snapshot
 * @return array{0:int,1:bool,2:array<mixed>} customer id, created?, the (possibly standardized) snapshot
 */
function shipment_resolve_customer(PDO $pdo, array $d, ?string $editSh, ?array $cur, array $snapshot, string $sh): array
{
    $customerId = find_matching_customer($snapshot, $pdo);
    $createdCustomer = false;
    $reusedCustomer = $customerId !== null;
    // 2.5.0: a typing error in a saved customer's name or street (same postcode and house number) reuses that customer,
    // unless the operator chose "Keep as typed" / Undo on the New CMR
    if ($editSh === null && $customerId === null && empty($d['customer_keep_typed']) && setting('customer_auto_reuse', '1') === '1') {
        $customerId = customer_typo_match($snapshot);
        $reusedCustomer = $customerId !== null;
    }
    if ($editSh === null && $customerId !== null) {
        $snapshot = shipment_use_saved_customer($pdo, $customerId, $snapshot, $sh);
    }
    if ($editSh !== null && $cur !== null) {
        $oldCustomerId = to_int($cur['customer_id'] ?? 0);
        if ($customerId === null && $oldCustomerId > 0) {
            $otherQ = $pdo->prepare('SELECT COUNT(*) FROM shipments WHERE customer_id=? AND sh<>?');
            $otherQ->execute([$oldCustomerId,$editSh]);
            $otherCount = (int)$otherQ->fetchColumn();
            $originQ = $pdo->prepare("SELECT id FROM history WHERE sh=? AND event_type='Customer created' AND details LIKE ? LIMIT 1");
            $originQ->execute([$editSh,'%created automatically by SH '.$editSh.'%']);
            $origin = $originQ->fetchColumn();
            if ($otherCount === 0 && $origin) {
                $sets = ['company=?','street=?','postcode_city=?','country=?','country_iso=?'];
                $params = [$snapshot['company'],normalize_address_commas(to_str($snapshot['street'])),normalize_address_commas(to_str($snapshot['postcode_city'])),$snapshot['country'],$snapshot['country_iso']];
                if (db_column_exists('customers', 'vat_number') && array_key_exists('customer_vat_number', $d)) {
                    $sets[] = 'vat_number=?';
                    $params[] = trim(to_str($d['customer_vat_number']));
                }
                if (db_column_exists('customers', 'verified_at')) {
                    $sets[] = 'verified_at=?';
                    $v = trim(to_str(($d['customer_verified_at'] ?? '')));
                    $params[] = $v !== '' ? $v : null;
                }
                if (db_column_exists('customers', 'verified_source')) {
                    $sets[] = 'verified_source=?';
                    $v = trim(to_str(($d['customer_verified_source'] ?? '')));
                    $params[] = $v !== '' ? $v : null;
                }
                if (db_column_exists('customers', 'identity_key')) {
                    $sets[] = 'identity_key=?';
                    $params[] = customer_identity_key($snapshot);
                }
                $beforeCustomerQ = $pdo->prepare('SELECT * FROM customers WHERE id=? FOR UPDATE');
                $beforeCustomerQ->execute([$oldCustomerId]);
                $beforeCustomer = $beforeCustomerQ->fetch(PDO::FETCH_ASSOC) ?: null;
                $params[] = $oldCustomerId;
                $pdo->prepare('UPDATE customers SET '.implode(',', $sets).' WHERE id=?')->execute($params);
                $customerId = $oldCustomerId;
                // CQ-04: English provenance text (rows written by older versions in Portuguese are still displayed, see history_text.php)
                $afterCustomerQ = $pdo->prepare('SELECT * FROM customers WHERE id=?');
                $afterCustomerQ->execute([$customerId]);
                audit_party_change('customer', $customerId, $beforeCustomer, $afterCustomerQ->fetch(PDO::FETCH_ASSOC) ?: null, 'Customer updated', $sh, 'Customer updated (correction of SH '.$sh.')');
            }
        }
    }
    if ($customerId === null) {
        $customerId = customer_insert_from_shipment($pdo, $snapshot, $d);
        $createdCustomer = true;
        $quality = customer_normalize($snapshot);
        foreach ($quality['warnings'] as $warning) {
            customer_review_enqueue($customerId, $warning, $snapshot, []);
        }$afterCustomerQ = $pdo->prepare('SELECT * FROM customers WHERE id=?');
        $afterCustomerQ->execute([$customerId]);
        audit_party_change('customer', $customerId, null, $afterCustomerQ->fetch(PDO::FETCH_ASSOC) ?: null, 'Customer created', $sh, 'created automatically by SH '.$sh);
    }
    customer_quality_record_review((int)$customerId, $snapshot, 'cmr');
    if ($editSh === null && $reusedCustomer) {
        add_history($sh, 'Customer reused', null, ['customer_id' => $customerId], null, 'Existing customer reused (#'.$customerId.')', 'auto');
    }
    return [(int)$customerId,$createdCustomer,$snapshot];
}

/**
 * References and pallet records of a saved shipment; a correction voids pallets above the new count.
 * @param array<mixed> $refs
 */
function shipment_write_refs_and_pallets(PDO $pdo, string $sh, array $refs, int $pallets, bool $correction): void
{
    $refIns = $pdo->prepare('INSERT INTO shipment_refs(sh,position,crn,crn_display,po,active,ref_type,ref_value) VALUES(?,?,?,?,?,1,?,?)');
    foreach ($refs as $r) {
        $r = to_arr($r);
        $refIns->execute([$sh,$r['position'],$r['crn'],$r['typed'],$r['po'],$r['ref_type'],$r['ref_value']]);
    }
    $digits = $pallets > 99 ? 3 : 2;
    $ins = $pdo->prepare("INSERT INTO pallets(sh,pallet_no,code,status) VALUES(?,?,?,'active') ON DUPLICATE KEY UPDATE status='active'");
    for ($i = 1;$i <= $pallets;$i++) {
        $ins->execute([$sh,$i,$sh.'-P'.str_pad((string)$i, $digits, '0', STR_PAD_LEFT)]);
    }
    if ($correction) {
        $pdo->prepare("UPDATE pallets SET status='void' WHERE sh=? AND pallet_no>?")->execute([$sh,$pallets]);
    }
}
// 2026-11-25, revised after the post-implementation audit (finding C-1): idempotency for the
// main (new-shipment) creation form. Not content-based: a client-generated token identifies one
// creation attempt, independent of what the shipment's data happens to contain, so two legitimate
// shipments with identical-looking content are never confused with a resubmission of the same
// attempt. See sql/migrations/023_shipment_create_attempts.sql. Works for both SH-generation modes
// (the token has nothing to do with how the SH is computed) and for non-JS requests (it is just
// another hidden form field).
//
// C-1 fix: the claim and the "done" marker are no longer written outside save_shipment()'s own
// transaction. shipment_claim_attempt_in_transaction() and shipment_record_attempt_done_in_transaction()
// are called FROM INSIDE save_shipment()'s existing transaction (see above), under the same
// "cmr_shipment_write" named lock that already serializes every shipment write. This gives three
// guarantees that a separate, outside claim could not:
//   1. True concurrency on the SAME token is resolved by the named lock itself (whoever gets the
//      lock first either finds no row yet (claims it) or finds the other's already-committed 'done'
//      row (replays it) -- there is no "wait and poll, then guess in_progress" step any more).
//   2. A crash or timeout of the PHP worker at ANY point before commit rolls back the whole
//      transaction, shipment and attempt row together -- a 'pending' row is therefore NEVER left
//      behind by a failed attempt; there is nothing stale to "reclaim" from a crash.
//   3. A shipment can never be committed without its attempt row also being committed as 'done' in
//      the same breath, which closes the exact gap the audit found: it is no longer possible for the
//      shipment to exist while the idempotency record does not.
// shipment_record_attempt_failed() below is a separate, best-effort, OUTSIDE statement -- but by the
// time it runs, the transaction above has already been rolled back in full, so it is establishing a
// known-safe fact (no shipment was created for this token), not racing to catch up with one.
//
// shipment_claim_attempt_in_transaction() returns one of:
//   ['state'=>'claimed']            caller should proceed with the shipment write
//   ['state'=>'replay','sh'=>$sh]   a prior attempt with this token already committed; caller must
//                                   NOT write another shipment and should return this $sh as-is
function shipment_create_attempts_table_exists(PDO $pdo): bool
{
    /** @var bool|null $exists */
    static $exists = null;
    if ($exists !== null) {
        return $exists;
    }
    $q = $pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? LIMIT 1');
    $q->execute(['shipment_create_attempts']);
    return $exists = (bool)$q->fetchColumn();
}
/** @return array<mixed> */
function shipment_claim_attempt_in_transaction(PDO $pdo, string $token): array
{
    if ($token === '' || !preg_match('/^[a-f0-9]{32}$/', $token)) {
        return ['state' => 'claimed'];
    } // no/malformed token: behave as if idempotency were not in play rather than blocking a legitimate submission
    // 2026-11-25 (audit fix H-2): an update applies new files before running pending migrations (the
    // whole window is under maintenance mode, but an admin is exempt from the maintenance block -- see
    // enforce_maintenance_access()). Until migration 023 has actually run, this table does not exist
    // yet. Degrade to exactly the pre-idempotency behaviour (no claim/replay at all) rather than
    // throwing a raw "table doesn't exist" error -- this is the same information_schema existence-check
    // pattern already used for this exact scenario by customer_review_enqueue() in customer_quality.php.
    // It is not a silent-duplication fallback: it is not any less safe than every fnControl release
    // before this one, which had no idempotency layer at all; it only forgoes the NEW protection for
    // the few seconds of an update that this specific installation has not finished applying yet.
    if (!shipment_create_attempts_table_exists($pdo)) {
        return ['state' => 'claimed'];
    }
    try {
        $pdo->prepare('INSERT INTO shipment_create_attempts(token,status) VALUES(?,"pending")')->execute([$token]);
        return ['state' => 'claimed'];
    } catch (PDOException $e) {
        // Duplicate-key on token: someone already has (or had) a row for this exact attempt. Lock the
        // row ("FOR UPDATE") -- we are inside the transaction that holds "cmr_shipment_write", so no
        // other writer can be concurrently touching this table right now; reading it with FOR UPDATE is
        // just defensive consistency, not a race we need to resolve.
        $q = $pdo->prepare('SELECT status,sh FROM shipment_create_attempts WHERE token=? FOR UPDATE');
        $q->execute([$token]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw $e;
        } // not actually a duplicate-token collision; some other DB error
        if ($row['status'] === 'done') {
            return ['state' => 'replay','sh' => to_str($row['sh'])];
        }
        // Anything else observed here ('failed', or an orphaned 'pending' left over from before this
        // fix, or from manual DB intervention) is safe to reclaim outright: under the new design a
        // committed row can only ever be 'done' (see the block comment above), so a non-'done' row
        // found here can never belong to a shipment that actually exists.
        $pdo->prepare("UPDATE shipment_create_attempts SET status='pending',error_message=NULL,sh=NULL,created_at=UTC_TIMESTAMP(),completed_at=NULL WHERE token=?")->execute([$token]);
        return ['state' => 'claimed'];
    }
}
function shipment_record_attempt_done_in_transaction(PDO $pdo, string $token, string $sh): void
{
    if ($token === '' || !preg_match('/^[a-f0-9]{32}$/', $token)) {
        return;
    }
    if (!shipment_create_attempts_table_exists($pdo)) {
        return;
    } // see shipment_claim_attempt_in_transaction(): nothing was claimed either, so nothing to record
    $pdo->prepare("UPDATE shipment_create_attempts SET status='done',sh=?,completed_at=UTC_TIMESTAMP() WHERE token=?")->execute([$sh,$token]);
}
// Best-effort diagnostics only, called from save_shipment()'s catch block AFTER its transaction has
// already rolled back in full. Never the mechanism duplicate-prevention relies on (that is the
// rollback itself) and never allowed to overwrite a 'done' row -- checked explicitly here, even
// though by construction a 'done' row for this token could not coexist with a failure of the very
// transaction that would have written it.
function shipment_record_attempt_failed(string $token, string $errorMessage): void
{
    if ($token === '' || !preg_match('/^[a-f0-9]{32}$/', $token)) {
        return;
    }
    try {
        $pdo = db();
        if (!shipment_create_attempts_table_exists($pdo)) {
            return;
        }
        $q = $pdo->prepare('SELECT status FROM shipment_create_attempts WHERE token=?');
        $q->execute([$token]);
        $status = $q->fetchColumn();
        if ($status === 'done') {
            return;
        } // never record a confirmed success as failed
        $msg = mb_substr($errorMessage, 0, 500);
        if ($status === false) {
            $pdo->prepare("INSERT INTO shipment_create_attempts(token,status,error_message,completed_at) VALUES(?,'failed',?,UTC_TIMESTAMP())")->execute([$token,$msg]);
        } else {
            $pdo->prepare("UPDATE shipment_create_attempts SET status='failed',error_message=?,completed_at=UTC_TIMESTAMP() WHERE token=? AND status<>'done'")->execute([$msg,$token]);
        }
    } catch (Throwable $e) { /* diagnostics only; never let a failure here mask the real error being thrown */
    }
}
/** @return array<string,mixed>|null */
function get_shipment(string $sh): ?array
{
    $q = db()->prepare('SELECT * FROM shipments WHERE sh=?');
    $q->execute([$sh]);
    $s = fetch_row($q);
    if ($s === null) {
        return null;
    }
    $q = db()->prepare('SELECT * FROM shipment_refs WHERE sh=? AND active=1 ORDER BY position');
    $q->execute([$sh]);
    $s['refs'] = fetch_rows($q);
    return $s;
}
// 2026-11-24: $eventId lets several shipments loaded together (see mark_loaded_batch()) share one loading_event_id,
// so a future report can find "everything that went on this truck" by that id. A single-shipment call omits it and
// keeps generating its own, same as before.
/**
 * loading values longer than their database columns get a field message, not a database error.
 * @param array<mixed> $d
 */
function loading_input_length_guard(array $d): void
{
    foreach (['load_notes' => [500,'load_notes'],'truck_plate' => [40,'truck_plate'],'seal_number' => [40,'seal_number'],'loaded_carrier' => [150,'loading_carrier']] as $key => [$max,$label]) {
        if (mb_strlen(trim(to_str($d[$key] ?? '')), 'UTF-8') > $max) {
            throw new RuntimeException(t('err_field_too_long', ['field' => t($label),'max' => (string)$max]));
        }
    }
}
function reason_length_guard(string $reason, string $label): void
{
    if (mb_strlen(trim($reason), 'UTF-8') > 500) {
        throw new RuntimeException(t('err_field_too_long', ['field' => t($label),'max' => '500']));
    }
}
/**
 * @param array<mixed> $d
 * @param ?callable(PDO, string): void $inTransaction 2.10.0: runs inside the loading's transaction, under the shipment
 *        lock (the loading photos are committed there, so a loading and its photos are saved together or not at all)
 */
function mark_loaded(string $sh, array $d, ?string $eventId = null, ?callable $inTransaction = null): void
{
    if (trim(to_str($d['loaded_carrier'] ?? '')) === '') {
        throw new RuntimeException(t('err_actual_carrier'));
    }
    loading_input_length_guard($d);
    domain_require('loading.confirm');
    $localInput = trim(to_str($d['loaded_at_local'] ?? ''));
    $localZone = app_timezone();
    $utcZone = new DateTimeZone('UTC');
    $local = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i', $localInput, $localZone);
    $dateErrors = DateTimeImmutable::getLastErrors();
    if ($localInput === '' || $local === false || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0)) || $local->format('Y-m-d\\TH:i') !== $localInput) {
        throw new RuntimeException(t('err_loaded_at_invalid'));
    }
    $loadedUtc = $local->setTimezone($utcZone);
    $loadedSql = $loadedUtc->format('Y-m-d H:i:s');
    $now = new DateTimeImmutable('now', $utcZone);
    if ($loadedUtc > $now->modify('+5 minutes')) {
        throw new RuntimeException(t('err_loaded_at_future'));
    }
    if ($loadedUtc < $now->modify('-7 days')) {
        throw new RuntimeException(t('err_loaded_at_old'));
    }
    shipment_write_locked(static function (PDO $pdo) use ($sh, $d, $eventId, $local, $loadedUtc, $loadedSql, $utcZone, $inTransaction): void {
        $q = $pdo->prepare('SELECT * FROM shipments WHERE sh=? FOR UPDATE');
        $q->execute([$sh]);
        $s = to_arr($q->fetch());
        if (!$s || $s['cmr_status'] === 'Cancelled' || $s['loading_status'] !== 'Pending') {
            throw new RuntimeException(t('err_unavailable_loading'));
        }
        // server-side rule, inside this transaction: with unscanned pallets the loading needs an explicit confirm_incomplete=1.
        $scanQ = $pdo->prepare("SELECT COUNT(*) total,SUM(CASE WHEN scanned_at IS NOT NULL THEN 1 ELSE 0 END) done FROM pallets WHERE sh=? AND status='active'");
        $scanQ->execute([$sh]);
        $scanRow = $scanQ->fetch(PDO::FETCH_ASSOC) ?: [];
        $scanTotal = to_int($scanRow['total'] ?? 0);
        $scanDone = to_int($scanRow['done'] ?? 0);
        if ($scanTotal > 0 && $scanDone < $scanTotal && to_str($d['confirm_incomplete'] ?? '') !== '1') {
            throw new RuntimeException(t('scan_confirm_required', ['missing' => (string)($scanTotal - $scanDone)]));
        }
        $printedAt = new DateTimeImmutable(to_str($s['printed_at']), $utcZone);
        $printedAtMinute = $printedAt->setTime((int)$printedAt->format('H'), (int)$printedAt->format('i'), 0);
        if ($loadedUtc < $printedAtMinute) {
            throw new RuntimeException(t('err_loaded_at_before_print'));
        }
        $id = $eventId ?? uuidv4();
        $actor = current_user() ?? [];
        $responsible = resolve_shipment_responsible($d, $actor, 'loading.assign_responsible');
        $recordedBy = to_str($actor['login'] ?? '');
        $set = 'loading_status="Loaded",loaded_at=?,loaded_recorded_at=UTC_TIMESTAMP(),loaded_by=?,loaded_carrier=?,truck_plate=?,load_notes=?,loaded_source="web",loading_event_id=?';
        // the actual truck plate gets the same normalisation as the planned plates (trimmed, inner spaces collapsed, upper-case)
        $truckPlate = shipment_plate_normalize(to_str($d['truck_plate'] ?? ''));
        $params = [$loadedSql,$responsible,trim(to_str($d['loaded_carrier'])),$truckPlate,trim(to_str($d['load_notes'])),$id];
        if (db_column_exists('shipments', 'loaded_recorded_by')) {
            $set .= ',loaded_recorded_by=?';
            $params[] = $recordedBy;
        }
        // 2.9.0: seal number of the truck or trailer (optional; same normalisation as a plate)
        $sealNumber = shipment_plate_normalize(to_str($d['seal_number'] ?? ''));
        if (db_column_exists('shipments', 'seal_number')) {
            $set .= ',seal_number=?';
            $params[] = $sealNumber;
        }
        $params[] = $sh;
        $pdo->prepare('UPDATE shipments SET '.$set.' WHERE sh=?')->execute($params);
        $recordedQ = $pdo->prepare('SELECT loaded_recorded_at FROM shipments WHERE sh=?');
        $recordedQ->execute([$sh]);
        $recordedAt = (string)$recordedQ->fetchColumn();
        $historyAfter = ['loaded_at' => $loadedSql,'loaded_recorded_at' => $recordedAt,'loaded_at_local' => $local->format('Y-m-d H:i'),'loaded_carrier' => trim(to_str($d['loaded_carrier'])),'truck_plate' => $truckPlate,'load_notes' => trim(to_str($d['load_notes'] ?? '')),'loaded_by' => $responsible] + ($sealNumber !== '' ? ['seal_number' => $sealNumber] : []);
        $historyDetails = 'Loading registered; actual time and recorded time stored'.($responsible !== $recordedBy ? '; '.'[responsibility:'.$responsible.'|recorded:'.$recordedBy.']' : '');
        add_history($sh, 'Loaded', ['planned_carrier' => to_str($s['planned_carrier'] ?? '')], $historyAfter, to_int($s['rev']), $historyDetails, 'web', $eventId === null ? $id : null); // 2.9.2: in a batch every shipment gets its own history event id (history.event_id is unique); the shared id stays in loading_event_id
        if ($scanTotal > 0 && $scanDone < $scanTotal) {
            add_history($sh, 'Loaded with unscanned pallets', null, ['scanned' => $scanDone,'total' => $scanTotal], to_int($s['rev']), 'Confirmed with '.$scanDone.' of '.$scanTotal.' pallets scanned', 'web');
        }
        if ($inTransaction !== null) {
            $inTransaction($pdo, $sh);
        }
    });
    if (function_exists('api_shipment_event')) {
        api_shipment_event('shipment.loaded', $sh);
    }
}
// 2026-11-24 (issue #3, option "batch confirm"): a carrier often takes more than one pending shipment on the same
// truck. mark_loaded_batch() applies the same carrier/plate/time/notes to several shipments in one call, sharing one
// loading_event_id so they can later be found as "loaded together". Scanning itself is unchanged -- each shipment is
// still scanned on its own via loading-scan -- this only batches the final confirm step, and only once every
// shipment in the batch already has every active pallet scanned (per Felipe's requirement: "only if they are scanned").
/**
 * 2.11.x UI-11: a New CMR / correction that failed validation. The message stays the messages joined by spaces (API,
 * logs, older callers); the form uses the list and the per-field map to show each message beside its field.
 */
final class ShipmentValidationException extends RuntimeException
{
    /**
     * @param array<string> $messages every validation message, in order
     * @param array<mixed> $fields the first message per form field name (company, crn[1], ...)
     */
    public function __construct(public readonly array $messages, public readonly array $fields = [])
    {
        parent::__construct(implode(' ', $messages));
    }
}
final class BatchLoadException extends RuntimeException
{
    /** @param string[] $loaded SH already marked loaded before this exception was thrown (not rolled back). */
    public function __construct(string $message, public readonly array $loaded = [])
    {
        parent::__construct($message);
    }
}
/**
 * @param array<mixed> $shList
 * @param array<mixed> $d
 * @param ?callable(PDO, string): void $inTransaction passed to mark_loaded() for every shipment (2.10.0)
 * @return array<mixed>
 */
function mark_loaded_batch(array $shList, array $d, ?callable $inTransaction = null): array
{
    domain_require('loading.confirm');
    $shList = array_values(array_unique(array_filter(array_map(static fn ($v) => trim(to_str($v)), $shList), static fn ($v) => $v !== '')));
    if (!$shList) {
        throw new RuntimeException(t('err_batch_empty'));
    }
    loading_group_guard($shList); // 2.11.3: same limit as the combined scan session
    loading_input_length_guard($d);
    $pdo = db();
    $notPending = [];
    $incomplete = [];
    foreach ($shList as $sh) {
        $q = $pdo->prepare('SELECT cmr_status,loading_status FROM shipments WHERE sh=?');
        $q->execute([$sh]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['cmr_status'] === 'Cancelled' || $row['loading_status'] !== 'Pending') {
            $notPending[] = $sh;
            continue;
        }
        $scanQ = $pdo->prepare("SELECT COUNT(*) total,SUM(CASE WHEN scanned_at IS NOT NULL THEN 1 ELSE 0 END) done FROM pallets WHERE sh=? AND status='active'");
        $scanQ->execute([$sh]);
        $scanRow = $scanQ->fetch(PDO::FETCH_ASSOC) ?: [];
        $total = to_int($scanRow['total'] ?? 0);
        $done = to_int($scanRow['done'] ?? 0);
        if ($total > 0 && $done < $total) {
            $incomplete[] = $sh;
        }
    }
    // Checked up front, before touching anything: a batch with a not-pending or not-fully-scanned member is refused
    // whole, rather than silently loading the ones that qualify -- the operator picks the list again once it's right.
    if ($notPending) {
        throw new RuntimeException(t('err_batch_not_pending', ['sh' => implode(', ', $notPending)]));
    }
    if ($incomplete) {
        throw new RuntimeException(t('err_batch_incomplete', ['sh' => implode(', ', $incomplete)]));
    }
    $eventId = uuidv4();
    $loaded = [];
    foreach ($shList as $sh) {
        try {
            mark_loaded($sh, $d, $eventId, $inTransaction);
            $loaded[] = $sh;
        }
        // A race after the pre-check above (another user acted on this SH in the meantime) stops the batch where it
        // is -- shipments already loaded in this call stay loaded; $loaded in the exception tells the caller which.
        catch (Throwable $e) {
            throw new BatchLoadException(t('err_batch_partial', ['sh' => $sh,'reason' => $e->getMessage(),'done' => (string)count($loaded)]), $loaded);
        }
    }
    return ['event_id' => $eventId,'loaded' => $loaded];
}
function revert_loaded(string $sh, string $reason): void
{
    domain_require('loading.confirm');
    if (trim($reason) === '') {
        throw new RuntimeException(t('err_reason_required'));
    }
    reason_length_guard($reason, 'reason_label');
    shipment_write_locked(static function (PDO $pdo) use ($sh, $reason): void {
        $q = $pdo->prepare('SELECT * FROM shipments WHERE sh=? FOR UPDATE');
        $q->execute([$sh]);
        $s = to_arr($q->fetch());
        if (!$s || $s['loading_status'] !== 'Loaded') {
            throw new RuntimeException(t('err_not_loaded'));
        }
        if (($s['cmr_status'] ?? '') === 'Cancelled') {
            throw new RuntimeException(t('err_cancelled_pending'));
        }
        // 2.9.2: a recorded delivery proves the loading; undoing it would leave a delivered shipment that is not loaded
        if (to_str($s['delivery_status'] ?? 'not_delivered') !== 'not_delivered') {
            throw new RuntimeException(t('err_revert_delivered'));
        }
        $pdo->prepare('UPDATE shipments SET loading_status="Pending",loaded_at=NULL,loaded_recorded_at=NULL,loaded_by=NULL,loaded_carrier=NULL,truck_plate=NULL,'.(db_column_exists('shipments', 'seal_number') ? 'seal_number=\'\',' : '').'load_notes=NULL,loaded_source=NULL,loading_event_id=NULL WHERE sh=?')->execute([$sh]);
        add_history($sh, 'Loading reverted', 'Loaded', 'Pending', to_int($s['rev']), $reason);
    });
    if (function_exists('api_shipment_event')) {
        api_shipment_event('shipment.loading_reverted', $sh);
    }
}
function cancel_shipment(string $sh, string $reason): void
{
    domain_require('shipments.cancel');
    if (trim($reason) === '') {
        throw new RuntimeException(t('err_cancel_reason'));
    }
    reason_length_guard($reason, 'cancel_reason');
    shipment_write_locked(static function (PDO $pdo) use ($sh, $reason): void {
        $q = $pdo->prepare('SELECT * FROM shipments WHERE sh=? FOR UPDATE');
        $q->execute([$sh]);
        $s = to_arr($q->fetch());
        if (!$s || $s['cmr_status'] === 'Cancelled') {
            throw new RuntimeException(t('err_cancelled_missing'));
        }
        $user = current_user();
        if ($user === null) {
            throw new RuntimeException(t('session_expired_login'));
        }
        if ($s['loading_status'] === 'Loaded' && ($user['role'] ?? '') !== 'admin') {
            throw new RuntimeException(t('err_admin_cancel_loaded'));
        }
        $pdo->prepare('UPDATE shipments SET cmr_status="Cancelled",cancelled_at=UTC_TIMESTAMP(),cancelled_by=?,cancel_reason=? WHERE sh=?')->execute([$user['login'],$reason,$sh]);
        add_history($sh, $s['loading_status'] === 'Loaded' ? 'Cancelled After Loading' : 'Cancelled', $s['cmr_status'], 'Cancelled', to_int($s['rev']), $reason);
    });
    if (function_exists('api_shipment_event')) {
        api_shipment_event('shipment.cancelled', $sh);
    }
}
