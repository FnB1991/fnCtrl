<?php
declare(strict_types=1);
$u = require_perm('admin.settings');
require_once dirname(__DIR__).'/core/backup_crypto.php'; // 2.3.0 (F-05)
$root = dirname(__DIR__, 2);
function store_system_brand_upload(string $field, string $settingKey, string $prefix): void
{
    if (!isset($_FILES[$field]) || ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return;
    }
    $f = $_FILES[$field];
    if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > 2 * 1024 * 1024) {
        throw new RuntimeException(t('logo_upload_failed'));
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $ext = ['image/png' => 'png','image/jpeg' => 'jpg'][$mime] ?? null;
    if ($ext === null || @getimagesize($f['tmp_name']) === false) {
        throw new RuntimeException(t('logo_system_format'));
    }
    $name = $prefix.'-'.bin2hex(random_bytes(8)).'.'.$ext;
    $root = dirname(__DIR__, 2);/* $root was undefined in this function, so the logo went to /storage/uploads */
    $uploadDir = $root.'/storage/uploads';
    if (!is_dir($uploadDir) && !mkdir($uploadDir, 0750, true) && !is_dir($uploadDir)) {
        throw new RuntimeException(t('logo_save_failed'));
    }$dest = $uploadDir.'/'.$name;
    if (!move_uploaded_file($f['tmp_name'], $dest)) {
        throw new RuntimeException(t('logo_save_failed'));
    }upload_setting_replace($settingKey, 'storage/uploads/'.$name);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        /* the same rule as the first-access wizard; any other prefix makes pallet labels unscannable */
        if (array_key_exists('sh_prefix', $_POST)) {
            $_POST['sh_prefix'] = strtoupper(trim((string)$_POST['sh_prefix']));
            if (!preg_match('/^[A-Z]{1,4}$/', $_POST['sh_prefix'])) {
                throw new RuntimeException(t('setup_err_sh_prefix'));
            }
        }
        // the admin 2FA policy can be changed only by an Admin, with their password. It is checked first,
        // so a refused change saves nothing. For any other admin.settings holder the posted value is ignored (field disabled).
        $old2fa = setting('admin_2fa_required', '1');
        $new2fa = ($u['role'] ?? '') === 'admin' ? (isset($_POST['admin_2fa_required']) ? '1' : '0') : $old2fa;
        if ($old2fa !== $new2fa) {
            $q = db()->prepare('SELECT password_hash FROM users WHERE id=?');
            $q->execute([(int)$u['id']]);
            if (!password_verify((string)($_POST['admin_2fa_confirm_password'] ?? ''), (string)$q->fetchColumn())) {
                throw new RuntimeException(t('admin_2fa_policy_password_required'));
            }
        }
        if (isset($_POST['remove_system_logo'])) {
            $old = setting('system_logo_path', '');
            if ($old !== '' && str_starts_with($old, 'storage/uploads/')) {
                @unlink($root.'/'.$old);
            }save_setting('system_logo_path', '');
        }
        store_system_brand_upload('system_logo', 'system_logo_path', 'system-logo');
        save_setting('admin_2fa_required', $new2fa);
        if ($old2fa !== $new2fa) {
            add_history(null, 'Security setting changed', $old2fa, $new2fa, null, 'admin_2fa_required', 'web');
        }
        $keys = ['sender_name','sender_street','sender_postcode_city','sender_country','sh_prefix','session_idle_minutes','session_max_hours','trusted_proxies','privacy_authority','reprint_search_days','stale_pending_days','verify_customers_online','customer_auto_normalize','customer_auto_reuse','customer_bulk_verify','customer_reverify_days'];
        foreach ($keys as $k) {
            $oldValue = setting($k, match($k) {
                'customer_auto_normalize','customer_auto_reuse','customer_bulk_verify' => '1','customer_reverify_days' => '365',default => ''
            });
            $v = trim((string)($_POST[$k] ?? ''));
            if ($k === 'session_idle_minutes' && ((int)$v < 5 || (int)$v > 480)) {
                continue;
            }if ($k === 'session_max_hours' && ((int)$v < 1 || (int)$v > 24)) {
                continue;
            }if ($k === 'reprint_search_days' && !ctype_digit($v)) {
                continue;
            }if ($k === 'stale_pending_days' && (!ctype_digit($v) || (int)$v < 1 || (int)$v > 60)) {
                continue;
            }if ($k === 'verify_customers_online' && !customer_verification_transport_available()) {
                continue;
            }if (in_array($k, ['verify_customers_online','customer_auto_normalize','customer_auto_reuse','customer_bulk_verify'], true)) {
                $v = isset($_POST[$k]) ? '1' : '0';
            }if ($k === 'customer_reverify_days' && (!ctype_digit($v) || (int)$v < 1 || (int)$v > 3650)) {
                continue;
            }save_setting($k, $v);
            if ($oldValue !== $v) {/* each change is logged under its own kind */$event = in_array($k, ['verify_customers_online','customer_auto_normalize','customer_auto_reuse','customer_bulk_verify','customer_reverify_days'], true) ? 'Customer quality setting changed' : 'Settings changed';
                add_history(null, $event, $oldValue, $v, null, $k, 'web');
            }
        }
        // backup encryption key and retention. Only the Admin role may change the key (it decides who can read backups).
        if (($u['role'] ?? '') === 'admin' && array_key_exists('backup_public_key', $_POST)) {
            $newKey = trim((string)$_POST['backup_public_key']);
            if (!backup_public_key_valid($newKey)) {
                throw new RuntimeException(t('err_backup_key_invalid'));
            }$oldKey = setting('backup_public_key', '');
            if ($newKey !== $oldKey) {
                save_setting('backup_public_key', $newKey);
                add_history(null, 'Security setting changed', $oldKey === '' ? '0' : '1', $newKey === '' ? '0' : '1', null, 'backup_public_key', 'web');
            }
        }
        if (isset($_POST['backup_retention_days'])) {
            $days = (int)$_POST['backup_retention_days'];
            if ($days >= 1 && $days <= 3650) {
                save_setting('backup_retention_days', (string)$days);
            }
        }
        // use Cloudflare's CF-Connecting-IP only when this installation is really behind Cloudflare
        $oldIpHdr = client_ip_header_mode() === '' ? '0' : '1';
        $newIpHdr = isset($_POST['client_ip_header_cf']) ? '1' : '0';
        if ($oldIpHdr !== $newIpHdr) {
            save_setting('client_ip_header', $newIpHdr === '1' ? 'cf-connecting-ip' : '');
            add_history(null, 'Security setting changed', $oldIpHdr, $newIpHdr, null, 'client_ip_header', 'web');
        }
        add_history(null, 'Settings changed', null, 'System settings updated');
        flash('ok', t('settings_saved'));
    } catch (Throwable $e) {
        flash('error', user_error_message($e, 'settings'));
    }redirect(app_url('settings'));
}
page_header(t('admin_general_settings'));
$system = setting('system_logo_path', '');
admin_fnctrl_tabs('company');
/* Appearance moved to the top header for every role (see app/core/render.php) -- it is no longer
   gated by admin.settings, so it isn't duplicated here. */
