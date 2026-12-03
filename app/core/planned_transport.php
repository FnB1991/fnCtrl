<?php
declare(strict_types=1);
// v2.2.0: optional planned transport details of a shipment (planned pickup date, driver name, truck and trailer
// plates -- planning data only, never printed on the CMR), the automatic CMR date, and the Outbound list rows.
// Kept apart from shipments.php so the view render tests can load the real code with their fake PDO.

/** v2.2.0: true once migration 027 has added the planned transport columns; the code keeps working before it runs. */
function shipment_planned_transport_ready(): bool { return db_column_exists('shipments','planned_pickup_date'); }
/**
 * v2.2.0: the optional planned transport details of a CMR form post (planning data only, never printed on the CMR).
 * Text is trimmed with inner whitespace collapsed, plates are upper-cased, and an empty value becomes null.
 * @return array{planned_pickup_date:?string,planned_driver_name:?string,planned_truck_plate:?string,planned_trailer_plate:?string}
 */
function shipment_planned_transport(array $d): array {
    $text=static fn(string $k): string=>clean_spaces((string)($d[$k]??''));
    $date=$text('planned_pickup_date');$driver=$text('planned_driver_name');
    $truck=shipment_plate_normalize((string)($d['planned_truck_plate']??''));$trailer=shipment_plate_normalize((string)($d['planned_trailer_plate']??''));
    return ['planned_pickup_date'=>$date===''?null:$date,'planned_driver_name'=>$driver===''?null:$driver,'planned_truck_plate'=>$truck===''?null:$truck,'planned_trailer_plate'=>$trailer===''?null:$trailer];
}
/** v2.2.3: one vehicle plate as stored: trimmed, inner whitespace collapsed, upper-case (planned plates and the actual truck plate). */
function shipment_plate_normalize(string $plate): string { return mb_strtoupper(trim((string)preg_replace('/\s+/u',' ',$plate)),'UTF-8'); }
/** v2.2.0: the CMR date is always the installation's local date of the save (creation or valid correction), never a form value. */
function shipment_cmr_date_today(): string { return date('Y-m-d'); }

/**
 * v2.2.0: pending shipments for the Outbound list, shared by the page (app/views/loading.php) and its auto-refresh
 * (index.php?p=loading-data) so both always show the same columns. The planned transport columns are read only once
 * migration 027 has run; before that they come back as null.
 * @return list<array<string,mixed>>
 */
function loading_pending_rows(): array {
    $planned=shipment_planned_transport_ready()?'s.planned_pickup_date,s.planned_driver_name,s.planned_truck_plate,s.planned_trailer_plate,':'NULL planned_pickup_date,NULL planned_driver_name,NULL planned_truck_plate,NULL planned_trailer_plate,';
    $rows=db()->query("SELECT s.sh,s.company,s.country_iso,s.pallets,s.ctn,s.planned_carrier,".$planned."GROUP_CONCAT(COALESCE(NULLIF(r.crn_display,''), r.ref_value) ORDER BY r.position SEPARATOR ', ') crns,(SELECT COUNT(*) FROM pallets p WHERE p.sh=s.sh AND p.status='active') pallet_total,(SELECT COUNT(*) FROM pallets p WHERE p.sh=s.sh AND p.status='active' AND p.scanned_at IS NOT NULL) pallet_scanned FROM shipments s LEFT JOIN shipment_refs r ON r.sh=s.sh WHERE s.cmr_status='Printed' AND s.loading_status='Pending' GROUP BY s.sh ORDER BY s.cmr_date,s.sh")->fetchAll(PDO::FETCH_ASSOC);
    foreach($rows as &$row){
        $pickup=(string)($row['planned_pickup_date']??'');
        $row['planned_pickup_text']=$pickup!==''?date('d-m-Y',strtotime($pickup)):'';
        $vehicle=implode(' / ',array_filter([(string)($row['planned_truck_plate']??''),(string)($row['planned_trailer_plate']??'')],static fn($v)=>$v!==''));
        $row['planned_transport_lines']=array_values(array_filter([(string)($row['planned_driver_name']??''),$vehicle],static fn($v)=>$v!==''));
    }
    unset($row);
    return $rows;
}

/**
 * v2.2.0: extra shipment columns matched by the shipment search (Shipments list and global search): the actual truck
 * plate recorded at loading and, once migration 027 has run, the planned driver name and truck / trailer plates.
 * @return list<string> qualified column names for "col LIKE ?" terms
 */
function shipment_search_transport_columns(string $alias='s'): array {
    $cols=[$alias.'.truck_plate'];
    if(shipment_planned_transport_ready())foreach(['planned_driver_name','planned_truck_plate','planned_trailer_plate'] as $c)$cols[]=$alias.'.'.$c;
    return $cols;
}
