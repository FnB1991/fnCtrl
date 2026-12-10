<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';
require_once __DIR__ . '/loading_group.php';
/*
 * loading by pallet scan. The label QR carries "<pallet code>.<6-char HMAC token>" (see pallet_token()).
 * Every scan is recorded in scan_events; the first valid scan of a pallet fills pallets.scanned_*.
 */

/** A bad request (invalid id, id reused with other data): permanent, the client must not retry. Anything else is transient. */
final class ScanRequestException extends RuntimeException
{
}

/**
 * Parses a scanned or typed value. Returns ['code'=>..., 'token'=>?string] or null.
 * @return array<mixed>
 */
function pallet_scan_parse(string $raw): ?array
{
    $raw = strtoupper(trim($raw));
    if ($raw === '' || strlen($raw) > 120) {
        return null;
    }
    // the shipment-number part may contain hyphens. Sequential shipment numbers are "NL2611-0001"
    // (sh_sequence_next() with marker '-') and typed manual SH may use [A-Z0-9-], so their pallet codes look like
    // "NL2611-0001-P01". The old [A-Z0-9]{3,24} rejected every such label as "not a pallet label".
    if (preg_match('/^([A-Z0-9][A-Z0-9-]{2,23}-P\d{2,3})\.([A-Z2-7]{6})$/', $raw, $m)) {
        return ['code' => $m[1],'token' => $m[2]];
    }
    if (preg_match('/^([A-Z0-9][A-Z0-9-]{2,23}-P\d{2,3})$/', $raw, $m)) {
        return ['code' => $m[1],'token' => null];
    }
    return null;
}

/**
 * Pallets of a shipment with their scan state.
 * @return array{pallets:list<array<string,mixed>>, scanned:int, total:int}
 */
function pallet_scan_state(PDO $pdo, string $sh): array
{
    $q = $pdo->prepare("SELECT pallet_no,code,scanned_at,scanned_by,scan_source FROM pallets WHERE sh=? AND status='active' ORDER BY pallet_no");
    $q->execute([$sh]);
    $rows = fetch_rows($q);
    $scanned = 0;
    foreach ($rows as $r) {
        if ($r['scanned_at'] !== null) {
            $scanned++;
        }
    }
    return ['pallets' => $rows,'scanned' => $scanned,'total' => count($rows)];
}

/**
 * Records one scan for shipment $sh. $source: camera | manual. $clientEventId makes retries idempotent.
 * Manual entries may be the full code or just the pallet number ("3"); they carry no token and are marked manual.
 * Results: ok, duplicate, wrong_shipment, invalid, invalid_token, unknown, void, not_pending.
 * @return array<mixed>
 */
