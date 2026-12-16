<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/pages/license.php';
$s = license_state();
$data = is_array($s['data']) ? $s['data'] : null;
$info = $data ? license_online_info() : [];
if (($info['licence'] ?? '') !== '' && $data && $info['licence'] !== $data['lic']) {
    $info = [];
} // details of an older licence: do not show
$used = 0;
try {
    $used = license_active_users(db());
} catch (Throwable $e) {
}
$tone = match ($s['status']) {
    'licensed' => 'ok', 'trial', 'expiring', 'grace' => 'warn', 'readonly', 'blocked' => 'bad', default => 'muted'
};
$pill = static fn (string $tone, string $text): string => '<span class="lic-pill ' . h($tone) . '">' . h($text) . '</span>';
$row = static function (string $label, string $html): string {
    return $html === '' ? '' : '<dt>' . h($label) . '</dt><dd>' . $html . '</dd>';
};
$date = static function (string $iso): string {
    $t = strtotime($iso . ' 00:00:00 UTC');
    return $t ? gmdate('d/m/Y', $t) : $iso;
};
$on = to_arr($s['online'] ?? ['status' => '', 'ok_at' => 0]);
$onTone = match (to_str($on['status'])) {
    'active' => 'ok', 'revoked', 'suspended', 'unknown' => 'bad', default => 'muted'
};
$onErr = setting('license_online_error', '');
if ($onErr !== '' && $onTone === 'ok') {
    $onTone = 'warn';
}
$cust = to_arr($info['customer'] ?? []);
$sup = to_arr($info['supplier'] ?? []);
page_header(t('admin_license'));
admin_fnctrl_tabs('license');
?>
<div class="lic-grid">
<section class="card lic-card">
  <div class="lic-head"><h2><?= h(t('license_current')) ?></h2><?= $pill($tone, t('license_status_' . to_str($s['status']))) ?></div>
  <?php if (to_str($s['error']) !== ''): ?><div class="alert error"><?= h(t('license_stored_invalid')) ?> <?= h(t(to_str($s['error']))) ?></div><?php endif; ?>
  <?php if ($s['status'] === 'blocked'): ?><div class="alert error"><?= h(t('license_blocked_' . to_str($s['block_reason'] ?? 'revoked'))) ?></div><?php elseif (!$s['writable']): ?><div class="alert error"><?= h(t('license_readonly_explained')) ?></div><?php endif; ?>
  <dl class="lic-dl">
    <?= $data ? $row(t('license_number'), '<code>' . h(to_str($data['lic'])) . '</code>') : '' ?>
    <?= $data ? $row(t('license_plan'), h(($info['plan'] ?? '') !== '' ? $info['plan'] : t('license_plan_' . to_str($data['plan'])))) : $row(t('license_plan'), h(t('license_trial_plan'))) ?>
    <?= $row(t('license_modules'), '<span class="lic-mods">'
        . $pill(!empty(to_arr($s['features'] ?? null)['labels']) ? 'ok' : 'muted', (!empty(to_arr($s['features'] ?? null)['labels']) ? '✓ ' : '— ') . t('license_module_labels'))
        . $pill(!empty(to_arr($s['features'] ?? null)['dock']) ? 'ok' : 'muted', (!empty(to_arr($s['features'] ?? null)['dock']) ? '✓ ' : '— ') . t('license_module_dock'))
        . $pill(!empty(to_arr($s['features'] ?? null)['verification']) ? 'ok' : 'muted', (!empty(to_arr($s['features'] ?? null)['verification']) ? '✓ ' : '— ') . t('license_module_verification'))
        . $pill(!empty(to_arr($s['features'] ?? null)['analytics']) ? 'ok' : 'muted', (!empty(to_arr($s['features'] ?? null)['analytics']) ? '✓ ' : '— ') . t('license_module_analytics'))
        . $pill(!empty(to_arr($s['features'] ?? null)['pod']) ? 'ok' : 'muted', (!empty(to_arr($s['features'] ?? null)['pod']) ? '✓ ' : '— ') . t('license_module_pod'))
        . $pill(!empty(to_arr($s['features'] ?? null)['api']) ? 'ok' : 'muted', (!empty(to_arr($s['features'] ?? null)['api']) ? '✓ ' : '— ') . t('license_module_api')) . '</span>') ?>
    <?= $row(t('license_users'), '<span class="lic-users"><b>' . h(to_str($used)) . '</b> / ' . h(to_str($s['max_users'])) . '</span>' . (to_int($s['max_users']) > 0 && $used >= to_int($s['max_users']) ? ' ' . $pill('warn', t('license_users_full')) : '')) ?>
    <?= $data ? $row(t('license_issued'), h($date(to_str($data['issued'])))) : '' ?>
    <?= $row(t('license_valid_until'), h($date(to_str($data['until'] ?? $s['until']))) . ($s['status'] === 'trial' || $data ? ' <small class="muted">(' . h(t('license_days_left', ['days' => to_str(max(0, to_int($s['days_left'])))])) . ')</small>' : '')) ?>
    <?= is_bool($info['updates'] ?? null) ? $row(t('license_updates'), $pill($info['updates'] ? 'ok' : 'bad', $info['updates'] ? '✓ ' . t('license_updates_included') : '— ' . t('license_updates_not_included'))) : '' ?>
    <?= ($info['billing'] ?? '') !== '' ? $row(t('license_billing'), h(t('license_billing_' . ($info['billing'] === 'monthly' ? 'monthly' : 'annual')))) : '' ?>
  </dl>
