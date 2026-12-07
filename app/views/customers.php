<?php
declare(strict_types=1);
$u = require_perm('customers.view');
$canEdit = can('customers.edit');
$returnQ = substr(trim((string)($_GET['q'] ?? $_POST['return_q'] ?? '')), 0, 100);
$returnActive = (string)($_GET['active'] ?? $_POST['return_active'] ?? '1');
if (!in_array($returnActive, ['','0','1'], true)) {
    $returnActive = '';
}$returnPage = max(1, min(100000, (int)($_GET['page'] ?? $_POST['return_page'] ?? 1)));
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
$verifyResult = (string)($_GET['verify_result'] ?? '');
$verifyId = (int)($_GET['verify_id'] ?? 0);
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
        $values = [$r['id'],$r['company'],$r['street'],$r['postcode_city'],$r['country'],$r['country_iso'],$r['vat_number'] ?? '',((int)$r['active'] === 1 ? 'active' : 'inactive'),$r['verified_at'] ?? '',$r['verified_source'] ?? ''];
        fputcsv($o, array_map('csv_safe_cell', $values));
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    unset($_SESSION['customer_verification_review']);
}
$verificationReview = $_SESSION['customer_verification_review'] ?? null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_perm('customers.edit');
    csrf_check();
    try {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'import_cancel') {
            unset($_SESSION['customer_import_preview']);
            redirect($returnUrl());
        }
        // 2.5.0: standardize saved customers (preview first, then apply what was previewed)
        if ($action === 'standardize_preview') {
            $_SESSION['customer_standardize_preview'] = ['rows' => customer_standardize_preview(),'created' => time()];
            redirect(app_url('customers').'#customer-standardize');
        }
        if ($action === 'standardize_cancel') {
            unset($_SESSION['customer_standardize_preview']);
            redirect(app_url('customers'));
        }
        if ($action === 'standardize_apply') {
            $sp = $_SESSION['customer_standardize_preview'] ?? null;
            unset($_SESSION['customer_standardize_preview']);
            if (!is_array($sp) || time() - (int)($sp['created'] ?? 0) > 1800) {
                throw new RuntimeException(t('cm_bulk_expired'));
            }
            $n = customer_standardize_apply(array_values(array_filter(is_array($sp['rows'] ?? null) ? $sp['rows'] : [], 'is_array')));
            flash('ok', t('cm_bulk_done', ['n' => (string)$n]));
            redirect(app_url('customers'));
        }
        if ($action === 'review_cancel') {
            unset($_SESSION['customer_verification_review']);
            $verificationReview = null;
            redirect($returnUrl((int)($_POST['id'] ?? 0)));
        }
        if ($action === 'save' || $action === 'verify') {
            $id = (int)($_POST['id'] ?? 0);
            $company = normalize_address_commas(clean_spaces((string)($_POST['company'] ?? '')));
            $street = normalize_address_commas(clean_spaces((string)($_POST['street'] ?? '')));
            $postcodeCity = normalize_address_commas(clean_spaces((string)($_POST['postcode_city'] ?? '')));
            $country = clean_spaces((string)($_POST['country'] ?? ''));
            $iso = strtoupper(clean_spaces((string)($_POST['country_iso'] ?? '')));
            if ($iso === '' && $country !== '') {
                $iso = country_iso($country);
            }$vat = strtoupper(preg_text('/\s+/', '', trim((string)($_POST['vat_number'] ?? ''))));
            if ($company === '') {
                throw new RuntimeException(t('err_company_required'));
            }if ($iso !== '' && !preg_match('/^[A-Z]{2}$/', $iso)) {
                throw new RuntimeException(t('err_iso'));
            }
            $active = ($_POST['active'] ?? '1') === '0' ? 0 : 1;
            $data = compact('company', 'street', 'postcodeCity', 'country', 'iso', 'vat', 'active');
            $inputBefore = ['company' => $company,'street' => $street,'postcode_city' => $postcodeCity,'country' => $country,'country_iso' => $iso,'vat_number' => $vat,'active' => $active];
            $quality = customer_quality_apply(['company' => $company,'street' => $street,'postcode_city' => $postcodeCity,'country' => $country,'country_iso' => $iso,'vat_number' => $vat,'active' => $active], $id);
            $qd = $quality['data'];
            $company = (string)$qd['company'];
            $street = (string)$qd['street'];
            $postcodeCity = (string)$qd['postcode_city'];
            $country = (string)$qd['country'];
            $iso = (string)$qd['country_iso'];
            $vat = (string)($qd['vat_number'] ?? $vat);
            $active = (int)($qd['active'] ?? $active);
            $data = compact('company', 'street', 'postcodeCity', 'country', 'iso', 'vat', 'active');
            foreach ($quality['warnings'] as $warning) {
                if ($id > 0) {
                    customer_review_enqueue($id, $warning, $quality['data'], []);
                }
            }
            if ($id === 0 && setting('customer_auto_reuse', '1') === '1') {
                $matched = find_matching_customer(['company' => $company,'street' => $street,'postcode_city' => $postcodeCity,'country' => $country,'country_iso' => $iso]);
                if ($matched !== null) {
                    $id = $matched;
                    flash('ok', t('customer_existing_reused', ['id' => $matched]));
                }
            }

            if (isset($_POST['verify_choice']) && isset($_SESSION['customer_verification_review'])) {
                $pending = $_SESSION['customer_verification_review'];
                $data = $pending['data'];
                $verification = $pending['verification'];
                if ($_POST['verify_choice'] === 'suggestion') {
                    $verifyPostResult = 'review_applied';
                    $sg = $verification['suggestion'];
                    $data['company'] = $sg['company'];
                    $data['street'] = $sg['street'];
                    $data['postcodeCity'] = $sg['postcode_city'];
                    $data['iso'] = $sg['country_iso'];
                    $data['country'] = $sg['country'] ?? $data['country'];
                    $source = implode('+', $verification['sources']);
                    $verifiedAt = $verification['verified_at'];
                } else {
                    $verifyPostResult = 'kept';
                    $source = 'manual';
                    $verifiedAt = null;
                }
                unset($_SESSION['customer_verification_review']);
                $verificationReview = null;
            } else {
                $countryMismatchSuggestion = null;
                $verification = customer_verify_online(['company' => $company,'street' => $street,'postcode_city' => $postcodeCity,'country' => $country,'country_iso' => $iso,'vat_number' => $vat]);
                if (!empty($verification['available']) && isset($verification['suggestion']['country_iso']) && strtoupper((string)$verification['suggestion']['country_iso']) !== '' && strtoupper((string)$verification['suggestion']['country_iso']) !== $iso) {
                    $countryMismatchSuggestion = $verification['suggestion'];
                }
                if (!empty($verification['available']) && !empty($verification['differences'])) {
                    $_SESSION['customer_verification_review'] = ['data' => $data,'id' => $id,'verification' => $verification];
                    $verificationReview = $_SESSION['customer_verification_review'];
                } else {
                    $source = !empty($verification['available']) ? implode('+', $verification['sources']) : null;
                    $verifiedAt = $verification['verified_at'] ?? null;
                }
            }
            if (!$verificationReview) {
                $cols = ['company','street','postcode_city','country','country_iso','active'];
                $vals = [$data['company'],$data['street'],$data['postcodeCity'],$data['country'],$data['iso'],$data['active']];
                if (db_column_exists('customers', 'vat_number')) {
                    $cols[] = 'vat_number';
                    $vals[] = $data['vat'];
                }
                if (db_column_exists('customers', 'identity_key')) {
                    $cols[] = 'identity_key';
                    $vals[] = customer_identity_key(['company' => $data['company'],'street' => $data['street'],'postcode_city' => $data['postcodeCity'],'country_iso' => $data['iso']]);
                }
                if (db_column_exists('customers', 'verified_at')) {
                    $cols[] = 'verified_at';
                    $vals[] = $verifiedAt ?? null;
                }
                if (db_column_exists('customers', 'verified_source')) {
                    $cols[] = 'verified_source';
                    $vals[] = $source ?? null;
                }
                if ($id) {
                    $oldQ = db()->prepare('SELECT * FROM customers WHERE id=?');
                    $oldQ->execute([$id]);
                    $before = $oldQ->fetch(PDO::FETCH_ASSOC) ?: null;
                    $sets = implode(',', array_map(fn ($c) => $c.'=?', $cols));
                    db()->prepare('UPDATE customers SET '.$sets.' WHERE id=?')->execute([...$vals,$id]);
                    $afterQ = db()->prepare('SELECT * FROM customers WHERE id=?');
                    $afterQ->execute([$id]);
                    audit_party_change('customer', $id, $before, $afterQ->fetch(PDO::FETCH_ASSOC) ?: null, 'Customer updated');
                    if (!empty($quality['changes'])) {
                        customer_record_auto_normalization($id, $inputBefore, ['company' => $data['company'],'street' => $data['street'],'postcode_city' => $data['postcodeCity'],'country' => $data['country'],'country_iso' => $data['iso'],'vat_number' => $data['vat'],'active' => $data['active']]);
                    }
                } else {
                    $marks = implode(',', array_fill(0, count($cols), '?'));
                    db()->prepare('INSERT INTO customers('.implode(',', $cols).') VALUES('.$marks.')')->execute($vals);
                    $newId = (int)db()->lastInsertId();
                    $id = $newId;
                    if (db_column_exists('customers', 'identity_key')) {
                        customer_quality_store_key($newId, ['company' => $company,'street' => $street,'postcode_city' => $postcodeCity,'country_iso' => $iso]);
                    }$afterQ = db()->prepare('SELECT * FROM customers WHERE id=?');
                    $afterQ->execute([$newId]);
                    audit_party_change('customer', $newId, null, $afterQ->fetch(PDO::FETCH_ASSOC) ?: null, 'Customer created');
                    foreach ($quality['warnings'] as $warning) {
                        customer_review_enqueue($newId, $warning, ['company' => $company,'street' => $street,'postcode_city' => $postcodeCity,'country_iso' => $iso], []);
                    }
                    customer_quality_record_review($newId, ['company' => $company,'street' => $street,'postcode_city' => $postcodeCity,'country' => $country,'country_iso' => $iso,'vat_number' => $vat,'active' => $active], 'manual');
                    foreach (customer_quality_find_suspects(['company' => $company,'street' => $street,'postcode_city' => $postcodeCity,'country_iso' => $iso], $newId) as $suspect) {
                        customer_review_enqueue($newId, 'duplicate_suspect', ['company' => $company,'street' => $street,'postcode_city' => $postcodeCity,'country_iso' => $iso], $suspect, (int)$suspect['id']);
                    }
                }
                if (!empty($countryMismatchSuggestion)) {
                    customer_review_enqueue($id, 'country_mismatch', ['company' => $company,'street' => $street,'postcode_city' => $postcodeCity,'country' => $country,'country_iso' => $iso], $countryMismatchSuggestion);
                }
                if ($action === 'save') {
                    if (customer_online_verification_enabled() && empty($verification['available'])) {
                        flash('warn', $verification['message'] ?: t('customer_verify_unavailable'));
                    } elseif (customer_online_verification_enabled() && !empty($verification['message'])) {
                        flash('warn', $verification['message']);
                    } else {
                        flash('ok', t('customer_data_saved'));
                    }
                }
            }
        } elseif ($action === 'toggle') {
            $toggleId = (int)($_POST['id'] ?? 0);
            $oldQ = db()->prepare('SELECT * FROM customers WHERE id=?');
            $oldQ->execute([$toggleId]);
            $before = $oldQ->fetch(PDO::FETCH_ASSOC) ?: null;
            $target = isset($_POST['active']) ? ((string)$_POST['active'] === '1' ? 1 : 0) : null;// the form says which state it wants, so a second click or an old tab cannot flip it back
            if ($target === null) {
                db()->prepare('UPDATE customers SET active=1-active WHERE id=?')->execute([$toggleId]);
            } else {
                db()->prepare('UPDATE customers SET active=? WHERE id=?')->execute([$target,$toggleId]);
            }$newQ = db()->prepare('SELECT * FROM customers WHERE id=?');
            $newQ->execute([$toggleId]);
            $afterToggle = $newQ->fetch(PDO::FETCH_ASSOC) ?: null;
            if (($before['active'] ?? null) !== ($afterToggle['active'] ?? null)) {
                audit_party_change('customer', $toggleId, $before, $afterToggle, 'Customer active changed');
            }if ($afterToggle) {
                flash('ok', t((int)$afterToggle['active'] === 1 ? 'customer_activated' : 'customer_deactivated', ['name' => (string)$afterToggle['company']]));
            }
        } elseif ($action === 'verify_existing') {
            $id = (int)($_POST['id'] ?? 0);
            $q = db()->prepare('SELECT * FROM customers WHERE id=?');
            $q->execute([$id]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new RuntimeException(t('no_records'));
            }
            $verification = customer_verify_online($row);
            if (!empty($verification['available']) && !empty($verification['differences'])) {
                $_SESSION['customer_verification_review'] = ['data' => ['company' => $row['company'],'street' => $row['street'],'postcodeCity' => $row['postcode_city'],'country' => $row['country'],'iso' => $row['country_iso'],'vat' => $row['vat_number'] ?? '','active' => (int)$row['active']],'id' => $id,'verification' => $verification];
                $verificationReview = $_SESSION['customer_verification_review'];
            } elseif (!empty($verification['verified'])) {
                $sets = [];
                $params = [];
                if (db_column_exists('customers', 'verified_at')) {
                    $sets[] = 'verified_at=?';
                    $params[] = $verification['verified_at'];
                }if (db_column_exists('customers', 'verified_source')) {
                    $sets[] = 'verified_source=?';
                    $params[] = implode('+', $verification['sources']);
                }
                if ($sets) {
                    $params[] = $id;
                    db()->prepare('UPDATE customers SET '.implode(',', $sets).' WHERE id=?')->execute($params);
                }
                $verifyOutcome = 'verified';
                if (!empty($verification['message'])) {
                    flash('warn', $verification['message']);
                } else {
                    flash('ok', t('customer_verified'));
                }
            } else {
                $msg = (string)($verification['message'] ?? '');
                $verifyOutcome = (function_exists('customer_nominatim_pause_remaining') && customer_nominatim_pause_remaining() > 0) ? 'paused' : (!empty($verification['available']) ? 'no_result' : 'unavailable');
                flash('warn', $msg ?: t('customer_verify_unavailable'));
            }
            if (function_exists('customer_nominatim_pause_remaining') && customer_nominatim_pause_remaining() > 0) {
                $verifyOutcome = 'paused';
            }
        } elseif ($action === 'import_preview' && isset($_FILES['csv']) && is_uploaded_file($_FILES['csv']['tmp_name'])) {
            if ((int)($_FILES['csv']['size'] ?? 0) > 5242880) {
                throw new RuntimeException(t('err_csv_read'));
            }
            $fh = fopen($_FILES['csv']['tmp_name'], 'rb');
            if (!$fh) {
                throw new RuntimeException(t('err_csv_read'));
            }
            $head = fgetcsv($fh);
            $head = array_map(static fn ($x) => strtolower(trim(preg_text('/^\xEF\xBB\xBF/', '', (string)$x))), $head ?: []);
            $hasId = in_array('id', $head, true);
            $preview = [];
            $seen = [];
            $line = 1;
            $counts = ['updated' => 0,'created' => 0,'reused' => 0,'errors' => 0];
            while (($row = fgetcsv($fh)) !== false) {
                $line++;
                if (count($row) !== count($head)) {
                    $preview[] = ['line' => $line,'errors' => ['Invalid CSV row'],'mode' => 'error'];
                    $counts['errors']++;
                    continue;
                }
                $x = array_map('csv_unescape_cell', array_combine($head, $row));
                $id = trim((string)($x['id'] ?? ''));
                $before = null;
                if ($hasId && $id !== '') {
                    if (!ctype_digit($id) || (int)$id < 1 || isset($seen[(int)$id])) {
                        $preview[] = ['line' => $line,'errors' => ['Invalid or duplicate ID'],'mode' => 'error'];
                        $counts['errors']++;
                        continue;
                    }
                    $seen[(int)$id] = true;
                    $q = db()->prepare('SELECT * FROM customers WHERE id=?');
                    $q->execute([(int)$id]);
                    $before = $q->fetch(PDO::FETCH_ASSOC);
                    if (!$before) {
                        $preview[] = ['line' => $line,'errors' => ['Customer ID '.$id.' does not exist'],'mode' => 'error'];
                        $counts['errors']++;
                        continue;
                    }
                }
                $data = [
                    'company' => normalize_address_commas(clean_spaces((string)($x['company'] ?? $x['company_name'] ?? $x['company name'] ?? ($before['company'] ?? '')))),
                    'street' => normalize_address_commas(clean_spaces((string)($x['street'] ?? ($before['street'] ?? '')))),
                    'postcode_city' => normalize_address_commas(clean_spaces((string)($x['postcode_city'] ?? $x['postcode - city'] ?? ($before['postcode_city'] ?? '')))),
                    'country' => clean_spaces((string)($x['country'] ?? ($before['country'] ?? ''))),
                    'country_iso' => strtoupper(clean_spaces((string)($x['iso'] ?? $x['country_iso'] ?? ($before['country_iso'] ?? '')))),
                    'vat_number' => strtoupper(preg_text('/\s+/', '', trim((string)($x['vat'] ?? $x['vat_number'] ?? ($before['vat_number'] ?? ''))))),
                    'active' => array_key_exists('status', $x) ? (in_array(strtolower((string)$x['status']), ['0','inactive','false','no'], true) ? 0 : 1) : (int)($before['active'] ?? 1),
                    'verified_at' => trim((string)($x['verified at'] ?? $x['verified_at'] ?? ($before['verified_at'] ?? ''))),
                    'verified_source' => trim((string)($x['verified source'] ?? $x['verified_source'] ?? ($before['verified_source'] ?? '')))
                ];
                if ($data['company'] === '') {
                    $preview[] = ['line' => $line,'errors' => ['Company is required'],'mode' => 'error'];
                    $counts['errors']++;
                    continue;
                }
                $raw = $data;
                $quality = customer_normalize($data);
                if (setting('customer_auto_normalize', '1') !== '1') {
                    $quality['data'] = $data;
                }$data = $quality['data'];
                if (!$before) {
                    $matched = find_matching_customer($data);
                    if ($matched !== null) {
                        $id = $matched;
                        $q = db()->prepare('SELECT * FROM customers WHERE id=?');
                        $q->execute([$id]);
                        $before = $q->fetch(PDO::FETCH_ASSOC);
                        $mode = 'reuse';
                        $counts['reused']++;
                    } else {
                        $mode = 'create';
                        $counts['created']++;
                    }
                } else {
                    $mode = 'update';
                }
                $present = [];
                foreach (['company','street','postcode_city','country','country_iso','vat_number','active','verified_at','verified_source'] as $field) {
                    $aliases = ['company' => ['company','company_name','company name'],'country_iso' => ['iso','country_iso'],'vat_number' => ['vat','vat_number'],'postcode_city' => ['postcode_city','postcode - city'],'verified_at' => ['verified at','verified_at'],'verified_source' => ['verified source','verified_source'],'active' => ['status']];
                    $names = $aliases[$field] ?? [$field];
                    foreach ($names as $name) {
                        if (in_array($name, $head, true)) {
                            $present[$field] = true;
                            break;
                        }
                    }
                }
                $diffs = [];
                if ($before && $mode === 'update') {
                    foreach ($present as $field => $_) {
                        if (array_key_exists($field, $before) && (string)($before[$field] ?? '') !== (string)($data[$field] ?? '')) {
                            $diffs[$field] = ['before' => $before[$field],'after' => $data[$field] ?? null];
                        }
                    }
                }if ($mode === 'update' && $diffs) {
                    $counts['updated']++;
                }
                $preview[] = ['line' => $line,'id' => $id,'before' => $before,'after' => $data,'raw' => $raw,'present' => $present,'diffs' => $diffs,'mode' => $mode,'warnings' => $quality['warnings']];
                if (count($preview) > 2000) {
                    throw new RuntimeException(t('err_csv_too_many_rows', ['max' => '2,000']));
                }
            }
            fclose($fh);
            if (!$preview) {
                throw new RuntimeException(t('err_csv_no_rows'));
            }
            $_SESSION['customer_import_preview'] = ['rows' => $preview,'counts' => $counts,'has_id' => $hasId,'created' => time()];
            flash('ok', t('csv_preview_ready'));
        } elseif ($action === 'import_commit') {
            $preview = $_SESSION['customer_import_preview'] ?? null;
            if (!is_array($preview) || time() - (int)$preview['created'] > 900) {
                throw new RuntimeException(t('err_csv_preview_expired'));
            }
            $pdo = db();
            $pdo->beginTransaction();
            try {
                $counts = ['updated' => 0,'created' => 0,'reused' => 0,'errors' => 0];
                foreach ($preview['rows'] as $item) {
                    if (!empty($item['errors'])) {
                        $counts['errors']++;
                        continue;
                    }
                    $id = (int)($item['id'] ?? 0);
                    $data = $item['after'];
                    if (($item['mode'] ?? 'update') === 'update' && empty($item['diffs'])) {
                        continue;
                    }if (($item['mode'] ?? '') === 'reuse') {
                        $counts['reused']++;
                        continue;
                    }$beforeQ = $pdo->prepare('SELECT * FROM customers WHERE id=? FOR UPDATE');
                    $beforeQ->execute([$id]);
                    $before = $beforeQ->fetch(PDO::FETCH_ASSOC) ?: null;
                    if (($item['mode'] ?? 'update') === 'update' && !$before) {
                        $counts['errors']++;
                        continue;
                    }
                    if (($item['mode'] ?? '') === 'create') {
                        $cols = ['company','street','postcode_city','country','country_iso','active'];
                        $vals = [$data['company'],$data['street'],$data['postcode_city'],$data['country'],$data['country_iso'],(int)($data['active'] ?? 1)];
                        if (db_column_exists('customers', 'vat_number') && isset($item['present']['vat_number'])) {
                            $cols[] = 'vat_number';
                            $vals[] = $data['vat_number'] ?? '';
                        }if (db_column_exists('customers', 'verified_at') && isset($item['present']['verified_at'])) {
                            $cols[] = 'verified_at';
                            $vals[] = (($data['verified_at'] ?? '') !== '') ? $data['verified_at'] : null;
                        }if (db_column_exists('customers', 'verified_source') && isset($item['present']['verified_source'])) {
                            $cols[] = 'verified_source';
                            $vals[] = (($data['verified_source'] ?? '') !== '') ? $data['verified_source'] : null;
                        }if (db_column_exists('customers', 'identity_key')) {
                            $cols[] = 'identity_key';
                            $vals[] = customer_identity_key($data);
                        }$pdo->prepare('INSERT INTO customers('.implode(',', $cols).') VALUES('.implode(',', array_fill(0, count($cols), '?')).')')->execute($vals);
                        $id = (int)$pdo->lastInsertId();
                        $aq = $pdo->prepare('SELECT * FROM customers WHERE id=?');
                        $aq->execute([$id]);
                        $after = $aq->fetch(PDO::FETCH_ASSOC) ?: null;
                        audit_party_change('customer', $id, null, $after, 'Customer created', null, 'CSV import', 'import');
                        customer_record_auto_normalization($id, $item['raw'] ?? $data, $data, 'import');
                        foreach ($item['warnings'] ?? [] as $warning) {
                            customer_review_enqueue($id, $warning, $data, []);
                        }if (setting('customer_auto_reuse', '1') === '1') {
                            foreach (customer_quality_find_suspects($data, $id) as $suspect) {
                                customer_review_enqueue($id, 'duplicate_suspect', $data, $suspect, (int)$suspect['id']);
                            }
                        }$counts['created']++;
                        continue;
                    }
                    $cols = [];
                    $vals = [];
                    foreach (($item['diffs'] ?? []) as $field => $diff) {
                        if (!db_column_exists('customers', $field)) {
                            continue;
                        }$cols[] = $field.'=?';
                        $vals[] = $diff['after'];
                    }if (!$cols) {
                        continue;
                    }
                    if (db_column_exists('customers', 'identity_key') && array_intersect(array_keys($item['diffs'] ?? []), ['company','street','postcode_city','country_iso'])) {
                        $cols[] = 'identity_key=?';
                        $vals[] = customer_identity_key(array_merge($before ?? [], $data));
                    }
                    $pdo->prepare('UPDATE customers SET '.implode(',', $cols).' WHERE id=?')->execute([...$vals,$id]);
                    $afterQ = $pdo->prepare('SELECT * FROM customers WHERE id=?');
                    $afterQ->execute([$id]);
                    $after = $afterQ->fetch(PDO::FETCH_ASSOC) ?: null;
                    audit_party_change('customer', $id, $before, $after, 'Customer updated', null, 'CSV import', 'import');
                    customer_record_auto_normalization($id, $item['raw'] ?? $data, $data, 'import');
                    $counts['updated']++;
                    foreach ($item['warnings'] as $warning) {
                        customer_review_enqueue($id, $warning, $data, []);
                    }
                }
                $pdo->commit();
                unset($_SESSION['customer_import_preview']);
                if ($counts['updated'] > 0 || $counts['created'] > 0) {
                    add_history(null, 'Customers imported', null, $counts, null, 'CSV import summary', 'import');
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }throw $e;
            }
            flash('ok', t('csv_import_result', ['updated' => $counts['updated'],'created' => $counts['created'],'reused' => $counts['reused'],'errors' => $counts['errors']]));

        } else {
            throw new RuntimeException(t('err_invalid_action'));
        }

    } catch (Throwable $e) {
        flash('error', user_error_message($e, 'customers'));
    }
    if (!$verificationReview) {
        $rid = (int)($_POST['id'] ?? 0);
        $result = (string)($verifyOutcome ?? ($verifyPostResult ?? ''));
        redirect($returnUrl($rid, $result));
    }
}

