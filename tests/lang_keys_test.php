<?php

declare(strict_types=1);

require_once __DIR__ . '/_source_match.php';
/**
 * Verify that every literal t('key') call in app/ and public/ exists in all
 * supported languages, and that EN/PT/NL expose exactly the same key set.
 */
$root = dirname(__DIR__);
$languages = ['en', 'pt', 'nl'];
$catalogues = [];
$failed = false;

foreach ($languages as $language) {
    $path = $root . '/lang/' . $language . '.php';
    if (!is_file($path)) {
        fwrite(STDERR, "FAIL: missing language file {$path}\n");
        $failed = true;
        continue;
    }
    $catalogue = require $path;
    if (!is_array($catalogue)) {
        fwrite(STDERR, "FAIL: {$language}.php must return an array\n");
        $failed = true;
        continue;
    }
    $catalogues[$language] = $catalogue;
}

if (count($catalogues) !== count($languages)) {
    exit(1);
}

$sets = [];
foreach ($catalogues as $language => $catalogue) {
    $keys = array_map('strval', array_keys($catalogue));
    sort($keys, SORT_STRING);
    $sets[$language] = $keys;
}
$referenceLanguage = 'en';
foreach (['pt', 'nl'] as $language) {
    $missing = array_values(array_diff($sets[$referenceLanguage], $sets[$language]));
    $extra = array_values(array_diff($sets[$language], $sets[$referenceLanguage]));
    if ($missing || $extra) {
        fwrite(STDERR, "FAIL: {$language} key set differs from {$referenceLanguage}; missing: "
            . implode(', ', $missing) . '; extra: ' . implode(', ', $extra) . "\n");
        $failed = true;
    }
}

$referenced = [];
$pattern = '~\bt\s*\(\s*([\'\"])([A-Za-z0-9_.-]+)\\1\s*(?=,|\))~';
foreach (['app', 'public'] as $directory) {
    $base = $root . '/' . $directory;
    if (!is_dir($base)) {
        fwrite(STDERR, "FAIL: missing source directory {$directory}/\n");
        $failed = true;
        continue;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $contents = file_get_contents($file->getPathname());
        if ($contents === false || src_has($contents, "\0")) {
            continue;
        }
        if (!preg_match_all($pattern, $contents, $matches, PREG_OFFSET_CAPTURE)) {
            continue;
        }
        foreach ($matches[2] as [$key, $offset]) {
            $line = src_count(substr($contents, 0, $offset), "\n") + 1;
            $referenced[$key][] = $file->getPathname() . ':' . $line;
        }
    }
}

foreach ($languages as $language) {
    if (!isset($catalogues[$language])) {
        continue;
    }
    $available = array_fill_keys($sets[$language], true);
    foreach ($referenced as $key => $locations) {
        if (!isset($available[$key])) {
            fwrite(STDERR, "FAIL: {$language} is missing t('{$key}') used at "
                . implode(', ', $locations) . "\n");
            $failed = true;
        }
    }
}

if ($failed) {
    exit(1);
}

echo 'PASS: EN/PT/NL have identical key sets; all ' . count($referenced)
    . " literal translation keys used in app/ and public/ exist in all languages.\n";
