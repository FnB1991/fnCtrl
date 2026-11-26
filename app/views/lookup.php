<?php
declare(strict_types=1);
// 2026-11-26: generic "find by scan" — point the phone camera at a pallet label (or type the pallet/shipment
// code) and jump straight to that shipment's detail page. Unlike loading-scan.php this does not require the
// shipment to be pending loading, records nothing, and never writes to pallets/scan_events: it is pure lookup,
// available to anyone who can already view shipments.
$u=require_perm('shipments.view');
// Non-JS / form fallback: a typed code submitted as a plain GET (no JS) resolves and redirects server-side,
// the exact same read-only resolution the JS version posts to lookup-scan-api.
$lookupRaw=trim((string)($_GET['code']??''));
if($lookupRaw!==''){
    $foundSh=null;
    $parsed=pallet_scan_parse($lookupRaw);
    if($parsed!==null){
        $pq=db()->prepare('SELECT sh FROM pallets WHERE code=?');$pq->execute([$parsed['code']]);
        $foundSh=$pq->fetchColumn()?:null;
    }
    if($foundSh===null){
        $shCandidate=strtoupper($lookupRaw);
        if(preg_match('/^[A-Z0-9]{3,24}$/',$shCandidate)){
            $sq=db()->prepare('SELECT sh FROM shipments WHERE sh=?');$sq->execute([$shCandidate]);
            $foundSh=$sq->fetchColumn()?:null;
        }
    }
    if($foundSh!==null){redirect(app_url('detail',['sh'=>$foundSh]));}
    flash('error',t('lookup_not_found'));
}
page_header(t('lookup_title'));
?>
<section class="card scan-page" id="lookup-page" data-api="<?=h(app_url('lookup-scan-api'))?>"
 data-msg-camera-denied="<?=h(t('scan_camera_denied'))?>" data-msg-camera-unavailable="<?=h(t('scan_camera_unavailable'))?>"
 data-msg-network="<?=h(t('scan_network_error'))?>" data-msg-not-found="<?=h(t('lookup_not_found'))?>" data-msg-invalid="<?=h(t('scan_invalid'))?>"
 data-msg-looking="<?=h(t('lookup_looking'))?>" data-msg-ready="<?=h(t('lookup_ready'))?>" data-detail-url="<?=h(app_url('detail'))?>">
 <?=csrf_field()?>
 <div id="lookup-status" class="scan-status" role="status" aria-live="assertive"><?=h(t('lookup_ready'))?></div>
 <div class="scan-camera">
  <div class="scan-viewport"><video id="lookup-video" playsinline muted hidden></video>
  <div class="scan-flash" id="lookup-flash" aria-hidden="true"><b></b><span></span></div></div>
  <div class="scan-live" id="lookup-live" hidden><?=h(t('scan_looking'))?></div>
  <canvas id="lookup-canvas" hidden></canvas>
  <button type="button" class="primary scan-start" id="lookup-start"><?=h(t('scan_start_camera'))?></button>
  <button type="button" class="btn-secondary scan-stop" id="lookup-stop" hidden><?=h(t('scan_stop_camera'))?></button>
 </div>
 <form id="lookup-manual" class="scan-manual" method="get" action="index.php" autocomplete="off">
  <input type="hidden" name="p" value="lookup">
  <label><?=h(t('lookup_manual_label'))?><input id="lookup-manual-input" name="code" inputmode="text" autocapitalize="characters" spellcheck="false" placeholder="SH2611 / SH2611-P03"></label>
  <button type="submit" class="btn-secondary"><?=h(t('lookup_manual_go'))?></button>
 </form>
</section>
<script src="<?=h(asset_url('assets/vendor/jsQR.js'))?>"></script>
<script src="<?=h(asset_url('assets/lookup-scan.js'))?>"></script>
<?php page_footer();?>
