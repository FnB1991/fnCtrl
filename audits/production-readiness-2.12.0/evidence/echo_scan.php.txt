<?php
// Lists every echo / print / <?= in the application (not app/Lib, tests, vendor) and classifies the expression.
// ESCAPED   = the whole expression is one call to an escaping/encoding function, or an int/float cast, or a literal.
// REVIEW    = anything else (must be checked by hand).
// Usage: php echo_scan.php <root>   -> TSV: class, file:line, expression
$root = rtrim($argv[1], '/');
$safeCall = '/^(h|htmlspecialchars|e|attr|json_attr|csrf_field|to_int|intval|count|number_format|rawurlencode|urlencode|json_encode|(int)|(float)|money|qty_label_h|app_url_h|asset_url|csp_nonce|lang_link_attrs|theme_init_script)\b/';
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
$rows = [];
$total = 0;
foreach ($it as $f) {
    $p = $f->getPathname();
    if (!str_ends_with($p, '.php')) continue;
    foreach (['/app/Lib/', '/tests/', '/vendor/', '/storage/', '/.semgrep/', '/bin/'] as $skip) if (str_contains($p, $skip)) continue 2;
    $toks = token_get_all(file_get_contents($p));
    $n = count($toks);
    for ($i = 0; $i < $n; $i++) {
        $t = $toks[$i];
        if (!is_array($t) || !in_array($t[0], [T_OPEN_TAG_WITH_ECHO, T_ECHO, T_PRINT], true)) continue;
        $line = $t[2];
        $expr = '';
        $depth = 0;
        for ($k = $i + 1; $k < $n; $k++) {
            $x = $toks[$k];
            if (is_array($x) && $x[0] === T_CLOSE_TAG) break;
            if ($x === ';' && $depth === 0) break;
            if ($x === '(' || $x === '[') $depth++;
            if ($x === ')' || $x === ']') $depth--;
            $expr .= is_array($x) ? $x[1] : $x;
        }
        $expr = trim(preg_replace('/\s+/', ' ', $expr));
        $total++;
        // split top-level concatenations and ternary branches roughly: every piece must be safe
        $pieces = preg_split("/\s*\.\s*(?![^()]*\))/", $expr);
        $class = 'ESCAPED';
        foreach ($pieces as $piece) {
            $piece = trim($piece, " ()");
            if ($piece === '') continue;
            if (preg_match('/^([\'"]).*\1$/s', $piece) && !preg_match('/\$[a-zA-Z_{]/', $piece)) continue; // literal
            if (preg_match('/^-?\d+(\.\d+)?$/', $piece)) continue;
            if (preg_match('/^\((int|float|bool)\)/', $piece) || preg_match($safeCall, $piece)) continue;
            $class = 'REVIEW';
        }
        $rows[] = $class . "\t" . substr($p, strlen($root) + 1) . ':' . $line . "\t" . mb_substr($expr, 0, 300);
    }
}
sort($rows);
echo implode("\n", $rows), "\n";
fwrite(STDERR, "$total output statements\n");
