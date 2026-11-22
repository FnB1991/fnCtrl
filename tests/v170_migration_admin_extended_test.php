<?php

declare(strict_types=1);

/*
 * v1.7.0 (executor hardening, groups A, B and C authorised by Felipe on 2026-11-22) — app/core/sql_statements.php
 * rejects in migrations, in the installer SQL and in prepared (dynamic) SQL:
 * A: CREATE/ALTER/DROP/RENAME USER, CREATE/DROP ROLE, SET PASSWORD, SET ROLE, SET DEFAULT ROLE;
 * B: RESET, PURGE, BINLOG, UNINSTALL, CHANGE MASTER, START/STOP SLAVE/REPLICA, CREATE/ALTER/DROP SERVER;
 * C: CREATE/ALTER EVENT, CREATE/ALTER PROCEDURE/FUNCTION/PACKAGE (also without BEGIN), SET GLOBAL / @@GLOBAL, and statements
 *    that write or change objects naming the `mysql` system schema.
 * Also hidden in executable comments, after "(", after SET STATEMENT ... FOR, and as PREPARE text. Ordinary SQL that
 * only looks similar (tables or columns called user, role, event, server; SET @role_x; mysqlx schema; strings and
 * comments) stays accepted, and so do migrations 001-022 and schema.sql. No database is used.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$repo = dirname(__DIR__);
require $repo . '/app/core/sql_statements.php';
$failures = 0;
function ax_check(string $label, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
    if (!$ok) {
        $failures++;
    }
}

/** @return list<string>|string */
function ax_split(string $sql, string $mode = ''): array|string
{
    try {
        return array_map(static fn (MigrationStatement $s): string => $s->sql, sql_split_statements($sql, $mode, 'case'));
    } catch (MigrationSyntaxException $e) {
        return 'EXCEPTION: ' . $e->getMessage();
    }
}

