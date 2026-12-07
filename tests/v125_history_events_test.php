<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);// v2.3.0: the event map moved to the shared registry history_event_registry() in app/core/history_text.php
$history = (string)file_get_contents($root.'/app/core/history_text.php');
$map = preg_match('/function history_event_registry\(\).*?\n\}/s', $history, $m) ? $m[0] : '';
$events = ['Customer address normalized','Customer verification failed','System update started','System update applied','System update migration_failed','System update failed','System update rolled back','System update maintenance_disabled','2FA enabled','2FA disabled','Trusted device removed','All trusted devices removed','CMR created','Correction','SH Manual Created','Loaded','Loading reverted','Reprint requested','Customer created','Customer updated','Customer active changed','Customers imported','Carrier created','Carrier updated','Carriers imported','User created','User deleted','User profile updated','User permissions changed','User status changed','User role changed','Temporary password generated','Role created','Role renamed','Role deleted','Role permissions changed','Maintenance enabled','Maintenance disabled','Settings changed','Password changed','Logout','Session expired','Login attempts unblocked'];
foreach ($events as $event) {
    $ok = src_has($map, "'".$event."'");
    echo ($ok ? 'PASS ' : 'FAIL ').'history event mapped: '.$event."\n";
    if (!$ok) {
        exit(1);
    }
}

$requiredKeys = ['event_customer_address_normalized','event_customer_verification_failed','history_verification_osm_failed','history_verification_vies_failed','history_verification_transport_failed','event_system_update_started','event_system_update_applied','event_system_update_migration_failed','event_system_update_failed','event_system_update_rolled_back','event_system_update_maintenance_disabled','event_2fa_enabled','event_2fa_disabled','event_trusted_device_removed','event_all_trusted_devices_removed','event_shipment_loaded','history_loading_registered'];
foreach (['en','pt','nl'] as $locale) {
    $catalog = require $root.'/lang/'.$locale.'.php';
    foreach ($requiredKeys as $key) {
        $ok = isset($catalog[$key]) && $catalog[$key] !== '';
        echo ($ok ? 'PASS ' : 'FAIL ').$locale.' translation: '.$key."\n";
        if (!$ok) {
            exit(1);
        }
    }
}
