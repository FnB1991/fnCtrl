<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// v1.2.7-pl22: SVG logos are no longer accepted at all (the regex sanitizer was replaced by a PNG/JPEG allowlist).
// Already stored SVG logos are still served by image.php inside a sandboxed CSP.
$root = dirname(__DIR__);
$source = (string)file_get_contents($root.'/app/views/settings.php');
$image = (string)file_get_contents($root.'/public/image.php');
$fail = 0;
$c = function (string $n, bool $ok) use (&$fail) {
    echo ($ok ? 'PASS' : 'FAIL')." $n\n";
    if (!$ok) {
        $fail++;
    }
};
$c('logo allowlist is PNG/JPEG only', src_has($source, "\$ext=['image/png'=>'png','image/jpeg'=>'jpg'][\$mime]??null") && !str_contains($source, "'image/svg+xml'=>'svg'"));
$c('file picker offers PNG/JPEG only', src_has($source, 'accept="image/png,image/jpeg">'));
$c('old SVG regex sanitizer removed', !str_contains($source, '<foreignObject'));
$c('existing SVG logos still served sandboxed', src_has($image, "default-src 'none'") && src_has($image, 'sandbox'));
exit($fail === 0 ? 0 : 1);
