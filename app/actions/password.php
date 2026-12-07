<?php

declare(strict_types=1);

/**
 * Set up by app/pages/password.php (shared request setup, same scope):
 * @var array<mixed> $u
 */

// ARC-02: POST handling for the 'password' page. Runs from public/index.php after the route permission and the central
// CSRF check, with app/pages/password.php already loaded. A request that does not redirect or exit here goes on to
// render app/views/password.php in the same scope.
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