?>
<form method="post" enctype="multipart/form-data" class="settings-form"><?=csrf_field()?>
<section class="card settings-section" id="company"><h2><?=h(t('company_section'))?></h2><div class="formgrid"><label><?=h(t('sender_company'))?><input name="sender_name" value="<?=h(setting('sender_name', ''))?>" required></label><label><?=h(t('sender_street'))?><input name="sender_street" value="<?=h(setting('sender_street', ''))?>"></label><label><?=h(t('sender_postcode_city'))?><input name="sender_postcode_city" value="<?=h(setting('sender_postcode_city', ''))?>"></label><label><?=h(t('sender_country'))?><input name="sender_country" value="<?=h(setting('sender_country', ''))?>"></label></div></section>
<?php /* reference format summary (changed on its own page) */ $refNow = ref_config();?><section class="card settings-section" id="references"><h2><?=h(t('ref_title'))?></h2><p><?=h(ref_describe($refNow['segments']))?></p><p class="muted"><?=h($refNow['mode'] === 'reference' ? t('ref_current_mode_reference') : t('ref_current_mode_sequential'))?><?php if ($refNow['segments'] !== []):?> · <?=h($refNow['extra'] ? t('ref_extra_yes') : t('ref_extra_no'))?><?php endif;?><?php if ($refNow['examples'] !== []):?> · <?=h(t('ref_examples_short', ['examples' => implode(', ', $refNow['examples'])]))?><?php endif;?></p><a class="btn btn-secondary" href="<?=h(app_url('references'))?>"><?=h(t('ref_change'))?></a></section>
<section class="card settings-section" id="system"><h2><?=h(t('system_section'))?></h2><div class="formgrid"><label><?=h(t('settings_app_name'))?><input value="<?=h(product_name().' · v'.product_version())?>" readonly disabled aria-readonly="true"><small class="field-help"><?=h(t('product_name_fixed'))?></small></label><label><?=h(t('sh_prefix'))?><input name="sh_prefix" value="<?=h(setting('sh_prefix', 'NL'))?>"></label><label><?=h(t('session_idle_minutes'))?><input type="number" min="5" max="480" name="session_idle_minutes" value="<?=h(setting('session_idle_minutes', '60'))?>"></label><label><?=h(t('session_max_hours'))?><input type="number" min="1" max="24" name="session_max_hours" value="<?=h(setting('session_max_hours', '12'))?>"><small class="field-help"><?=h(t('session_max_hours_fixed'))?></small></label><label class="dialog-check"><input type="checkbox" name="admin_2fa_required" value="1" <?=setting('admin_2fa_required', '1') === '1' ? 'checked' : ''?><?=($u['role'] ?? '') !== 'admin' ? ' disabled' : ''?>> <?=h(t('admin_2fa_required_label'))?></label><?php if (($u['role'] ?? '') === 'admin'):?><label><?=h(t('admin_2fa_policy_confirm_label'))?><input type="password" name="admin_2fa_confirm_password" autocomplete="current-password"><small class="field-help"><?=h(t('admin_2fa_policy_confirm_help'))?></small></label><?php else:?><p class="field-help"><?=h(t('admin_2fa_policy_admin_only'))?></p><?php endif;?><label><?=h(t('trusted_proxies_label'))?><input name="trusted_proxies" value="<?=h(setting('trusted_proxies', '127.0.0.1,::1,10.97.0.1'))?>"><small class="field-help"><?=h(t('trusted_proxies_help'))?></small></label><div class="settings-check-field"><label class="dialog-check"><input type="checkbox" name="client_ip_header_cf" value="1"<?=client_ip_header_mode() === 'cf-connecting-ip' ? ' checked' : ''?>> <?=h(t('client_ip_header_label'))?></label><small class="field-help"><?=h(t('client_ip_header_help'))?></small></div><label><?=h(t('privacy_authority_label'))?><input name="privacy_authority" value="<?=h(setting('privacy_authority', ''))?>" maxlength="200"><small class="field-help"><?=h(t('privacy_authority_help'))?></small></label><label><?=h(t('backup_public_key_label'))?><input name="backup_public_key" value="<?=h(setting('backup_public_key', ''))?>" maxlength="60" spellcheck="false" autocomplete="off"<?=($u['role'] ?? '') !== 'admin' ? ' readonly' : ''?>><small class="field-help"><?=h(t('backup_public_key_help'))?></small></label><label><?=h(t('backup_retention_label'))?><input type="number" min="1" max="3650" name="backup_retention_days" value="<?=h((string)backup_retention_days())?>"></label><label><?=h(t('stale_pending_days_label'))?><input type="number" min="1" max="60" name="stale_pending_days" value="<?=h((string)stale_pending_days())?>"><small class="field-help"><?=h(t('stale_pending_days_help'))?></small></label><label><?=h(t('search_days'))?><input type="number" min="1" name="reprint_search_days" value="<?=h(setting('reprint_search_days', '90'))?>"></label></div><div class="brand-upload"><h3><?=h(t('system_logo'))?></h3><img class="settings-logo" src="<?=h($system !== '' ? 'image.php?name='.rawurlencode(basename($system)) : 'assets/img/brand/fnctrl-mark.svg')?>" alt="fnControl"><label><?=h(t('system_upload_help'))?><input type="file" name="system_logo" accept="image/png,image/jpeg"></label><?php if ($system !== ''):?><button name="remove_system_logo" value="1" class="outline-button"><?=h(t('remove_logo'))?></button><?php endif;?></div><?php if (!customer_verification_transport_available()):?><div class="alert warn"><?=h(t('customer_verify_transport_missing'))?></div><?php endif;?><label class="dialog-check"><input type="checkbox" name="verify_customers_online" value="1" <?=setting('verify_customers_online', '1') === '1' ? 'checked' : ''?> <?=customer_verification_transport_available() ? '' : 'disabled'?>> <?=h(t('verify_customers_online'))?></label><?php /* status pill: green = available, amber = paused after the map service asked us to slow down, red = no HTTP transport */ $vsOk = customer_verification_transport_available();
$vsPause = $vsOk ? customer_nominatim_pause_remaining() : 0;
$vsState = !$vsOk ? 'down' : ($vsPause > 0 ? 'paused' : 'ok');?><p class="verification-status verification-status-<?=h($vsState)?>" role="status"><span class="status-dot" aria-hidden="true"></span><span><?=h(t('verification_online_label'))?>: <b><?=h($vsState === 'ok' ? t('status_available') : ($vsState === 'paused' ? t('status_paused', ['minutes' => (string)max(1, (int)ceil($vsPause / 60))]) : t('status_unavailable')))?></b></span></p><hr><h3><?=h(t('customer_quality_settings'))?></h3>
<label class="dialog-check"><input type="checkbox" name="customer_auto_normalize" value="1" <?=setting('customer_auto_normalize', '1') === '1' ? 'checked' : ''?>> <?=h(t('customer_auto_normalize'))?></label>
<label class="dialog-check"><input type="checkbox" name="customer_auto_reuse" value="1" <?=setting('customer_auto_reuse', '1') === '1' ? 'checked' : ''?>> <?=h(t('customer_auto_reuse'))?></label>
<label class="dialog-check"><input type="checkbox" name="customer_bulk_verify" value="1" <?=setting('customer_bulk_verify','1') === '1' ? 'checked' : ''?>> <?=h(t('customer_bulk_verify'))?></label>
<label><?=h(t('customer_reverify_days'))?><input type="number" min="1" max="3650" name="customer_reverify_days" value="<?=h(setting('customer_reverify_days','365'))?>"></label>
<p class="muted"><?=h(t('customer_quality_settings_note'))?></p>
</section><div class="actions"><button class="primary"><?=h(t('save'))?></button></div></form><?php page_footer();?>