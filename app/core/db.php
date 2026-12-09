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
    $c = to_arr(to_arr($GLOBALS['CONFIG'])['db']);
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        to_str($c['host']),
        to_int($c['port']),
        to_str($c['name']),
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