$admin = static fn (string $w): string => 'administrative command (' . $w . ') is not allowed in a migration';
$rejected = [
    // group A
    ['A: CREATE USER', "CREATE USER 'x'@'%' IDENTIFIED BY 'p';", $admin('CREATE USER')],
    ['A: CREATE OR REPLACE USER', "CREATE OR REPLACE USER x;", $admin('CREATE USER')],
    ['A: CREATE USER IF NOT EXISTS', 'CREATE USER IF NOT EXISTS x;', $admin('CREATE USER')],
    ['A: ALTER USER', "ALTER USER x IDENTIFIED BY 'p';", $admin('ALTER USER')],
    ['A: DROP USER', 'DROP USER IF EXISTS x;', $admin('DROP USER')],
    ['A: RENAME USER', 'RENAME USER a TO b;', $admin('RENAME USER')],
    ['A: CREATE ROLE', 'CREATE ROLE r;', $admin('CREATE ROLE')],
    ['A: DROP ROLE', 'DROP ROLE r;', $admin('DROP ROLE')],
    ['A: SET PASSWORD', "SET PASSWORD FOR x = PASSWORD('p');", $admin('SET PASSWORD')],
    ['A: SET PASSWORD (own account)', "SET PASSWORD = PASSWORD('p');", $admin('SET PASSWORD')],
    ['A: SET ROLE', 'SET ROLE r;', $admin('SET ROLE')],
    ['A: SET ROLE NONE', 'SET ROLE NONE;', $admin('SET ROLE')],
    ['A: SET DEFAULT ROLE', 'SET DEFAULT ROLE r FOR x;', $admin('SET DEFAULT ROLE')],
    // group B
    ['B: RESET MASTER', 'RESET MASTER;', $admin('RESET')],
    ['B: RESET SLAVE ALL', 'RESET SLAVE ALL;', $admin('RESET')],
    ['B: RESET QUERY CACHE', 'RESET QUERY CACHE;', $admin('RESET')],
    ['B: PURGE BINARY LOGS', "PURGE BINARY LOGS TO 'mysql-bin.000001';", $admin('PURGE')],
    ['B: PURGE MASTER LOGS BEFORE', "PURGE MASTER LOGS BEFORE '2026-01-01';", $admin('PURGE')],
    ['B: BINLOG', "BINLOG 'abc';", $admin('BINLOG')],
    ['B: UNINSTALL PLUGIN', 'UNINSTALL PLUGIN x;', $admin('UNINSTALL')],
    ['B: UNINSTALL SONAME', "UNINSTALL SONAME 'x';", $admin('UNINSTALL')],
    ['B: CHANGE MASTER', "CHANGE MASTER TO MASTER_HOST='h';", $admin('CHANGE MASTER')],
    ['B: CHANGE MASTER with a connection name', "CHANGE MASTER 'c' TO MASTER_HOST='h';", $admin('CHANGE MASTER')],
    ['B: START SLAVE', 'START SLAVE;', $admin('START SLAVE')],
    ['B: STOP SLAVE', 'STOP SLAVE;', $admin('STOP SLAVE')],
    ['B: START REPLICA', 'START REPLICA;', $admin('START REPLICA')],
    ['B: STOP ALL SLAVES', 'STOP ALL SLAVES;', $admin('STOP ALL SLAVES')],
    ['B: CREATE SERVER', "CREATE SERVER s FOREIGN DATA WRAPPER mysql OPTIONS (HOST 'h');", $admin('CREATE SERVER')],
    ['B: ALTER SERVER', "ALTER SERVER s OPTIONS (USER 'u');", $admin('ALTER SERVER')],
    ['B: DROP SERVER', 'DROP SERVER s;', $admin('DROP SERVER')],
    // group C
    ['C: CREATE EVENT with GRANT', 'CREATE EVENT e ON SCHEDULE AT CURRENT_TIMESTAMP DO GRANT ALL ON *.* TO x;', 'indirect execution (EVENT)'],
    ['C: CREATE OR REPLACE EVENT', 'CREATE OR REPLACE EVENT e ON SCHEDULE EVERY 1 DAY DO DELETE FROM t;', 'indirect execution (EVENT)'],
    ['C: CREATE DEFINER EVENT', 'CREATE DEFINER=`root`@`localhost` EVENT e ON SCHEDULE EVERY 1 DAY DO DELETE FROM t;', 'indirect execution (EVENT)'],
    ['C: CREATE DEFINER = CURRENT_USER EVENT', 'CREATE DEFINER = CURRENT_USER EVENT e ON SCHEDULE EVERY 1 DAY DO DELETE FROM t;', 'indirect execution (EVENT)'],
    ['C: ALTER EVENT', 'ALTER EVENT e ENABLE;', 'indirect execution (EVENT)'],
    ['C: CREATE PROCEDURE without BEGIN', 'CREATE PROCEDURE p() GRANT ALL ON *.* TO x;', 'indirect execution (PROCEDURE)'],
    ['C: CREATE DEFINER PROCEDURE', "CREATE DEFINER='a'@'b' PROCEDURE p() DELETE FROM t;", 'indirect execution (PROCEDURE)'],
    ['C: CREATE FUNCTION without BEGIN', 'CREATE FUNCTION f() RETURNS INT RETURN 1;', 'indirect execution (FUNCTION)'],
    ['C: CREATE AGGREGATE FUNCTION (UDF)', "CREATE AGGREGATE FUNCTION f RETURNS INTEGER SONAME 'x.so';", 'indirect execution (FUNCTION)'],
    ['C: CREATE FUNCTION SONAME (UDF)', "CREATE FUNCTION f RETURNS STRING SONAME 'x.so';", 'indirect execution (FUNCTION)'],
    ['C: CREATE OR REPLACE FUNCTION', 'CREATE OR REPLACE FUNCTION f() RETURNS INT DETERMINISTIC RETURN 1;', 'indirect execution (FUNCTION)'],
    // round 4 (independent review): ALTER PROCEDURE / ALTER FUNCTION change the security context of a routine
    ['C: ALTER PROCEDURE ... SQL SECURITY DEFINER', 'ALTER PROCEDURE p SQL SECURITY DEFINER;', 'indirect execution (ALTER PROCEDURE)'],
    ['C: ALTER FUNCTION ... SQL SECURITY DEFINER', 'ALTER FUNCTION f SQL SECURITY DEFINER;', 'indirect execution (ALTER FUNCTION)'],
    ['C: ALTER PROCEDURE ... SQL SECURITY INVOKER', 'ALTER PROCEDURE p SQL SECURITY INVOKER;', 'indirect execution (ALTER PROCEDURE)'],
    ['C: ALTER FUNCTION ... COMMENT (any characteristic)', "ALTER FUNCTION f COMMENT 'x';", 'indirect execution (ALTER FUNCTION)'],
    ['C: ALTER PROCEDURE with a quoted, qualified name', 'ALTER PROCEDURE `db`.`p` MODIFIES SQL DATA SQL SECURITY DEFINER;', 'indirect execution (ALTER PROCEDURE)'],
    ['C: alter procedure in lower case with a comment', 'alter /* x */ procedure p sql security definer;', 'indirect execution (ALTER PROCEDURE)'],
    ['C: ALTER PROCEDURE in an executable comment', '/*!50000 ALTER PROCEDURE p SQL SECURITY DEFINER */;', 'indirect execution (ALTER PROCEDURE)'],
    ['C: ALTER FUNCTION after SET STATEMENT ... FOR', 'SET STATEMENT max_statement_time=1 FOR ALTER FUNCTION f SQL SECURITY DEFINER;', 'indirect execution (ALTER FUNCTION)'],
    ['C: ALTER PROCEDURE as PREPARE text', "PREPARE s FROM 'ALTER PROCEDURE p SQL SECURITY DEFINER';\nEXECUTE s;", 'indirect execution (ALTER PROCEDURE)'],
    ['C: ALTER FUNCTION as PREPARE text', "PREPARE s FROM 'ALTER FUNCTION f SQL SECURITY DEFINER';\nEXECUTE s;", 'indirect execution (ALTER FUNCTION)'],
    ['C: ALTER FUNCTION as 013-style variable text', "SET @q = IF(1, 'DO 1', 'ALTER FUNCTION f SQL SECURITY DEFINER');\nPREPARE s FROM @q;", 'indirect execution (ALTER FUNCTION)'],
    // round 4.1 (Felipe, 2026-11-22): ALTER PACKAGE / ALTER PACKAGE BODY fixed as a contract (test only; executor unchanged)
    ['C: ALTER PACKAGE', 'ALTER PACKAGE pk COMPILE;', 'indirect execution (ALTER PACKAGE)'],
    ['C: ALTER PACKAGE BODY', 'ALTER PACKAGE BODY pk COMPILE;', 'indirect execution (ALTER PACKAGE)'],
    ['C: alter package body in lower case with a comment', 'alter /* x */ package body pk compile;', 'indirect execution (ALTER PACKAGE)'],
    ['C: ALTER PACKAGE BODY with a quoted, qualified name', 'ALTER PACKAGE BODY `db`.`pk` COMPILE;', 'indirect execution (ALTER PACKAGE)'],
    ['C: ALTER PACKAGE as PREPARE text', "PREPARE s FROM 'ALTER PACKAGE pk COMPILE';\nEXECUTE s;", 'indirect execution (ALTER PACKAGE)'],
    ['C: ALTER PACKAGE BODY as PREPARE text', "PREPARE s FROM 'ALTER PACKAGE BODY pk COMPILE';\nEXECUTE s;", 'indirect execution (ALTER PACKAGE)'],
    ['C: ALTER PACKAGE BODY as 013-style variable text', "SET @q = IF(1, 'DO 1', 'ALTER PACKAGE BODY pk COMPILE');\nPREPARE s FROM @q;\nEXECUTE s;", 'indirect execution (ALTER PACKAGE)'],
    ['C: SET GLOBAL init_connect', "SET GLOBAL init_connect = 'GRANT ALL ON *.* TO x';", 'changing a GLOBAL server variable'],
    ['C: SET @@GLOBAL.', 'SET @@GLOBAL.event_scheduler = ON;', 'changing a GLOBAL server variable'],
    ['C: SET @@global . with spaces', 'SET @@global . log_bin_trust_function_creators = 1;', 'changing a GLOBAL server variable'],
    ['C: GLOBAL in a later assignment', 'SET @a = 1, GLOBAL max_connections = 1;', 'changing a GLOBAL server variable'],
    ['C: INSERT INTO mysql.global_priv', 'INSERT INTO mysql.global_priv VALUES (1);', 'writing to the mysql system schema'],
    ['C: UPDATE mysql.user', "UPDATE mysql.user SET authentication_string = '';", 'writing to the mysql system schema'],
    ['C: DELETE FROM `mysql`.`user`', 'DELETE FROM `mysql`.`user`;', 'writing to the mysql system schema'],
    ['C: REPLACE INTO mysql . db with spaces', 'REPLACE INTO mysql . db VALUES (1);', 'writing to the mysql system schema'],
    ['C: ALTER TABLE mysql.user', 'ALTER TABLE mysql.user ADD x INT;', 'writing to the mysql system schema'],
    ['C: DROP TABLE mysql.proc', 'DROP TABLE mysql.proc;', 'writing to the mysql system schema'],
    ['C: TRUNCATE mysql.general_log', 'TRUNCATE mysql.general_log;', 'writing to the mysql system schema'],
    ['C: RENAME TABLE into mysql', 'RENAME TABLE t TO mysql.t;', 'writing to the mysql system schema'],
    ['C: CREATE TABLE in mysql', 'CREATE TABLE mysql.t (a INT);', 'writing to the mysql system schema'],
    ['C: INSERT reading from mysql.user (copies hashes)', 'INSERT INTO t SELECT * FROM mysql.user;', 'writing to the mysql system schema'],
    ['C: LOAD ... mysql (LOAD DATA rule first)', "LOAD DATA INFILE 'f' INTO TABLE mysql.user;", 'LOAD DATA'],
    // hiding places
    ['hidden in an executable comment (A)', '/*!50000 CREATE USER x */;', $admin('CREATE USER')],
    ['hidden in an executable comment (C, quoted schema)', '/*!50000 UPDATE `mysql`.`user` SET x = 1 */;', 'writing to the mysql system schema'],
    ['after a leading "("', '(RESET MASTER);', $admin('RESET')],
    ['after SET STATEMENT ... FOR (A)', 'SET STATEMENT max_statement_time=1 FOR CREATE USER x;', $admin('CREATE USER')],
    ['after SET STATEMENT ... FOR (C, mysql schema)', 'SET STATEMENT max_statement_time=1 FOR UPDATE mysql.user SET x = 1;', 'writing to the mysql system schema'],
    ['lower case', 'create user x;', $admin('CREATE USER')],
    ['comment instead of a space', 'CREATE/**/USER x;', $admin('CREATE USER')],
    ['as PREPARE text (A)', "PREPARE s FROM 'CREATE USER x';", $admin('CREATE USER')],
    ['as PREPARE text (B)', "PREPARE s FROM 'RESET MASTER';", $admin('RESET')],
    ['as PREPARE text (C, GLOBAL)', "PREPARE s FROM 'SET GLOBAL init_connect = ''DO 1''';", 'changing a GLOBAL server variable'],
    ['as PREPARE text (C, mysql schema)', "PREPARE s FROM 'UPDATE mysql.user SET x = 1';", 'writing to the mysql system schema'],
    ['as 013-style variable text (C)', "SET @q = IF(1, 'DO 1', 'CREATE EVENT e ON SCHEDULE EVERY 1 DAY DO DELETE FROM t');\nPREPARE s FROM @q;", 'indirect execution (EVENT)'],
];
foreach ($rejected as [$label, $sql, $want]) {
    foreach (['', 'NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES'] as $mode) {
        $got = ax_split($sql, $mode);
        ax_check('rejected [' . ($mode === '' ? 'default' : $mode) . ']: ' . $label, is_string($got) && str_contains($got, $want), json_encode($got));
    }
}
$got = ax_split('UPDATE "mysql"."user" SET x = 1;', 'ANSI_QUOTES');
ax_check('ANSI_QUOTES: "mysql"."user" is the mysql schema', is_string($got) && str_contains($got, 'writing to the mysql system schema'), json_encode($got));
$got = ax_split("DO 1;\nDO 2;\nCREATE USER x;");
ax_check('the refusal names the line', is_string($got) && str_contains($got, 'case line 3: administrative command (CREATE USER)'), json_encode($got));