$editId = (int)($_GET['edit'] ?? 0);
$editRow = null;
if ($editId) {
    $qedit = db()->prepare('SELECT * FROM customers WHERE id=?');
    $qedit->execute([$editId]);
    $editRow = $qedit->fetch();
}
if ($verificationReview) {
    $editId = (int)($verificationReview['id'] ?? 0);
    $vd = $verificationReview['data'];
    $editRow = ['company' => $vd['company'],'street' => $vd['street'],'postcode_city' => $vd['postcodeCity'],'country' => $vd['country'],'country_iso' => $vd['iso'],'vat_number' => $vd['vat'],'active' => $vd['active']];
}
if (function_exists('db_column_exists') && db_column_exists('customers', 'identity_key')) {
    try {
        $pending = (int)pdo_query(db(), 'SELECT COUNT(*) FROM customers WHERE identity_key IS NULL OR identity_key=\'\'')->fetchColumn();
        if ($pending > 0) {
            $batch = customer_quality_rebuild_keys(200);
        }
    } catch (Throwable $e) {
        error_log('[fnControl][customer-key-rebuild] '.$e->getMessage());
    }
}
$term = trim((string)($_GET['q'] ?? ''));
$activeFilter = (string)($_GET['active'] ?? '1');
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25;
$where = ' WHERE (company LIKE ? OR street LIKE ? OR postcode_city LIKE ? OR country LIKE ? OR country_iso LIKE ?'.((function_exists('db_column_exists') && db_column_exists('customers', 'vat_number')) ? ' OR vat_number LIKE ?' : '').')';
$like = '%'.$term.'%';
$params = [$like,$like,$like,$like,$like];
if (function_exists('db_column_exists') && db_column_exists('customers', 'vat_number')) {
    $params[] = $like;
}
if (in_array($activeFilter, ['1','0'], true)) {
    $where .= ' AND active=?';
    $params[] = (int)$activeFilter;
}
$countQ = db()->prepare('SELECT COUNT(*) FROM customers'.$where);
$countQ->execute($params);
$total = (int)$countQ->fetchColumn();
$qualityTotals = ['active_count' => 0,'inactive_count' => 0];
$reviewCount = 0;
try {
    $qualityTotals = pdo_query(db(), "SELECT SUM(active=1) active_count,SUM(active=0) inactive_count FROM customers")->fetch(PDO::FETCH_ASSOC) ?: $qualityTotals;
    $reviewCount = (int)pdo_query(db(), "SELECT COUNT(*) FROM customer_review_items WHERE status='open'")->fetchColumn();
} catch (Throwable $e) {
    error_log('[fnControl][customer-quality-summary] '.$e->getMessage());
}

