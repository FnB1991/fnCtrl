<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/pages/reports.php';
/**
 * Set up by app/pages/reports.php (shared request setup, same scope):
 * @var array<mixed> $u
 */
// A saved filter can be loaded via ?load_filter=ID (strictly scoped to the current user -- see
// report_saved_filter_get()); its stored JSON is normalized exactly like any other input before use.
$rawFilters = $_GET;
if (isset($_GET['load_filter'])) {
    $loaded = report_saved_filter_get(to_int($u['id']), to_int($_GET['load_filter']));
    if ($loaded) {
        $decoded = json_decode(to_str($loaded['filters']), true);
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
$savedFilters = report_saved_filters(to_int($u['id']));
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
<?php foreach ($savedFilters as $sf):$sf = to_arr($sf);?>
<a class="btn btn-secondary btn-sm" href="<?=h(app_url('reports', ['load_filter' => $sf['id']]))?>"><?=h($sf['name'])?></a>
<form method="post" action="<?=h(app_url('reports'))?>" class="report-saved-filter-delete"><?=csrf_field()?><input type="hidden" name="action" value="delete_filter"><input type="hidden" name="filter_id" value="<?=to_int($sf['id'])?>"><button class="btn btn-sm report-filter-delete" title="<?=h(t('delete'))?>">×</button></form>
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
<tr><th scope="row"><?=h(t('report_lead_time_median'))?></th><td class="num"><?=h(report_duration_label(to_int_or_null($lead['median'])))?></td></tr>
<tr><th scope="row"><?=h(t('report_lead_time_avg'))?></th><td class="num"><?=h(report_duration_label(to_int_or_null($lead['avg'])))?></td></tr>
<tr><th scope="row"><?=h(t('report_lead_time_24h'))?></th><td class="num"><?=h(number_format(to_float($lead['within_24h_pct']), 1, '.', ','))?>%</td></tr>
</tbody></table></div>
<p class="muted small"><?=h(t('report_lead_time_note', ['n' => to_str($lead['n'])]))?></p>
<?php endif;?>
</section>

<?php if ($f['group_by'] !== ''):?>
<section class="card">
<h2><?=h(t('report_group_results'))?></h2>
<?php if (!$compare['current']['groups']):?><p class="muted"><?=h(t('report_no_results'))?></p><?php else:?>
<div class="tablewrap"><table class="grid report-compact-table"><thead><tr><th><?=h($f['group_by'] === 'customer' ? t('th_customer') : t('loading_carrier'))?></th><th class="num"><?=h(t('dashboard_shipments'))?></th><th class="num"><?=h(t('th_pallets'))?></th><th class="num"><?=h(t('report_share'))?></th></tr></thead><tbody>
<?php foreach ($compare['current']['groups'] as $g):?><tr><td><?=h(to_arr($g)['label'])?></td><td class="num"><?=to_int(to_arr($g)['n'])?></td><td class="num"><?=to_int(to_arr($g)['pallets'])?></td><td class="num"><?=h(number_format(to_float(to_arr($g)['share_pct']), 1, '.', ','))?>%</td></tr><?php endforeach;?>
</tbody></table></div>
<?php endif;?>
</section>
<?php endif;?>
<?php page_footer();?>
