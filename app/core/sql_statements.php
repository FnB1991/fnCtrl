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
 * MigrationSyntaxException (see sql_reject_reason()).
 *
 * v1.7.0 (B25 executor task): ONE compound statement is recognised, a row trigger with a BEGIN ... END body:
 *   CREATE [OR REPLACE] TRIGGER [IF NOT EXISTS] name {BEFORE|AFTER} {INSERT|UPDATE|DELETE} ON table FOR EACH ROW
 *   [{FOLLOWS|PRECEDES} other] BEGIN ... END
 * Inside that body a ";" does not end the statement, and the body must follow a closed grammar
 * (sql_compound_trigger_scan(), SqlTriggerBodyParser): IF/ELSEIF/ELSE/END IF, SIGNAL SQLSTATE '45000'
 * [SET MESSAGE_TEXT = '...'] and SET NEW.col = expr, with expressions limited to NEW./OLD. columns, literals,
 * operators and a fixed list of side-effect-free functions. Anything else, a DEFINER clause or an executable comment in
 * such a statement is rejected. Every other statement is split and classified exactly as before; procedures,
 * functions, events, BEGIN NOT ATOMIC, DELIMITER and transaction control stay rejected.
 *
 * v1.7.0 (B25 executor, review fix): dynamic SQL is validated by what it will execute (sql_dynamic_sql_reason()).
 * EXECUTE IMMEDIATE is rejected. PREPARE name FROM accepts only a string literal, or a user variable assigned by the
 * statement right before it with SET @var = 'literal' or SET @var = IF(condition, 'literal', 'literal') (the 013
 * pattern); every literal that can become the prepared text must itself be exactly one statement accepted by this
 * splitter (so administrative commands, transaction control, nested dynamic SQL etc. stay rejected). EXECUTE name
 * needs a PREPARE of that name earlier in the same file.
 */

/** One SQL statement as it will be sent to the server. */
final class MigrationStatement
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
final class MigrationSyntaxException extends RuntimeException
{
}

/**
 * Lexical flags of a session sql_mode. ORACLE and MSSQL change the lexical rules in ways this splitter does not
 * support (blocks without DELIMITER, [identifiers]) and are refused.
 * @return array{no_backslash_escapes:bool, ansi_quotes:bool}
 */
function sql_mode_flags(string $sqlMode): array
{
    $modes = array_filter(array_map(static fn (string $m): string => strtoupper(trim($m)), explode(',', $sqlMode)));
    foreach (['ORACLE', 'MSSQL'] as $unsupported) {
        if (in_array($unsupported, $modes, true)) {
            throw new MigrationSyntaxException('sql_mode ' . $unsupported . ' is not supported by the migration runner');
        }
    }
    return [
        'no_backslash_escapes' => in_array('NO_BACKSLASH_ESCAPES', $modes, true),
        'ansi_quotes' => array_intersect(['ANSI_QUOTES', 'ANSI', 'DB2', 'MAXDB', 'POSTGRESQL'], $modes) !== [],
    ];
}

/** Session sql_mode of the connection that will execute the statements (fails closed when it cannot be read). */
function sql_session_mode(PDO $pdo): string
{
    $st = $pdo->query('SELECT @@SESSION.sql_mode');
    $mode = $st === false ? false : $st->fetchColumn();
    if (!is_string($mode)) {
        throw new MigrationSyntaxException('the session sql_mode could not be read; no SQL was executed');
    }
    return $mode;
}

/**
 * Splits $sql into statements following the lexical rules of $sqlMode.
 * @return list<MigrationStatement>
 */
