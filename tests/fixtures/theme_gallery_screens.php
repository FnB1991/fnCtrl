<?php

declare(strict_types=1);
/**
 * 1.7.0 theme evidence (DM-1 + DM-2): local router + driver for the theme gallery.
 *
 * Standalone: NOT part of bin/run-tests.php. Test/evidence tooling only; never
 * served by the application.
 *
 *   php tests/fixtures/theme_gallery_screens.php [OUTDIR] [--only=light]
 *
 * The driver starts "php -S" with this file as router and hands capture and
 * comparison to tests/fixtures/theme_gallery_capture.py (Playwright, true
 * viewport emulation: the script refuses to measure when innerWidth differs from
 * the requested width). Needs: python3 with playwright, Pillow and numpy.
 * Local only: gallery, CSS, fonts and images come from this checkout on
 * 127.0.0.1; no network, no database, no customer data.
 *
 * Router (PHP_SAPI === 'cli-server'):
 *   /ref/    frozen pre-DM-1 stylesheet (tests/fixtures/theme_gallery_reference.css)
 *   /new/    current public/assets/app.css (light theme)
 *   /dark/   current app.css, page served with data-theme="dark" on <html>
 *   /darknp/ like /dark/, but the stylesheet has its DM-2 "@media print" groups
 *            removed in memory (proves the print groups do not affect the screen)
 *   pages: / (gallery), /login.html, /paper.html (the gallery's document-preview
 *          section alone), /theme.css, /fonts/*.woff2, /img/brand/*.svg
 * Exit code: the capture script's (0 = every check passed).
 */

$root = dirname(__DIR__, 2);

/** Removes every "@media print" group from the DM-2 block, in memory only. */
function theme_gallery_strip_print(string $css): string
{
    $begin = strpos($css, '/* 1.7.0 DM-2 dark theme: BEGIN.');
    if ($begin === false) {
        return $css;
    }
    while (($at = strpos($css, '@media print', $begin)) !== false) {
        $depth = 0;
        $len = strlen($css);
        $end = -1;
        for ($i = $at; $i < $len; $i++) {
            if ($css[$i] === '{') {
                $depth++;
            } elseif ($css[$i] === '}' && --$depth === 0) {
                $end = $i + 1;
                break;
            }
        }
        if ($end < 0) {
            return $css;
        }
        if (($css[$end] ?? '') === "\n") {
            $end++;
        }
        $css = substr($css, 0, $at) . substr($css, $end);
    }
    return $css;
}

if (PHP_SAPI === 'cli-server') {
    $path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if (!preg_match('#^/(ref|new|dark|darknp)(/.*)?$#', $path, $m)) {
        http_response_code(404);
        return true;
    }
    $mode = $m[1];
    $rest = $m[2] ?? '/';
    $out = static function (string $body, string $type): bool {
        header('Content-Type: ' . $type);
        header('Cache-Control: no-store');
        echo $body;
        return true;
    };
    $file = static function (string $name) use ($root): string {
        $data = @file_get_contents($root . '/' . $name);
        return $data === false ? '' : $data;
    };
    $page = static function (string $html) use ($mode): string {
        if ($mode === 'dark' || $mode === 'darknp') {
            $html = preg_replace('/<html lang="en">/', '<html lang="en" data-theme="dark">', $html, 1) ?? $html;
        }
        return $html;
    };
    if ($rest === '/' || $rest === '/index.html') {
        return $out($page($file('tests/fixtures/theme_gallery.html')), 'text/html; charset=utf-8');
    }
    if ($rest === '/login.html') {
        return $out($page($file('tests/fixtures/theme_gallery_login.html')), 'text/html; charset=utf-8');
    }
    if ($rest === '/paper.html') {
        $gallery = $file('tests/fixtures/theme_gallery.html');
        if (!preg_match('#<section class="card" id="x-docs">.*?</section>#s', $gallery, $sec)) {
            http_response_code(500);
            return true;
        }
        $head = explode('<body>', $gallery, 2)[0];
        $html = $head . '<body><div class="app-shell"><main id="main">' . $sec[0] . '</main></div></body></html>' . "\n";
        return $out($page($html), 'text/html; charset=utf-8');
    }
    if ($rest === '/theme.css') {
        $css = $mode === 'ref' ? $file('tests/fixtures/theme_gallery_reference.css') : $file('public/assets/app.css');
        if ($mode === 'darknp') {
            $css = theme_gallery_strip_print($css);
        }
        return $out($css, 'text/css; charset=utf-8');
    }
    if (preg_match('#^/fonts/([A-Za-z0-9-]+\.woff2)$#', $rest, $f)) {
        return $out($file('public/assets/fonts/' . $f[1]), 'font/woff2');
    }
    if (preg_match('#^/img/brand/([a-z0-9-]+\.svg)$#', $rest, $f)) {
        return $out($file('public/assets/img/brand/' . $f[1]), 'image/svg+xml');
    }
    http_response_code(404);
    return true;
}

$args = array_slice($argv, 1);
$only = '';
$outDir = sys_get_temp_dir() . '/theme_screens';
foreach ($args as $arg) {
    if (str_starts_with($arg, '--only=')) {
        $only = substr($arg, 7);
    } else {
        $outDir = $arg;
    }
}
if (!is_dir($outDir) && !mkdir($outDir, 0775, true)) {
    fwrite(STDERR, "cannot create $outDir\n");
    exit(2);
}
$port = 18000 + random_int(0, 999);
$server = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, __FILE__],
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes,
    $root
);
if (!is_resource($server)) {
    fwrite(STDERR, "cannot start php -S\n");
    exit(2);
}
register_shutdown_function(static function () use ($server): void {
    proc_terminate($server);
    proc_close($server);
});
for ($i = 0; $i < 50 && @file_get_contents('http://127.0.0.1:' . $port . '/ref/theme.css') === false; $i++) {
    usleep(100000);
}
$cmd = ['python3', '-I', __DIR__ . '/theme_gallery_capture.py', 'http://127.0.0.1:' . $port, $outDir];
if ($only !== '') {
    $cmd[] = '--only=' . $only;
}
$proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $p2, $root);
if (!is_resource($proc)) {
    fwrite(STDERR, "cannot start the capture script\n");
    exit(2);
}
$code = proc_close($proc);
exit($code);
