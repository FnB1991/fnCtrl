<?php

declare(strict_types=1);

/*
 * v1.7.0 (B25 executor task) — compound row triggers in the shared SQL splitter (app/core/sql_statements.php).
 *
 * Part 1: byte-for-byte regression. Migrations 001-022 and sql/schema.sql split into exactly the statements (text,
 *         index, line, sha256) of the Update Engine round 2 splitter, in six sql_modes. The frozen hashes below were
 *         produced by that splitter (sha256 of json_encode of the statement lists per mode, in the order of $modes).
 * Part 2: accepted compound triggers (closed grammar), each giving ONE statement with the exact source text.
 * Part 3: rejected constructs (fail closed), inside and outside a trigger body, in the sql_modes that matter.
 * Part 4: fixture of the proposed history_no_update trigger (B25_TECHNICAL_PROPOSAL.md §4.1): it passes the grammar,
 *         and every column of `history` in schema.sql is protected by it. The real migration 023 is NOT part of this
 *         task; when it is integrated its own test must repeat the column check against the migration file.
 * No database is used.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$repo = dirname(__DIR__);
require $repo . '/app/core/sql_statements.php';
$failures = 0;
function ct_check(string $label, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
    if (!$ok) {
        $failures++;
    }
}

/** @return list<string>|string statements, or "EXCEPTION: <message>" */
function ct_split(string $sql, string $mode = ''): array|string
{
    try {
        return array_map(static fn (MigrationStatement $s): string => $s->sql, sql_split_statements($sql, $mode, 'case'));
    } catch (MigrationSyntaxException $e) {
        return 'EXCEPTION: ' . $e->getMessage();
    }
}

// ===================== Part 1: byte-for-byte regression =====================
$modes = ['', 'NO_BACKSLASH_ESCAPES', 'STRICT_TRANS_TABLES,NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES', 'ANSI', 'PIPES_AS_CONCAT'];
/** file => [statement count in the default mode, sha256 of the statement lists of all $modes] */
$frozen = [
    '001_shipment_manual.sql' => [1, 'b4e4bcce0e11b33b3eb99c92bdc4c231c6d057a7b56067486581e6ec62ba07a2'],
    '002_shipment_refs.sql' => [7, '9430e6b9e25c276c847ab1dd7b366ac15e121066e2c89da9207d69993e26727d'],
    '003_weight_fields.sql' => [1, '0b7b868f844de38e560a64e221bb6f96c7b3ad7240bdc25f100969d83c47952a'],
    '004_loading_status.sql' => [1, '4620e16af3fd063a52ee63c6fc685a035d60902e89c3cfdf2839aed368c7de5e'],
    '005_pallets.sql' => [1, '3fe7460fc48cecf939f4d38066bfbe53c161cc2f57951d02327f04dde19acb10'],
    '006_scan_events.sql' => [1, '133a3d7e8c9f0efcdc06149ba156ccdeedb44a0e28b0ecec6f9ed25aa1ef66a7'],
    '007_sh_counters.sql' => [1, '7b32a6fed2bce602841e90ea081395d3d6d1f1b1da7a29912a24c246370e4c6e'],
    '008_cmr_fields.sql' => [1, 'f15a38a77e1a97ff2beb9380d26b55cebcce4a3167530f5451bb822cd6626acd'],
    '009_cmr_carton_unit.sql' => [2, '2782cbaa1e32cc614c3ce237b42d1546fa7ed665b6ee467ec399d03b9a79c4a9'],
    '009_label_templates.sql' => [1, '1f5232abdbe66cb560d7d447454967a981f3d66d39071a1f7e190e1c7b249e4b'],
    '010_drop_legacy_uq_crn.sql' => [1, '0f97e29b9f61c973cb8c3c920ed8295e34ff77053b064d6c6ba6a32fb0dd97f8'],
    '011_user_permissions.sql' => [1, 'fa3e873467e022af6017863ecc3762e9e6b3a242f6712e935ce4902a04010b88'],
    '012_login_attempts.sql' => [1, '923232dbc0884a66a392b30f0026516dc6ec30d985820731c275281ac6d5f938'],
    '013_roles_user_admin.sql' => [14, '2039ae43faefeef8abe2e1055437bce705faac86adb50aaa1e15d1e62391c6fd'],
    '014_user_sessions_maintenance.sql' => [2, '1a59bfae916b5a87700a7fbe9a98b6ce1e69164a8f0f6c642869c04c6aae45d0'],
    '015_totp_2fa.sql' => [4, 'd8ddd4d10cbd57d7789f5e2ee6afab0966ed52ced49a1a60aabf572911ace5a3'],
    '016_customer_comma_spacing.sql' => [1, 'd97e6461bc03af2e7b43069a8a8278fde3ca68238f857e0b27ecb0858a15c8e5'],
    '017_export_permissions.sql' => [3, '35c08114615468c776e301806fd30f5cc944db08d7d2e4fffdbf09fd3a973d9c'],
    '018_loading_fields.sql' => [2, '9c47cefbfe693484c13ad9e6b9b785cc0272d23bc5bd33d65b9c78d9ff310fc7'],
    '019_shipment_recorded_by.sql' => [3, '8f54345aa0ec4a7d11f3f86a6de5d6c98c3476199aad19ffe1614bdd51f2e881'],
    '020_page_setup_customer_check.sql' => [5, '83bd3b0536869379c95a4788db78f69d91cc0dd53dbb42ef2dd10ce0535152d9'],
    '021_customer_quality.sql' => [7, 'c2813f767898e1009c090f723c34b562e47e31a49b33d6443b6221da81b0f715'],
    '022_carrier_address.sql' => [1, '3ac7b1a27e7c8314b6abb49190b9802c78b6ed27243d03a5c70cbbee9dc7d260'],
    'schema.sql' => [23, '08d6f2a6662b55229df78ca9bb8c0663a23403e4465002f72fdd591f00db12d0'],
];
foreach ($frozen as $file => [$count, $hash]) {
    $path = $file === 'schema.sql' ? $repo . '/sql/schema.sql' : $repo . '/sql/migrations/' . $file;
    if (!is_file($path)) {
        ct_check("regression: {$file} exists", false);
        continue;
    }
    $sql = (string)file_get_contents($path);
    $lists = [];
    foreach ($modes as $mode) {
        try {
            $lists[$mode] = array_map(static fn (MigrationStatement $s): array => [$s->sql, $s->index, $s->line, $s->sha256], sql_split_statements($sql, $mode, $file));
        } catch (MigrationSyntaxException $e) {
            $lists[$mode] = 'EXCEPTION: ' . $e->getMessage();
        }
    }
    ct_check("regression: {$file} splits exactly as the round 2 splitter in 6 sql_modes ({$count} statements)",
        is_array($lists['']) && count($lists['']) === $count && hash('sha256', (string)json_encode($lists)) === $hash);
}
ct_check('regression: 23 frozen sources (22 numbered migrations with two 009 files, plus schema.sql)', count($frozen) === 24);

