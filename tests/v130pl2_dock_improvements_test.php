<?php
declare(strict_types=1);
// v1.3.0-pl2: references (+1 copy, labels), shipments date wrap, single Create CMR + print page, Check customers,
// merge buttons, online-verification status pill.
$root=dirname(__DIR__);$fail=0;
function check(string $name,bool $ok):void{global $fail;echo ($ok?'PASS':'FAIL')." $name\n";if(!$ok)$fail++;}
$read=fn(string $p)=>(string)file_get_contents("$root/$p");
$form=$read('public/assets/shipment-form.js');$new=$read('app/views/new.php');
// 1. references
$node=trim((string)shell_exec('command -v node'));
if($node!==''&&preg_match('/function nextReference\(v\)\{.*?return m\[1\]\+next;\}/s',$form,$fn)){
  $js=$fn[0]."\nconst c=[['2611NNR3790011','2611NNR3790012'],['2611NNR3790099','2611NNR3790100'],['AE-132045','AE-132046'],['X9','X10'],['0099','0100'],['ABC','ABC'],['','']];console.log(JSON.stringify(c.map(([a,b])=>nextReference(a)===b)));";
  $out=trim((string)shell_exec(escapeshellarg($node).' -e '.escapeshellarg($js).' 2>&1'));
  check('next reference = previous +1 on trailing digits, zeros kept (7 cases) '.$out,$out==='[true,true,true,true,true,true,true]');
} elseif($node==='') {
  echo "SKIP +1 cases need Node (not installed here)\n";check('nextReference() present',preg_match('/function nextReference\(v\)\{.*?return m\[1\]\+next;\}/s',$form)===1);
} else check('nextReference() present',false);
check('new reference row is prefilled from the previous one',str_contains($form,'refInput.value=prev?nextReference(prev.value):\'\';'));
check('no number beside the reference; labels "Reference" then "Reference 02"',!str_contains($new,'class="ref-number"')&&str_contains($new,"t('reference_n',['n'=>str_pad((string)\$i,2,'0',STR_PAD_LEFT)])")&&str_contains($form,"String(n).padStart(2,'0')"));
// 2. shipments date
check('"Loaded at" wraps on its own line',str_contains($read('app/views/shipments.php'),'class="muted date-cell loaded-cell"')&&str_contains($read('public/assets/app.css'),'.shipments-table td.shipment-date .date-cell.loaded-cell{white-space:normal}'));
// 3. one button + print page
check('New CMR has one print button (Create CMR)',substr_count($new,'name="submit_action"')===2&&str_contains($new,"t('create_cmr')")&&!str_contains($new,'t("generate_labels")'));
check('after saving, the print page opens with auto print',str_contains($new,"redirect(app_url('print-docs',['sh'=>\$sh,'only'=>\$only,'first'=>1,'auto'=>1]))"));
$idx=$read('public/index.php');
check('print page route needs shipments.print; old pages redirect to it',str_contains($idx,"'print-docs'=>'shipments.print'")&&str_contains($idx,"if(in_array(\$p,['print-cmr','print-labels','both'],true)){require_perm('shipments.print');redirect(app_url('print-docs'"));
check('print-event answers JSON for the print page (history kept)',str_contains($idx,"if((string)(\$_POST['ajax']??'')==='1'){header('Content-Type: application/json; charset=utf-8');echo json_encode(['ok'=>true]);exit;}"));
$pj=$read('public/assets/print-docs.js');
check('PDF printed from a frame, not a new tab',str_contains($pj,'frame.contentWindow.print()')&&!str_contains($pj,'window.open'));
check('reprint no longer opens a new tab',!str_contains($read('public/assets/shipments.js'),'window.open'));
check('CMR first, then labels; each can be printed alone',str_contains($read('app/views/print-docs.php'),"if(\$only!=='labels')\$docs[]=['kind'=>'cmr'")&&str_contains($read('app/views/print-docs.php'),"if(\$only!=='cmr')\$docs[]=['kind'=>'labels'"));
// 5. Check customers
$names=['en'=>'Check customers','pt'=>'Checar clientes','nl'=>'Klanten controleren'];
foreach($names as $l=>$n){$L=require "$root/lang/$l.php";check("$l: review is called \"$n\"",($L['customer_review_title']??'')===$n);}
// 4. merge buttons
$rev=$read('app/views/customers-review.php');
check('duplicates: two clear "merge, keep #id" buttons (no hidden selects)',str_contains($rev,"t('customer_merge_keep'")&&!str_contains($rev,'<label class="sr-only"><?=h(t(\'customer_merge_source\'))?><select')&&str_contains($rev,'is_admin_role_user($u)'));
// 6. status pill
$set=$read('app/views/settings.php');
check('online verification shows a coloured status (available / paused / unavailable)',str_contains($set,'verification-status-<?=h($vsState)?>')&&str_contains($set,"t('status_available')")&&str_contains($read('public/assets/app.css'),'.verification-status-ok .status-dot{background:#16A34A'));
foreach(['en','pt','nl'] as $l){$L=require "$root/lang/$l.php";$miss=array_filter(['reference_n','create_cmr','save_and_print','print_docs_title','print_docs_loading','print_docs_done','print_docs_error','print_docs_open_pdf','verification_online_label','status_available','status_unavailable','status_paused','customer_merge_keep','customer_merge_keep_hint'],fn($k)=>empty($L[$k]));check("$l has all pl2 texts",!$miss);}
exit($fail===0?0:1);
