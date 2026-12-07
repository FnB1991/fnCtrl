<?php
declare(strict_types=1);
$u = require_login();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? 'password_change');
    try {
        if ($action === 'totp_start') {
            $q = db()->prepare('SELECT password_hash,totp_enabled_at FROM users WHERE id=?');
            $q->execute([$u['id']]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!password_verify((string)($_POST['current'] ?? ''), (string)($row['password_hash'] ?? ''))) {
                throw new RuntimeException(t('totp_password_incorrect'));
            }
            if (!empty($row['totp_enabled_at'])) {
                throw new RuntimeException(t('totp_already_enabled'));
            }
            if (!extension_loaded('sodium')) {
                throw new RuntimeException(t('totp_sodium_unavailable'));
            }
            totp_encryption_key();
            $_SESSION['totp_setup'] = ['secret' => totp_generate_secret(),'started_at' => time()];
            flash('ok', t('totp_setup_started'));
        } elseif ($action === 'totp_confirm') {
            $setup = $_SESSION['totp_setup'] ?? null;
            if (!is_array($setup) || time() - (int)($setup['started_at'] ?? 0) > 600) {
                throw new RuntimeException(t('totp_invalid_or_expired'));
            }
            $step = totp_verify((string)$setup['secret'], (string)($_POST['code'] ?? ''));
            if ($step === null) {
                throw new RuntimeException(t('totp_invalid_or_expired'));
            }
            $enc = totp_encrypt_secret((string)$setup['secret']);
            $pdo = db();
            $pdo->beginTransaction();
            try {
                $save = $pdo->prepare('UPDATE users SET totp_secret_enc=?,totp_enabled_at=UTC_TIMESTAMP(),totp_last_step=? WHERE id=? AND totp_enabled_at IS NULL');
                $save->execute([$enc,$step,$u['id']]);
                if ($save->rowCount() !== 1) {
                    throw new RuntimeException(t('totp_already_enabled'));
                }$pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }throw $e;
            }
            unset($_SESSION['totp_setup']);
            totp_issue_trusted_device((int)$u['id']);
            add_history(null, '2FA enabled', null, 'TOTP enabled');
            flash('ok', t('totp_enabled'));
        } elseif ($action === 'totp_disable') {
            $pdo = db();
            $pdo->beginTransaction();
            try {
                $q = $pdo->prepare('SELECT password_hash,totp_secret_enc,totp_last_step FROM users WHERE id=? FOR UPDATE');
                $q->execute([$u['id']]);
                $row = $q->fetch(PDO::FETCH_ASSOC);
                if (!password_verify((string)($_POST['current'] ?? ''), (string)($row['password_hash'] ?? ''))) {
                    throw new RuntimeException(t('totp_password_incorrect'));
                }
                if (empty($row['totp_secret_enc'])) {
                    throw new RuntimeException(t('totp_not_enabled'));
                }if (($u['role'] ?? '') === 'admin' && admin_2fa_policy_active()) {
                    throw new RuntimeException(t('admin_2fa_cannot_disable'));
                }
                $secret = totp_decrypt_secret((string)$row['totp_secret_enc']);
                $last = $row['totp_last_step'] === null ? null : (int)$row['totp_last_step'];
                $step = totp_verify($secret, (string)($_POST['code'] ?? ''), null, $last);
                if ($step === null) {
                    throw new RuntimeException(t('totp_invalid_or_expired'));
                }
                $pdo->prepare('UPDATE users SET totp_secret_enc=NULL,totp_enabled_at=NULL,totp_last_step=NULL WHERE id=?')->execute([$u['id']]);
                $pdo->prepare('DELETE FROM trusted_devices WHERE user_id=?')->execute([$u['id']]);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }throw $e;
            }
            totp_clear_trusted_cookie();
            add_history(null, '2FA disabled');
            flash('ok', t('totp_disabled'));
        } elseif ($action === 'totp_remove_device') {
            $id = (int)($_POST['device_id'] ?? 0);
            $q = db()->prepare('SELECT token_hash FROM trusted_devices WHERE id=? AND user_id=?');
            $q->execute([$id,$u['id']]);
            $hash = $q->fetchColumn();
            if (!$hash) {
                throw new RuntimeException(t('totp_device_not_found'));
            }
            db()->prepare('DELETE FROM trusted_devices WHERE id=? AND user_id=?')->execute([$id,$u['id']]);
            $token = (string)($_COOKIE[totp_trusted_cookie_name()] ?? '');
            if ($token !== '' && hash_equals((string)$hash, hash('sha256', $token))) {
                totp_clear_trusted_cookie();
            }add_history(null, 'Trusted device removed', null, (string)$id);
            flash('ok', t('totp_device_removed'));
        } elseif ($action === 'totp_remove_all') {
            db()->prepare('DELETE FROM trusted_devices WHERE user_id=?')->execute([$u['id']]);
            totp_clear_trusted_cookie();
            add_history(null, 'All trusted devices removed');
            flash('ok', t('totp_devices_removed'));
        } else {
            $cur = (string)($_POST['current'] ?? '');
            $pw = (string)($_POST['new'] ?? '');
            $repeat = (string)($_POST['repeat'] ?? '');
            $q = db()->prepare('SELECT password_hash FROM users WHERE id=?');
            $q->execute([$u['id']]);
            $hash = (string)$q->fetchColumn();
            if (!password_verify($cur, $hash)) {
                throw new RuntimeException(t('totp_password_incorrect'));
            } elseif ($pw !== $repeat) {
                throw new RuntimeException(t('err_password_mismatch'));
            } elseif ($x = password_problem($pw)) {
                throw new RuntimeException($x);
            } else {
                db()->prepare('UPDATE users SET password_hash=?,must_change_pw=0 WHERE id=?')->execute([fn_password_hash($pw),$u['id']]);
                db()->prepare('DELETE FROM trusted_devices WHERE user_id=?')->execute([$u['id']]);
                totp_clear_trusted_cookie();
                session_rotate_after_password_change((int)$u['id']);
                add_history(null, 'Password changed', null, null, null, 'Other sessions signed out');
                flash('ok', t('password_changed_ok'));
                redirect('index.php');
            }
        }
    } catch (Throwable $e) {
        flash('error', user_error_message($e, 'password'));
    }
    redirect(app_url('password'));
}
$state = db()->prepare('SELECT totp_enabled_at,totp_secret_enc FROM users WHERE id=?');
$state->execute([$u['id']]);
$totpState = $state->fetch(PDO::FETCH_ASSOC) ?: [];
$totpEnabled = !empty($totpState['totp_enabled_at']);
$setup = $_SESSION['totp_setup'] ?? null;
if (is_array($setup) && time() - (int)($setup['started_at'] ?? 0) > 600) {
    unset($_SESSION['totp_setup']);
    $setup = null;
}$qrData = '';
$manualSecret = '';
if (is_array($setup) && !$totpEnabled && time() - (int)($setup['started_at'] ?? 0) <= 600) {
    $manualSecret = (string)$setup['secret'];
    try {
        $uri = 'otpauth://totp/'.rawurlencode('fnCtrl:'.$u['login']).'?secret='.rawurlencode($manualSecret).'&issuer=fnCtrl&algorithm=SHA1&digits=6&period=30';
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
    $devices = $q->fetchAll(PDO::FETCH_ASSOC);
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
<?php else:?><p><span class="status-pill active"><?=h(t('totp_active'))?></span></p><p><em><?=h(t('totp_recovery_warning'))?></em></p><h3><?=h(t('totp_trusted_devices'))?></h3><?php if (!$devices):?><p class="muted">—</p><?php else:?><div class="tablewrap"><table class="grid"><thead><tr><th><?=h(t('totp_device'))?></th><th><?=h(t('totp_ip'))?></th><th><?=h(t('totp_created'))?></th><th><?=h(t('totp_last_used'))?></th><th><?=h(t('totp_expires'))?></th><th><?=h(t('actions'))?></th></tr></thead><tbody><?php foreach ($devices as $device):?><tr><td><?=h(totp_device_label((string)$device['user_agent']))?></td><td><code><?=h($device['ip_address'])?></code></td><td><?=h(fmt_local($device['created_at']))?></td><td><?=h(fmt_local($device['last_used_at']))?></td><td><?=h(fmt_local($device['expires_at']))?></td><td><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="totp_remove_device"><input type="hidden" name="device_id" value="<?=(int)$device['id']?>"><button class="btn-danger btn-sm"><?=h(t('totp_remove'))?></button></form></td></tr><?php endforeach;?></tbody></table></div><?php endif;?><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="totp_remove_all"><button class="btn-secondary"><?=h(t('totp_remove_all'))?></button></form><hr><h3><?=h(t('totp_disable'))?></h3><form method="post"><?=csrf_field()?><input type="hidden" name="action" value="totp_disable"><label><?=h(t('current_password'))?><input type="password" name="current" autocomplete="current-password" required></label><label><?=h(t('totp_code'))?><input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" minlength="6" maxlength="6" required></label><button class="btn-danger"><?=h(t('totp_disable'))?></button></form><?php endif;?></section>
<?php page_footer();?>
