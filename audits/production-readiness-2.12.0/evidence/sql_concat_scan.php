<?php
// Lists every SQL call (->prepare/->query/->exec, pdo_query()) whose SQL argument is not one constant string literal.
// Usage: php sql_concat_scan.php <root> ; prints file:line<TAB>call<TAB>argument source
$root = rtrim($argv[1], '/');
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
$targets = ['prepare', 'query', 'exec', 'pdo_query'];
$out = [];
foreach ($it as $f) {
    $p = $f->getPathname();
    if (!str_ends_with($p, '.php') || str_contains($p, '/app/Lib/') || str_contains($p, '/tests/') || str_contains($p, '/vendor/') || str_contains($p, '/storage/')) continue;
    $toks = token_get_all(file_get_contents($p));
    $n = count($toks);
    for ($i = 0; $i < $n; $i++) {
        $t = $toks[$i];
        if (!is_array($t) || $t[0] !== T_STRING || !in_array($t[1], $targets, true)) continue;
        // method call: previous non-ws token is -> ; function: pdo_query
        $j = $i - 1; while ($j >= 0 && is_array($toks[$j]) && $toks[$j][0] === T_WHITESPACE) $j--;
        $isMethod = $j >= 0 && is_array($toks[$j]) && $toks[$j][0] === T_OBJECT_OPERATOR;
        if ($t[1] !== 'pdo_query' && !$isMethod) continue;
        if ($t[1] === 'pdo_query' && $j >= 0 && is_array($toks[$j]) && $toks[$j][0] === T_FUNCTION) continue;
        // find '('
        $k = $i + 1; while ($k < $n && is_array($toks[$k]) && $toks[$k][0] === T_WHITESPACE) $k++;
        if ($k >= $n || $toks[$k] !== '(') continue;
        // pdo_query($pdo, SQL): skip first argument
        $depth = 0; $arg = 0; $want = $t[1] === 'pdo_query' ? 1 : 0; $src = ''; $parts = [];
        for ($m = $k + 1; $m < $n; $m++) {
            $x = $toks[$m];
            $s = is_array($x) ? $x[1] : $x;
            if ($x === '(' || $x === '[' || $x === '{' || (is_array($x) && in_array($x[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) $depth++;
            if ($x === ')' || $x === ']' || $x === '}') { if ($depth === 0) break; $depth--; }
            if ($x === ',' && $depth === 0) { $arg++; continue; }
            if ($arg === $want) { $src .= $s; if (!(is_array($x) && $x[0] === T_WHITESPACE)) $parts[] = $x; }
        }
        $src = trim(preg_replace('/\s+/', ' ', $src));
        $constant = count($parts) === 1 && is_array($parts[0]) && $parts[0][0] === T_CONSTANT_ENCAPSED_STRING;
        if ($constant || $src === '') continue;
        $out[] = substr($p, strlen($root) + 1) . ':' . $t[2] . "\t" . $t[1] . "\t" . mb_substr($src, 0, 400);
    }
}
sort($out);
echo implode("\n", $out), "\n";
fwrite(STDERR, count($out) . " non-literal SQL arguments\n");
