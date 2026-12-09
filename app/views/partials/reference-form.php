<?php
declare(strict_types=1);
/*
 * reference format form (used by the first-access wizard step and by p=references).
 * Expects: $refState (ref_setup_handle_post()['state'] or ref_setup_state_from_config()), $refFormAction (URL),
 *          $refSaveLabel (text of the save button). Works without JavaScript: "Analyse" shows the pattern, "Save" stores it.
 */
if (!isset($refState, $refFormAction, $refSaveLabel)) {
    return;
}
$refState = to_arr($refState);
$refExamples = to_str_list($refState['examples'] ?? []);
$a = $refState['analysis'] ?? null;
$prefixView = setting('sh_prefix', 'NL');
$ym = (new DateTimeImmutable('now', app_timezone()))->format('ym');
?>
<form method="post" class="card settings-form reference-form" action="<?= h($refFormAction) ?>"><?= csrf_field() ?>
  <p class="muted"><?= h(t('ref_intro')) ?></p>
  <?php if ($refState['error'] !== ''): ?><div class="alert error" role="alert"><?= h($refState['error']) ?></div><?php endif; ?>
  <fieldset class="reference-examples">
    <legend><?= h(t('ref_examples_label')) ?></legend>
    <?php for ($i = 1; $i <= 3; $i++): ?>
      <label><?= h(t('ref_example_n', ['n' => $i])) ?><input name="ref_example_<?= $i ?>" maxlength="60" autocomplete="off" spellcheck="false" value="<?= h(to_str(($refExamples[$i - 1] ?? ''))) ?>" placeholder="<?= h(t('ref_example_placeholder')) ?>"></label>
    <?php endfor; ?>
  </fieldset>
  <fieldset class="reference-extra">
    <legend><?= h(t('ref_extra_question')) ?></legend>
    <p class="field-help"><?= h(t('ref_extra_help')) ?></p>
    <label class="dialog-check"><input type="radio" name="ref_extra" value="1" <?= $refState['extra_answered'] && $refState['extra'] ? 'checked' : '' ?>> <?= h(t('ref_extra_yes')) ?></label>
    <label class="dialog-check"><input type="radio" name="ref_extra" value="0" <?= $refState['extra_answered'] && !$refState['extra'] ? 'checked' : '' ?>> <?= h(t('ref_extra_no')) ?></label>
  </fieldset>
  <?php if (is_array($a) && $a['ok']): ?>
    <section class="reference-result" aria-live="polite">
      <h3><?= h(t('ref_found')) ?></h3>
      <p class="reference-pattern"><?= h(ref_describe(to_arr($a['segments']))) ?></p>
      <?php if ($a['can_reference']):
          $cfgView = ['mode' => 'reference', 'segments' => $a['segments'], 'extra' => true, 'examples' => $refExamples, 'legacy' => false];
          $shFromRef = sh_from_reference(to_str($refExamples[0]), $cfgView, $prefixView); ?>
        <fieldset>
          <legend><?= h(t('ref_mode_question')) ?></legend>
          <label class="dialog-check"><input type="radio" name="ref_mode" value="reference" <?= $refState['mode'] === 'reference' ? 'checked' : '' ?>> <span><?= h(t('ref_mode_reference', ['example' => to_str($refExamples[0]), 'sh' => $shFromRef])) ?></span></label>
          <label class="dialog-check"><input type="radio" name="ref_mode" value="sequential" <?= $refState['mode'] === 'sequential' ? 'checked' : '' ?>> <span><?= h(t('ref_mode_sequential', ['sh' => $prefixView . $ym . '-0001'])) ?></span></label>
        </fieldset>
      <?php else: ?>
        <p class="field-help"><?= h(t('ref_mode_sequential_only', ['sh' => $prefixView . $ym . '-0001'])) ?></p>
      <?php endif; ?>
      <label class="reference-test"><?= h(t('ref_test_label')) ?><input name="ref_test" maxlength="60" autocomplete="off" spellcheck="false" value="<?= h(to_str($refState['test'])) ?>"></label>
      <?php if ($refState['test_ok'] !== null): ?>
        <p class="reference-test-result <?= $refState['test_ok'] ? 'ok' : 'bad' ?>" role="status"><?= h($refState['test_ok'] ? t('ref_test_ok') : t('ref_test_bad')) ?></p>
      <?php endif; ?>
    </section>
  <?php endif; ?>
  <div class="actions reference-actions">
    <button class="btn-secondary" name="ref_action" value="analyze"><?= h(is_array($a) && $a['ok'] ? t('ref_analyze_again') : t('ref_analyze')) ?></button>
    <?php if (is_array($a) && $a['ok']): ?><button class="primary" name="ref_action" value="save"><?= h($refSaveLabel) ?></button><?php endif; ?>
    <button class="btn-secondary reference-free" name="ref_action" value="free" formnovalidate><?= h(t('ref_free_button')) ?></button>
  </div>
</form>
