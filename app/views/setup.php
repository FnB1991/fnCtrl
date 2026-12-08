<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/pages/setup.php';
/**
 * Set up by app/pages/setup.php (shared request setup, same scope):
 * @var int $step
 */
page_header(t('setup_title'));
$steps = [1 => t('setup_step1'), 2 => t('ref_step'), 3 => t('setup_step2'), 4 => t('setup_step3')];
?>
<p class="muted"><?= h(t('setup_intro')) ?></p>
<ol class="setup-steps"><?php foreach ($steps as $n => $label): ?><li class="<?= $n === $step ? 'current' : ($n < $step ? 'done' : '') ?>"><?= h($label) ?></li><?php endforeach; ?></ol>
<?php if ($step === 2):
    // the reference form is a separate form element (same partial as p=references); wizard navigation below it
    $refState = $refState ?? ['examples' => ['', '', ''], 'extra' => true, 'extra_answered' => false, 'mode' => 'reference', 'test' => '', 'analysis' => null, 'error' => '', 'test_ok' => null];
    $refFormAction = app_url('setup', ['step' => 2]);
    $refSaveLabel = t('setup_next');
    echo '<h2>' . h(t('ref_step')) . '</h2>';
    require __DIR__ . '/partials/reference-form.php'; ?>
  <form method="post" class="actions setup-actions" action="<?= h(app_url('setup', ['step' => 2])) ?>"><?= csrf_field() ?>
    <a class="btn btn-secondary" href="<?= h(app_url('setup', ['step' => 1])) ?>"><?= h(t('setup_back')) ?></a>
    <button class="btn-secondary" name="action" value="skip" formnovalidate><?= h(t('setup_skip')) ?></button>
  </form>
<?php else: ?>
<form method="post" class="card settings-form setup-form" action="<?= h(app_url('setup', ['step' => $step])) ?>"><?= csrf_field() ?>
<?php if ($step === 1): ?>
  <h2><?= h(t('setup_step1')) ?></h2>
  <p class="muted"><?= h(t('setup_step1_help')) ?></p>
  <div class="formgrid">
    <label><?= h(t('sender_company')) ?><input name="sender_name" required maxlength="190" value="<?= h(setting('sender_name', '')) ?>" autocomplete="organization"></label>
    <label><?= h(t('sender_street')) ?><input name="sender_street" maxlength="190" value="<?= h(setting('sender_street', '')) ?>" autocomplete="address-line1"></label>
    <label><?= h(t('sender_postcode_city')) ?><input name="sender_postcode_city" maxlength="190" value="<?= h(setting('sender_postcode_city', '')) ?>"></label>
    <label><?= h(t('sender_country')) ?><input name="sender_country" data-country-field maxlength="100" value="<?= h(setting('sender_country', '')) ?>" autocomplete="country-name"></label>
    <label><?= h(t('setup_sh_prefix')) ?><input name="sh_prefix" required maxlength="4" pattern="[A-Za-z]{1,4}" value="<?= h(setting('sh_prefix', 'NL')) ?>"></label>
  </div>
  <p class="muted"><?= h(t('setup_sh_prefix_help')) ?></p>
<?php elseif ($step === 3): ?>
  <h2><?= h(t('setup_step2')) ?></h2>
  <p class="muted"><?= h(t('setup_step2_help')) ?></p>
  <div class="formgrid">
    <label><?= h(t('setup_place_city')) ?><input name="place_city" required maxlength="80" value="<?= h(setting('place_city', '')) ?>"></label>
  </div>
  <p><?= h(t('setup_cmr_printer_help')) ?> <a href="<?= h(app_url('page-setup', ['tab' => 'cmr'])) ?>" target="_blank" rel="noopener"><?= h(t('admin_page_setup')) ?></a></p>
<?php else: ?>
  <h2><?= h(t('setup_step3')) ?></h2>
  <p class="muted"><?= h(t('setup_step3_help')) ?></p>
  <p><a class="btn btn-secondary" href="<?= h(app_url('page-setup', ['tab' => 'label'])) ?>" target="_blank" rel="noopener"><?= h(t('admin_page_setup')) ?></a></p>
  <p class="muted"><?= h(t('setup_users_help')) ?></p>
<?php endif; ?>
  <div class="actions setup-actions">
    <?php if ($step > 1): ?><a class="btn btn-secondary" href="<?= h(app_url('setup', ['step' => $step - 1])) ?>"><?= h(t('setup_back')) ?></a><?php endif; ?>
    <button class="primary" name="action" value="next"><?= h($step < 4 ? t('setup_next') : t('setup_finish')) ?></button>
    <button class="btn-secondary" name="action" value="skip" formnovalidate><?= h(t('setup_skip')) ?></button>
  </div>
</form>
<?php endif; ?>
<?php page_footer();
