<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$read = static fn (string $p): string => (string)file_get_contents($root.'/'.$p);
$checks = [
 ['app/core/helpers.php','function db_column_exists','optional columns are detected safely'],
 ['app/core/helpers.php','function resolve_shipment_responsible','server-side responsible resolver exists'],
 ['app/core/helpers.php', <<<'NEEDLE'
if (actor_may_assign_responsible($actor, $perm))
NEEDLE
 ,'only Admin or a user with the assign_responsible permission may select another responsible user (v2.2.2)'],
 ['app/core/helpers.php','active=1 AND deleted_at IS NULL','responsible users must exist and be active'],
 ['app/core/shipments.php',"db_column_exists('shipments','printed_recorded_by')",'creation writes recorded-by only when migration column exists'],
 ['app/core/shipments.php',"db_column_exists('shipments','loaded_recorded_by')",'loading writes recorded-by only when migration column exists'],
 ['app/views/new.php', <<<'NEEDLE'
actor_may_assign_responsible($u,'shipments.assign_responsible')
NEEDLE
 ,'creation select is shown only with shipments.assign_responsible (v2.2.2)'],
 ['app/views/loading.php', <<<'NEEDLE'
actor_may_assign_responsible($u,'loading.assign_responsible')
NEEDLE
 ,'loading select is shown only with loading.assign_responsible (v2.2.2)'],
 ['app/views/loading-scan.php', <<<'NEEDLE'
actor_may_assign_responsible($u,'loading.assign_responsible')
NEEDLE
 ,'scan confirmation select is shown only with loading.assign_responsible (v2.2.2)'],
 ['app/core/shipments.php', <<<'NEEDLE'
resolve_shipment_responsible($d,$actor,'loading.assign_responsible')
NEEDLE
 ,'loading resolves the responsible user against loading.assign_responsible (v2.2.2)'],
 ['app/core/shipments.php', <<<'NEEDLE'
resolve_shipment_responsible($d,$actor,'shipments.assign_responsible')
NEEDLE
 ,'CMR creation resolves the responsible user against shipments.assign_responsible (v2.2.2)'],
 // TST-01: the loading endpoint passing 'responsible' to mark_loaded() is checked by request in tests/front_controller_behaviour_test.php
 ['app/views/shipments.php', <<<'NEEDLE'
$r['loading_status']!=='Loaded'
NEEDLE
 ,'Loaded shipments do not show Correct in list'],
 ['app/views/detail.php', <<<'NEEDLE'
$s['loading_status']!=='Loaded'
NEEDLE
 ,'Loaded shipments do not show Correct in detail'],
 ['app/views/new.php',"t('err_loaded_correct')",'direct correction request reports the loaded-specific message'],
];
foreach ($checks as [$file,$needle,$label]) {
    $ok = src_has($read($file), trim($needle));
    echo ($ok ? 'PASS ' : 'FAIL ').$label."\n";
    if (!$ok) {
        exit(1);
    }
}