$pages = max(1, (int)ceil($total / $perPage));
$page = min($page, $pages);
$offset = ($page - 1) * $perPage;
$st = db()->prepare('SELECT * FROM customers'.$where.' ORDER BY company,id LIMIT '.$perPage.' OFFSET '.$offset);
$st->execute($params);
$rows = $st->fetchAll();
page_header(t('customers'));
if (($u['role'] ?? '') === 'admin' && is_admin_role_user($u)) {
    $openReviews = 0;
    /* admins only */try {
        $openReviews = (int)pdo_query(db(), "SELECT COUNT(*) FROM customer_review_items WHERE status='open'")->fetchColumn();
    } catch (Throwable $e) {
        $openReviews = 0;
    }
    echo '<p class="customers-review-link"><a class="btn btn-secondary" href="'.h(app_url('customers-review')).'">'.(function_exists('nav_icon') ? '<span class="ico" aria-hidden="true">'.nav_icon('clipboard-check').'</span> ' : '').h(t('customer_review_title')).($openReviews > 0 ? ' <span class="count-badge">'.h(t('customer_review_open_count', ['count' => (string)$openReviews])).'</span>' : '').'</a></p>';
}
?>
<?php if ($verificationReview):$vd = $verificationReview['data'];
    $vv = $verificationReview['verification'];
    $reviewFields = ['company' => ['company','company'],'street' => ['street','street'],'postcode_city' => ['postcode_city','postcodeCity'],'country' => ['country','country'],'country_iso' => ['iso_code','iso']];?><section class="card verification-review" id="verification-review" tabindex="-1"><h2><?=h(t('customer_verify_review'))?></h2><p><?=h(t('customer_verify_choose'))?></p><?php if (!empty($vv['message'])):?><p class="alert warn"><?=h($vv['message'])?></p><?php endif;?><div class="verification-columns"><div><h3><?=h(t('customer_typed'))?></h3><?php foreach ($reviewFields as $key => [$label,$dataKey]):$isDiff = isset($vv['differences'][$key]);?><p class="verification-field <?= $isDiff ? 'verification-different' : 'verification-same' ?>"><small><?=h(t($label))?></small><br><?=h((string)($vd[$dataKey] ?? ''))?></p><?php endforeach;?></div><div><h3><?=h(t('customer_found'))?></h3><?php foreach ($reviewFields as $key => [$label,$dataKey]):$isDiff = isset($vv['differences'][$key]);?><p class="verification-field <?= $isDiff ? 'verification-different' : 'verification-same' ?>"><small><?=h(t($label))?></small><br><?=h((string)($vv['suggestion'][$key] ?? ''))?></p><?php endforeach;?></div></div><form method="post" action="index.php?p=customers" class="actions"><?=csrf_field()?><?=$returnHidden?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?=h((string)($verificationReview['id'] ?? 0))?>"><?php foreach (['company','street','country','active'] as $f):?><input type="hidden" name="<?=h($f)?>" value="<?=h((string)($vd[$f] ?? ($f === 'active' ? 1 : '')))?>"><?php endforeach;?><input type="hidden" name="postcode_city" value="<?=h((string)$vd['postcodeCity'])?>"><input type="hidden" name="country_iso" value="<?=h((string)$vd['iso'])?>"><input type="hidden" name="vat_number" value="<?=h((string)$vd['vat'])?>"><button name="verify_choice" value="suggestion" class="primary" data-review-use-suggestion><?=h(t('customer_use_suggestion'))?></button><button name="verify_choice" value="manual" class="btn-secondary"><?=h(t('customer_keep_mine'))?></button><button type="submit" formnovalidate formaction="<?=h(app_url('customers'))?>" name="action" value="review_cancel" class="btn btn-secondary"><?=h(t('cancel'))?></button><a class="btn btn-secondary" href="<?=h(app_url('customers', ['edit' => (int)($verificationReview['id'] ?? 0)]))?>"><?=h(t('customer_edit'))?></a></form></section><?php endif;?>
