<?php

declare(strict_types=1);

/**
 * Set up by app/pages/customers.php (shared request setup, same scope):
 * @var \Closure(int=, string=): string $returnUrl
 * @var mixed $verificationReview
 */

// ARC-02: POST handling for the 'customers' page. Runs from public/index.php after the route permission and the central
// CSRF check, with app/pages/customers.php already loaded. A request that does not redirect or exit here goes on to
// render app/views/customers.php in the same scope.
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
        // 2.7.2: a known country or abbreviation is saved as its full English name with its ISO code
        [$country, $iso] = country_canonical($country, $iso);
        $vat = strtoupper(preg_text('/\s+/', '', trim((string)($_POST['vat_number'] ?? ''))));
        if ($company === '') {
            throw new RuntimeException(t('err_company_required'));
        }if ($iso !== '' && !preg_match('/^[A-Z]{2}$/', $iso)) {
            throw new RuntimeException(t('err_iso'));
        }
        $active = ($_POST['active'] ?? '1') === '0' ? 0 : 1;
        $data = compact('company', 'street', 'postcodeCity', 'country', 'iso', 'vat', 'active');
        // 2.8.0: the address the CMR is e-mailed to (optional)
        $email = trim((string)($_POST['email'] ?? ''));
        if ($email !== '' && !mail_valid_address($email)) {
            throw new RuntimeException(t('mail_err_address', ['address' => mb_substr($email, 0, 80)]));
        }
        if (array_key_exists('email', $_POST)) {
            $data['email'] = $email;
        }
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
        // 2.8.0: the address the CMR is e-mailed to (optional)
        $email = trim((string)($_POST['email'] ?? ''));
        if ($email !== '' && !mail_valid_address($email)) {
            throw new RuntimeException(t('mail_err_address', ['address' => mb_substr($email, 0, 80)]));
        }
        if (array_key_exists('email', $_POST)) {
            $data['email'] = $email;
        }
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
            if (isset($data['email']) && db_column_exists('customers', 'email')) {
                $cols[] = 'email';
                $vals[] = $data['email'];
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
