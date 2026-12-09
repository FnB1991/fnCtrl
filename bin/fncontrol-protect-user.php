<?php

declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}
// 2.10.1: an admin recovery tool, also during maintenance
const FNCONTROL_CLI_MAINTENANCE_OK = true;
require dirname(__DIR__) . '/app/core/bootstrap.php';

$args = $argv ?? [];
array_shift($args);
$usage = "Usage:\n  php bin/fncontrol-protect-user.php --list\n  php bin/fncontrol-protect-user.php <login>\n  php bin/fncontrol-protect-user.php --remove <login>\n";

if (($args[0] ?? '') === '--list' && count($args) === 1) {
    foreach (protected_user_logins() as $login) {
        echo $login . PHP_EOL;
    }
    exit(0);
}
$remove = ($args[0] ?? '') === '--remove';
if (($remove && count($args) !== 2) || (!$remove && (count($args) !== 1 || str_starts_with($args[0], '--')))) {
    fwrite(STDERR, $usage);
    exit(2);
}
$login = mb_strtolower(trim((string)($remove ? $args[1] : $args[0])));
if (!preg_match('/^[a-z0-9._-]{2,64}$/', $login)) {
    fwrite(STDERR, "Invalid login.\n" . $usage);
    exit(2);
}
$pdo = db();
if (!$remove) {
    $q = $pdo->prepare('SELECT login FROM users WHERE login=? AND deleted_at IS NULL');
    $q->execute([$login]);
    $found = $q->fetchColumn();
    if ($found === false) {
        fwrite(STDERR, "User not found: {$login}\n");
        exit(3);
    }
    $login = mb_strtolower((string)$found);
}
$current = protected_user_logins();
$exists = in_array($login, $current, true);
if (($remove && !$exists) || (!$remove && $exists)) {
    echo $remove ? "Not protected: {$login}\n" : "Already protected: {$login}\n";
    exit(0);
}
$next = $remove ? array_values(array_diff($current, [$login])) : [...$current, $login];
$pdo->beginTransaction();
try {
    save_protected_user_logins($next);
    add_history(
        null,
        $remove ? 'Protected user removed' : 'Protected user added',
        $remove ? $login : null,
        $remove ? null : $login,
        null,
        ($remove ? 'Removed' : 'Added') . ' protected account ' . $login . ' via CLI',
        'cli'
    );
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Could not update protected users: ' . $e->getMessage() . PHP_EOL);
    exit(4);
}
echo ($remove ? 'Protection removed for ' : 'Protected account added: ') . $login . PHP_EOL;
