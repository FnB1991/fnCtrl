<?php
declare(strict_types=1);
// v1.2.7-pl21: What's new is grouped by version (patch levels inside) and lists only what everyday users notice.
$root=dirname(__DIR__);$fail=0;
function check(string $name,bool $ok):void{global $fail;echo ($ok?'PASS':'FAIL')." $name\n";if(!$ok)$fail++;}
$data=require "$root/app/data/changelog.php";
$versions=array_column($data,'version');
check('one entry per version, no separate patch levels',!array_filter($versions,fn($v)=>str_contains($v,'-pl')||str_contains($v,'-alpha'))&&count($versions)===count(array_unique($versions)));
$released=array_values(array_filter($versions,fn($v)=>$v!=='Unreleased')); // the Unreleased section (no version number) is listed first, outside this order
check('newest first: 1.3.0, 1.2.7, 1.2.6',($released[0]??'')==='1.3.0'&&($released[1]??'')==='1.2.7'&&($released[2]??'')==='1.2.6');
$allItems=array_merge(...array_column($data,'items'));
check('every item has type new/improved/fixed and EN/PT/NL text',!array_filter($allItems,fn($i)=>!in_array($i['type']??'',['new','improved','fixed'],true)||trim($i['en']??'')===''||trim($i['pt']??'')===''||trim($i['nl']??'')===''));
$adminWords='/\b(admin|admins|administrador|beheerder|updater|update package|atualizaç|database|banco de dados|permission|permiss|protected|protegid|review queue|fila de revis|merge|junção|CSV import|history record|OSM failure|Nominatim|migration|migraç|Page setup|Ajustes de página)\b/iu';
$admin=array_filter($allItems,fn($i)=>preg_match($adminWords,$i['en'].' '.$i['pt']));
check('no admin-only or technical items'.($admin?': '.implode(' | ',array_map(fn($i)=>$i['en'],$admin)):''),!$admin);
check('1.2.7 mentions the shipment-page confirmation fix',(bool)array_filter(($data[array_search('1.2.7',$versions,true)]??['items'=>[]])['items'],fn($i)=>str_contains($i['en'],'Mark loaded')));
// render the page with a simulated updater history
function require_login():array{return ['id'=>1];}
function current_lang():string{return 'pt';}
function t(string $k,array $v=[]):string{return $k;}
function h(string $s):string{return htmlspecialchars($s,ENT_QUOTES);}
function page_header(string $t):void{} function page_footer():void{}
$log=sys_get_temp_dir().'/fnctrl-pl21-updates-'.bin2hex(random_bytes(3)).'.json';
file_put_contents($log,json_encode([['status'=>'applied','to'=>'1.2.7-pl13','at'=>'2026-11-19 12:10:00'],['status'=>'applied','to'=>'1.2.7-pl20','at'=>'2026-11-19 17:35:00'],['status'=>'failed','to'=>'1.2.7-pl21','at'=>'2026-11-20 08:00:00'],['status'=>'applied','to'=>'1.2.6-pl6','at'=>'2026-11-17 10:00:00'],['status'=>'applied','to'=>'1.2.6','at'=>'2026-11-10 10:00:00']]));
function update_history_file():string{return $GLOBALS['log'];}
ob_start();require "$root/app/views/changelog.php";$html=(string)ob_get_clean();@unlink($log);
preg_match_all('#<section class="card changelog-version">(.*?)</section>#s',$html,$m);$cards=[];foreach($m[1] as $c){preg_match('#<h2>(.*?)</h2>#',$c,$hh);$cards[$hh[1]??'']=$c;}
check('page renders one card per version',count($cards)===count($data));
// v1.4.0-pl1: follow the real VERSION; a version with no user-visible change has no card and therefore no pill
$installedFamily=preg_replace('/-.*$/','',trim((string)file_get_contents("$root/VERSION")));
check('installed pill only on the installed version (VERSION family '.$installedFamily.')',isset($cards[$installedFamily])?(str_contains($cards[$installedFamily],'<span class="pill success">installed</span>')&&substr_count($html,'pill success')===1):substr_count($html,'pill success')===0);
check('date = latest APPLIED patch level of the version (1.2.7 -> 19-11-2026, failed 20-11 ignored)',str_contains($cards['1.2.7']??'','<time>19-11-2026</time>'));
check('1.2.6 date from its latest patch level (pl6 -> 17-11-2026)',str_contains($cards['1.2.6']??'','<time>17-11-2026</time>'));
check('version without updater record shows "date not recorded"',str_contains($cards['1.2.5']??'','<time>date_not_recorded</time>'));
check('texts shown in the user language (pt)',str_contains($html,'As confirmações de Marcar como carregado'));
exit($fail?1:0);
