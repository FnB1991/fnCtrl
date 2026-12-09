<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/pages/carriers.php';
/**
 * Set up by app/pages/carriers.php (shared request setup, same scope):
 * @var bool $canEdit
 * @var bool $canExport
 * @var string $returnActive
 * @var string $returnHidden
 * @var int $returnPage
 */
$editId = to_int($_GET['edit'] ?? 0);
$editRow = null;
if ($editId) {
    $qedit = db()->prepare('SELECT * FROM carriers WHERE id=?');
    $qedit->execute([$editId]);
    $editRow = $qedit->fetch();
}
$q = '%'.trim(to_str($_GET['q'] ?? '')).'%';
$st = db()->prepare('SELECT * FROM carriers WHERE name LIKE ? OR contact LIKE ? OR phone LIKE ? OR email LIKE ? ORDER BY name');
$st->execute([$q,$q,$q,$q]);
$rows = fetch_rows($st);
page_header(t('carriers'));
?><?php if ($canEdit):?><details class="card add-panel" <?= $editRow ? 'open' : '' ?>><summary class="panel-trigger"><?=h($editRow ? t('edit_carrier') : '＋ '.t('add_carrier'))?></summary><form method="post" action="index.php?p=carriers" class="panel-body"><?=csrf_field()?><?=$returnHidden?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?=$editId?>"><div class="formgrid"><label><?=h(t('name'))?><input name="name" value="<?=h(to_arr($editRow)['name'] ?? '')?>" required></label><?php if ((function_exists('db_column_exists') && db_column_exists('carriers', 'street'))):?><label><?=h(t('carrier_street'))?> <span class="muted">(<?=h(t('optional'))?>)</span><input name="street" maxlength="150" value="<?=h(to_arr($editRow)['street'] ?? '')?>" autocomplete="off"></label><label><?=h(t('carrier_postcode_city'))?> <span class="muted">(<?=h(t('optional'))?>)</span><input name="postcode_city" maxlength="150" value="<?=h(to_arr($editRow)['postcode_city'] ?? '')?>" autocomplete="off"></label><label><?=h(t('carrier_country'))?> <span class="muted">(<?=h(t('optional'))?>)</span><input name="country" data-country-field maxlength="80" value="<?=h(to_arr($editRow)['country'] ?? '')?>" autocomplete="off"></label><p class="muted carrier-address-hint"><?=h(t('carrier_address_hint'))?></p><?php endif;?><label><?=h(t('contact'))?><input name="contact" value="<?=h(to_arr($editRow)['contact'] ?? '')?>"></label><label><?=h(t('phone'))?><input name="phone" value="<?=h(to_arr($editRow)['phone'] ?? '')?>"></label><label><?=h(t('email'))?><input type="email" name="email" value="<?=h(to_arr($editRow)['email'] ?? '')?>"></label><label class="wide"><?=h(t('notes'))?><textarea name="notes"><?=h(to_arr($editRow)['notes'] ?? '')?></textarea></label></div><button class="primary"><?=h(t('save_carrier_btn'))?></button><?php if ($editRow):?><a class="btn" href="<?=h(app_url('carriers'))?>"><?=h(t('cancel_edit'))?></a><?php endif;?></form></details><?php endif;?>
<?php if ($canEdit || $canExport):?><details class="import-export-menu"><summary class="btn btn-secondary"><?=h(t('import_export'))?> ▾</summary><div class="import-export-dropdown"><?php if ($canEdit):?><form method="post" action="index.php?p=carriers" enctype="multipart/form-data"><?=csrf_field()?><?=$returnHidden?><input type="hidden" name="action" value="import"><label><?=h(t('csv_file'))?><input type="file" name="csv" accept=".csv,text/csv" required></label><button><?=h(t('import_csv'))?></button></form><?php endif;?><?php if ($canExport):?><a href="<?=h(app_url('carriers', ['export' => 1]))?>"><?=h(t('export_csv'))?></a><?php endif;?></div></details><?php endif;?>
<form class="searchbar carrier-filters" method="get" action="index.php"><input type="hidden" name="p" value="carriers"><input type="hidden" name="page" value="1"><label><?=h(t('search'))?><input id="carrier-search" name="q" placeholder="<?=h(t('search'))?>" value="<?=h(to_str($_GET['q'] ?? ''))?>"></label><button class="btn-secondary"><?=h(t('search'))?></button></form>
<div class="tablewrap"><table class="grid carriers-table"><caption class="sr-only"><?=h(t('carriers'))?></caption><thead><tr><th><?=h(t('name'))?></th><th><?=h(t('contact'))?></th><th><?=h(t('phone'))?></th><th><?=h(t('email'))?></th><th><?=h(t('notes'))?></th><th><?=h(t('active'))?></th><th><?=h(t('th_actions'))?></th></tr></thead><tbody><?php foreach ($rows as $r):?><tr id="carrier-<?=h(to_str($r['id']))?>"><td title="<?=h($r['name'])?>"><?=h($r['name'])?><?php $addr = implode(' · ', array_filter([to_str(($r['street'] ?? '')),to_str(($r['postcode_city'] ?? '')),country_display_name(to_str(($r['country'] ?? '')))], fn ($x) => trim($x) !== ''));
    if ($addr !== ''):?><small class="muted carrier-address"><?=h($addr)?></small><?php endif;?></td><td title="<?=h($r['contact'])?>"><?=h($r['contact'])?></td><td title="<?=h($r['phone'])?>"><?=h($r['phone'])?></td><td title="<?=h($r['email'])?>"><?=h_wbr($r['email'])?></td><td title="<?=h($r['notes'])?>"><?=h($r['notes'])?></td><td><span class="status-pill <?=(to_int($r['active']) === 1 ? 'active' : 'inactive')?>"><?=h($r['active'] ? t('yes') : t('no'))?></span></td><td><?php if ($canEdit):?><div class="row-actions"><a class="btn btn-secondary btn-sm" href="<?=h(app_url('carriers', ['edit' => $r['id'],'q' => trim(to_str($_GET['q'] ?? '')),'active' => $returnActive,'page' => $returnPage]))?>"><?=h(t('edit_short'))?></a> <details class="row-menu"><summary class="btn btn-secondary btn-sm" aria-label="<?=h(t('more_actions'))?>">⋯</summary><div class="row-menu-dropdown"><form method="post" action="index.php?p=carriers"><?=csrf_field()?><?=$returnHidden?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?=h(to_str($r['id']))?>"><input type="hidden" name="active" value="<?=to_int($r['active']) === 1 ? '0' : '1'?>"><button class="<?=(to_int($r['active']) === 1 ? 'btn-danger' : 'btn-secondary')?>"><?=h(to_int($r['active']) ? t('deactivate_short') : t('activate_short'))?></button></form></div></details></div><?php else:?><?=h(t('view_only'))?><?php endif;?></td></tr><?php endforeach;?></tbody></table></div><?php page_footer();?>
