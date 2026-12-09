<?php

declare(strict_types=1);
require_once __DIR__ . '/typed.php';

function db(): PDO
{
    /** @var PDO|null $pdo */
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $pdo = db_connect_new();
    return $pdo;
}

/**
 * 2.10.0: a new connection with the settings of config.php (the backup snapshot and the restore tool need a connection
 * of their own). $dbName replaces the configured database name (the restore tool's --target-db); '' = no database.
 */
function db_connect_new(?string $dbName = null): PDO
{
    $c = to_arr(to_arr($GLOBALS['CONFIG'])['db']);
    $dsn = sprintf(
        'mysql:host=%s;port=%d;%scharset=%s',
        to_str($c['host']),
        to_int($c['port']),
        ($dbName ?? to_str($c['name'])) !== '' ? 'dbname=' . ($dbName ?? to_str($c['name'])) . ';' : '',
        to_str($c['charset'] ?? 'utf8mb4')
    );
    $pdo = new PDO($dsn, to_str_or_null($c['user']), to_str_or_null($c['pass']), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '+00:00'");
    return $pdo;
}
