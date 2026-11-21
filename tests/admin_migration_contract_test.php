<?php
declare(strict_types=1);
require dirname(__DIR__) . "/app/core/sql_statements.php";
$root=dirname(__DIR__);$m13=file_get_contents($root.'/sql/migrations/013_roles_user_admin.sql');$m14=file_get_contents($root.'/sql/migrations/014_user_sessions_maintenance.sql');$m15=file_get_contents($root.'/sql/migrations/015_totp_2fa.sql');$schema=file_get_contents($root.'/sql/schema.sql');$bootstrap=file_get_contents($root.'/app/core/bootstrap.php');$checks=[
 'roles table idempotent'=>str_contains($m13,'CREATE TABLE IF NOT EXISTS roles'),
 'role_permissions table idempotent'=>str_contains($m13,'CREATE TABLE IF NOT EXISTS role_permissions'),
 'system roles seeded with INSERT IGNORE'=>str_contains($m13,'INSERT IGNORE INTO roles'),
 'role permissions seeded with INSERT IGNORE'=>str_contains($m13,'INSERT IGNORE INTO role_permissions'),
 'ENUM inspected before ALTER'=>str_contains($m13,'information_schema.COLUMNS')&&str_contains($m13,"@role_type LIKE 'enum(%'"),
 'role converted to VARCHAR(40)'=>str_contains($m13,'MODIFY role VARCHAR(40)'),
 'deleted_at added conditionally'=>str_contains($m13,'@deleted_col=0')&&str_contains($m13,'ADD COLUMN deleted_at DATETIME NULL'),
 'user sessions table idempotent'=>str_contains($m14,'CREATE TABLE IF NOT EXISTS user_sessions'),
 'TOTP columns are idempotent'=>substr_count($m15,'ADD COLUMN IF NOT EXISTS')===3,
 'trusted devices table is idempotent with cascade'=>str_contains($m15,'CREATE TABLE IF NOT EXISTS trusted_devices')&&str_contains($m15,'ON DELETE CASCADE'),
 'TOTP migration is numbered 015 after immutable 014'=>is_file($root.'/sql/migrations/015_totp_2fa.sql')&&is_file($root.'/sql/migrations/014_user_sessions_maintenance.sql'),
 'maintenance settings seeded idempotently'=>str_contains($m14,'INSERT IGNORE INTO settings'),
 'previous migration 009 preserved'=>is_file($root.'/sql/migrations/009_cmr_carton_unit.sql'),
 'fresh schema uses VARCHAR role'=>str_contains($schema,'role VARCHAR(40) NOT NULL DEFAULT \'operator\''),
 'fresh schema includes role matrix and sessions'=>str_contains($schema,'CREATE TABLE IF NOT EXISTS roles')&&str_contains($schema,'CREATE TABLE IF NOT EXISTS role_permissions')&&str_contains($schema,'CREATE TABLE IF NOT EXISTS user_sessions'),
 'public installer endpoint removed'=>!is_file($root.'/public/install/index.php'),
 'missing config fails closed instead of redirecting to installer'=>str_contains($bootstrap,'http_response_code(503)')&&!str_contains($bootstrap,"header('Location: install/')"),
 'migration preserves existing role values without rewriting users'=>!preg_match('/UPDATE\s+users\s+SET\s+role/i',$m13),
 'system role seeds match current permission catalogue'=>substr_count($m13,"('operator','")>=18&&substr_count($m13,"('viewer','")>=18,
 'migration SQL statements match the updater splitter'=>count(sql_split_statements($m13))===14&&count(sql_split_statements($m14))===2,
];$failed=0;foreach($checks as $label=>$ok){echo ($ok?'PASS ':'FAIL ').$label."\n";if(!$ok)$failed++;}exit($failed?1:0);
