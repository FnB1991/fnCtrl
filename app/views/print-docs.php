<?php
declare(strict_types=1);
// one place to print a shipment's documents. Each PDF loads in a hidden frame and the browser's print
// dialog opens directly (no new tab). CMR first (A4 printer), then the pallet labels (Zebra).
require_perm('shipments.print');
$sh = trim((string)($_GET['sh'] ?? ''));
$s = get_shipment($sh);
if (!$s) {
    flash('error', t('err_shipment_not_found'));
    redirect(app_url('shipments'));
}
$only = (string)($_GET['only'] ?? '');
if (!in_array($only, ['cmr','labels'], true)) {
    $only = '';
}if (!license_feature('labels')) {
    $only = 'cmr';
} // plan without labels
$auto = (string)($_GET['auto'] ?? '') === '1';
$docs = [];
if ($only !== 'labels') {
    $docs[] = ['kind' => 'cmr','title' => t('print_cmr'),'hint' => t('print_instructions'),'src' => app_url('pdf-cmr', ['sh' => $sh,'first' => (string)($_GET['first'] ?? '')])];
}
if ($only !== 'cmr') {
    $docs[] = ['kind' => 'labels','title' => t('print_labels'),'hint' => t('label_print_instructions'),'src' => app_url('pdf-labels', ['sh' => $sh])];
}
page_header(t('print_docs_title', ['sh' => $sh]));
?>
<section class="card print-docs" id="print-docs" data-auto="<?=$auto ? '1' : '0'?>" data-event-url="<?=h(app_url('print-event'))?>" data-sh="<?=h($sh)?>" data-msg-loading="<?=h(t('print_docs_loading'))?>" data-msg-done="<?=h(t('print_docs_done'))?>" data-msg-error="<?=h(t('print_docs_error'))?>">
 <?=csrf_field()?>
 <p class="muted"><?=h((string)$s['company'])?> · <?=h(t('th_pallets'))?>: <?=(int)$s['pallets']?></p>
 <ol class="print-steps">
 <?php foreach ($docs as $i => $d):?>
  <li class="print-step" data-kind="<?=h($d['kind'])?>" data-src="<?=h($d['src'])?>">
   <div><b><?=h(($i + 1).'. '.$d['title'])?></b><small class="muted"><?=h($d['hint'])?></small></div>
   <span class="print-step-state" role="status" aria-live="polite"></span>
   <button type="button" class="<?=$i === 0 ? 'primary' : 'btn-secondary'?>" data-print-now><?=h($d['title'])?></button>
   <a class="print-step-open" href="<?=h($d['src'])?>" target="_blank" rel="noopener"><?=h(t('print_docs_open_pdf'))?></a>
  </li>
 <?php endforeach;?>
 </ol>
 <div class="actions"><a class="btn btn-secondary" href="<?=h(app_url('shipments'))?>"><?=h(t('shipments'))?></a><a class="btn btn-secondary" href="<?=h(app_url('new'))?>"><?=h(t('new_cmr'))?></a><?php /* after printing, the next step is loading */ if ($s['cmr_status'] === 'Printed' && $s['loading_status'] !== 'Loaded' && can('loading.confirm')):?><a class="btn btn-secondary" href="<?=h(app_url('loading-scan', ['sh' => $sh]))?>"><?=h(t('print_docs_next_scan'))?></a><?php endif;?></div>
</section>
<script src="<?=h(asset_url('assets/print-docs.js'))?>"></script>
<?php page_footer();
