<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/pages/shipments.php';
/**
 * Set up by app/pages/shipments.php (shared request setup, same scope):
 * @var array<mixed> $u
 */
$q = trim(to_str($_GET['q'] ?? ''));
$status = to_str($_GET['status'] ?? '');
$dateFrom = to_str($_GET['from'] ?? '');
$dateTo = to_str($_GET['to'] ?? '');
// an invalid date in the URL is ignored instead of breaking the page
$validYmd = static function (string $v): string {
    return (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) ? $v : '';
};
$dateFrom = $validYmd($dateFrom);
$dateTo = $validYmd($dateTo);
$dateField = to_str($_GET['date_field'] ?? 'cmr');
$period = to_str($_GET['period'] ?? '');
$tz = app_timezone();
$utc = new DateTimeZone('UTC');
$today = new DateTimeImmutable('today', $tz);
$tomorrow = $today->modify('+1 day');
$monthStart = $today->modify('first day of this month');
$utcValue = static fn (DateTimeImmutable $d): string => $d->setTimezone($utc)->format('Y-m-d H:i:s');
$reprintSearchDays = (int)setting('reprint_search_days', '90');
$usingDefaultWindow = ($period === '' && $dateFrom === '' && $dateTo === '');
$baseWindow = $usingDefaultWindow ? ' WHERE s.printed_at>=UTC_TIMESTAMP()-INTERVAL '.$reprintSearchDays.' DAY' : ' WHERE 1=1';
// 2.12.1 (PERF-01): the shipments are filtered, counted and paged on their own table; the references are read by a
// correlated subquery only for the rows that are returned, and a reference search is an EXISTS. Before, every shipment
// of the window was joined with its references and grouped before LIMIT kept 50 rows (and the count grouped them again).
$shipmentsSelect = 'SELECT s.*,(SELECT GROUP_CONCAT(COALESCE(NULLIF(r.crn_display,\'\'), r.ref_value) ORDER BY r.position SEPARATOR ", ") FROM shipment_refs r WHERE r.sh=s.sh AND r.active=1) crns FROM shipments s';
$sql = $shipmentsSelect.$baseWindow;
$args = [];
// the search clause and its arguments come first (right after the window), so the exact-match fast path below can be
// swapped for the text search without rebuilding the other filters
$searchClause = '';
$searchArgs = [];
$likeClause = '';
$likeArgs = [];
if ($q !== '') {
    $transportCols = shipment_search_transport_columns();
    $likeClause = ' AND (s.sh LIKE ? OR s.company LIKE ? OR s.planned_carrier LIKE ? OR s.loaded_carrier LIKE ?'.implode('', array_map(static fn ($c) => ' OR '.$c.' LIKE ?', $transportCols)).' OR EXISTS (SELECT 1 FROM shipment_refs r WHERE r.sh=s.sh AND r.active=1 AND (r.crn LIKE ? OR r.crn_display LIKE ? OR r.ref_value LIKE ? OR r.po LIKE ?)))';
    $likeArgs = array_fill(0, 8 + count($transportCols), '%'.$q.'%');
    [$searchClause, $searchArgs] = [$likeClause, $likeArgs];
    // 2.13.1 (PERF-08): a complete shipment number or CRN is looked up on its unique index (sh, crn_unique) first.
    // The text search compares every column of every shipment in the window with LIKE '%…%' (no index can serve
    // it); for an exact number that costs the same as any free text.
    $exact = shipment_search_exact_matches($q);
    if ($exact !== []) {
        $searchClause = ' AND s.sh IN ('.implode(',', array_fill(0, count($exact), '?')).')';
        $searchArgs = $exact;
    }
    $sql .= $searchClause;
    $args = $searchArgs;
}
if (in_array($status, ['Printed','Cancelled','Pending','Loaded'], true)) {
    if (in_array($status, ['Pending','Loaded'], true)) {
        $sql .= ' AND s.loading_status=?';
    } else {
        $sql .= ' AND s.cmr_status=?';
    }$args[] = $status;
}
$activeFilterLabel = '';
if ($period === 'loaded_today') {
    $sql .= ' AND s.cmr_status=\'Printed\' AND s.loading_status=\'Loaded\' AND s.loaded_at>=? AND s.loaded_at<?';
    $args[] = $utcValue($today);
    $args[] = $utcValue($tomorrow);
    $activeFilterLabel = t('dashboard_filter_loaded_today').' · '.$today->format('d-m-Y');
} elseif ($period === 'created_today') {
    $sql .= ' AND s.printed_at>=? AND s.printed_at<?';
    $args[] = $utcValue($today);
    $args[] = $utcValue($tomorrow);
    $activeFilterLabel = t('dashboard_filter_created_today').' · '.$today->format('d-m-Y');
} elseif ($period === 'created_month') {
    $sql .= ' AND s.printed_at>=? AND s.printed_at<?';
    $args[] = $utcValue($monthStart);
    $args[] = $utcValue($tomorrow);
    $activeFilterLabel = t('dashboard_filter_created_month').' · '.$monthStart->format('d-m-Y').' – '.$today->format('d-m-Y');
} elseif ($period === 'overdue') {
    $sql .= ' AND s.cmr_status=\'Printed\' AND s.loading_status=\'Pending\' AND s.printed_at<UTC_TIMESTAMP()-INTERVAL ? DAY';
    $args[] = stale_pending_days();
    $activeFilterLabel = t('dashboard_overdue_title_n', ['days' => (string)stale_pending_days()]);
} elseif ($period === 'partial') {
    $sql .= ' AND s.cmr_status=\'Printed\' AND s.loading_status=\'Partial\'';
    $activeFilterLabel = t('dashboard_filter_partial');
} else {
    $dateColumn = match($dateField) {
        'loaded' => 's.loaded_at','created' => 's.printed_at',default => 's.cmr_date'
    };
    if ($dateFrom !== '') {
        $sql .= ' AND '.$dateColumn.'>=?';
        $args[] = $dateField === 'cmr' ? $dateFrom : (new DateTimeImmutable($dateFrom.' 00:00:00', $tz))->setTimezone($utc)->format('Y-m-d H:i:s');
    }
    if ($dateTo !== '') {
        $sql .= ' AND '.$dateColumn.($dateField === 'cmr' ? '<=?' : '<?');
        $args[] = $dateField === 'cmr' ? $dateTo : (new DateTimeImmutable($dateTo.' 00:00:00', $tz))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
    }
    if ($dateFrom !== '' || $dateTo !== '') {
        $fieldLabel = $dateField === 'loaded' ? t('loaded_at') : ($dateField === 'created' ? t('created_at') : t('cmr_date'));
        $activeFilterLabel = $fieldLabel.' · '.($dateFrom ?: '…').' – '.($dateTo ?: '…');
    }
}
// PERF-08: an exact match outside the date window or the status filter finds nothing; then the text search runs as
// before, so the result is never smaller than it was
if ($searchClause !== $likeClause) {
    $probe = db()->prepare('SELECT 1 FROM shipments s'.substr($sql, strlen($shipmentsSelect)).' LIMIT 1');
    $probe->execute($args);
    if ($probe->fetchColumn() === false) {
        $sql = substr($sql, 0, strlen($shipmentsSelect.$baseWindow)).$likeClause.substr($sql, strlen($shipmentsSelect.$baseWindow.$searchClause));
        $args = array_merge($likeArgs, array_slice($args, count($searchArgs)));
    }
}
$exporting = isset($_GET['export']);
$perPage = 50;
$totalRows = 0;
$totalPages = 1;
// RX-05: the export needs no page count and writes each row as it is fetched. pdo_mysql buffers the result on the
// client (buffered queries), so memory still grows with the number of rows; the date filter (default 90 days) bounds it
if (!$exporting) {
    $countSql = 'SELECT COUNT(*) FROM shipments s'.substr($sql, strlen($shipmentsSelect));
    $countSt = db()->prepare($countSql);
    $countSt->execute($args);
    $totalRows = (int)$countSt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
}
$pageNumber = max(1, to_int($_GET['page'] ?? 1));
$pageNumber = min($pageNumber, $totalPages);
$paginationParams = ['q' => $q,'status' => $status,'period' => $period,'date_field' => $dateField,'from' => $dateFrom,'to' => $dateTo];
$sql .= ' ORDER BY s.printed_at DESC';
if (!$exporting) {
    $sql .= ' LIMIT '.$perPage.' OFFSET '.(($pageNumber - 1) * $perPage);
}
if ($exporting) {
    require_perm('shipments.export');
}
$st = db()->prepare($sql);
$st->execute($args);
if ($exporting) {
    header('Content-Type:text/csv; charset=utf-8');
    header('Content-Disposition:attachment; filename="shipments-export.csv"');
    $out = output_stream();
    csv_export_begin($out);
    csv_export_row($out, ['SH',t('th_customer'),'CRN',t('th_cmr'),t('th_loading'),t('th_pallets'),t('qty'),t('loading_carrier'),t('th_date'),t('loaded_at')]);
    foreach ($st as $r) {
        $carrier = to_arr($r)['loading_status'] === 'Loaded' && trim(to_str(to_arr($r)['loaded_carrier'] ?? '')) !== '' ? to_arr($r)['loaded_carrier'] : (to_arr($r)['planned_carrier'] ?: t('to_define'));
        $values = [to_arr($r)['sh'],to_arr($r)['company'],to_arr($r)['crns'],t('status_'.strtolower(to_str(to_arr($r)['cmr_status']))),t('status_'.strtolower(to_str(to_arr($r)['loading_status']))),to_str(to_arr($r)['pallets']),qty_label(to_int(to_arr($r)['ctn'])),$carrier,to_str(to_arr($r)['cmr_date']),fmt_local(to_str_or_null(to_arr($r)['loaded_at'] ?? null))];
        csv_export_row($out, $values);
    }
    exit;
}
$rows = fetch_rows($st);
page_header(t('shipments'));
?><form class="searchbar" id="shipments-filterbar" method="get" action="index.php"><input type="hidden" name="p" value="shipments"><input type="hidden" name="page" value="1"><?php if ($period !== ''):?><input type="hidden" name="period" value="<?=h($period)?>"><?php endif;?>
<label class="f-q"><?=h(t('search'))?><input id="shipment-search" name="q" value="<?=h($q)?>" placeholder="<?=h(t('shipment_search_placeholder'))?>"></label>
<label class="f-status"><?=h(t('status'))?><select id="shipment-status" name="status"><option value=""><?=h(t('all_statuses'))?></option><?php foreach (['Printed','Cancelled','Pending','Loaded'] as $x):?><option value="<?=$x?>" <?=$status === $x ? 'selected' : ''?>><?=h(t('status_'.strtolower($x)))?></option><?php endforeach;?></select></label>
<label><?=h(t('date_field'))?><select name="date_field"><option value="cmr" <?=$dateField === 'cmr' ? 'selected' : ''?>><?=h(t('cmr_date'))?></option><option value="created" <?=$dateField === 'created' ? 'selected' : ''?>><?=h(t('created_at'))?></option><option value="loaded" <?=$dateField === 'loaded' ? 'selected' : ''?>><?=h(t('loaded_at'))?></option></select></label>
<label><?=h(t('date_from'))?><input type="date" name="from" value="<?=h($dateFrom)?>"></label>
<label><?=h(t('date_to'))?><input type="date" name="to" value="<?=h($dateTo)?>"></label>
<button class="btn-secondary f-btn"><?=h(t('search'))?></button>
</form>
<?php if ($activeFilterLabel !== ''):?><p class="active-shipment-filter"><strong><?=h($activeFilterLabel)?></strong> · <a href="<?=h(app_url('shipments'))?>"><?=h(t('clear_filters'))?></a></p><?php endif;?>
<?php if ($usingDefaultWindow):?><p class="muted shipments-default-window-notice"><?=h(t('shipments_default_window_notice', ['days' => (string)$reprintSearchDays]))?></p><?php endif;?>
<?php /* 2.9.0: the CMRs of the printed shipments on this page in one PDF */ $multiCmr = array_slice(array_values(array_map(static fn ($r): string => to_str(to_arr($r)['sh']), array_filter($rows, static fn ($r): bool => to_arr($r)['cmr_status'] === 'Printed'))), 0, CMR_MULTI_MAX); ?>
<?php if (can('shipments.export') || ($multiCmr && can('shipments.print')) || (can('shipments.templates') && shipment_templates_ready())):?><div class="shipments-list-actions"><?php if (can('shipments.templates') && shipment_templates_ready()):?><a class="btn btn-secondary" href="<?=h(app_url('shipment-templates'))?>"><?=h(t('shipment_templates'))?></a> <?php endif;?><?php if (can('shipments.export')):?><a class="btn btn-secondary" href="<?=h(app_url('shipments', ['q' => $q,'status' => $status,'date_field' => $dateField,'from' => $dateFrom,'to' => $dateTo,'period' => $period,'export' => 1]))?>"><?=h(t('export_csv'))?></a><?php endif;?><?php if ($multiCmr && can('shipments.print')):?> <form class="inline-form" method="post" action="<?=h(app_url('pdf-cmr-multi'))?>" target="_blank"><?=csrf_field()?><input type="hidden" name="sh" value="<?=h(implode(',', $multiCmr))?>"><button class="btn btn-secondary"><?=h(t('cmr_multi_print', ['n' => (string)count($multiCmr)]))?></button></form><?php endif;?></div><?php endif;?>
<div id="shipments-page" data-loading="<?=h(t('loading'))?>" data-request-failed="<?=h(t('request_failed'))?>" data-correct="<?=h(t('correct'))?>" data-history="<?=h(t('history_link'))?>" data-summary-reprint="<?=h(t('confirm_reprint_details', ['sh' => '{sh}','customer' => '{customer}','pallets' => '{pallets}']))?>" data-summary-cancel="<?=h(t('confirm_cancel_details', ['sh' => '{sh}','customer' => '{customer}','pallets' => '{pallets}']))?>">
<div class="tablewrap shipments-table-wrap"><table class="grid shipments-table"><caption class="sr-only"><?=h(t('shipments'))?></caption><thead><tr>
<th><?=h(t('th_sh_rev'))?></th><th><?=h(t('th_customer'))?></th><th><?=h(t('th_reference'))?></th><th><?=h(t('status'))?></th><th title="<?=h(t('th_pallets').' · '.t('th_qty'))?>"><?=h(t('pallets_qty_short'))?></th><th><?=h(t('th_date'))?></th><th class="col-actions"><?=h(t('actions'))?></th>
</tr></thead><tbody>
<?php foreach ($rows as $r):$referenceItems = array_values(array_filter(array_map('trim', explode(', ', to_str($r['crns'])))));?><tr class="<?=$r['cmr_status'] === 'Cancelled' ? 'inactive' : ''?>">
<td data-label="SH"><span class="sh-cell"><a class="sh-link" href="<?=h(app_url('detail', ['sh' => $r['sh']]))?>"><b><?=h($r['sh'])?></b></a> <span class="muted shipment-revision">Rev <?=h(to_str($r['rev']))?></span></span></td>
<td class="shipment-customer" data-label="<?=h(t('th_customer'))?>"><span class="shipment-customer-name"><?=h($r['company'])?></span><small class="muted"><?=h($r['country_iso'])?></small></td>
<td data-label="<?=h(t('th_reference'))?>" class="small shipment-reference"><div class="shipment-ref-list"><?php foreach ($referenceItems as $reference):?><span><?=h($reference)?></span><?php endforeach;?></div></td>
<td data-label="<?=h(t('status'))?>"><div class="shipment-status-stack"><?php if ($r['cmr_status'] === 'Cancelled'):?><span class="pill cancelled"><?=h(t('status_cancelled'))?></span><?php else:?><span class="pill <?=strtolower(to_str($r['cmr_status']))?>"><?=h(t('status_'.strtolower(to_str($r['cmr_status']))))?></span><span class="pill <?=strtolower(to_str($r['loading_status']))?>"><?=h(t('status_'.strtolower(to_str($r['loading_status']))))?></span><?php if (to_str($r['delivery_status'] ?? 'not_delivered') !== 'not_delivered'):?><span class="pill delivery-<?=h(to_str($r['delivery_status']))?>"><?=h(t('delivery_status_'.to_str($r['delivery_status'])))?></span><?php endif;?><?php endif;?></div></td>
<td data-label="<?=h(t('th_pallets'))?> · <?=h(t('th_qty'))?>" class="shipment-quantity"><div class="shipment-qty-inline"><strong><?=h(to_str($r['pallets']))?></strong><span>·</span><span><?=h(qty_label(to_int($r['ctn'])))?></span></div></td>
<td data-label="<?=h(t('th_date'))?>" class="shipment-date"><div class="shipment-date-stack"><span><?=h($r['cmr_date'] ? date_text('d-m-Y', to_str($r['cmr_date'])) : '—')?></span><small class="muted date-cell"><?=h(fmt_local(to_str_or_null($r['printed_at'])))?></small><?php if (!empty($r['loaded_at'])):?><small class="muted date-cell loaded-cell"><span><?=h(t('loaded_at'))?>:</span> <span class="nowrap-date"><?=h(fmt_local(to_str_or_null($r['loaded_at'])))?></span></small><?php endif;?></div></td>
<td data-label="<?=h(t('actions'))?>" class="shipment-actions-cell"><div class="shipment-actionbar">
<?php if ($r['cmr_status'] === 'Printed' && $r['loading_status'] !== 'Loaded' && can('shipments.correct')):?><button type="button" class="btn btn-secondary btn-sm" data-shipment-dialog="correct" data-sh="<?=h($r['sh'])?>" data-url="<?=h(app_url('new', ['edit' => $r['sh'],'partial' => 1]))?>"><?=h(t('correct'))?></button><?php endif;?>
<details class="shipment-more"><summary class="icon-btn" aria-label="<?=h(t('more_actions'))?>" title="<?=h(t('more_actions'))?>">⋯</summary><div class="shipment-more-menu">
<?php if ($r['cmr_status'] === 'Printed' && can('shipments.print')):?><button type="button" class="btn btn-secondary btn-sm" data-shipment-dialog="reprint" data-sh="<?=h($r['sh'])?>" data-company="<?=h($r['company'])?>" data-pallets="<?=h(to_str($r['pallets']))?>"><?=h(t('reprint_action'))?></button><?php endif;?>
<?php if (can('history.view')):?><button type="button" class="btn btn-secondary btn-sm" data-shipment-dialog="history" data-sh="<?=h($r['sh'])?>" data-url="<?=h(app_url('history', ['sh' => $r['sh'],'partial' => 1]))?>"><?=h(t('history_link'))?></button><?php endif;?>
<?php if ($r['cmr_status'] === 'Printed' && can('shipments.cancel') && ($r['loading_status'] !== 'Loaded' || $u['role'] === 'admin')):?><button type="button" class="btn btn-danger btn-sm" data-shipment-dialog="cancel" data-sh="<?=h($r['sh'])?>" data-company="<?=h($r['company'])?>" data-pallets="<?=h(to_str($r['pallets']))?>"><?=h(t('cancel'))?></button><?php endif;?>
</div></details>
</div></td></tr>
<?php endforeach;?><?php if (!$rows):?><tr><td colspan="7"><?=h(t('no_records'))?></td></tr><?php endif;?></tbody></table></div>
<?php if ($totalPages > 1):?><nav class="pagination" aria-label="<?=h(t('pagination'))?>"><span><?=h(t('page_number'))?> <?=$pageNumber?> / <?=$totalPages?> · <?=$totalRows?> <?=h(t('records'))?></span><div><?php if ($pageNumber > 1):?><a class="btn btn-secondary btn-sm" href="<?=h(app_url('shipments', array_merge($paginationParams, ['page' => 1])))?>">«</a><a class="btn btn-secondary btn-sm" href="<?=h(app_url('shipments', array_merge($paginationParams, ['page' => $pageNumber - 1])))?>">‹</a><?php endif;?><?php for ($p = max(1, $pageNumber - 2);$p <= min($totalPages, $pageNumber + 2);$p++):?><a class="btn <?=$p === $pageNumber ? 'primary' : 'btn-secondary'?> btn-sm" href="<?=h(app_url('shipments', array_merge($paginationParams, ['page' => $p])))?>" <?=$p === $pageNumber ? 'aria-current="page"' : ''?>><?=$p?></a><?php endfor;?><?php if ($pageNumber < $totalPages):?><a class="btn btn-secondary btn-sm" href="<?=h(app_url('shipments', array_merge($paginationParams, ['page' => $pageNumber + 1])))?>">›</a><a class="btn btn-secondary btn-sm" href="<?=h(app_url('shipments', array_merge($paginationParams, ['page' => $totalPages])))?>">»</a><?php endif;?></div></nav><?php endif;?>

