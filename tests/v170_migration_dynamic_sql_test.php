<?php

declare(strict_types=1);

/*
 * v1.7.0 (B25 executor, independent review fix) — dynamic SQL in migrations (app/core/sql_statements.php,
 * sql_dynamic_sql_reason()). The splitter must validate the SQL that PREPARE will run, not only the outer statement:
 * - EXECUTE IMMEDIATE is rejected in every form;
 * - PREPARE name FROM accepts only a string literal, or a user variable assigned by the statement right before it with
 *   SET @var = 'literal' or SET @var = IF(condition, 'literal', 'literal') (pattern of 013_roles_user_admin.sql);
 * - every literal that can become the prepared text must be exactly one statement accepted by the splitter and not
 *   dynamic SQL itself, so administrative commands, transaction control, sql_mode changes, result sets, LOAD DATA,
 *   nested PREPARE/EXECUTE etc. are rejected also when they are hidden in dynamic SQL;
 * - EXECUTE name needs a PREPARE of that name earlier in the same file.
 * Positive cases prove that migration 013 keeps splitting into the same 14 statements. No database is used.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$repo = dirname(__DIR__);
require $repo . '/app/core/sql_statements.php';
$failures = 0;
function ds_check(string $label, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
    if (!$ok) {
        $failures++;
    }
}

/** @return list<string>|string */
function ds_split(string $sql, string $mode = ''): array|string
{
    try {
        return array_map(static fn (MigrationStatement $s): string => $s->sql, sql_split_statements($sql, $mode, 'case'));
    } catch (MigrationSyntaxException $e) {
        return 'EXCEPTION: ' . $e->getMessage();
    }
}