<?php $customerImportPreview = $_SESSION['customer_import_preview'] ?? null;
if ($customerImportPreview && $canEdit):?><section class="card customer-import-preview"><h2><?=h(t('customer_import_preview'))?></h2><p><?=h(t('customer_import_preview_count', ['count' => count($customerImportPreview['rows'])]))?></p><p><?=h(t('customer_import_summary', ['updated' => (int)($customerImportPreview['counts']['updated'] ?? 0),'created' => (int)($customerImportPreview['counts']['created'] ?? 0),'reused' => (int)($customerImportPreview['counts']['reused'] ?? 0),'errors' => (int)($customerImportPreview['counts']['errors'] ?? 0)]))?></p><div class="tablewrap"><table class="grid customer-import-table"><colgroup><col width="8%"><col width="23%"><col width="23%"><col width="23%"><col width="23%"></colgroup><thead><tr><th><?=h(t('customer_id'))?></th><th><?=h(t('th_company'))?></th><th><?=h(t('customer_review_current'))?></th><th><?=h(t('customer_review_suggested'))?></th><th><?=h(t('customer_review_type'))?></th></tr></thead><tbody><?php foreach (array_slice($customerImportPreview['rows'], 0, 200) as $item):?><tr><td><?=(int)($item['id'] ?? 0)?></td><td><?=h((string)($item['after']['company'] ?? implode('; ', $item['errors'] ?? [])))?></td><td><?=h(implode(' · ', array_filter([(string)($item['before']['street'] ?? ''),(string)($item['before']['postcode_city'] ?? '')])))?></td><td><?=h(implode(' · ', array_filter([(string)($item['after']['street'] ?? ''),(string)($item['after']['postcode_city'] ?? '')])))?></td><td><?=h(implode('; ', array_map(static fn ($field, $diff) => $field.': '.(string)($diff['before'] ?? '').' → '.(string)($diff['after'] ?? ''), array_keys($item['diffs'] ?? []), array_values($item['diffs'] ?? []))).' '.implode(', ', $item['warnings'] ?? []))?></td></tr><?php endforeach;?></tbody></table></div><form method="post" action="index.php?p=customers" class="actions"><?=csrf_field()?><?=$returnHidden?><button class="primary" name="action" value="import_commit"><?=h(t('customer_import_confirm'))?></button><button class="btn-secondary" name="action" value="import_cancel"><?=h(t('cancel'))?></button></form></section><?php endif;?>
<?php if ($canEdit):$stdPreview = $_SESSION['customer_standardize_preview'] ?? null;
    $stdRows = is_array($stdPreview) ? (array)$stdPreview['rows'] : null;
    $stdLabels = ['company' => t('company'),'street' => t('street'),'postcode_city' => t('postcode_city'),'country' => t('country'),'country_iso' => t('iso_code'),'vat_number' => t('cm_vat')];?>
