<?php

declare(strict_types=1);

// ARC-02: request setup shared by the POST action (app/actions/carriers.php) and the page (app/views/carriers.php)
$u = require_perm('carriers.view');
$canEdit = can('carriers.edit');
$canExport = can('carriers.export');
$returnQ = substr(trim(to_str($_GET['q'] ?? $_POST['return_q'] ?? '')), 0, 100);
$returnActive = to_str($_GET['active'] ?? $_POST['return_active'] ?? '');
if (!in_array($returnActive, ['','0','1'], true)) {
    $returnActive = '';
}$returnPage = max(1, min(100000, to_int($_GET['page'] ?? $_POST['return_page'] ?? 1)));
$returnUrl = static function (int $id = 0) use ($returnQ, $returnActive, $returnPage) {
    $url = app_url('carriers', ['q' => $returnQ,'active' => $returnActive,'page' => $returnPage]);
    return $url.($id ? '#carrier-'.$id : '');
};
$returnHidden = '<input type="hidden" name="return_q" value="'.h($returnQ).'"><input type="hidden" name="return_active" value="'.h($returnActive).'"><input type="hidden" name="return_page" value="'.$returnPage.'">';
if (isset($_GET['export'])) {
    require_perm('carriers.export');
    header('Content-Type:text/csv; charset=utf-8');
    header('Content-Disposition:attachment; filename="carriers-export.csv"');
    $o = output_stream();
    $expAddr = (function_exists('db_column_exists') && db_column_exists('carriers', 'street'));
    fputcsv($o, $expAddr ? ['name','street','postcode_city','country','contact','phone','email','notes'] : ['name','contact','phone','email','notes']);
    foreach (pdo_query(db(), $expAddr ? 'SELECT name,street,postcode_city,country,contact,phone,email,notes FROM carriers ORDER BY name' : 'SELECT name,contact,phone,email,notes FROM carriers ORDER BY name') as $r) {
        fputcsv($o, array_map('csv_safe_cell', to_arr($r)));
    }exit;
}
