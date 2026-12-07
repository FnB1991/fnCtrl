<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
// 2.3.0 security phase 3 and privacy: S1/F-12 privacy statement, S2 per-user recent searches, S3 session pruning,
// F-10 licence check from cron, F-15 pinned CI actions, F-16 bundled library inventory.
$root = dirname(__DIR__);
$fail = 0;
function check(string $name, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL')." $name\n";
    if (!$ok) {
        $fail++;
    }
}
$read = fn (string $p) => (string)file_get_contents("$root/$p");
// S1/F-12
$priv = $read('public/privacy.php');
foreach (['privacy_licence_h','privacy_legal_h','privacy_retention_h','privacy_services_cloudflare'] as $k) {
    check("privacy page shows $k", src_has($priv, "'$k'"));
}
foreach (['en','pt','nl'] as $l) {
    $L = require "$root/lang/$l.php";
    $miss = array_filter(['privacy_licence_h','privacy_licence','privacy_legal_h','privacy_legal','privacy_retention_h','privacy_retention','privacy_services_cloudflare','privacy_authority_default','privacy_authority_label','privacy_authority_help'], fn ($k) => empty($L[$k]));
    check("$l has the privacy texts", !$miss);
    check("$l privacy_rights names the authority", src_has((string)($L['privacy_rights'] ?? ''), '{authority}'));
    check("$l retention text has {days}", src_has((string)($L['privacy_retention'] ?? ''), '{days}'));
}
check('supervisory authority is a setting', src_has($read('app/views/settings.php'), "'privacy_authority'") && src_has($read('app/views/settings.php'), 'name="privacy_authority"'));
// S2
$js = $read('public/assets/app.js');
$render = $read('app/core/render.php');
check('recent searches use a per-user key', src_has($js, "'fnctrl_recent_searches_'+(document.body.dataset.searchKey||'anon')") && src_has($render, "data-search-key=\"'.h(substr(hash_hmac('sha256','recent-searches|'"));
check('recent searches are removed at sign-out, legacy shared key dropped', src_has($js, "k.startsWith('fnctrl_recent_searches')") && src_has($js, "localStorage.removeItem('fnctrl_recent_searches')"));
// S3
$help = $read('app/core/helpers.php');
check('unused sessions are pruned after 2 days', src_has($help, 'DELETE FROM user_sessions WHERE last_seen_at < UTC_TIMESTAMP() - INTERVAL 2 DAY'));
check('old backups are pruned by housekeeping', src_has($help, 'backup_prune(dirname(__DIR__, 2) . \'/storage/backups\', backup_retention_days())'));
// F-10
check('pages skip the licence call while cron runs', src_has($read('app/core/license_online.php'), "if ((int)setting('license_online_cron_at', '0') > time() - 900) return;") && src_has($read('bin/fncontrol-license-check.php'), "save_setting('license_online_cron_at', (string)time())"));
// F-15
$ci = $read('.github/workflows/ci.yml');
preg_match_all('/uses:\s*(\S+)/', $ci, $m);
check('every CI action is pinned to a full commit SHA', $m[1] !== [] && !array_filter($m[1], fn ($u) => !preg_match('/@[0-9a-f]{40}$/', $u)));
check('Dependabot keeps the actions up to date', src_has($read('.github/dependabot.yml'), 'package-ecosystem: github-actions'));
// F-16
$out = [];
exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg("$root/bin/fncontrol-third-party.php").' 2>&1', $out, $code);
check('bundled third-party files match third_party.json', $code === 0);
$inv = json_decode($read('third_party.json'), true);
check('inventory lists FPDF, PHP QR Code, jsQR and Inter', array_column($inv['components'] ?? [], 'name') === ['FPDF','PHP QR Code','jsQR','Inter']);
check('CI runs the inventory check',src_has($ci,'php bin/fncontrol-third-party.php'));
exit($fail ? 1 : 0);