function pallet_scan_record(PDO $pdo, string $sh, string $raw, string $source, string $clientEventId, string $user): array
{
    if (!in_array($source, ['camera','manual'], true)) {
        $source = 'camera';
    }
    if (!preg_match('/^[0-9a-f-]{36}$/i', $clientEventId)) {
        throw new ScanRequestException('Invalid scan id');
    }
    $raw = trim($raw);
    $pdo->beginTransaction();
    try {
        // Idempotent retry: the same client_event_id must carry exactly the same request (shipment, user, source, raw code).
        $seen = $pdo->prepare('SELECT result,pallet_code,sh_found,sh_expected,user_login,raw_code,device_id FROM scan_events WHERE client_event_id=?');
        $seen->execute([$clientEventId]);
        if ($prev = $seen->fetch(PDO::FETCH_ASSOC)) {
            $same = to_str($prev['sh_expected']) === $sh && to_str($prev['user_login']) === $user && to_str($prev['device_id']) === $source && to_str($prev['raw_code']) === mb_substr($raw, 0, 120);
            if (!$same) {
                $pdo->rollBack();
                throw new ScanRequestException('Scan id reused with different data');
            }
            $pdo->commit();
            return pallet_scan_response($pdo, $sh, to_str($prev['result']), to_str_or_null($prev['pallet_code']), to_str_or_null($prev['sh_found']), true);
        }

        $s = $pdo->prepare('SELECT sh,cmr_status,loading_status FROM shipments WHERE sh=? FOR UPDATE');
        $s->execute([$sh]);
        $ship = $s->fetch(PDO::FETCH_ASSOC);
        $result = 'invalid';
        $palletCode = null;
        $shFound = null;
        if (!$ship || $ship['cmr_status'] === 'Cancelled' || $ship['loading_status'] !== 'Pending') {
            $result = 'not_pending';
        } else {
            // 2026-11-24 (issue #1, option A): the bare pallet-number shortcut ("3" -> look up by pallet_no with
            // zero code verification) was removed -- any operator could type any number and have it accepted as
            // scanned regardless of which pallet was actually in front of them. Manual entry now always goes through
            // pallet_scan_parse(), same as before for a full code; a manual entry still needs no HMAC token (see the
            // token===null check below), only the real pallet code, e.g. "SH2611-P03".
            $parsed = pallet_scan_parse($raw);
            if ($parsed !== null) {
                $palletCode = $parsed['code'];
                if ($parsed['token'] === null && $source !== 'manual') {
                    $result = 'invalid_token';
                } elseif ($parsed['token'] !== null && !hash_equals(pallet_token(to_str($parsed['code'])), to_str($parsed['token']))) {
                    $result = 'invalid_token';
                } else {
                    $p = $pdo->prepare('SELECT sh,pallet_no,status,scanned_at FROM pallets WHERE code=? FOR UPDATE');
                    $p->execute([$parsed['code']]);
                    $pal = $p->fetch(PDO::FETCH_ASSOC);
                    if (!$pal) {
                        $result = 'unknown';
                    } elseif (to_str($pal['sh']) !== $sh) {
                        $result = 'wrong_shipment';
                        $shFound = to_str($pal['sh']);
                    } elseif ($pal['status'] !== 'active') {
                        $result = 'void';
                    } elseif ($pal['scanned_at'] !== null) {
                        $result = 'duplicate';
                    } else {
                        $seqQ = $pdo->prepare('SELECT COALESCE(MAX(scan_seq),0)+1 FROM pallets WHERE sh=?');
                        $seqQ->execute([$sh]);
                        $seq = (int)$seqQ->fetchColumn();
                        $pdo->prepare('UPDATE pallets SET scanned_at=UTC_TIMESTAMP(),scanned_by=?,scan_seq=?,scan_source=? WHERE code=? AND scanned_at IS NULL')->execute([$user,$seq,$source,$parsed['code']]);
                        $result = 'ok';
                    }
                }
            }
        }
        $pdo->prepare('INSERT INTO scan_events(client_event_id,ts,user_login,device_id,raw_code,result,sh_expected,sh_found,pallet_code) VALUES(?,UTC_TIMESTAMP(),?,?,?,?,?,?,?)')
            ->execute([$clientEventId,$user,$source,mb_substr($raw, 0, 120),$result,$sh,$shFound,$palletCode]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }throw $e;
    }
    return pallet_scan_response($pdo, $sh, $result, to_str_or_null($palletCode), $shFound, false);
}

/** @return array<mixed> */
function pallet_scan_response(PDO $pdo, string $sh, string $result, ?string $palletCode, ?string $shFound, bool $replayed): array
{
    $state = pallet_scan_state($pdo, $sh);
    $no = null;
    if ($palletCode !== null && preg_match('/-P(\d{2,3})$/', $palletCode, $m)) {
        $no = (int)$m[1];
    }
    return ['ok' => true,'result' => $result,'pallet_no' => $no,'pallet_code' => $palletCode,'sh_found' => $shFound,'replayed' => $replayed,'scanned' => $state['scanned'],'total' => $state['total'],
        'pallets' => array_map(static fn ($r) => ['no' => to_int($r['pallet_no']),'scanned' => $r['scanned_at'] !== null,'source' => $r['scan_source']], $state['pallets'])];
}

/** cancel a scan session for a shipment that is still waiting for loading. Returns how many pallets were reset. */
function pallet_scan_reset(PDO $pdo, string $sh, string $user): int
{
    $pdo->beginTransaction();
    try {
        $s = $pdo->prepare('SELECT cmr_status,loading_status FROM shipments WHERE sh=? FOR UPDATE');
        $s->execute([$sh]);
        $ship = $s->fetch(PDO::FETCH_ASSOC);
        if (!$ship || $ship['cmr_status'] === 'Cancelled' || $ship['loading_status'] !== 'Pending') {
            $pdo->rollBack();
            throw new ScanRequestException('Shipment not pending');
        }
        $u = $pdo->prepare("UPDATE pallets SET scanned_at=NULL,scanned_by=NULL,scan_seq=NULL,scan_source=NULL WHERE sh=? AND scanned_at IS NOT NULL");
        $u->execute([$sh]);
        $n = $u->rowCount();
        if (function_exists('add_history')) {
            add_history($sh, 'Loading scan cancelled', null, ['pallets_reset' => $n], null, 'Scan session cancelled by '.$user);
        }
        $pdo->commit();
        return $n;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }throw $e;
    }
}

