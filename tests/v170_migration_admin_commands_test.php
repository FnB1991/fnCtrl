<?php

declare(strict_types=1);

/*
 * v1.7.0 (executor hardening, separate from B25) — the shared SQL splitter (app/core/sql_statements.php) rejects
 * server administration statements in migrations and in the installer SQL: GRANT, REVOKE, FLUSH, KILL, SHUTDOWN and
 * INSTALL (PLUGIN / SONAME), also hidden in an executable comment, after a leading "(", after SET STATEMENT ... FOR,
 * in any letter case and in the sql_modes that change the lexical rules. The same words inside strings, comments,
 * identifiers or as part of longer words do not trigger a refusal, and none of migrations 001-022 or schema.sql uses
 * them. No database is used.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$repo = dirname(__DIR__);
require $repo . '/app/core/sql_statements.php';
$failures = 0;
function ac_check(string $label, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
    if (!$ok) {
        $failures++;
    }
}

/** @return list<string>|string */
function ac_split(string $sql, string $mode = ''): array|string
{
    try {
        return array_map(static fn (MigrationStatement $s): string => $s->sql, sql_split_statements($sql, $mode, 'case'));
    } catch (MigrationSyntaxException $e) {
        return 'EXCEPTION: ' . $e->getMessage();
    }
}

$rejected = [
    // [label, sql, word in the message]
    ['GRANT', "GRANT ALL PRIVILEGES ON *.* TO 'x'@'%';", 'GRANT'],
    ['GRANT PROXY', "GRANT PROXY ON 'a'@'%' TO 'b'@'%';", 'GRANT'],
    ['REVOKE', "REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'x'@'%';", 'REVOKE'],
    ['FLUSH PRIVILEGES', 'FLUSH PRIVILEGES;', 'FLUSH'],
    ['FLUSH TABLES WITH READ LOCK', 'FLUSH TABLES WITH READ LOCK;', 'FLUSH'],
    ['FLUSH NO_WRITE_TO_BINLOG LOGS', 'FLUSH NO_WRITE_TO_BINLOG LOGS;', 'FLUSH'],
    ['KILL', 'KILL 42;', 'KILL'],
    ['KILL QUERY', 'KILL QUERY 42;', 'KILL'],
    ['KILL HARD CONNECTION', 'KILL HARD CONNECTION 42;', 'KILL'],
    ['SHUTDOWN', 'SHUTDOWN;', 'SHUTDOWN'],
    ['SHUTDOWN WAIT FOR ALL SLAVES', 'SHUTDOWN WAIT FOR ALL SLAVES;', 'SHUTDOWN'],
    ['INSTALL PLUGIN', "INSTALL PLUGIN x SONAME 'ha_x.so';", 'INSTALL'],
    ['INSTALL SONAME', "INSTALL SONAME 'ha_x';", 'INSTALL'],
    ['lower case', 'flush privileges;', 'FLUSH'],
    ['mixed case', 'GrAnT SELECT ON t TO u;', 'GRANT'],
    ['after a leading comment', "-- c\n/* d */ KILL 1;", 'KILL'],
    ['after a leading "("', '(SHUTDOWN);', 'SHUTDOWN'],
    ['newline instead of a space', "GRANT\nSELECT ON t TO u;", 'GRANT'],
    ['comment instead of a space', 'FLUSH/**/PRIVILEGES;', 'FLUSH'],
    ['hidden in an executable comment', '/*!50000 FLUSH PRIVILEGES */;', 'FLUSH'],
    ['hidden in a MariaDB executable comment', '/*M!100100 KILL 1 */;', 'KILL'],
    ['after SET STATEMENT ... FOR', 'SET STATEMENT max_statement_time=1 FOR KILL 1;', 'KILL'],
    ['after SET STATEMENT ... FOR (lower case)', "set statement max_statement_time=1 for grant select on t to u;", 'GRANT'],
    ['second statement of a file', "DO 1;\nREVOKE SELECT ON t FROM u;", 'REVOKE'],
];
foreach ($rejected as [$label, $sql, $word]) {
    foreach (['', 'NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES'] as $mode) {
        $got = ac_split($sql, $mode);
        ac_check('rejected [' . ($mode === '' ? 'default' : $mode) . ']: ' . $label, is_string($got) && str_contains($got, 'administrative command (' . $word . ') is not allowed in a migration'), json_encode($got));
    }
}
$got = ac_split("DO 1;\nDO 2;\nFLUSH PRIVILEGES;");
ac_check('the refusal names the line of the statement', is_string($got) && str_contains($got, 'case line 3: administrative command (FLUSH)'), json_encode($got));

$accepted = [
    ['words inside strings', "INSERT INTO t VALUES ('GRANT ALL; FLUSH PRIVILEGES; KILL 1; SHUTDOWN');", ["INSERT INTO t VALUES ('GRANT ALL; FLUSH PRIVILEGES; KILL 1; SHUTDOWN')"]],
    ['words inside comments', "DO 1 /* GRANT */; -- FLUSH;\n# KILL;\nDO 2;", ['DO 1 /* GRANT */', 'DO 2']],
    ['quoted identifiers named like the commands', 'CREATE TABLE `grant` (`kill` INT, `flush` INT);', ['CREATE TABLE `grant` (`kill` INT, `flush` INT)']],
    ['column named like a command after another word', 'ALTER TABLE t ADD COLUMN install INT;', ['ALTER TABLE t ADD COLUMN install INT']],
    ['longer words that start like a command', 'DO granted_x; DO killer; DO flushed; DO installer; DO shutdowns; DO revoked;', ['DO granted_x', 'DO killer', 'DO flushed', 'DO installer', 'DO shutdowns', 'DO revoked']],
    ['INSERT ... permission rows (013 pattern)', "INSERT INTO role_permissions(role,permission_key,allowed) VALUES ('admin','admin.updates',1);", ["INSERT INTO role_permissions(role,permission_key,allowed) VALUES ('admin','admin.updates',1)"]],
    ['SET STATEMENT ... FOR an ordinary statement', 'SET STATEMENT max_statement_time=1 FOR UPDATE t SET a = 1;', ['SET STATEMENT max_statement_time=1 FOR UPDATE t SET a = 1']],
];
foreach ($accepted as [$label, $sql, $expected]) {
    foreach (['', 'NO_BACKSLASH_ESCAPES'] as $mode) {
        $got = ac_split($sql, $mode);
        ac_check('accepted [' . ($mode === '' ? 'default' : $mode) . ']: ' . $label, $got === $expected, json_encode($got));
    }
}

// The project's own SQL never uses these commands, so the hardening changes nothing for 001-022 and schema.sql.
$files = glob($repo . '/sql/migrations/*.sql') ?: [];
$files[] = $repo . '/sql/schema.sql';
$bad = [];
foreach ($files as $f) {
    try {
        sql_split_statements((string)file_get_contents($f), '', basename($f));
    } catch (MigrationSyntaxException $e) {
        $bad[] = $e->getMessage();
    }
}
ac_check('every migration and schema.sql is still accepted (' . count($files) . ' files)', $bad === [], implode(' | ', $bad));

echo 'migration admin commands: ' . ($failures === 0 ? 'all checks passed' : $failures . ' failed checks') . "\n";
exit($failures === 0 ? 0 : 1);
