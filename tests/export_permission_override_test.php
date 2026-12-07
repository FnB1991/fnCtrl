<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
class ExportPermissionFakeStatement extends PDOStatement
{
    public function __construct(private string $sql)
    {
    }
    public function execute(?array $params = null): bool
    {
        return true;
    }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        if (src_has($this->sql, 'FROM users')) {
            return ['id' => 41,'login' => 'test','display_name' => 'Test','role' => 'operator','active' => 1,'must_change_pw' => 0,'language' => 'en'];
        } return false;
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        if (src_has($this->sql, 'FROM role_permissions')) {
            return [
                ['perm' => 'customers.view','allowed' => 1],
                ['perm' => 'customers.export','allowed' => 0],
            ];
        }
        if (src_has($this->sql, 'FROM user_permissions')) {
            return [
                ['perm' => 'customers.export','allowed' => 1],
            ];
        }
        return [];
    }
}
class ExportPermissionFakePDO extends PDO
{
    public function __construct()
    {
    }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new ExportPermissionFakeStatement($query);
    }
}
$GLOBALS['export_permission_db'] = new ExportPermissionFakePDO();
function db(): PDO
{
    return $GLOBALS['export_permission_db'];
}
$_SESSION = ['uid' => 41];
require_once dirname(__DIR__).'/app/core/auth.php';
$ok = can('customers.export');
echo ($ok ? 'PASS ' : 'FAIL ')."individual allowed=1 override grants export while role default is denied\n";
exit($ok ? 0 : 1);
