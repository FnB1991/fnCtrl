<?php

declare(strict_types=1);

require_once __DIR__ . '/_source_match.php';
/*
 * v1.6.1 (Entrega 1C.3b) — shared SQL splitter (app/core/sql_statements.php) and its use by the migration runner.
 *
 * Part 1: equivalence. For the 23 migrations and sql/schema.sql the new splitter returns exactly (byte for byte) the
 *         statements of the two former regex splitters (frozen copies below), in the default sql_mode and with
 *         NO_BACKSLASH_ESCAPES; only ordinary leading comments differ (the runner used to send them to the server).
 * Part 2: adversarial SQL: strings, escapes per sql_mode, ANSI_QUOTES and the modes that imply it, comments, "--"
 *         rules, executable comments and hints, line endings, BOM, and every construct that must be rejected.
 * Part 3: run_pending_migrations() pre-analysis, on a disposable copy (temporary folder, recording fake PDO, no
 *         database): unsupported SQL or an unreadable file in ANY pending migration means no migration statement and
 *         no migration hook runs; the session sql_mode is read from the executing connection and must be readable.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$repo = dirname(__DIR__);
$failures = 0;
function sp_check(string $label, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
    if (!$ok) {
        $failures++;
    }
}

// ---- disposable copy: migration_files() reads <copy>/sql/migrations, so the runner never sees the project's files
$tmp = sys_get_temp_dir() . '/fnctrl-sp-' . bin2hex(random_bytes(6));
mkdir($tmp . '/app/core', 0755, true);
mkdir($tmp . '/sql/migrations', 0755, true);
register_shutdown_function(static function () use ($tmp): void {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($tmp);
});
foreach (['sql_statements.php', 'migrations.php', 'locks.php', 'typed.php'] as $f) {
    copy($repo . '/app/core/' . $f, $tmp . '/app/core/' . $f);
    sp_check("copied {$f} is byte-identical to the project file", hash_file('sha256', $repo . '/app/core/' . $f) === hash_file('sha256', $tmp . '/app/core/' . $f));
}

/** Recording fake PDO: nothing is executed. */
final class SpRecordingPdo extends PDO
{
    /** @var list<string> */
    public array $log = [];
    public mixed $sqlMode = '';
    /** @var list<string> */
    public array $done = [];

    public function __construct()
    {
    }