<details class="card add-panel customer-standardize" id="customer-standardize" <?=$stdRows !== null ? 'open' : ''?>>
 <summary class="panel-trigger"><?=h(t('cm_bulk_title'))?></summary>
 <div class="panel-body"><p><?=h(t('cm_bulk_intro'))?></p>
 <?php if ($stdRows === null):?><form method="post" action="<?=h(app_url('customers'))?>"><?=csrf_field()?><input type="hidden" name="action" value="standardize_preview"><button class="btn-secondary"><?=h(t('cm_bulk_preview'))?></button></form>
 <?php elseif (!$stdRows):?><p class="alert ok"><?=h(t('cm_bulk_none'))?></p><form method="post" action="<?=h(app_url('customers'))?>"><?=csrf_field()?><input type="hidden" name="action" value="standardize_cancel"><button class="btn-secondary"><?=h(t('close'))?></button></form>
 <?php else:?><div class="tablewrap"><table class="grid customer-standardize-table"><thead><tr><th>#</th><th><?=h(t('cm_field'))?></th><th><?=h(t('cm_before'))?></th><th><?=h(t('cm_after'))?></th></tr></thead><tbody>
 <?php foreach ($stdRows as $sr):foreach ($sr['fields'] as $i => $f):?><tr><?php if ($i === 0):?><td rowspan="<?=count($sr['fields'])?>"><a href="<?=h(app_url('customers', ['edit' => $sr['id']]))?>"><?=h((string)$sr['id'])?></a></td><?php endif;?><td><?=h($stdLabels[$f] ?? $f)?></td><td><?=h((string)($sr['before'][$f] ?? ''))?></td><td><b><?=h((string)($sr['after'][$f] ?? ''))?></b></td></tr><?php endforeach;endforeach;?>
 </tbody></table></div>
 <div class="actions"><form method="post" action="<?=h(app_url('customers'))?>"><?=csrf_field()?><input type="hidden" name="action" value="standardize_apply"><button class="primary"><?=h(t('cm_bulk_apply', ['n' => (string)count($stdRows)]))?></button></form><form method="post" action="<?=h(app_url('customers'))?>"><?=csrf_field()?><input type="hidden" name="action" value="standardize_cancel"><button class="btn-secondary"><?=h(t('js_cancel'))?></button></form></div>
 <?php endif;?></div>
