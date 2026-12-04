<?php
declare(strict_types=1);
// v1.3.0-pl7: Start only in Loading; shipment action row (cancel on the right); Check customers only inside Customers and admins only; users actions aligned.
$root=dirname(__DIR__);$fail=0;
function check(string $name,bool $ok):void{global $fail;echo ($ok?'PASS':'FAIL')." $name\n";if(!$ok)$fail++;}
$read=fn(string $p)=>(string)file_get_contents("$root/$p");
$detail=$read('app/views/detail.php');$render=$read('app/core/render.php');$customers=$read('app/views/customers.php');
$review=$read('app/views/customers-review.php');$history=$read('app/views/history.php');$index=$read('public/index.php');$css=$read('public/assets/app.css');
// 2.3.0: the shipment page now links to the pallet scan, only for users with loading.confirm
check('shipment page: scan link only with loading.confirm',str_contains($detail,"can('loading.confirm')):?><a class=\"btn primary\" href=\"<?=h(app_url('loading-scan'"));
check('loading list still has Start',str_contains($read('app/views/loading.php'),'loading-scan'));
$row=strpos($detail,'detail-actions-row');$btn=strpos($detail,'detail-action-buttons');$cancel=strpos($detail,'detail-cancel-form');
check('shipment page: print buttons then cancel form in one row',$row!==false&&$btn!==false&&$cancel!==false&&$row<$btn&&$btn<$cancel);
check('shipment page: print CMR and labels inside the button group',($p=strpos($detail,"'only'=>'cmr'"))!==false&&$p>$btn&&$p<$cancel);
check('css: row pushes cancel to the right and stacks on phones',str_contains($css,'.detail-actions-row{display:flex;flex-wrap:wrap;align-items:flex-end;justify-content:space-between')&&str_contains($css,'@media(max-width:700px){.detail-actions-row{flex-direction:column'));
check('menu: no Check customers entry (sidebar or More)',!str_contains($render,'customers-review'));
check('customers: review button only for admins',str_contains($customers,"if((\$u['role']??'')==='admin'&&is_admin_role_user(\$u))"));
check('customers: open review counter only for admins',substr_count($customers,"(\$u['role']??'')==='admin'")>=2);
check('review page: 403 for non-admins',str_contains($review,"if(!is_admin_role_user(\$u)||(\$u['role']??'')!=='admin'){http_response_code(403);"));
check('history: undo customer change only for admins',str_contains($history,"\$canReviewCustomers=function_exists('can')&&is_admin_role_user()&&function_exists('current_user')&&((current_user()['role']??'')==='admin')"));
check('bulk verify endpoint: admins only',(bool)preg_match("~p==='customers-verify-batch'.{0,200}current_user\(\)\['role'\]\?\?''\)!=='admin'\)\)\{http_response_code\(403\)~s",$index));
check('users: fixed action columns so Edit lines up',str_contains($css,'main table.grid.users-table tbody td .user-row-actions-inner{grid-template-columns:88px 88px!important;justify-content:end}'));
$i=strpos($css,'/* 1.3.0-pl7');check('pl7 CSS block comes after pl5',$i!==false&&$i>(int)strpos($css,'/* 1.3.0-pl5'));
exit($fail?1:0);
