<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/pages/users.php';
/**
 * Set up by app/pages/users.php (shared request setup, same scope):
 * @var array<mixed> $me
 * @var PDO $pdo
 */
$showDeleted = ($_GET['deleted'] ?? '') === '1';
$rowsQ = $pdo->prepare('SELECT id,login,display_name,role,active,last_login_at,language,totp_enabled_at FROM users WHERE '.($showDeleted ? 'deleted_at IS NOT NULL' : 'deleted_at IS NULL').' ORDER BY active DESC,role,login');
$rowsQ->execute();
$rows = fetch_rows($rowsQ);
$roles = roles_all();
$recentLoginAttempts = fetch_rows(pdo_query($pdo, 'SELECT ip,login,COUNT(*) failures,MAX(created_at) last_attempt FROM login_attempts WHERE success=0 AND created_at>=UTC_TIMESTAMP()-INTERVAL 15 MINUTE GROUP BY ip,login HAVING COUNT(*)>0 ORDER BY failures DESC,last_attempt DESC LIMIT 100'));
$permRows = fetch_rows(pdo_query($pdo, 'SELECT user_id,perm,allowed FROM user_permissions'));
$permissionsByUser = [];
foreach ($permRows as $r) {
    $permissionsByUser[to_int($r['user_id'])][to_str($r['perm'])] = to_int($r['allowed']);
}
$rolePermRows = fetch_rows(pdo_query($pdo, 'SELECT role_key,perm,allowed FROM role_permissions'));
$rolePerms = [];
foreach ($rolePermRows as $r) {
    $rolePerms[to_str($r['role_key'])][to_str($r['perm'])] = to_int($r['allowed']);
}
$groups = ['dashboard' => ['dashboard.view'],'shipments' => ['shipments.view','shipments.create','shipments.assign_responsible','shipments.print','shipments.email','shipments.correct','shipments.cancel','shipments.export'],'loading' => ['loading.view','loading.confirm','loading.assign_responsible','loading.manual_entry'],'customers' => ['customers.view','customers.edit','customers.export'],'carriers' => ['carriers.view','carriers.edit','carriers.export'],'history' => ['history.view'],'reports' => ['reports.view','reports.export'],'admin' => ['admin.users','admin.settings','admin.updates','admin.database','admin.integrity','admin.page_setup']];
$pageTab = (($_GET['tab'] ?? '') === 'matrix' && user_is_admin_actor($me)) ? 'matrix' : 'users';
page_header(t('admin_users'));
?>
<nav class="admin-tabs"><a class="<?= $pageTab === 'users' ? 'active' : '' ?>" href="<?=h(app_url('users'))?>"><?=h(t('users_tab'))?></a><?php if (user_is_admin_actor($me)):?><a class="<?= $pageTab === 'matrix' ? 'active' : '' ?>" href="<?=h(app_url('users', ['tab' => 'matrix']))?>"><?=h(t('roles_matrix_tab'))?></a><?php endif;?></nav>
<?php if ($pageTab === 'users'):?>
<div class="users-page-heading"><h2><?=h(t('admin_users'))?></h2><button type="button" class="btn-primary" data-user-dialog="create"><?=h(t('users_add_title'))?></button></div>
<div class="users-list-heading"><h2><?=h(t('existing_users'))?></h2><a class="btn btn-secondary btn-sm" href="<?=h(app_url('users', ['deleted' => $showDeleted ? '0' : '1']))?>"><?=h($showDeleted ? t('hide_deleted') : t('show_deleted'))?></a></div>
<div class="tablewrap users-table-wrap"><table class="grid users-table"><caption class="sr-only"><?=h(t('admin_users'))?></caption><thead><tr><th><?=h(t('login'))?></th><th><?=h(t('name'))?></th><th><?=h(t('role'))?></th><th><?=h(t('status'))?></th><th><?=h(t('totp_admin_column'))?></th><th><?=h(t('last_login'))?></th><th><?=h(t('actions'))?></th></tr></thead><tbody>
<?php foreach ($rows as $r):$isMe = to_int($r['id']) === to_int($me['id']);
    $isProtected = is_protected_user_login(to_str($r['login']));
    $protectedByOther = $isProtected && mb_strtolower(to_str($me['login'] ?? '')) !== mb_strtolower(to_str($r['login']));
    $targetAdmin = $r['role'] === 'admin';
    $over = $permissionsByUser[to_int($r['id'])] ?? [];
    $custom = false;
    foreach (permission_catalog() as $perm) {
        if (isset($over[$perm]) && (($over[$perm] === 1) !== (bool)($rolePerms[to_str($r['role'])][$perm] ?? permission_default(to_str($r['role']), $perm)))) {
            $custom = true;
        }
    }?><tr><td data-label="<?=h(t('login'))?>"><?=h_wbr($r['login'])?><?=$isProtected ? ' <span class="protected-user-lock" title="'.h(t('protected_user_label')).'" aria-label="'.h(t('protected_user_label')).'">🔒</span>' : ''?><?=$isMe ? ' <span class="muted">('.h(t('you')).')</span>' : ''?></td><td data-label="<?=h(t('name'))?>"><?=h($r['display_name'])?></td><td data-label="<?=h(t('role'))?>"><?php $roleLabel = '';
    foreach ($roles as $role) {
        if (to_arr($role)['key'] === $r['role']) {
            $roleLabel = role_name(to_arr($role));
        }
    }?><?=h($roleLabel ?: $r['role'])?><?php if ($custom):?> <span class="personalized-badge"><?=h(t('personalized'))?></span><?php endif;?></td><td data-label="<?=h(t('status'))?>"><span class="status-pill <?=(to_int($r['active']) === 1 ? 'active' : 'inactive')?>"><?=h(to_int($r['active']) === 1 ? t('active') : t('inactive'))?></span></td><td data-label="<?=h(t('totp_admin_column'))?>"><span class="status-pill <?=!empty($r['totp_enabled_at']) ? 'active' : 'inactive'?>"><?=h(!empty($r['totp_enabled_at']) ? t('totp_active') : t('totp_inactive'))?></span></td><td class="date-cell" data-label="<?=h(t('last_login'))?>"><?=h(fmt_local(to_str_or_null($r['last_login_at'] ?? null)))?></td><td data-label="<?=h(t('actions'))?>" class="user-row-actions"><div class="user-row-actions-inner"><?php if (!$showDeleted):?><button type="button" class="btn-secondary btn-sm" data-user-dialog="edit" data-user-id="<?=to_int($r['id'])?>" <?=$protectedByOther ? 'disabled title="'.h(t('protected_user_locked')).'"' : ''?>><?=h(t('edit'))?></button><?php if (!$isMe):?><button type="button" class="btn-danger btn-sm" data-user-dialog="delete" data-user-id="<?=to_int($r['id'])?>" <?=$protectedByOther ? 'disabled title="'.h(t('protected_user_locked')).'"' : ''?>><?=h(t('delete'))?></button><?php endif;?><?php else:?><span class="muted">—</span><?php endif;?></div></td></tr><?php endforeach;?>
