<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/pages/password.php';
/**
 * Set up by app/pages/password.php (shared request setup, same scope):
 * @var array<mixed> $u
 */
$state = db()->prepare('SELECT totp_enabled_at,totp_secret_enc FROM users WHERE id=?');
$state->execute([$u['id']]);
$totpState = $state->fetch(PDO::FETCH_ASSOC) ?: [];
$totpEnabled = !empty($totpState['totp_enabled_at']);
$setup = $_SESSION['totp_setup'] ?? null;
if (is_array($setup) && time() - to_int($setup['started_at'] ?? 0) > 600) {
    unset($_SESSION['totp_setup']);
    $setup = null;
}$qrData = '';
$manualSecret = '';
if (is_array($setup) && !$totpEnabled && time() - to_int($setup['started_at'] ?? 0) <= 600) {
    $manualSecret = to_str($setup['secret']);
    try {
        $uri = 'otpauth://totp/'.rawurlencode('fnCtrl:'.to_str($u['login'])).'?secret='.rawurlencode($manualSecret).'&issuer=fnCtrl&algorithm=SHA1&digits=6&period=30';
        $qrData = totp_qr_png_data_uri($uri);
    } catch (Throwable $e) {
        error_log('[fnControl][totp-qr] '.$e);
        $qrData = '';
    }
}
$devices = [];
if ($totpEnabled) {
    $q = db()->prepare('SELECT id,created_at,expires_at,last_used_at,ip_address,user_agent FROM trusted_devices WHERE user_id=? ORDER BY created_at DESC');
    $q->execute([$u['id']]);
    $devices = fetch_rows($q);
}
function totp_device_label(string $ua): string
{
    if (stripos($ua, 'Edg/') !== false) {
        $browser = 'Edge';
    } elseif (stripos($ua, 'Firefox/') !== false) {
        $browser = 'Firefox';
    } elseif (stripos($ua, 'Chrome/') !== false) {
        $browser = 'Chrome';
    } elseif (stripos($ua, 'Safari/') !== false) {
        $browser = 'Safari';
    } else {
        $browser = t('totp_browser');
    }if (stripos($ua, 'Windows') !== false) {
        $os = 'Windows';
    } elseif (stripos($ua, 'Mac OS') !== false) {
        $os = 'macOS';
    } elseif (stripos($ua, 'iPhone') !== false) {
        $os = 'iPhone';
    } elseif (stripos($ua, 'iPad') !== false) {
        $os = 'iPad';
    } elseif (stripos($ua, 'Android') !== false) {
        $os = 'Android';
    } elseif (stripos($ua, 'Linux') !== false) {
        $os = 'Linux';
    } else {
        $os = t('totp_unknown_device');
    }return $browser.' · '.$os;
}
page_header(t('change_password'));
?>
<form method="post" class="card narrow"><?=csrf_field()?><label><?=h(t('current_password'))?><input type="password" name="current" autocomplete="current-password" required></label><label><?=h(t('new_password'))?><input type="password" name="new" autocomplete="new-password" minlength="10" required></label><label><?=h(t('repeat_password'))?><input type="password" name="repeat" autocomplete="new-password" minlength="10" required></label><button class="primary"><?=h(t('change_password'))?></button></form>
<section class="card totp-section"><h2><?=h(t('totp_section_title'))?></h2>
<?php if (!$totpEnabled && !is_array($setup)):?><?php /* the "optional" text only where 2FA is not required for this user */ ?><p><?=h(t((($u['role'] ?? '') === 'admin' && admin_2fa_policy_active()) ? 'totp_required_description' : 'totp_optional_description'))?></p><?php if (!extension_loaded('sodium')):?><p class="alert error"><?=h(t('totp_sodium_unavailable'))?></p><?php else:?><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="totp_start"><label><?=h(t('current_password'))?><input type="password" name="current" autocomplete="current-password" required></label><button class="primary"><?=h(t('totp_activate'))?></button></form><?php endif;?>
<?php elseif (!$totpEnabled):?><p><?=h(t('totp_scan_instructions'))?></p><?php if ($qrData !== ''):?><img class="totp-qr" src="<?=h($qrData)?>" alt="<?=h(t('totp_qr_alt'))?>"><?php else:?><p class="alert error"><?=h(t('totp_qr_unavailable'))?></p><?php endif;?><p><strong><?=h(t('totp_manual_key'))?>:</strong> <code class="totp-manual-key"><?=h(implode(' ', str_split($manualSecret, 4)))?></code></p><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="totp_confirm"><label><?=h(t('totp_code'))?><input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" minlength="6" maxlength="6" required></label><button class="primary"><?=h(t('totp_confirm_activate'))?></button></form>
<?php else:?><p><span class="status-pill active"><?=h(t('totp_active'))?></span></p><p><em><?=h(t('totp_recovery_warning'))?></em></p><h3><?=h(t('totp_trusted_devices'))?></h3><?php if (!$devices):?><p class="muted">—</p><?php else:?><div class="tablewrap"><table class="grid stack-table"><thead><tr><th><?=h(t('totp_device'))?></th><th><?=h(t('totp_ip'))?></th><th><?=h(t('totp_created'))?></th><th><?=h(t('totp_last_used'))?></th><th><?=h(t('totp_expires'))?></th><th><?=h(t('actions'))?></th></tr></thead><tbody><?php foreach ($devices as $device):?><tr><td data-label="<?=h(t('totp_device'))?>"><?=h(totp_device_label(to_str($device['user_agent'])))?></td><td data-label="<?=h(t('totp_ip'))?>"><code><?=h($device['ip_address'])?></code></td><td data-label="<?=h(t('totp_created'))?>"><?=h(fmt_local(to_str_or_null($device['created_at'])))?></td><td data-label="<?=h(t('totp_last_used'))?>"><?=h(fmt_local(to_str_or_null($device['last_used_at'])))?></td><td data-label="<?=h(t('totp_expires'))?>"><?=h(fmt_local(to_str_or_null($device['expires_at'])))?></td><td data-label="<?=h(t('actions'))?>"><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="totp_remove_device"><input type="hidden" name="device_id" value="<?=to_int($device['id'])?>"><button class="btn-danger btn-sm"><?=h(t('totp_remove'))?></button></form></td></tr><?php endforeach;?></tbody></table></div><?php endif;?><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="totp_remove_all"><button class="btn-secondary"><?=h(t('totp_remove_all'))?></button></form><hr><h3><?=h(t('totp_disable'))?></h3><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="totp_disable"><label><?=h(t('current_password'))?><input type="password" name="current" autocomplete="current-password" required></label><label><?=h(t('totp_code'))?><input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" minlength="6" maxlength="6" required></label><button class="btn-danger"><?=h(t('totp_disable'))?></button></form><?php endif;?></section>
<?php page_footer();?>
