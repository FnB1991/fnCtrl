<?php
declare(strict_types=1);
// v1.9.0 phase 2: fnCtrl Analytics. The route itself is already gated twice before this file ever loads
// (public/index.php checks license_feature('analytics') and require_perm('reports.view')), and can()
// checks the licence again independently of role/permission -- so by the time execution reaches this
// line, access is already confirmed both by permission and by licence, for every entry point including a
// direct URL hit. require_perm() below is defense-in-depth, not the only gate.
$u = require_perm('reports.view');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'save_filter') {
            require_perm('reports.view');
            $raw = $_POST['filters'] ?? [];
            if (!is_array($raw)) {
                throw new RuntimeException(t('err_report_filter_name'));
            }
            report_saved_filter_save((int)$u['id'], (string)($_POST['filter_name'] ?? ''), report_filters_normalize($raw));
            flash('ok', t('report_filter_saved'));
        } elseif ($action === 'delete_filter') {
            require_perm('reports.view');
            report_saved_filter_delete((int)$u['id'], (int)($_POST['filter_id'] ?? 0));
            flash('ok', t('report_filter_deleted'));
        } else {
            throw new RuntimeException(t('err_invalid_action'));
        }
    } catch (Throwable $e) {
        flash('error', user_error_message($e, 'reports'));
    }
    redirect(app_url('reports'));
}

// A saved filter can be loaded via ?load_filter=ID (strictly scoped to the current user -- see
// report_saved_filter_get()); its stored JSON is normalized exactly like any other input before use.
$rawFilters = $_GET;
if (isset($_GET['load_filter'])) {
    $loaded = report_saved_filter_get((int)$u['id'], (int)$_GET['load_filter']);
    if ($loaded) {
        $decoded = json_decode((string)$loaded['filters'], true);
        if (is_array($decoded)) {
            $rawFilters = $decoded;
        }
    }
}
$f = report_filters_normalize($rawFilters);
$compare = report_compare($f);
$lead = report_lead_time($f);

if (isset($_GET['export'])) {
    require_perm('reports.export');
    report_csv_export($f, $compare);
}

