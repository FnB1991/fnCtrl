<?php
declare(strict_types=1);
/*
 * Licence page (admins). installation code, current licence, install a licence file.
 * online check. aligned layout, coloured states, customer/supplier details sent by fnAdmin.
 */
$u = require_perm('admin.settings');
if (($u['role'] ?? '') !== 'admin') {
    http_response_code(403);
    page_header(t('forbidden'));
    echo '<div class="alert error">' . h(t('permission_denied')) . '</div>';
    page_footer();
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if ((string)($_POST['action'] ?? '') === 'check') {
        $res = license_online_check(true);
        license_reset_cache();
        flash(str_starts_with($res, 'error') ? 'error' : 'ok', t('license_online_result_' . explode(':', $res)[0], ['detail' => (string)(explode(':', $res)[1] ?? '')]));
        redirect(app_url('license'));
    }
    $text = (string)($_POST['license_text'] ?? '');
    if (isset($_FILES['license_file']) && is_array($_FILES['license_file']) && (int)($_FILES['license_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && (int)$_FILES['license_file']['size'] <= 20000) {
        $text = (string)file_get_contents((string)$_FILES['license_file']['tmp_name']);
    }
    $err = license_install($text);
    if ($err === '') {
        flash('ok', t('license_saved'));
        redirect(app_url('license'));
    }
    flash('error', t($err));
    redirect(app_url('license'));
}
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
$on = $s['online'] ?? ['status' => '', 'ok_at' => 0];
$onTone = match ((string)$on['status']) {
    'active' => 'ok', 'revoked', 'suspended', 'unknown' => 'bad', default => 'muted'
};
$onErr = setting('license_online_error', '');
if ($onErr !== '' && $onTone === 'ok') {
    $onTone = 'warn';
}
$cust = $info['customer'] ?? [];
$sup = $info['supplier'] ?? [];
page_header(t('admin_license'));
admin_fnctrl_tabs('license');
?>
<div class="lic-grid">
<section class="card lic-card">
  <div class="lic-head"><h2><?= h(t('license_current')) ?></h2><?= $pill($tone, t('license_status_' . $s['status'])) ?></div>
  <?php if ((string)$s['error'] !== ''): ?><div class="alert error"><?= h(t('license_stored_invalid')) ?> <?= h(t((string)$s['error'])) ?></div><?php endif; ?>
  <?php if ($s['status'] === 'blocked'): ?><div class="alert error"><?= h(t('license_blocked_' . ($s['block_reason'] ?? 'revoked'))) ?></div><?php elseif (!$s['writable']): ?><div class="alert error"><?= h(t('license_readonly_explained')) ?></div><?php endif; ?>
  <dl class="lic-dl">
    <?= $data ? $row(t('license_number'), '<code>' . h((string)$data['lic']) . '</code>') : '' ?>
    <?= $data ? $row(t('license_plan'), h(($info['plan'] ?? '') !== '' ? $info['plan'] : t('license_plan_' . $data['plan']))) : $row(t('license_plan'), h(t('license_trial_plan'))) ?>
    <?= $row(t('license_modules'), '<span class="lic-mods">'
        . $pill(!empty($s['features']['labels']) ? 'ok' : 'muted', (!empty($s['features']['labels']) ? '✓ ' : '— ') . t('license_module_labels'))
        . $pill(!empty($s['features']['dock']) ? 'ok' : 'muted', (!empty($s['features']['dock']) ? '✓ ' : '— ') . t('license_module_dock'))
        . $pill(!empty($s['features']['verification']) ? 'ok' : 'muted', (!empty($s['features']['verification']) ? '✓ ' : '— ') . t('license_module_verification'))
        . $pill(!empty($s['features']['analytics']) ? 'ok' : 'muted', (!empty($s['features']['analytics']) ? '✓ ' : '— ') . t('license_module_analytics')) . '</span>') ?>
    <?= $row(t('license_users'), '<span class="lic-users"><b>' . h((string)$used) . '</b> / ' . h((string)$s['max_users']) . '</span>' . ((int)$s['max_users'] > 0 && $used >= (int)$s['max_users'] ? ' ' . $pill('warn', t('license_users_full')) : '')) ?>
    <?= $data ? $row(t('license_issued'), h($date((string)$data['issued']))) : '' ?>
    <?= $row(t('license_valid_until'), h($date((string)($data['until'] ?? $s['until']))) . ($s['status'] === 'trial' || $data ? ' <small class="muted">(' . h(t('license_days_left', ['days' => (string)max(0, (int)$s['days_left'])])) . ')</small>' : '')) ?>
    <?= ($info['billing'] ?? '') !== '' ? $row(t('license_billing'), h(t('license_billing_' . ($info['billing'] === 'monthly' ? 'monthly' : 'annual')))) : '' ?>
  </dl>
</section>

<section class="card lic-card">
  <div class="lic-head"><h2><?= h(t('license_customer_title')) ?></h2><?php if (($cust['status'] ?? '') !== ''): ?><?= $pill(in_array($cust['status'], ['suspended', 'cancelled'], true) ? 'bad' : ($cust['status'] === 'trial' ? 'warn' : 'ok'), t('license_customer_status_' . (in_array($cust['status'], ['active', 'trial', 'suspended', 'cancelled', 'lead'], true) ? $cust['status'] : 'active'))) ?><?php endif; ?></div>
  <?php if (!$cust): ?>
    <?php if ($data): ?><dl class="lic-dl"><?= $row(t('license_customer'), h((string)$data['customer'])) ?></dl><?php endif; ?>
    <p class="field-help"><?= h(t('license_customer_after_check')) ?></p>
  <?php else: ?>
  <dl class="lic-dl">
    <?= $row(t('license_customer'), '<b>' . h($cust['company'] ?? '') . '</b>') ?>
    <?= !empty($cust['number']) ? $row(t('license_customer_number'), h(sprintf('C%05d', (int)$cust['number']))) : '' ?>
    <?= $row(t('license_contact'), h($cust['contact'] ?? '')) ?>
    <?= ($cust['email'] ?? '') !== '' ? $row(t('email'), '<a href="mailto:' . h($cust['email']) . '">' . h($cust['email']) . '</a>') : '' ?>
    <?= $row(t('phone'), h($cust['phone'] ?? '')) ?>
    <?= $row(t('license_location'), h(implode(', ', array_filter([$cust['city'] ?? '', $cust['country'] ?? ''])))) ?>
    <?= $row(t('license_vat_number'), h($cust['vat_number'] ?? '')) ?>
    <?= $row(t('license_installation_type'), h(implode(' · ', array_filter([($info['environment'] ?? '') !== '' ? t('license_env_' . ($info['environment'] === 'test' ? 'test' : 'production')) : '', $info['hosting'] ?? ''])))) ?>
  </dl>
  <p class="field-help"><?= h(t('license_customer_from_supplier')) ?></p>
  <?php endif; ?>
</section>

<?php if ($data): ?>
<section class="card lic-card">
  <div class="lic-head"><h2><?= h(t('license_online_title')) ?></h2><?= $pill($onTone, $on['status'] !== '' ? t('license_online_status_' . $on['status']) : t('license_online_status_none')) ?></div>
  <dl class="lic-dl">
    <?= $row(t('license_online_last_ok'), h((int)$on['ok_at'] > 0 ? (new DateTimeImmutable('@' . (int)$on['ok_at']))->setTimezone(app_timezone())->format('d/m/Y H:i:s') : '—')) ?>
    <?= $onErr !== '' ? $row(t('license_online_last_error'), '<span class="lic-err">' . h($onErr) . '</span>') : '' ?>
  </dl>
  <p class="field-help"><?= h(t('license_online_help', ['days' => (string)FN_LICENSE_ONLINE_BLOCK_DAYS])) ?></p>
  <form method="post" class="lic-actions"><?= csrf_field() ?><input type="hidden" name="action" value="check"><button class="primary"><?= h(t('license_online_check_now')) ?></button></form>
</section>
<?php endif; ?>

<section class="card lic-card">
  <h2><?= h(t('license_support_title')) ?></h2>
  <dl class="lic-dl">
    <?= $row(t('license_supplier'), '<b>' . h(($sup['name'] ?? '') !== '' ? $sup['name'] : 'FN Solutions') . '</b>') ?>
    <?= ($sup['email'] ?? '') !== '' ? $row(t('email'), '<a href="mailto:' . h($sup['email']) . '">' . h($sup['email']) . '</a>') : '' ?>
    <?= $row(t('phone'), h($sup['phone'] ?? '')) ?>
    <?= ($sup['website'] ?? '') !== '' && preg_match('#^https?://#i', (string)$sup['website']) ? $row(t('license_website'), '<a href="' . h($sup['website']) . '" target="_blank" rel="noopener">' . h(preg_replace('#^https?://#i', '', (string)$sup['website'])) . '</a>') : $row(t('license_website'), h($sup['website'] ?? '')) ?>
    <?= $row(t('license_install_code'), '<code class="license-code" data-copy-text>' . h((string)$s['install_code']) . '</code>') ?>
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