$grant = 'GRANT ALL PRIVILEGES ON *.* TO x';
$rejected = [
    // [label, sql, modes, expected message substring]
    // the three bypasses found by the independent review
    ['review #1: PREPARE FROM a literal holding GRANT', "PREPARE s FROM '{$grant}';\nEXECUTE s;\nDEALLOCATE PREPARE s;", ['', 'NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES'], 'administrative command (GRANT)'],
    ['review #2: EXECUTE IMMEDIATE with GRANT', "EXECUTE IMMEDIATE '{$grant}';", ['', 'NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES'], 'EXECUTE IMMEDIATE is not allowed'],
    ['review #3: SET @sql = GRANT, then PREPARE FROM @sql', "SET @sql = '{$grant}';\nPREPARE s FROM @sql;\nEXECUTE s;", ['', 'NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES'], 'administrative command (GRANT)'],
    // EXECUTE IMMEDIATE in every form
    ['EXECUTE IMMEDIATE with harmless SQL', "EXECUTE IMMEDIATE 'DO 1';", [''], 'EXECUTE IMMEDIATE is not allowed'],
    ['EXECUTE IMMEDIATE from a variable', "SET @q = 'DO 1';\nEXECUTE IMMEDIATE @q;", [''], 'EXECUTE IMMEDIATE is not allowed'],
    ['EXECUTE IMMEDIATE from an expression', "EXECUTE IMMEDIATE CONCAT('GRA', 'NT ALL ON *.* TO x');", [''], 'EXECUTE IMMEDIATE is not allowed'],
    ['EXECUTE IMMEDIATE in lower case with a comment', "execute /* x */ immediate 'DO 1';", [''], 'EXECUTE IMMEDIATE is not allowed'],
    ['EXECUTE IMMEDIATE in an executable comment', "/*!100206 EXECUTE IMMEDIATE '{$grant}' */;", [''], 'EXECUTE IMMEDIATE is not allowed'],
    ['SET STATEMENT ... FOR EXECUTE IMMEDIATE', "SET STATEMENT max_statement_time=1 FOR EXECUTE IMMEDIATE '{$grant}';", [''], 'EXECUTE IMMEDIATE is not allowed'],
    ['SET STATEMENT ... FOR PREPARE', "SET STATEMENT max_statement_time=1 FOR PREPARE s FROM 'DO 1';", [''], 'not allowed after SET STATEMENT'],
    ['SET STATEMENT ... FOR EXECUTE', "PREPARE s FROM 'DO 1';\nSET STATEMENT max_statement_time=1 FOR EXECUTE s;", [''], 'not allowed after SET STATEMENT'],
    // administrative and other refused commands inside the prepared text
    ['prepared FLUSH', "PREPARE s FROM 'FLUSH PRIVILEGES';", [''], 'administrative command (FLUSH)'],
    ['prepared KILL', "PREPARE s FROM 'KILL 1';", [''], 'administrative command (KILL)'],
    ['prepared SHUTDOWN', "PREPARE s FROM 'SHUTDOWN';", [''], 'administrative command (SHUTDOWN)'],
    ['prepared INSTALL PLUGIN', "PREPARE s FROM 'INSTALL PLUGIN x SONAME ''x.so''';", [''], 'administrative command (INSTALL)'],
    ['prepared REVOKE in lower case', "PREPARE s FROM 'revoke all privileges, grant option from x';", [''], 'administrative command (REVOKE)'],
    ['prepared GRANT after a comment', "PREPARE s FROM '/* c */ GRANT ALL ON *.* TO x';", [''], 'administrative command (GRANT)'],
    ['prepared GRANT hidden in an executable comment', "PREPARE s FROM '/*!50000 GRANT ALL ON *.* TO x */';", [''], 'administrative command (GRANT)'],
    ['prepared GRANT spelled with a backslash escape (default mode)', "PREPARE s FROM 'GR\\ANT ALL ON *.* TO x';", [''], 'administrative command (GRANT)'],
    ['prepared GRANT after SET STATEMENT ... FOR', "PREPARE s FROM 'SET STATEMENT max_statement_time=1 FOR GRANT ALL ON *.* TO x';", [''], 'administrative command (GRANT)'],
    ['prepared COMMIT', "PREPARE s FROM 'COMMIT';", [''], 'transaction control'],
    ['prepared START TRANSACTION', "PREPARE s FROM 'START TRANSACTION';", [''], 'transaction control'],
    ['prepared SET sql_mode', "PREPARE s FROM 'SET sql_mode = ''''';", [''], 'changing sql_mode'],
    ['prepared SET autocommit', "PREPARE s FROM 'SET autocommit = 0';", [''], 'changing autocommit'],
    ['prepared SELECT (result set)', "PREPARE s FROM 'SELECT 1';", [''], 'result set'],
    ['prepared LOAD DATA', "PREPARE s FROM 'LOAD DATA INFILE ''/etc/passwd'' INTO TABLE t';", [''], 'LOAD DATA'],
    ['prepared INTO OUTFILE', "PREPARE s FROM 'SELECT * FROM t INTO OUTFILE ''/tmp/x''';", [''], 'INTO OUTFILE'],
    ['prepared USE', "PREPARE s FROM 'USE mysql';", [''], 'USE'],
    ['prepared nested PREPARE', "PREPARE s FROM 'PREPARE t FROM ''DO 1''';", [''], 'nested PREPARE'],
    ['prepared nested EXECUTE', "PREPARE s FROM 'EXECUTE t';", [''], 'prepared text line 1: dynamic SQL: EXECUTE t without a PREPARE'],
    ['prepared nested EXECUTE IMMEDIATE', "PREPARE s FROM 'EXECUTE IMMEDIATE ''DO 1''';", [''], 'EXECUTE IMMEDIATE is not allowed'],
    ['prepared compound trigger', "PREPARE s FROM 'CREATE TRIGGER t BEFORE UPDATE ON h FOR EACH ROW BEGIN SET NEW.a = 1; END';", [''], 'dynamic SQL'],
    ['prepared single-statement trigger', "PREPARE s FROM 'CREATE TRIGGER t BEFORE UPDATE ON h FOR EACH ROW SET NEW.a = 1';", [''], 'CREATE TRIGGER is not allowed in prepared text'],
    ['prepared text with two statements', "PREPARE s FROM 'DO 1; {$grant}';", [''], 'administrative command (GRANT)'],
    ['prepared text with two harmless statements', "PREPARE s FROM 'DO 1; DO 2';", [''], 'exactly one statement'],
    ['prepared text with a trailing ";"', "PREPARE s FROM 'DO 1;';", [''], 'exactly one statement'],
    ['prepared text with a leading comment', "PREPARE s FROM '/* x */ DO 1';", [''], 'exactly one statement'],
    ['empty prepared text', "PREPARE s FROM '';", [''], 'exactly one statement'],
    ['prepared text with an unterminated string', "PREPARE s FROM 'DO ''x';", [''], 'unterminated string'],
    ['prepared text with a NUL escape (default mode)', "PREPARE s FROM 'DO 1\\0';", [''], 'NUL byte'],
    // where the prepared text comes from
    ['PREPARE FROM a variable never assigned in the file', "PREPARE s FROM @q;", [''], 'needs the statement right before it'],
    ['PREPARE FROM a variable assigned two statements before', "SET @q = 'DO 1';\nDO 2;\nPREPARE s FROM @q;", [''], 'needs the statement right before it'],
    ['PREPARE FROM another variable than the one just assigned', "SET @a = 'DO 1';\nPREPARE s FROM @b;", [''], 'needs the statement right before it'],
    ['PREPARE FROM a variable reassigned by SELECT ... INTO', "SET @q = 'DO 1';\nSELECT '{$grant}' INTO @q;\nPREPARE s FROM @q;", [''], 'needs the statement right before it'],
    ['PREPARE FROM a variable assigned by SELECT ... INTO', "SELECT '{$grant}' INTO @q;\nPREPARE s FROM @q;", [''], 'needs the statement right before it'],
    ['PREPARE FROM a variable built with CONCAT', "SET @q = CONCAT('GRA', 'NT ALL ON *.* TO x');\nPREPARE s FROM @q;", [''], 'needs the statement right before it'],
    ['PREPARE FROM a variable built with CHAR()', "SET @q = CHAR(71,82,65,78,84);\nPREPARE s FROM @q;", [''], 'needs the statement right before it'],
    ['PREPARE FROM adjacent literals', "SET @q = 'GRA' 'NT ALL ON *.* TO x';\nPREPARE s FROM @q;", [''], 'needs the statement right before it'],
    ['PREPARE FROM a hexadecimal literal variable', "SET @q = 0x4752414E5420414C4C;\nPREPARE s FROM @q;", [''], 'needs the statement right before it'],
    ['PREPARE FROM an X\'..\' literal variable', "SET @q = X'4752414E54';\nPREPARE s FROM @q;", [''], 'needs the statement right before it'],
    ['PREPARE FROM a literal with a character set introducer', "SET @q = _utf8mb4'{$grant}';\nPREPARE s FROM @q;", [''], 'needs the statement right before it'],
    ['PREPARE FROM a variable with a COLLATE clause', "SET @q = 'DO 1' COLLATE utf8mb4_bin;\nPREPARE s FROM @q;", [''], 'needs the statement right before it'],
    ['PREPARE FROM a variable assigned twice in one SET', "SET @q = 'DO 1', @q = '{$grant}';\nPREPARE s FROM @q;", [''], 'needs the statement right before it'],
    ['PREPARE FROM a variable assigned with :=', "SET @q := 'DO 1';\nPREPARE s FROM @q;", [''], 'needs the statement right before it'],
    ['PREPARE FROM an IF() whose branch is an expression', "SET @q = IF(1, 'DO 1', CONCAT('GRA', 'NT ALL ON *.* TO x'));\nPREPARE s FROM @q;", [''], 'needs the statement right before it'],
    ['PREPARE FROM an IF() whose branch holds GRANT', "SET @q = IF(@t LIKE 'enum(%', 'DO 1', '{$grant}');\nPREPARE s FROM @q;", ['', 'NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES'], 'administrative command (GRANT)'],
    ['PREPARE FROM an IF() whose first branch holds FLUSH', "SET @q = IF(@t = 1, 'FLUSH PRIVILEGES', 'DO 1');\nPREPARE s FROM @q;", [''], 'administrative command (FLUSH)'],
    ['PREPARE FROM an IF() with four arguments', "SET @q = IF(@t = 1, 'DO 1', 'DO 2', 'DO 3');\nPREPARE s FROM @q;", [''], 'needs the statement right before it'],
    ['PREPARE FROM an IF() with an assignment in the condition', "SET @q = IF((@t := 1) = 1, 'DO 1', 'DO 2');\nPREPARE s FROM @q;", [''], 'needs the statement right before it'],
    ['PREPARE FROM an IF() followed by more text', "SET @q = IF(@t = 1, 'DO 1', 'DO 2') + 0;\nPREPARE s FROM @q;", [''], 'needs the statement right before it'],
    ['PREPARE FROM a quoted variable name', "SET @`q` = 'DO 1';\nPREPARE s FROM @`q`;", [''], 'PREPARE accepts only a string literal or a user variable'],
    ['PREPARE FROM an expression', "PREPARE s FROM CONCAT('GRA', 'NT ALL ON *.* TO x');", [''], 'PREPARE accepts only a string literal or a user variable'],
    ['PREPARE FROM a system variable', "PREPARE s FROM @@init_connect;", [''], 'PREPARE accepts only a string literal or a user variable'],
    ['vetted SET hidden in an executable comment', "/*!50000 SET @q = 'DO 1' */;\nPREPARE s FROM @q;", [''], 'needs the statement right before it'],
    ['PREPARE in an executable comment', "/*!50000 PREPARE s FROM '{$grant}' */;", [''], 'executable comments are not allowed in PREPARE'],
    ['PREPARE with a quoted statement name', "PREPARE `s` FROM 'DO 1';", [''], 'PREPARE name FROM ... expected'],
    ['the vetted variable of the previous file is not carried over', "PREPARE s FROM @role_sql;", [''], 'needs the statement right before it'],
    // EXECUTE
    ['EXECUTE without PREPARE in the file', 'EXECUTE s;', [''], 'without a PREPARE of that name'],
    ['EXECUTE after DEALLOCATE', "PREPARE s FROM 'DO 1';\nDEALLOCATE PREPARE s;\nEXECUTE s;", [''], 'without a PREPARE of that name'],
    ['EXECUTE after DROP PREPARE', "PREPARE s FROM 'DO 1';\nDROP PREPARE s;\nEXECUTE s;", [''], 'without a PREPARE of that name'],
    ['EXECUTE of another name', "PREPARE s FROM 'DO 1';\nEXECUTE t;", [''], 'without a PREPARE of that name'],
    ['EXECUTE with trailing text', "PREPARE s FROM 'DO 1';\nEXECUTE s 1;", [''], 'EXECUTE name [USING ...] expected'],
    ['EXECUTE in an executable comment', "PREPARE s FROM 'DO 1';\n/*!50000 EXECUTE s */;", [''], 'executable comments are not allowed in EXECUTE'],
];
foreach ($rejected as [$label, $sql, $modes, $want]) {
    foreach ($modes as $mode) {
        $got = ds_split($sql, $mode);
        ds_check('rejected [' . ($mode === '' ? 'default' : $mode) . ']: ' . $label, is_string($got) && str_contains($got, $want), json_encode($got));
    }
}
$got = ds_split("DO 1;\nSET @q = '{$grant}';\nPREPARE s FROM @q;");
ds_check('the refusal names the line of the PREPARE', is_string($got) && str_contains($got, 'case line 3: dynamic SQL, prepared text line 1: administrative command (GRANT)'), json_encode($got));