$customers = pdo_query(db(), "SELECT id,company FROM customers WHERE active=1 ORDER BY company LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
$carriers = pdo_query(db(), "SELECT name FROM carriers WHERE active=1 ORDER BY name LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
$savedFilters = report_saved_filters((int)$u['id']);
// Phase 3: report_pct_label()/report_pct_class() live in app/core/reports.php so this view and the
// Dashboard's period-comparison panel share one formatting rule instead of two copies.
$pctLabel = static fn (?float $pct, int $current): string => report_pct_label($pct, $current);
$pctClass = static fn (?float $pct): string => report_pct_class($pct);

page_header(t('admin_reports'));
?>
<form class="searchbar" id="reports-filterbar" method="get" action="index.php">
<input type="hidden" name="p" value="reports">
<label><?=h(t('date_from'))?><input type="date" name="from" value="<?=h($f['from'])?>"></label>
<label><?=h(t('date_to'))?><input type="date" name="to" value="<?=h($f['to'])?>"></label>
<label><?=h(t('report_date_field'))?><select name="date_field">
  <option value="cmr" <?=$f['date_field'] === 'cmr' ? 'selected' : ''?>><?=h(t('cmr_date'))?></option>
  <option value="printed" <?=$f['date_field'] === 'printed' ? 'selected' : ''?>><?=h(t('created_at'))?></option>
  <option value="loaded" <?=$f['date_field'] === 'loaded' ? 'selected' : ''?>><?=h(t('loaded_at'))?></option>
</select></label>
<label><?=h(t('th_customer'))?><select name="customer_id">
  <option value=""><?=h(t('report_customer_all'))?></option>
  <?php foreach ($customers as $c):?><option value="<?=(int)$c['id']?>" <?=$f['customer_id'] === (int)$c['id'] ? 'selected' : ''?>><?=h($c['company'])?></option><?php endforeach;?>
</select></label>
<label><?=h(t('loading_carrier'))?><select name="carrier">
  <option value=""><?=h(t('report_carrier_all'))?></option>
  <?php foreach ($carriers as $c):?><option value="<?=h($c['name'])?>" <?=$f['carrier'] === $c['name'] ? 'selected' : ''?>><?=h($c['name'])?></option><?php endforeach;?>
</select></label>
<label><?=h(t('report_carrier_field_loaded'))?><select name="carrier_field">
  <option value="loaded" <?=$f['carrier_field'] === 'loaded' ? 'selected' : ''?>><?=h(t('report_carrier_field_loaded'))?></option>
  <option value="planned" <?=$f['carrier_field'] === 'planned' ? 'selected' : ''?>><?=h(t('report_carrier_field_planned'))?></option>
</select></label>
<label><?=h(t('status'))?><select name="status">
  <option value=""><?=h(t('all_statuses'))?></option>
  <?php foreach (['Printed','Cancelled','Pending','Partial','Loaded'] as $s):?><option value="<?=$s?>" <?=$f['status'] === $s ? 'selected' : ''?>><?=h(t('status_'.strtolower($s)))?></option><?php endforeach;?>
</select></label>
<label><?=h(t('report_group_by'))?><select name="group_by">
  <option value="" <?=$f['group_by'] === '' ? 'selected' : ''?>><?=h(t('report_group_none'))?></option>
  <option value="customer" <?=$f['group_by'] === 'customer' ? 'selected' : ''?>><?=h(t('report_group_customer'))?></option>
  <option value="carrier" <?=$f['group_by'] === 'carrier' ? 'selected' : ''?>><?=h(t('report_group_carrier'))?></option>
</select></label>
<button class="btn-secondary f-btn"><?=h(t('report_apply_filter'))?></button>
</form>

<div class="actions report-filter-actions">
<?php if (can('reports.export')):?><a class="btn btn-secondary" href="<?=h(app_url('reports', array_merge($rawFilters, ['export' => 1])))?>"><?=h(t('export_csv'))?></a><?php endif;?>
<form method="post" action="<?=h(app_url('reports'))?>" class="report-save-filter">
<?=csrf_field()?><input type="hidden" name="action" value="save_filter">
<?php foreach ($f as $k => $v):?><input type="hidden" name="filters[<?=h($k)?>]" value="<?=h((string)$v)?>"><?php endforeach;?>
<input type="text" name="filter_name" maxlength="80" placeholder="<?=h(t('report_filter_name_placeholder'))?>" aria-label="<?=h(t('report_filter_name_placeholder'))?>" required>
<button class="btn btn-secondary btn-sm"><?=h(t('report_save_filter'))?></button>
</form>
</div>

<?php if ($savedFilters):?><p class="muted"><strong><?=h(t('report_saved_filters'))?>:</strong>
<?php foreach ($savedFilters as $sf):?>
<a class="btn btn-secondary btn-sm" href="<?=h(app_url('reports', ['load_filter' => $sf['id']]))?>"><?=h($sf['name'])?></a>
<form method="post" action="<?=h(app_url('reports'))?>" class="report-saved-filter-delete"><?=csrf_field()?><input type="hidden" name="action" value="delete_filter"><input type="hidden" name="filter_id" value="<?=(int)$sf['id']?>"><button class="btn btn-sm report-filter-delete" title="<?=h(t('delete'))?>">×</button></form>
<?php endforeach;?></p><?php endif;?>

<section class="dashboard-kpis dashboard-compact-kpis">
<div class="stat"><strong><?=$compare['shipments']['current']?></strong><span><?=h(t('report_total_shipments'))?></span>
 <small class="dashboard-pallet-count <?=$pctClass($compare['shipments']['pct'])?>"><?=h($pctLabel($compare['shipments']['pct'], $compare['shipments']['current']))?> <?=h(t('report_vs_previous_period'))?></small></div>
<div class="stat"><strong><?=$compare['pallets']['current']?></strong><span><?=h(t('report_total_pallets'))?></span>
 <small class="dashboard-pallet-count <?=$pctClass($compare['pallets']['pct'])?>"><?=h($pctLabel($compare['pallets']['pct'], $compare['pallets']['current']))?> <?=h(t('report_vs_previous_period'))?></small></div>
</section>
<p class="muted"><?=h(t('report_period'))?>: <strong><?=h($f['from'])?> – <?=h($f['to'])?></strong> · <?=h(t('report_previous_period'))?>: <?=h($compare['previous_period']['from'])?> – <?=h($compare['previous_period']['to'])?></p>

<section class="card">
<h2><?=h(t('report_status_breakdown'))?></h2>
<div class="tablewrap"><table class="grid report-compact-table"><thead><tr><th><?=h(t('status'))?></th><th class="num"><?=h(t('dashboard_shipments'))?></th></tr></thead><tbody>
<?php foreach ($compare['current']['by_status'] as $status => $n):?><tr><td><?=h(t('status_'.strtolower($status)))?></td><td class="num"><?=$n?></td></tr><?php endforeach;?>
</tbody></table></div>
<p class="muted small"><?=h(t('report_status_formula', ['printed' => t('status_printed'),'pending' => t('status_pending'),'partial' => t('status_partial'),'loaded' => t('status_loaded'),'cancelled' => t('status_cancelled'),'share' => t('report_share')]))?></p>
</section>

<section class="card report-lead-time">
<h2><?=h(t('report_lead_time_title'))?></h2>
<?php if ($lead['n'] === 0):?><p class="muted"><?=h(t('report_lead_time_none'))?></p><?php else:?>
<div class="tablewrap"><table class="grid report-compact-table"><tbody>
<tr><th scope="row"><?=h(t('report_lead_time_median'))?></th><td class="num"><?=h(report_duration_label($lead['median']))?></td></tr>
<tr><th scope="row"><?=h(t('report_lead_time_avg'))?></th><td class="num"><?=h(report_duration_label($lead['avg']))?></td></tr>
<tr><th scope="row"><?=h(t('report_lead_time_24h'))?></th><td class="num"><?=h(number_format((float)$lead['within_24h_pct'], 1, '.', ','))?>%</td></tr>
</tbody></table></div>
<p class="muted small"><?=h(t('report_lead_time_note', ['n' => (string)$lead['n']]))?></p>
<?php endif;?>
</section>

<?php if ($f['group_by'] !== ''):?>
<section class="card">
<h2><?=h(t('report_group_results'))?></h2>
<?php if (!$compare['current']['groups']):?><p class="muted"><?=h(t('report_no_results'))?></p><?php else:?>
<div class="tablewrap"><table class="grid report-compact-table"><thead><tr><th><?=h($f['group_by'] === 'customer' ? t('th_customer') : t('loading_carrier'))?></th><th class="num"><?=h(t('dashboard_shipments'))?></th><th class="num"><?=h(t('th_pallets'))?></th><th class="num"><?=h(t('report_share'))?></th></tr></thead><tbody>
<?php foreach ($compare['current']['groups'] as $g):?><tr><td><?=h($g['label'])?></td><td class="num"><?=(int)$g['n']?></td><td class="num"><?=(int)$g['pallets']?></td><td class="num"><?=h(number_format((float)$g['share_pct'], 1, '.', ','))?>%</td></tr><?php endforeach;?>
</tbody></table></div>
<?php endif;?>
</section>
<?php endif;?>
<?php page_footer();?>
