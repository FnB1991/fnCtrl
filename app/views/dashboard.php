<?php
declare(strict_types=1);
$u = require_perm('dashboard.view');
$pdo = db();
// the phase 3 (v1.9.0) period-comparison block was moved out of the Dashboard and into its own
// top-level Analytics page. The Dashboard goes back to showing only what needs attention today.
$tz = app_timezone();
$utc = new DateTimeZone('UTC');
$today = new DateTimeImmutable('today', $tz);
$tomorrow = $today->modify('+1 day');
$monthStart = $today->modify('first day of this month');
$utcValue = static fn (DateTimeImmutable $d): string => $d->setTimezone($utc)->format('Y-m-d H:i:s');
$countRange = static function (string $sql, DateTimeImmutable $a, DateTimeImmutable $b) use ($pdo, $utcValue): int {
    $q = $pdo->prepare($sql);
    $q->execute([$utcValue($a),$utcValue($b)]);
    return(int)$q->fetchColumn();
};
// RX-06: one query for the month (count and pallets, with today's share), one for the open statuses
$rangeQ = $pdo->prepare('SELECT COUNT(*) month_n,COALESCE(SUM(pallets),0) month_p,COALESCE(SUM(CASE WHEN printed_at>=? THEN 1 ELSE 0 END),0) today_n,COALESCE(SUM(CASE WHEN printed_at>=? THEN pallets ELSE 0 END),0) today_p FROM shipments WHERE printed_at>=? AND printed_at<?');
$rangeQ->execute([$utcValue($today),$utcValue($today),$utcValue($monthStart),$utcValue($tomorrow)]);
$range = $rangeQ->fetch(PDO::FETCH_ASSOC) ?: [];
$createdToday = to_int($range['today_n'] ?? 0);
$palletsToday = to_int($range['today_p'] ?? 0);
$createdMonth = to_int($range['month_n'] ?? 0);
$palletsMonth = to_int($range['month_p'] ?? 0);
$statusCounts = ['Pending' => 0,'Partial' => 0];
foreach (fetch_rows(pdo_query($pdo, "SELECT loading_status,COUNT(*) n FROM shipments WHERE cmr_status='Printed' AND loading_status IN ('Pending','Partial') GROUP BY loading_status")) as $r) {
    $statusCounts[to_str($r['loading_status'])] = to_int($r['n']);
}
$pending = $statusCounts['Pending'];
$partial = $statusCounts['Partial'];
$loadedToday = $countRange("SELECT COUNT(*) FROM shipments WHERE cmr_status='Printed' AND loading_status='Loaded' AND loaded_at>=? AND loaded_at<?", $today, $tomorrow);
// "overdue" starts after stale_pending_days (Settings, default 2); the count is the real total, the list shows the oldest 30
$staleDays = stale_pending_days();
$overdueQ = $pdo->prepare("SELECT sh,company,TIMESTAMPDIFF(DAY,printed_at,UTC_TIMESTAMP()) days_pending FROM shipments WHERE cmr_status='Printed' AND loading_status='Pending' AND printed_at<UTC_TIMESTAMP()-INTERVAL ? DAY ORDER BY printed_at ASC LIMIT 30");
$overdueQ->execute([$staleDays]);
$overdue = fetch_rows($overdueQ);
$overdueCountQ = $pdo->prepare("SELECT COUNT(*) FROM shipments WHERE cmr_status='Printed' AND loading_status='Pending' AND printed_at<UTC_TIMESTAMP()-INTERVAL ? DAY");
$overdueCountQ->execute([$staleDays]);
$overdueCount = (int)$overdueCountQ->fetchColumn();
// 2.12.1 (PERF-05): the two 90-day rankings read every shipment of the window; they are computed at most once every
// FN_DASHBOARD_TOP_CACHE_SECONDS per installation instead of on every Dashboard view (the counters above stay live)
$ranking = fn_cache_get('dashboard_top', FN_DASHBOARD_TOP_CACHE_SECONDS);
if (!is_array($ranking) || !is_array($ranking['customers'] ?? null) || !is_array($ranking['carriers'] ?? null)) {
    $customers = fetch_rows(pdo_query($pdo, "SELECT company,COUNT(*) shipments,COALESCE(SUM(pallets),0) pallets FROM shipments WHERE printed_at>=UTC_TIMESTAMP()-INTERVAL 90 DAY AND cmr_status<>'Cancelled' GROUP BY company ORDER BY shipments DESC,pallets DESC,company LIMIT 5"));
    $carriers = fetch_rows(pdo_query($pdo, "SELECT carrier,COUNT(*) shipments,COALESCE(SUM(pallets),0) pallets FROM (SELECT CASE WHEN loading_status='Loaded' THEN NULLIF(TRIM(loaded_carrier),'') ELSE NULLIF(TRIM(planned_carrier),'') END carrier,pallets FROM shipments WHERE printed_at>=UTC_TIMESTAMP()-INTERVAL 90 DAY AND cmr_status<>'Cancelled') x WHERE carrier IS NOT NULL AND carrier<>'' GROUP BY carrier ORDER BY shipments DESC,pallets DESC,carrier LIMIT 5"));
    $ranking = ['customers' => $customers,'carriers' => $carriers];
    fn_cache_put('dashboard_top', $ranking);
}
/** @var list<array<string,mixed>> $customers */
$customers = array_values(array_filter(to_arr($ranking['customers']), 'is_array'));
/** @var list<array<string,mixed>> $carriers */
$carriers = array_values(array_filter(to_arr($ranking['carriers']), 'is_array'));
$chartStart = $today->modify('-13 days');
$startUtc = $utcValue($chartStart);
$q = $pdo->prepare('SELECT printed_at,loaded_at FROM shipments WHERE printed_at>=? OR loaded_at>=?');
$q->execute([$startUtc,$startUtc]);
$chart = [];
for ($d = $chartStart;$d <= $today;$d = $d->modify('+1 day')) {
    $chart[$d->format('Y-m-d')] = ['created' => 0,'loaded' => 0,'label' => $d->format('d/m')];
}foreach (fetch_rows($q) as $r) {
    foreach (['printed_at' => 'created','loaded_at' => 'loaded'] as $field => $kind) {
        if (!$r[$field]) {
            continue;
        }$key = (new DateTimeImmutable(to_str($r[$field]), $utc))->setTimezone($tz)->format('Y-m-d');
        if (isset($chart[$key])) {
            $chart[$key][$kind]++;
        }
    }
}
$max = 1;
foreach ($chart as $d) {
    $max = max($max, $d['created'], $d['loaded']);
}$step = (int)ceil(max(1, $max) / 4);
$top = $step * 4;
$chartMobile = array_slice($chart, -7, null, true);
$recent = fetch_rows(pdo_query($pdo, 'SELECT sh,company,cmr_status,loading_status,pallets,ctn FROM shipments ORDER BY printed_at DESC LIMIT 5'));
page_header(t('welcome'));
?>
<section class="dashboard-kpis dashboard-compact-kpis">
<a class="stat dashboard-pending" href="<?=h(app_url('loading'))?>"><strong><?=$pending?></strong><span><?=h(t('pending'))?></span><?php if ($overdueCount):?><small class="dashboard-pallet-count dashboard-overdue-badge" data-scroll-target="dashboard-overdue-list"><?=$overdueCount?> <?=h(t('dashboard_overdue_badge'))?></small><?php else:?><small class="dashboard-pallet-count">&nbsp;</small><?php endif;?></a>
<a class="stat" href="<?=h(app_url('shipments', ['period' => 'loaded_today']))?>"><strong><?=$loadedToday?></strong><span><?=h(t('loaded_today'))?></span><small class="dashboard-pallet-count">&nbsp;</small></a>
<a class="stat" href="<?=h(app_url('shipments', ['period' => 'created_today']))?>"><strong><?=$createdToday?></strong><span><?=h(t('dashboard_created_today'))?></span><small class="dashboard-pallet-count"><?=$palletsToday?> <?=h(t($palletsToday === 1 ? 'pallet_unit_one' : 'pallet_unit_many'))?></small></a>
<a class="stat" href="<?=h(app_url('shipments', ['period' => 'created_month']))?>"><strong><?=$createdMonth?></strong><span><?=h(t('dashboard_this_month'))?></span><small class="dashboard-pallet-count"><?=$palletsMonth?> <?=h(t($palletsMonth === 1 ? 'pallet_unit_one' : 'pallet_unit_many'))?></small></a>
<?php if ($partial > 0):?><a class="stat" href="<?=h(app_url('shipments', ['period' => 'partial']))?>"><strong><?=$partial?></strong><span><?=h(t('partial_loading'))?></span><small class="dashboard-pallet-count">&nbsp;</small></a><?php endif;?></section>
<?php if ($overdue):?><section class="card dashboard-overdue" id="dashboard-overdue-list"><div class="dashboard-section-heading"><h2><?=h(t('dashboard_overdue_title_n', ['days' => (string)$staleDays]))?></h2><a href="<?=h(app_url('shipments', ['period' => 'overdue']))?>"><?=h(t('dashboard_view_all'))?><?=$overdueCount > count($overdue) ? ' ('.$overdueCount.')' : ''?></a></div><ul class="dashboard-overdue-list"><?php foreach ($overdue as $r):?><li><a href="<?=h(app_url('detail', ['sh' => $r['sh']]))?>"><?=h($r['sh'])?></a><span><?=h($r['company'])?></span><b><?=h(to_str($r['days_pending']))?> <?=h(t('dashboard_days_short'))?></b></li><?php endforeach;?></ul></section><?php endif;?>
<section class="card dashboard-chart"><h2><?=h(t('dashboard_activity_14_days'))?></h2><div class="chart-legend"><span><i class="created"></i><?=h(t('dashboard_created'))?></span><span><i class="loaded"></i><?=h(t('dashboard_loaded'))?></span></div><div class="dashboard-chart-scroll">
<svg class="dashboard-chart-wide" viewBox="0 0 840 230" role="img" aria-label="<?=h(t('dashboard_activity_14_days'))?>"><title><?=h(t('dashboard_activity_14_days'))?></title><?php for ($v = 0;$v <= $top;$v += $step):$y = 190 - (174 * $v / $top);?><line x1="0" y1="<?=$y?>" x2="840" y2="<?=$y?>" stroke="currentColor" opacity=".12"/><text x="2" y="<?=max(10, $y - 4)?>" font-size="10" fill="currentColor"><?=$v?></text><?php endfor;?><?php $i = 0;
foreach ($chart as $d):$x = $i * 60 + 30;
    $h1 = $d['created'] / $top * 174;
    $h2 = $d['loaded'] / $top * 174;?><rect x="<?=$x - 11?>" y="<?=190 - $h1?>" width="10" height="<?=$h1?>" rx="2" class="bar-created"/><rect x="<?=$x + 1?>" y="<?=190 - $h2?>" width="10" height="<?=$h2?>" rx="2" class="bar-loaded"/><text x="<?=$x?>" y="214" text-anchor="middle" font-size="10" fill="currentColor"><?=h($d['label'])?></text><?php $i++;endforeach;?></svg>