    public function exec(string $statement): int|false
    {
        $this->log[] = 'exec:' . $statement;
        return 0;
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false
    {
        $this->log[] = 'query:' . $query;
        $value = $query === 'SELECT @@SESSION.sql_mode' ? $this->sqlMode : false;
        if (str_starts_with($query, 'SELECT GET_LOCK(') || str_starts_with($query, 'SELECT RELEASE_LOCK(')) {
            $value = 1;
        } /* v1.6.1: named migration lock is free */
        $rows = str_starts_with($query, 'SELECT version FROM schema_migrations') ? $this->done : [];
        return new class ($value, $rows) extends PDOStatement {
            public function __construct(private mixed $value, private array $rows)
            {
            }

            public function fetchColumn(int $column = 0): mixed
            {
                return $this->value;
            }

            public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
            {
                return $this->rows;
            }
        };
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->log[] = 'prepare:' . $query;
        return new class () extends PDOStatement {
            public function __construct()
            {
            }

            public function execute(?array $params = null): bool
            {
                return true;
            }
        };
    }
}

$GLOBALS['sp_pdo'] = new SpRecordingPdo();
function db(): PDO
{
    return $GLOBALS['sp_pdo'];
}
function t(string $key, array $vars = []): string
{
    return $key;
}
function add_history(?string $sh, string $type, mixed $before = null, mixed $after = null): string
{
    return '';
}
function normalize_address_commas(string $value): string
{
    return $value;
}
require $tmp . '/app/core/migrations.php';

// ===================== Part 1: equivalence with the former splitters =====================
/** @return list<string> frozen copy of the former runner splitter, minus ordinary leading "--" lines and comment-only chunks */
function sp_legacy_runner(string $sql): array
{
    $out = [];
    foreach (array_filter(array_map('trim', preg_split('/;\s*(?:\r?\n|$)/', $sql) ?: [])) as $chunk) {
        $lines = explode("\n", $chunk);
        while ($lines !== [] && preg_match('/^\s*--/', $lines[0]) === 1) {
            array_shift($lines);
        }
        $text = trim(implode("\n", $lines));
        if ($text !== '') {
            $out[] = $text;
        }
    }
    return $out;
}
/** @return list<string> frozen copy of the former install_sql_statements() */
function sp_legacy_installer(string $sql): array
{
    $out = [];
    foreach (preg_split('/;\s*(?:\r?\n|$)/', $sql) ?: [] as $p) {
        $p = trim($p);
        $lines = array_filter(explode("\n", $p), static fn (string $l): bool => !preg_match('/^\s*--/', $l));
        $p = trim(implode("\n", $lines));
        if ($p !== '') {
            $out[] = $p;
        }
    }
    return $out;
}
$sources = glob($repo . '/sql/migrations/*.sql') ?: [];
// 2.2.0: 027_shipment_planned_transport.sql added (planned transport details, 4 statements)
// 2.2.2: 028_assign_responsible_permissions.sql added (two opt-in permissions, 2 statements)
sp_check('33 migration files found', count($sources) === 33, /* 2.11.3: 032 */ (string)count($sources));
$sources[] = $repo . '/sql/schema.sql';
$counts = [];
foreach ($sources as $file) {
    $sql = (string)file_get_contents($file);
    $name = basename($file);
    foreach (['' => 'default', 'STRICT_TRANS_TABLES,NO_BACKSLASH_ESCAPES' => 'NO_BACKSLASH_ESCAPES'] as $mode => $label) {
        $new = array_map(static fn (MigrationStatement $s): string => $s->sql, sql_split_statements($sql, $mode, $name));
        sp_check("{$name} ({$label}): identical to the former runner splitter", $new === sp_legacy_runner($sql));
        sp_check("{$name} ({$label}): identical to the former installer splitter", $new === sp_legacy_installer($sql));
        $counts[$name] = count($new);
    }
}
sp_check('statement counts kept: 013 = 14, 014 = 2, schema.sql = 23, 002 = 7', ($counts['013_roles_user_admin.sql'] ?? 0) === 14 && ($counts['014_user_sessions_maintenance.sql'] ?? 0) === 2 && ($counts['schema.sql'] ?? 0) === 23 && ($counts['002_shipment_refs.sql'] ?? 0) === 7);

// ===================== Part 2: adversarial SQL =====================
/** @return list<string>|string statements, or "EXCEPTION: <message>" */
function sp_split(string $sql, string $mode = ''): array|string
{
    try {
        return array_map(static fn (MigrationStatement $s): string => $s->sql, sql_split_statements($sql, $mode, 'case'));
    } catch (MigrationSyntaxException $e) {
        return 'EXCEPTION: ' . $e->getMessage();
    }
}
$cases = [
    // [label, sql, sql_mode, expected statements | 'EXCEPTION:<substring>']
    ['";" inside a single-quoted string', "INSERT INTO t VALUES ('a;b');\nDO 1;", '', ["INSERT INTO t VALUES ('a;b')", 'DO 1']],
    ['";" inside a double-quoted string', 'INSERT INTO t VALUES ("a;b");', '', ['INSERT INTO t VALUES ("a;b")']],
    ['";" inside a backtick identifier', 'CREATE TABLE `a;b` (x INT);', '', ['CREATE TABLE `a;b` (x INT)']],
    ['backtick doubled', 'CREATE TABLE `a``;b` (x INT); DO 1;', '', ['CREATE TABLE `a``;b` (x INT)', 'DO 1']],
    ['backslash-escaped quote (default mode)', "INSERT INTO t VALUES ('it\\'s; ok'); DO 1;", '', ["INSERT INTO t VALUES ('it\\'s; ok')", 'DO 1']],
    ['doubled quote', "INSERT INTO t VALUES ('it''s; ok'); DO 1;", '', ["INSERT INTO t VALUES ('it''s; ok')", 'DO 1']],
    ['trailing backslash: default mode keeps the string open', "INSERT INTO t VALUES ('a\\'); DO 1;", '', 'EXCEPTION:unterminated string'],
    ['trailing backslash: NO_BACKSLASH_ESCAPES closes the string', "INSERT INTO t VALUES ('a\\'); DO 1;", 'NO_BACKSLASH_ESCAPES', ["INSERT INTO t VALUES ('a\\')", 'DO 1']],
    ['double quotes are strings by default (backslash escapes)', 'DO "a\\"; DO 1;', '', 'EXCEPTION:unterminated string'],
    ['ANSI_QUOTES: double quotes are identifiers (no backslash escape)', 'DO "a\\"; DO 1;', 'ANSI_QUOTES', ['DO "a\\"', 'DO 1']],
    ['ANSI implies ANSI_QUOTES', 'CREATE TABLE "a;b" (x INT); DO "c\\";', 'ANSI', ['CREATE TABLE "a;b" (x INT)', 'DO "c\\"']],
    ['DB2 implies ANSI_QUOTES', 'DO "c\\"; DO 1;', 'DB2', ['DO "c\\"', 'DO 1']],
    ['MAXDB implies ANSI_QUOTES', 'DO "c\\"; DO 1;', 'MAXDB', ['DO "c\\"', 'DO 1']],
    ['POSTGRESQL implies ANSI_QUOTES', 'DO "c\\"; DO 1;', 'POSTGRESQL', ['DO "c\\"', 'DO 1']],
    ['sql_mode ORACLE refused', 'DO 1;', 'ORACLE', 'EXCEPTION:ORACLE is not supported'],
    ['sql_mode MSSQL refused ([identifiers] not supported)', 'DO 1;', 'STRICT_TRANS_TABLES,MSSQL', 'EXCEPTION:MSSQL is not supported'],
    ['"--x" is not a comment', 'DO 1--1; DO 2;', '', ['DO 1--1', 'DO 2']],
    ['"-- " comment hides ";"', "DO 1 -- not here;\n; DO 2;", '', ['DO 1 -- not here;', 'DO 2']],
    ['"--<tab>" is a comment', "DO 1 --\tnot here;\n; DO 2;", '', ["DO 1 --\tnot here;", 'DO 2']],
    ['"--" followed by a newline is a comment', "DO 1 --\n; DO 2;", '', ['DO 1 --', 'DO 2']],
    ['"--" at the very end is refused as ambiguous', "DO 1;\n--", '', 'EXCEPTION:ambiguous "--"'],
    ['"-- " at the very end is a comment', "DO 1;\n-- ", '', ['DO 1']],
    ['"#" comment hides ";"', "DO 1 # x;\n; DO 2", '', ['DO 1 # x;', 'DO 2']],
    ['block comment with ";" at the end of a line', "DO 1 /* a;\n b */; DO 2;", '', ["DO 1 /* a;\n b */", 'DO 2']],
    ['ordinary leading comments are dropped', "-- c\n# d\n/* e */ DO 1;", '', ['DO 1']],
    ['leading executable comment is kept', '/*!40101 SET NAMES utf8mb4 */;', '', ['/*!40101 SET NAMES utf8mb4 */']],
    ['leading MariaDB executable comment is kept', '/*M!100100 DO 1 */;', '', ['/*M!100100 DO 1 */']],
    ['leading optimizer hint is kept', '/*+ NO_INDEX(t) */ DO 1;', '', ['/*+ NO_INDEX(t) */ DO 1']],
    ['ordinary comment before an executable comment is dropped, the executable one kept', "-- c\n/*!40101 SET NAMES utf8mb4 */;", '', ['/*!40101 SET NAMES utf8mb4 */']],
    ['";" inside an executable comment refused', '/*!40101 SET NAMES utf8mb4; DO 1 */;', '', 'EXCEPTION:inside an executable comment'],
    ['two statements on one line', 'DO 1; DO 2;', '', ['DO 1', 'DO 2']],
    ['empty statements ignored', ';;DO 1;;', '', ['DO 1']],
    ['last statement without ";" accepted', "DO 1;\nDO 2", '', ['DO 1', 'DO 2']],
    ['CRLF line endings', "DO 1;\r\nDO 2;\r\n", '', ['DO 1', 'DO 2']],
    ['UTF-8 BOM at the start removed', "\xEF\xBB\xBFDO 1;", '', ['DO 1']],
    ['unterminated string refused with its line', "DO 1;\nDO 'x;", '', 'EXCEPTION:line 2: unterminated string'],
    ['unterminated quoted identifier refused', 'DO `x;', '', 'EXCEPTION:unterminated quoted identifier'],
    ['unterminated comment refused', 'DO 1; /* x', '', 'EXCEPTION:unterminated /* comment'],
    ['NUL byte refused', "DO 1;\0", '', 'EXCEPTION:NUL byte'],
    ['DELIMITER refused', "DELIMITER //\nCREATE PROCEDURE p() BEGIN DO 1; END //\nDELIMITER ;", '', 'EXCEPTION:DELIMITER'],
    ['CREATE PROCEDURE with BEGIN refused', 'CREATE PROCEDURE p() BEGIN DO 1; END;', '', 'EXCEPTION:compound statement'],
    ['CREATE TRIGGER with BEGIN refused', 'CREATE TRIGGER x BEFORE INSERT ON t FOR EACH ROW BEGIN SET NEW.a=1; END;', '', 'EXCEPTION:compound statement'],
    ['BEGIN NOT ATOMIC refused', 'BEGIN NOT ATOMIC DO 1; END;', '', 'EXCEPTION:compound statement'],
    ['single-statement CREATE TRIGGER accepted (schema.sql uses it)', "CREATE TRIGGER t BEFORE DELETE ON h FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='x';", '', ["CREATE TRIGGER t BEFORE DELETE ON h FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='x'"]],
    ['START TRANSACTION refused', 'START TRANSACTION;', '', 'EXCEPTION:transaction control'],
    ['BEGIN refused', 'BEGIN;', '', 'EXCEPTION:transaction control'],
    ['BEGIN WORK refused', 'BEGIN WORK;', '', 'EXCEPTION:transaction control'],
    ['COMMIT refused', 'DO 1; COMMIT;', '', 'EXCEPTION:transaction control'],
    ['ROLLBACK refused', 'ROLLBACK;', '', 'EXCEPTION:transaction control'],
    ['SAVEPOINT refused', 'SAVEPOINT a;', '', 'EXCEPTION:transaction control'],
    ['SET autocommit refused', 'SET autocommit=0;', '', 'EXCEPTION:changing autocommit'],
    ['SET @@session.autocommit refused', 'SET @@session.autocommit = 0;', '', 'EXCEPTION:changing autocommit'],
    ['SET SESSION sql_mode refused', "SET SESSION sql_mode='';", '', 'EXCEPTION:changing sql_mode'],
    ['SET sql_mode refused', "SET sql_mode='ANSI';", '', 'EXCEPTION:changing sql_mode'],
    ['SET GLOBAL sql_mode refused', "SET GLOBAL sql_mode='';", '', 'EXCEPTION:changing sql_mode'],
    ['SET STATEMENT sql_mode ... FOR refused', "SET STATEMENT sql_mode='' FOR DO 1;", '', 'EXCEPTION:changing sql_mode'],
    ['sql_mode in a later assignment refused', "SET @a=1, sql_mode='';", '', 'EXCEPTION:changing sql_mode'],
    ['sql_mode change hidden in an executable comment refused', "/*!40101 SET sql_mode='' */;", '', 'EXCEPTION:changing sql_mode'],
    ['user variable named @sql_mode accepted', "SET @sql_mode='x';", '', ["SET @sql_mode='x'"]],
    ['keywords inside strings do not trigger a refusal (013 pattern)', "SET @s = IF(@t LIKE 'enum(%', 'SET sql_mode=1; COMMIT', 'x');", '', ["SET @s = IF(@t LIKE 'enum(%', 'SET sql_mode=1; COMMIT', 'x')"]],
    ['keywords inside comments do not trigger a refusal', "DO 1 /* BEGIN COMMIT */; DO 2; -- DELIMITER\n", '', ['DO 1 /* BEGIN COMMIT */', 'DO 2']],
    ['SELECT returning rows refused', 'SELECT 1;', '', 'EXCEPTION:result set'],
    ['parenthesised SELECT refused', '(SELECT 1);', '', 'EXCEPTION:result set'],
    ['WITH ... SELECT refused', 'WITH a AS (SELECT 1) SELECT * FROM a;', '', 'EXCEPTION:result set'],
    ['SHOW refused', 'SHOW TABLES;', '', 'EXCEPTION:result set'],
    ['EXPLAIN refused', 'EXPLAIN SELECT 1;', '', 'EXCEPTION:result set'],
    ['DESCRIBE refused', 'DESCRIBE t;', '', 'EXCEPTION:result set'],
    ['CALL refused', 'CALL p();', '', 'EXCEPTION:result set'],
    ['CHECK TABLE refused', 'CHECK TABLE t;', '', 'EXCEPTION:result set'],
    ['SELECT ... INTO @var accepted', 'SELECT COUNT(*) INTO @n FROM t;', '', ['SELECT COUNT(*) INTO @n FROM t']],
    ['INSERT ... SELECT accepted', 'INSERT INTO t SELECT * FROM u;', '', ['INSERT INTO t SELECT * FROM u']],
    ['USE refused', 'USE other;', '', 'EXCEPTION:USE'],
    ['SOURCE refused', 'SOURCE x.sql;', '', 'EXCEPTION:SOURCE'],
    ['LOAD DATA LOCAL refused', "LOAD DATA LOCAL INFILE 'f' INTO TABLE t;", '', 'EXCEPTION:LOAD DATA'],
    ['INTO OUTFILE refused', "SELECT * FROM t INTO OUTFILE '/tmp/x';", '', 'EXCEPTION:INTO OUTFILE'],
    ['backslash client command refused', "DO 1;\n\\G", '', 'EXCEPTION:client command'],
    ['PREPARE/EXECUTE accepted (013)', "PREPARE s FROM @q;\nEXECUTE s;\nDEALLOCATE PREPARE s;", '', ['PREPARE s FROM @q', 'EXECUTE s', 'DEALLOCATE PREPARE s']],
];
foreach ($cases as [$label, $sql, $mode, $expected]) {
    $got = sp_split($sql, $mode);
    if (is_string($expected)) {
        $want = substr($expected, strlen('EXCEPTION:'));
        sp_check('adversarial: ' . $label, is_string($got) && src_has($got, $want), json_encode($got));
    } else {
        sp_check('adversarial: ' . $label, $got === $expected, json_encode($got));
    }
}
$st = sql_split_statements("\n\nDO 1;\n-- c\nDO\n 2;", '', 'case');
sp_check('statement index, line and sha256', count($st) === 2 && $st[0]->index === 1 && $st[0]->line === 3 && $st[1]->index === 2 && $st[1]->line === 5
    && $st[1]->sql === "DO\n 2" && $st[1]->sha256 === hash('sha256', "DO\n 2"));

// ===================== Part 3: runner pre-analysis on the disposable copy =====================
$migrationsDir = $tmp . '/sql/migrations';
$run = static function (array $files, mixed $sqlMode = 'STRICT_TRANS_TABLES') use ($migrationsDir): array {
    foreach (glob($migrationsDir . '/*') ?: [] as $f) {
        is_dir($f) ? rmdir($f) : unlink($f);
    }
    foreach ($files as $name => $content) {
        $content === null ? mkdir($migrationsDir . '/' . $name) : file_put_contents($migrationsDir . '/' . $name, $content);
    }
    $GLOBALS['sp_pdo'] = new SpRecordingPdo();
    $GLOBALS['sp_pdo']->sqlMode = $sqlMode;
    $error = null;
    $result = null;
    try {
        $result = run_pending_migrations();
    } catch (Throwable $e) {
        $error = get_class($e) . ': ' . $e->getMessage();
    }
    return [$result, $error, $GLOBALS['sp_pdo']->log];
};
$onlyInfra = static function (array $log): bool {
    foreach ($log as $entry) {
        if (str_starts_with($entry, 'query:SELECT GET_LOCK(') || str_starts_with($entry, 'query:SELECT RELEASE_LOCK(') || $entry === 'query:SELECT DATABASE()') {
            continue; // v1.6.1: the named migration lock (and DB-01: the schema name it is scoped to) is infrastructure, not a migration statement
        }
        if (str_starts_with($entry, 'exec:') && !src_has($entry, 'CREATE TABLE IF NOT EXISTS schema_migrations')) {
            return false; // a migration statement
        }
        if (str_starts_with($entry, 'prepare:') || (str_starts_with($entry, 'query:') && !in_array(substr($entry, 6), ['SELECT @@SESSION.sql_mode', 'SELECT version FROM schema_migrations'], true))) {
            return false; // a hook (005 reads shipments) or a schema_migrations record
        }
    }
    return true;
};
$valid005 = "ALTER TABLE x ADD COLUMN IF NOT EXISTS y INT;\nDO 1;";
[$res, $err, $log] = $run(['005_pallets.sql' => $valid005, '006_bad.sql' => "DO 1;\nDELIMITER //\n"]);
sp_check('pre-analysis: unsupported SQL in the 2nd pending file stops the run', $err !== null && src_has($err, 'MigrationSyntaxException') && src_has($err, '006_bad.sql line 2'), (string)$err);
sp_check('pre-analysis: no statement of the VALID 1st migration was executed and its hook (005) did not run', $onlyInfra($log), json_encode($log));
[$res, $err, $log] = $run(['005_pallets.sql' => $valid005, '006_dir.sql' => null]);
sp_check('pre-analysis: an unreadable pending file stops the run before any migration SQL', $err !== null && src_has($err, '006_dir.sql: the migration file could not be read') && $onlyInfra($log), (string)$err);
[$res, $err, $log] = $run(['005_pallets.sql' => $valid005], false);
sp_check('sql_mode that cannot be read: nothing executed at all', $err !== null && src_has($err, 'sql_mode could not be read') && array_filter($log, static fn (string $l): bool => str_starts_with($l, 'exec:')) === [], (string)$err);
[$res, $err, $log] = $run(['007_a.sql' => "DO \"x\\\";\nDO 1;"], 'ANSI_QUOTES');
sp_check('the sql_mode of the executing connection is used (ANSI_QUOTES: 2 statements)', $err === null && $res === ['007_a.sql'] && in_array('exec:DO "x\\"', $log, true), json_encode([$err, $log]));
sp_check('the sql_mode is read before anything else', ($log[0] ?? '') === 'query:SELECT @@SESSION.sql_mode');
[$res, $err, $log] = $run(['007_a.sql' => "-- c\nDO 1;\nDO 2;", '008_b.sql' => 'DO 3']);
$execs = array_values(array_filter($log, static fn (string $l): bool => str_starts_with($l, 'exec:') && !str_contains($l, 'schema_migrations')));
sp_check('valid migrations run in order, statements without leading comments, each recorded', $err === null && $res === ['007_a.sql', '008_b.sql'] && $execs === ['exec:DO 1', 'exec:DO 2', 'exec:DO 3']
    && count(array_filter($log, static fn (string $l): bool => str_starts_with($l, 'prepare:INSERT INTO schema_migrations'))) === 2, json_encode([$err, $log]));

echo 'sql splitter: ' . ($failures === 0 ? 'all checks passed' : $failures . ' failed checks') . "\n";
exit($failures === 0 ? 0 : 1);
