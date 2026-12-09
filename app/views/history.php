<?php
declare(strict_types=1);
$u = require_perm('history.view');
$partial = to_str($_GET['partial'] ?? '') === '1';
$sh = trim(to_str($_GET['sh'] ?? ''));
$user = trim(to_str($_GET['user'] ?? ''));
$type = trim(to_str($_GET['type'] ?? ''));
$from = to_str($_GET['from'] ?? '');
$to = to_str($_GET['to'] ?? '');
// "hide session events" quick filter, default on (checkbox + hidden fallback so an unchecked box
// still submits hide_session=0 over GET). Never applied to the per-shipment partial dialog.
$hideSession = !$partial && to_str($_GET['hide_session'] ?? '1') === '1';
$sql = 'SELECT * FROM history WHERE 1=1';
$args = [];
if ($sh !== '') {
    $sql .= ' AND sh=?';
    $args[] = $sh;
}
/* the user filter takes a login or (part of) a person's name */
if ($user !== '') {
    $uq = db()->prepare("SELECT login FROM users WHERE login=? OR display_name LIKE ? ESCAPE '!'");
    $uq->execute([$user,sql_like_contains($user)]);
    $userLogins = array_values(array_unique(array_merge([$user], to_str_list($uq->fetchAll(PDO::FETCH_COLUMN)))));
    $sql .= ' AND user_login IN ('.implode(',', array_fill(0, count($userLogins), '?')).')';
    array_push($args, ...$userLogins);
}
if ($type !== '') {
    $sql .= ' AND event_type=?';
    $args[] = $type;
}
// the dates are days in the installation's time zone; ts is stored in UTC (BUG-02). Invalid dates are ignored.
if ($from !== '' && local_date_or_null($from) === null) {
    $from = '';
}if ($to !== '' && local_date_or_null($to) === null) {
    $to = '';
}
[$fromUtc,$toUtc] = local_day_range_utc($from, $to);
if ($fromUtc !== null) {
    $sql .= ' AND ts>=?';
    $args[] = $fromUtc;
}
if ($toUtc !== null) {
    $sql .= ' AND ts<?';
    $args[] = $toUtc;
}
if ($hideSession) {
    $sessionTypes = history_session_event_types();
    $sql .= ' AND event_type NOT IN ('.implode(',', array_fill(0, count($sessionTypes), '?')).')';
    array_push($args, ...$sessionTypes);
}
// real pagination instead of a silent LIMIT 1000 cutoff. The partial view (embedded in the
// per-shipment history dialog, see shipments.php) stays scoped to one SH and keeps a simple cap --
// it is never going to approach page-worthy volume and doesn't need pagination UI.
if ($partial) {
    $sql .= ' ORDER BY ts DESC,id DESC LIMIT 1000';
    $st = db()->prepare($sql);
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $totalRows = count($rows);
    $totalPages = 1;
    $pageNumber = 1;
} else {
    $countSt = db()->prepare('SELECT COUNT(*) FROM ('.$sql.') AS filtered_history');
    $countSt->execute($args);
    $totalRows = (int)$countSt->fetchColumn();
    $perPage = 50;
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    $pageNumber = max(1, to_int($_GET['page'] ?? 1));
    $pageNumber = min($pageNumber, $totalPages);
    $historyPaginationParams = ['sh' => $sh,'user' => $user,'type' => $type,'from' => $from,'to' => $to];
    $historyPaginationParams['hide_session'] = $hideSession ? '1' : '0';
    $sql .= ' ORDER BY ts DESC,id DESC LIMIT '.$perPage.' OFFSET '.(($pageNumber - 1) * $perPage);
    $st = db()->prepare($sql);
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
}

function history_mask_ip(?string $ip): string
{
    if (!$ip) {
        return '—';
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return preg_replace('/\.\d+$/', '.xxx', $ip) ?? $ip;
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        return substr($ip, 0, strrpos($ip, ':') + 1).'…';
    }
    return '—';
}
// event categories for the timeline's visual hierarchy (colour + icon) and the "hide session
// events" quick filter. Anything not listed as session/system falls back to "operational" -- the
// day-to-day shipment/customer/carrier events that make up most of the log.
// event names, details and before/after values are rendered in the user's language by app/core/history_text.php;
// the stored English text stays the audit record and is not shown raw any more.
/**
 * @param array<mixed> $r
 * @return array<mixed>
 */