function sql_split_statements(string $sql, string $sqlMode = '', string $source = 'SQL'): array
{
    $flags = sql_mode_flags($sqlMode);
    if (str_starts_with($sql, "\xEF\xBB\xBF")) {
        $sql = substr($sql, 3);
    }
    if (str_contains($sql, "\0")) {
        throw new MigrationSyntaxException($source . ': NUL byte in SQL');
    }
    $n = strlen($sql);
    $out = [];
    $start = null;   // offset of the first non-comment character of the current statement
    $code = '';      // classification view: code with strings/identifiers/comments blanked, executable bodies kept
    $literals = [];  // raw source text of each string literal of the current statement, in order
    $identifiers = []; // raw source text of each quoted identifier of the current statement, in order
    $hasExecutable = false; // the current statement contains an executable comment or optimizer hint
    $dynamic = ['vetted' => null, 'prepared' => []]; // dynamic SQL state of this file (sql_dynamic_sql_reason())
    $i = 0;
    $lineAt = static fn (int $offset): int => substr_count($sql, "\n", 0, $offset) + 1;
    $finish = static function (int $end) use (&$out, &$start, &$code, &$literals, &$identifiers, &$hasExecutable, &$dynamic, $sql, $sqlMode, $source, $lineAt): void {
        if ($start !== null) {
            $text = rtrim(substr($sql, $start, $end - $start));
            $line = $lineAt($start);
            $block = sql_compound_trigger_scan($code, $literals, $hasExecutable, true);
            if ($block === null) {
                $reason = sql_reject_reason($code) ?? sql_system_schema_reason($code, $identifiers)
                    ?? sql_dynamic_sql_reason($code, $literals, $hasExecutable, $sqlMode, $dynamic);
            } elseif ($block['error'] !== null) {
                $reason = $block['error'];
            } else {
                $reason = $block['closed'] ? null : 'compound statement in CREATE TRIGGER: unterminated BEGIN ... END block';
            }
            if ($block !== null) {
                $dynamic['vetted'] = null;
            }
            if ($reason !== null) {
                throw new MigrationSyntaxException($source . ' line ' . $line . ': ' . $reason);
            }
            $out[] = new MigrationStatement($text, count($out) + 1, $line, hash('sha256', $text));
        }
        $start = null;
        $code = '';
        $literals = [];
        $identifiers = [];
        $hasExecutable = false;
    };
    while ($i < $n) {
        $c = $sql[$i];
        $next = $sql[$i + 1] ?? '';
        // Comments and executable comments.
        if ($c === '/' && $next === '*') {
            $close = strpos($sql, '*/', $i + 2);
            if ($close === false) {
                throw new MigrationSyntaxException($source . ' line ' . $lineAt($i) . ': unterminated /* comment');
            }
            $third = $sql[$i + 2] ?? '';
            $isExec = $third === '!' || ($third === 'M' && ($sql[$i + 3] ?? '') === '!');
            if ($isExec || $third === '+') {
                $body = substr($sql, $i, $close + 2 - $i);
                if (str_contains($body, ';')) {
                    throw new MigrationSyntaxException($source . ' line ' . $lineAt($i) . ': ";" inside an executable comment or optimizer hint');
                }
                $start ??= $i;
                $hasExecutable = true;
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
                    throw new MigrationSyntaxException($source . ' line ' . $lineAt($i) . ': ambiguous "--" at the end of the SQL');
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
                throw new MigrationSyntaxException($source . ' line ' . $lineAt($open) . ': unterminated ' . ($isIdentifier ? 'quoted identifier' : 'string'));
            }
            if ($isIdentifier) {
                $identifiers[] = substr($sql, $open, $i - $open);
            } else {
                $literals[] = substr($sql, $open, $i - $open);
            }
            $code .= $isIdentifier ? ' `id` ' : " 'str' ";
            continue;
        }
        if ($c === ';') {
            if ($start !== null) {
                // Inside the BEGIN ... END body of a recognised compound trigger a ";" does not end the statement.
                $block = sql_compound_trigger_scan($code, $literals, $hasExecutable, false);
                if ($block !== null && $block['error'] !== null) {
                    throw new MigrationSyntaxException($source . ' line ' . $lineAt($start) . ': ' . $block['error']);
                }
                if ($block !== null && !$block['closed']) {
                    $code .= ';';
                    $i++;
                    continue;
                }
            }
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
function sql_reject_reason(string $code): ?string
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
    // v1.7.0 hardening: server administration has no place in a schema migration.
    if (preg_match('/^(GRANT|REVOKE|FLUSH|KILL|SHUTDOWN|INSTALL)\b/', $c, $m) === 1
        || preg_match('/^SET\s+STATEMENT\b.*\bFOR\s+(GRANT|REVOKE|FLUSH|KILL|SHUTDOWN|INSTALL)\b/', $c, $m) === 1) {
        return 'administrative command (' . $m[1] . ') is not allowed in a migration';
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
    // v1.7.0 hardening, groups A, B and C (Felipe, 2026-11-22): user, privilege, server and replication administration,
    // and indirect execution, checked on the statement and on the statement after SET STATEMENT ... FOR.
    $targets = [$c];
    if (preg_match('/^SET\s+STATEMENT\b.*?\bFOR\s+(.*)$/', $c, $m) === 1) {
        $targets[] = $m[1];
    }
    foreach ($targets as $t) {
        $reason = sql_admin_extended_reason($t);
        if ($reason !== null) {
            return $reason;
        }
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

/**
 * v1.7.0 (B25): recognises the compound row trigger in the classification view $code of the statement read so far.
 * Returns null when the statement is not "CREATE [OR REPLACE] TRIGGER ... FOR EACH ROW [FOLLOWS|PRECEDES x] BEGIN":
 * it is then classified by sql_reject_reason() exactly as before (which rejects any other CREATE ... TRIGGER with
 * BEGIN). Otherwise returns closed=true when the body ended with its END, and error when the text read so far breaks
 * the closed grammar. $literals holds the source text of each string literal of the statement, in order.
 * $atEnd is true when no more text follows (end of the SQL, or the statement is being finished).
 * @param list<string> $literals
 * @return array{closed:bool, error:?string}|null
 */
function sql_compound_trigger_scan(string $code, array $literals, bool $hasExecutable, bool $atEnd): ?array
{
    if (preg_match('/^\s*CREATE\b/i', $code) !== 1 || preg_match('/\bTRIGGER\b/i', $code) !== 1 || preg_match('/\bBEGIN\b/i', $code) !== 1) {
        return null;
    }
    [$tokens, $bad] = sql_code_tokens($code);
    $word = static fn (int $k): string => ($tokens[$k][0] ?? '') === 'w' ? $tokens[$k][1] : '';
    if ($word(0) !== 'CREATE') {
        return null;
    }
    $p = 1;
    $orReplace = false;
    if ($word($p) === 'OR' && $word($p + 1) === 'REPLACE') {
        $orReplace = true;
        $p += 2;
    }
    $prefix = 'compound statement in CREATE TRIGGER: ';
    if ($word($p) === 'DEFINER') {
        for ($k = $p + 1; $k < count($tokens) && $k <= $p + 8; $k++) {
            if ($word($k) === 'TRIGGER') {
                return ['closed' => false, 'error' => $prefix . 'DEFINER is not allowed (the trigger must belong to the account that runs the migration)'];
            }
        }
        return null;
    }
    if ($word($p) !== 'TRIGGER') {
        return null;
    }
    $p++;
    if ($word($p) === 'IF' && $word($p + 1) === 'NOT' && $word($p + 2) === 'EXISTS') {
        if ($orReplace) {
            return null;
        }
        $p += 3;
    }
    $reserved = ['BEGIN', 'END', 'IF', 'ELSE', 'ELSEIF', 'THEN', 'FOR', 'EACH', 'ROW', 'ON', 'BEFORE', 'AFTER',
        'FOLLOWS', 'PRECEDES', 'TRIGGER', 'DEFINER', 'NOT', 'EXISTS', 'INSERT', 'UPDATE', 'DELETE', 'NEW', 'OLD'];
    // unqualified name: a quoted identifier, or a bare word that is not a keyword of this grammar
    $name = static function (int $k) use ($tokens, $reserved): bool {
        $t = $tokens[$k] ?? null;
        if ($t === null || ($t[0] !== 'i' && ($t[0] !== 'w' || in_array($t[1], $reserved, true)))) {
            return false;
        }
        return ($tokens[$k + 1][1] ?? '') !== '.';
    };
    if (!$name($p)) {
        return null;
    }
    $p++;
    $timing = $word($p);
    $event = $word($p + 1);
    if (!in_array($timing, ['BEFORE', 'AFTER'], true) || !in_array($event, ['INSERT', 'UPDATE', 'DELETE'], true) || $word($p + 2) !== 'ON' || !$name($p + 3)) {
        return null;
    }
    $p += 4;
    if ($word($p) !== 'FOR' || $word($p + 1) !== 'EACH' || $word($p + 2) !== 'ROW') {
        return null;
    }
    $p += 3;
    if (in_array($word($p), ['FOLLOWS', 'PRECEDES'], true)) {
        if (!$name($p + 1)) {
            return null;
        }
        $p += 2;
    }
    if ($word($p) !== 'BEGIN') {
        return null; // single-statement trigger: unchanged path
    }
    if ($bad !== null && $bad < $tokens[$p][2]) {
        return null; // the header itself was not fully understood
    }
    $p++;
    // From here on this IS a compound trigger: everything must fit the closed grammar.
    if ($hasExecutable) {
        return ['closed' => false, 'error' => $prefix . 'executable comments and optimizer hints are not allowed'];
    }
    if ($bad !== null) {
        return ['closed' => false, 'error' => $prefix . 'unsupported character in the trigger body'];
    }
    $strCount = count(array_filter($tokens, static fn (array $t): bool => $t[0] === 's'));
    if ($strCount !== count($literals)) {
        return ['closed' => false, 'error' => $prefix . 'string literals could not be matched'];
    }
    $parser = new SqlTriggerBodyParser(array_slice($tokens, $p), $literals, $timing, $event);
    return $parser->scan($atEnd);
}

/**
 * Tokens of a classification view: ['s', "'str'", offset, literal#] string placeholder, ['i', '`id`', offset, -1]
 * quoted identifier placeholder, ['w', WORD, offset, spaceBefore] bare word (upper case), ['n', number, ...],
 * ['o', operator, offset, spaceBefore]. Returns the tokens read and the offset of the first character that is not
 * understood (null when the whole view was tokenised).
 * @return array{0: list<array{0:string, 1:string, 2:int, 3:int}>, 1: ?int}
 */
function sql_code_tokens(string $code): array
{
    $tokens = [];
    $n = strlen($code);
    $i = 0;
    $lit = 0;
    while ($i < $n) {
        $space = 0;
        while ($i < $n && ctype_space($code[$i])) {
            $i++;
            $space = 1;
        }
        if ($i >= $n) {
            break;
        }
        if (preg_match('/\G(?:\'str\'|`id`)/', $code, $m, 0, $i) === 1) {
            $tokens[] = $m[0][0] === "'" ? ['s', $m[0], $i, $lit++] : ['i', $m[0], $i, -1];
        } elseif (preg_match('/\G[A-Za-z_][A-Za-z0-9_$]*/', $code, $m, 0, $i) === 1) {
            $tokens[] = ['w', strtoupper($m[0]), $i, $space];
        } elseif (preg_match('/\G(?:\d+(?:\.\d+)?(?:[eE][+-]?\d+)?|\.\d+)(?![A-Za-z0-9_$.])/', $code, $m, 0, $i) === 1) {
            $tokens[] = ['n', $m[0], $i, $space];
        } elseif (preg_match('/\G(?:<=>|<=|>=|<>|!=|:=|\|\||&&|<<|>>|[=<>+\-*\/%(),.!~&|^;@?])/', $code, $m, 0, $i) === 1) {
            $tokens[] = ['o', $m[0], $i, $space];
        } else {
            return [$tokens, $i];
        }
        $i += strlen($m[0]);
    }
    return [$tokens, null];
}

/**
 * v1.7.0 (B25): closed grammar of the BEGIN ... END body of a compound row trigger (tokens after BEGIN).
 *   body      := piece (";" piece)*         a piece is the text between two ";" of the body
 *   piece     := "END" | "END IF" | opener* simple
 *   opener    := "IF" expr "THEN" | "ELSEIF" expr "THEN" | "ELSE"      (ELSEIF/ELSE only first in a piece)
 *   simple    := "SIGNAL SQLSTATE" ["VALUE"] '45000' ["SET MESSAGE_TEXT =" string]
 *              | "SET NEW." column "=" expr ("," "NEW." column "=" expr)*   (BEFORE INSERT/UPDATE only)
 *   expr      := unary (binop unary)*
 *   unary     := ("NOT" | "!" | "-" | "+" | "~")* primary postfix*
 *   primary   := string | number | NULL | TRUE | FALSE | (NEW|OLD) "." column | "(" expr ")"
 *              | function "(" [expr ("," expr)*] ")" | "INTERVAL" unary unit
 *   postfix   := IS [NOT] (NULL|TRUE|FALSE|UNKNOWN) | [NOT] LIKE unary [ESCAPE unary] | [NOT] (REGEXP|RLIKE) unary
 *              | [NOT] IN "(" expr ("," expr)* ")" | [NOT] BETWEEN unary AND unary
 * Anything else is rejected with its reason: other statements (INSERT, UPDATE, DELETE, CALL, PREPARE, DECLARE, CASE,
 * loops, labels, nested BEGIN, transaction control, SET @var / sql_mode / autocommit), other SQLSTATE classes, user
 * or system variables, subqueries, functions outside the list, bare identifiers, and unbalanced blocks.
 */
final class SqlTriggerBodyParser
{
    private const FUNCTIONS = ['UTC_TIMESTAMP', 'UTC_DATE', 'UTC_TIME', 'TRIM', 'LTRIM', 'RTRIM', 'REGEXP_REPLACE',
        'REGEXP_INSTR', 'REGEXP_SUBSTR', 'COALESCE', 'IFNULL', 'NULLIF', 'ISNULL', 'CONCAT', 'CONCAT_WS', 'LENGTH',
        'CHAR_LENGTH', 'LOWER', 'UPPER', 'SUBSTRING', 'SUBSTR', 'LEFT', 'RIGHT', 'REPLACE', 'LOCATE', 'INSTR',
        'DATE_ADD', 'DATE_SUB', 'GREATEST', 'LEAST', 'ABS'];
    private const BINARY_WORDS = ['AND', 'OR', 'XOR', 'DIV', 'MOD'];
    private const BINARY_OPS = ['=', '<=>', '<>', '!=', '<', '>', '<=', '>=', '+', '-', '*', '/', '%', '&&', '||', '&', '|', '^', '<<', '>>'];
    private const UNITS = ['MICROSECOND', 'SECOND', 'MINUTE', 'HOUR', 'DAY', 'WEEK', 'MONTH', 'QUARTER', 'YEAR'];
    private const PREFIX = 'compound statement in CREATE TRIGGER: ';
    private const MAX_DEPTH = 64;

    /** @var list<array{0:string, 1:string, 2:int, 3:int}> tokens of the piece being parsed */
    private array $piece = [];
    private int $p = 0;
    private int $depth = 0;

    /**
     * @param list<array{0:string, 1:string, 2:int, 3:int}> $tokens tokens after BEGIN
     * @param list<string> $literals
     */
    public function __construct(
        private readonly array $tokens,
        private readonly array $literals,
        private readonly string $timing,
        private readonly string $event
    ) {
    }

    /** @return array{closed:bool, error:?string} */
    public function scan(bool $atEnd): array
    {
        $pieces = [[]];
        foreach ($this->tokens as $t) {
            if ($t[0] === 'o' && $t[1] === ';') {
                $pieces[] = [];
            } else {
                $pieces[count($pieces) - 1][] = $t;
            }
        }
        if ($atEnd && $pieces[count($pieces) - 1] === []) {
            array_pop($pieces); // the text after the last ";" of the body is still empty
        }
        /** @var list<bool> $ifs one entry per open IF: true once its ELSE was seen */
        $ifs = [];
        $closed = false;
        foreach ($pieces as $j => $piece) {
            if ($closed) {
                return $this->fail('text after the END of the trigger body');
            }
            if ($piece === []) {
                return $this->fail('empty statement in the trigger body');
            }
            $this->piece = $piece;
            $this->p = 0;
            $first = $this->word(0);
            if ($first === 'END') {
                if (count($piece) === 1) {
                    if ($j === 0) {
                        return $this->fail('empty trigger body');
                    }
                    if ($ifs !== []) {
                        return $this->fail('END before END IF');
                    }
                    $closed = true;
                    continue;
                }
                if (count($piece) === 2 && $this->word(1) === 'IF') {
                    if ($ifs === []) {
                        return $this->fail('END IF without IF');
                    }
                    array_pop($ifs);
                    continue;
                }
                return $this->fail('only END IF and the final END may start with END');
            }
            while (true) {
                $w = $this->word($this->p);
                if ($w === 'ELSE' || $w === 'ELSEIF') {
                    if ($this->p !== 0) {
                        return $this->fail($w . ' must follow a complete statement');
                    }
                    if ($ifs === []) {
                        return $this->fail($w . ' without IF');
                    }
                    if ($ifs[count($ifs) - 1]) {
                        return $this->fail($w . ' after ELSE');
                    }
                    $this->p++;
                    if ($w === 'ELSE') {
                        $ifs[count($ifs) - 1] = true;
                        continue;
                    }
                    $error = $this->condition();
                    if ($error !== null) {
                        return $this->fail($error);
                    }
                    continue;
                }
                if ($w === 'IF') {
                    $this->p++;
                    $error = $this->condition();
                    if ($error !== null) {
                        return $this->fail($error);
                    }
                    $ifs[] = false;
                    continue;
                }
                break;
            }
            $error = $this->simple();
            if ($error !== null) {
                return $this->fail($error);
            }
        }
        if (!$closed && $atEnd) {
            return $this->fail('unterminated BEGIN ... END block');
        }
        return ['closed' => $closed, 'error' => null];
    }

    /** @return array{closed:bool, error:string} */
    private function fail(string $reason): array
    {
        return ['closed' => false, 'error' => self::PREFIX . $reason];
    }

    private function word(int $k): string
    {
        $t = $this->piece[$k] ?? null;
        return $t !== null && $t[0] === 'w' ? $t[1] : '';
    }

    private function op(int $k): string
    {
        $t = $this->piece[$k] ?? null;
        return $t !== null && $t[0] === 'o' ? $t[1] : '';
    }

    private function describe(int $k): string
    {
        $t = $this->piece[$k] ?? null;
        return $t === null ? 'end of statement' : $t[1];
    }

    /** "expr THEN" after IF / ELSEIF. */
    private function condition(): ?string
    {
        $error = $this->expr();
        if ($error !== null) {
            return $error;
        }
        if ($this->word($this->p) !== 'THEN') {
            return 'THEN expected, found ' . $this->describe($this->p);
        }
        $this->p++;
        if ($this->p >= count($this->piece)) {
            return 'a statement must follow THEN';
        }
        return null;
    }

    /** SIGNAL or SET NEW.col = expr, which must end the piece. */
    private function simple(): ?string
    {
        $w = $this->word($this->p);
        if ($w === 'SIGNAL') {
            $this->p++;
            if ($this->word($this->p) !== 'SQLSTATE') {
                return 'SIGNAL must name SQLSTATE \'45000\'';
            }
            $this->p++;
            if ($this->word($this->p) === 'VALUE') {
                $this->p++;
            }
            $t = $this->piece[$this->p] ?? null;
            if ($t === null || $t[0] !== 's' || !in_array($this->literals[$t[3]] ?? '', ["'45000'", '"45000"'], true)) {
                return 'only SIGNAL SQLSTATE \'45000\' is allowed';
            }
            $this->p++;
            if ($this->word($this->p) === 'SET') {
                if ($this->word($this->p + 1) !== 'MESSAGE_TEXT' || $this->op($this->p + 2) !== '=' || ($this->piece[$this->p + 3][0] ?? '') !== 's') {
                    return 'SIGNAL accepts only SET MESSAGE_TEXT = \'text\'';
                }
                $this->p += 4;
            }
        } elseif ($w === 'SET') {
            if ($this->timing !== 'BEFORE' || $this->event === 'DELETE') {
                return 'SET NEW.column is only allowed in a BEFORE INSERT or BEFORE UPDATE trigger';
            }
            $this->p++;
            do {
                if ($this->word($this->p) !== 'NEW' || $this->op($this->p + 1) !== '.' || !in_array($this->piece[$this->p + 2][0] ?? '', ['w', 'i'], true)) {
                    return 'only SET NEW.column = expression is allowed (not ' . $this->describe($this->p) . ')';
                }
                $this->p += 3;
                if ($this->op($this->p) !== '=') {
                    return '"=" expected after SET NEW.column';
                }
                $this->p++;
                $error = $this->expr();
                if ($error !== null) {
                    return $error;
                }
                $more = $this->op($this->p) === ',';
                if ($more) {
                    $this->p++;
                }
            } while ($more);
        } elseif ($w === '') {
            return 'unexpected ' . $this->describe($this->p) . ' at the start of a statement';
        } else {
            return $w . ' is not allowed in a trigger body (only IF, ELSEIF, ELSE, END IF, SIGNAL SQLSTATE \'45000\' and SET NEW.column)';
        }
        if ($this->p !== count($this->piece)) {
            return 'unexpected ' . $this->describe($this->p) . ' after the end of the statement';
        }
        return null;
    }

    private function expr(): ?string
    {
        if (++$this->depth > self::MAX_DEPTH) {
            return 'expression nested too deeply';
        }
        $error = $this->unary();
        while ($error === null && (in_array($this->word($this->p), self::BINARY_WORDS, true) || in_array($this->op($this->p), self::BINARY_OPS, true))) {
            $this->p++;
            $error = $this->unary();
        }
        $this->depth--;
        return $error;
    }

    private function unary(): ?string
    {
        if (++$this->depth > self::MAX_DEPTH) {
            return 'expression nested too deeply';
        }
        while ($this->word($this->p) === 'NOT' || in_array($this->op($this->p), ['!', '-', '+', '~'], true)) {
            $this->p++;
        }
        $error = $this->primary();
        while ($error === null) {
            $w = $this->word($this->p);
            if ($w === 'IS') {
                $this->p++;
                if ($this->word($this->p) === 'NOT') {
                    $this->p++;
                }
                if (!in_array($this->word($this->p), ['NULL', 'TRUE', 'FALSE', 'UNKNOWN'], true)) {
                    return 'IS [NOT] NULL/TRUE/FALSE/UNKNOWN expected';
                }
                $this->p++;
                continue;
            }
            $negated = $w === 'NOT' && in_array($this->word($this->p + 1), ['LIKE', 'REGEXP', 'RLIKE', 'IN', 'BETWEEN'], true);
            $k = $negated ? $this->p + 1 : $this->p;
            $w = $this->word($k);
            if ($w === 'LIKE' || $w === 'REGEXP' || $w === 'RLIKE') {
                $this->p = $k + 1;
                $error = $this->unary();
                if ($error === null && $w === 'LIKE' && $this->word($this->p) === 'ESCAPE') {
                    $this->p++;
                    $error = $this->unary();
                }
                continue;
            }
            if ($w === 'BETWEEN') {
                $this->p = $k + 1;
                $error = $this->unary();
                if ($error === null) {
                    if ($this->word($this->p) !== 'AND') {
                        return 'AND expected in BETWEEN';
                    }
                    $this->p++;
                    $error = $this->unary();
                }
                continue;
            }
            if ($w === 'IN') {
                $this->p = $k + 1;
                if ($this->op($this->p) !== '(') {
                    return '"(" expected after IN';
                }
                $this->p++;
                $error = $this->exprList();
                continue;
            }
            break;
        }
        $this->depth--;
        return $error;
    }

    /** expr ("," expr)* ")" — the "(" was consumed. */
    private function exprList(): ?string
    {
        while (true) {
            $error = $this->expr();
            if ($error !== null) {
                return $error;
            }
            if ($this->op($this->p) === ',') {
                $this->p++;
                continue;
            }
            if ($this->op($this->p) !== ')') {
                return '")" expected, found ' . $this->describe($this->p);
            }
            $this->p++;
            return null;
        }
    }

    private function primary(): ?string
    {
        $t = $this->piece[$this->p] ?? null;
        if ($t === null) {
            return 'expression expected, found end of statement';
        }
        if ($t[0] === 's' || $t[0] === 'n') {
            $this->p++;
            return null;
        }
        if ($t[0] === 'i') {
            return 'column references must be NEW.column or OLD.column';
        }
        if ($t[0] === 'o') {
            if ($t[1] === '(') {
                $this->p++;
                $error = $this->expr();
                if ($error !== null) {
                    return $error;
                }
                if ($this->op($this->p) !== ')') {
                    return '")" expected, found ' . $this->describe($this->p);
                }
                $this->p++;
                return null;
            }
            if ($t[1] === '@') {
                return 'user and system variables are not allowed in a trigger body';
            }
            return 'unexpected ' . $t[1] . ' in an expression';
        }
        $w = $t[1];
        if (in_array($w, ['NULL', 'TRUE', 'FALSE'], true)) {
            $this->p++;
            return null;
        }
        if ($w === 'NEW' || $w === 'OLD') {
            if ($this->op($this->p + 1) !== '.' || !in_array($this->piece[$this->p + 2][0] ?? '', ['w', 'i'], true)) {
                return $w . '.column expected';
            }
            if (($w === 'NEW' && $this->event === 'DELETE') || ($w === 'OLD' && $this->event === 'INSERT')) {
                return $w . ' does not exist in a ' . $this->event . ' trigger';
            }
            $this->p += 3;
            return null;
        }
        if ($w === 'INTERVAL') {
            $this->p++;
            $error = $this->unary();
            if ($error !== null) {
                return $error;
            }
            if (!in_array($this->word($this->p), self::UNITS, true)) {
                return 'INTERVAL unit expected, found ' . $this->describe($this->p);
            }
            $this->p++;
            return null;
        }
        if (in_array($w, self::FUNCTIONS, true) && $this->op($this->p + 1) === '(' && ($this->piece[$this->p + 1][3] ?? 1) === 0) {
            $this->p += 2;
            if ($this->op($this->p) === ')') {
                $this->p++;
                return null;
            }
            return $this->exprList();
        }
        return $w . ' is not allowed in a trigger expression (only NEW./OLD. columns, literals, operators and the listed functions)';
    }
}

/**
 * v1.7.0 (B25 executor, review fix): dynamic SQL rules, applied to a statement already accepted by
 * sql_reject_reason(). $state carries, for the current file, the user variable vetted by the previous statement
 * (with the literals it may hold) and the statement names prepared so far. Returns why the statement is rejected,
 * or null. The text that PREPARE will run must be known here: a string literal, or a user variable that the
 * statement right before assigned from literals only. Each such literal must be exactly one statement that this
 * splitter accepts and that is not dynamic SQL itself.
 * @param list<string> $literals
 * @param array{vetted: ?array{var:string, literals:list<string>}, prepared: array<string, true>} $state
 */
function sql_dynamic_sql_reason(string $code, array $literals, bool $hasExecutable, string $sqlMode, array &$state): ?string
{
    $vetted = $state['vetted'];
    $state['vetted'] = null; // a vetted variable is only usable by the very next statement
    $c = strtoupper(trim((string)preg_replace('/\s+/', ' ', $code)));
    $c = ltrim($c, '( ');
    if (preg_match('/\bEXECUTE\s+IMMEDIATE\b/', $c) === 1) {
        return 'dynamic SQL: EXECUTE IMMEDIATE is not allowed in a migration';
    }
    if (preg_match('/^SET\s+STATEMENT\b.*\bFOR\s+(PREPARE|EXECUTE|DEALLOCATE|DROP\s+PREPARE)\b/', $c) === 1) {
        return 'dynamic SQL: PREPARE / EXECUTE / DEALLOCATE are not allowed after SET STATEMENT ... FOR';
    }
    $first = (string)strtok($c, ' ');
    if (preg_match('/^(?:DEALLOCATE|DROP)\s+PREPARE\s+([A-Z_][A-Z0-9_$]*)$/', $c, $m) === 1) {
        unset($state['prepared'][$m[1]]);
        return null;
    }
    if (in_array($first, ['PREPARE', 'EXECUTE', 'DEALLOCATE'], true) || preg_match('/^DROP\s+PREPARE\b/', $c) === 1) {
        if ($hasExecutable) {
            return 'dynamic SQL: executable comments are not allowed in ' . $first;
        }
        [$tokens, $bad] = sql_code_tokens($code);
        $word = static fn (int $k): string => ($tokens[$k][0] ?? '') === 'w' ? $tokens[$k][1] : '';
        if ($bad !== null) {
            return 'dynamic SQL: ' . $first . ' could not be analysed';
        }
        if ($first === 'PREPARE') {
            $name = $word(1);
            if ($name === '' || $word(2) !== 'FROM') {
                return 'dynamic SQL: PREPARE name FROM ... expected';
            }
            if (count($tokens) === 4 && $tokens[3][0] === 's') {
                $sources = [$literals[$tokens[3][3]] ?? ''];
            } elseif (count($tokens) === 5 && $tokens[3][1] === '@' && $tokens[4][0] === 'w' && $tokens[4][3] === 0) {
                if ($vetted === null || $vetted['var'] !== $tokens[4][1]) {
                    return 'dynamic SQL: PREPARE FROM @' . strtolower($tokens[4][1]) . ' needs the statement right before it to be'
                        . ' SET @' . strtolower($tokens[4][1]) . " = 'SQL' or SET @" . strtolower($tokens[4][1]) . " = IF(condition, 'SQL', 'SQL')";
                }
                $sources = $vetted['literals'];
            } else {
                return 'dynamic SQL: PREPARE accepts only a string literal or a user variable (no expressions)';
            }
            foreach ($sources as $raw) {
                $reason = sql_dynamic_literal_reason($raw, $sqlMode);
                if ($reason !== null) {
                    return $reason;
                }
            }
            $state['prepared'][$name] = true;
            return null;
        }
        if ($first === 'EXECUTE') {
            $name = $word(1);
            if ($name === '' || (count($tokens) > 2 && $word(2) !== 'USING')) {
                return 'dynamic SQL: EXECUTE name [USING ...] expected';
            }
            if (!isset($state['prepared'][$name])) {
                return 'dynamic SQL: EXECUTE ' . strtolower($name) . ' without a PREPARE of that name earlier in the same file';
            }
            return null;
        }
        return 'dynamic SQL: DEALLOCATE PREPARE name expected';
    }
    if ($first === 'SET' && !$hasExecutable) {
        $state['vetted'] = sql_dynamic_vetted_assignment($code, $literals);
    }
    return null;
}

/**
 * SET @var = 'literal' or SET @var = IF(condition, 'literal', 'literal'): the variable and the literals it can hold.
 * Anything else (expressions, CONCAT, several assignments, := in the condition, quoted variable names) is not vetted.
 * @param list<string> $literals
 * @return array{var:string, literals:list<string>}|null
 */
function sql_dynamic_vetted_assignment(string $code, array $literals): ?array
{
    [$t, $bad] = sql_code_tokens($code);
    $n = count($t);
    if ($bad !== null || $n < 5 || $t[0][1] !== 'SET' || $t[1][1] !== '@' || $t[2][0] !== 'w' || $t[2][3] !== 0 || $t[3][1] !== '=') {
        return null;
    }
    $lit = static fn (array $tok): string => $literals[$tok[3]] ?? '';
    if ($n === 5 && $t[4][0] === 's') {
        return ['var' => $t[2][1], 'literals' => [$lit($t[4])]];
    }
    if ($n < 11 || $t[4][1] !== 'IF' || $t[5][1] !== '(' || $t[5][3] !== 0 || $t[$n - 5][1] !== ',' || $t[$n - 4][0] !== 's'
        || $t[$n - 3][1] !== ',' || $t[$n - 2][0] !== 's' || $t[$n - 1][1] !== ')') {
        return null;
    }
    $depth = 0;
    for ($k = 5; $k < $n; $k++) {
        $v = $t[$k][0] === 'o' ? $t[$k][1] : '';
        if ($v === ':=') {
            return null;
        }
        $depth += $v === '(' ? 1 : ($v === ')' ? -1 : 0);
        if ($depth === 0 && $k !== $n - 1) {
            return null; // the IF( ... ) must span to the end
        }
        if ($v === ',' && $depth === 1 && $k !== $n - 5 && $k !== $n - 3) {
            return null; // exactly three arguments
        }
        if (($k === $n - 5 || $k === $n - 3) && $depth !== 1) {
            return null;
        }
    }
    return ['var' => $t[2][1], 'literals' => [$lit($t[$n - 4]), $lit($t[$n - 2])]];
}

/** Why the SQL text held by string literal $raw (with its quotes) may not be prepared, or null. */
function sql_dynamic_literal_reason(string $raw, string $sqlMode): ?string
{
    $flags = sql_mode_flags($sqlMode);
    $text = sql_literal_value($raw, $flags['no_backslash_escapes']);
    try {
        $statements = sql_split_statements($text, $sqlMode, 'prepared text');
    } catch (MigrationSyntaxException $e) {
        return 'dynamic SQL, ' . $e->getMessage();
    }
    if (count($statements) !== 1 || $statements[0]->sql !== trim($text)) {
        return 'dynamic SQL: the prepared text must be exactly one statement, without ";" or comments around it';
    }
    $inner = strtoupper(ltrim($statements[0]->sql, "( \t\r\n"));
    if (preg_match('/^(PREPARE|EXECUTE|DEALLOCATE|DROP\s+PREPARE)\b/', $inner, $m) === 1) {
        return 'dynamic SQL: nested ' . $m[1] . ' is not allowed';
    }
    if (preg_match('/^CREATE\b.*\bTRIGGER\b/s', $inner) === 1) {
        return 'dynamic SQL: CREATE TRIGGER is not allowed in prepared text';
    }
    return null;
}

/** Value of a quoted string literal as MariaDB reads it (doubled quotes; backslash escapes unless disabled). */
function sql_literal_value(string $raw, bool $noBackslashEscapes): string
{
    $q = $raw[0] ?? '';
    $inner = substr($raw, 1, -1);
    $out = '';
    $map = ['0' => "\0", 'b' => "\x08", 'n' => "\n", 'r' => "\r", 't' => "\t", 'Z' => "\x1A", '%' => '\\%', '_' => '\\_'];
    for ($i = 0, $n = strlen($inner); $i < $n; $i++) {
        $ch = $inner[$i];
        if (!$noBackslashEscapes && $ch === '\\' && $i + 1 < $n) {
            $i++;
            $out .= $map[$inner[$i]] ?? $inner[$i];
        } elseif ($ch === $q && ($inner[$i + 1] ?? '') === $q) {
            $out .= $q;
            $i++;
        } else {
            $out .= $ch;
        }
    }
    return $out;
}

/**
 * v1.7.0 hardening, groups A, B and C, on one normalised statement (upper case, single spaces, leading "(" removed).
 * A: CREATE/ALTER/DROP/RENAME USER, CREATE/DROP ROLE, SET PASSWORD, SET ROLE, SET DEFAULT ROLE.
 * B: RESET, PURGE, BINLOG, UNINSTALL, CHANGE MASTER, START/STOP SLAVE/REPLICA, CREATE/ALTER/DROP SERVER.
 * C: CREATE/ALTER EVENT, CREATE/ALTER PROCEDURE/FUNCTION/PACKAGE (also without BEGIN), SET GLOBAL / @@GLOBAL.
 * (Writes to the mysql system schema are checked by sql_system_schema_reason(), which needs the identifiers.)
 */
function sql_admin_extended_reason(string $c): ?string
{
    $definer = '(?:DEFINER ?= ?(?:CURRENT_USER(?: ?\( ?\))?|CURRENT_ROLE|[^ @]+(?: ?@ ?[^ @]+)?) )?';
    if (preg_match('/^(?:(CREATE(?: OR REPLACE)?|ALTER|DROP|RENAME) (USER|ROLE)|SET (PASSWORD|ROLE|DEFAULT ROLE))\b/', $c, $m) === 1) {
        $command = ($m[3] ?? '') !== '' ? 'SET ' . $m[3] : str_replace(' OR REPLACE', '', $m[1]) . ' ' . $m[2];
        return 'administrative command (' . $command . ') is not allowed in a migration';
    }
    if (preg_match('/^(RESET|PURGE|BINLOG|UNINSTALL|CHANGE (?:MASTER|REPLICATION)|(?:START|STOP) (?:ALL )?(?:SLAVES?|REPLICAS?)|(?:CREATE(?: OR REPLACE)?|ALTER|DROP) SERVER)\b/', $c, $m) === 1) {
        return 'administrative command (' . str_replace(' OR REPLACE', '', $m[1]) . ') is not allowed in a migration';
    }
    if (preg_match('/^(?:CREATE(?: OR REPLACE)?|ALTER) ' . $definer . 'EVENT\b/', $c) === 1) {
        return 'indirect execution (EVENT) is not allowed in a migration';
    }
    if (preg_match('/^CREATE(?: OR REPLACE)? ' . $definer . '(?:AGGREGATE )?(PROCEDURE|FUNCTION|PACKAGE)\b/', $c, $m) === 1) {
        return 'indirect execution (' . $m[1] . ') is not allowed in a migration';
    }
    // round 4 (independent review): ALTER PROCEDURE/FUNCTION can switch SQL SECURITY between DEFINER and INVOKER
    if (preg_match('/^ALTER (PROCEDURE|FUNCTION|PACKAGE)\b/', $c, $m) === 1) {
        return 'indirect execution (ALTER ' . $m[1] . ') is not allowed in a migration';
    }
    if (str_starts_with($c, 'SET ') && preg_match('/(?:^SET|,) ?(?:STATEMENT )?(?:GLOBAL |@@GLOBAL ?\.)/', $c) === 1) {
        return 'changing a GLOBAL server variable is not allowed in a migration';
    }
    return null;
}

/**
 * v1.7.0 hardening, group C: a statement that writes or changes objects (INSERT, UPDATE, DELETE, REPLACE, ALTER, DROP,
 * TRUNCATE, RENAME, CREATE, LOAD) may not name the `mysql` system schema (privilege tables), quoted or not.
 * $identifiers holds the source text of the quoted identifiers of the statement, in the order of their `id`
 * placeholders in $code. Reads (SELECT ... INTO @var, SET @v = (SELECT ...)) are not covered by this rule.
 * @param list<string> $identifiers
 */
function sql_system_schema_reason(string $code, array $identifiers): ?string
{
    $k = 0;
    $view = (string)preg_replace_callback('/`id`/', static function () use (&$k, $identifiers): string {
        $raw = $identifiers[$k++] ?? '';
        $q = $raw[0] ?? '';
        $name = $q === '' ? '' : str_replace($q . $q, $q, substr($raw, 1, -1));
        return ' ' . str_replace(['`', '"'], '', $name) . ' ';
    }, $code);
    $c = strtoupper(trim((string)preg_replace('/\s+/', ' ', $view)));
    $c = ltrim($c, '( ');
    if (preg_match('/^SET STATEMENT\b.*?\bFOR (.*)$/', $c, $m) === 1) {
        $c = $m[1];
    }
    if (preg_match('/^(INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|TRUNCATE|RENAME|CREATE|LOAD)\b/', $c) !== 1) {
        return null;
    }
    // executable comment bodies keep their backticks in $code
    if (preg_match('/(?<![A-Z0-9_$.])`?MYSQL`? ?\. ?\S/', $c) === 1) {
        return 'writing to the mysql system schema is not allowed in a migration';
    }
    return null;
}
