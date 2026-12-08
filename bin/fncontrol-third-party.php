<?php

declare(strict_types=1);
require_once dirname(__DIR__) . '/app/core/typed.php';
/*
 * inventory of the bundled third-party components (third_party.json).
 *   php bin/fncontrol-third-party.php           lists each component and checks every file against its SHA-256
 *   php bin/fncontrol-third-party.php --write   rewrites the hashes after a deliberate library update
 * A changed, missing or extra file fails the check (exit 1), so a library cannot change without the inventory saying so.
 * OSV identifiers (ecosystem/package) let anyone look up known vulnerabilities: https://osv.dev
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}
$root = dirname(__DIR__);
$file = "$root/third_party.json";
$inv = json_decode((string)file_get_contents($file), true);
if (!is_array($inv) || !is_array($inv['components'] ?? null)) {
    fwrite(STDERR, "third_party.json is missing or invalid\n");
    exit(1);
}

/**
 * Files of one component: a single file, or every file under a folder except the listed exclusions.
 * @param array<mixed> $c
 * @return list<string>
 */
function third_party_files(string $root, array $c): array
{
    $path = rtrim(to_str($c['path']), '/');
    if (is_file("$root/$path")) {
        return [$path];
    }
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$path", FilesystemIterator::SKIP_DOTS));
    /** @var SplFileInfo $f */
    foreach ($it as $f) {
        if (!$f->isFile()) {
            continue;
        }
        $rel = substr($f->getPathname(), strlen($root) + 1);
        foreach ((array)($c['exclude'] ?? []) as $ex) {
            if (str_starts_with($rel, $path . '/' . to_str($ex))) {
                continue 2;
            }
        }
        $out[] = $rel;
    }
    sort($out);
    return $out;
}

// PHP 8.5: read the arguments from $_SERVER (the $argv global is not guaranteed in every scope)
$write = in_array('--write', (array)($_SERVER['argv'] ?? []), true);
$bad = 0;
foreach ($inv['components'] as $i => $c) {
    $c = to_arr($c);
    $files = third_party_files($root, $c);
    $now = [];
    foreach ($files as $f) {
        $h = hash_file('sha256', "$root/$f");
        $now[$f] = $h === false ? 'unreadable' : $h;
    }
    echo sprintf("%-12s %-8s %-14s %s (%d files)", to_str($c['name']), to_str($c['version']), to_str($c['license']), to_str($c['path']), count($now)),
    isset($c['osv']) ? '  osv: ' . to_str(to_arr($c['osv'])['ecosystem']) . '/' . to_str(to_arr($c['osv'])['package']) : '', "\n";
    if ($write) {
        $components = $inv['components'];
        $components[$i] = ['sha256' => $now] + $c;
        $inv['components'] = $components;
        continue;
    }
    $want = (array)($c['sha256'] ?? []);
    foreach (array_diff_key($want, $now) as $f => $_) {
        echo "  MISSING $f\n";
        $bad++;
    }
    foreach (array_diff_key($now, $want) as $f => $_) {
        echo "  NOT LISTED $f\n";
        $bad++;
    }
    foreach (array_intersect_key($now, $want) as $f => $h) {
        if (!hash_equals(to_str($want[$f]), $h)) {
            echo "  CHANGED $f\n";
            $bad++;
        }
    }
}
if ($write) {
    file_put_contents($file, json_encode($inv, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    echo "third_party.json updated\n";
    exit(0);
}
echo $bad ? "$bad problem(s)\n" : "All bundled files match third_party.json\n";
exit($bad ? 1 : 0);
