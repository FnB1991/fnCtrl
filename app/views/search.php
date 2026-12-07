<?php

declare(strict_types=1);
require_login();
$q = trim((string)($_GET['q'] ?? ''));
$q = mb_substr($q, 0, 100);
if (mb_strlen($q) < 2) {
    page_header(t('search_results_title'));
    echo '<section class="card"><p>'.h(t('search_minimum')).'</p></section>';
    page_footer();
    return;
}
$like = '%'.$q.'%';
$groups = [];
if (can('shipments.view')) {
    $exact = db()->prepare('SELECT sh FROM shipments WHERE sh=? LIMIT 1');
    $exact->execute([$q]);
    $exactSh = $exact->fetchColumn();
    if ($exactSh !== false) {
        redirect(app_url('detail', ['sh' => $exactSh]));
    }
    // a pallet code (typed or read from a label) opens its shipment
    $pallet = db()->prepare('SELECT sh FROM pallets WHERE code=? LIMIT 1');
    $pallet->execute([mb_strtoupper($q)]);
    $palletSh = $pallet->fetchColumn();
    if ($palletSh !== false) {
        redirect(app_url('detail', ['sh' => $palletSh]));
    }
    // also matches the actual truck plate and the planned driver / truck / trailer plates
    $transportCols = shipment_search_transport_columns();
    $transportWhere = implode('', array_map(static fn ($c) => ' OR '.$c.' LIKE ?', $transportCols));
    $where = "(s.sh LIKE ? OR s.company LIKE ? OR s.planned_carrier LIKE ? OR s.loaded_carrier LIKE ?{$transportWhere} OR EXISTS (SELECT 1 FROM shipment_refs r WHERE r.sh=s.sh AND r.active=1 AND (r.crn LIKE ? OR r.crn_display LIKE ? OR r.ref_value LIKE ? OR r.po LIKE ?)))";
    $args = array_fill(0, 8 + count($transportCols), $like);
    $c = db()->prepare("SELECT COUNT(*) FROM shipments s WHERE $where");
    $c->execute($args);
    $total = (int)$c->fetchColumn();
    $st = db()->prepare("SELECT s.sh,s.company,s.cmr_status,s.loading_status FROM shipments s WHERE $where ORDER BY s.printed_at DESC LIMIT 10");
    $st->execute($args);
    $groups['shipments'] = ['count' => $total,'rows' => $st->fetchAll(PDO::FETCH_ASSOC)];
}
if (can('customers.view')) {
    $where = '(company LIKE ? OR street LIKE ? OR postcode_city LIKE ? OR country LIKE ? OR country_iso LIKE ? OR vat_number LIKE ?)';
    $args = array_fill(0, 6, $like);
    $c = db()->prepare("SELECT COUNT(*) FROM customers WHERE $where");
    $c->execute($args);
    $total = (int)$c->fetchColumn();
    $st = db()->prepare("SELECT id,company,street,postcode_city,country FROM customers WHERE $where ORDER BY company LIMIT 10");
    $st->execute($args);
    $groups['customers'] = ['count' => $total,'rows' => $st->fetchAll(PDO::FETCH_ASSOC)];
}
if (can('carriers.view')) {
    $where = '(name LIKE ? OR contact LIKE ? OR phone LIKE ? OR email LIKE ?)';
    $args = array_fill(0, 4, $like);
    $c = db()->prepare("SELECT COUNT(*) FROM carriers WHERE $where");
    $c->execute($args);
    $total = (int)$c->fetchColumn();
    $st = db()->prepare("SELECT id,name,contact,phone,email FROM carriers WHERE $where ORDER BY name LIMIT 10");
    $st->execute($args);
    $groups['carriers'] = ['count' => $total,'rows' => $st->fetchAll(PDO::FETCH_ASSOC)];
}
$found = array_sum(array_map(static fn ($g) => $g['count'], $groups));/* the heading names the query and the number of results */
page_header(t('search_results_for', ['q' => $q,'n' => $found]));
if (!$found) {
    echo '<section class="card"><p>'.h(t('search_nothing', ['q' => $q])).'</p></section>';
}
foreach ($groups as $key => $group) {
    if (!$group['count']) {
        continue;
    }
    $label = t('search_'.$key);
    echo '<section class="card global-results"><div class="global-results-head"><h2>'.h($label).'</h2><a href="'.h(app_url($key, ['q' => $q])).'">'.h(t('search_view_all', ['n' => $group['count']])).'</a></div><div class="global-results-list">';
    foreach ($group['rows'] as $r) {
        if ($key === 'shipments') {
            $url = app_url('detail', ['sh' => $r['sh']]);
            $primary = $r['sh'];
            $secondary = $r['company'];
            $meta = history_status_text((string)$r['cmr_status']).' · '.history_status_text((string)$r['loading_status']);
        } elseif ($key === 'customers') {
            $url = app_url('customers', ['edit' => $r['id']]);
            $primary = $r['company'];
            $secondary = trim($r['street'].' · '.$r['postcode_city'], ' ·');
            $meta = country_display_name((string)$r['country']);
        } else {
            $url = app_url('carriers', ['edit' => $r['id']]);
            $primary = $r['name'];
            $secondary = $r['contact'];
            $meta = trim($r['phone'].' · '.$r['email'], ' ·');
        }
        echo '<a class="global-result" href="'.h($url).'"><span><b>'.h($primary).'</b><small>'.h($secondary).'</small></span><em>'.h($meta).'</em></a>';
    }
    echo '</div></section>';
}
page_footer();
