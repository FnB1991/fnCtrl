<?php

declare(strict_types=1);

/*
 * TST-01 / CQ-01: layout-independent text matching for tests.
 *
 * Many older tests check that a source file (PHP, JS) or a rendered page contains a piece of code or markup. Those
 * checks used plain str_contains()/preg_match()/strpos(), so re-indenting a file (PSR-12, Prettier) broke them even
 * though no behaviour changed. The fn_* functions below give the same answer as the plain functions when the text
 * matches as written, and otherwise compare a LAYOUT-NORMALIZED form of both sides:
 *   - all whitespace removed,
 *   - "{" and "}" removed (the formatter adds braces around one-line if/foreach bodies),
 *   - double quotes treated as single quotes (Prettier's singleQuote),
 *   - a trailing comma before ) or ] removed, "(x)=>" read as "x=>" (Prettier),
 *   - "new Foo()" read as "new Foo" (PSR-12 adds the parentheses).
 * Only layout is ignored: names, operators, literals and their order must still match, so a check still fails when
 * the code it describes changes. Positive checks can only become more tolerant of layout; a negative check
 * (!src_has(...)) becomes stricter, never weaker.
 */

/**
 * Normalized text plus, for every normalized byte, its offset in the original text.
 * @return array{0:string,1:list<int>}
 */
function src_layout_map(string $s): array
{
    static $cache = [];
    $key = strlen($s) > 256 ? hash('xxh3', $s) : null;
    if ($key !== null && isset($cache[$key])) {
        return $cache[$key];
    }
    // pass 1: drop whitespace and braces, read " as '
    $n1 = '';
    $m1 = [];
    $len = strlen($s);
    for ($i = 0; $i < $len; $i++) {
        $c = $s[$i];
        if ($c === ' ' || $c === "\n" || $c === "\r" || $c === "\t" || $c === "\f" || $c === "\v" || $c === '{' || $c === '}') {
            continue;
        }
        $n1 .= $c === '"' ? "'" : $c;
        $m1[] = $i;
    }
    // pass 2: drop a trailing comma before ) or ], the parentheses of "(x)=>" and the "()" of "new Foo()"
    $drop = [];
    if (preg_match_all('/,(?=[)\]])/', $n1, $mm, PREG_OFFSET_CAPTURE)) {
        foreach ($mm[0] as $x) {
            $drop[$x[1]] = true;
        }
    }
    if (preg_match_all('/\(([A-Za-z_$][A-Za-z0-9_$]*)\)=>/', $n1, $mm, PREG_OFFSET_CAPTURE)) {
        foreach ($mm[0] as $x) {
            $drop[$x[1]] = true;
            $drop[$x[1] + strlen($x[0]) - 3] = true;
        }
    }
    if (preg_match_all('/\bnew[A-Z\\\\][A-Za-z0-9_\\\\]*(\(\))/', $n1, $mm, PREG_OFFSET_CAPTURE)) {
        foreach ($mm[1] as $x) {
            $drop[$x[1]] = true;
            $drop[$x[1] + 1] = true;
        }
    }
    if ($drop === []) {
        $r = [$n1, $m1];
    } else {
        $n2 = '';
        $m2 = [];
        $l1 = strlen($n1);
        for ($i = 0; $i < $l1; $i++) {
            if (isset($drop[$i])) {
                continue;
            } $n2 .= $n1[$i];
            $m2[] = $m1[$i];
        }
        $r = [$n2, $m2];
    }
    if ($key !== null) {
        if (count($cache) > 32) {
            $cache = [];
        } $cache[$key] = $r;
    }
    return $r;
}

function src_layout(string $s): string
{
    return src_layout_map($s)[0];
}

/** A needle made only of layout characters keeps its exact meaning (counting "{" must not count nothing). */
function src_layout_needle_ok(string $needle): bool
{
    return src_layout($needle) !== '';
}

function src_has(string $haystack, string $needle): bool
{
    if (str_contains($haystack, $needle)) {
        return true;
    }
    if (!src_layout_needle_ok($needle)) {
        return false;
    }
    return str_contains(src_layout($haystack), src_layout($needle));
}

/**
 * strpos() that tolerates layout. The result is always an offset in the ORIGINAL haystack (a normalized match is
 * mapped back), so it can be compared with other positions and used with substr() as before.
 */
function src_pos(string $haystack, string $needle, int $offset = 0): int|false
{
    $raw = strpos($haystack, $needle, $offset);
    if ($raw !== false || !src_layout_needle_ok($needle)) {
        return $raw;
    }
    [$norm, $map] = src_layout_map($haystack);
    $from = 0;
    $count = count($map);
    while ($from < $count && $map[$from] < $offset) {
        $from++;
    }
    $p = strpos($norm, src_layout($needle), $from);
    return $p === false ? false : $map[$p];
}

function src_count(string $haystack, string $needle): int
{
    if (!src_layout_needle_ok($needle)) {
        return substr_count($haystack, $needle);
    }
    return substr_count(src_layout($haystack), src_layout($needle));
}

/**
 * The full text of a named function declaration ("function name(...) { ... }") in PHP or JavaScript source, found by
 * matching braces (strings, comments and JS regular expressions skipped), so a test can look inside ONE function
 * whatever the file layout. Null when the function is not there.
 */
