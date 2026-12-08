<?php

declare(strict_types=1);

// 2.8.0: POST handling for Settings > API (switch, tokens, webhook).
csrf_check();
$action = to_str($_POST['action'] ?? '');
$me = to_str(current_user()['login'] ?? '');
try {
    if (!api_ready()) {
        throw new RuntimeException(t('api_err_not_installed'));
    }
    if ($action === 'settings') {
        api_settings_save($_POST);
        flash('ok', t('settings_saved'));
    } elseif ($action === 'create_token') {
        $token = api_token_create(to_str($_POST['token_name'] ?? ''), array_values(to_str_list((array)($_POST['token_scopes'] ?? []))), to_int($_POST['token_expires'] ?? 0), $me);
        // shown once on the next page; only its hash is stored
        $_SESSION['api_new_token'] = $token;
        flash('ok', t('api_token_created'));
    } elseif ($action === 'revoke_token') {
        api_token_revoke(to_int($_POST['token_id'] ?? 0), $me);
        flash('ok', t('api_token_revoked'));
    } elseif ($action === 'test_webhook') {
        if (setting('webhook_url', '') === '') {
            throw new RuntimeException(t('api_err_webhook_url'));
        }
        webhook_queue('ping', null, ['message' => 'Test event from fnCtrl']);
        flash('ok', t('api_webhook_test_queued'));
    }
} catch (RuntimeException $e) {
    flash('error', $e->getMessage());
}
redirect(app_url('api-settings'));
