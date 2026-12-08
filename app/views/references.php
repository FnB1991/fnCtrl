<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/pages/references.php';
page_header(t('ref_title'));
$current = ref_config();
?>
<p class="muted"><?= h(t('ref_current', ['pattern' => ref_describe($current['segments'])])) ?> · <?= h($current['mode'] === 'reference' ? t('ref_current_mode_reference') : t('ref_current_mode_sequential')) ?></p>
<?php
$refFormAction = app_url('references');
$refSaveLabel = t('save');
require __DIR__ . '/partials/reference-form.php';
?>
<p><a class="btn btn-secondary btn-sm" href="<?= h(app_url('settings')) ?>">← <?= h(t('admin_settings')) ?></a></p>
<?php page_footer();
