<?php

declare(strict_types=1);

/**
 * ARC-01: the permission check inside domain functions (shipments, documents). The entry point (endpoint or view)
 * authorises the request first with require_perm(); this second check throws instead of redirecting or printing a
 * page, so the domain function never writes HTTP output and can run from any entry point.
 */
function domain_require(string $perm): void
{
    if (!can($perm)) {
        throw new RuntimeException((function_exists('license_denial_message') ? license_denial_message($perm) : null) ?? t('permission_denied'));
    }
}