$accepted = [
    ['PREPARE FROM a literal, EXECUTE, DEALLOCATE', "PREPARE s FROM 'DO 1';\nEXECUTE s;\nDEALLOCATE PREPARE s;", ["PREPARE s FROM 'DO 1'", 'EXECUTE s', 'DEALLOCATE PREPARE s']],
    ['013 pattern: SET @v = IF(...), PREPARE, EXECUTE, DEALLOCATE', "SET @t = (SELECT 1);\nSET @v = IF(@t LIKE 'enum(%', 'ALTER TABLE users MODIFY role VARCHAR(40) NOT NULL DEFAULT ''operator''', 'SET @noop=1');\nPREPARE st FROM @v;\nEXECUTE st;\nDEALLOCATE PREPARE st;",
        ['SET @t = (SELECT 1)', "SET @v = IF(@t LIKE 'enum(%', 'ALTER TABLE users MODIFY role VARCHAR(40) NOT NULL DEFAULT ''operator''', 'SET @noop=1')", 'PREPARE st FROM @v', 'EXECUTE st', 'DEALLOCATE PREPARE st']],
    ['SET @v = literal, PREPARE FROM @v', "SET @v = 'ALTER TABLE t ADD COLUMN c INT';\nPREPARE s FROM @v;\nEXECUTE s;", ["SET @v = 'ALTER TABLE t ADD COLUMN c INT'", 'PREPARE s FROM @v', 'EXECUTE s']],
    ['EXECUTE ... USING', "PREPARE s FROM 'UPDATE t SET a = ? WHERE b = ?';\nEXECUTE s USING @a, @b;", ["PREPARE s FROM 'UPDATE t SET a = ? WHERE b = ?'", 'EXECUTE s USING @a, @b']],
    ['EXECUTE twice and DROP PREPARE', "PREPARE s FROM 'DO 1';\nEXECUTE s;\nEXECUTE s;\nDROP PREPARE s;", ["PREPARE s FROM 'DO 1'", 'EXECUTE s', 'EXECUTE s', 'DROP PREPARE s']],
    ['lower case', "set @v = if(1, 'do 1', 'do 2');\nprepare s from @v;\nexecute s;\ndeallocate prepare s;", ["set @v = if(1, 'do 1', 'do 2')", 'prepare s from @v', 'execute s', 'deallocate prepare s']],
    ['a SET that only stores text is accepted (nothing runs it)', "SET @sql = '{$grant}';", ["SET @sql = '{$grant}'"]],
    ['string literals that mention the commands are data, not dynamic SQL', "INSERT INTO t VALUES ('EXECUTE IMMEDIATE ''GRANT''', 'PREPARE');", ["INSERT INTO t VALUES ('EXECUTE IMMEDIATE ''GRANT''', 'PREPARE')"]],
];
foreach ($accepted as [$label, $sql, $expected]) {
    foreach (['', 'NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES'] as $mode) {
        $got = ds_split($sql, $mode);
        ds_check('accepted [' . ($mode === '' ? 'default' : $mode) . ']: ' . $label, $got === $expected, json_encode($got));
    }
}
ds_check('literal value: doubled quotes', sql_literal_value("'a''b'", false) === "a'b" && sql_literal_value("'a''b'", true) === "a'b");
ds_check('literal value: backslash escapes follow NO_BACKSLASH_ESCAPES', sql_literal_value("'a\\'b\\n'", false) === "a'b\n" && sql_literal_value("'a\\b'", true) === 'a\\b');