<svg class="dashboard-chart-mobile" viewBox="0 0 420 230" role="img" aria-label="<?=h(t('dashboard_activity_14_days'))?>"><?php for ($v = 0;$v <= $top;$v += $step):$y = 190 - (174 * $v / $top);?><line x1="0" y1="<?=$y?>" x2="420" y2="<?=$y?>" stroke="currentColor" opacity=".12"/><text x="2" y="<?=max(10, $y - 4)?>" font-size="11" fill="currentColor"><?=$v?></text><?php endfor;?><?php $i = 0;
foreach ($chartMobile as $d):$x = $i * 60 + 30;
    $h1 = $d['created'] / $top * 174;
    $h2 = $d['loaded'] / $top * 174;?><rect x="<?=$x - 11?>" y="<?=190 - $h1?>" width="10" height="<?=$h1?>" rx="2" class="bar-created"/><rect x="<?=$x + 1?>" y="<?=190 - $h2?>" width="10" height="<?=$h2?>" rx="2" class="bar-loaded"/><text x="<?=$x?>" y="214" text-anchor="middle" font-size="11" fill="currentColor"><?=h($d['label'])?></text><?php $i++;endforeach;?></svg>
</div><details class="chart-data"><summary><?=h(t('chart_show_data'))?></summary><div class="tablewrap"><table class="grid chart-data-table"><caption class="sr-only"><?=h(t('dashboard_activity_14_days'))?></caption><thead><tr><th scope="col"><?=h(t('th_date'))?></th><th scope="col"><?=h(t('dashboard_created'))?></th><th scope="col"><?=h(t('dashboard_loaded'))?></th></tr></thead><tbody><?php foreach ($chart as $day => $d):?><tr><th scope="row"><?=h($d['label'])?></th><td><?=(int)$d['created']?></td><td><?=(int)$d['loaded']?></td></tr><?php endforeach;?></tbody></table></div></details></section>
<?php if ($customers || $carriers):?><section class="dashboard-rankings"><?php foreach ([[$customers,'dashboard_top_customers','company'],[$carriers,'dashboard_top_carriers','carrier']] as [$list,$title,$name]):if (!$list) {
    continue;
}?><div class="card"><h2><?=h(t($title))?> <small><?=h(t('dashboard_last_3_months'))?></small></h2><div class="tablewrap"><table class="grid dashboard-ranking-table"><thead><tr><th><?=h(t($name === 'company' ? 'th_customer' : 'planned_carrier'))?></th><th><?=h(t('dashboard_shipments'))?></th><th><?=h(t('th_pallets'))?></th></tr></thead><tbody><?php foreach ($list as $r):?><tr><td><?=h($r[$name])?></td><td><?=h(to_str($r['shipments']))?></td><td><?=h(to_str($r['pallets']))?></td></tr><?php endforeach;?></tbody></table></div></div><?php endforeach;?></section><?php endif;?>
<section class="card dashboard-recent"><div class="dashboard-section-heading"><h2><?=h(t('recent_shipments'))?></h2><a href="<?=h(app_url('shipments'))?>"><?=h(t('dashboard_view_all'))?></a></div><?php if ($recent):?><ul class="dashboard-recent-list"><?php foreach ($recent as $r):$status = $r['cmr_status'] === 'Cancelled' ? 'cancelled' : strtolower(to_str($r['loading_status']));
    $palletCount = to_int($r['pallets']);?><li><a href="<?=h(app_url('detail', ['sh' => $r['sh']]))?>"><?=h($r['sh'])?></a><span class="pill <?=h($status)?>"><?=h(t('status_'.$status))?></span><span class="dashboard-recent-customer" title="<?=h($r['company'])?>"><?=h($r['company'])?></span><b><?=$palletCount?> <?=h(t($palletCount === 1 ? 'pallet_unit_one' : 'pallet_unit_many'))?> · <?=h(qty_label(to_int($r['ctn'])))?></b></li><?php endforeach;?></ul><?php endif;?></section>
<script src="<?=h(asset_url('assets/dashboard.js'))?>" defer></script>
<?php page_footer();?>
