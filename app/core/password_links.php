<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';

/*
 * 2.8.0: one-time links by e-mail. "reset": Forgot password? on the sign-in page (valid 30 minutes). "invite": a new
 * user sets their own first password (valid 72 hours). Only SHA-256(token) is stored. A link works once; a newer link
 * of the same kind replaces the older one. Setting the password signs out every session of the user and removes their
 * trusted devices. Two-step verification is NOT bypassed: the next sign-in still asks for the code.
 */

const FN_PASSWORD_LINK_MINUTES = ['reset' => 30, 'invite' => 4320];
/** at most this many reset e-mails per account and per address (IP) within one hour */
const FN_PASSWORD_RESET_PER_USER_HOUR = 3;
const FN_PASSWORD_RESET_PER_IP_HOUR = 10;
/*
 * 2.11.0 (R9): every "Forgot password?" request is counted per address (IP), also for names that match no account,
 * in the existing login_attempts table with this marker as login and success=1 (the sign-in throttle and the Users
 * screen only read success=0 rows, so the two counts never mix; privacy housekeeping removes the rows after 30 days).
 * A marker starting with ':' can never be a real login.
 */
const FN_PASSWORD_RESET_MARKER = ':password-reset';

function password_link_table_ready(): bool
{
    return function_exists('db_column_exists') ? db_column_exists('users', 'email') : true;
}
/** creates a link and returns the token (shown only in the e-mail) */
function password_link_create(int $userId, string $purpose, string $ip = ''): string
{
    if (!isset(FN_PASSWORD_LINK_MINUTES[$purpose])) {
        throw new InvalidArgumentException('purpose');
    }
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $pdo = db();
    $pdo->prepare('UPDATE password_links SET used_at=UTC_TIMESTAMP() WHERE user_id=? AND purpose=? AND used_at IS NULL')->execute([$userId, $purpose]);
    $pdo->prepare('INSERT INTO password_links(user_id,purpose,token_hash,created_at,expires_at,requested_ip) VALUES(?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP() + INTERVAL ' . (int)FN_PASSWORD_LINK_MINUTES[$purpose] . ' MINUTE,?)')
        ->execute([$userId, $purpose, hash('sha256', $token), mb_substr($ip, 0, 45)]);
    return $token;
}
/**
 * the open link for a token, with its user; null when unknown, used, expired, or the user is inactive or deleted.
 * @return array<string,mixed>|null
 */
