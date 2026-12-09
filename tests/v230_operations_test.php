<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// 2.3.0 operations and navigation: M1 overdue threshold, M2 System health, M3 health endpoint, M4 scheduled backup,
// M5 print-to-load lead time, detail hub (scan / revert loading), print page next step, pallet code search.
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL')." $name\n";
    if (!$ok) {
        $fail++;
    }
}
$read = fn (string $p) => (string)src_file("$root/$p");
$idx = $read('public/index.php');
$render = $read('app/core/render.php');
// M1
$dash = $read('app/views/dashboard.php');
check('overdue threshold comes from the stale_pending_days setting', src_has($read('app/core/helpers.php'), 'function stale_pending_days(): int') && src_has($dash, '$staleDays=stale_pending_days();') && !str_contains($dash, 'INTERVAL 2 DAY'));
check('dashboard overdue count is the real total and links to the Shipments filter', src_has($dash, '$overdueCount=(int)$overdueCountQ->fetchColumn();') && src_has($dash, "app_url('shipments',['period'=>'overdue'])"));
check('Shipments has the overdue filter', src_has($read('app/views/shipments.php'), "elseif(\$period==='overdue')"));
check('threshold is editable in Settings (1-60)', src_has($read('app/views/settings.php'), 'name="stale_pending_days"') && src_has($read('app/views/settings.php'), "if(\$k==='stale_pending_days'&&(!ctype_digit(\$v)||(int)\$v<1||(int)\$v>60))continue;"));
// M2
require_once dirname(__DIR__).'/app/core/routes.php';
check('System health page needs admin.integrity and is a General Settings tab', fn_route_permission('system-health') === 'admin.integrity' && src_has($read('app/views/system-health.php'), "require_perm('admin.integrity');") && src_has($render, "'system-health'=>['label'=>'admin_system_health'")); // refused by request: tests/front_controller_behaviour_test.php
// M3
$health = $read('public/health.php');
check('health.php answers ok/unavailable with 200/503 and no session', src_has($health, 'http_response_code($ok ? 200 : 503);') && !str_contains($health, 'session_start') && !str_contains($health, 'bootstrap.php') && !preg_match('/VERSION|PHP_VERSION/', $health));
// M4
check('scheduled backup CLI uses the shared, encrypted backup', src_has($read('bin/fncontrol-backup.php'), "migration_backup('scheduled', 'cli')") && src_has($read('app/core/migrations.php'), 'return backup_create($kind,$source);') && src_has($read('app/core/backup.php'), "\$base='cmr-'.(\$kind==='scheduled'?'scheduled':'before-migrations').'-'.\$stamp"));
require_once "$root/app/core/backup_crypto.php";
check('scheduled backups are downloadable and pruned like the others', preg_match(FN_BACKUP_NAME_RE, 'cmr-scheduled-20261204-024000.sql.gz.fncb') === 1 && preg_match(FN_BACKUP_NAME_RE, 'cmr-before-migrations-20261204-024000.sql.gz') === 1 && preg_match(FN_BACKUP_NAME_RE, 'cmr-other-1.sql.gz') === 0);
$dir = sys_get_temp_dir().'/fn-prune-'.bin2hex(random_bytes(4));
mkdir($dir);
$now = time();
foreach (['cmr-scheduled-a.sql.gz.fncb' => 40,'cmr-scheduled-b.sql.gz.fncb' => 35,'cmr-before-migrations-c.sql.gz' => 33,'cmr-scheduled-d.sql.gz' => 32,'cmr-scheduled-e.sql.gz' => 1,'notes.txt' => 90] as $n => $days) {
    touch("$dir/$n", $now - $days * 86400);
}
$removed = backup_prune($dir, 30, $now);
$left = array_map('basename', glob("$dir/*"));
sort($left);
check('prune removes old scheduled and migration backups, keeps newest 3 and other files', $removed === 2 && $left === ['cmr-before-migrations-c.sql.gz','cmr-scheduled-d.sql.gz','cmr-scheduled-e.sql.gz','notes.txt']);
array_map('unlink', glob("$dir/*"));
rmdir($dir);
// M5
$rep = $read('app/core/reports.php');
check('lead time: average, median and share within 24 h from printed_at to loaded_at', src_has($rep, 'function report_lead_time(array $f): array') && src_has($rep, 'TIMESTAMPDIFF(MINUTE,printed_at,loaded_at)') && src_has($read('app/views/reports.php'), 'report_duration_label(to_int_or_null($lead[\'median\']))'));
// navigation
$det = $read('app/views/detail.php');
check('detail: Scan pallets for printed, not loaded shipments', src_has($det, "app_url('loading-scan',['sh'=>\$sh])") && src_has($det, "\$palletRows&&can('loading.confirm')"));
check('detail: Revert loading asks a reason and needs loading.confirm', src_has($det, "elseif((\$_POST['action']??'')==='revert'){require_perm('loading.confirm');revert_loaded(") && src_has($det, 'id="detail-revert-dialog"') && src_has($det, 'name="reason" required minlength="3"'));
check('print page offers the next step (scan pallets)', src_has($read('app/views/print-docs.php'), "t('print_docs_next_scan')"));
check('search opens the shipment of an exact pallet code', src_has($read('app/views/search.php'), "SELECT sh FROM pallets WHERE code=? LIMIT 1"));
foreach (['en','pt','nl'] as $l) {
    $L = require "$root/lang/$l.php";
    $miss = array_filter(['loading_revert','loading_revert_details','print_docs_next_scan','dashboard_overdue_title_n','stale_pending_days_label','admin_system_health','health_summary_success','health_summary_warn','health_summary_error','report_lead_time_title','duration_days_hours','duration_hours_minutes','duration_minutes','health_just_now'], fn ($k) => empty($L[$k]));
    check("$l has the operations texts", !$miss);
}
// C1/C2
$ci = $read('.github/workflows/ci.yml');
check('CI installs PHPStan and requires it', src_has($ci, 'FN_REQUIRE_TOOLS: phpstan') && src_has($read('bin/run-tests.php'), "getenv('FN_REQUIRE_TOOLS')") && src_has($read('composer.json'), '"phpstan/phpstan": "2.3.7"'));
$list = array_values(array_filter(array_map('trim', file("$root/tests/browser-tests.txt")), fn ($l) => $l !== '' && $l[0] !== '#'));
check('every listed browser test exists and CI runs the list', $list !== [] && !array_filter($list, fn ($t) => !is_file("$root/tests/$t")) && src_has($ci, 'done < tests/browser-tests.txt'));
check('browser tests take CHROMIUM_PATH instead of a fixed /usr/bin/chromium', !array_filter($list, fn ($t) => src_has($read("tests/$t"), "executable_path='/usr/bin/chromium'")));
exit($fail ? 1 : 0);
