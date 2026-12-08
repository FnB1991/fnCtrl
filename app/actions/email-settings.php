<?php

declare(strict_types=1);

// 2.8.0: POST handling for Settings > Email (SMTP server, sender, which features send e-mail, test message).
csrf_check();
$action = (string)($_POST['action'] ?? 'save');
if ($action === 'test') {
    $to = trim((string)($_POST['test_to'] ?? ''));
    try {
        if (!mail_valid_address($to)) {
            throw new RuntimeException(t('mail_err_address', ['address' => $to]));
        }
        mail_send(['to' => [$to], 'subject' => 'fnCtrl test message', 'text' => "This is a test message from fnCtrl.\r\n\r\nThe e-mail settings of " . mail_site_name() . " work.\r\n"]);
        add_history(null, 'Test e-mail sent', null, null, null, 'To ' . $to);
        flash('ok', t('mail_test_sent', ['address' => $to]));
    } catch (Throwable $e) {
        add_history(null, 'E-mail failed', null, null, null, 'Test message to ' . $to . ': ' . mb_substr($e->getMessage(), 0, 300));
        flash('error', t('mail_test_failed', ['reason' => $e->getMessage()]));
    }
    redirect(app_url('email-settings'));
}
try {
    $values = mail_settings_save($_POST);
    $on = [];
    foreach (FN_MAIL_FEATURES as $f) {
        if ($values[$f] === '1') {
            $on[] = substr($f, strlen('mail_feature_'));
        }
    }
    add_history(null, 'E-mail settings changed', null, null, null, 'Server: ' . ($values['smtp_host'] !== '' ? $values['smtp_host'] . ':' . $values['smtp_port'] . ' (' . $values['smtp_encryption'] . ')' : 'none') . '; sender: ' . $values['mail_from'] . '; features: ' . ($on === [] ? 'none' : implode(', ', $on)));
    flash('ok', t('settings_saved'));
} catch (RuntimeException $e) {
    flash('error', $e->getMessage());
}
redirect(app_url('email-settings'));