// 2026-11-24 (issue #3, "Camada 2"): a combined scan session covering several shipments at once, opened from the
// Loading list's "Escanear selecionadas" button. The single-shipment functions above are untouched -- a session of
// exactly 1 SH still goes through them (see the dispatch in public/index.php), so none of their existing behaviour
// or tests change. These are only used once there are 2+ shipments in the session.

/** Pallets of several shipments together, each item carrying its own 'sh' (the flat version has none, since a
 *  single-shipment session has only one). Built from the already-tested pallet_scan_state(), not duplicated SQL.
  * @param array<mixed> $shList
  * @return array{pallets:list<array<string,mixed>>, scanned:int, total:int}
  */
function pallet_scan_state_group(PDO $pdo, array $shList): array
{
    $pallets = [];
    $scanned = 0;
    foreach ($shList as $sh) {
        $s = pallet_scan_state($pdo, to_str($sh));
        foreach ($s['pallets'] as $p) {
            $p['sh'] = $sh;
            $pallets[] = $p;
        }
        $scanned += $s['scanned'];
    }
    return ['pallets' => $pallets,'scanned' => $scanned,'total' => count($pallets)];
}

/**
 * Like pallet_scan_record() but for a combined session: which shipment a scanned pallet belongs to is read from the
 * pallet's own record (pallets.sh), not declared by the caller -- a scan for a pallet outside $shList is still
 * "wrong_shipment", just checked against the whole group instead of one SH. If ANY shipment in the group is no
 * longer pending (someone else loaded or cancelled it mid-session), the whole session is refused as not_pending --
 * same "nothing partially applied" rule as mark_loaded_batch(). Results: ok, duplicate, wrong_shipment, invalid,
 * invalid_token, unknown, void, not_pending.
 * @param array<mixed> $shList
 * @return array<mixed>
 */
function pallet_scan_record_group(PDO $pdo, array $shList, string $raw, string $source, string $clientEventId, string $user): array
{
    if (!in_array($source, ['camera','manual'], true)) {
        $source = 'camera';
    }
    if (!preg_match('/^[0-9a-f-]{36}$/i', $clientEventId)) {
        throw new ScanRequestException('Invalid scan id');
    }
    $shList = array_values(array_unique(array_filter(array_map(static fn ($v) => trim(to_str($v)), $shList), static fn ($v) => $v !== '')));
    if (!$shList) {
        throw new ScanRequestException('No shipments in this scan session');
    }
    loading_group_guard($shList); // 2.11.3: refused before anything is read or written (4xx, never retried)
    sort($shList);
    $scope = implode(',', $shList);
    $raw = trim($raw);
    $pdo->beginTransaction();
    try {
        $seen = $pdo->prepare('SELECT result,pallet_code,sh_found,sh_expected,user_login,raw_code,device_id FROM scan_events WHERE client_event_id=?');
        $seen->execute([$clientEventId]);
        if ($prev = $seen->fetch(PDO::FETCH_ASSOC)) {
            $same = to_str($prev['sh_expected']) === $scope && to_str($prev['user_login']) === $user && to_str($prev['device_id']) === $source && to_str($prev['raw_code']) === mb_substr($raw, 0, 120);
            if (!$same) {
                $pdo->rollBack();
                throw new ScanRequestException('Scan id reused with different data');
            }
            $pdo->commit();
            return pallet_scan_group_response($pdo, $shList, to_str($prev['result']), to_str_or_null($prev['pallet_code']), to_str_or_null($prev['sh_found']), true);
        }
        $placeholders = implode(',', array_fill(0, count($shList), '?'));
        $s = $pdo->prepare("SELECT sh,cmr_status,loading_status FROM shipments WHERE sh IN ($placeholders) FOR UPDATE");
        $s->execute($shList);
        $shipMap = [];
        foreach (fetch_rows($s) as $row) {
            $shipMap[to_str($row['sh'])] = $row;
        }
        $result = 'invalid';
        $palletCode = null;
        $shFound = null;
        $anyNotPending = false;
        foreach ($shList as $sh) {
            $row = $shipMap[$sh] ?? null;
            if (!$row || $row['cmr_status'] === 'Cancelled' || $row['loading_status'] !== 'Pending') {
                $anyNotPending = true;
                break;
            }
        }
        if ($anyNotPending) {
            $result = 'not_pending';
        } else {
            $parsed = pallet_scan_parse($raw);
            if ($parsed !== null) {
                $palletCode = $parsed['code'];
                if ($parsed['token'] === null && $source !== 'manual') {
                    $result = 'invalid_token';
                } elseif ($parsed['token'] !== null && !hash_equals(pallet_token(to_str($parsed['code'])), to_str($parsed['token']))) {
                    $result = 'invalid_token';
                } else {
                    $p = $pdo->prepare('SELECT sh,pallet_no,status,scanned_at FROM pallets WHERE code=? FOR UPDATE');
                    $p->execute([$parsed['code']]);
                    $pal = $p->fetch(PDO::FETCH_ASSOC);
                    if (!$pal) {
                        $result = 'unknown';
                    } elseif (!in_array(to_str($pal['sh']), $shList, true)) {
                        $result = 'wrong_shipment';
                        $shFound = to_str($pal['sh']);
                    } elseif ($pal['status'] !== 'active') {
                        $result = 'void';
                    } elseif ($pal['scanned_at'] !== null) {
                        $result = 'duplicate';
                    } else {
                        $seqQ = $pdo->prepare('SELECT COALESCE(MAX(scan_seq),0)+1 FROM pallets WHERE sh=?');
                        $seqQ->execute([$pal['sh']]);
                        $seq = (int)$seqQ->fetchColumn();
                        $pdo->prepare('UPDATE pallets SET scanned_at=UTC_TIMESTAMP(),scanned_by=?,scan_seq=?,scan_source=? WHERE code=? AND scanned_at IS NULL')->execute([$user,$seq,$source,$parsed['code']]);
                        $result = 'ok';
                    }
                }
            }
        }
        $pdo->prepare('INSERT INTO scan_events(client_event_id,ts,user_login,device_id,raw_code,result,sh_expected,sh_found,pallet_code) VALUES(?,UTC_TIMESTAMP(),?,?,?,?,?,?,?)')
            ->execute([$clientEventId,$user,$source,mb_substr($raw, 0, 120),$result,$scope,$shFound,$palletCode]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }throw $e;
    }
    return pallet_scan_group_response($pdo, $shList, $result, to_str_or_null($palletCode), $shFound, false);
}