// ===================== Part 2: accepted compound triggers =====================
$h = 'CREATE TRIGGER t1 BEFORE UPDATE ON h FOR EACH ROW';
$accepted = [
    // [label, sql, modes, expected statements]
    ['IF ... END IF with SIGNAL', "{$h}\nBEGIN\n  IF NEW.a <> OLD.a THEN\n    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no';\n  END IF;\nEND;",
        ['', 'NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES'], ["{$h}\nBEGIN\n  IF NEW.a <> OLD.a THEN\n    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no';\n  END IF;\nEND"]],
    ['statement after the trigger is split normally', "{$h} BEGIN IF NEW.a <> OLD.a THEN SIGNAL SQLSTATE '45000'; END IF; END;\nDO 1;",
        ['', 'ANSI_QUOTES'], ["{$h} BEGIN IF NEW.a <> OLD.a THEN SIGNAL SQLSTATE '45000'; END IF; END", 'DO 1']],
    ['statement before the trigger is split normally', "DO 1;\n{$h} BEGIN SIGNAL SQLSTATE '45000'; END;",
        [''], ['DO 1', "{$h} BEGIN SIGNAL SQLSTATE '45000'; END"]],
    ['IF / ELSEIF / ELSE', "{$h} BEGIN IF NEW.a = 1 THEN SET NEW.b = 1; ELSEIF NEW.a = 2 THEN SET NEW.b = 2; ELSE SIGNAL SQLSTATE '45000'; END IF; END;",
        [''], ["{$h} BEGIN IF NEW.a = 1 THEN SET NEW.b = 1; ELSEIF NEW.a = 2 THEN SET NEW.b = 2; ELSE SIGNAL SQLSTATE '45000'; END IF; END"]],
    ['nested IF inside ELSE', "{$h} BEGIN IF NEW.a IS NULL THEN SET NEW.a = 0; ELSE IF NEW.a < 0 THEN SIGNAL SQLSTATE '45000'; END IF; END IF; END",
        [''], ["{$h} BEGIN IF NEW.a IS NULL THEN SET NEW.a = 0; ELSE IF NEW.a < 0 THEN SIGNAL SQLSTATE '45000'; END IF; END IF; END"]],
    ['SET NEW with several assignments and functions', "{$h} BEGIN SET NEW.a = TRIM(NEW.a), NEW.b = COALESCE(NEW.b, OLD.b, 'x'), NEW.c = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY); END;",
        [''], ["{$h} BEGIN SET NEW.a = TRIM(NEW.a), NEW.b = COALESCE(NEW.b, OLD.b, 'x'), NEW.c = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY); END"]],
    ['body with a single SET NEW (former v161 example)', 'CREATE TRIGGER x BEFORE INSERT ON t FOR EACH ROW BEGIN SET NEW.a=1; END;',
        [''], ['CREATE TRIGGER x BEFORE INSERT ON t FOR EACH ROW BEGIN SET NEW.a=1; END']],
    ['";", END IF, COMMIT and END inside strings do not affect the block', "{$h} BEGIN IF NEW.a = 'END IF; COMMIT; END' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'x; END;'; END IF; END;",
        ['', 'NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES'], ["{$h} BEGIN IF NEW.a = 'END IF; COMMIT; END' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'x; END;'; END IF; END"]],
    ['comments with END / BEGIN / ";" inside the body do not affect the block', "{$h} BEGIN /* END; */ IF NEW.a = 1 -- END IF;\n THEN # BEGIN;\n SIGNAL SQLSTATE '45000'; END IF; END;",
        [''], ["{$h} BEGIN /* END; */ IF NEW.a = 1 -- END IF;\n THEN # BEGIN;\n SIGNAL SQLSTATE '45000'; END IF; END"]],
    ['backtick identifiers named end / begin', "CREATE TRIGGER `begin` BEFORE UPDATE ON `end` FOR EACH ROW BEGIN SET NEW.`end` = OLD.`begin`; END;",
        ['', 'ANSI_QUOTES'], ["CREATE TRIGGER `begin` BEFORE UPDATE ON `end` FOR EACH ROW BEGIN SET NEW.`end` = OLD.`begin`; END"]],
    ['ANSI_QUOTES: double-quoted identifiers', 'CREATE TRIGGER "t" BEFORE UPDATE ON "h" FOR EACH ROW BEGIN SET NEW."a" = OLD."a"; END;',
        ['ANSI_QUOTES', 'ANSI'], ['CREATE TRIGGER "t" BEFORE UPDATE ON "h" FOR EACH ROW BEGIN SET NEW."a" = OLD."a"; END']],
    ['default mode: SIGNAL SQLSTATE VALUE "45000" (double-quoted string)', "{$h} BEGIN SIGNAL SQLSTATE VALUE \"45000\"; END;",
        ['', 'NO_BACKSLASH_ESCAPES'], ["{$h} BEGIN SIGNAL SQLSTATE VALUE \"45000\"; END"]],
    ['CREATE OR REPLACE ... FOLLOWS', "CREATE OR REPLACE TRIGGER t2 BEFORE UPDATE ON h FOR EACH ROW FOLLOWS t1 BEGIN SIGNAL SQLSTATE '45000'; END;",
        [''], ["CREATE OR REPLACE TRIGGER t2 BEFORE UPDATE ON h FOR EACH ROW FOLLOWS t1 BEGIN SIGNAL SQLSTATE '45000'; END"]],
    ['CREATE TRIGGER IF NOT EXISTS ... PRECEDES', "CREATE TRIGGER IF NOT EXISTS t3 AFTER DELETE ON h FOR EACH ROW PRECEDES t1 BEGIN IF OLD.a = 1 THEN SIGNAL SQLSTATE '45000'; END IF; END;",
        [''], ["CREATE TRIGGER IF NOT EXISTS t3 AFTER DELETE ON h FOR EACH ROW PRECEDES t1 BEGIN IF OLD.a = 1 THEN SIGNAL SQLSTATE '45000'; END IF; END"]],
    ['lower-case keywords', "create trigger t4 before update on h for each row begin if new.a <=> old.a then set new.b = 1; end if; end;",
        [''], ["create trigger t4 before update on h for each row begin if new.a <=> old.a then set new.b = 1; end if; end"]],
    ['last statement without ";" after END', "{$h} BEGIN SIGNAL SQLSTATE '45000'; END",
        [''], ["{$h} BEGIN SIGNAL SQLSTATE '45000'; END"]],
    ['CRLF line endings', "{$h}\r\nBEGIN\r\n  SIGNAL SQLSTATE '45000';\r\nEND;\r\nDO 1;\r\n",
        [''], ["{$h}\r\nBEGIN\r\n  SIGNAL SQLSTATE '45000';\r\nEND", 'DO 1']],
    ['operators: LIKE ... ESCAPE, NOT IN, BETWEEN, REGEXP, IS NOT, arithmetic', "{$h} BEGIN IF NOT (NEW.a LIKE 'x!%' ESCAPE '!' AND NEW.b NOT IN (1, 2) AND NEW.c BETWEEN 1 AND 3 + 4 AND NEW.d REGEXP '^a' AND NEW.e IS NOT NULL AND -NEW.f * 2 / 3 % 4 >= 0) THEN SIGNAL SQLSTATE '45000'; END IF; END;",
        [''], ["{$h} BEGIN IF NOT (NEW.a LIKE 'x!%' ESCAPE '!' AND NEW.b NOT IN (1, 2) AND NEW.c BETWEEN 1 AND 3 + 4 AND NEW.d REGEXP '^a' AND NEW.e IS NOT NULL AND -NEW.f * 2 / 3 % 4 >= 0) THEN SIGNAL SQLSTATE '45000'; END IF; END"]],
    ['NO_BACKSLASH_ESCAPES: trailing backslash in a string inside the body', "{$h} BEGIN IF NEW.a = 'c:\\' THEN SIGNAL SQLSTATE '45000'; END IF; END;",
        ['NO_BACKSLASH_ESCAPES'], ["{$h} BEGIN IF NEW.a = 'c:\\' THEN SIGNAL SQLSTATE '45000'; END IF; END"]],
];
foreach ($accepted as [$label, $sql, $caseModes, $expected]) {
    foreach ($caseModes as $mode) {
        $got = ct_split($sql, $mode);
        ct_check('accepted [' . ($mode === '' ? 'default' : $mode) . ']: ' . $label, $got === $expected, json_encode($got));
    }
}
$st = sql_split_statements("DO 1;\n\n{$h}\nBEGIN\n SIGNAL SQLSTATE '45000';\nEND;\nDO\n 2;", '', 'case');
ct_check('index, line and sha256 around a compound trigger', count($st) === 3 && $st[1]->index === 2 && $st[1]->line === 3 && $st[2]->line === 7
    && $st[1]->sha256 === hash('sha256', "{$h}\nBEGIN\n SIGNAL SQLSTATE '45000';\nEND") && $st[2]->sql === "DO\n 2");

