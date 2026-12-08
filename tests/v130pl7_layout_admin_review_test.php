<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.3.0-pl7: Start only in Loading; shipment action row (cancel on the right); Check customers only inside Customers and admins only; users actions aligned.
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
$detail = $read('app/views/detail.php');
$render = $read('app/core/render.php');
$customers = $read('app/views/customers.php');
$review = $read('app/views/customers-review.php');
$history = $read('app/views/history.php');
$index = $read('public/index.php');
$css = $read('public/assets/app.css');
// 2.3.0: the shipment page now links to the pallet scan, only for users with loading.confirm
check('shipment page: scan link only with loading.confirm', src_has($detail, "can('loading.confirm')):?><a class=\"btn primary\" href=\"<?=h(app_url('loading-scan'"));
check('loading list still has Start', src_has($read('app/views/loading.php'), 'loading-scan'));
$row = src_pos($detail, 'detail-actions-row');
$btn = src_pos($detail, 'detail-action-buttons');
$cancel = src_pos($detail, 'detail-cancel-form');
check('shipment page: print buttons then cancel form in one row', $row !== false && $btn !== false && $cancel !== false && $row < $btn && $btn < $cancel);
check('shipment page: print CMR and labels inside the button group', ($p = src_pos($detail, "'only'=>'cmr'")) !== false && $p > $btn && $p < $cancel);
check('css: row pushes cancel to the right and stacks on phones', src_has($css, '.detail-actions-row{display:flex;flex-wrap:wrap;align-items:flex-end;justify-content:space-between') && src_has($css, '@media(max-width:700px){.detail-actions-row{flex-direction:column'));
check('menu: no Check customers entry (sidebar or More)', !str_contains($render, 'customers-review'));
check('customers: review button only for admins', src_has($customers, "if((\$u['role']??'')==='admin'&&is_admin_role_user(\$u))"));
check('customers: open review counter only for admins', src_count($customers, "(\$u['role']??'')==='admin'") >= 2);
check('review page: 403 for non-admins', src_has($review, "if(!is_admin_role_user(\$u)||(\$u['role']??'')!=='admin'){http_response_code(403);"));
check('history: undo customer change only for admins', src_has($history, "\$canReviewCustomers=function_exists('can')&&is_admin_role_user()&&function_exists('current_user')&&((current_user()['role']??'')==='admin')"));
// TST-01: checked by request in tests/front_controller_behaviour_test.php (bulk verify refused for non-admins)
check('users: fixed action columns so Edit lines up (2.6.0: 76 px each, fits the actions column)', src_has($css, 'main table.grid.users-table tbody td .user-row-actions-inner{grid-template-columns:76px 76px!important;justify-content:end}'));
$i = src_pos($css, '/* 1.3.0-pl7');
check('pl7 CSS block comes after pl5', $i !== false && $i > (int)src_pos($css, '/* 1.3.0-pl5'));
exit($fail ? 1 : 0);