</tbody></table></div>
<?php /* the user list comes first; rules and recent failed sign-in attempts follow it */ ?><section class="card user-rules"><h2><?=h(t('user_rules'))?></h2><p><?=h(t('user_rules_text'))?></p></section><?php if (user_is_admin_actor($me)):?><section class="card"><h2><?=h(t('login_unblock_title'))?></h2><?php if (!$recentLoginAttempts):?><p class="muted">—</p><?php else:?><div class="tablewrap login-attempts-wrap"><table class="grid login-attempts-table"><thead><tr><th><?=h(t('login_attempt_ip'))?></th><th><?=h(t('login_attempt_login'))?></th><th><?=h(t('login_attempt_failures'))?></th><th><?=h(t('actions'))?></th></tr></thead><tbody><?php foreach ($recentLoginAttempts as $attempt):?><tr><td data-label="<?=h(t('login_attempt_ip'))?>"><code><?=h($attempt['ip'])?></code></td><td data-label="<?=h(t('login_attempt_login'))?>"><?=str_starts_with(to_str($attempt['login']), '?') ? '<span class="muted">'.h(t('login_attempt_unknown')).'</span>' : h_wbr($attempt['login'])?></td><td data-label="<?=h(t('login_attempt_failures'))?>"><?= to_int($attempt['failures']) ?></td><td data-label="<?=h(t('actions'))?>"><form method="post" class="inline"><?=csrf_field()?><input type="hidden" name="action" value="unblock_pair"><input type="hidden" name="ip" value="<?=h($attempt['ip'])?>"><input type="hidden" name="login" value="<?=h($attempt['login'])?>"><button class="btn-secondary btn-sm"><?=h(t('login_unblock_pair'))?></button></form> <form method="post" class="inline"><?=csrf_field()?><input type="hidden" name="action" value="unblock_ip"><input type="hidden" name="ip" value="<?=h($attempt['ip'])?>"><button class="btn-secondary btn-sm"><?=h(t('login_unblock_ip'))?></button></form></td></tr><?php endforeach;?></tbody></table></div><?php endif;?></section><?php endif;?>
<dialog id="userDialog" class="admin-dialog" data-label-load-error="<?=h(t('request_failed'))?>" data-label-temp="<?=h(t('temporary_password_once'))?>"><div class="dialog-content" data-dialog-content><p><?=h(t('loading'))?>…</p></div></dialog>
<?php else:?>
<form method="post" class="matrix-form" id="role-matrix-form"><?=csrf_field()?><input type="hidden" name="action" value="save_matrix"><div class="matrix-toolbar"><span></span><div><a class="btn btn-secondary btn-pill" href="<?=h(app_url('users'))?>"><?=h(t('cancel'))?></a> <button class="btn-primary btn-pill"><?=h(t('save'))?></button></div></div><section class="card role-matrix-card"><div class="matrix-card-heading"><div><h2><?=h(t('role_matrix_title'))?></h2><p><?=h(t('role_matrix_intro'))?></p></div><button type="button" class="btn-secondary btn-pill" data-role-dialog="create">＋ <?=h(t('new_role'))?></button></div><div class="tablewrap role-matrix-wrap"><table class="role-matrix"><thead><tr><th><?=h(t('permission'))?></th><?php foreach ($roles as $role):?><th class="<?= to_arr($role)['key'] === 'admin' ? 'admin-role-col' : '' ?>"><div class="role-col-head"><span><?=h(role_name(to_arr($role)))?></span><?php if (!to_int(to_arr($role)['is_system'])):?><button type="button" class="role-menu-trigger" data-role-dialog="rename" data-role-key="<?=h(to_arr($role)['key'])?>" data-name-en="<?=h(to_arr($role)['name_en'])?>" data-name-pt="<?=h(to_arr($role)['name_pt'])?>" data-name-nl="<?=h(to_arr($role)['name_nl'])?>" aria-label="<?=h(t('role_actions'))?>">⋯</button><?php endif;?></div></th><?php endforeach;?></tr></thead><tbody><?php foreach ($groups as $group => $perms):?><tr class="matrix-group"><th colspan="<?=count($roles) + 1?>"><?=h(t('perm_group_'.$group))?></th></tr><?php foreach ($perms as $perm):?><tr><th class="matrix-permission-label"><?=h(t('perm_'.str_replace('.', '_', $perm)))?></th><?php foreach ($roles as $role):$key = to_str(to_arr($role)['key']);
    $allowed = $rolePerms[$key][$perm] ?? role_permission_default($key, $perm);
    $locked = $key === 'admin';?><td class="<?= $key === 'admin' ? 'admin-role-col' : '' ?>"><input type="checkbox" name="matrix[<?=h($key)?>][]" value="<?=h($perm)?>" data-matrix-perm="<?=h($perm)?>" aria-label="<?=h(role_name(to_arr($role)).' · '.t('perm_'.str_replace('.', '_', $perm)))?>" <?=$allowed ? 'checked' : ''?> <?=$locked ? 'disabled' : ''?>></td><?php endforeach;?></tr><?php endforeach;?><?php endforeach;?></tbody></table></div><p class="matrix-dependency-note"><?=h(t('permission_dependencies_note'))?></p></section><div class="matrix-toolbar matrix-bottom"><span></span><div><a class="btn btn-secondary btn-pill" href="<?=h(app_url('users'))?>"><?=h(t('cancel'))?></a> <button class="btn-primary btn-pill"><?=h(t('save'))?></button></div></div></form>
<dialog id="roleDialog" class="admin-dialog" data-label-create="<?=h(t('new_role'))?>" data-label-rename="<?=h(t('rename_role'))?>" data-label-en="<?=h(t('role_name_en'))?>" data-label-pt="<?=h(t('role_name_pt'))?>" data-label-nl="<?=h(t('role_name_nl'))?>" data-label-copy="<?=h(t('copy_permissions_from'))?>" data-label-operator="<?=h(t('role_operator'))?>" data-label-viewer="<?=h(t('role_viewer'))?>" data-label-none="<?=h(t('none'))?>" data-label-cancel="<?=h(t('cancel'))?>" data-label-save="<?=h(t('save'))?>" data-label-delete="<?=h(t('delete_role'))?>" data-label-load-error="<?=h(t('request_failed'))?>"><div class="dialog-content" data-role-dialog-content></div></dialog>
<?php endif;?>
<script src="<?=h(asset_url('assets/admin-users.js'))?>"></script>
<?php page_footer(); ?>