</section>

<section class="card lic-card">
  <div class="lic-head"><h2><?= h(t('license_customer_title')) ?></h2><?php if (($cust['status'] ?? '') !== ''): ?><?= $pill(in_array($cust['status'], ['suspended', 'cancelled'], true) ? 'bad' : ($cust['status'] === 'trial' ? 'warn' : 'ok'), t('license_customer_status_' . (in_array($cust['status'], ['active', 'trial', 'suspended', 'cancelled', 'lead'], true) ? $cust['status'] : 'active'))) ?><?php endif; ?></div>
  <?php if (!$cust): ?>
    <?php if ($data): ?><dl class="lic-dl"><?= $row(t('license_customer'), h(to_str($data['customer']))) ?></dl><?php endif; ?>
    <p class="field-help"><?= h(t('license_customer_after_check')) ?></p>
  <?php else: ?>
  <dl class="lic-dl">
    <?= $row(t('license_customer'), '<b>' . h($cust['company'] ?? '') . '</b>') ?>
    <?= !empty($cust['number']) ? $row(t('license_customer_number'), h(sprintf('C%05d', to_int($cust['number'])))) : '' ?>
    <?= $row(t('license_contact'), h($cust['contact'] ?? '')) ?>
    <?= ($cust['email'] ?? '') !== '' ? $row(t('email'), '<a href="mailto:' . h($cust['email']) . '">' . h($cust['email']) . '</a>') : '' ?>
    <?= $row(t('phone'), h($cust['phone'] ?? '')) ?>
    <?= $row(t('license_location'), h(implode(', ', to_str_list(array_filter([$cust['city'] ?? '', $cust['country'] ?? '']))))) ?>
    <?= $row(t('license_vat_number'), h($cust['vat_number'] ?? '')) ?>
    <?= $row(t('license_installation_type'), h(implode(' · ', to_str_list(array_filter([($info['environment'] ?? '') !== '' ? t('license_env_' . ($info['environment'] === 'test' ? 'test' : 'production')) : '', $info['hosting'] ?? '']))))) ?>
  </dl>
  <p class="field-help"><?= h(t('license_customer_from_supplier')) ?></p>
  <?php endif; ?>
</section>

<?php if ($data): ?>
<section class="card lic-card">
  <div class="lic-head"><h2><?= h(t('license_online_title')) ?></h2><?= $pill($onTone, $on['status'] !== '' ? t('license_online_status_' . to_str($on['status'])) : t('license_online_status_none')) ?></div>
  <dl class="lic-dl">
    <?= $row(t('license_online_last_ok'), h(to_int($on['ok_at']) > 0 ? (new DateTimeImmutable('@' . to_int($on['ok_at'])))->setTimezone(app_timezone())->format('d/m/Y H:i:s') : '—')) ?>
    <?= $onErr !== '' ? $row(t('license_online_last_error'), '<span class="lic-err">' . h($onErr) . '</span>') : '' ?>
  </dl>
  <p class="field-help"><?= h(t('license_online_help', ['days' => (string)FN_LICENSE_ONLINE_BLOCK_DAYS])) ?></p>
  <form method="post" class="lic-actions"><?= csrf_field() ?><input type="hidden" name="action" value="check"><button class="primary"><?= h(t('license_online_check_now')) ?></button></form>
