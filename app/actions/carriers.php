<?php

declare(strict_types=1);

/**
 * Set up by app/pages/carriers.php (shared request setup, same scope):
 * @var bool $canEdit
 * @var \Closure(int=): string $returnUrl
 */

// ARC-02: POST handling for the 'carriers' page. Runs from public/index.php after the route permission and the central
// CSRF check, with app/pages/carriers.php already loaded. A request that does not redirect or exit here goes on to
// render app/views/carriers.php in the same scope.
require_perm('carriers.edit');
if (!$canEdit) {
    http_response_code(403);
    exit(h(t('read_only_role')));
}csrf_check();
try {
    $a = to_str($_POST['action']);
    if ($a === 'save') {
        // optional address (CMR box 16). Never required: empty fields are saved as empty.
        $id = to_int($_POST['id'] ?? 0);
        $name = trim(to_str($_POST['name'] ?? ''));
        if ($name === '') {
            throw new RuntimeException(t('err_carrier_name_required'));
        }
        $cols = ['name' => $name,'contact' => trim(to_str($_POST['contact'] ?? '')),'phone' => trim(to_str($_POST['phone'] ?? '')),'email' => trim(to_str($_POST['email'] ?? '')),'notes' => trim(to_str($_POST['notes'] ?? ''))];
        // the SQL column list is a code constant; only the values come from the form (bound parameters)
        $columns = ['name', 'contact', 'phone', 'email', 'notes'];
        if ((function_exists('db_column_exists') && db_column_exists('carriers', 'street'))) {
            $columns = [...$columns, 'street', 'postcode_city', 'country'];
            foreach (['street' => 150,'postcode_city' => 150,'country' => 80] as $c => $max) {
                $cols[$c] = mb_substr(trim(to_str($_POST[$c] ?? '')), 0, $max);
            }
            // 2.7.2: a known country or abbreviation is saved as its full English name
            $cols['country'] = mb_substr(country_print_name($cols['country']), 0, 80);
        }
        if ($id) {
            $q = db()->prepare('SELECT * FROM carriers WHERE id=?');
            $q->execute([$id]);
            $before = $q->fetch(PDO::FETCH_ASSOC) ?: null;
            db()->prepare('UPDATE carriers SET '.implode(',', array_map(fn ($c) => $c.'=?', $columns)).' WHERE id=?')->execute([...array_map(fn ($c) => $cols[$c] ?? '', $columns),$id]);
            $q = db()->prepare('SELECT * FROM carriers WHERE id=?');
            $q->execute([$id]);
            audit_party_change('carrier', $id, $before, $q->fetch(PDO::FETCH_ASSOC) ?: null, 'Carrier updated');
        } else {
            db()->prepare('INSERT INTO carriers('.implode(',', $columns).') VALUES('.implode(',', array_fill(0, count($columns), '?')).')')->execute(array_map(fn ($c) => $cols[$c] ?? '', $columns));
            $newId = (int)db()->lastInsertId();
            $q = db()->prepare('SELECT * FROM carriers WHERE id=?');
            $q->execute([$newId]);
            audit_party_change('carrier', $newId, null, $q->fetch(PDO::FETCH_ASSOC) ?: null, 'Carrier created');
        }
    } elseif ($a === 'toggle') {
        $id = to_int($_POST['id']);
        $q = db()->prepare('SELECT * FROM carriers WHERE id=?');
        $q->execute([$id]);
        $before = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        $target = isset($_POST['active']) ? (to_str($_POST['active']) === '1' ? 1 : 0) : null;/* the form says which state it wants, so a second click or an old tab cannot flip it back */
        if ($target === null) {
            db()->prepare('UPDATE carriers SET active=1-active WHERE id=?')->execute([$id]);
        } else {
            db()->prepare('UPDATE carriers SET active=? WHERE id=?')->execute([$target,$id]);
        }$q = db()->prepare('SELECT * FROM carriers WHERE id=?');
        $q->execute([$id]);
        $after = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        if (($before['active'] ?? null) !== ($after['active'] ?? null)) {
            audit_party_change('carrier', $id, $before, $after, 'Carrier active changed');
        }if ($after) {
            flash('ok', t(to_int($after['active']) === 1 ? 'carrier_activated' : 'carrier_deactivated', ['name' => to_str($after['name'])]));
            redirect($returnUrl($id));
        }
    } elseif ($a === 'import' && isset($_FILES['csv']) && is_uploaded_file(to_str(to_arr($_FILES['csv'])['tmp_name']))) {
        $fh = fopen(to_str(to_arr($_FILES['csv'])['tmp_name']), 'rb');
        if ($fh === false) {
            throw new RuntimeException(t('err_csv_read'));
        }$head = fgetcsv($fh) ?: [];
        /* carrier_csv_import() writes only the address columns present in the CSV; a missing column keeps the stored value */
        $rows = (function () use ($fh) {
            while (($r = fgetcsv($fh)) !== false) {
                yield array_map('csv_unescape_cell', $r);
            }
        })();
        $skipped = [];
        $n = carrier_csv_import(db(), $head, $rows, (function_exists('db_column_exists') && db_column_exists('carriers', 'street')), fn (int $id, ?array $before, ?array $after) => audit_party_change('carrier', $id, $before, $after, $before ? 'Carrier updated' : 'Carrier created'), $skipped);
        fclose($fh);
        add_history(null, 'Carriers imported', null, ['rows' => $n,'skipped' => count($skipped)], null, 'CSV import processed; individual carrier events recorded');
        flash('ok', t('carrier_rows_processed', ['count' => $n]));
        if ($skipped) {
            flash('warn', t('carrier_rows_skipped', ['count' => (string)count($skipped),'lines' => implode(', ', array_slice($skipped, 0, 20)).(count($skipped) > 20 ? ', …' : '')]));
        }
    }
    flash('ok', t('carrier_data_saved'));
} catch (Throwable $e) {
    flash('error', user_error_message($e, 'carriers'));
}redirect($returnUrl(to_int($_POST['id'] ?? 0)));
