<?php

declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}
// 2.10.1: an admin recovery tool, also during maintenance
const FNCONTROL_CLI_MAINTENANCE_OK = true;
require dirname(__DIR__).'/app/core/bootstrap.php';
$args = $argv ?? [];
array_shift($args);
if (($args[0] ?? '') === '--list') {
    $rows = pdo_query(db(), "SELECT login FROM users WHERE totp_enabled_at IS NOT NULL AND deleted_at IS NULL ORDER BY login")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($rows as $login) {
        echo to_str($login)."\n";
    }
    exit(0);
}
$login = trim((string)($args[0] ?? ''));
if ($login === '' || count($args) !== 1) {
    fwrite(STDERR, "Usage: php bin/fncontrol-2fa-reset.php <login>\n       php bin/fncontrol-2fa-reset.php --list\n");
    exit(2);
}
$q = db()->prepare('SELECT id,login FROM users WHERE login=? AND deleted_at IS NULL');
$q->execute([$login]);
$user = $q->fetch(PDO::FETCH_ASSOC);
if (!$user) {
    fwrite(STDERR, "User not found: {$login}\n");
    exit(3);
}
db()->beginTransaction();
try {
    db()->prepare('UPDATE users SET totp_secret_enc=NULL,totp_enabled_at=NULL,totp_last_step=NULL WHERE id=?')->execute([$user['id']]);
    if (function_exists('totp_clear_failures')) {
        totp_clear_failures(to_int($user['id']));
    } // 2.3.0 (F-07)
    try {
        if ((int)pdo_query(db(), 'SELECT COUNT(*) FROM users WHERE totp_secret_enc IS NOT NULL')->fetchColumn() === 0) {
            save_setting('totp_key_missing_reported', '');
        }
    } catch (Throwable $e) {
    } // v1.4.0-pl6
    db()->prepare('DELETE FROM trusted_devices WHERE user_id=?')->execute([$user['id']]);
    add_history(null, '2FA reset via CLI', null, to_str($user['id']), null, '2FA reset via CLI for '.to_str($user['login']), 'cli');
    db()->commit();
} catch (Throwable $e) {
    if (db()->inTransaction()) {
        db()->rollBack();
    }fwrite(STDERR, "2FA reset failed: ".$e->getMessage()."\n");
    exit(4);
}
echo "2FA reset for " . to_str($user['login']) . "\n";