function src_function(string $src, string $name): ?string
{
    $span = src_function_span($src, $name);
    return $span === null ? null : substr($src, $span[0], $span[1] - $span[0]);
}

/** The source with the named function declaration removed (used to load a file with one function replaced). */
function src_without_function(string $src, string $name): string
{
    $span = src_function_span($src, $name);
    return $span === null ? $src : substr($src, 0, $span[0]) . substr($src, $span[1]);
}

/** @return array{0:int,1:int}|null start and end offsets */
function src_function_span(string $src, string $name): ?array
{
    if (!preg_match('/\bfunction\s+' . preg_quote($name, '/') . '\s*\(/', $src, $m, PREG_OFFSET_CAPTURE)) {
        return null;
    }
    $start = $m[0][1];
    $len = strlen($src);
    $depth = 0;
    $i = $start;
    $seenBrace = false;
    $prev = '';
    $php = str_starts_with(ltrim($src), '<?php');
    while ($i < $len) {
        $c = $src[$i];
        if ($c === '/' && ($src[$i + 1] ?? '') === '/') {
            $nl = strpos($src, "\n", $i);
            $i = $nl === false ? $len : $nl;
            continue;
        }
        if ($c === '#' && $php && ($src[$i + 1] ?? '') !== '[') {
            $nl = strpos($src, "\n", $i);
            $i = $nl === false ? $len : $nl;
            continue;
        }
        if ($c === '/' && ($src[$i + 1] ?? '') === '*') {
            $e = strpos($src, '*/', $i + 2);
            $i = $e === false ? $len : $e + 2;
            continue;
        }
        if ($c === "'" || $c === '"' || $c === '`') {
            $j = $i + 1;
            while ($j < $len && $src[$j] !== $c) {
                if ($src[$j] === '\\') {
                    $j++;
                } $j++;
            }
            $i = $j + 1;
            $prev = 'x';
            continue;
        }
        if (!$php && $c === '/' && ($prev === '' || strpbrk($prev, '(,=:[!&|?{};') !== false)) {
            $j = $i + 1;
            $inClass = false;
            while ($j < $len && ($src[$j] !== '/' || $inClass) && $src[$j] !== "\n") {
                if ($src[$j] === '\\') {
                    $j++;
                } elseif ($src[$j] === '[') {
                    $inClass = true;
                } elseif ($src[$j] === ']') {
                    $inClass = false;
                }
                $j++;
            }
            $i = $j + 1;
            $prev = 'x';
            continue;
        }
        if ($c === '{') {
            $depth++;
            $seenBrace = true;
        }
        if ($c === '}') {
            $depth--;
            if ($seenBrace && $depth === 0) {
                return [$start, $i + 1];
            }
        }
        if (!ctype_space($c)) {
            $prev = $c;
        }
        $i++;
    }
    return null;
}

/**
 * Regular-expression body that matches $code written compactly (as the older tests quote it) in any layout: optional
 * whitespace is allowed between tokens, never inside a name, and a space in $code means "some whitespace".
 */
function src_code_regex(string $code, string $delimiter = '/'): string
{
    $out = '';
    $len = strlen($code);
    $prev = null;
    $quote = null;
    $glue = '=!<>|&?:.*/%';
    for ($i = 0; $i < $len; $i++) {
        $c = $code[$i];
        if ($quote !== null) { // inside a string literal: exact text
            $out .= preg_quote($c, $delimiter);
            if ($c === '\\' && $i + 1 < $len) {
                $out .= preg_quote($code[++$i], $delimiter);
                continue;
            }
            if ($c === $quote) {
                $quote = null;
                $prev = $c;
            }
            continue;
        }
        if (ctype_space($c)) {
            while ($i + 1 < $len && ctype_space($code[$i + 1])) {
                $i++;
            } $out .= '\s+';
            $prev = null;
            continue;
        }
        if ($prev !== null) {
            $bothWord = preg_match('/[A-Za-z0-9_$\\\\]/', $prev) && preg_match('/[A-Za-z0-9_$\\\\]/', $c);
            $operator = str_contains($glue, $prev) && str_contains($glue, $c); // ===, ||, =>, ?:, .= are never split
            if (!$bothWord && !$operator) {
                $out .= '\s*';
            }
        }
        $out .= preg_quote($c, $delimiter);
        if ($c === "'" || $c === '"') {
            $quote = $c;
        }
        $prev = $c;
    }
    return $out;
}

/**
 * ARC-02: a page's code is split into app/pages/<route>.php (setup), app/actions/<route>.php (POST handling) and
 * app/views/<route>.php (rendering). Reading a view through src_file() returns those three in execution order, so a
 * check about "the page" still sees all of its code. Any other path is read as is (false when missing).
 */
function src_file(string $path): string|false
{
    if (!preg_match('#^(.*)/app/views/([A-Za-z0-9_-]+)\.php$#', str_replace('\\', '/', $path), $m)) {
        return @file_get_contents($path);
    }
    $view = @file_get_contents($path);
    if ($view === false) {
        return false;
    }
    $out = '';
    foreach (['pages', 'actions'] as $part) {
        $f = $m[1] . '/app/' . $part . '/' . $m[2] . '.php';
        if (is_file($f)) {
            $out .= (string)file_get_contents($f) . "\n";
        }
    }
    return $out . $view;
}
