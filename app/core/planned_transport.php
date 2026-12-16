<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';
// optional planned transport details of a shipment (planned pickup date, driver name, truck and trailer
// plates -- planning data only, never printed on the CMR), the automatic CMR date, and the Outbound list rows.
// Kept apart from shipments.php so the view render tests can load the real code with their fake PDO.

/** true once migration 027 has added the planned transport columns; the code keeps working before it runs. */
function shipment_planned_transport_ready(): bool
{
    return db_column_exists('shipments', 'planned_pickup_date');
}
/**
 * the optional planned transport details of a CMR form post (planning data only, never printed on the CMR).
 * Text is trimmed with inner whitespace collapsed, plates are upper-cased, and an empty value becomes null.
 * @return array{planned_pickup_date:?string,planned_driver_name:?string,planned_truck_plate:?string,planned_trailer_plate:?string}
 * @param array<mixed> $d
 */
function shipment_planned_transport(array $d): array
{
    $text = static fn (string $k): string => clean_spaces(to_str($d[$k] ?? ''));
    $date = $text('planned_pickup_date');
    $driver = $text('planned_driver_name');
    $truck = shipment_plate_normalize(to_str($d['planned_truck_plate'] ?? ''));
    $trailer = shipment_plate_normalize(to_str($d['planned_trailer_plate'] ?? ''));
    return ['planned_pickup_date' => $date === '' ? null : $date,'planned_driver_name' => $driver === '' ? null : $driver,'planned_truck_plate' => $truck === '' ? null : $truck,'planned_trailer_plate' => $trailer === '' ? null : $trailer];
}
/** one vehicle plate as stored: trimmed, inner whitespace collapsed, upper-case (planned plates and the actual truck plate). */
function shipment_plate_normalize(string $plate): string
{
    return mb_strtoupper(trim((string)preg_replace('/\s+/u', ' ', $plate)), 'UTF-8');
}
/** the CMR date is always the installation's local date of the save (creation or valid correction), never a form value. */
function shipment_cmr_date_today(): string
{
    return date('Y-m-d');
}

/**
 * pending shipments for the Outbound list, shared by the page (app/views/loading.php) and its auto-refresh
 * (index.php?p=loading-data) so both always show the same columns. The planned transport columns are read only once
 * migration 027 has run; before that they come back as null.
 * @return list<array<string,mixed>>
 */
/**
 * pending shipments matching an optional search, used by the Outbound page and its refresh.
 * @return array{0:string,1:list<string>}
 */
function loading_pending_filter(string $q): array
{
    $q = trim($q);
    if ($q === '') {
        return ['',[]];
    }$like = '%'.$q.'%';
    return [' AND (s.sh LIKE ? OR s.company LIKE ? OR s.planned_carrier LIKE ? OR EXISTS(SELECT 1 FROM shipment_refs r2 WHERE r2.sh=s.sh AND (r2.crn LIKE ? OR r2.crn_display LIKE ? OR r2.ref_value LIKE ? OR r2.po LIKE ?)))',array_fill(0, 7, $like)];
}
/** how many shipments are pending (with the same optional search), so the page can say when the list is capped. */
function loading_pending_count(string $q = ''): int
{
    [$where,$args] = loading_pending_filter($q);
    $st = db()->prepare("SELECT COUNT(*) FROM shipments s WHERE s.cmr_status='Printed' AND s.loading_status='Pending'".$where);
    $st->execute($args);
    return (int)$st->fetchColumn();
}
/** the Outbound list is capped (oldest CMR date first) so a large backlog no longer renders and refreshes every row. */
const FN_OUTBOUND_LIMIT = 300;
/** @return list<array<string,mixed>> */
function loading_pending_rows(string $q = '', int $limit = FN_OUTBOUND_LIMIT): array
{
    [$where,$args] = loading_pending_filter($q);
    $limit = max(1, min(2000, $limit));
    $planned = shipment_planned_transport_ready() ? 's.planned_pickup_date,s.planned_driver_name,s.planned_truck_plate,s.planned_trailer_plate,' : 'NULL planned_pickup_date,NULL planned_driver_name,NULL planned_truck_plate,NULL planned_trailer_plate,';
    $st = db()->prepare("SELECT s.sh,s.company,s.country_iso,s.pallets,s.ctn,s.planned_carrier,".$planned."GROUP_CONCAT(COALESCE(NULLIF(r.crn_display,''), r.ref_value) ORDER BY r.position SEPARATOR ', ') crns,(SELECT COUNT(*) FROM pallets p WHERE p.sh=s.sh AND p.status='active') pallet_total,(SELECT COUNT(*) FROM pallets p WHERE p.sh=s.sh AND p.status='active' AND p.scanned_at IS NOT NULL) pallet_scanned FROM shipments s LEFT JOIN shipment_refs r ON r.sh=s.sh WHERE s.cmr_status='Printed' AND s.loading_status='Pending'".$where." GROUP BY s.sh ORDER BY s.cmr_date,s.sh LIMIT ".$limit);
    $st->execute($args);
    $rows = fetch_rows($st);
    foreach ($rows as &$row) {
        $pickup = to_str($row['planned_pickup_date'] ?? '');
        $row['planned_pickup_text'] = $pickup !== '' ? date_text('d-m-Y', $pickup) : '';
        $vehicle = implode(' / ', array_filter([to_str($row['planned_truck_plate'] ?? ''),to_str($row['planned_trailer_plate'] ?? '')], static fn ($v) => $v !== ''));
        $row['planned_transport_lines'] = array_values(array_filter([to_str($row['planned_driver_name'] ?? ''),$vehicle], static fn ($v) => $v !== ''));
    }
    unset($row);
    return $rows;
}

/**
 * extra shipment columns matched by the shipment search (Shipments list and global search): the actual truck
 * plate recorded at loading and, once migration 027 has run, the planned driver name and truck / trailer plates.
 * @return list<string> qualified column names for "col LIKE ?" terms
 */
function shipment_search_transport_columns(string $alias = 's'): array
{
    $cols = [$alias.'.truck_plate'];
    if (shipment_planned_transport_ready()) {
        foreach (['planned_driver_name','planned_truck_plate','planned_trailer_plate'] as $c) {
            $cols[] = $alias.'.'.$c;
        }
    }
    return $cols;
}

/**
 * 2.13.1 (PERF-08): shipments whose number or active CRN is exactly $q, read on the unique indexes (shipments primary
 * key, shipment_refs.crn_unique). The shipments list shows only these when there are any (inside its filters), and
 * runs the LIKE text search otherwise. Comparison follows the column collation (case-insensitive).
 *
 * @return list<string>
 */
function shipment_search_exact_matches(string $q): array
{
    $q = trim($q);
    if ($q === '' || mb_strlen($q) > 40 || preg_match('/\s/u', $q)) {
        return [];
    }
    $st = db()->prepare('SELECT sh FROM shipments WHERE sh=? UNION SELECT sh FROM shipment_refs WHERE crn_unique=? AND active=1');
    $st->execute([$q, $q]);
    return array_values(array_unique(array_map('to_str', $st->fetchAll(PDO::FETCH_COLUMN))));
}