// ===================== Part 3: rejected constructs =====================
$b = static fn (string $body, string $head = 'CREATE TRIGGER t1 BEFORE UPDATE ON h FOR EACH ROW'): string => $head . ' BEGIN ' . $body . ' END;';
$sig = "SIGNAL SQLSTATE '45000';";
$rejected = [
    // [label, sql, modes, expected message substring]
    ['DEFINER = user@host', "CREATE DEFINER=`root`@`localhost` TRIGGER t BEFORE UPDATE ON h FOR EACH ROW BEGIN {$sig} END;", ['', 'ANSI_QUOTES'], 'DEFINER is not allowed'],
    ['DEFINER = CURRENT_USER', "CREATE OR REPLACE DEFINER = CURRENT_USER TRIGGER t BEFORE UPDATE ON h FOR EACH ROW BEGIN {$sig} END;", [''], 'DEFINER is not allowed'],
    ['COMMIT in the body', $b('COMMIT;'), [''], 'COMMIT is not allowed'],
    ['ROLLBACK in the body', $b('ROLLBACK;'), [''], 'ROLLBACK is not allowed'],
    ['START TRANSACTION in the body', $b('START TRANSACTION;'), [''], 'START is not allowed'],
    ['SAVEPOINT in the body', $b('SAVEPOINT a;'), [''], 'SAVEPOINT is not allowed'],
    ['XA in the body', $b("XA START 'x';"), [''], 'XA is not allowed'],
    ['LOCK TABLES in the body', $b('LOCK TABLES h WRITE;'), [''], 'LOCK is not allowed'],
    ['UNLOCK TABLES in the body', $b('UNLOCK TABLES;'), [''], 'UNLOCK is not allowed'],
    ['INSERT in the body', $b('INSERT INTO u VALUES (1);'), ['', 'ANSI_QUOTES'], 'INSERT is not allowed'],
    ['UPDATE in the body', $b('UPDATE u SET a = 1;'), [''], 'UPDATE is not allowed'],
    ['DELETE in the body', $b('DELETE FROM u;'), [''], 'DELETE is not allowed'],
    ['REPLACE in the body', $b('REPLACE INTO u VALUES (1);'), [''], 'REPLACE is not allowed'],
    ['CALL in the body', $b('CALL p();'), [''], 'CALL is not allowed'],
    ['PREPARE in the body', $b('PREPARE s FROM @q;'), [''], 'PREPARE is not allowed'],
    ['EXECUTE in the body', $b('EXECUTE s;'), [''], 'EXECUTE is not allowed'],
    ['DEALLOCATE in the body', $b('DEALLOCATE PREPARE s;'), [''], 'DEALLOCATE is not allowed'],
    ['DECLARE in the body', $b('DECLARE x INT;'), [''], 'DECLARE is not allowed'],
    ['CASE statement in the body', $b("CASE WHEN NEW.a = 1 THEN {$sig} END CASE;"), [''], 'CASE is not allowed'],
    ['CASE expression in an IF condition', $b("IF CASE WHEN NEW.a = 1 THEN 1 END = 1 THEN {$sig} END IF;"), [''], 'CASE is not allowed'],
    ['CASE expression in SET NEW', $b('SET NEW.a = CASE WHEN OLD.a = 1 THEN 2 END;'), [''], 'CASE is not allowed'],
    ['LOOP in the body', $b('LOOP SET NEW.a = 1; END LOOP;'), [''], 'LOOP is not allowed'],
    ['WHILE in the body', $b('WHILE 1 DO SET NEW.a = 1; END WHILE;'), [''], 'WHILE is not allowed'],
    ['REPEAT in the body', $b('REPEAT SET NEW.a = 1; UNTIL 1 END REPEAT;'), [''], 'REPEAT is not allowed'],
    ['LEAVE in the body', $b('LEAVE x;'), [''], 'LEAVE is not allowed'],
    ['ITERATE in the body', $b('ITERATE x;'), [''], 'ITERATE is not allowed'],
    ['RETURN in the body', $b('RETURN 1;'), [''], 'RETURN is not allowed'],
    ['label before a nested block', $b("l1: BEGIN {$sig} END;"), [''], 'compound statement in CREATE TRIGGER'],
    ['nested BEGIN', $b("BEGIN {$sig} END;"), [''], 'BEGIN is not allowed'],
    ['labelled trigger body (label before BEGIN)', "CREATE TRIGGER t BEFORE UPDATE ON h FOR EACH ROW l1: BEGIN {$sig} END l1;", [''], 'compound statement'],
    ['BEGIN NOT ATOMIC as the body', "CREATE TRIGGER t BEFORE UPDATE ON h FOR EACH ROW BEGIN NOT ATOMIC {$sig} END;", [''], 'compound statement in CREATE TRIGGER'],
    ['END with a label', "CREATE TRIGGER t BEFORE UPDATE ON h FOR EACH ROW BEGIN {$sig} END x;", [''], 'only END IF and the final END'],
    ['SET @user variable', $b('SET @x = 1;'), [''], 'only SET NEW.column'],
    ['SET sql_mode', $b("SET sql_mode = '';"), [''], 'only SET NEW.column'],
    ['SET autocommit', $b('SET autocommit = 0;'), [''], 'only SET NEW.column'],
    ['SET SESSION variable', $b('SET SESSION x = 1;'), [''], 'only SET NEW.column'],
    ['SET OLD.column', $b('SET OLD.a = 1;'), [''], 'only SET NEW.column'],
    ['second assignment is not NEW.', $b('SET NEW.a = 1, @x = 2;'), [''], 'only SET NEW.column'],
    ['SET NEW in an AFTER trigger', $b('SET NEW.a = 1;', 'CREATE TRIGGER t AFTER UPDATE ON h FOR EACH ROW'), [''], 'only allowed in a BEFORE INSERT or BEFORE UPDATE'],
    ['SET NEW in a DELETE trigger', $b('SET NEW.a = 1;', 'CREATE TRIGGER t BEFORE DELETE ON h FOR EACH ROW'), [''], 'only allowed in a BEFORE INSERT or BEFORE UPDATE'],
    ['NEW in a DELETE trigger', $b("IF NEW.a = 1 THEN {$sig} END IF;", 'CREATE TRIGGER t BEFORE DELETE ON h FOR EACH ROW'), [''], 'NEW does not exist in a DELETE trigger'],
    ['OLD in an INSERT trigger', $b("IF OLD.a = 1 THEN {$sig} END IF;", 'CREATE TRIGGER t BEFORE INSERT ON h FOR EACH ROW'), [''], 'OLD does not exist in a INSERT trigger'],
    ['SIGNAL of another SQLSTATE class', $b("SIGNAL SQLSTATE '23000';"), [''], "only SIGNAL SQLSTATE '45000'"],
    ['SIGNAL with a condition name', $b('SIGNAL my_condition;'), [''], "SIGNAL must name SQLSTATE '45000'"],
    ['SIGNAL with MYSQL_ERRNO', $b("SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 1644;"), [''], 'only SET MESSAGE_TEXT'],
    ['SIGNAL with two properties', $b("SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'a', MYSQL_ERRNO = 1;"), [''], 'after the end of the statement'],
    ['SIGNAL message from an expression', $b("SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = CONCAT('a', NEW.a);"), [''], 'only SET MESSAGE_TEXT'],
    ['ANSI_QUOTES: SQLSTATE "45000" is an identifier', $b('SIGNAL SQLSTATE "45000";'), ['ANSI_QUOTES'], "only SIGNAL SQLSTATE '45000'"],
    ['RESIGNAL', $b('RESIGNAL;'), [''], 'RESIGNAL is not allowed'],
    ['GRANT in the body', $b('GRANT ALL ON *.* TO x;'), [''], 'GRANT is not allowed'],
    ['FLUSH in the body', $b('FLUSH PRIVILEGES;'), [''], 'FLUSH is not allowed'],
    ['KILL in the body', $b('KILL 1;'), [''], 'KILL is not allowed'],
    ['CREATE in the body', $b('CREATE TABLE z (a INT);'), [''], 'CREATE is not allowed'],
    ['DROP in the body', $b('DROP TABLE z;'), [''], 'DROP is not allowed'],
    ['ALTER in the body', $b('ALTER TABLE z ADD b INT;'), [''], 'ALTER is not allowed'],
    ['TRUNCATE in the body', $b('TRUNCATE z;'), [''], 'TRUNCATE is not allowed'],
    ['SELECT ... INTO in the body', $b('SELECT 1 INTO @x;'), [''], 'SELECT is not allowed'],
    ['DO in the body', $b('DO SLEEP(1);'), [''], 'DO is not allowed'],
    ['subquery in an expression', $b("IF (SELECT COUNT(*) FROM u) > 0 THEN {$sig} END IF;"), [''], 'SELECT is not allowed in a trigger expression'],
    ['EXISTS subquery in an expression', $b("IF EXISTS (SELECT 1) THEN {$sig} END IF;"), [''], 'EXISTS is not allowed in a trigger expression'],
    ['function outside the list (SLEEP)', $b("IF SLEEP(1) THEN {$sig} END IF;"), [''], 'SLEEP is not allowed in a trigger expression'],
    ['function outside the list (LOAD_FILE)', $b("SET NEW.a = LOAD_FILE('/etc/passwd');"), [''], 'LOAD_FILE is not allowed'],
    ['function outside the list (BENCHMARK)', $b('SET NEW.a = BENCHMARK(1, 1);'), [''], 'BENCHMARK is not allowed'],
    ['stored function call', $b('SET NEW.a = my_func(1);'), [''], 'MY_FUNC is not allowed'],
    ['IF() function (ambiguous with the IF statement)', $b('SET NEW.a = IF(OLD.a, 1, 2);'), [''], 'IF is not allowed in a trigger expression'],
    ['space between a function name and "("', $b('SET NEW.a = TRIM (OLD.a);'), [''], 'TRIM is not allowed'],
    ['comment between a function name and "("', $b('SET NEW.a = TRIM/**/(OLD.a);'), [''], 'TRIM is not allowed'],
    ['user variable in an expression', $b("IF @x = 1 THEN {$sig} END IF;"), [''], 'user and system variables are not allowed'],
    ['system variable in an expression', $b("IF @@sql_mode = '' THEN {$sig} END IF;"), [''], 'user and system variables are not allowed'],
    ['bare column name', $b("IF a = 1 THEN {$sig} END IF;"), [''], 'A is not allowed in a trigger expression'],
    ['quoted bare column name', $b("IF `a` = 1 THEN {$sig} END IF;"), ['', 'ANSI_QUOTES'], 'column references must be NEW.column or OLD.column'],
    ['CURRENT_USER without parentheses', $b('SET NEW.a = CURRENT_USER;'), [''], 'CURRENT_USER is not allowed'],
    ['hexadecimal literal X\'41\'', $b("SET NEW.a = X'41';"), [''], 'X is not allowed'],
    ['0x literal', $b('SET NEW.a = 0x41;'), [''], 'unsupported character'],
    ['character set introducer', $b("SET NEW.a = _utf8mb4'x';"), [''], '_UTF8MB4 is not allowed'],
    ['COLLATE (not in the grammar)', $b("IF NEW.a = 'x' COLLATE utf8mb4_bin THEN {$sig} END IF;"), [''], 'THEN expected'],
    ['non-ASCII character in the body', $b("SET NEW.a = 1 \u{00D7} 2;"), [''], 'unsupported character'],
    ['":=" assignment', $b('SET NEW.a := 1;'), [''], '"=" expected'],
    ['two adjacent operands', $b('SET NEW.a = 1 2;'), [''], 'after the end of the statement'],
    ['unbalanced parenthesis', $b("IF (NEW.a = 1 THEN {$sig} END IF;"), [''], '")" expected'],
    ['empty THEN branch', $b('IF NEW.a = 1 THEN END IF;'), [''], 'END is not allowed'],
    ['THEN missing', $b("IF NEW.a = 1 {$sig} END IF;"), [''], 'THEN expected'],
    ['END IF without IF', $b('END IF;'), [''], 'END IF without IF'],
    ['END before END IF', $b("IF NEW.a = 1 THEN {$sig}"), [''], 'END before END IF'],
    ['ELSE without IF', $b("ELSE {$sig}"), [''], 'ELSE without IF'],
    ['ELSEIF after ELSE', $b("IF NEW.a = 1 THEN {$sig} ELSE {$sig} ELSEIF NEW.a = 2 THEN {$sig} END IF;"), [''], 'ELSEIF after ELSE'],
    ['ELSE right after THEN', $b("IF NEW.a = 1 THEN ELSE {$sig} END IF;"), [''], 'ELSE must follow a complete statement'],
    ['empty statement in the body', $b(";{$sig}"), [''], 'empty statement'],
    ['empty body', 'CREATE TRIGGER t BEFORE UPDATE ON h FOR EACH ROW BEGIN END;', [''], 'empty trigger body'],
    ['unterminated block at the end of the SQL', "CREATE TRIGGER t BEFORE UPDATE ON h FOR EACH ROW BEGIN {$sig}", [''], 'unterminated BEGIN ... END block'],
    ['unterminated IF at the end of the SQL', "CREATE TRIGGER t BEFORE UPDATE ON h FOR EACH ROW BEGIN IF NEW.a = 1 THEN {$sig}\n", [''], 'unterminated BEGIN ... END block'],
    ['string after END', "CREATE TRIGGER t BEFORE UPDATE ON h FOR EACH ROW BEGIN {$sig} END 'x';", [''], 'only END IF and the final END'],
    ['statement after END without ";"', "CREATE TRIGGER t BEFORE UPDATE ON h FOR EACH ROW BEGIN {$sig} END DO 1;", [''], 'only END IF and the final END'],
    ['error reports the line where the trigger starts', "DO 1;\nCREATE TRIGGER t BEFORE UPDATE ON h FOR EACH ROW BEGIN\n INSERT INTO u VALUES (1);\nEND;", [''], 'case line 2: compound statement in CREATE TRIGGER: INSERT is not allowed'],
    ['executable comment in a compound trigger', "CREATE TRIGGER t BEFORE UPDATE ON h FOR EACH ROW BEGIN /*!50000 SET NEW.a = 1 */; END;", [''], 'executable comments and optimizer hints are not allowed'],
    ['optimizer hint in a compound trigger', "CREATE TRIGGER t BEFORE UPDATE ON h FOR EACH ROW BEGIN SET NEW.a = /*+ x */ 1; END;", [''], 'executable comments and optimizer hints are not allowed'],
    ['whole compound trigger inside an executable comment', "/*!50003 CREATE TRIGGER t BEFORE UPDATE ON h FOR EACH ROW BEGIN SET NEW.a = 1; END */;", [''], 'inside an executable comment'],
    ['schema-qualified trigger table', "CREATE TRIGGER t BEFORE UPDATE ON other.h FOR EACH ROW BEGIN {$sig} END;", [''], 'compound statement (BEGIN ... END block) is not supported'],
    ['schema-qualified trigger name', "CREATE TRIGGER other.t BEFORE UPDATE ON h FOR EACH ROW BEGIN {$sig} END;", [''], 'compound statement (BEGIN ... END block) is not supported'],
    ['bare trigger name "begin"', "CREATE TRIGGER begin BEFORE UPDATE ON h FOR EACH ROW BEGIN {$sig} END;", [''], 'compound statement (BEGIN ... END block) is not supported'],
    ['OR REPLACE with IF NOT EXISTS', "CREATE OR REPLACE TRIGGER IF NOT EXISTS t BEFORE UPDATE ON h FOR EACH ROW BEGIN {$sig} END;", [''], 'compound statement (BEGIN ... END block) is not supported'],
    ['statement-level trigger syntax (no FOR EACH ROW)', "CREATE TRIGGER t BEFORE UPDATE ON h BEGIN {$sig} END;", [''], 'compound statement (BEGIN ... END block) is not supported'],
    ['single-statement trigger whose statement is BEGIN', "CREATE TRIGGER t BEFORE UPDATE ON h FOR EACH ROW SET NEW.a = 1, @begin = 1;", [''], 'compound statement (BEGIN ... END block) is not supported'],
    ['CREATE PROCEDURE ... BEGIN still refused', 'CREATE PROCEDURE p() BEGIN SET @a = 1; END;', [''], 'compound statement (BEGIN ... END block) is not supported'],
    ['CREATE FUNCTION ... BEGIN still refused', 'CREATE FUNCTION f() RETURNS INT BEGIN RETURN 1; END;', [''], 'compound statement (BEGIN ... END block) is not supported'],
    ['CREATE EVENT ... BEGIN still refused', 'CREATE EVENT e ON SCHEDULE EVERY 1 DAY DO BEGIN DELETE FROM u; END;', [''], 'compound statement (BEGIN ... END block) is not supported'],
    ['BEGIN NOT ATOMIC still refused', 'BEGIN NOT ATOMIC SET @a = 1; END;', [''], 'compound statement (BEGIN ... END block) is not supported'],
    ['DELIMITER still refused', "DELIMITER //\nCREATE TRIGGER t BEFORE UPDATE ON h FOR EACH ROW BEGIN {$sig} END //\nDELIMITER ;", [''], 'DELIMITER'],
    ['BEGIN; outside a trigger still refused', 'BEGIN;', [''], 'transaction control'],
    ['COMMIT outside a trigger still refused', 'COMMIT;', [''], 'transaction control'],
    ['sql_mode ORACLE still refused', $b($sig), ['ORACLE'], 'ORACLE is not supported'],
];
foreach ($rejected as [$label, $sql, $caseModes, $want]) {
    foreach ($caseModes as $mode) {
        $got = ct_split($sql, $mode);
        ct_check('rejected [' . ($mode === '' ? 'default' : $mode) . ']: ' . $label, is_string($got) && str_contains($got, $want), json_encode($got));
    }
}
$deep = $b('SET NEW.a = ' . str_repeat('(', 200) . '1' . str_repeat(')', 200) . ';');
ct_check('rejected: 200 nested parentheses (bounded recursion)', str_contains((string)json_encode(ct_split($deep)), 'nested too deeply'));
ct_check('single-statement CREATE TRIGGER still accepted unchanged (schema.sql form)',
    ct_split("CREATE TRIGGER t BEFORE DELETE ON h FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='x';") === ["CREATE TRIGGER t BEFORE DELETE ON h FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='x'"]);

