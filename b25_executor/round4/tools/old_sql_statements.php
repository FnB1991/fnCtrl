<?php

declare(strict_types=1);

/*
 * v1.6.1 (Entrega 1C.3b): the ONE SQL statement splitter of fnControl, used by the update/Database-page migration
 * runner (run_pending_migrations) and by the installer (install_sql_statements). It has no dependencies, so the
 * installer can load it without the rest of the application.
 *
 * It is a lexical splitter for MariaDB, not an SQL validator. It follows the session sql_mode it is given:
 * - '...' strings: '' is a quote, \ escapes the next byte unless NO_BACKSLASH_ESCAPES;
 * - "..." strings, or identifiers when ANSI_QUOTES is in effect (also implied by ANSI, DB2, MAXDB, POSTGRESQL);
 * - `...` identifiers: `` is a backtick, no escapes;
 * - comments: "-- " (two dashes followed by a space or control character), "#", "/* ... *\/";
 * - executable comments /*! ... *\/, /*!NNNNN ... *\/, /*M! ... *\/, /*M!NNNNNN ... *\/ and optimizer hints /*+ ... *\/
 *   are SQL, not comments: they are kept verbatim (also at the start of a statement) and may not contain ";".
 * A ";" outside strings, identifiers and comments ends a statement. The text of each statement is the exact source
 * from its first non-comment character to the character before the ";", trimmed: only ordinary comments and spaces
 * BEFORE the statement are dropped. Constructs the runner cannot execute safely are rejected with
 * OldMigrationSyntaxException (see old_sql_reject_reason()).
 */

/** One SQL statement as it will be sent to the server. */
final class OldMigrationStatement
{
    public function __construct(
        public readonly string $sql,
        public readonly int $index,
        public readonly int $line,
        public readonly string $sha256
    ) {
    }
}

/** Unsupported or malformed SQL in a migration or schema file (nothing of that file set is executed). */
final class OldMigrationSyntaxException extends RuntimeException
{
}

/**
 * Lexical flags of a session sql_mode. ORACLE and MSSQL change the lexical rules in ways this splitter does not
 * support (blocks without DELIMITER, [identifiers]) and are refused.
 * @return array{no_backslash_escapes:bool, ansi_quotes:bool}
 */
function old_sql_mode_flags(string $sqlMode): array
{
    $modes = array_filter(array_map(static fn (string $m): string => strtoupper(trim($m)), explode(',', $sqlMode)));
    foreach (['ORACLE', 'MSSQL'] as $unsupported) {
        if (in_array($unsupported, $modes, true)) {
            throw new OldMigrationSyntaxException('sql_mode ' . $unsupported . ' is not supported by the migration runner');
        }
    }
    return [
        'no_backslash_escapes' => in_array('NO_BACKSLASH_ESCAPES', $modes, true),
        'ansi_quotes' => array_intersect(['ANSI_QUOTES', 'ANSI', 'DB2', 'MAXDB', 'POSTGRESQL'], $modes) !== [],
    ];
}

/** Session sql_mode of the connection that will execute the statements (fails closed when it cannot be read). */
function old_sql_session_mode(PDO $pdo): string
{
    $st = $pdo->query('SELECT @@SESSION.sql_mode');
    $mode = $st === false ? false : $st->fetchColumn();
    if (!is_string($mode)) {
        throw new OldMigrationSyntaxException('the session sql_mode could not be read; no SQL was executed');
    }
    return $mode;
}

/**
 * Splits $sql into statements following the lexical rules of $sqlMode.
 * @return list<OldMigrationStatement>
 */
