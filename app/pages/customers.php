<?php

declare(strict_types=1);

// ARC-02: request setup shared by the POST action (app/actions/customers.php) and the page (app/views/customers.php)
$u = require_perm('customers.view');
$canEdit = can('customers.edit');
$returnQ = substr(trim(to_str($_GET['q'] ?? $_POST['return_q'] ?? '')), 0, 100);
$returnActive = to_str($_GET['active'] ?? $_POST['return_active'] ?? '1');
if (!in_array($returnActive, ['','0','1'], true)) {
    $returnActive = '';
}$returnPage = max(1, min(100000, to_int($_GET['page'] ?? $_POST['return_page'] ?? 1)));
$returnUrl = static function (int $id = 0, string $result = '') use ($returnQ, $returnActive, $returnPage) {
    $params = ['q' => $returnQ,'active' => $returnActive,'page' => $returnPage];
    if ($result !== '' && $id > 0) {
        $params['verify_result'] = $result;
        $params['verify_id'] = $id;
    }$url = app_url('customers', $params);
    return $url.($id ? '#customer-'.$id : '');
};
$returnHidden = '<input type="hidden" name="return_q" value="'.h($returnQ).'"><input type="hidden" name="return_active" value="'.h($returnActive).'"><input type="hidden" name="return_page" value="'.$returnPage.'">';
$canExport = can('customers.export');
$verifyResult = to_str($_GET['verify_result'] ?? '');
$verifyId = to_int($_GET['verify_id'] ?? 0);
$verifyResultLabels = ['verified' => '✓ '.t('customer_verified'),'no_result' => '⚠ '.t('customer_verify_no_result'),'unavailable' => '⚠ '.t('customer_verify_unavailable'),'paused' => '⚠ '.t('customer_verify_paused'),'review_applied' => '✓ '.t('customer_data_saved'),'kept' => '✓ '.t('customer_data_saved')];
if (!isset($verifyResultLabels[$verifyResult])) {
    $verifyResult = '';
    $verifyId = 0;
}


if (isset($_GET['export'])) {
    require_perm('customers.export');
    header('Content-Type:text/csv; charset=utf-8');
    header('Content-Disposition:attachment; filename="customers-export.csv"');
    $o = output_stream();
    fputcsv($o, ['ID','Company Name','Street','Postcode - City','Country','ISO','VAT','Status','Verified At','Verified Source']);
    $cols = 'id,company,street,postcode_city,country,country_iso,active';
    if (db_column_exists('customers', 'vat_number')) {
        $cols .= ',vat_number';
    }
    if (db_column_exists('customers', 'verified_at')) {
        $cols .= ',verified_at';
    }
    if (db_column_exists('customers', 'verified_source')) {
        $cols .= ',verified_source';
    }
    foreach (pdo_query(db(), 'SELECT '.$cols.' FROM customers ORDER BY company') as $r) {
        $r = to_arr($r);
        $values = [$r['id'],$r['company'],$r['street'],$r['postcode_city'],$r['country'],$r['country_iso'],$r['vat_number'] ?? '',(to_int($r['active']) === 1 ? 'active' : 'inactive'),$r['verified_at'] ?? '',$r['verified_source'] ?? ''];
        fputcsv($o, array_map('csv_safe_cell', $values));
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    unset($_SESSION['customer_verification_review']);
}
$verificationReview = $_SESSION['customer_verification_review'] ?? null;
