<?php
declare(strict_types=1);
require_perm('admin.label_test');
page_header(t('admin_label_test'));
?>
<div class="card">
  <h2><?=h(t('label_test_sample'))?></h2>
  <p><?=h(t('label_test_description'))?></p>
  <ul><li><?=h(t('label_test_size'))?></li><li><?=h(t('label_test_qr'))?></li></ul>
  <?php if (!extension_loaded('gd')): ?><div class="alert warn">GD is not enabled in this PHP runtime. QR PNG generation requires GD.</div><?php endif; ?>
  <div class="actions"><a class="btn primary" target="_blank" rel="noopener" href="<?=h(app_url('pdf-label-test',['carrier'=>'DSV']))?>"><?=h(t('label_test_with_carrier'))?></a><a class="btn" target="_blank" rel="noopener" href="<?=h(app_url('pdf-label-test',['carrier'=>'none']))?>"><?=h(t('label_test_without_carrier'))?></a></div>
</div>
<?php page_footer(); ?>