function old_sql_split_statements(string $sql, string $sqlMode = '', string $source = 'SQL'): array
{
    $flags = old_sql_mode_flags($sqlMode);
    if (str_starts_with($sql, "\xEF\xBB\xBF")) {
        $sql = substr($sql, 3);
    }
    if (str_contains($sql, "\0")) {
        throw new OldMigrationSyntaxException($source . ': NUL byte in SQL');
    }
    $n = strlen($sql);
    $out = [];
    $start = null;   // offset of the first non-comment character of the current statement
    $code = '';      // classification view: code with strings/identifiers/comments blanked, executable bodies kept
    $i = 0;
    $lineAt = static fn (int $offset): int => substr_count($sql, "\n", 0, $offset) + 1;
    $finish = static function (int $end) use (&$out, &$start, &$code, $sql, $source, $lineAt): void {
        if ($start !== null) {
            $text = rtrim(substr($sql, $start, $end - $start));
            $line = $lineAt($start);
            $reason = old_sql_reject_reason($code);
            if ($reason !== null) {
                throw new OldMigrationSyntaxException($source . ' line ' . $line . ': ' . $reason);
            }
            $out[] = new OldMigrationStatement($text, count($out) + 1, $line, hash('sha256', $text));
        }
        $start = null;
        $code = '';
    };
    while ($i < $n) {
        $c = $sql[$i];
        $next = $sql[$i + 1] ?? '';
        // Comments and executable comments.
        if ($c === '/' && $next === '*') {
            $close = strpos($sql, '*/', $i + 2);
            if ($close === false) {
                throw new OldMigrationSyntaxException($source . ' line ' . $lineAt($i) . ': unterminated /* comment');
            }
            $third = $sql[$i + 2] ?? '';
            $isExec = $third === '!' || ($third === 'M' && ($sql[$i + 3] ?? '') === '!');
            if ($isExec || $third === '+') {
                $body = substr($sql, $i, $close + 2 - $i);
                if (str_contains($body, ';')) {
                    throw new OldMigrationSyntaxException($source . ' line ' . $lineAt($i) . ': ";" inside an executable comment or optimizer hint');
                }
                $start ??= $i;
                if ($isExec) {
                    $inner = (string)preg_replace('/^\/\*M?!\d*/', '', substr($body, 0, -2));
                    $code .= ' ' . $inner . ' ';
                } else {
                    $code .= ' ';
                }
            } else {
                $code .= ' ';
            }
            $i = $close + 2;
            continue;
        }
        if ($c === '#' || ($c === '-' && $next === '-')) {
            if ($c === '-') {
                if ($i + 2 >= $n) {
                    // "--" at the very end: MariaDB's handling is not documented clearly, so it is refused.
                    throw new OldMigrationSyntaxException($source . ' line ' . $lineAt($i) . ': ambiguous "--" at the end of the SQL');
                }
                $after = ord($sql[$i + 2]);
                if ($after > 0x20 && $after !== 0x7F) {
                    // "--x" is not a comment for MariaDB: two minus operators.
                    $start ??= $i;
                    $code .= '--';
                    $i += 2;
                    continue;
                }
            }
            $eol = strpos($sql, "\n", $i);
            $i = $eol === false ? $n : $eol;
            $code .= ' ';
            continue;
        }
        // Strings and quoted identifiers.
        if ($c === "'" || $c === '"' || $c === '`') {
            $isIdentifier = $c === '`' || ($c === '"' && $flags['ansi_quotes']);
            $backslash = !$isIdentifier && !$flags['no_backslash_escapes'];
            $open = $i;
            $start ??= $i;
            $i++;
            $closed = false;
            while ($i < $n) {
                $d = $sql[$i];
                if ($backslash && $d === '\\') {
                    $i += 2;
                    continue;
                }
                if ($d === $c) {
                    if (($sql[$i + 1] ?? '') === $c) {
                        $i += 2;
                        continue;
                    }
                    $i++;
                    $closed = true;
                    break;
                }
                $i++;
            }
            if (!$closed) {
                throw new OldMigrationSyntaxException($source . ' line ' . $lineAt($open) . ': unterminated ' . ($isIdentifier ? 'quoted identifier' : 'string'));
            }
            $code .= $isIdentifier ? ' `id` ' : " 'str' ";
            continue;
        }
        if ($c === ';') {
            $finish($i);
            $i++;
            continue;
        }
        if (!ctype_space($c)) {
            $start ??= $i;
        }
        $code .= $c;
        $i++;
    }
    $finish($n); // last statement without ";" is accepted (no string or comment can be open here)
    return $out;
}

/**
 * Why a statement cannot be run by the migration runner, or null. $code is the classification view (strings,
 * identifiers and comments blanked, executable comment bodies included), so keywords inside strings, comments or
 * dynamic SQL text never trigger a refusal.
 */
function old_sql_reject_reason(string $code): ?string
{
    $c = strtoupper(trim((string)preg_replace('/\s+/', ' ', $code)));
    $c = ltrim($c, '( ');
    $first = (string)strtok($c, ' ');
    if ($c === '') {
        return null;
    }
    if (str_starts_with($c, '\\')) {
        return 'client command (backslash command) is not SQL';
    }
    if (in_array($first, ['DELIMITER', 'SOURCE', 'USE'], true)) {
        return $first . ' is a client command or changes the database; not supported';
    }
    if ($first === 'BEGIN' && preg_match('/^BEGIN(\s+WORK)?$/', $c) !== 1) {
        return 'compound statement (BEGIN ... END block) is not supported';
    }
    if (preg_match('/^(START\s+TRANSACTION|BEGIN|COMMIT|ROLLBACK|SAVEPOINT|RELEASE\s+SAVEPOINT|XA)\b/', $c) === 1) {
        return 'transaction control is not allowed in a migration (' . $first . ')';
    }
    if (in_array($first, ['DECLARE', 'IF', 'LOOP', 'WHILE', 'REPEAT', 'CASE', 'END', 'LEAVE', 'ITERATE'], true)
        || (preg_match('/^CREATE\b.*\b(PROCEDURE|FUNCTION|EVENT|TRIGGER|PACKAGE)\b/', $c) === 1 && preg_match('/\bBEGIN\b/', $c) === 1)) {
        return 'compound statement (BEGIN ... END block) is not supported';
    }
    if ($first === 'SET' && preg_match('/(?:^SET|,)\s*(?:STATEMENT\s+)?(?:(?:SESSION|LOCAL|GLOBAL)\s+|@@(?:SESSION\.|LOCAL\.|GLOBAL\.)?)?(AUTOCOMMIT|SQL_MODE)\s*:?=/', $c, $m) === 1) {
        return 'changing ' . strtolower($m[1]) . ' is not allowed in a migration';
    }
    if (preg_match('/^LOAD\s+(DATA|XML)\b/', $c) === 1) {
        return 'LOAD DATA / LOAD XML is not allowed in a migration';
    }
    if (preg_match('/\bINTO\s+(OUTFILE|DUMPFILE)\b/', $c) === 1) {
        return 'writing files (INTO OUTFILE / DUMPFILE) is not allowed in a migration';
    }
    if (in_array($first, ['SHOW', 'EXPLAIN', 'DESCRIBE', 'DESC', 'CALL', 'HANDLER', 'VALUES', 'TABLE'], true)
        || preg_match('/^(CHECK|ANALYZE|OPTIMIZE|REPAIR|CHECKSUM)\s+TABLES?\b/', $c) === 1
        || (in_array($first, ['SELECT', 'WITH'], true) && preg_match('/\bINTO\s+@/', $c) !== 1)) {
        return 'statement returns a result set that the runner does not read (' . $first . ')';
    }
    return null;
}
