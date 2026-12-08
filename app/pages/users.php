<?php

declare(strict_types=1);

// ARC-02: request setup shared by the POST action (app/actions/users.php) and the page (app/views/users.php)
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
/** 2.8.0: an optional e-mail address of a user (empty allowed) */
function user_email_input(string $email): string
{
    $email = trim($email);
    if ($email !== '' && !mail_valid_address($email)) {
        throw new RuntimeException(t('mail_err_address', ['address' => mb_substr($email, 0, 80)]));
    }
    return $email;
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
