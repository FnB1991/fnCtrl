<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
require_once dirname(__DIR__).'/app/core/auth.php';
$failed = 0;
$expected = ['customers.export','carriers.export','shipments.export'];
foreach ($expected as $perm) {
    $ok = in_array($perm, permission_catalog(), true);
    echo ($ok ? 'PASS ' : 'FAIL ').$perm." is catalogued\n";
    if (!$ok) {
        $failed++;
    }
    $ok = permission_default('operator', $perm) === false
        && permission_default('viewer', $perm) === false
        && permission_default('logistics', $perm) === false
        && permission_default('custom-role', $perm) === false
        && permission_default('admin', $perm) === true;
    echo ($ok ? 'PASS ' : 'FAIL ').$perm." defaults to Admin only\n";
    if (!$ok) {
        $failed++;
    }
    $dep = permission_dependencies($perm);
    $view = str_replace('.export', '.view', $perm);
    $ok = in_array($view, $dep, true);
    echo ($ok ? 'PASS ' : 'FAIL ').$perm." depends on ".$view."\n";
    if (!$ok) {
        $failed++;
    }
}
$views = ['customers' => 'app/views/customers.php','carriers' => 'app/views/carriers.php','shipments' => 'app/views/shipments.php'];
foreach ($views as $key => $file) {
    $s = file_get_contents(dirname(__DIR__).'/'.$file);
    $ok = src_has($s, "require_perm('".$key.".export')")
        && src_has($s, "can('".$key.".export')");
    echo ($ok ? 'PASS ' : 'FAIL ').$key." export route and button are permission-guarded\n";
    if (!$ok) {
        $failed++;
    }
}
$m = file_get_contents(dirname(__DIR__).'/sql/migrations/017_export_permissions.sql');
$ok = src_count($m, 'SELECT `key`') === 3 && src_count($m, "WHERE `key` <> 'admin'") === 3;
echo ($ok ? 'PASS ' : 'FAIL ')."migration 017 inserts deny rows for every non-admin role idempotently\n";
if (!$ok) {
    $failed++;
}
exit($failed === 0 ? 0 : 1);
