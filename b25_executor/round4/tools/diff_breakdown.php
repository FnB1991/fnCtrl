<?php
declare(strict_types=1);
// Differential test: Update Engine round 2 splitter (renamed copy) vs the new splitter, on generated and mutated SQL.
// usage: php differential_fuzz.php <old renamed file> <new sql_statements.php> <project root> <iterations> <seed> [raw.jsonl]
// With [raw.jsonl], every case is written as one JSON line: n, mode, sql, old/new outcome (statement count + sha256 of
// the statement list, or the exception message), and its category, so the result can be checked line by line.
require $argv[1];
require $argv[2];
$root = $argv[3];
$iterations = (int)$argv[4];
mt_srand((int)$argv[5]);
$vocab = ['CREATE', 'OR', 'REPLACE', 'TRIGGER', 't', 'BEFORE', 'AFTER', 'UPDATE', 'INSERT', 'DELETE', 'ON', 'h', 'FOR', 'EACH', 'ROW',
    'BEGIN', 'END', 'IF', 'THEN', 'ELSE', 'ELSEIF', 'END IF', 'SIGNAL', 'SQLSTATE', "'45000'", 'SET', 'NEW', 'OLD', '.', 'a', '=', '<=>',
    ';', ';', ';', '(', ')', ',', 'DO', '1', "'x;y'", '"q;"', '`b;`', "/* ; END */", "-- c;\n", "# d\n", '/*!50000 DO 1 */', '/*+ h */',
    "\n", ' ', ' ', 'DEFINER', '=', 'CURRENT_USER', 'GRANT', 'FLUSH', 'KILL', 'COMMIT', 'START', 'TRANSACTION', 'SELECT', 'INTO', '@x',
    'PROCEDURE', 'FUNCTION', 'NOT', 'ATOMIC', 'DELIMITER', 'TRIM(', 'UTC_TIMESTAMP()', 'INTERVAL', '90', 'DAY', 'IS', 'NULL', 'AND',
    'MESSAGE_TEXT', 'ALTER', 'ALTER PROCEDURE', 'ALTER FUNCTION', 'SQL SECURITY', 'VIEW', 'USER', 'ROLE', 'RESET', 'PURGE', 'EVENT', 'GLOBAL', 'mysql.user', 'SERVER', 'PREPARE', 'EXECUTE', 'IMMEDIATE', 'DEALLOCATE', "'GRANT ALL ON *.* TO x'", "'DO 1'", '@q', 'IF(1,', "SET @q = 'DO 1';", 'PREPARE s FROM @q;', "PREPARE s FROM 'DO 1';", 'EXECUTE s;', "'it''s'", "'a\\'b'", 'FOLLOWS', 'PRECEDES', 'EXISTS', 'CASE', 'WHEN', 'x:', "\r\n", '--', '0x41', "_utf8mb4'x'"];
$sources = glob($root . '/sql/migrations/*.sql') ?: [];
$sources[] = $root . '/sql/schema.sql';
$real = array_map(static fn (string $f): string => (string)file_get_contents($f), $sources);
$modes = ['', 'NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES', 'ANSI', 'PIPES_AS_CONCAT'];
$run = static function (callable $split, string $exClass, string $sql, string $mode): array|string {
    try {
        return array_map(static fn (object $s): array => [$s->sql, $s->index, $s->line, $s->sha256], $split($sql, $mode, 'f'));
    } catch (Throwable $e) {
        if (!($e instanceof $exClass)) {
            return 'CRASH ' . get_class($e) . ': ' . $e->getMessage();
        }
        return 'EXC ' . $e->getMessage();
    }
};
$stats = ['both_accept_identical' => 0, 'both_reject_same_message' => 0, 'both_reject_other_message' => 0,
    'new_accepts_compound_trigger' => 0, 'new_rejects_admin' => 0, 'new_rejects_dynamic_sql' => 0, 'VIOLATION' => 0, 'CRASH' => 0];
