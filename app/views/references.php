<?php
declare(strict_types=1);
/* "Reference format" page (admins). Same form as the first-access wizard step. */
$u = require_perm('admin.settings');
$refState = ref_setup_state_from_config();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        $res = ref_setup_handle_post($_POST);
        if ($res['saved']) {
            flash('ok', t('ref_saved'));
            redirect(app_url('settings') . '#references');
        }
        $refState = $res['state'];
    } catch (Throwable $e) {
        flash('error', user_error_message($e, 'references'));
        redirect(app_url('references'));
    }
}
page_header(t('ref_title'));
$current = ref_config();
?>
<p class="muted"><?= h(t('ref_current', ['pattern' => ref_describe($current['segments'])])) ?> · <?= h($current['mode'] === 'reference' ? t('ref_current_mode_reference') : t('ref_current_mode_sequential')) ?></p>
<?php
$refFormAction = app_url('references');
$refSaveLabel = t('save');
require __DIR__ . '/partials/reference-form.php';
?>
<p><a href="<?= h(app_url('settings')) ?>">← <?= h(t('admin_settings')) ?></a></p>
<?php page_footer();
