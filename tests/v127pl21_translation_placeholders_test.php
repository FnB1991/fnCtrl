<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.2.7-pl21: every t('key',[...]) call passes all {placeholders} its EN/PT/NL text uses, as NAMED keys.
// Found in production: the "Mark loaded" / "Cancel" confirmations on the shipment page showed "{sh}", "{customer}", "{pallets}".
$root = dirname(__DIR__);
$fail = 0;
$checked = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL')." $name\n";
    if (!$ok) {
        $fail++;
    }
}
$langs = [];
foreach (['en','pt','nl'] as $l) {
    $langs[$l] = require "$root/lang/$l.php";
}
$files = [$root.'/public/index.php',$root.'/public/login.php'];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app', FilesystemIterator::SKIP_DOTS)) as $f) {
    if (str_ends_with((string)$f, '.php')) {
        $files[] = (string)$f;
    }
}
$problems = [];
foreach ($files as $file) {
    $tok = token_get_all((string)file_get_contents($file));
    $n = count($tok);
    for ($i = 0;$i < $n;$i++) {
        if (!is_array($tok[$i]) || $tok[$i][0] !== T_STRING || $tok[$i][1] !== 't') {
            continue;
        }
        $j = $i + 1;
        while ($j < $n && is_array($tok[$j]) && $tok[$j][0] === T_WHITESPACE) {
            $j++;
        }if (($tok[$j] ?? null) !== '(') {
            continue;
        }
        $j++;
        while ($j < $n && is_array($tok[$j]) && $tok[$j][0] === T_WHITESPACE) {
            $j++;
        }
        if (!is_array($tok[$j]) || $tok[$j][0] !== T_CONSTANT_ENCAPSED_STRING) {
            continue;
        }$key = trim($tok[$j][1], "'\"");
        $line = $tok[$j][2];
        $j++;
        while ($j < $n && is_array($tok[$j]) && $tok[$j][0] === T_WHITESPACE) {
            $j++;
        }if (($tok[$j] ?? null) !== ',') {
            continue;
        }
        $j++;
        while ($j < $n && is_array($tok[$j]) && $tok[$j][0] === T_WHITESPACE) {
            $j++;
        }if (($tok[$j] ?? null) !== '[') {
            continue;
        }
        // collect the top-level keys of the array literal
        $depth = 0;
        $keys = [];
        $last = null;
        for (;$j < $n;$j++) {
            $t = $tok[$j];
            if ($t === '[' || $t === '(') {
                $depth++;
            } elseif ($t === ']' || $t === ')') {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            }
            if (is_array($t) && $t[0] === T_DOUBLE_ARROW && $depth === 1 && $last !== null) {
                $keys[] = $last;
            }
            if (is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING) {
                $last = trim($t[1], "'\"");
            } elseif (!(is_array($t) && $t[0] === T_WHITESPACE)) {
                if (!(is_array($t) && $t[0] === T_DOUBLE_ARROW)) {
                    $last = null;
                }
            }
        }
        $checked++;
        foreach ($langs as $l => $T) {
            preg_match_all('/\{([a-z0-9_]+)\}/', (string)($T[$key] ?? ''), $p);
            $missing = array_diff(array_unique($p[1]), $keys);
            if ($missing) {
                $problems[] = basename($file).":$line t('$key') [$l] missing {".implode('},{', $missing).'}';
            }
        }
    }
}
check("scanned $checked t() calls with arguments", $checked > 20);
check('no translation placeholder is left unfilled'.($problems ? ': '.implode(' | ', array_slice($problems, 0, 6)) : ''), !$problems);
$detail = (string)file_get_contents("$root/app/views/detail.php");
// v1.3.0-pl3: the "Mark loaded" form on the shipment page became the Start link; only the cancel confirmation remains.
check('shipment page confirmation passes sh/customer/pallets by name', src_count($detail, "['sh'=>\$sh,'customer'=>(string)\$s['company'],'pallets'=>(string)\$s['pallets']]") === 1);
exit($fail ? 1 : 0);