</details>
<?php endif;?>
<?php if ($canEdit):?>
<details class="card add-panel" id="customer-edit-form" <?=$editRow ? 'open' : ''?>>
 <summary class="panel-trigger">＋ <?=h($editRow ? t('edit_customer') : t('add_customer'))?></summary>
 <form method="post" action="index.php?p=customers" class="panel-body"><?=csrf_field()?><?=$returnHidden?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?=$editId?>">
  <div class="formgrid">
   <label><?=h(t('company_label'))?><input name="company" value="<?=h($editRow['company'] ?? '')?>" required></label>
   <label><?=h(t('street_label'))?><input name="street" value="<?=h($editRow['street'] ?? '')?>"></label>
   <label><?=h(t('postcode_city_label'))?><input name="postcode_city" value="<?=h($editRow['postcode_city'] ?? '')?>"></label>
   <label><?=h(t('country_label'))?><input id="customer-country" name="country" value="<?=h($editRow['country'] ?? '')?>" required></label>
   <label><?=h(t('iso_code'))?><input id="customer-iso" name="country_iso" maxlength="2" value="<?=h($editRow['country_iso'] ?? '')?>" autocomplete="off"></label><label><?=h(t('vat_number'))?><input name="vat_number" maxlength="20" value="<?=h($editRow['vat_number'] ?? '')?>"></label>
   <label><?=h(t('status'))?><select name="active"><option value="1" <?=(!isset($editRow['active']) || (int)$editRow['active'] === 1) ? 'selected' : ''?>><?=h(t('status_active'))?></option><option value="0" <?=((isset($editRow['active']) && (int)$editRow['active'] === 0) ? 'selected' : '')?>><?=h(t('status_inactive'))?></option></select></label>
  </div>
  <button class="primary"><?=h(t('save_customer_btn'))?></button><?php if ($editRow):?><a class="btn" href="<?=h(app_url('customers'))?>"><?=h(t('cancel_edit'))?></a><?php endif;?>
 </form>
