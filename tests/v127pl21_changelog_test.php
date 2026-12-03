<?php
declare(strict_types=1);
// v1.2.7-pl21: What's new is grouped by version (patch levels inside) and lists only what everyday users notice.
$root=dirname(__DIR__);$fail=0;
function check(string $name,bool $ok):void{global $fail;echo ($ok?'PASS':'FAIL')." $name\n";if(!$ok)$fail++;}
$data=require "$root/app/data/changelog.php";
$versions=array_column($data,'version');
check('one entry per version, no separate patch levels',!array_filter($versions,fn($v)=>str_contains($v,'-pl')||str_contains($v,'-alpha'))&&count($versions)===count(array_unique($versions)));
check('newest first: 2.2.3, 2.2.2, 2.2.1, 2.2.0, 2.1.3, 2.1.2, 2.1.1, 2.1.0, 2.0.0, 1.9.0, 1.8.0, 1.7.3',($versions[0]??'')==='2.2.3'&&($versions[1]??'')==='2.2.2'&&($versions[2]??'')==='2.2.1'&&($versions[3]??'')==='2.2.0'&&($versions[4]??'')==='2.1.3'&&($versions[5]??'')==='2.1.2'&&($versions[6]??'')==='2.1.1'&&($versions[7]??'')==='2.1.0'&&($versions[8]??'')==='2.0.0'&&($versions[9]??'')==='1.9.0'&&($versions[10]??'')==='1.8.0'&&($versions[11]??'')==='1.7.3');
$allItems=array_merge(...array_column($data,'items'));
check('every item has type new/improved/fixed and EN/PT/NL text',!array_filter($allItems,fn($i)=>!in_array($i['type']??'',['new','improved','fixed'],true)||trim($i['en']??'')===''||trim($i['pt']??'')===''||trim($i['nl']??'')===''));
$adminWords='/\b(admin|admins|administrador|beheerder|updater|update package|atualizaç|database|banco de dados|permission|permiss|protected|protegid|review queue|fila de revis|merge|junção|CSV import|history record|OSM failure|Nominatim|migration|migraç|Page setup|Ajustes de página)\b/iu';
$userFacingItems=array_filter($allItems,fn($i)=>($i['audience']??'user')==='user');
$admin=array_filter($userFacingItems,fn($i)=>preg_match($adminWords,$i['en'].' '.$i['pt']));
check('no admin-only or technical items outside audience=admin'.($admin?': '.implode(' | ',array_map(fn($i)=>$i['en'],$admin)):''),!$admin);
check('1.2.7 mentions the shipment-page confirmation fix',(bool)array_filter($data[18]['items'],fn($i)=>str_contains($i['en'],'Mark loaded')));
check('1.6.0 licence-page redesign is admin-only',($data[14]['version']??'')==='1.6.0'&&!array_filter($data[14]['items'],fn($i)=>($i['audience']??'user')==='user'));
// render the page with a simulated updater history
$GLOBALS['__role']='';
function require_login():array{return ['id'=>1,'role'=>$GLOBALS['__role']];}
function current_lang():string{return 'pt';}
function t(string $k,array $v=[]):string{return $k;}
function h(string $s):string{return htmlspecialchars($s,ENT_QUOTES);}
function page_header(string $t):void{} function page_footer():void{}
$log=sys_get_temp_dir().'/fnctrl-pl21-updates-'.bin2hex(random_bytes(3)).'.json';
file_put_contents($log,json_encode([['status'=>'applied','to'=>'1.2.7-pl13','at'=>'2026-11-19 12:10:00'],['status'=>'applied','to'=>'1.2.7-pl20','at'=>'2026-11-19 17:35:00'],['status'=>'failed','to'=>'1.2.7-pl21','at'=>'2026-11-20 08:00:00'],['status'=>'applied','to'=>'1.2.6-pl6','at'=>'2026-11-17 10:00:00'],['status'=>'applied','to'=>'1.2.6','at'=>'2026-11-10 10:00:00']]));
function update_history_file():string{return $GLOBALS['log'];}
ob_start();require "$root/app/views/changelog.php";$html=(string)ob_get_clean();@unlink($log);
preg_match_all('#<section class="card changelog-version">(.*?)</section>#s',$html,$m);$cards=[];foreach($m[1] as $c){preg_match('#<h2>(.*?)</h2>#',$c,$hh);$cards[$hh[1]??'']=$c;}
$fullyAdminVersions=count(array_filter($data,fn($v)=>!array_filter($v['items'],fn($i)=>($i['audience']??'user')==='user')));
check('non-admin: page renders one card per version except fully-admin versions',count($cards)===count($data)-$fullyAdminVersions);
check('non-admin: 1.6.0 (fully admin) has no card',!isset($cards['1.6.0']));
check('non-admin: 1.5.0 card shows only the user-facing item',isset($cards['1.5.0'])&&!str_contains($cards['1.5.0'],'verificação online')&&str_contains($cards['1.5.0'],'modo somente leitura'));
// v1.4.0-pl1: follow the real VERSION; a version with no user-visible change has no card and therefore no pill
$installedFamily=preg_replace('/-.*$/','',trim((string)file_get_contents("$root/VERSION")));
check('installed pill only on the installed version (VERSION family '.$installedFamily.')',isset($cards[$installedFamily])?(str_contains($cards[$installedFamily],'<span class="pill success">installed</span>')&&substr_count($html,'pill success')===1):substr_count($html,'pill success')===0);
check('date = latest APPLIED patch level of the version (1.2.7 -> 19-11-2026, failed 20-11 ignored)',str_contains($cards['1.2.7']??'','<time>19-11-2026</time>'));
check('1.2.6 date from its latest patch level (pl6 -> 17-11-2026)',str_contains($cards['1.2.6']??'','<time>17-11-2026</time>'));
check('version without updater record shows "date not recorded"',str_contains($cards['1.2.5']??'','<time>date_not_recorded</time>'));
check('texts shown in the user language (pt)',str_contains($html,'As confirmações de Marcar como carregado'));
// admin re-render: every version, including fully-admin ones, gets a card, and admin-only items are visible
$GLOBALS['__role']='admin';
$log2=sys_get_temp_dir().'/fnctrl-pl21-updates-'.bin2hex(random_bytes(3)).'.json';
file_put_contents($log2,json_encode([]));
$GLOBALS['log']=$log2;
ob_start();require "$root/app/views/changelog.php";$htmlAdmin=(string)ob_get_clean();@unlink($log2);
preg_match_all('#<section class="card changelog-version">(.*?)</section>#s',$htmlAdmin,$m2);$cardsAdmin=[];foreach($m2[1] as $c){preg_match('#<h2>(.*?)</h2>#',$c,$hh);$cardsAdmin[$hh[1]??'']=$c;}
check('admin: page renders a card for every version, including fully-admin 1.6.0',count($cardsAdmin)===count($data)&&isset($cardsAdmin['1.6.0']));
check('admin: 1.5.0 card shows both the user item and the admin-only item',isset($cardsAdmin['1.5.0'])&&str_contains($cardsAdmin['1.5.0'],'modo somente leitura')&&str_contains($cardsAdmin['1.5.0'],'verificação online'));
exit($fail?1:0);