function password_link_find(string $token): ?array
{
    if (!preg_match('/^[A-Za-z0-9_-]{40,60}$/', $token)) {
        return null;
    }
    $q = db()->prepare('SELECT l.id,l.user_id,l.purpose,u.login,u.display_name,u.email FROM password_links l JOIN users u ON u.id=l.user_id
        WHERE l.token_hash=? AND l.used_at IS NULL AND l.expires_at>UTC_TIMESTAMP() AND u.active=1 AND u.deleted_at IS NULL LIMIT 1');
    $q->execute([hash('sha256', $token)]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}
/**
 * sets the new password from a link. Throws with a translated message when the password is not accepted.
 * @param array<string,mixed> $link from password_link_find()
 */
function password_link_use(array $link, string $password, string $repeat): void
{
    if ($password !== $repeat) {
        throw new RuntimeException(t('err_password_mismatch'));
    }
    if ($problem = password_problem($password)) {
        throw new RuntimeException($problem);
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        // claim the link first: two parallel requests with the same link cannot both set a password
        $claim = $pdo->prepare('UPDATE password_links SET used_at=UTC_TIMESTAMP() WHERE id=? AND used_at IS NULL');
        $claim->execute([to_int($link['id'])]);
        if ($claim->rowCount() !== 1) {
            throw new RuntimeException(t('password_link_invalid'));
        }
        $uid = to_int($link['user_id']);
        $pdo->prepare('UPDATE users SET password_hash=?,must_change_pw=0,failed_logins=0,locked_until=NULL WHERE id=?')->execute([fn_password_hash($password), $uid]);
        $pdo->prepare('DELETE FROM user_sessions WHERE user_id=?')->execute([$uid]);
        $pdo->prepare('DELETE FROM trusted_devices WHERE user_id=?')->execute([$uid]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    history_insert_raw(to_str($link['login']), $link['purpose'] === 'invite' ? 'Password set from invitation' : 'Password reset by e-mail link', 'Other sessions signed out', client_ip() ?? '');
}
/**
 * "Forgot password?": sends a reset link when the login or e-mail matches one active user with an e-mail address.
 * Always returns normally (the page shows the same answer whether or not an account matched); limits per account and
 * per address stop the form from being used to flood a mailbox.
 * 2.11.0 (R9): every request counts towards the per-address limit, and the e-mail is sent after the answer has gone to
 * the browser (fn_after_response()), so the answer takes the same time whether or not an account matched.
 */
function password_reset_request(string $identifier, string $ip): void
{
    $identifier = trim($identifier);
    if ($identifier === '' || mb_strlen($identifier) > 190 || !mail_feature('reset')) {
        return;
    }
    $pdo = db();
    $pdo->prepare('INSERT INTO login_attempts(ip,login,success,created_at) VALUES(?,?,1,UTC_TIMESTAMP())')->execute([mb_substr($ip, 0, 45), FN_PASSWORD_RESET_MARKER]);
    $q = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip=? AND login=? AND success=1 AND created_at>UTC_TIMESTAMP() - INTERVAL 1 HOUR');
    $q->execute([mb_substr($ip, 0, 45), FN_PASSWORD_RESET_MARKER]);
    if ((int)$q->fetchColumn() > FN_PASSWORD_RESET_PER_IP_HOUR) {
        history_insert_raw('', 'Password reset limited', 'Too many requests from this address', $ip);
        return;
    }
    $field = str_contains($identifier, '@') ? 'LOWER(email)' : 'LOWER(login)';
    $q = $pdo->prepare("SELECT id,login,display_name,email FROM users WHERE $field=? AND active=1 AND deleted_at IS NULL AND email<>'' LIMIT 2");
    $q->execute([mb_strtolower($identifier)]);
    $rows = fetch_rows($q);
    if (count($rows) !== 1) {
        // unknown, without e-mail, or an address shared by two accounts: nothing is sent
        return;
    }
    $u = $rows[0];
    $q = $pdo->prepare("SELECT COUNT(*) FROM password_links WHERE purpose='reset' AND user_id=? AND created_at>UTC_TIMESTAMP() - INTERVAL 1 HOUR");
    $q->execute([to_int($u['id'])]);
    if ((int)$q->fetchColumn() >= FN_PASSWORD_RESET_PER_USER_HOUR) {
        history_insert_raw(to_str($u['login']), 'Password reset limited', 'Too many requests for this account', $ip);
        return;
    }
    $token = password_link_create(to_int($u['id']), 'reset', $ip);
    fn_after_response(static function () use ($u, $token, $ip): void {
        try {
            mail_send([
                'to' => [to_str($u['email'])],
                'subject' => 'Reset your fnCtrl password',
                'text' => password_link_mail_text('reset', to_str($u['display_name']), to_str($u['login']), $token),
            ]);
            history_insert_raw(to_str($u['login']), 'Password reset requested', 'Link sent by e-mail, valid 30 minutes', $ip);
        } catch (Throwable $e) {
            error_log('[fnControl][mail] password reset: ' . $e->getMessage());
            history_insert_raw(to_str($u['login']), 'E-mail failed', 'Password reset link: ' . mb_substr($e->getMessage(), 0, 200), $ip);
        }
    });
}
/** sends the invitation of a new user; returns false when it could not be sent (the caller shows a temporary password) */
function password_invite_send(int $userId): bool
{
    if (!mail_feature('invite')) {
        return false;
    }
    $q = db()->prepare('SELECT id,login,display_name,email FROM users WHERE id=? AND active=1 AND deleted_at IS NULL');
    $q->execute([$userId]);
    $u = $q->fetch(PDO::FETCH_ASSOC);
    if (!is_array($u) || !mail_valid_address(to_str($u['email']))) {
        return false;
    }
    $token = password_link_create($userId, 'invite', client_ip() ?? '');
    try {
        mail_send([
            'to' => [to_str($u['email'])],
            'subject' => 'Your fnCtrl account',
            'text' => password_link_mail_text('invite', to_str($u['display_name']), to_str($u['login']), $token),
        ]);
        add_history(null, 'User invited', null, to_str($u['login']), null, 'Invitation sent to ' . to_str($u['email']) . ', valid 72 hours');
        return true;
    } catch (Throwable $e) {
        error_log('[fnControl][mail] invitation: ' . $e->getMessage());
        add_history(null, 'E-mail failed', null, to_str($u['login']), null, 'Invitation: ' . mb_substr($e->getMessage(), 0, 200));
        db()->prepare("UPDATE password_links SET used_at=UTC_TIMESTAMP() WHERE user_id=? AND purpose='invite' AND used_at IS NULL")->execute([$userId]);
        return false;
    }
}
function password_link_mail_text(string $purpose, string $name, string $login, string $token): string
{
    $company = setting('sender_name', '');
    $link = mail_link('password-link.php?token=' . rawurlencode($token));
    $hello = 'Hello ' . ($name !== '' ? $name : $login) . ',';
    if ($purpose === 'invite') {
        // "at Example B.V." + "." must not end in ".." (company names often end with a dot)
        return $hello . "\n\nAn account was created for you in fnCtrl" . ($company !== '' ? ' at ' . rtrim($company, '.') : '') . ".\n\n"
            . 'Sign-in name: ' . $login . "\n\nOpen this link to choose your password. The link works once and is valid for 72 hours:\n"
            . $link . "\n\nIf you did not expect this e-mail, you can ignore it.\n";
    }
    return $hello . "\n\nSomeone asked to reset the fnCtrl password for the sign-in name " . $login . ".\n\n"
        . "Open this link to choose a new password. The link works once and is valid for 30 minutes:\n" . $link
        . "\n\nIf you did not ask for this, ignore this e-mail: your password stays the same.\n";
}
