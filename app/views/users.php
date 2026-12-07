<?php
declare(strict_types=1);
$me = require_perm('admin.users');
$pdo = db();
function user_role_exists(string $key): bool
{
    $q = db()->prepare('SELECT COUNT(*) FROM roles WHERE `key`=?');
    $q->execute([$key]);
    return (int)$q->fetchColumn() > 0;
}
/** @param array<mixed> $me */
function user_is_admin_actor(array $me): bool
{
    return ($me['role'] ?? '') === 'admin';
}
/**
 * @param array<mixed> $me
 * @param array<mixed> $target
 */
function user_target_guard(array $me, array $target): void
{
    assert_protected_user_target_access((string)($me['login'] ?? ''), (string)($target['login'] ?? ''));
    if ($target['role'] === 'admin' && !user_is_admin_actor($me)) {
        throw new RuntimeException(t('admin_user_admin_only'));
    }
    // a non-admin user manager may not touch another user who holds any admin.* permission
    if (!user_is_admin_actor($me) && (int)($target['id'] ?? 0) !== (int)($me['id'] ?? 0) && user_holds_admin_permission($target)) {
        throw new RuntimeException(t('admin_user_admin_perm_only'));
    }
}
/**
 * a non-admin user manager may assign only roles without admin.* permissions.
 * @param array<mixed> $me
 */
function user_role_assign_guard(array $me, string $role): void
{
    if ($role === 'admin' && !user_is_admin_actor($me)) {
        throw new RuntimeException(t('admin_role_admin_only'));
    } if (!user_is_admin_actor($me) && role_grants_admin_permission($role)) {
        throw new RuntimeException(t('admin_role_admin_perm_only'));
    }
}
/** a login can be given to a user only when no other user has it and it is not reserved.
 * A login is reserved when the audit trail still records it (a deleted user, or a login that was renamed away),
 * so a new person never inherits another person's history. */