</section>
<?php else: /* 2.13.0: no licence -> registration with the supplier */
    $reg = setting('license_register_status', '');
    $regOk = (int)setting('license_register_ok_at', '0');
    $regErr = setting('license_register_error', '');
    $regTone = match ($reg) {
        'approved' => 'ok', 'blocked' => 'bad', 'pending' => 'warn', default => 'muted'
    };
    $regOn = license_register_enabled(); // 2.13.1 (LIC-06)
    ?>
<section class="card lic-card">
  <div class="lic-head"><h2><?= h(t('license_register_title')) ?></h2><?= $regOn ? $pill($regTone, t('license_register_status_' . (in_array($reg, ['pending', 'approved', 'blocked'], true) ? $reg : 'none'))) : $pill('muted', t('license_register_status_disabled')) ?></div>
  <dl class="lic-dl">
    <?= $row(t('license_online_last_ok'), h($regOk > 0 ? (new DateTimeImmutable('@' . $regOk))->setTimezone(app_timezone())->format('d/m/Y H:i:s') : '—')) ?>
    <?= $regErr !== '' ? $row(t('license_online_last_error'), '<span class="lic-err">' . h($regErr) . '</span>') : '' ?>
  </dl>
  <?php if ($regOn): ?>
  <p class="field-help"><?= h(t('license_register_help')) ?></p>
  <p class="field-help"><?= h(t('license_register_privacy')) ?></p>
  <form method="post" class="lic-actions"><?= csrf_field() ?><input type="hidden" name="action" value="register"><button class="primary"><?= h(t('license_register_now')) ?></button></form>
  <?php else: ?>
  <p class="field-help"><?= h(t('license_register_disabled_help')) ?></p>
  <?php endif; ?>
</section>
<?php endif; ?>

<section class="card lic-card">
  <h2><?= h(t('license_support_title')) ?></h2>
  <dl class="lic-dl">
    <?= $row(t('license_supplier'), '<b>' . h(($sup['name'] ?? '') !== '' ? $sup['name'] : 'FN Solutions') . '</b>') ?>
    <?= ($sup['email'] ?? '') !== '' ? $row(t('email'), '<a href="mailto:' . h($sup['email']) . '">' . h($sup['email']) . '</a>') : '' ?>
    <?= $row(t('phone'), h($sup['phone'] ?? '')) ?>
    <?= ($sup['website'] ?? '') !== '' && preg_match('#^https?://#i', to_str($sup['website'])) ? $row(t('license_website'), '<a href="' . h($sup['website']) . '" target="_blank" rel="noopener">' . h(preg_replace('#^https?://#i', '', to_str($sup['website']))) . '</a>') : $row(t('license_website'), h($sup['website'] ?? '')) ?>
    <?= $row(t('license_install_code'), '<code class="license-code" data-copy-text>' . h(to_str($s['install_code'])) . '</code>') ?>
    <?php /* the internal "host mismatch" marker is explained instead of shown raw */ $licenseHost = (string)(license_current_host() ?? ''); ?>
    <?= $row(t('license_domain'), $licenseHost === FN_LICENSE_HOST_MISMATCH ? h(t('license_host_mismatch')) : '<code>' . h($licenseHost) . '</code>') ?>
    <?= $row(t('license_version'), h(product_version())) ?>
  </dl>
  <?php if (!license_base_url_configured()): ?><div class="alert warn"><?= h(t('license_base_url_missing')) ?></div><?php endif; ?>
  <p class="field-help"><?= h(t('license_install_code_help')) ?></p>
</section>
</div>

<details class="card lic-install"<?= $data ? '' : ' open' ?>>
  <summary><h2><?= h(t('license_upload')) ?></h2></summary>
  <p class="field-help"><?= h(t('license_upload_help')) ?></p>
  <form method="post" enctype="multipart/form-data" class="settings-form"><?= csrf_field() ?>
    <label><?= h(t('license_file')) ?><input type="file" name="license_file" accept=".lic,application/json,text/plain"></label>
    <label><?= h(t('license_or_paste')) ?><textarea name="license_text" rows="4" spellcheck="false" autocomplete="off"></textarea></label>
    <div class="actions"><button class="primary"><?= h(t('license_save')) ?></button></div>
  </form>
</details>
<?php page_footer();