<dialog class="shipment-dialog shipment-correction" id="shipment-correct-dialog"><div class="dialog-head"><h2><?=h(t('correct'))?></h2><button type="button" data-dialog-close aria-label="<?=h(t('close'))?>">×</button></div><div class="dialog-content" id="shipment-correct-content"><p class="muted"><?=h(t('select_shipment'))?></p></div></dialog>
<dialog class="shipment-dialog shipment-history-dialog" id="shipment-history-dialog"><div class="dialog-head"><h2><?=h(t('history_link'))?></h2><button type="button" data-dialog-close aria-label="<?=h(t('close'))?>">×</button></div><div class="dialog-content" id="shipment-history-content"></div></dialog>
<dialog class="shipment-dialog" id="shipment-reprint-dialog"><div class="dialog-head"><h2><?=h(t('reprint_action'))?></h2><button type="button" data-dialog-close aria-label="<?=h(t('close'))?>">×</button></div><form method="post" class="dialog-form" data-shipment-action><?=csrf_field()?><input type="hidden" name="ajax" value="1"><input type="hidden" name="action" value="reprint"><input type="hidden" name="sh"><p data-shipment-summary></p><label><?=h(t('reprint_document'))?><select name="kind" required><option value="cmr">CMR</option><?php if (license_feature('labels')):?><option value="labels"><?=h(t('print_labels'))?></option><option value="both"><?=h(t('both'))?></option><?php endif;?></select></label><label><?=h(t('reprint_reason'))?><textarea name="reason" required minlength="3" maxlength="500"></textarea></label><p class="dialog-error" role="alert" hidden></p><button class="primary"><?=h(t('continue'))?></button></form></dialog>
<dialog class="shipment-dialog" id="shipment-cancel-dialog"><div class="dialog-head"><h2><?=h(t('cancel'))?></h2><button type="button" data-dialog-close aria-label="<?=h(t('close'))?>">×</button></div><form method="post" class="dialog-form" data-shipment-action><?=csrf_field()?><input type="hidden" name="ajax" value="1"><input type="hidden" name="action" value="cancel"><input type="hidden" name="sh"><p data-shipment-summary></p><label><?=h(t('cancel_reason'))?><textarea name="reason" required minlength="3" maxlength="500"></textarea></label><p class="dialog-error" role="alert" hidden></p><button class="btn-danger-solid"><?=h(t('confirm_cancel'))?></button></form></dialog>
</div>
<script src="<?=h(asset_url('assets/shipment-form.js'))?>" defer></script>
<script src="<?=h(asset_url('assets/shipments.js'))?>" defer></script>
<?php page_footer();?>