function history_technical_details(array $r): array
{
    $event = to_str($r['event_type']);
    return [
        'timestamp' => fmt_local(to_str($r['ts'])),'event_id' => to_str($r['event_id']),'user' => to_str($r['user_login']),'sh' => to_str($r['sh'] ?? '—'),
        'event' => $event,'before' => history_payload_text(to_str_or_null($r['previous_value'] ?? null), $event),'after' => history_payload_text(to_str_or_null($r['new_value'] ?? null), $event),
        'revision' => to_str($r['revision'] ?? '—'),'source' => history_source_text(to_str($r['source'] ?? '—')),'details' => (($dt = history_detail_text($r)) !== '' ? $dt : '—'),'ip' => history_mask_ip(to_str_or_null($r['ip_address'] ?? null))
    ];
}
if (!$partial) {
    page_header(t('admin_history'));
}
?>
<?php if (!$partial):?>
<?php /* on phones the filters fold away (app.js closes the panel when no filter is set) */ ?><details class="filter-disclosure" open data-collapse-mobile="<?=($sh.$user.to_str($_GET['type'] ?? '').to_str($_GET['from'] ?? '').to_str($_GET['to'] ?? '')) === '' ? '1' : '0'?>"><summary><?=h(t('filters_title'))?></summary><form class="searchbar history-filters" method="get" action="index.php"><input type="hidden" name="p" value="history"><label><?=h('SH')?><input name="sh" value="<?=h($sh)?>"></label><label><?=h(t('th_user'))?><input name="user" value="<?=h($user)?>"></label><label><?=h(t('th_event'))?><select name="type"><option value=""><?=h(t('history_all_events'))?></option><?php $eventOptions = [];
    foreach (array_keys(history_event_registry()) as $ev) {
        $eventOptions[$ev] = history_event_label($ev);
    }if ($type !== '' && !isset($eventOptions[$type])) {
        $eventOptions[$type] = history_event_label($type);
    }asort($eventOptions, SORT_NATURAL | SORT_FLAG_CASE);
    foreach ($eventOptions as $ev => $evLabel):?><option value="<?=h($ev)?>" <?=$type === $ev ? 'selected' : ''?>><?=h($evLabel)?></option><?php endforeach;?></select></label><label><?=h(t('from_date'))?><input type="date" name="from" value="<?=h($from)?>"></label><label><?=h(t('to_date'))?><input type="date" name="to" value="<?=h($to)?>"></label><label class="history-hide-session-check"><input type="hidden" name="hide_session" value="0"><input type="checkbox" name="hide_session" value="1" <?=$hideSession ? 'checked' : ''?>> <?=h(t('history_hide_session'))?></label><button><?=h(t('filter'))?></button></form></details>
<?php endif;?>
<section class="history-timeline" aria-label="<?=h(t('history'))?>">
<?php foreach ($rows as $r):$changes = history_timeline_changes($r);
    $cat = history_event_category((string)$r['event_type']);
    $catIcon = ['session' => 'key','system' => 'settings','operational' => 'package'][$cat];?><article class="history-event history-cat-<?=h($cat)?>">
 <header><span class="history-cat-icon" title="<?=h(t('history_cat_'.$cat))?>" aria-hidden="true"><?=nav_icon($catIcon)?></span><time datetime="<?=h(date_text('c', (string)$r['ts'].' UTC'))?>"><?=h(fmt_local($r['ts']))?></time><span>·</span><?php $who = display_user_identity((string)$r['user_login']);?><span title="<?=h($who['login'])?>"><?=h($who['name'])?></span><span>·</span><strong><?=h(history_event_label((string)$r['event_type']))?></strong><?php if (!$partial && $r['sh']):?><a class="history-sh" href="<?=h(app_url('detail', ['sh' => $r['sh']]))?>"><?=h($r['sh'])?></a><?php endif;?></header>
 <?php if ($changes):?><ul><?php foreach ($changes as $change):?><li><?=h($change)?></li><?php endforeach;?></ul><?php endif;?>
