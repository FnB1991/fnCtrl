<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
class PermissionFakeStatement extends PDOStatement
{
    private array $rows = [];
    public function __construct(private PermissionFakePDO $db, private string $sql)
    {
    }public function execute(?array $params = null): bool
    {
        $this->rows = $this->db->run($this->sql, $params ?? []);
        return true;
    }public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->rows[0] ?? false;
    }public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows;
    }public function fetchColumn(int $column = 0): mixed
    {
        $r = $this->rows[0] ?? null;
        return $r === null ? false : (array_values($r)[$column] ?? false);
    }
}
class PermissionFakePDO extends PDO
{
    public array $user;
    public array $roles = [];
    public array $roleLabels = [];
    public array $exceptions = [];
    public function __construct(array $user, array $roles, array $exceptions = [])
    {
        $this->user = $user;
        $this->roles = $roles;
        $this->exceptions = $exceptions;
    }public function prepare(string $q, array $opts = []): PDOStatement|false
    {
        return new PermissionFakeStatement($this, $q);
    }public function query(string $q, ?int $mode = null, mixed ...$args): PDOStatement|false
    {
        $s = new PermissionFakeStatement($this, $q);
        $s->execute();
        return $s;
    }public function run(string $q, array $p): array
    {
        if (str_starts_with($q, 'SELECT `key`,name_en,name_pt,name_nl,is_system FROM roles')) {
            return $this->roleLabels;
        }if (str_starts_with($q, 'SELECT id,login,display_name,role,active,must_change_pw,language FROM users')) {
            return [$this->user];
        }if (src_has($q, 'FROM role_permissions WHERE role_key=?')) {
            $out = [];
            foreach ($this->roles[(string)$p[0]] ?? [] as $perm => $allowed) {
                $out[] = ['perm' => $perm,'allowed' => $allowed];
            }return $out;
        }if (src_has($q, 'FROM user_permissions WHERE user_id=?')) {
            $out = [];
            foreach ($this->exceptions as $perm => $allowed) {
                $out[] = ['perm' => $perm,'allowed' => $allowed];
            }return $out;
        }return [];
    }
}
function db(): PDO
{
    return $GLOBALS['permission_test_db'];
}function current_lang(): string
{
    return 'en';
}function setting(string $k, string $d = ''): string
{
    return $d;
}
$scenario = $argv[1] ?? 'operator_exception';
$user = ['id' => 7,'login' => 'worker','display_name' => 'Worker','role' => 'operator','active' => 1,'must_change_pw' => 0,'language' => 'en'];
$roles = ['operator' => ['dashboard.view' => 1,'shipments.view' => 1,'shipments.print' => 1,'customers.view' => 1,'customers.edit' => 1],'custom' => ['dashboard.view' => 1,'shipments.view' => 1,'shipments.print' => 1,'customers.view' => 0,'customers.edit' => 1]];
$exceptions = [];
if ($scenario === 'custom_dependency') {
    $user['role'] = 'custom';
    $roles['custom']['customers.edit'] = 1;
}
if (in_array($scenario, ['operator_exception','user_override'], true)) {
    $exceptions = ['customers.edit' => 0];
}
if ($scenario === 'admin_bypass') {
    $user['role'] = 'admin';
}
$GLOBALS['permission_test_db'] = new PermissionFakePDO($user, $roles, $exceptions);
$GLOBALS['permission_test_db']->roleLabels = [['key' => 'admin','name_en' => 'Admin','name_pt' => 'Administrador','name_nl' => 'Beheerder','is_system' => 1],['key' => 'operator','name_en' => 'Operator','name_pt' => 'Operador','name_nl' => 'Operator','is_system' => 1],['key' => 'viewer','name_en' => 'Viewer','name_pt' => 'Visualizador','name_nl' => 'Kijker','is_system' => 1],['key' => 'custom','name_en' => 'Night Operator','name_pt' => 'Operador Noturno','name_nl' => 'Nachtoperator','is_system' => 0]];
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}$_SESSION = ['uid' => 7];
require dirname(__DIR__).'/app/core/auth.php';
if ($scenario === 'operator_exception') {
    $ok = can('shipments.print') && !can('customers.edit');
} elseif ($scenario === 'custom_dependency') {
    $ok = can('shipments.print') && !can('customers.edit');
} elseif ($scenario === 'user_override') {
    $ok = can('shipments.print') && !can('customers.edit');
} elseif ($scenario === 'admin_bypass') {
    $ok = can('admin.users') && can('admin.integrity') && can('shipments.cancel');
} else {
    $ok = false;
}
if ($scenario === 'custom_dependency') {
    $ok = $ok && role_label('custom') === 'Night Operator';
}
if (!$ok) {
    throw new RuntimeException('Effective role and user permission calculation failed for '.$scenario);
}echo 'PASS '.$scenario."\n";
