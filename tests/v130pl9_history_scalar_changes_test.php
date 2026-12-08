<?php

declare(strict_types=1);
// v1.3.0-pl9: found by PHPStan level 4 — history rows whose values are stored as plain text by add_history()
// (cancel: "Printed" -> "Cancelled"; loading reverted: "Loaded" -> "Pending") never showed the status change.
// Runs the real history_value_text()/history_timeline_changes() from app/core/history_text.php.
$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL')." $name\n";
    if (!$ok) {
        $fail++;
    }
}
function t(string $k, array $v = []): string
{
    $m = ['status' => 'Status','loading_status' => 'Loading status','status_printed' => 'Printed','status_cancelled' => 'Cancelled','status_loaded' => 'Loaded','status_pending' => 'Pending','history_reason' => 'Reason','field_truck_plate' => 'Truck plate','to_define' => 'To define'];
    return $m[$k] ?? $k;
}
function qty_label(int $n): string
{
    return (string)$n;
}
function app_relative_path_text(string $s): string
{
    return $s;
}
// v2.3.0: the timeline functions moved to app/core/history_text.php
function fmt_local(?string $s): string
{
    return (string)$s;
}
function format_weight(mixed $v): string
{
    return (string)$v;
}
require dirname(__DIR__).'/app/core/history_text.php';
$c = history_timeline_changes(['event_type' => 'Cancelled','previous_value' => 'Printed','new_value' => 'Cancelled','details' => 'Reason: wrong address']);
check('cancel shows the status change', in_array('Status: Printed → Cancelled', $c, true));
check('cancel still shows the reason', in_array('Reason: wrong address', $c, true));
$c = history_timeline_changes(['event_type' => 'Cancelled After Loading','previous_value' => 'Printed','new_value' => 'Cancelled','details' => 'x']);
check('cancel after loading shows the status change', in_array('Status: Printed → Cancelled', $c, true));
$c = history_timeline_changes(['event_type' => 'Loading reverted','previous_value' => 'Loaded','new_value' => 'Pending','details' => '']);
check('loading reverted shows the loading status change', $c === ['Loading status: Loaded → Pending']);
$c = history_timeline_changes(['event_type' => 'Shipment corrected','previous_value' => json_encode(['truck_plate' => 'AB-1']),'new_value' => json_encode(['truck_plate' => 'CD-2']),'details' => '']);
check('JSON changes still listed field by field', $c === ['Truck plate: AB-1 → CD-2']);
$c = history_timeline_changes(['event_type' => 'User deleted','previous_value' => null,'new_value' => 'joao','details' => '']);
check('other plain-text events add nothing', $c === []);
$c = history_timeline_changes(['event_type' => 'Login','previous_value' => null,'new_value' => null,'details' => '']);
check('empty values add nothing', $c === []);
exit($fail ? 1 : 0);
