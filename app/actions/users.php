<?php

declare(strict_types=1);

/**
 * Set up by app/pages/users.php (shared request setup, same scope):
 * @var array<mixed> $me
 * @var PDO $pdo
 */

// ARC-02: POST handling for the 'users' page. Runs from public/index.php after the route permission and the central
// CSRF check, with app/pages/users.php already loaded. A request that does not redirect or exit here goes on to
// render app/views/users.php in the same scope.
csrf_check();
$action = (string)($_POST['action'] ?? '');
try {
    if ($action === 'add') {
        $login = mb_strtolower(trim((string)($_POST['login'] ?? '')));
        $name = trim((string)($_POST['display_name'] ?? ''));
        $role = (string)($_POST['role'] ?? 'operator');
        $pw = (string)($_POST['password'] ?? '');
        $lang = (string)($_POST['language'] ?? 'en');
        if (!preg_match('/^[a-z0-9._-]{2,64}$/', $login) || $name === '' || !user_role_exists($role)) {
            throw new RuntimeException(t('invalid_user_details'));
        }
        // 2.8.0: e-mail address (password reset, invitation); with an invitation the user chooses the password
        $email = user_email_input((string)($_POST['email'] ?? ''));
        $invite = !empty($_POST['send_invite']) && $email !== '' && mail_feature('invite');
        if ($invite) {
            $pw = bin2hex(random_bytes(24));
        }
        user_role_assign_guard($me, $role);
        user_display_name_guard($name);
        user_login_available_guard($pdo, $login);
        if (!in_array($lang, ['en','pt','nl'], true)) {
            $lang = 'en';
        }if ($x = password_problem($pw)) {
            throw new RuntimeException($x);
        }
        // licence user limit (admins included); the lock keeps two parallel creations from both passing
        license_with_user_slot($pdo, static function () use ($pdo, $login, $name, $pw, $role, $lang, $email, $invite): void {
            if (db_column_exists('users', 'email')) {
                $pdo->prepare('INSERT INTO users(login,display_name,password_hash,role,language,must_change_pw,email) VALUES(?,?,?,?,?,?,?)')->execute([$login,$name,fn_password_hash($pw),$role,$lang,$invite ? 0 : 1,$email]);
            } else {
                $pdo->prepare('INSERT INTO users(login,display_name,password_hash,role,language,must_change_pw) VALUES(?,?,?,?,?,1)')->execute([$login,$name,fn_password_hash($pw),$role,$lang]);
            }
        });
        add_history(null, 'User created', null, $login, null, $name);
        if ($invite) {
            $q = $pdo->prepare('SELECT id FROM users WHERE login=? AND deleted_at IS NULL');
            $q->execute([$login]);
            $sent = password_invite_send((int)$q->fetchColumn());
            // not sent: the account exists with an unknown password; "Generate temporary password" still works
            flash($sent ? 'ok' : 'error', $sent ? t('user_invite_sent', ['email' => $email]) : t('user_invite_failed'));
        } else {
            flash('ok', t('action_completed'));
        }
    } elseif ($action === 'edit_user') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id < 1) {
            throw new RuntimeException(t('invalid_user_action'));
        }if ($id === (int)$me['id'] && (array_key_exists('role', $_POST) || array_key_exists('active', $_POST))) {
            throw new RuntimeException(t('permissions_self_denied'));
        }
        // a possible reactivation is counted and saved under the licence seat lock (see license_user_lock)
        $seatLock = $id !== (int)$me['id'] && isset($_POST['active']);
        if ($seatLock) {
            license_user_lock($pdo);
        }
        try {
            $pdo->beginTransaction();
            try {
                $q = $pdo->prepare('SELECT id,login,role,active FROM users WHERE id=? AND deleted_at IS NULL FOR UPDATE');
                $q->execute([$id]);
                $target = $q->fetch(PDO::FETCH_ASSOC);
                if (!$target) {
                    throw new RuntimeException(t('user_not_found'));
                }user_target_guard($me, $target);
                $login = mb_strtolower(trim((string)($_POST['login'] ?? '')));
                $name = trim((string)($_POST['display_name'] ?? ''));
                $lang = (string)($_POST['language'] ?? 'en');
                if (!preg_match('/^[a-z0-9._-]{2,64}$/', $login) || $name === '' || !in_array($lang, ['en','pt','nl'], true)) {
                    throw new RuntimeException(t('invalid_user_details'));
                }
                user_display_name_guard($name);
                if ($login !== mb_strtolower((string)$target['login'])) {
                    user_login_available_guard($pdo, $login, $id);
                }
                $role = $target['role'];
                $active = (int)$target['active'];
                $roleChanged = false;
                if ($id !== (int)$me['id']) {
                    $requested = (string)($_POST['role'] ?? $role);
                    if (!user_role_exists($requested)) {
                        throw new RuntimeException(t('invalid_role'));
                    }if ($requested !== $role) {
                        user_role_assign_guard($me, $requested);
                    }
                    $newActive = $id === (int)$me['id'] ? $active : (isset($_POST['active']) ? 1 : 0);
                    if ($target['role'] === 'admin' && $active === 1 && ($requested !== 'admin' || $newActive === 0)) {
                        user_last_admin_guard($pdo, $id);
                    }
                    if ($active === 0 && $newActive === 1) {
                        license_assert_user_slot($pdo);
                    } // reactivating takes a licence seat
                    $roleChanged = $requested !== $role;
                    $role = $requested;
                    $active = $newActive;
                }
                $pdo->prepare('UPDATE users SET login=?,display_name=?,language=?,role=?,active=? WHERE id=?')->execute([$login,$name,$lang,$role,$active,$id]);
                if (array_key_exists('email', $_POST) && db_column_exists('users', 'email')) {
                    $pdo->prepare('UPDATE users SET email=? WHERE id=?')->execute([user_email_input((string)$_POST['email']), $id]);
                }
                if (mb_strtolower((string)$target['login']) === mb_strtolower((string)($me['login'] ?? '')) && mb_strtolower((string)$target['login']) !== mb_strtolower($login)) {
                    replace_protected_user_login((string)$target['login'], $login);
                }
                if ($roleChanged) {
                    $pdo->prepare('DELETE FROM user_permissions WHERE user_id=?')->execute([$id]);
                }
                if ((int)$target['active'] === 1 && $active === 0) {
                    $pdo->prepare('DELETE FROM user_sessions WHERE user_id=?')->execute([$id]);
                    $pdo->prepare('DELETE FROM trusted_devices WHERE user_id=?')->execute([$id]);
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }throw $e;
            }
        } finally {
            if ($seatLock) {
                license_user_unlock($pdo);
            }
        }
        if ($roleChanged) {
            add_history(null, 'User role changed', $target['role'], $role, null, 'User ID '.$id);
        }if ((int)$target['active'] !== $active) {
            add_history(null, 'User status changed', (int)$target['active'], $active, null, 'User ID '.$id);
        }add_history(null, 'User profile updated', $target['login'], $login, null, 'User ID '.$id);
        flash('ok', t('user_saved'));
    } elseif ($action === 'save_user_permissions' || $action === 'restore_user_permissions') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id < 1 || $id === (int)$me['id']) {
            throw new RuntimeException(t('permissions_self_denied'));
        }
        $pdo->beginTransaction();
        try {
            $q = $pdo->prepare('SELECT id,login,role FROM users WHERE id=? AND deleted_at IS NULL FOR UPDATE');
            $q->execute([$id]);
            $target = $q->fetch(PDO::FETCH_ASSOC);
            if (!$target) {
                throw new RuntimeException(t('user_not_found'));
            }user_target_guard($me, $target);
            $oldQ = $pdo->prepare('SELECT perm,allowed FROM user_permissions WHERE user_id=?');
            $oldQ->execute([$id]);
            $old = [];
            foreach ($oldQ->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $old[$r['perm']] = (int)$r['allowed'];
            }
            $pdo->prepare('DELETE FROM user_permissions WHERE user_id=?'.(user_is_admin_actor($me) ? '' : " AND perm NOT LIKE 'admin.%'"))->execute([$id]);
            if ($action === 'save_user_permissions') {
                $selected = $_POST['perms'] ?? [];
                if (!is_array($selected)) {
                    $selected = [];
                }$selected = normalize_permission_selection(array_map('strval', $selected));
                foreach (permission_catalog() as $perm) {
                    if (str_starts_with($perm, 'admin.') && !user_is_admin_actor($me)) {
                        continue;
                    }$value = in_array($perm, $selected, true);
                    $default = role_permission_default((string)$target['role'], $perm);
                    if ($value !== $default) {
                        $pdo->prepare('INSERT INTO user_permissions(user_id,perm,allowed) VALUES(?,?,?)')->execute([$id,$perm,$value ? 1 : 0]);
                    }
                }
            }
            add_history(null, 'User permissions changed', $old, $action === 'restore_user_permissions' ? [] : $selected, null, 'Permissions for '.$target['login']);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }throw $e;
        }
        flash('ok', $action === 'restore_user_permissions' ? t('user_permissions_restored') : t('permissions_saved'));
    } elseif ($action === 'temporary_password') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id < 1 || $id === (int)$me['id']) {
            throw new RuntimeException(t('invalid_user_action'));
        }
        $q = $pdo->prepare('SELECT id,login,role FROM users WHERE id=? AND deleted_at IS NULL');
        $q->execute([$id]);
        $target = $q->fetch(PDO::FETCH_ASSOC);
        if (!$target) {
            throw new RuntimeException(t('user_not_found'));
        }user_target_guard($me, $target);
        $temporary = 'Fn!'.bin2hex(random_bytes(6));
        $pdo->prepare('UPDATE users SET password_hash=?,must_change_pw=1,failed_logins=0,locked_until=NULL WHERE id=?')->execute([fn_password_hash($temporary),$id]);
        $pdo->prepare('DELETE FROM user_sessions WHERE user_id=?')->execute([$id]);
        $pdo->prepare('DELETE FROM trusted_devices WHERE user_id=?')->execute([$id]);
        add_history(null, 'Temporary password generated', null, (string)$id, null, 'Temporary password issued');
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true,'password' => $temporary]);
        exit; // ARC-02: an action ends the request with exit (a return would fall through to the view)
    } elseif ($action === 'delete_user') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id < 1 || $id === (int)$me['id']) {
            throw new RuntimeException(t('delete_self_denied'));
        }
        $pdo->beginTransaction();
        try {
            $q = $pdo->prepare('SELECT id,login,role,active FROM users WHERE id=? AND deleted_at IS NULL FOR UPDATE');
            $q->execute([$id]);
            $target = $q->fetch(PDO::FETCH_ASSOC);
            if (!$target) {
                throw new RuntimeException(t('user_not_found'));
            }user_target_guard($me, $target);
            if (trim((string)($_POST['confirm_login'] ?? '')) !== $target['login']) {
                throw new RuntimeException(t('delete_login_mismatch'));
            }
            if ($target['role'] === 'admin' && (int)$target['active'] === 1) {
                user_last_admin_guard($pdo, $id);
            }
            $pdo->prepare('UPDATE users SET active=0,login=?,password_hash=?,deleted_at=UTC_TIMESTAMP(),totp_secret_enc=NULL,totp_enabled_at=NULL,totp_last_step=NULL WHERE id=?')->execute(['deleted-'.$id,'',$id]);
            $pdo->prepare('DELETE FROM user_permissions WHERE user_id=?')->execute([$id]);
            $pdo->prepare('DELETE FROM user_sessions WHERE user_id=?')->execute([$id]);
            $pdo->prepare('DELETE FROM trusted_devices WHERE user_id=?')->execute([$id]);
            add_history(null, 'User deleted', null, $target['login'], null, 'Anonymized user ID '.$id.'; original login '.$target['login']);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }throw $e;
        }
        flash('ok', t('user_deleted'));
    } elseif ($action === 'save_matrix') {
        if (!user_is_admin_actor($me)) {
            throw new RuntimeException(t('admin_user_admin_only'));
        }
        $matrix = $_POST['matrix'] ?? [];
        if (!is_array($matrix)) {
            $matrix = [];
        }$pdo->beginTransaction();
        try {
            foreach (roles_all() as $role) {
                $key = (string)$role['key'];
                if ($key === 'admin') {
                    $pdo->prepare("UPDATE role_permissions SET allowed=1 WHERE role_key='admin'")->execute();
                    continue;
                }
                $selected = is_array($matrix[$key] ?? null) ? array_map('strval', $matrix[$key]) : [];
                $selected = normalize_permission_selection($selected);
                $pdo->prepare('DELETE FROM role_permissions WHERE role_key=?')->execute([$key]);
                foreach (permission_catalog() as $perm) {
                    $allowed = in_array($perm, $selected, true) ? 1 : 0;
                    if ($key === 'admin') {
                        $allowed = 1;
                    }$pdo->prepare('INSERT INTO role_permissions(role_key,perm,allowed) VALUES(?,?,?)')->execute([$key,$perm,$allowed]);
                }
                add_history(null, 'Role permissions changed', null, $selected, null, 'Permissions changed for role '.$key);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }throw $e;
        }
        flash('ok', t('role_matrix_saved'));
    } elseif ($action === 'create_role') {
        if (!user_is_admin_actor($me)) {
            throw new RuntimeException(t('admin_user_admin_only'));
        }
        $en = trim((string)($_POST['name_en'] ?? ''));
        $pt = trim((string)($_POST['name_pt'] ?? ''));
        $nl = trim((string)($_POST['name_nl'] ?? ''));
        $source = (string)($_POST['copy_from'] ?? 'none');
        if ($en === '' || $pt === '' || $nl === '' || !in_array($source, ['operator','viewer','none'], true)) {
            throw new RuntimeException(t('role_invalid_names'));
        }
        $slugSource = function_exists('iconv') ? (iconv('UTF-8', 'ASCII//TRANSLIT', $en) ?: $en) : $en;
        $key = strtolower(trim((string)preg_replace('/[^a-z0-9]+/i', '-', $slugSource), '-'));
        $key = substr($key, 0, 33);
        if ($key === '' || in_array($key, ['admin','operator','viewer'], true)) {
            throw new RuntimeException(t('role_invalid_names'));
        }$key .= '-'.substr(bin2hex(random_bytes(3)), 0, 6);
        $pdo->prepare('INSERT INTO roles(`key`,name_en,name_pt,name_nl,is_system) VALUES(?,?,?,?,0)')->execute([$key,$en,$pt,$nl]);
        foreach (permission_catalog() as $perm) {
            $allowed = $source === 'none' ? 0 : (role_permission_default($source, $perm) ? 1 : 0);
            $pdo->prepare('INSERT INTO role_permissions(role_key,perm,allowed) VALUES(?,?,?)')->execute([$key,$perm,$allowed]);
        }add_history(null, 'Role created', null, $key, null, $en);
        flash('ok', t('role_created'));
    } elseif ($action === 'rename_role') {
        if (!user_is_admin_actor($me)) {
            throw new RuntimeException(t('admin_user_admin_only'));
        }
        $key = (string)($_POST['role_key'] ?? '');
        $q = $pdo->prepare('SELECT is_system FROM roles WHERE `key`=?');
        $q->execute([$key]);
        $system = $q->fetchColumn();
        if ($system === false) {
            throw new RuntimeException(t('role_not_found'));
        }if ((int)$system === 1) {
            throw new RuntimeException(t('system_role_locked'));
        }
        $names = [trim((string)($_POST['name_en'] ?? '')),trim((string)($_POST['name_pt'] ?? '')),trim((string)($_POST['name_nl'] ?? ''))];
        if (in_array('', $names, true)) {
            throw new RuntimeException(t('role_invalid_names'));
        }
        $pdo->prepare('UPDATE roles SET name_en=?,name_pt=?,name_nl=? WHERE `key`=?')->execute([...$names,$key]);
        add_history(null, 'Role renamed', null, $key, null, implode(' / ', $names));
        flash('ok', t('role_saved'));
    } elseif ($action === 'delete_role') {
        if (!user_is_admin_actor($me)) {
            throw new RuntimeException(t('admin_user_admin_only'));
        }
        $key = (string)($_POST['role_key'] ?? '');
        $q = $pdo->prepare('SELECT is_system FROM roles WHERE `key`=?');
        $q->execute([$key]);
        $system = $q->fetchColumn();
        if ($system === false) {
            throw new RuntimeException(t('role_not_found'));
        }if ((int)$system === 1) {
            throw new RuntimeException(t('system_role_locked'));
        }
        $q = $pdo->prepare('SELECT COUNT(*) FROM users WHERE role=? AND deleted_at IS NULL');
        $q->execute([$key]);
        $count = (int)$q->fetchColumn();
        if ($count > 0) {
            throw new RuntimeException(t('role_in_use', ['count' => (string)$count]));
        }$pdo->prepare('DELETE FROM roles WHERE `key`=?')->execute([$key]);
        add_history(null, 'Role deleted', null, $key);
        flash('ok', t('role_deleted'));
    } elseif ($action === 'unblock_pair' || $action === 'unblock_ip') {
        if (!user_is_admin_actor($me)) {
            throw new RuntimeException(t('admin_user_admin_only'));
        }$ip = trim((string)($_POST['ip'] ?? ''));
        $login = mb_strtolower(trim((string)($_POST['login'] ?? '')));
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw new RuntimeException(t('invalid_user_action'));
        }
        if ($action === 'unblock_pair') {
            $pdo->prepare('DELETE FROM login_attempts WHERE ip=? AND login=?')->execute([$ip,$login]);
        } else {
            $pdo->prepare('DELETE FROM login_attempts WHERE ip=?')->execute([$ip]);
        }add_history(null, 'Login attempts unblocked', null, 'IP='.$ip.'; login='.$login);
        flash('ok', t('login_unblocked'));
    }
    if (in_array($action, ['edit_user','save_user_permissions','restore_user_permissions'], true) && str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true,'message' => t('user_saved')]);
        exit;
    }
    redirect(app_url('users'));
} catch (Throwable $e) {
    if (function_exists('role_permission_matrix_reset')) {
        role_permission_matrix_reset();
    } /* the saved role matrix may have been rolled back */if ($action === 'temporary_password' || (in_array($action, ['edit_user','save_user_permissions','restore_user_permissions'], true) && str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json'))) {
        http_response_code(422);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false,'error' => user_error_message($e, 'users')]);
        exit;
    }flash('error', user_error_message($e, 'users'));
    redirect(app_url('users'));
}