/**
 * @param array<mixed> $shList
 * @return array<mixed>
 */
function pallet_scan_group_response(PDO $pdo, array $shList, string $result, ?string $palletCode, ?string $shFound, bool $replayed): array
{
    $state = pallet_scan_state_group($pdo, $shList);
    $no = null;
    $sh = null;
    if ($palletCode !== null && preg_match('/-P(\d{2,3})$/', $palletCode, $m)) {
        $no = (int)$m[1];
        foreach ($state['pallets'] as $p) {
            $p = $p;
            if ($p['code'] === $palletCode) {
                $sh = $p['sh'];
                break;
            }
        }
    }
    // 2.12.0 (UX-01B): a refused combined scan names the shipments that are no longer pending (additive response key;
    // read-only, the refusal itself is unchanged: nothing is scanned while any shipment of the group is not pending)
    $notPending = [];
    if ($result === 'not_pending') {
        $placeholders = implode(',', array_fill(0, count($shList), '?'));
        $q = $pdo->prepare("SELECT sh,cmr_status,loading_status FROM shipments WHERE sh IN ($placeholders)");
        $q->execute(array_values($shList));
        $found = [];
        foreach (fetch_rows($q) as $row) {
            $found[to_str($row['sh'])] = $row['cmr_status'] !== 'Cancelled' && $row['loading_status'] === 'Pending';
        }
        foreach ($shList as $listed) {
            if (!($found[to_str($listed)] ?? false)) {
                $notPending[] = to_str($listed);
            }
        }
    }
    return ['ok' => true,'result' => $result,'pallet_no' => $no,'pallet_sh' => $sh,'pallet_code' => $palletCode,'sh_found' => $shFound,'replayed' => $replayed,'scanned' => $state['scanned'],'total' => $state['total'],
        'not_pending_sh' => $notPending,
        'pallets' => array_map(static fn (array $r) => ['sh' => $r['sh'],'no' => to_int($r['pallet_no']),'scanned' => $r['scanned_at'] !== null,'source' => $r['scan_source']], $state['pallets'])];
}

/** Cancels a combined scan session: resets every shipment in the group, reusing the already-tested
 *  pallet_scan_reset() per shipment (same "shipment not pending" refusal rule for each). Returns the total reset.
  * @param array<mixed> $shList
  */
function pallet_scan_reset_group(PDO $pdo, array $shList, string $user): int
{
    $shList = array_values(array_unique(array_filter(array_map(static fn ($v) => trim(to_str($v)), $shList), static fn ($v) => $v !== '')));
    if (!$shList) {
        throw new ScanRequestException('No shipments in this scan session');
    }
    loading_group_guard($shList);
    $total = 0;
    foreach ($shList as $sh) {
        $total += pallet_scan_reset($pdo, $sh, $user);
    }
    return $total;
}