// migration 013 keeps working: same 14 statements, its two dynamic texts are validated and accepted
$m013 = (string)file_get_contents($repo . '/sql/migrations/013_roles_user_admin.sql');
foreach (['', 'STRICT_TRANS_TABLES,NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES'] as $mode) {
    $got = ds_split($m013, $mode);
    ds_check('013 [' . ($mode === '' ? 'default' : $mode) . ']: accepted, 14 statements, both PREPARE/EXECUTE pairs present',
        is_array($got) && count($got) === 14 && in_array('PREPARE role_stmt FROM @role_sql', $got, true) && in_array('EXECUTE deleted_stmt', $got, true), json_encode($got));
}
ds_check('013: the role ALTER text it prepares is accepted SQL', sql_dynamic_literal_reason("'ALTER TABLE users MODIFY role VARCHAR(40) NOT NULL DEFAULT ''operator'''", '') === null);
ds_check('013: the deleted_at ALTER text it prepares is accepted SQL', sql_dynamic_literal_reason("'ALTER TABLE users ADD COLUMN deleted_at DATETIME NULL AFTER created_at'", '') === null);
ds_check('013: the no-op text it prepares is accepted SQL', sql_dynamic_literal_reason("'SET @role_noop=1'", '') === null);
$mutated = str_replace("'SET @role_noop=1');\nPREPARE role_stmt", "'GRANT ALL ON *.* TO x');\nPREPARE role_stmt", $m013);
ds_check('013 with GRANT in place of its no-op branch is rejected', $mutated !== $m013 && is_string(ds_split($mutated)) && str_contains((string)ds_split($mutated), 'administrative command (GRANT)'));
$spaced = str_replace("PREPARE role_stmt FROM @role_sql;\n", "DO 0;\nPREPARE role_stmt FROM @role_sql;\n", $m013);
ds_check('013 with a statement between SET and PREPARE is rejected', $spaced !== $m013 && is_string(ds_split($spaced)) && str_contains((string)ds_split($spaced), 'needs the statement right before it'));

// every migration and schema.sql still accepted
$bad = [];
foreach (array_merge(glob($repo . '/sql/migrations/*.sql') ?: [], [$repo . '/sql/schema.sql']) as $f) {
    $r = ds_split((string)file_get_contents($f));
    if (is_string($r)) {
        $bad[] = basename($f) . ': ' . $r;
    }
}
ds_check('every migration and schema.sql is still accepted', $bad === [], implode(' | ', $bad));

echo 'migration dynamic SQL: ' . ($failures === 0 ? 'all checks passed' : $failures . ' failed checks') . "\n";
exit($failures === 0 ? 0 : 1);
