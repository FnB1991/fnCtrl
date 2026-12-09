<?php
declare(strict_types=1);
$me = require_perm('admin.users');
$id = to_int($_GET['id'] ?? 0);
$mode = to_str($_GET['mode'] ?? 'edit');

if ($mode === 'create') {
    $roles = roles_all();
    ?><div class="dialog-head"><h2><?=h(t('users_add_title'))?></h2><button type="button" class="icon-btn" data-dialog-close aria-label="<?=h(t('close'))?>">×</button></div>
 <form method="post" action="index.php?p=users" class="user-create-dialog-form"><?=csrf_field()?><input type="hidden" name="action" value="add"><div class="dialog-fields">
 <label><?=h(t('login'))?><input name="login" required pattern="[A-Za-z0-9._\-]{2,64}"></label>
 <label><?=h(t('display_name'))?><input name="display_name" required></label>
 <label><?=h(t('role'))?><select name="role"><?php foreach ($roles as $role):if (to_arr($role)['key'] === 'admin' && $me['role'] !== 'admin') {
     continue;
 }?><option value="<?=h(to_arr($role)['key'])?>"><?=h(role_name(to_arr($role)))?></option><?php endforeach;?></select></label>
 <label><?=h(t('language'))?><select name="language"><option value="en"><?=h(t('language_english'))?></option><option value="pt"><?=h(t('language_portuguese'))?></option><option value="nl"><?=h(t('language_dutch'))?></option></select></label>
 <label><?=h(t('email'))?><input type="email" name="email" maxlength="190" autocomplete="off"></label>
 <?php if ((function_exists('mail_feature') && mail_feature('invite'))):/* 2.8.0 */?><label class="dialog-check"><input type="checkbox" name="send_invite" value="1" checked> <?=h(t('user_send_invite'))?></label>
 <label><?=h(t('temporary_password'))?><input type="password" name="password" autocomplete="new-password" minlength="10"><small class="field-help"><?=h(t('user_invite_password_help'))?></small></label></div>
 <?php else:?>
 <label><?=h(t('temporary_password'))?><input type="password" name="password" autocomplete="new-password" minlength="10" required></label></div>
 <?php endif;?>
 <div class="dialog-actions"><button type="button" class="btn-secondary" data-dialog-close><?=h(t('cancel'))?></button><button class="btn-primary"><?=h(t('create_user'))?></button></div></form><?php return;
}
$q = db()->prepare('SELECT id,login,display_name,role,active,language,last_login_at'.((function_exists('db_column_exists') && db_column_exists('users', 'email')) ? ',email' : '').' FROM users WHERE id=? AND deleted_at IS NULL');
$q->execute([$id]);
$target = $q->fetch(PDO::FETCH_ASSOC);
if (!$target) {
    http_response_code(404);
    echo '<div class="dialog-head"><h2>'.h(t('user_not_found')).'</h2><button type="button" class="icon-btn" data-dialog-close aria-label="'.h(t('close')).'">×</button></div>';
    return;
}
if ($target['role'] === 'admin' && $me['role'] !== 'admin') {
    http_response_code(403);
    echo '<div class="alert error">'.h(t('admin_user_admin_only')).'</div>';
    return;
}
if (is_protected_user_login(to_str($target['login'])) && mb_strtolower(to_str($me['login'] ?? '')) !== mb_strtolower(to_str($target['login']))) {
    http_response_code(403);
    echo '<div class="alert error">🔒 '.h(t('protected_user_locked')).'</div>';
    return;
}
if ($mode === 'delete') {
    if (to_int($target['id']) === to_int($me['id'])) {
        http_response_code(403);
        echo '<div class="alert error">'.h(t('delete_self_denied')).'</div>';
        return;
    }
    ?><div class="dialog-head"><h2><?=h(t('delete_user_title'))?></h2><button type="button" class="icon-btn" data-dialog-close aria-label="<?=h(t('close'))?>">×</button></div><p><?=h(t('delete_user_explain'))?></p><p><strong><?=h($target['login'])?></strong></p><form method="post" action="index.php?p=users" class="delete-user-form"><?=csrf_field()?><input type="hidden" name="action" value="delete_user"><input type="hidden" name="id" value="<?=$id?>"><label><?=h(t('type_login_to_confirm'))?><input name="confirm_login" autocomplete="off" data-delete-login data-expected-login="<?=h($target['login'])?>" required></label><div class="dialog-actions"><button type="button" class="btn-secondary" data-dialog-close><?=h(t('cancel'))?></button><button type="submit" class="btn-danger-solid" data-delete-submit disabled><?=h(t('delete_user'))?></button></div></form><?php return;
}
$roles = roles_all();
$permissionRows = db()->prepare('SELECT perm,allowed FROM user_permissions WHERE user_id=?');
$permissionRows->execute([$id]);
$over = [];
foreach ($permissionRows->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $over[$r['perm']] = (int)$r['allowed'];
}
$groups = ['dashboard' => ['dashboard.view'],'shipments' => ['shipments.view','shipments.create','shipments.assign_responsible','shipments.print','shipments.email','shipments.correct','shipments.cancel','shipments.export'],'loading' => ['loading.view','loading.confirm','loading.assign_responsible','loading.manual_entry'],'customers' => ['customers.view','customers.edit','customers.export'],'carriers' => ['carriers.view','carriers.edit','carriers.export'],'history' => ['history.view'],'admin' => ['admin.users','admin.settings','admin.updates','admin.database','admin.integrity','admin.page_setup']];
$defaults = [];
$actual = [];
foreach (permission_catalog() as $perm) {
    $defaults[$perm] = role_permission_default(to_str($target['role']), $perm);
    $actual[$perm] = $over[$perm] ?? ($defaults[$perm] ? 1 : 0);
}
$isSelf = to_int($target['id']) === to_int($me['id']);
?><div class="dialog-head"><div><h2><?=h(t('edit_user_title'))?></h2><p><?=h($target['login'])?></p></div><button type="button" class="icon-btn" data-dialog-close aria-label="<?=h(t('close'))?>">×</button></div>
<div class="dialog-tabs" role="tablist"><button type="button" role="tab" aria-selected="true" aria-controls="user-panel-data" class="active" data-user-tab="data"><?=h(t('user_data_tab'))?></button><button type="button" role="tab" aria-selected="false" aria-controls="user-panel-permissions" data-user-tab="permissions" <?=$isSelf ? 'disabled' : ''?>><?=h(t('user_permissions_tab'))?></button></div>
<section id="user-panel-data" role="tabpanel" data-user-panel="data" class="dialog-tab-panel active"><form method="post" action="index.php?p=users" class="user-edit-form"><?=csrf_field()?><input type="hidden" name="action" value="edit_user"><input type="hidden" name="id" value="<?=$id?>"><div class="dialog-fields"><label><?=h(t('display_name'))?><input name="display_name" value="<?=h($target['display_name'])?>" required></label><label><?=h(t('login'))?><input name="login" value="<?=h($target['login'])?>" pattern="[A-Za-z0-9._\-]{2,64}" required></label><?php if (array_key_exists('email', $target)):?><label><?=h(t('email'))?><input type="email" name="email" maxlength="190" value="<?=h(to_str($target['email']))?>"></label><?php endif;?><label><?=h(t('language'))?><select name="language"><?php foreach (['en' => t('language_english'),'pt' => t('language_portuguese'),'nl' => t('language_dutch')] as $code => $label):?><option value="<?=$code?>" <?=$target['language'] === $code ? 'selected' : ''?>><?=h($label)?></option><?php endforeach;?></select></label><label><?=h(t('role'))?><select name="role" <?=$isSelf ? 'disabled' : ''?>><?php foreach ($roles as $role):if (to_arr($role)['key'] === 'admin' && $me['role'] !== 'admin') {
    continue;
}?><option value="<?=h(to_arr($role)['key'])?>" <?=$target['role'] === to_arr($role)['key'] ? 'selected' : ''?>><?=h(role_name(to_arr($role)))?></option><?php endforeach;?></select></label><label class="dialog-check"><input type="checkbox" name="active" value="1" <?=(to_int($target['active']) === 1 ? 'checked' : '')?> <?=$isSelf ? 'disabled' : ''?>> <?=h(t('user_active'))?></label></div><div class="dialog-actions dialog-actions-between"><?php if (!$isSelf):?><button type="button" class="btn-secondary" data-temp-password data-user-id="<?=$id?>" data-temp-label="<?=h(t('temporary_password_once'))?>"><?=h(t('generate_temporary_password'))?></button><?php else:?><span></span><?php endif;?><button type="button" class="btn-secondary" data-dialog-close><?=h(t('cancel'))?></button><button type="submit" class="btn-primary"><?=h(t('save'))?></button></div><div class="temporary-password-result" data-temp-password-result hidden></div></form></section>
<section id="user-panel-permissions" role="tabpanel" data-user-panel="permissions" class="dialog-tab-panel" hidden><form method="post" action="index.php?p=users" class="user-exceptions-form"><?=csrf_field()?><input type="hidden" name="action" value="save_user_permissions"><input type="hidden" name="id" value="<?=$id?>">
<div class="tablewrap user-permission-wrap"><table class="user-permission-table"><thead><tr><th><?=h(t('permission'))?></th><th><?=h(t('role_default_column'))?></th><th><?=h(t('user_custom_column'))?></th></tr></thead><tbody>
<?php foreach ($groups as $group => $perms):?><tr class="permission-group"><th colspan="3"><?=h(t('perm_group_'.$group))?></th></tr><?php foreach ($perms as $perm):$default = $defaults[$perm];
    $value = (bool)$actual[$perm];
    $personal = $value !== $default;
    $locked = str_starts_with($perm, 'admin.') && $me['role'] !== 'admin';?><tr><th scope="row"><?=h(t('perm_'.str_replace('.', '_', $perm)))?></th><td class="readonly-permission"><input type="checkbox" <?=$default ? 'checked' : ''?> disabled aria-label="<?=h(t('role_default_column'))?>"></td><td class="editable-permission"><input type="checkbox" name="perms[]" value="<?=h($perm)?>" <?=$value ? 'checked' : ''?> <?=$locked ? 'disabled' : ''?> data-exception-perm="<?=h($perm)?>"><?php if ($personal):?><small class="personalized-badge"><?=h(t('personalized'))?></small><?php endif;?></td></tr><?php endforeach;?><?php endforeach;?>
</tbody></table></div>
<div class="dialog-actions dialog-actions-between"><button type="submit" name="action" value="restore_user_permissions" class="btn-secondary" formaction="index.php?p=users" formmethod="post" data-restore-defaults><?=h(t('restore_defaults'))?></button><span class="dialog-actions-right"><button type="button" class="btn-secondary" data-dialog-close><?=h(t('cancel'))?></button> <button type="submit" class="btn-primary"><?=h(t('save'))?></button></span></div></form></section>
