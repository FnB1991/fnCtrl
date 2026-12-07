<?php
declare(strict_types=1);
/*
 * first-access wizard. Shown to admins while setting setup_wizard_pending=1 (set by the installer).
 * Four steps: 1 sender (box 1 and label header), 2 reference format (v1.4.0-pl4), 3 place of issue (box 21) + CMR
 * printer, 4 label printer.
 * Skipping is allowed: the New CMR warnings stay until sender and place of issue are filled in.
 * Existing installations never had the setting, so they never see the wizard.
 */
$u = require_perm('admin.settings');
$step = max(1, min(4, (int)($_GET['step'] ?? 1)));
$refState = null;
$finish = static function (string $how): void {
    save_setting('setup_wizard_pending', '0');
    add_history(null, 'Setup wizard ' . $how, null, null, null, 'First-access wizard', 'web');
};
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? 'next');
    try {
        if ($action === 'skip') {
            $finish('skipped');
            flash('ok', t('setup_skipped'));
            redirect(app_url('dashboard'));
        }
        if ($step === 1) {
            $name = trim((string)($_POST['sender_name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 190) {
                throw new RuntimeException(t('setup_err_sender_name'));
            }
            $prefix = strtoupper(trim((string)($_POST['sh_prefix'] ?? 'NL')));
            if (!preg_match('/^[A-Z]{1,4}$/', $prefix)) {
                throw new RuntimeException(t('setup_err_sh_prefix'));
            }
            $before = [];
            foreach (['sender_name', 'sender_street', 'sender_postcode_city', 'sender_country', 'sh_prefix'] as $k) {
                $before[$k] = setting($k, '');
            }
            save_setting('sender_name', $name);
            foreach (['sender_street' => 190, 'sender_postcode_city' => 190, 'sender_country' => 100] as $k => $max) {
                save_setting($k, mb_substr(trim((string)($_POST[$k] ?? '')), 0, $max));
            }
            save_setting('sh_prefix', $prefix);
            add_history(null, 'Settings changed', $before, ['sender_name' => $name, 'sh_prefix' => $prefix], null, 'First-access wizard: sender', 'web');
            redirect(app_url('setup', ['step' => 2]));
        }
        if ($step === 2) {
            // reference format from 3 examples (analyze shows the pattern; save/free continue)
            $res = ref_setup_handle_post($_POST);
            if ($res['saved']) {
                redirect(app_url('setup', ['step' => 3]));
            }
            $refState = $res['state']; // only analysed: show the pattern on the same step
        } elseif ($step === 3) {
            $city = trim((string)($_POST['place_city'] ?? ''));
            if ($city === '' || mb_strlen($city) > 80) {
                throw new RuntimeException(t('setup_err_place_city'));
            }
            $old = setting('place_city', '');
            save_setting('place_city', $city);
            add_history(null, 'Settings changed', $old, $city, null, 'First-access wizard: place of issue', 'web');
            redirect(app_url('setup', ['step' => 4]));
        } else {
            $finish('completed');
            flash('ok', t('setup_done'));
            redirect(app_url('dashboard'));
        }
    } catch (Throwable $e) {
        flash('error', user_error_message($e, 'setup'));
        redirect(app_url('setup', ['step' => $step]));
    }
}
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
    <label><?= h(t('sender_country')) ?><input name="sender_country" maxlength="100" value="<?= h(setting('sender_country', '')) ?>" autocomplete="country-name"></label>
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
