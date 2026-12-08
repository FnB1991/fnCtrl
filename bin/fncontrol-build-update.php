<?php

declare(strict_types=1);
require_once dirname(__DIR__) . '/app/core/typed.php';
/*
 * fnControl update package builder (2.0). Run it on YOUR computer from a clean checkout of the release commit.
 *
 *   php bin/fncontrol-build-update.php <base-tree> <release-tree> <out.zip>
 *
 * <base-tree>     the exact tree the installation is supposed to run (for example a clean export of the previous
 *                 release commit). Its VERSION is the one the package "requires".
 * <release-tree>  the tree to ship (for example a clean export of the new release commit). Its VERSION is the new version.
 * <out.zip>       the unsigned package. Sign it afterwards with bin/fncontrol-update-sign.php sign.
 *
 * The manifest is format 2: "base" lists the SHA-256 of EVERY file of <base-tree>. The server refuses the package
 * unless each of those files is present with exactly that hash (A-03), so a change made on the server to any file
 * of the release is caught, even in a file the package does not touch.
 * Runtime data (storage/, config.php, .git/) is never part of a package.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("Not found\n");
}
if (!class_exists(ZipArchive::class)) {
    fwrite(STDERR, "The PHP zip extension is required.\n");
    exit(2);
}

$args = array_slice($argv ?? [], 1);
if (count($args) !== 3) {
    fwrite(STDERR, "Usage: php bin/fncontrol-build-update.php <base-tree> <release-tree> <out.zip>\n");
    exit(2);
}
[$baseDir, $newDir, $out] = array_map(static fn (string $p): string => rtrim($p, '/'), $args);

const FN_BUILD_VERSION_RE = '/^\d+\.\d+\.\d+(?:-[A-Za-z0-9.-]+)?$/';

/** @return array<string,string> relative path => SHA-256 */
function fn_build_tree(string $root): array
{
    $root = realpath($root) ?: '';
    if ($root === '' || !is_dir($root)) {
        fwrite(STDERR, "Not a directory: $root\n");
        exit(3);
    }
    $skip = ['.git/', 'storage/', 'config.php', 'app/Lib/QR/cache/'];
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    /** @var SplFileInfo $file */
    foreach ($it as $file) {
        if (!$file->isFile() || $file->isLink()) {
            continue;
        }
        $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        $skipped = false;
        foreach ($skip as $prefix) {
            if ($rel === rtrim($prefix, '/') || str_starts_with($rel, $prefix)) {
                $skipped = true;
                break;
            }
        }
        if ($skipped || str_starts_with(basename($rel), '.DS_Store')) {
            continue;
        }
        $hash = hash_file('sha256', $file->getPathname());
        if ($hash === false) {
            fwrite(STDERR, "Cannot read $rel\n");
            exit(3);
        }
        $out[$rel] = $hash;
    }
    ksort($out);
    return $out;
}

function fn_build_version(string $root): string
{
    $v = trim((string)@file_get_contents($root . '/VERSION'));
    if (!preg_match(FN_BUILD_VERSION_RE, $v)) {
        fwrite(STDERR, "VERSION in $root is missing or invalid.\n");
        exit(3);
    }
    return $v;
}

/**
 * Best-effort: if <root> is a git working tree, returns its exact commit and whether it has uncommitted changes.
 * Returns null when git is unavailable or <root> is not a git tree (e.g. a tree exported without .git/) — the
 * package still builds, it just ships without this metadata. Two commits can carry the same VERSION (a version was
 * bumped before the release commit was finalised); recording the exact commit removes that ambiguity.
 * @return array<mixed>
 */
function fn_build_git_info(string $root): ?array
{
    $dir = escapeshellarg($root);
    exec("git -C $dir rev-parse --is-inside-work-tree 2>/dev/null", $o, $rc);
    if ($rc !== 0 || trim(implode('', $o)) !== 'true') {
        return null;
    }
    $commit = trim((string)shell_exec("git -C $dir rev-parse HEAD 2>/dev/null"));
    if (!preg_match('/^[0-9a-f]{40}$/', $commit)) {
        return null;
    }
    $dirty = trim((string)shell_exec("git -C $dir status --porcelain 2>/dev/null")) !== '';
    return ['commit' => $commit, 'dirty' => $dirty];
}

