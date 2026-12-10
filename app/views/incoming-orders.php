<?php

declare(strict_types=1);

// 2.8.0: shipments received through the integration API wait here until an operator checks them and prints the CMR.
require_perm('shipments.create');
$open = [];
$recent = [];
if (api_ready()) {
    $open = fetch_rows(pdo_query(db(), "SELECT i.*,t.name AS token_name FROM api_inbound i LEFT JOIN api_tokens t ON t.id=i.token_id WHERE i.status='awaiting_print' ORDER BY i.id LIMIT 200"));
    $recent = fetch_rows(pdo_query(db(), "SELECT i.*,t.name AS token_name FROM api_inbound i LEFT JOIN api_tokens t ON t.id=i.token_id WHERE i.status<>'awaiting_print' ORDER BY i.updated_at DESC, i.id DESC LIMIT 20"));
}
$summary = static function (array $r): array {
    $f = to_arr(json_decode(to_str($r['payload']), true) ?: []);
    return [to_str($f['company'] ?? ''), trim(to_str($f['postcode_city'] ?? '') . ', ' . country_display_name(to_str($f['country'] ?? '')), ', '), to_str($f['pallets'] ?? ''), to_str($f['planned_pickup_date'] ?? '')];
};
page_header(t('incoming_orders'));
?>
<p class="muted"><?= h(t('incoming_orders_intro')) ?></p>
<section class="card">
  <h2><?= h(t('incoming_orders_waiting')) ?> <span class="pill"><?= count($open) ?></span></h2>
  <?php if ($open === []): ?><p class="muted"><?= h(t('incoming_orders_none')) ?></p><?php else: ?>
  <div class="tablewrap"><table class="grid incoming-table stack-table"><thead><tr><th scope="col">#</th><th scope="col"><?= h(t('incoming_received')) ?></th><th scope="col"><?= h(t('th_customer')) ?></th><th scope="col"><?= h(t('th_pallets')) ?></th><th scope="col"><?= h(t('loading_planned_pickup')) ?></th><th scope="col"><?= h(t('incoming_source')) ?></th><th scope="col"><?= h(t('actions')) ?></th></tr></thead><tbody>
  <?php foreach ($open as $r): [$company, $place, $pallets, $pickup] = $summary($r); ?>
    <tr><td data-label="#"><?= to_int($r['id']) ?></td><td class="date-cell" data-label="<?= h(t('incoming_received')) ?>"><?= h(fmt_local(to_str($r['created_at']))) ?></td><td data-label="<?= h(t('th_customer')) ?>"><b><?= h($company) ?></b><br><small class="muted"><?= h($place) ?></small></td><td data-label="<?= h(t('th_pallets')) ?>"><?= h($pallets) ?></td><td class="date-cell" data-label="<?= h(t('loading_planned_pickup')) ?>"><?= h($pickup !== '' ? $pickup : '—') ?></td><td data-label="<?= h(t('incoming_source')) ?>"><?= h(to_str(($r['token_name'] ?? ''))) ?><?php if (to_str($r['external_ref']) !== ''): ?><br><small class="muted"><?= h(to_str($r['external_ref'])) ?></small><?php endif; ?></td>
    <td data-label="<?= h(t('actions')) ?>" class="incoming-actions"><a class="btn primary btn-sm" href="<?= h(app_url('new', ['inbound' => to_int($r['id'])])) ?>"><?= h(t('incoming_open')) ?></a>
      <details class="incoming-reject"><summary class="btn btn-secondary btn-sm"><?= h(t('incoming_reject')) ?></summary><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="reject"><input type="hidden" name="inbound_id" value="<?= to_int($r['id']) ?>"><label><?= h(t('incoming_reject_reason')) ?><input name="reason" required minlength="3" maxlength="500"></label><button class="danger btn-sm"><?= h(t('incoming_reject')) ?></button></form></details></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
</section>
<?php if ($recent !== []): ?>
<section class="card">
  <h2><?= h(t('incoming_orders_recent')) ?></h2>
  <div class="tablewrap"><table class="grid incoming-table stack-table"><thead><tr><th scope="col">#</th><th scope="col"><?= h(t('th_customer')) ?></th><th scope="col"><?= h(t('status')) ?></th><th scope="col"><?= h(t('incoming_updated')) ?></th></tr></thead><tbody>
  <?php foreach ($recent as $r): [$company] = $summary($r); ?>
    <tr><td data-label="#"><?= to_int($r['id']) ?></td><td data-label="<?= h(t('th_customer')) ?>"><?= h($company) ?></td><td data-label="<?= h(t('status')) ?>"><?php if (to_str($r['status']) === 'printed' && to_str($r['sh']) !== ''): ?><a href="<?= h(app_url('detail', ['sh' => to_str($r['sh'])])) ?>"><?= h(to_str($r['sh'])) ?></a><?php else: ?><?= h(t('incoming_status_' . to_str($r['status']))) ?><?php if (to_str($r['status_reason']) !== ''): ?><br><small class="muted"><?= h(to_str($r['status_reason'])) ?></small><?php endif; ?><?php endif; ?></td><td class="date-cell" data-label="<?= h(t('incoming_updated')) ?>"><?= h(fmt_local(to_str($r['updated_at']))) ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
</section>
<?php endif; ?>
<?php page_footer(); ?>
