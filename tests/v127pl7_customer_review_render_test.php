<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
require_once dirname(__DIR__).'/app/core/typed.php';
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
class Pl7ReviewStmt extends PDOStatement
{
    public function __construct()
    {
    }
    public function execute(?array $params = null): bool
    {
        return true;
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return [];
    }
    public function fetchColumn(int $column = 0): mixed
    {
        return 0;
    }
}
class Pl7ReviewPDO extends PDO
{
    public function __construct()
    {
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false
    {
        return new Pl7ReviewStmt();
    }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new Pl7ReviewStmt();
    }
}
function db(): PDO
{
    static $pdo;
    return $pdo ??= new Pl7ReviewPDO();
}
function require_perm(string $perm): array
{
    return ['id' => 1,'login' => 'admin','role' => 'admin'];
}
function can(string $perm): bool
{
    return true;
}
function is_admin_role_user(?array $u = null): bool
{
    return true;
} // v2.3.0 (F-14) stub
const FN_ADMIN_ROLE_ONLY = '@admin-role';
function setting(string $key, string $default = ''): string
{
    return $key === 'customer_bulk_verify' ? '1' : $default;
}
function current_user(): array
{
    return ['id' => 1,'login' => 'admin'];
}
function t(string $key, array $vars = []): string
{
    return $key;
}
function h(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
}
function page_header(string $title): void
{
    echo '<!doctype html><h1>'.h($title).'</h1>';
}
function page_footer(): void
{
    echo '</body>';
}
function csrf_field(): string
{
    return '<input name="_csrf" value="token">';
}
function csrf_token(): string
{
    return 'token';
}
function app_url(string $p, array $params = []): string
{
    return 'index.php?p='.$p;
}
function asset_url(string $p): string
{
    return $p;
}
function current_lang(): string
{
    return 'en';
}
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = [];
$_POST = [];
ob_start();
require dirname(__DIR__).'/app/views/customers-review.php';
$html = ob_get_clean();
$checks = [
 src_has($html, 'customer-review-table'),
 src_has($html, 'customer-verify-all'),
 src_has($html, 'customer-review.js'),
 src_has($html, '<colgroup>'),
];
foreach ($checks as $ok) {
    if (!$ok) {
        fwrite(STDERR, "FAIL customer review page render\n");
        exit(1);
    }
}
echo "PASS customer review page renders toolbar, queue table and external assets\n";
