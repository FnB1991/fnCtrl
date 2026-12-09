<?php
declare(strict_types=1);
$u = require_login();
/** @var list<array{version:string, date:string|null, items:list<array<string,string>>}> $versions app/data/changelog.php */
$versions = require dirname(__DIR__).'/data/changelog.php';
$isAdmin = ($u['role'] ?? '') === 'admin';
// pl21: each entry groups a version with its patch levels (1.2.7 = 1.2.7, 1.2.7-pl1 … 1.2.7-plN).
$currentVersion = trim((string)@file_get_contents(dirname(__DIR__, 2).'/VERSION'));
$belongsTo = static function (string $installed, string $family): bool {
    if ($family === '1.0.x') {
        return str_starts_with($installed, '1.0.');
    }
    return $installed === $family || str_starts_with($installed, $family.'-');
};
$versionDates = [];
if (function_exists('update_history_file')) {
    $updateLog = json_decode((string)@file_get_contents(update_history_file()), true) ?: [];
    foreach (to_arr($updateLog) as $entry) {
        $entry = to_arr($entry);
        if (($entry['status'] ?? '') !== 'applied') {
            continue;
        }
        $to = trim(to_str($entry['to'] ?? ''));
        $at = trim(to_str($entry['at'] ?? ''));
        if ($to === '' || $at === '' || strtotime($at) === false) {
            continue;
        }
        foreach ($versions as $v) {
            if ($belongsTo($to, to_str($v['version']))) {
                $d = date_text('Y-m-d', $at);
                if (!isset($versionDates[to_str($v['version'])]) || $d > $versionDates[to_str($v['version'])]) {
                    $versionDates[$v['version']] = $d;
                }break;
            }
        } // latest patch level of the version
    }
}
$lang = current_lang();
$typeLabels = ['new' => t('changelog_new'),'improved' => t('changelog_improved'),'fixed' => t('changelog_fixed')];
page_header(t('whats_new'));
?><div class="changelog-list"><?php foreach ($versions as $v):$items = array_values(array_filter($v['items'], fn ($item) => $isAdmin || ($item['audience'] ?? 'user') === 'user'));
    if (!$items) {
        continue;
    }$installed = $belongsTo($currentVersion, to_str($v['version']));?><section class="card changelog-version"><div class="changelog-version-head"><h2><?=h($v['version'])?></h2><?php if ($installed):?><span class="pill success"><?=h(t('installed'))?></span><?php endif;?><?php /* 2.11.x UI-27: the date is the day this install applied the version (updater history). Versions released before
    the install, or installed by hand, have none: no "Date not recorded" on every card, the date only shows when known. */
    if (isset($versionDates[$v['version']])):?><time datetime="<?=h($versionDates[$v['version']])?>"><?=h(date_text('d-m-Y', $versionDates[$v['version']]))?></time><?php endif;?></div><ul><?php foreach ($items as $item):?><li><span class="pill changelog-<?=h($item['type'])?>"><?=h($typeLabels[$item['type']] ?? $item['type'])?></span><span><?=h($item[$lang] ?? $item['en'])?></span></li><?php endforeach;?></ul></section><?php endforeach;?></div><?php page_footer();?>