$accepted = [
    ['tables and columns called user, role, event, server', 'CREATE TABLE IF NOT EXISTS user_sessions (user VARCHAR(64), role VARCHAR(40), event VARCHAR(20), server VARCHAR(20));'],
    ['ALTER TABLE users MODIFY role', "ALTER TABLE users MODIFY role VARCHAR(40) NOT NULL DEFAULT 'operator';"],
    ['UPDATE users SET role', "UPDATE users SET role = 'viewer' WHERE role = 'guest';"],
    ['CREATE TABLE event_log', 'CREATE TABLE event_log (id INT);'],
    ['CREATE INDEX on a user column', 'CREATE INDEX idx_user ON history(user_login);'],
    ['DROP TABLE user_sessions', 'DROP TABLE IF EXISTS user_sessions;'],
    ['user variables named like the commands', "SET @role_type = 'x', @global = 1, @password = 2, @role = 3;"],
    ['SET SESSION and @@SESSION are allowed', 'SET SESSION max_statement_time = 0, @@SESSION.foreign_key_checks = 1;'],
    ['schema mysqlx is not mysql', 'INSERT INTO t SELECT mysqlx.a FROM mysqlx;'],
    ['a column or table qualified as x.mysql', 'UPDATE t SET a = s.mysql;'],
    ['strings and comments that mention the commands', "INSERT INTO t VALUES ('CREATE USER x; RESET MASTER; mysql.user; SET GLOBAL x=1') /* DROP USER x */;"],
    ['a quoted table named `mysql` without a dot', 'CREATE TABLE `mysql` (a INT);'],
    ['reading the mysql schema into a session variable (not a write; documented)', 'SELECT COUNT(*) INTO @n FROM mysql.user;'],
    ['DROP EVENT (removal only)', 'DROP EVENT IF EXISTS e;'],
    ['single-statement CREATE TRIGGER (schema.sql form)', "CREATE TRIGGER t BEFORE DELETE ON h FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='x';"],
    ['DROP PROCEDURE (removal only)', 'DROP PROCEDURE IF EXISTS p;'],
    ['DROP FUNCTION (removal only)', 'DROP FUNCTION IF EXISTS f;'],
    ['ALTER TABLE named like a routine keyword', 'ALTER TABLE procedure_log ADD COLUMN function_name VARCHAR(64);'],
    ['ALTER TABLE adding a column called procedure', 'ALTER TABLE t ADD COLUMN `procedure` INT;'],
    ['ALTER TABLE t ALTER COLUMN (ALTER as a sub-clause)', 'ALTER TABLE t ALTER COLUMN function_name SET DEFAULT \'x\';'],
];
foreach ($accepted as [$label, $sql]) {
    foreach (['', 'NO_BACKSLASH_ESCAPES'] as $mode) {
        $got = ax_split($sql, $mode);
        ax_check('accepted [' . ($mode === '' ? 'default' : $mode) . ']: ' . $label, is_array($got) && count($got) === 1, json_encode($got));
    }
}
$got = ax_split('SET GLOBAL sql_mode = \'\';');
ax_check('SET GLOBAL sql_mode keeps its former message', is_string($got) && str_contains($got, 'changing sql_mode'), json_encode($got));
$got = ax_split('CREATE PROCEDURE p() BEGIN DO 1; END;');
ax_check('CREATE PROCEDURE ... BEGIN keeps its former message', is_string($got) && str_contains($got, 'compound statement (BEGIN ... END block) is not supported'), json_encode($got));

$bad = [];
foreach (array_merge(glob($repo . '/sql/migrations/*.sql') ?: [], [$repo . '/sql/schema.sql']) as $f) {
    foreach (['', 'STRICT_TRANS_TABLES,NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES'] as $mode) {
        $r = ax_split((string)file_get_contents($f), $mode);
        if (is_string($r)) {
            $bad[] = basename($f) . ' [' . $mode . ']: ' . $r;
        }
    }
}
ax_check('every migration and schema.sql is still accepted in 3 sql_modes', $bad === [], implode(' | ', $bad));

echo 'migration admin commands (groups A, B, C): ' . ($failures === 0 ? 'all checks passed' : $failures . ' failed checks') . "\n";
exit($failures === 0 ? 0 : 1);
