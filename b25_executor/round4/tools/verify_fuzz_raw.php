<?php
declare(strict_types=1);
// Recount the categories of a raw differential-fuzz file (one JSON line per case, gzip allowed) and re-check the rule:
// a case where the round 2 splitter accepted must be identical in the new one, unless the new one rejects it as an
// administrative command or as dynamic SQL; a case where only the new one accepts must contain CREATE ... TRIGGER ... BEGIN
// (the fuzz itself checks this per statement).
// usage: php verify_fuzz_raw.php differential_fuzz_seedN.jsonl.gz
$h = gzopen($argv[1], 'r');
$count = [];
$bad = 0;
$lines = 0;
while (($line = gzgets($h)) !== false) {
    $c = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    $lines++;
    $count[$c['category']] = ($count[$c['category']] ?? 0) + 1;
    $oldOk = !str_starts_with($c['old'], 'EXC ');
    $newOk = !str_starts_with($c['new'], 'EXC ');
    $ok = match (true) {
        $oldOk && $newOk => $c['old'] === $c['new'],
        $oldOk && !$newOk => str_contains($c['new'], 'administrative command') || str_contains($c['new'], 'indirect execution') || str_contains($c['new'], 'GLOBAL server variable') || str_contains($c['new'], 'mysql system schema') || str_contains($c['new'], 'dynamic SQL'),
        !$oldOk && $newOk => preg_match('/\bCREATE\b.*\bTRIGGER\b.*\bBEGIN\b/is', $c['sql']) === 1,
        default => true,
    };
    if (!$ok || str_starts_with($c['old'], 'CRASH') || str_starts_with($c['new'], 'CRASH')) {
        $bad++;
        echo 'VIOLATION ', $line;
    }
}
ksort($count);
echo json_encode(['cases' => $lines, 'categories' => $count, 'violations' => $bad], JSON_PRETTY_PRINT), "\n";
exit($bad === 0 ? 0 : 1);
