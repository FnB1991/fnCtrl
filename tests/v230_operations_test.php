<?php
declare(strict_types=1);
// 2.3.0 operations and navigation: M1 overdue threshold, M2 System health, M3 health endpoint, M4 scheduled backup,
// M5 print-to-load lead time, detail hub (scan / revert loading), print page next step, pallet code search.
$root=dirname(__DIR__);$fail=0;
function check(string $name,bool $ok):void{global $fail;echo ($ok?'PASS':'FAIL')." $name\n";if(!$ok)$fail++;}
$read=fn(string $p)=>(string)file_get_contents("$root/$p");
$idx=$read('public/index.php');$render=$read('app/core/render.php');
// M1
$dash=$read('app/views/dashboard.php');
check('overdue threshold comes from the stale_pending_days setting',str_contains($read('app/core/helpers.php'),'function stale_pending_days(): int')&&str_contains($dash,'$staleDays=stale_pending_days();')&&!str_contains($dash,'INTERVAL 2 DAY'));
check('dashboard overdue count is the real total and links to the Shipments filter',str_contains($dash,'$overdueCount=(int)$overdueCountQ->fetchColumn();')&&str_contains($dash,"app_url('shipments',['period'=>'overdue'])"));
check('Shipments has the overdue filter',str_contains($read('app/views/shipments.php'),"elseif(\$period==='overdue')"));
check('threshold is editable in Settings (1-60)',str_contains($read('app/views/settings.php'),'name="stale_pending_days"')&&str_contains($read('app/views/settings.php'),"if(\$k==='stale_pending_days'&&(!ctype_digit(\$v)||(int)\$v<1||(int)\$v>60))continue;"));
// M2
require_once dirname(__DIR__).'/app/core/routes.php'; check('System health page needs admin.integrity and is a General Settings tab',fn_route_permission('system-health')==='admin.integrity'&&str_contains($read('app/views/system-health.php'),"require_perm('admin.integrity');")&&str_contains($render,"'system-health'=>['label'=>'admin_system_health'")); // refused by request: tests/front_controller_behaviour_test.php
// M3
$health=$read('public/health.php');
check('health.php answers ok/unavailable with 200/503 and no session',str_contains($health,'http_response_code($ok ? 200 : 503);')&&!str_contains($health,'session_start')&&!str_contains($health,'bootstrap.php')&&!preg_match('/VERSION|PHP_VERSION/',$health));
// M4
check('scheduled backup CLI uses the shared, encrypted backup',str_contains($read('bin/fncontrol-backup.php'),"migration_backup('scheduled', 'cli')")&&str_contains($read('app/core/migrations.php'),"\$name='cmr-'.(\$kind==='scheduled'?'scheduled':'before-migrations')"));
require_once "$root/app/core/backup_crypto.php";
check('scheduled backups are downloadable and pruned like the others',preg_match(FN_BACKUP_NAME_RE,'cmr-scheduled-20261204-024000.sql.gz.fncb')===1&&preg_match(FN_BACKUP_NAME_RE,'cmr-before-migrations-20261204-024000.sql.gz')===1&&preg_match(FN_BACKUP_NAME_RE,'cmr-other-1.sql.gz')===0);
$dir=sys_get_temp_dir().'/fn-prune-'.bin2hex(random_bytes(4));mkdir($dir);$now=time();
foreach(['cmr-scheduled-a.sql.gz.fncb'=>40,'cmr-scheduled-b.sql.gz.fncb'=>35,'cmr-before-migrations-c.sql.gz'=>33,'cmr-scheduled-d.sql.gz'=>32,'cmr-scheduled-e.sql.gz'=>1,'notes.txt'=>90] as $n=>$days){touch("$dir/$n",$now-$days*86400);}
$removed=backup_prune($dir,30,$now);$left=array_map('basename',glob("$dir/*"));sort($left);
check('prune removes old scheduled and migration backups, keeps newest 3 and other files',$removed===2&&$left===['cmr-before-migrations-c.sql.gz','cmr-scheduled-d.sql.gz','cmr-scheduled-e.sql.gz','notes.txt']);
array_map('unlink',glob("$dir/*"));rmdir($dir);
// M5
$rep=$read('app/core/reports.php');
check('lead time: average, median and share within 24 h from printed_at to loaded_at',str_contains($rep,'function report_lead_time(array $f): array')&&str_contains($rep,'TIMESTAMPDIFF(MINUTE,printed_at,loaded_at)')&&str_contains($read('app/views/reports.php'),'report_duration_label($lead[\'median\'])'));
// navigation
$det=$read('app/views/detail.php');
check('detail: Scan pallets for printed, not loaded shipments',str_contains($det,"app_url('loading-scan',['sh'=>\$sh])")&&str_contains($det,"\$palletRows&&can('loading.confirm')"));
check('detail: Revert loading asks a reason and needs loading.confirm',str_contains($det,"elseif((\$_POST['action']??'')==='revert'){require_perm('loading.confirm');revert_loaded(")&&str_contains($det,'id="detail-revert-dialog"')&&str_contains($det,'name="reason" required minlength="3"'));
check('print page offers the next step (scan pallets)',str_contains($read('app/views/print-docs.php'),"t('print_docs_next_scan')"));
check('search opens the shipment of an exact pallet code',str_contains($read('app/views/search.php'),"SELECT sh FROM pallets WHERE code=? LIMIT 1"));
foreach(['en','pt','nl'] as $l){$L=require "$root/lang/$l.php";$miss=array_filter(['loading_revert','loading_revert_details','print_docs_next_scan','dashboard_overdue_title_n','stale_pending_days_label','admin_system_health','health_summary_success','health_summary_warn','health_summary_error','report_lead_time_title','duration_days_hours','duration_hours_minutes','duration_minutes','health_just_now'],fn($k)=>empty($L[$k]));check("$l has the operations texts",!$miss);}
// C1/C2
$ci=$read('.github/workflows/ci.yml');
check('CI installs PHPStan and requires it',str_contains($ci,'FN_REQUIRE_TOOLS: phpstan')&&str_contains($read('bin/run-tests.php'),"getenv('FN_REQUIRE_TOOLS')")&&str_contains($read('composer.json'),'"phpstan/phpstan": "2.3.7"'));
$list=array_values(array_filter(array_map('trim',file("$root/tests/browser-tests.txt")),fn($l)=>$l!==''&&$l[0]!=='#'));
check('every listed browser test exists and CI runs the list',$list!==[]&&!array_filter($list,fn($t)=>!is_file("$root/tests/$t"))&&str_contains($ci,'done < tests/browser-tests.txt'));
check('browser tests take CHROMIUM_PATH instead of a fixed /usr/bin/chromium',!array_filter($list,fn($t)=>str_contains($read("tests/$t"),"executable_path='/usr/bin/chromium'")));
exit($fail?1:0);