// ===================== Part 4: fixture of the proposed history_no_update trigger =====================
$proposal = <<<'SQL'
-- 023_history_ip_retention.sql (proposal fixture, B25_TECHNICAL_PROPOSAL.md §4.1; not the migration file)
CREATE OR REPLACE TRIGGER history_no_update BEFORE UPDATE ON history FOR EACH ROW
BEGIN
  IF NOT (
        NEW.id             <=> OLD.id
    AND NEW.event_id       <=> OLD.event_id
    AND NEW.ts             <=> OLD.ts
    AND NEW.user_login     <=> OLD.user_login
    AND NEW.sh             <=> OLD.sh
    AND NEW.event_type     <=> OLD.event_type
    AND NEW.previous_value <=> OLD.previous_value
    AND NEW.new_value      <=> OLD.new_value
    AND NEW.revision       <=> OLD.revision
    AND NEW.source         <=> OLD.source
    AND OLD.ts < UTC_TIMESTAMP() - INTERVAL 90 DAY
    AND (NEW.ip_address IS NULL OR NEW.ip_address <=> OLD.ip_address)
    AND (NEW.details <=> OLD.details
         OR (OLD.details LIKE '%IP=%'
             AND NEW.details <=> TRIM(REGEXP_REPLACE(OLD.details, '[;,]?[[:space:]]*IP=[0-9A-Fa-f:.]+', ''))))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'history is append-only';
  END IF;
END;
SQL;
foreach (['', 'NO_BACKSLASH_ESCAPES', 'STRICT_TRANS_TABLES,NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES'] as $mode) {
    $got = ct_split($proposal, $mode);
    $want = substr(trim(substr($proposal, (int)strpos($proposal, 'CREATE'))), 0, -1);
    ct_check('proposal fixture [' . ($mode === '' ? 'default' : $mode) . ']: one statement, exact source text', $got === [$want], json_encode($got));
}
// columns of `history` (schema.sql) versus columns protected by the fixture
$schema = (string)file_get_contents($repo . '/sql/schema.sql');
preg_match('/CREATE TABLE IF NOT EXISTS history \((.*?)\n\) ENGINE/s', $schema, $m);
$columns = [];
foreach (preg_split('/,(?![^(]*\))/', $m[1] ?? '') ?: [] as $def) {
    $word = strtolower((string)strtok(trim($def), " \n"));
    if ($word !== '' && !in_array($word, ['index', 'key', 'primary', 'unique', 'constraint', 'fulltext', 'foreign'], true)) {
        $columns[] = $word;
    }
}
sort($columns);
$alters = [];
foreach (glob($repo . '/sql/migrations/*.sql') ?: [] as $f) {
    if (preg_match('/\bALTER\s+TABLE\s+`?history`?\b/i', (string)file_get_contents($f)) === 1) {
        $alters[] = basename($f);
    }
}
ct_check('no migration alters `history` (otherwise the column list below must include it)', $alters === [], implode(', ', $alters));
preg_match_all('/NEW\.(\w+)\s*<=>\s*OLD\.\1\b/', $proposal, $mm);
$compared = array_values(array_unique($mm[1]));
$special = ['details', 'ip_address'];
$protected = array_unique(array_merge($compared, array_values(array_filter($special, static fn (string $c): bool => str_contains($proposal, 'NEW.' . $c)))));
$protected = array_values($protected);
sort($protected);
ct_check('history has the 12 known columns', count($columns) === 12, implode(',', $columns));
ct_check('every column of history is protected by the fixture (compared NEW <=> OLD, or the ip_address/details rule)', $columns === $protected,
    'history: ' . implode(',', $columns) . ' / trigger: ' . implode(',', $protected));

echo 'compound trigger splitter: ' . ($failures === 0 ? 'all checks passed' : $failures . ' failed checks') . "\n";
exit($failures === 0 ? 0 : 1);
