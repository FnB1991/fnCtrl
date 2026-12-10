<?php

declare(strict_types=1);

// 2.8.0: Settings > API. A new token is shown once (only its hash is stored). docs/API.md describes the API.
require_perm('admin.settings');
$ready = api_ready();
$newToken = to_str($_SESSION['api_new_token'] ?? '');
unset($_SESSION['api_new_token']);
$tokens = $ready ? api_tokens_list() : [];
$events = explode(' ', setting('webhook_events', ''));
$failed = 0;
if ($ready) {
    try {
        $failed = (int)pdo_query(db(), "SELECT COUNT(*) FROM webhook_deliveries WHERE status='failed' AND created_at > UTC_TIMESTAMP() - INTERVAL 7 DAY")->fetchColumn();
    } catch (Throwable $e) {
    }
}
$base = rtrim(to_str(config_value('app', 'base_url') ?? ''), '/');
page_header(t('settings_tab_api'));
// 2.9.0: the API is a licensed module; without it the switch below has no effect
if (!license_feature('api')) {
    echo '<div class="alert error" role="status">'.h(t('license_module_missing', ['module' => t('license_module_api')])).'</div>';
}
admin_fnctrl_tabs('api-settings');
?>
<?php if (!$ready): ?><div class="alert error"><?= h(t('api_err_not_installed')) ?></div><?php else: ?>
<?php if ($newToken !== ''): ?>
<section class="card api-new-token" role="status"><h2><?= h(t('api_token_copy_now')) ?></h2><p><?= h(t('api_token_copy_help')) ?></p><code class="api-token-value"><?= h($newToken) ?></code></section>
<?php endif; ?>
<form method="post" class="card settings-form"><?= csrf_field() ?><input type="hidden" name="action" value="settings">
  <h2><?= h(t('api_title')) ?></h2>
  <p class="field-help"><?= h(t('api_intro')) ?></p>
  <label class="dialog-check"><input type="checkbox" name="api_enabled" value="1"<?= api_enabled() ? ' checked' : '' ?>> <?= h(t('api_enabled_label')) ?></label>
  <p class="muted"><?= h(t('api_base_url')) ?> <code><?= h($base . '/api/v1') ?></code></p>
  <h2><?= h(t('api_webhook')) ?></h2>
  <p class="field-help"><?= h(t('api_webhook_help')) ?></p>
  <div class="formgrid"><label><?= h(t('api_webhook_url')) ?><input type="url" name="webhook_url" maxlength="300" placeholder="https://" value="<?= h(setting('webhook_url', '')) ?>"></label></div>
  <fieldset class="api-events"><legend><?= h(t('api_webhook_events')) ?></legend>
  <?php foreach (FN_WEBHOOK_EVENTS as $ev): ?><label class="dialog-check"><input type="checkbox" name="webhook_events[]" value="<?= h($ev) ?>"<?= in_array($ev, $events, true) ? ' checked' : '' ?>> <code><?= h($ev) ?></code> <?= h(t('api_event_' . str_replace('shipment.', '', $ev))) ?></label><?php endforeach; ?>
  </fieldset>
  <?php if (setting('webhook_secret_enc', '') !== ''): ?>
  <p><?= h(t('api_webhook_secret')) ?> <code class="api-token-value"><?= h(api_webhook_secret()) ?></code></p>
  <label class="dialog-check"><input type="checkbox" name="webhook_new_secret" value="1"> <?= h(t('api_webhook_new_secret')) ?></label>
  <?php endif; ?>
  <?php if ($failed > 0): ?><div class="alert error"><?= h(t('api_webhook_failed_recent', ['n' => (string)$failed])) ?></div><?php endif; ?>
  <div class="actions"><button class="primary"><?= h(t('save')) ?></button><?php if (setting('webhook_url', '') !== ''): ?><button class="btn btn-secondary" name="action" value="test_webhook"><?= h(t('api_webhook_test')) ?></button><?php endif; ?></div>
</form>
<section class="card">
  <h2><?= h(t('api_tokens')) ?></h2>
  <?php if ($tokens === []): ?><p class="muted"><?= h(t('api_tokens_none')) ?></p><?php else: ?>
  <div class="tablewrap"><table class="grid api-tokens-table stack-table"><thead><tr><th scope="col"><?= h(t('name')) ?></th><th scope="col"><?= h(t('api_token')) ?></th><th scope="col"><?= h(t('api_scopes')) ?></th><th scope="col"><?= h(t('api_last_used')) ?></th><th scope="col"><?= h(t('api_expires')) ?></th><th scope="col"><?= h(t('actions')) ?></th></tr></thead><tbody>
  <?php foreach ($tokens as $tk): $revoked = $tk['revoked_at'] !== null; ?>
    <tr class="<?= $revoked ? 'muted' : '' ?>"><td data-label="<?= h(t('name')) ?>"><?= h(to_str($tk['name'])) ?></td><td data-label="<?= h(t('api_token')) ?>"><code><?= h(to_str($tk['token_prefix'])) ?>…</code></td><td data-label="<?= h(t('api_scopes')) ?>"><?= h(implode(', ', array_diff(explode(' ', to_str($tk['scopes'])), [FN_API_SCOPE_OWN]))) ?><br><span class="muted"><?= h(api_token_has_scope($tk, FN_API_SCOPE_READ_ALL) ? '' : (api_token_has_scope($tk, FN_API_SCOPE_OWN) ? t('api_scope_own_label') : t('api_scope_legacy_label'))) ?></span></td><td data-label="<?= h(t('api_last_used')) ?>"><?= h(fmt_local(to_str_or_null($tk['last_used_at'] ?? null))) ?></td><td data-label="<?= h(t('api_expires')) ?>"><?= h($tk['expires_at'] !== null ? fmt_local(to_str($tk['expires_at'])) : t('api_never')) ?></td>
    <td data-label="<?= h(t('actions')) ?>"><?php if ($revoked): ?><span class="muted"><?= h(t('api_revoked')) ?></span><?php else: ?><form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="revoke_token"><input type="hidden" name="token_id" value="<?= to_int($tk['id']) ?>"><button class="btn-secondary btn-sm"><?= h(t('api_revoke')) ?></button></form><?php endif; ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
  <form method="post" class="settings-form"><?= csrf_field() ?><input type="hidden" name="action" value="create_token">
    <h3><?= h(t('api_token_new')) ?></h3>
    <div class="formgrid">
      <label><?= h(t('name')) ?><input name="token_name" required maxlength="80" placeholder="<?= h(t('api_token_name_example')) ?>"></label>
      <label><?= h(t('api_expires')) ?><select name="token_expires"><option value="0"><?= h(t('api_never')) ?></option><option value="90">90 <?= h(t('api_days')) ?></option><option value="365" selected>365 <?= h(t('api_days')) ?></option></select></label>
    </div>
    <label class="dialog-check"><input type="checkbox" name="token_scopes[]" value="shipments:write" checked> <code>shipments:write</code> <?= h(t('api_scope_write')) ?></label>
    <label class="dialog-check"><input type="checkbox" name="token_scopes[]" value="shipments:read" checked> <code>shipments:read</code> <?= h(t('api_scope_read')) ?></label>
    <label class="dialog-check"><input type="checkbox" name="token_scopes[]" value="shipments:read-all"> <code>shipments:read-all</code> <?= h(t('api_scope_read_all')) ?></label>
    <p class="field-help"><?= h(t('api_scope_isolation_help')) ?></p>
    <div class="actions"><button class="primary"><?= h(t('api_token_create')) ?></button></div>
  </form>
</section>
<?php endif; ?>
<?php page_footer(); ?>
