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