</details>
<?php endif;?>
<?php if ($canEdit || $canExport):?><details class="import-export-menu"><summary class="btn btn-secondary"><?=h(t('import_export'))?> ▾</summary><div class="import-export-dropdown"><?php if ($canEdit):?><form method="post" action="index.php?p=customers" enctype="multipart/form-data"><?=csrf_field()?><?=$returnHidden?><input type="hidden" name="action" value="import_preview"><label><?=h(t('csv_file'))?><input type="file" name="csv" accept=".csv,text/csv" required></label><button><?=h(t('import_csv'))?></button></form><?php endif;?><?php if ($canExport):?><a href="<?=h(app_url('customers', ['export' => 1]))?>"><?=h(t('export_csv'))?></a><?php endif;?></div></details><?php endif;?>
<div class="customer-quality-summary"><strong><?=h(t('customer_quality_active', ['count' => (int)($qualityTotals['active_count'] ?? 0)]))?></strong><span> · </span><?=h(t('customer_quality_inactive', ['count' => (int)($qualityTotals['inactive_count'] ?? 0)]))?><?php if (($u['role'] ?? '') === 'admin'):?><span> · </span><?=h(t('customer_quality_review', ['count' => $reviewCount]))?><?php endif;?></div>
<form class="searchbar customer-filters" method="get" action="index.php"><input type="hidden" name="p" value="customers"><input type="hidden" name="page" value="1"><label><?=h(t('search_customer'))?><input name="q" placeholder="<?=h(t('search_customer'))?>" value="<?=h($term)?>"></label><label><?=h(t('status'))?><select name="active"><option value=""><?=h(t('all_statuses'))?></option><option value="1" <?=$activeFilter === '1' ? 'selected' : ''?>><?=h(t('status_active'))?></option><option value="0" <?=$activeFilter === '0' ? 'selected' : ''?>><?=h(t('status_inactive'))?></option></select></label><button class="btn-secondary"><?=h(t('search'))?></button></form>
<div class="tablewrap"><table class="grid customers-table <?= $canEdit ? 'has-actions' : '' ?>"><caption class="sr-only"><?=h(t('customers'))?></caption><thead><tr><th><?=h(t('th_company'))?></th><th><?=h(t('th_street'))?></th><th><?=h(t('th_postcode_city'))?></th><th><?=h(t('th_country'))?></th><th><?=h(t('th_iso'))?></th><th><?=h(t('customer_verified_label'))?></th><th><?=h(t('th_active'))?></th><?php if ($canEdit):?><th class="actions-heading"><?=h(t('th_actions'))?></th><?php endif;?></tr></thead><tbody>
<?php foreach ($rows as $r):?><tr id="customer-<?= (int)$r['id'] ?>"><td title="<?=h($r['company'])?>"><div class="customer-company-cell"><span><?=h($r['company'])?></span></div></td><td title="<?=h($r['street'])?>"><?=h($r['street'])?></td><td title="<?=h($r['postcode_city'])?>"><?=h($r['postcode_city'])?></td><td><?=h(country_display_name((string)$r['country'], (string)$r['country_iso']))?></td><td><?=h($r['country_iso'])?></td><td><?php if (!empty($r['verified_at'])):?><span class="customer-verified" title="<?=h((string)$r['verified_at'])?>">✓</span><?php endif;?></td><td><span class="status-pill <?=((int)$r['active'] === 1 ? 'active' : 'inactive')?>"><?=h((int)$r['active'] ? t('status_active') : t('status_inactive'))?></span></td>
<?php if ($canEdit):?><td><div class="row-actions"><a class="btn btn-secondary btn-sm" href="<?=h(app_url('customers', ['edit' => $r['id'],'q' => $term,'active' => $activeFilter,'page' => $page]))?>"><?=h(t('edit_short'))?></a> <details class="row-menu"><summary class="btn btn-secondary btn-sm" aria-label="<?=h(t('more_actions'))?>">⋯</summary><div class="row-menu-dropdown"><form method="post" action="index.php?p=customers" class="customer-verify-form"><?=csrf_field()?><?=$returnHidden?><input type="hidden" name="action" value="verify_existing"><input type="hidden" name="id" value="<?=$r['id']?>"><button><?=h(t('verify'))?></button></form><form method="post" action="index.php?p=customers"><?=csrf_field()?><?=$returnHidden?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?=$r['id']?>"><input type="hidden" name="active" value="<?=(int)$r['active'] === 1 ? '0' : '1'?>"><button class="<?=((int)$r['active'] === 1 ? 'btn-danger' : 'btn-secondary')?>"><?=h((int)$r['active'] ? t('deactivate_short') : t('activate_short'))?></button></form></div></details></div></td><?php endif;?></tr><?php if ($verifyId === (int)$r['id'] && $verifyResult !== ''):?><tr class="customer-verify-result-row"><td colspan="<?=$canEdit ? 8 : 7?>"><div class="alert <?=in_array($verifyResult, ['verified','review_applied','kept'], true) ? 'ok' : 'warn'?>" data-auto-dismiss><?=h($verifyResultLabels[$verifyResult])?></div></td></tr><?php endif;?><?php endforeach;?>
<?php if (!$rows):?><tr><td colspan="<?=$canEdit ? 8 : 7?>"><?=h(t('no_records'))?></td></tr><?php endif;?>
</tbody></table></div>
<div class="pagination" aria-label="<?=h(t('pagination'))?>"><span><?=h(t('showing_results',['from' => $total ? ($offset + 1) : 0,'to' => min($offset + $perPage,$total),'total' => $total]))?></span><div><?php if ($page > 1):?><a class="btn" href="<?=h(app_url('customers',['q' => $term,'active' => $activeFilter,'page' => $page - 1]))?>"><?=h(t('previous'))?></a><?php endif;?> <span><?=h(t('page_of',['page' => $page,'pages' => $pages]))?></span> <?php if ($page < $pages):?><a class="btn" href="<?=h(app_url('customers',['q' => $term,'active' => $activeFilter,'page' => $page + 1]))?>"><?=h(t('next'))?></a><?php endif;?></div></div>
<script src="<?=h(asset_url('assets/customers.js'))?>" defer></script>
<?php page_footer();?>
