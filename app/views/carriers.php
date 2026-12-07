<?php
declare(strict_types=1);
$u = require_perm('carriers.view');
$canEdit = can('carriers.edit');
$canExport = can('carriers.export');
$returnQ = substr(trim((string)($_GET['q'] ?? $_POST['return_q'] ?? '')), 0, 100);
$returnActive = (string)($_GET['active'] ?? $_POST['return_active'] ?? '');
if (!in_array($returnActive, ['','0','1'], true)) {
    $returnActive = '';
}$returnPage = max(1, min(100000, (int)($_GET['page'] ?? $_POST['return_page'] ?? 1)));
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
        fputcsv($o, array_map('csv_safe_cell', $r));
    }exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_perm('carriers.edit');
    if (!$canEdit) {
        http_response_code(403);
        exit(h(t('read_only_role')));
    }csrf_check();
    try {
        $a = (string)$_POST['action'];
        if ($a === 'save') {
            // optional address (CMR box 16). Never required: empty fields are saved as empty.
            $id = (int)($_POST['id'] ?? 0);
            $name = trim((string)($_POST['name'] ?? ''));
            if ($name === '') {
                throw new RuntimeException(t('err_carrier_name_required'));
            }
            $cols = ['name' => $name,'contact' => trim((string)($_POST['contact'] ?? '')),'phone' => trim((string)($_POST['phone'] ?? '')),'email' => trim((string)($_POST['email'] ?? '')),'notes' => trim((string)($_POST['notes'] ?? ''))];
            // the SQL column list is a code constant; only the values come from the form (bound parameters)
            $columns = ['name', 'contact', 'phone', 'email', 'notes'];
            if ((function_exists('db_column_exists') && db_column_exists('carriers', 'street'))) {
                $columns = [...$columns, 'street', 'postcode_city', 'country'];
                foreach (['street' => 150,'postcode_city' => 150,'country' => 80] as $c => $max) {
                    $cols[$c] = mb_substr(trim((string)($_POST[$c] ?? '')), 0, $max);
                }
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
            $id = (int)$_POST['id'];
            $q = db()->prepare('SELECT * FROM carriers WHERE id=?');
            $q->execute([$id]);
            $before = $q->fetch(PDO::FETCH_ASSOC) ?: null;
            $target = isset($_POST['active']) ? ((string)$_POST['active'] === '1' ? 1 : 0) : null;/* the form says which state it wants, so a second click or an old tab cannot flip it back */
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
                flash('ok', t((int)$after['active'] === 1 ? 'carrier_activated' : 'carrier_deactivated', ['name' => (string)$after['name']]));
                redirect($returnUrl($id));
            }
        } elseif ($a === 'import' && isset($_FILES['csv']) && is_uploaded_file($_FILES['csv']['tmp_name'])) {
            $fh = fopen($_FILES['csv']['tmp_name'], 'rb');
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
    }redirect($returnUrl((int)($_POST['id'] ?? 0)));
}
$editId = (int)($_GET['edit'] ?? 0);
$editRow = null;
if ($editId) {
    $qedit = db()->prepare('SELECT * FROM carriers WHERE id=?');
    $qedit->execute([$editId]);
    $editRow = $qedit->fetch();
}
$q = '%'.trim((string)($_GET['q'] ?? '')).'%';
$st = db()->prepare('SELECT * FROM carriers WHERE name LIKE ? OR contact LIKE ? OR phone LIKE ? OR email LIKE ? ORDER BY name');
$st->execute([$q,$q,$q,$q]);
$rows = $st->fetchAll();
page_header(t('carriers'));
?><?php if ($canEdit):?><details class="card add-panel" <?= $editRow ? 'open' : '' ?>><summary class="panel-trigger">＋ <?=h($editRow ? t('edit_carrier') : t('add_carrier'))?></summary><form method="post" action="index.php?p=carriers" class="panel-body"><?=csrf_field()?><?=$returnHidden?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?=$editId?>"><div class="formgrid"><label><?=h(t('name'))?><input name="name" value="<?=h($editRow['name'] ?? '')?>" required></label><?php if ((function_exists('db_column_exists') && db_column_exists('carriers', 'street'))):?><label><?=h(t('carrier_street'))?> <span class="muted">(<?=h(t('optional'))?>)</span><input name="street" maxlength="150" value="<?=h($editRow['street'] ?? '')?>" autocomplete="off"></label><label><?=h(t('carrier_postcode_city'))?> <span class="muted">(<?=h(t('optional'))?>)</span><input name="postcode_city" maxlength="150" value="<?=h($editRow['postcode_city'] ?? '')?>" autocomplete="off"></label><label><?=h(t('carrier_country'))?> <span class="muted">(<?=h(t('optional'))?>)</span><input name="country" maxlength="80" value="<?=h($editRow['country'] ?? '')?>" autocomplete="off"></label><p class="muted carrier-address-hint"><?=h(t('carrier_address_hint'))?></p><?php endif;?><label><?=h(t('contact'))?><input name="contact" value="<?=h($editRow['contact'] ?? '')?>"></label><label><?=h(t('phone'))?><input name="phone" value="<?=h($editRow['phone'] ?? '')?>"></label><label><?=h(t('email'))?><input type="email" name="email" value="<?=h($editRow['email'] ?? '')?>"></label><label class="wide"><?=h(t('notes'))?><textarea name="notes"><?=h($editRow['notes'] ?? '')?></textarea></label></div><button class="primary"><?=h(t('save_carrier_btn'))?></button><?php if ($editRow):?><a class="btn" href="<?=h(app_url('carriers'))?>"><?=h(t('cancel_edit'))?></a><?php endif;?></form></details><?php endif;?>
<?php if ($canEdit || $canExport):?><details class="import-export-menu"><summary class="btn btn-secondary"><?=h(t('import_export'))?> ▾</summary><div class="import-export-dropdown"><?php if ($canEdit):?><form method="post" action="index.php?p=carriers" enctype="multipart/form-data"><?=csrf_field()?><?=$returnHidden?><input type="hidden" name="action" value="import"><label><?=h(t('csv_file'))?><input type="file" name="csv" accept=".csv,text/csv" required></label><button><?=h(t('import_csv'))?></button></form><?php endif;?><?php if ($canExport):?><a href="<?=h(app_url('carriers', ['export' => 1]))?>"><?=h(t('export_csv'))?></a><?php endif;?></div></details><?php endif;?>
<form class="searchbar carrier-filters" method="get" action="index.php"><input type="hidden" name="p" value="carriers"><input type="hidden" name="page" value="1"><label><?=h(t('search'))?><input id="carrier-search" name="q" placeholder="<?=h(t('search'))?>" value="<?=h((string)($_GET['q'] ?? ''))?>"></label><button class="btn-secondary"><?=h(t('search'))?></button></form>
<div class="tablewrap"><table class="grid carriers-table"><caption class="sr-only"><?=h(t('carriers'))?></caption><thead><tr><th><?=h(t('name'))?></th><th><?=h(t('contact'))?></th><th><?=h(t('phone'))?></th><th><?=h(t('email'))?></th><th><?=h(t('notes'))?></th><th><?=h(t('active'))?></th><th><?=h(t('th_actions'))?></th></tr></thead><tbody><?php foreach ($rows as $r):?><tr id="carrier-<?=$r['id']?>"><td title="<?=h($r['name'])?>"><?=h($r['name'])?><?php $addr = implode(' · ', array_filter([(string)($r['street'] ?? ''),(string)($r['postcode_city'] ?? ''),country_display_name((string)($r['country'] ?? ''))], fn ($x) => trim($x) !== ''));
    if ($addr !== ''):?><small class="muted carrier-address"><?=h($addr)?></small><?php endif;?></td><td title="<?=h($r['contact'])?>"><?=h($r['contact'])?></td><td title="<?=h($r['phone'])?>"><?=h($r['phone'])?></td><td title="<?=h($r['email'])?>"><?=h($r['email'])?></td><td title="<?=h($r['notes'])?>"><?=h($r['notes'])?></td><td><span class="status-pill <?=((int)$r['active'] === 1 ? 'active' : 'inactive')?>"><?=h($r['active'] ? t('yes') : t('no'))?></span></td><td><?php if ($canEdit):?><div class="row-actions"><a class="btn btn-secondary btn-sm" href="<?=h(app_url('carriers', ['edit' => $r['id'],'q' => trim((string)($_GET['q'] ?? '')),'active' => $returnActive,'page' => $returnPage]))?>"><?=h(t('edit_short'))?></a> <details class="row-menu"><summary class="btn btn-secondary btn-sm" aria-label="<?=h(t('more_actions'))?>">⋯</summary><div class="row-menu-dropdown"><form method="post" action="index.php?p=carriers"><?=csrf_field()?><?=$returnHidden?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?=$r['id']?>"><input type="hidden" name="active" value="<?=(int)$r['active'] === 1 ? '0' : '1'?>"><button class="<?=((int)$r['active'] === 1 ? 'btn-danger' : 'btn-secondary')?>"><?=h((int)$r['active'] ? t('deactivate_short') : t('activate_short'))?></button></form></div></details></div><?php else:?><?=h(t('view_only'))?><?php endif;?></td></tr><?php endforeach;?></tbody></table></div><?php page_footer();?>
