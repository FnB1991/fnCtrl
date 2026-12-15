<?php

declare(strict_types=1);

// 2.8.0: Settings > Email. The SMTP password is stored encrypted and never shown again.
require_perm('admin.settings');
$me = current_user();
$myEmail = '';
try {
    $q = db()->prepare('SELECT email FROM users WHERE id=?');
    $q->execute([to_int($me['id'] ?? 0)]);
    $myEmail = (string)$q->fetchColumn();
} catch (Throwable $e) {
}
$hasPassword = setting('smtp_password_enc', '') !== '';
$enc = setting('smtp_encryption', 'starttls');
$mailSource = mail_server()['source'];
$featureDefault = $mailSource === 'platform' ? '1' : '0';
page_header(t('settings_tab_email'));
admin_fnctrl_tabs('email-settings');
?>
<form method="post" class="card settings-form" autocomplete="off"><?= csrf_field() ?><input type="hidden" name="action" value="save">
  <h2><?= h(t('mail_server')) ?></h2>
  <p class="field-help"><?= h(t('mail_server_help')) ?></p>
  <?php if ($mailSource === 'platform'):?><div class="alert ok" role="status"><?= h(t('mail_platform_in_use', ['from' => mail_server()['from']])) ?></div><?php endif;?>
  <div class="formgrid">
    <label><?= h(t('mail_smtp_host')) ?><input name="smtp_host" maxlength="253" value="<?= h(setting('smtp_host', '')) ?>" placeholder="smtp.example.com" spellcheck="false"></label>
    <label><?= h(t('mail_smtp_port')) ?><input name="smtp_port" inputmode="numeric" maxlength="5" value="<?= h(setting('smtp_port', '587')) ?>"></label>
    <label><?= h(t('mail_smtp_encryption')) ?><select name="smtp_encryption">
      <?php foreach (['starttls' => 'mail_enc_starttls', 'ssl' => 'mail_enc_ssl', 'none' => 'mail_enc_none'] as $v => $k): ?><option value="<?= h($v) ?>"<?= $enc === $v ? ' selected' : '' ?>><?= h(t($k)) ?></option><?php endforeach; ?>
    </select></label>
    <label><?= h(t('mail_smtp_username')) ?><input name="smtp_username" maxlength="190" value="<?= h(setting('smtp_username', '')) ?>" autocomplete="off" spellcheck="false"></label>
    <label><?= h(t('mail_smtp_password')) ?><input type="password" name="smtp_password" maxlength="500" autocomplete="new-password" placeholder="<?= h($hasPassword ? t('mail_password_saved') : '') ?>"><?php if ($hasPassword): ?><small class="field-help"><?= h(t('mail_password_keep')) ?></small><?php endif; ?></label>
  </div>
  <?php if ($hasPassword): ?><label class="dialog-check"><input type="checkbox" name="smtp_password_clear" value="1"> <?= h(t('mail_password_clear')) ?></label><?php endif; ?>
  <h2><?= h(t('mail_sender')) ?></h2>
  <div class="formgrid">
    <label><?= h(t('mail_from')) ?><input type="email" name="mail_from" maxlength="190" value="<?= h(setting('mail_from', '')) ?>" placeholder="noreply@example.com"></label>
    <label><?= h(t('mail_from_name')) ?><input name="mail_from_name" maxlength="120" value="<?= h(setting('mail_from_name', '')) ?>" placeholder="<?= h(setting('sender_name', '')) ?>"></label>
    <label><?= h(t('mail_reply_to')) ?><input type="email" name="mail_reply_to" maxlength="190" value="<?= h(setting('mail_reply_to', '')) ?>"><small class="field-help"><?= h(t('mail_reply_to_help')) ?></small></label>
  </div>
  <h2><?= h(t('mail_features')) ?></h2>
  <label class="dialog-check"><input type="checkbox" name="mail_feature_reset" value="1"<?= setting('mail_feature_reset', $featureDefault) === '1' ? ' checked' : '' ?>> <?= h(t('mail_feature_reset')) ?></label>
  <label class="dialog-check"><input type="checkbox" name="mail_feature_invite" value="1"<?= setting('mail_feature_invite', $featureDefault) === '1' ? ' checked' : '' ?>> <?= h(t('mail_feature_invite')) ?></label>
  <label class="dialog-check"><input type="checkbox" name="mail_feature_cmr" value="1"<?= setting('mail_feature_cmr', '0') === '1' ? ' checked' : '' ?>> <?= h(t('mail_feature_cmr')) ?></label>
  <label class="dialog-check"><input type="checkbox" name="mail_cmr_bcc" value="1"<?= setting('mail_cmr_bcc', '0') === '1' ? ' checked' : '' ?>> <?= h(t('mail_cmr_bcc')) ?></label>
  <p class="field-help"><?= h(t('mail_features_help')) ?></p>
  <div class="actions"><button class="primary"><?= h(t('save')) ?></button></div>
</form>
<form method="post" class="card settings-form"><?= csrf_field() ?><input type="hidden" name="action" value="test">
  <h2><?= h(t('mail_test')) ?></h2>
  <?php if (!mail_configured()): ?><p class="muted"><?= h(t('mail_err_not_configured')) ?></p><?php endif; ?>
  <div class="formgrid"><label><?= h(t('mail_test_to')) ?><input type="email" name="test_to" required maxlength="190" value="<?= h($myEmail) ?>"></label></div>
  <div class="actions"><button class="btn btn-secondary"<?= mail_configured() ? '' : ' disabled' ?>><?= h(t('mail_test_send')) ?></button></div>
</form>
<?php page_footer(); ?>