$raw = isset($argv[6]) ? fopen($argv[6], 'w') : null;
$outcome = static fn (array|string $r): string => is_string($r) ? $r : count($r) . ' statements sha256=' . hash('sha256', (string)json_encode($r));
$examples = [];
for ($n = 0; $n < $iterations; $n++) {
    if ($n % 3 === 0) {
        $sql = '';
        for ($k = mt_rand(1, 40); $k > 0; $k--) {
            $sql .= $vocab[mt_rand(0, count($vocab) - 1)] . (mt_rand(0, 3) > 0 ? ' ' : '');
        }
    } elseif ($n % 3 === 1) {
        $sql = $real[mt_rand(0, count($real) - 1)];
        for ($k = mt_rand(1, 6); $k > 0; $k--) {
            $pos = mt_rand(0, strlen($sql));
            $sql = mt_rand(0, 1) === 0 ? substr($sql, 0, $pos) . $vocab[mt_rand(0, count($vocab) - 1)] . substr($sql, $pos) : substr($sql, 0, $pos) . substr($sql, min(strlen($sql), $pos + mt_rand(1, 5)));
        }
    } else {
        // well-formed-looking compound triggers with random body pieces
        $body = '';
        for ($k = mt_rand(1, 6); $k > 0; $k--) {
            $body .= ['IF NEW.a <=> OLD.a THEN ', "SIGNAL SQLSTATE '45000'; ", 'SET NEW.a = 1; ', 'END IF; ', 'ELSE ', "COMMIT; ", 'INSERT INTO u VALUES (1); ', "SET NEW.b = TRIM(OLD.b); ", "'END;' ", "/* END; */ ", '; '][mt_rand(0, 10)];
        }
        $sql = (mt_rand(0, 1) ? "DO 1;\n" : '') . 'CREATE ' . (mt_rand(0, 1) ? 'OR REPLACE ' : '') . 'TRIGGER t BEFORE UPDATE ON h FOR EACH ROW BEGIN ' . $body . (mt_rand(0, 3) ? 'END;' : '') . (mt_rand(0, 1) ? "\nDO 2;" : '');
    }
    $mode = $modes[mt_rand(0, count($modes) - 1)];
    $old = $run('old_sql_split_statements', OldMigrationSyntaxException::class, $sql, $mode);
    $new = $run('sql_split_statements', MigrationSyntaxException::class, $sql, $mode);
    $cat = null;
    if ((is_string($old) && str_starts_with($old, 'CRASH')) || (is_string($new) && str_starts_with($new, 'CRASH'))) {
        $cat = 'CRASH';
    } elseif (is_array($old) && $old === $new) {
        $cat = 'both_accept_identical';
    } elseif (is_array($old)) {
        $cat = is_string($new) && (str_contains($new, 'administrative command') || str_contains($new, 'indirect execution') || str_contains($new, 'GLOBAL server variable') || str_contains($new, 'mysql system schema')) ? 'new_rejects_admin'
            : (is_string($new) && str_contains($new, 'dynamic SQL') ? 'new_rejects_dynamic_sql' : 'VIOLATION');
    } elseif (is_string($new)) {
        $cat = $old === $new ? 'both_reject_same_message' : 'both_reject_other_message';
        if ($cat === 'both_reject_other_message') { $key = (str_contains($new, 'compound statement in CREATE TRIGGER') ? 'new:compound-trigger' : ((str_contains($new, 'administrative command') || str_contains($new, 'indirect execution') || str_contains($new, 'GLOBAL server variable') || str_contains($new, 'mysql system schema')) ? 'new:admin' : (str_contains($new, 'dynamic SQL') ? 'new:dynamic-sql' : 'new:OTHER ' . preg_replace('/line \\d+/', 'line N', $new) . ' <= old: ' . preg_replace('/line \\d+/', 'line N', $old)))); $GLOBALS['bd'][$key] = ($GLOBALS['bd'][$key] ?? 0) + 1; }
    } else {
        // old rejected, new accepted: allowed only because of a compound trigger statement
        $ok = false;
        foreach ($new as $st) {
            if (preg_match('/^\s*CREATE\b.*\bTRIGGER\b.*\bBEGIN\b/is', $st[0]) === 1) {
                $ok = true;
            }
        }
        $cat = $ok ? 'new_accepts_compound_trigger' : 'VIOLATION';
    }
    $stats[$cat]++;
    if ($raw !== null) {
        fwrite($raw, json_encode(['n' => $n, 'mode' => $mode, 'sql' => $sql, 'old' => $outcome($old), 'new' => $outcome($new), 'category' => $cat], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
    }
    if (in_array($cat, ['VIOLATION', 'CRASH', 'both_reject_other_message', 'new_accepts_compound_trigger', 'new_rejects_admin', 'new_rejects_dynamic_sql'], true) && count($examples[$cat] ?? []) < 3) {
        $examples[$cat][] = ['mode' => $mode, 'sql' => strlen($sql) > 300 ? substr($sql, 0, 300) . '…' : $sql, 'old' => is_string($old) ? $old : count($old) . ' statements', 'new' => is_string($new) ? $new : count($new) . ' statements'];
    }
}
ksort($GLOBALS['bd']); echo json_encode($GLOBALS['bd'] ?? [], JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES), "\n"; echo json_encode(['iterations' => $iterations, 'seed' => (int)$argv[5], 'stats' => $stats, 'examples' => $examples], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
exit($stats['VIOLATION'] + $stats['CRASH'] === 0 ? 0 : 1);
