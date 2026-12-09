<?php

declare(strict_types=1);

/*
 * Small wrappers around PHP functions whose return type includes `false` for failures that either cannot happen in
 * fnCtrl's setup or need one consistent answer. Each one states the handling once, instead of every caller checking
 * (or silently ignoring) the false.
 */

/**
 * PDO::query() is typed PDOStatement|false. fnCtrl's connections use PDO::ERRMODE_EXCEPTION, so a failure throws and
 * false never comes back; this wrapper still fails loudly if a connection without exceptions is ever passed in.
 */
function pdo_query(PDO $pdo, string $sql): PDOStatement
{
    $st = $pdo->query($sql);
    if ($st === false) {
        throw new UnexpectedValueException('PDO::query() returned false');
    }
    return $st;
}

/**
 * Formats a stored date/time text. An empty or unparsable value returns '' instead of the 01-01-1970 that
 * date($format, false) used to print.
 */
function date_text(string $format, ?string $value): string
{
    if ($value === null || trim($value) === '') {
        return '';
    }
    $ts = strtotime($value);
    return $ts === false ? '' : date($format, $ts);
}

/**
 * The response body as a writable stream (CSV exports).
 * @return resource
 */
function output_stream()
{
    $fh = fopen('php://output', 'w');
    if ($fh === false) {
        throw new UnexpectedValueException('php://output could not be opened');
    }
    return $fh;
}

/** Character $index of $alphabet; '' when out of range. Used by the Base32-style encoders. */
function alphabet_char(string $alphabet, int $index): string
{
    return $index >= 0 && $index < strlen($alphabet) ? $alphabet[$index] : '';
}

/** Value of a whole number written in binary ('0101' -> 5). */
function bits_to_int(string $bits): int
{
    $n = 0;
    foreach (str_split($bits) as $bit) {
        $n = ($n << 1) | ($bit === '1' ? 1 : 0);
    }
    return $n;
}

/** sha256 of the current session id; '' when no session is active. */
function session_id_hash(): string
{
    $id = session_id();
    return $id === false || $id === '' ? '' : hash('sha256', $id);
}

/** json_encode() that throws instead of returning false (settings must never store the text "false" or ""). */
function json_text(mixed $value, int $flags = 0): string
{
    return json_encode($value, $flags | JSON_THROW_ON_ERROR);
}

/** preg_replace() on a string; when PCRE fails (e.g. invalid UTF-8 with /u) the text comes back unchanged instead of null. */
function preg_text(string $pattern, string $replacement, string $subject): string
{
    return preg_replace($pattern, $replacement, $subject) ?? $subject;
}

/*
 * PHPStan level 9 (2.8.2): values read from the database, the request, JSON or settings arrive as `mixed`. These
 * accessors turn such a value into the type the code needs, with the same result as the matching cast for scalars and
 * null, and an empty value (instead of a warning and "Array") for arrays or objects.
 */

/** A mixed value as text: (string) for scalars, '' for null, arrays and objects without __toString(). */
function to_str(mixed $value): string
{
    if (is_string($value)) {
        return $value;
    }
    if (is_int($value) || is_float($value) || is_bool($value) || $value instanceof Stringable) {
        return (string)$value;
    }
    return '';
}

/** A mixed value as text, keeping null (for parameters typed ?string). */
function to_str_or_null(mixed $value): ?string
{
    return $value === null ? null : to_str($value);
}

/** A mixed value as a whole number: (int) for scalars, 0 for null and objects, 0/1 for an empty/non-empty array. */
function to_int(mixed $value): int
{
    if (is_int($value)) {
        return $value;
    }
    if (is_string($value) || is_float($value) || is_bool($value)) {
        return (int)$value;
    }
    return is_array($value) && $value !== [] ? 1 : 0;
}

/** A mixed value as a whole number, keeping null (for parameters typed ?int). */
function to_int_or_null(mixed $value): ?int
{
    return $value === null ? null : to_int($value);
}

/** A mixed value as a number: (float) for scalars, 0.0 for null and objects, 0.0/1.0 for an empty/non-empty array. */
function to_float(mixed $value): float
{
    if (is_float($value)) {
        return $value;
    }
    if (is_int($value) || is_string($value) || is_bool($value)) {
        return (float)$value;
    }
    return is_array($value) && $value !== [] ? 1.0 : 0.0;
}

/** A mixed value as a number, keeping null (for parameters typed ?float). */
function to_float_or_null(mixed $value): ?float
{
    return $value === null ? null : to_float($value);
}

/**
 * A mixed value as an array: the array itself, [] for anything else (a database row, a decoded JSON object, a request
 * field that should hold a list).
 * @return array<mixed>
 */
function to_arr(mixed $value): array
{
    return is_array($value) ? $value : [];
}

/**
 * A mixed value as an array, keeping null (for parameters typed ?array); null for anything else that is not an array.
 * @return array<mixed>|null
 */
function to_arr_or_null(mixed $value): ?array
{
    return is_array($value) ? $value : null;
}

/**
 * Every element of a mixed list as text (replaces array_map('strval', ...)).
 * @return array<string>
 */
function to_str_list(mixed $value): array
{
    return array_map('to_str', to_arr($value));
}

/**
 * Every element of a mixed list as a whole number (replaces array_map('intval', ...)).
 * @return array<int>
 */
function to_int_list(mixed $value): array
{
    return array_map('to_int', to_arr($value));
}

/** One value of config.php ($CONFIG[$section][$key]); null when the section or key is missing. */
function config_value(string $section, string $key): mixed
{
    $config = $GLOBALS['CONFIG'] ?? null;
    if (!is_array($config) || !is_array($config[$section] ?? null)) {
        return null;
    }
    return $config[$section][$key] ?? null;
}

/**
 * Every remaining row of a statement as an associative array (PDOStatement::fetchAll() is typed as a plain array).
 * @return list<array<string,mixed>>
 */
function fetch_rows(PDOStatement $st): array
{
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        /** @var array<string,mixed> $row FETCH_ASSOC rows are keyed by column name */
        $rows[] = $row;
    }
    return $rows;
}

/**
 * The next row of a statement as an associative array; null when there is none (PDOStatement::fetch() returns false).
 * @return array<string,mixed>|null
 */
function fetch_row(PDOStatement $st): ?array
{
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        return null;
    }
    /** @var array<string,mixed> $row FETCH_ASSOC rows are keyed by column name */
    return $row;
}

/**
 * 2.10.0: fault injection for the data-integrity tests. Does nothing in production: it throws only when a test
 * (FNCONTROL_TEST_BOOTSTRAP defined) has armed the point in $GLOBALS['FN_TEST_FAULTS'] (point => calls to let pass,
 * or point => a callable that runs once instead of throwing).
 */
function fn_test_fault(string $point): void
{
    if (!defined('FNCONTROL_TEST_BOOTSTRAP')) {
        return;
    }
    $faults = to_arr($GLOBALS['FN_TEST_FAULTS'] ?? []);
    if (!array_key_exists($point, $faults)) {
        return;
    }
    if (is_callable($faults[$point])) {
        // a test hook (for example: write through another connection while a backup snapshot is open); runs once
        $hook = $faults[$point];
        unset($faults[$point]);
        $GLOBALS['FN_TEST_FAULTS'] = $faults;
        $hook();
        return;
    }
    $left = to_int($faults[$point]);
    if ($left > 0) {
        $faults[$point] = $left - 1;
    } else {
        unset($faults[$point]);
    }
    $GLOBALS['FN_TEST_FAULTS'] = $faults;
    if ($left <= 0) {
        throw new LogicException('test fault: ' . $point);
    }
}