</article><?php endforeach;?>
<?php if (!$rows):?><p class="muted"><?=h(t('no_records'))?></p><?php endif;?>
</section>
<?php if (!$partial && $totalPages > 1):?><nav class="pagination" aria-label="<?=h(t('pagination'))?>"><span><?=h(t('page_number'))?> <?=$pageNumber?> / <?=$totalPages?> · <?=$totalRows?> <?=h(t('records'))?></span><div><?php if ($pageNumber > 1):?><a class="btn btn-secondary btn-sm" href="<?=h(app_url('history', array_merge($historyPaginationParams, ['page' => 1])))?>">«</a><a class="btn btn-secondary btn-sm" href="<?=h(app_url('history', array_merge($historyPaginationParams, ['page' => $pageNumber - 1])))?>">‹</a><?php endif;?><?php for ($p = max(1, $pageNumber - 2);$p <= min($totalPages, $pageNumber + 2);$p++):?><a class="btn <?=$p === $pageNumber ? 'primary' : 'btn-secondary'?> btn-sm" href="<?=h(app_url('history', array_merge($historyPaginationParams, ['page' => $p])))?>" <?=$p === $pageNumber ? 'aria-current="page"' : ''?>><?=$p?></a><?php endfor;?><?php if ($pageNumber < $totalPages):?><a class="btn btn-secondary btn-sm" href="<?=h(app_url('history', array_merge($historyPaginationParams, ['page' => $pageNumber + 1])))?>">›</a><a class="btn btn-secondary btn-sm" href="<?=h(app_url('history', array_merge($historyPaginationParams, ['page' => $totalPages])))?>">»</a><?php endif;?></div></nav><?php endif;?>
<?php if (!$partial):?>
<?php /* customer review actions (undo) are admins only, like the review page */ $canReviewCustomers = function_exists('can') && is_admin_role_user() && function_exists('current_user') && ((current_user()['role'] ?? '') === 'admin'); ?><details class="history-technical"><summary class="btn btn-secondary"><?=h(t('history_details_toggle'))?></summary><div class="tablewrap"><table class="grid history-table"><colgroup><col width="10%"><col width="9%"><col width="7%"><col width="6%"><col width="10%"><col width="12%"><col width="12%"><col width="4%"><col width="5%"><col width="14%"><?php if ($canReviewCustomers):?><col width="5%"><col width="6%"><?php else:?><col width="11%"><?php endif;?></colgroup><thead><tr><th><?=h(t('th_timestamp'))?></th><th><?=h(t('event_id'))?></th><th><?=h(t('th_user'))?></th><th>SH</th><th><?=h(t('th_event'))?></th><th><?=h(t('before'))?></th><th><?=h(t('after'))?></th><th><?=h(t('revision'))?></th><th><?=h(t('source'))?></th><th><?=h(t('th_details'))?></th><th class="<?=$canReviewCustomers ? '' : 'actions-heading'?>"><?=h(t('ip'))?></th><?php if ($canReviewCustomers):?><th class="actions-heading"><?=h(t('th_actions'))?></th><?php endif;?></tr></thead><tbody><?php foreach ($rows as $r):$d = history_technical_details($r);?><tr><td><?=h($d['timestamp'])?></td><td><code><?=h($d['event_id'])?></code></td><td><?=h($d['user'])?></td><td><?=h($d['sh'])?></td><td><?=h(history_event_label(to_str($d['event'])))?></td><td><?=h($d['before'])?></td><td><?=h($d['after'])?></td><td><?=h($d['revision'])?></td><td><?=h($d['source'])?></td><td><?=h($d['details'])?></td><td class="<?=$canReviewCustomers ? '' : 'history-row-actions'?>"><?=h($d['ip'])?></td><?php if ($canReviewCustomers):?><td class="history-row-actions"><?php if (($r['source'] ?? '') === 'auto' && in_array((string)$r['event_type'], ['Customer updated','Customer address normalized'], true) && preg_match('/customer #\d+/', (string)$r['details'])):?><form method="post" action="<?=h(app_url('customers-review'))?>"><?=csrf_field()?><input type="hidden" name="action" value="undo_auto"><input type="hidden" name="history_id" value="<?=(int)$r['id']?>"><button class="btn btn-sm btn-secondary"><?=h(t('customer_undo'))?></button></form><?php else:?>—<?php endif;?></td><?php endif;?></tr><?php endforeach;?></tbody></table></div></details>
<?php endif;?>
<?php if ($partial):?><div class="history-partial-end"></div><?php else:page_footer();endif;?>
