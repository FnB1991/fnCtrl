<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
$root = dirname(__DIR__);
$sql = (string)file_get_contents($root.'/sql/migrations/020_page_setup_customer_check.sql');
$checks = [
 'three customer columns use ADD COLUMN IF NOT EXISTS' => src_count($sql, 'ADD COLUMN IF NOT EXISTS') === 3,
 'permission migration uses INSERT IGNORE SELECT for roles' => src_has($sql, "INSERT IGNORE INTO role_permissions(role_key,perm,allowed) SELECT role_key,'admin.page_setup',allowed FROM role_permissions WHERE perm='admin.label_test'"),
 'permission migration uses INSERT IGNORE SELECT for users' => src_has($sql, "INSERT IGNORE INTO user_permissions(user_id,perm,allowed) SELECT user_id,'admin.page_setup',allowed FROM user_permissions WHERE perm='admin.label_test'"),
 'no standalone SELECT statements' => !preg_match('/(?:^|;)\s*SELECT\b/im', $sql),
 'no data update is delegated to PHP hooks' => !str_contains($sql, 'UPDATE '),
 'migration contains no destructive DDL' => !preg_match('/\b(DROP|TRUNCATE|DELETE)\b/i', $sql),
];
foreach ($checks as $label => $ok) {
    echo ($ok ? 'PASS' : 'FAIL').' '.$label.PHP_EOL;
}
exit(in_array(false, $checks, true) ? 1 : 0);