$requires = fn_build_version($baseDir);
$version = fn_build_version($newDir);
if (version_compare($version, $requires, '<=')) {
    fwrite(STDERR, "The release version ($version) must be higher than the base version ($requires).\n");
    exit(3);
}

$base = fn_build_tree($baseDir);
$new = fn_build_tree($newDir);

$baseGit = fn_build_git_info($baseDir);
$releaseGit = fn_build_git_info($newDir);
if ($baseGit !== null && $baseGit['dirty']) {
    fwrite(STDERR, "WARNING: base-tree ($baseDir) has uncommitted git changes — the recorded commit will not exactly match its contents.\n");
}
if ($releaseGit !== null && $releaseGit['dirty']) {
    fwrite(STDERR, "WARNING: release-tree ($newDir) has uncommitted git changes — the recorded commit will not exactly match its contents.\n");
}

$files = [];
$base_hashes = $base;
$delete = [];
$migrations = [];
foreach ($new as $path => $sha) {
    if (!array_key_exists($path, $base)) {
        $files[] = ['path' => $path, 'sha256' => $sha];
        if (str_starts_with($path, 'sql/migrations/') && str_ends_with($path, '.sql')) {
            $migrations[] = basename($path);
        }
        continue;
    }
    if ($base[$path] !== $sha) {
        $files[] = ['path' => $path, 'sha256' => $sha];
    }
}
foreach ($base as $path => $sha) {
    if (!array_key_exists($path, $new)) {
        $delete[] = $path;
    }
}
sort($migrations);

$manifest = [
    'app' => 'fnControl',
    'version' => $version,
    'requires' => $requires,
    'format' => 2,
    'files' => $files,
    'delete' => $delete,
    'migrations' => $migrations,
    'base' => $base_hashes,
];
if ($baseGit !== null || $releaseGit !== null) {
    // Informational only — nothing in update_check_base() or the apply path reads this. It exists so a future
    // mismatch (e.g. two commits sharing one VERSION) can be traced back to the exact commits a package was built
    // from, instead of re-deriving them from file hashes by hand.
    $manifest['source'] = [
        'base_commit' => $baseGit['commit'] ?? null,
        'release_commit' => $releaseGit['commit'] ?? null,
    ];
}
$json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
if ($json === false) {
    fwrite(STDERR, "Cannot encode the manifest.\n");
    exit(3);
}

if (is_file($out)) {
    fwrite(STDERR, "Refusing to overwrite existing file: $out\n");
    exit(3);
}
$z = new ZipArchive();
if ($z->open($out, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
    fwrite(STDERR, "Cannot create $out\n");
    exit(3);
}
$z->addFromString('manifest.json', $json . "\n");
foreach ($files as $f) {
    if (!$z->addFile(realpath($newDir) . '/' . $f['path'], $f['path'])) {
        fwrite(STDERR, "Cannot add {$f['path']}\n");
        exit(3);
    }
}
if (!$z->close()) {
    fwrite(STDERR, "Cannot write $out\n");
    exit(3);
}

echo "Built $out\n";
echo "  requires $requires -> version $version\n";
echo "  files: " . count($files) . ", deleted: " . count($delete) . ", migrations: " . count($migrations) . "\n";
echo "  base files declared: " . count($base_hashes) . "\n";
if (isset($manifest['source'])) {
    echo "  source: base=" . (($manifest['source']['base_commit'] !== null) ? substr(to_str($manifest['source']['base_commit']), 0, 12) : 'unknown')
        . " release=" . (($manifest['source']['release_commit'] !== null) ? substr(to_str($manifest['source']['release_commit']), 0, 12) : 'unknown') . "\n";
}
echo "Next: php bin/fncontrol-update-sign.php sign $out <secret-key-file>\n";
exit(0);
