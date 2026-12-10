<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';

/*
 * 2.11.3: the size limit of a combined loading session (several shipments loaded together on one truck). One limit,
 * checked by the server wherever a group is used: the combined scan page, each scan, "Stop and reset scans" and the
 * group confirmation (mark_loaded_batch()).
 *
 * 30 shipments: a full trailer holds 33 EUR pallets, so 30 shipments covers any realistic truck, and 30 SH of up to
 * 32 characters plus the commas (989 characters) fit scan_events.sh_expected VARCHAR(1024) (migration 032), where
 * each scan of the session records the full SH list for the audit trail.
 */
const LOADING_GROUP_MAX_SHIPMENTS = 30;

/** A group of more than LOADING_GROUP_MAX_SHIPMENTS shipments: a permanent refusal (4xx), never retried. */
final class LoadingGroupTooLargeException extends RuntimeException
{
}

/**
 * Refuses a group larger than LOADING_GROUP_MAX_SHIPMENTS (counted after trimming and removing empty and repeated SH).
 * @param array<mixed> $shList
 */
function loading_group_guard(array $shList): void
{
    $n = count(array_unique(array_filter(array_map(static fn ($v) => trim(to_str($v)), $shList), static fn ($v) => $v !== '')));
    if ($n > LOADING_GROUP_MAX_SHIPMENTS) {
        throw new LoadingGroupTooLargeException(t('err_loading_group_too_large', ['max' => (string)LOADING_GROUP_MAX_SHIPMENTS, 'n' => (string)$n]));
    }
}
