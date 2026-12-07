<?php
declare(strict_types=1);
/*
 * Values derived from the settings table (setting()), with their limits, in one place. No database access of its own
 * beyond setting(); safe to load from tests that provide their own setting().
 */

/**
 * DUP-08: session idle and absolute limits in seconds (idle 5-480 minutes, default 60; absolute 1-24 hours, default 12).
 * @return array{0:int,1:int}
 */
function session_limits(): array {
    $idle=max(5,min(480,(int)setting('session_idle_minutes','60')))*60;
    $absolute=max(1,min(24,(int)setting('session_max_hours','12')))*3600;
    return [$idle,$absolute];
}

/** CQ-05: the goods description used when the form leaves it empty (General Settings > CMR, setting cmr_default_goods). */
const FN_DEFAULT_GOODS = 'Computer Parts';
function shipment_default_goods(): string {
    try { $v = trim(setting('cmr_default_goods', FN_DEFAULT_GOODS)); } catch (Throwable $e) { $v = ''; }
    return $v !== '' ? mb_substr($v, 0, 200) : FN_DEFAULT_GOODS;
}
/** @param array<mixed> $d */
function shipment_goods(array $d): string { $g = trim((string)($d['goods'] ?? '')); return $g !== '' ? $g : shipment_default_goods(); }

/**
 * DB-02: optional retention for routine sign-in events. Setting history_retention_days: 0 (default) keeps everything;
 * otherwise 90 to 3650 days. Only the event types in history_retention_event_types() are ever removed: shipment,
 * loading, customer, carrier, settings, permission and security events (failed or blocked sign-ins, 2FA and password
 * changes) are kept for good, because they are the audit trail.
 */
function history_retention_days(): int {
    $d=(int)setting('history_retention_days','0');
    return $d<=0?0:max(90,min(3650,$d));
}
/** @return list<string> */
function history_retention_event_types(): array { return ['Login','Logout','Session expired']; }
