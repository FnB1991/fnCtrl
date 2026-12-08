<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';
/*
 * Values derived from the settings table (setting()), with their limits, in one place. No database access of its own
 * beyond setting(); safe to load from tests that provide their own setting().
 */

/**
 * DUP-08: session idle and absolute limits in seconds (idle 5-480 minutes, default 60; absolute 1-24 hours, default 12).
 * @return array{0:int,1:int}
 */
function session_limits(): array
{
    $idle = max(5, min(480, (int)setting('session_idle_minutes', '60'))) * 60;
    $absolute = max(1, min(24, (int)setting('session_max_hours', '12'))) * 3600;
    return [$idle,$absolute];
}

/** CQ-05: the goods description used when the form leaves it empty (General Settings > CMR, setting cmr_default_goods). */
const FN_DEFAULT_GOODS = 'Computer Parts';
function shipment_default_goods(): string
{
    try {
        $v = trim(setting('cmr_default_goods', FN_DEFAULT_GOODS));
    } catch (Throwable $e) {
        $v = '';
    }
    return $v !== '' ? mb_substr($v, 0, 200) : FN_DEFAULT_GOODS;
}
/** @param array<mixed> $d */
function shipment_goods(array $d): string
{
    $g = trim(to_str($d['goods'] ?? ''));
    return $g !== '' ? $g : shipment_default_goods();
}

/*
 * DB-02 (decision): there is no history retention. The history table is append-only by design (triggers
 * history_no_update / history_no_delete reject every UPDATE and DELETE, see release/production/SECURITY.md "Audit
 * trail"), so nothing in the application deletes history. Growth is handled by index-friendly date ranges
 * (local_day_range_utc()) and pagination. A retention period would need a migration that changes the triggers and an
 * explicit owner decision; it is documented in docs/ARCHITECTURE.md.
 */