function user_login_available_guard(PDO $pdo, string $login, int $exceptId = 0): void
{
    $q = $pdo->prepare('SELECT COUNT(*) FROM users WHERE login=? AND id<>?');
    $q->execute([$login,$exceptId]);
    if ((int)$q->fetchColumn() > 0) {
        throw new RuntimeException(t('login_in_use'));
    }
    $q = $pdo->prepare("SELECT COUNT(*) FROM history WHERE user_login=? OR (event_type='User deleted' AND new_value=?)");
    $q->execute([$login,$login]);
    if ((int)$q->fetchColumn() > 0) {
        throw new RuntimeException(t('login_reserved'));
    }
}
function user_display_name_guard(string $name): void
{
    if (mb_strlen($name, 'UTF-8') > 120) {
        throw new RuntimeException(t('err_field_too_long', ['field' => t('display_name'),'max' => '120']));
    }
}
function user_last_admin_guard(PDO $pdo, int $id): void
{
    $q = $pdo->prepare("SELECT COUNT(*) FROM users WHERE active=1 AND role='admin' AND id<>? AND deleted_at IS NULL");
    $q->execute([$id]);
    if ((int)$q->fetchColumn() < 1) {
        throw new RuntimeException(t('last_active_admin'));
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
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
            user_role_assign_guard($me, $role);
            user_display_name_guard($name);
            user_login_available_guard($pdo, $login);
            if (!in_array($lang, ['en','pt','nl'], true)) {
                $lang = 'en';
            }if ($x = password_problem($pw)) {
                throw new RuntimeException($x);
            }
            // licence user limit (admins included); the lock keeps two parallel creations from both passing
            license_with_user_slot($pdo, static function () use ($pdo, $login, $name, $pw, $role, $lang): void {
                $pdo->prepare('INSERT INTO users(login,display_name,password_hash,role,language,must_change_pw) VALUES(?,?,?,?,?,1)')->execute([$login,$name,fn_password_hash($pw),$role,$lang]);
            });
            add_history(null, 'User created', null, $login, null, $name);
            flash('ok', t('action_completed'));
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
            return;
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
            return;
        }flash('error', user_error_message($e, 'users'));
        redirect(app_url('users'));
    }
}
$showDeleted = ($_GET['deleted'] ?? '') === '1';
$rowsQ = $pdo->prepare('SELECT id,login,display_name,role,active,last_login_at,language,totp_enabled_at FROM users WHERE '.($showDeleted ? 'deleted_at IS NOT NULL' : 'deleted_at IS NULL').' ORDER BY active DESC,role,login');
$rowsQ->execute();
$rows = $rowsQ->fetchAll(PDO::FETCH_ASSOC);
$roles = roles_all();
$recentLoginAttempts = pdo_query($pdo, 'SELECT ip,login,COUNT(*) failures,MAX(created_at) last_attempt FROM login_attempts WHERE success=0 AND created_at>=UTC_TIMESTAMP()-INTERVAL 15 MINUTE GROUP BY ip,login HAVING COUNT(*)>0 ORDER BY failures DESC,last_attempt DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
$permRows = pdo_query($pdo, 'SELECT user_id,perm,allowed FROM user_permissions')->fetchAll(PDO::FETCH_ASSOC);
$permissionsByUser = [];
foreach ($permRows as $r) {
    $permissionsByUser[(int)$r['user_id']][$r['perm']] = (int)$r['allowed'];
}
$rolePermRows = pdo_query($pdo, 'SELECT role_key,perm,allowed FROM role_permissions')->fetchAll(PDO::FETCH_ASSOC);
$rolePerms = [];
foreach ($rolePermRows as $r) {
    $rolePerms[$r['role_key']][$r['perm']] = (int)$r['allowed'];
}
$groups = ['dashboard' => ['dashboard.view'],'shipments' => ['shipments.view','shipments.create','shipments.assign_responsible','shipments.print','shipments.correct','shipments.cancel','shipments.export'],'loading' => ['loading.view','loading.confirm','loading.assign_responsible','loading.manual_entry'],'customers' => ['customers.view','customers.edit','customers.export'],'carriers' => ['carriers.view','carriers.edit','carriers.export'],'history' => ['history.view'],'reports' => ['reports.view','reports.export'],'admin' => ['admin.users','admin.settings','admin.updates','admin.database','admin.integrity','admin.page_setup']];
$pageTab = (($_GET['tab'] ?? '') === 'matrix' && user_is_admin_actor($me)) ? 'matrix' : 'users';
page_header(t('admin_users'));
?>
<nav class="admin-tabs"><a class="<?= $pageTab === 'users' ? 'active' : '' ?>" href="<?=h(app_url('users'))?>"><?=h(t('users_tab'))?></a><?php if (user_is_admin_actor($me)):?><a class="<?= $pageTab === 'matrix' ? 'active' : '' ?>" href="<?=h(app_url('users', ['tab' => 'matrix']))?>"><?=h(t('roles_matrix_tab'))?></a><?php endif;?></nav>
<?php if ($pageTab === 'users'):?>
<div class="users-page-heading"><h2><?=h(t('admin_users'))?></h2><button type="button" class="btn-primary" data-user-dialog="create"><?=h(t('users_add_title'))?></button></div>
<div class="users-list-heading"><h2><?=h(t('existing_users'))?></h2><a class="btn btn-secondary btn-sm" href="<?=h(app_url('users', ['deleted' => $showDeleted ? '0' : '1']))?>"><?=h($showDeleted ? t('hide_deleted') : t('show_deleted'))?></a></div>
<div class="tablewrap users-table-wrap"><table class="grid users-table"><caption class="sr-only"><?=h(t('admin_users'))?></caption><thead><tr><th><?=h(t('login'))?></th><th><?=h(t('name'))?></th><th><?=h(t('role'))?></th><th><?=h(t('status'))?></th><th><?=h(t('totp_admin_column'))?></th><th><?=h(t('last_login'))?></th><th><?=h(t('actions'))?></th></tr></thead><tbody>
<?php foreach ($rows as $r):$isMe = (int)$r['id'] === (int)$me['id'];
    $isProtected = is_protected_user_login((string)$r['login']);
    $protectedByOther = $isProtected && mb_strtolower((string)($me['login'] ?? '')) !== mb_strtolower((string)$r['login']);
    $targetAdmin = $r['role'] === 'admin';
    $over = $permissionsByUser[(int)$r['id']] ?? [];
    $custom = false;
    foreach (permission_catalog() as $perm) {
        if (isset($over[$perm]) && (($over[$perm] === 1) !== (bool)($rolePerms[$r['role']][$perm] ?? permission_default($r['role'], $perm)))) {
            $custom = true;
        }
    }?><tr><td data-label="<?=h(t('login'))?>"><?=h($r['login'])?><?=$isProtected ? ' <span class="protected-user-lock" title="'.h(t('protected_user_label')).'" aria-label="'.h(t('protected_user_label')).'">🔒</span>' : ''?><?=$isMe ? ' <span class="muted">('.h(t('you')).')</span>' : ''?></td><td data-label="<?=h(t('name'))?>"><?=h($r['display_name'])?></td><td data-label="<?=h(t('role'))?>"><?php $roleLabel = '';
    foreach ($roles as $role) {
        if ($role['key'] === $r['role']) {
            $roleLabel = role_name($role);
        }
    }?><?=h($roleLabel ?: $r['role'])?><?php if ($custom):?> <span class="personalized-badge"><?=h(t('personalized'))?></span><?php endif;?></td><td data-label="<?=h(t('status'))?>"><span class="status-pill <?=((int)$r['active'] === 1 ? 'active' : 'inactive')?>"><?=h((int)$r['active'] === 1 ? t('active') : t('inactive'))?></span></td><td data-label="<?=h(t('totp_admin_column'))?>"><span class="status-pill <?=!empty($r['totp_enabled_at']) ? 'active' : 'inactive'?>"><?=h(!empty($r['totp_enabled_at']) ? t('totp_active') : t('totp_inactive'))?></span></td><td class="date-cell" data-label="<?=h(t('last_login'))?>"><?=h(fmt_local($r['last_login_at'] ?? null))?></td><td data-label="<?=h(t('actions'))?>" class="user-row-actions"><div class="user-row-actions-inner"><?php if (!$showDeleted):?><button type="button" class="btn-secondary btn-sm" data-user-dialog="edit" data-user-id="<?=(int)$r['id']?>" <?=$protectedByOther ? 'disabled title="'.h(t('protected_user_locked')).'"' : ''?>><?=h(t('edit'))?></button><?php if (!$isMe):?><button type="button" class="btn-danger btn-sm" data-user-dialog="delete" data-user-id="<?=(int)$r['id']?>" <?=$protectedByOther ? 'disabled title="'.h(t('protected_user_locked')).'"' : ''?>><?=h(t('delete'))?></button><?php endif;?><?php else:?><span class="muted">—</span><?php endif;?></div></td></tr><?php endforeach;?>
</tbody></table></div>
<?php /* the user list comes first; rules and recent failed sign-in attempts follow it */ ?><section class="card user-rules"><h2><?=h(t('user_rules'))?></h2><p><?=h(t('user_rules_text'))?></p></section><?php if (user_is_admin_actor($me)):?><section class="card"><h2><?=h(t('login_unblock_title'))?></h2><?php if (!$recentLoginAttempts):?><p class="muted">—</p><?php else:?><div class="tablewrap login-attempts-wrap"><table class="grid login-attempts-table"><thead><tr><th><?=h(t('login_attempt_ip'))?></th><th><?=h(t('login_attempt_login'))?></th><th><?=h(t('login_attempt_failures'))?></th><th><?=h(t('actions'))?></th></tr></thead><tbody><?php foreach ($recentLoginAttempts as $attempt):?><tr><td data-label="<?=h(t('login_attempt_ip'))?>"><code><?=h($attempt['ip'])?></code></td><td data-label="<?=h(t('login_attempt_login'))?>"><?=h($attempt['login'])?></td><td data-label="<?=h(t('login_attempt_failures'))?>"><?= (int)$attempt['failures'] ?></td><td data-label="<?=h(t('actions'))?>"><form method="post" class="inline"><?=csrf_field()?><input type="hidden" name="action" value="unblock_pair"><input type="hidden" name="ip" value="<?=h($attempt['ip'])?>"><input type="hidden" name="login" value="<?=h($attempt['login'])?>"><button class="btn-secondary btn-sm"><?=h(t('login_unblock_pair'))?></button></form> <form method="post" class="inline"><?=csrf_field()?><input type="hidden" name="action" value="unblock_ip"><input type="hidden" name="ip" value="<?=h($attempt['ip'])?>"><button class="btn-secondary btn-sm"><?=h(t('login_unblock_ip'))?></button></form></td></tr><?php endforeach;?></tbody></table></div><?php endif;?></section><?php endif;?>
<dialog id="userDialog" class="admin-dialog" data-label-load-error="<?=h(t('request_failed'))?>" data-label-temp="<?=h(t('temporary_password_once'))?>"><div class="dialog-content" data-dialog-content><p><?=h(t('loading'))?>…</p></div></dialog>
<?php else:?>
<form method="post" class="matrix-form" id="role-matrix-form"><?=csrf_field()?><input type="hidden" name="action" value="save_matrix"><div class="matrix-toolbar"><span></span><div><a class="btn btn-secondary btn-pill" href="<?=h(app_url('users'))?>"><?=h(t('cancel'))?></a> <button class="btn-primary btn-pill"><?=h(t('save'))?></button></div></div><section class="card role-matrix-card"><div class="matrix-card-heading"><div><h2><?=h(t('role_matrix_title'))?></h2><p><?=h(t('role_matrix_intro'))?></p></div><button type="button" class="btn-secondary btn-pill" data-role-dialog="create">＋ <?=h(t('new_role'))?></button></div><div class="tablewrap role-matrix-wrap"><table class="role-matrix"><thead><tr><th><?=h(t('permission'))?></th><?php foreach ($roles as $role):?><th class="<?= $role['key'] === 'admin' ? 'admin-role-col' : '' ?>"><div class="role-col-head"><span><?=h(role_name($role))?></span><?php if (!(int)$role['is_system']):?><button type="button" class="role-menu-trigger" data-role-dialog="rename" data-role-key="<?=h($role['key'])?>" data-name-en="<?=h($role['name_en'])?>" data-name-pt="<?=h($role['name_pt'])?>" data-name-nl="<?=h($role['name_nl'])?>" aria-label="<?=h(t('role_actions'))?>">⋯</button><?php endif;?></div></th><?php endforeach;?></tr></thead><tbody><?php foreach ($groups as $group => $perms):?><tr class="matrix-group"><th colspan="<?=count($roles) + 1?>"><?=h(t('perm_group_'.$group))?></th></tr><?php foreach ($perms as $perm):?><tr><th class="matrix-permission-label"><?=h(t('perm_'.str_replace('.', '_', $perm)))?></th><?php foreach ($roles as $role):$key = (string)$role['key'];
    $allowed = $rolePerms[$key][$perm] ?? role_permission_default($key, $perm);
    $locked = $key === 'admin';?><td class="<?= $key === 'admin' ? 'admin-role-col' : '' ?>"><input type="checkbox" name="matrix[<?=h($key)?>][]" value="<?=h($perm)?>" data-matrix-perm="<?=h($perm)?>" aria-label="<?=h(role_name($role).' · '.t('perm_'.str_replace('.', '_', $perm)))?>" <?=$allowed ? 'checked' : ''?> <?=$locked ? 'disabled' : ''?>></td><?php endforeach;?></tr><?php endforeach;?><?php endforeach;?></tbody></table></div><p class="matrix-dependency-note"><?=h(t('permission_dependencies_note'))?></p></section><div class="matrix-toolbar matrix-bottom"><span></span><div><a class="btn btn-secondary btn-pill" href="<?=h(app_url('users'))?>"><?=h(t('cancel'))?></a> <button class="btn-primary btn-pill"><?=h(t('save'))?></button></div></div></form>
<dialog id="roleDialog" class="admin-dialog" data-label-create="<?=h(t('new_role'))?>" data-label-rename="<?=h(t('rename_role'))?>" data-label-en="<?=h(t('role_name_en'))?>" data-label-pt="<?=h(t('role_name_pt'))?>" data-label-nl="<?=h(t('role_name_nl'))?>" data-label-copy="<?=h(t('copy_permissions_from'))?>" data-label-operator="<?=h(t('role_operator'))?>" data-label-viewer="<?=h(t('role_viewer'))?>" data-label-none="<?=h(t('none'))?>" data-label-cancel="<?=h(t('cancel'))?>" data-label-save="<?=h(t('save'))?>" data-label-delete="<?=h(t('delete_role'))?>" data-label-load-error="<?=h(t('request_failed'))?>"><div class="dialog-content" data-role-dialog-content></div></dialog>
<?php endif;?>
<script src="<?=h(asset_url('assets/admin-users.js'))?>"></script>
<?php page_footer(); ?>
