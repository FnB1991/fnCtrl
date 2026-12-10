<?php

declare(strict_types=1);

// 2.9.0: saved shipment templates. A template keeps the consignee, cargo and planned carrier of a shipment; "Use" opens
// New CMR prefilled. Templates are saved from a shipment's detail page ("Save as template").
require_perm('shipments.templates');
$templates = shipment_template_list();
page_header(t('shipment_templates'));
?>
<p class="muted"><?= h(t('shipment_templates_intro')) ?></p>
<section class="card">
  <?php if ($templates === []): ?><p class="muted"><?= h(t('shipment_templates_none')) ?></p><?php else: ?>
  <div class="tablewrap"><table class="grid templates-table stack-table"><thead><tr><th scope="col"><?= h(t('template_name')) ?></th><th scope="col"><?= h(t('th_customer')) ?></th><th scope="col"><?= h(t('th_pallets')) ?></th><th scope="col"><?= h(t('template_saved_by')) ?></th><th scope="col" class="col-actions"><?= h(t('actions')) ?></th></tr></thead><tbody>
  <?php foreach ($templates as $tpl): ?>
    <tr><td data-label="<?= h(t('template_name')) ?>"><b><?= h($tpl['name']) ?></b></td><td data-label="<?= h(t('th_customer')) ?>"><?= h($tpl['company']) ?></td><td data-label="<?= h(t('th_pallets')) ?>"><?= h($tpl['pallets']) ?></td><td data-label="<?= h(t('template_saved_by')) ?>"><?= h($tpl['created_by']) ?> <small class="muted nowrap"><?= h(fmt_local($tpl['updated_at'])) ?></small></td>
    <td data-label="<?= h(t('actions')) ?>" class="template-actions"><a class="btn primary btn-sm" href="<?= h(app_url('new', ['template' => $tpl['id']])) ?>"><?= h(t('template_use')) ?></a>
      <form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="template_id" value="<?= $tpl['id'] ?>"><button class="btn btn-danger btn-sm"><?= h(t('delete')) ?></button></form></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
</section>
<?php page_footer(); ?>
