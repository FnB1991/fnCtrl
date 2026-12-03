<?php
declare(strict_types=1);
$u=require_perm('history.view');
$partial=(string)($_GET['partial']??'')==='1';
$sh=trim((string)($_GET['sh']??''));$user=trim((string)($_GET['user']??''));$type=trim((string)($_GET['type']??''));$from=(string)($_GET['from']??'');$to=(string)($_GET['to']??'');
// v2.0.0: "hide session events" quick filter, default on (checkbox + hidden fallback so an unchecked box
// still submits hide_session=0 over GET). Never applied to the per-shipment partial dialog.
$hideSession=!$partial&&(string)($_GET['hide_session']??'1')==='1';
$sql='SELECT * FROM history WHERE 1=1';$args=[];
if($sh!==''){$sql.=' AND sh=?';$args[]=$sh;}
if($user!==''){$sql.=' AND user_login=?';$args[]=$user;}
if($type!==''){$sql.=' AND event_type=?';$args[]=$type;}
if($from!==''){$sql.=' AND DATE(ts)>=?';$args[]=$from;}
if($to!==''){$sql.=' AND DATE(ts)<=?';$args[]=$to;}
if($hideSession){$sessionTypes=history_session_event_types();$sql.=' AND event_type NOT IN ('.implode(',',array_fill(0,count($sessionTypes),'?')).')';array_push($args,...$sessionTypes);}
// v1.9.0: real pagination instead of a silent LIMIT 1000 cutoff. The partial view (embedded in the
// per-shipment history dialog, see shipments.php) stays scoped to one SH and keeps a simple cap --
// it is never going to approach page-worthy volume and doesn't need pagination UI.
if($partial){
    $sql.=' ORDER BY ts DESC,id DESC LIMIT 1000';$st=db()->prepare($sql);$st->execute($args);$rows=$st->fetchAll(PDO::FETCH_ASSOC);
    $totalRows=count($rows);$totalPages=1;$pageNumber=1;
}else{
    $countSt=db()->prepare('SELECT COUNT(*) FROM ('.$sql.') AS filtered_history');$countSt->execute($args);$totalRows=(int)$countSt->fetchColumn();
    $perPage=50;$totalPages=max(1,(int)ceil($totalRows/$perPage));
    $pageNumber=max(1,(int)($_GET['page']??1));$pageNumber=min($pageNumber,$totalPages);
    $historyPaginationParams=['sh'=>$sh,'user'=>$user,'type'=>$type,'from'=>$from,'to'=>$to];
    $historyPaginationParams['hide_session']=$hideSession?'1':'0';
    $sql.=' ORDER BY ts DESC,id DESC LIMIT '.$perPage.' OFFSET '.(($pageNumber-1)*$perPage);
    $st=db()->prepare($sql);$st->execute($args);$rows=$st->fetchAll(PDO::FETCH_ASSOC);
}

function history_mask_value(?string $value): string {
    if($value===null||$value==='')return '—';
    $decoded=json_decode($value,true);
    if(!is_array($decoded))return app_relative_path_text($value);
    $sensitive=['street','address','postcode_city','postal_code','email','phone','recipient_address'];
    $walk=function(&$node)use(&$walk,$sensitive){if(!is_array($node))return;foreach($node as $k=>&$v){if(in_array(strtolower((string)$k),$sensitive,true))$v='[masked]';elseif(is_array($v))$walk($v);}unset($v);};
    $walk($decoded);
    return app_relative_path_text(json_encode($decoded,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?:'[masked]');
}
function history_mask_ip(?string $ip): string {
    if(!$ip)return '—';
    if(filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4))return preg_replace('/\.\d+$/','.xxx',$ip)??$ip;
    if(filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV6))return substr($ip,0,strrpos($ip,':')+1).'…';
    return '—';
}
// v2.0.0: event categories for the timeline's visual hierarchy (colour + icon) and the "hide session
// events" quick filter. Anything not listed as session/system falls back to "operational" -- the
// day-to-day shipment/customer/carrier events that make up most of the log.
function history_session_event_types(): array {
    return ['Login','Login locked','Login blocked','Login attempts unblocked','Logout','Session expired','2FA enabled','2FA disabled','Trusted device removed','All trusted devices removed','Password changed','Password reset','Temporary password generated'];
}
function history_system_event_types(): array {
    return ['Settings changed','User created','Protected user added','Protected user removed','User deleted','User profile updated','User permissions changed','Role created','Role renamed','Role deleted','Role permissions changed','Maintenance enabled','Maintenance disabled','User status changed','User role changed','System update started','System update applied','System update migration_failed','System update failed','System update rolled back','System update maintenance_disabled'];
}
function history_event_category(string $event): string {
    if(in_array($event,history_session_event_types(),true))return 'session';
    if(in_array($event,history_system_event_types(),true))return 'system';
    return 'operational';
}
function history_event_label(string $event): string {
    $map=['Login'=>'event_login','Login locked'=>'event_login_locked','Login blocked'=>'event_login_blocked','Login attempts unblocked'=>'event_login_unblocked','Logout'=>'event_logout','Session expired'=>'event_session_expired','CMR created'=>'event_cmr_created','Correction'=>'event_correction','Planned transport updated'=>'event_planned_transport_updated','SH Manual Created'=>'event_sh_manual_created','Shipment cancelled'=>'event_shipment_cancelled','Shipment loaded'=>'event_shipment_loaded','Settings changed'=>'event_settings_changed','User created'=>'event_user_created','Protected user added'=>'event_protected_user_added','Protected user removed'=>'event_protected_user_removed','User deleted'=>'event_user_deleted','User profile updated'=>'event_user_profile_updated','User permissions changed'=>'event_user_permissions_changed','Temporary password generated'=>'event_temporary_password_generated','Role created'=>'event_role_created','Role renamed'=>'event_role_renamed','Role deleted'=>'event_role_deleted','Role permissions changed'=>'event_role_permissions_changed','Maintenance enabled'=>'event_maintenance_enabled','Maintenance disabled'=>'event_maintenance_disabled','User status changed'=>'event_user_status_changed','User role changed'=>'event_user_role_changed','Password reset'=>'event_password_reset','Customer created'=>'event_customer_created','Customer updated'=>'event_customer_updated','Carrier created'=>'event_carrier_created','Carrier updated'=>'event_carrier_updated','Carrier active changed'=>'event_carrier_active_changed','Customer active changed'=>'event_customer_active_changed','Carriers imported'=>'event_carriers_imported','Customers imported'=>'event_customers_imported','CMR PDF prepared'=>'event_cmr_pdf_prepared','Labels generated'=>'event_labels_generated','Loaded'=>'event_loaded','2FA enabled'=>'event_2fa_enabled','2FA disabled'=>'event_2fa_disabled','Trusted device removed'=>'event_trusted_device_removed','All trusted devices removed'=>'event_all_trusted_devices_removed','Customer address normalized'=>'event_customer_address_normalized','Customer verification failed'=>'event_customer_verification_failed','System update started'=>'event_system_update_started','System update applied'=>'event_system_update_applied','System update migration_failed'=>'event_system_update_migration_failed','System update failed'=>'event_system_update_failed','System update rolled back'=>'event_system_update_rolled_back','System update maintenance_disabled'=>'event_system_update_maintenance_disabled','Loading reverted'=>'event_loading_reverted','Password changed'=>'event_password_changed','Cancelled'=>'event_cancelled','Cancelled After Loading'=>'event_cancelled_after_loading','Reprint requested'=>'event_reprint_requested'];
    $key=$map[$event]??'';
    return $key!==''?t($key):$event;
}
function history_value_text(string $key,mixed $value): string {
    if($key==='active')return ($value===null||$value==='')?'—':((int)$value===1?'Active':'Inactive');
    if($key==='ctn')return qty_label((int)($value??0));
    if(in_array($key,['loaded_carrier','planned_carrier'],true)&&trim((string)$value)==='')return t('to_define');
    if($value===null||$value==='')return '—';
    // v2.2.3: CMR date and planned pickup date as dd-mm-yyyy. Since 2.2.0 this check sat in history_mask_value(), which
    // has no $key: every History row logged an "undefined variable" warning and the dates were never formatted.
    if(in_array($key,['cmr_date','planned_pickup_date'],true)&&is_string($value)&&preg_match('/^\d{4}-\d{2}-\d{2}$/',$value))return date('d-m-Y',(int)strtotime($value));
    if(in_array($key,['cmr_status','loading_status'],true)){
        $statusKey='status_'.strtolower((string)$value);
        return t($statusKey);
    }
    if(is_bool($value))return $value?'Yes':'No';
    if(is_scalar($value))return (string)$value;
    return '—';
}
function history_timeline_changes(array $r): array {
    // v1.3.0-pl9: add_history() stores scalar values as plain text ("Printed"), which json_decode() turns into null;
    // keep the plain text so status changes (cancel, loading reverted) show up in the timeline (found by PHPStan level 4).
    $rawBefore=(string)($r['previous_value']??'');$rawAfter=(string)($r['new_value']??'');
    $before=json_decode($rawBefore,true);if($before===null&&$rawBefore!==''&&$rawBefore!=='null')$before=$rawBefore;
    $after=json_decode($rawAfter,true);if($after===null&&$rawAfter!==''&&$rawAfter!=='null')$after=$rawAfter;
    $fieldKeys=['pallets'=>'field_pallets','ctn'=>'field_quantity','loaded_carrier'=>'field_carrier','planned_carrier'=>'field_planned_carrier','planned_pickup_date'=>'field_planned_pickup_date','planned_driver_name'=>'field_planned_driver_name','planned_truck_plate'=>'field_planned_truck_plate','planned_trailer_plate'=>'field_planned_trailer_plate','cmr_date'=>'field_cmr_date','truck_plate'=>'field_truck_plate','load_notes'=>'field_load_notes','company'=>'field_company','street'=>'field_street','postcode_city'=>'field_postcode_city','country'=>'field_country','country_iso'=>'field_iso','vat_number'=>'vat_number','active'=>'active','name'=>'name','contact'=>'contact','phone'=>'phone','email'=>'email','notes'=>'notes','goods'=>'field_goods','gross_kg'=>'field_gross_kg','loading_status'=>'loading_status','cmr_status'=>'cmr_status'];
    $changes=[];
    $b=is_array($before)?($before['shipment']??$before):[];if(!is_array($b))$b=[];
    $a=is_array($after)?($after['shipment']??$after):[];if(!is_array($a))$a=[];
    if(is_array($before)||is_array($after)){
        foreach($fieldKeys as $key=>$labelKey){
            if(!array_key_exists($key,$b)&&!array_key_exists($key,$a)&&!($key==='loaded_carrier'&&array_key_exists('planned_carrier',$b)))continue;
            if($key==='planned_carrier'&&array_key_exists('loaded_carrier',$a)&&!array_key_exists('planned_carrier',$a))continue;
            // v2.2.0: a correction's "before" is the whole shipment row, so these keys are compared only when the "after"
            // snapshot carries them too (entries written before 2.2.0 do not, and must not show a change to "—")
            if(in_array($key,['cmr_date','planned_pickup_date','planned_driver_name','planned_truck_plate','planned_trailer_plate'],true)&&!array_key_exists($key,$a))continue;
            $bv=$b[$key]??(($key==='loaded_carrier')?($b['planned_carrier']??null):null);$av=$a[$key]??null;
            if($bv===$av||($bv===null&&$av===null)||($bv===null&&$av===''))continue;
            $changes[]=t($labelKey).': '.history_value_text($key,$bv).' → '.history_value_text($key,$av);
        }
    }elseif($before!==null||$after!==null){
        $event=(string)($r['event_type']??'');
        if(str_contains($event,'Cancel'))$changes[]=t('status').': '.history_value_text('cmr_status',$before).' → '.history_value_text('cmr_status',$after);
        elseif($event==='Loading reverted')$changes[]=t('loading_status').': '.history_value_text('loading_status',$before).' → '.history_value_text('loading_status',$after);
    }
    $details=trim((string)($r['details']??''));
    if($details==='Loading registered'||str_starts_with($details,'Loading registered;'))$changes[]=t('history_loading_registered');
    if(($r['event_type']??'')==='Customer verification failed'){if(str_contains($details,'OSM'))$changes[]=t('history_verification_osm_failed');elseif(str_contains($details,'VIES'))$changes[]=t('history_verification_vies_failed');else $changes[]=t('history_verification_transport_failed');}
    if(preg_match('/\\[responsibility:([a-z0-9._-]+)\\|recorded:([a-z0-9._-]+)\\]/i',$details,$responsibilityMatch))$changes[]=t('history_responsibility_detail',['responsible'=>$responsibilityMatch[1],'recorded_by'=>$responsibilityMatch[2]]);
    if(preg_match('/(?:^|;\s*)Reason:\s*(.+)$/u',$details,$m))$changes[]=t('history_reason').': '.trim($m[1]);
    elseif(in_array((string)($r['event_type']??''),['Cancelled','Cancelled After Loading','Reprint requested'],true)&&$details!==''&&!in_array($details,['Loading registered'],true))$changes[]=t('history_reason').': '.$details;
    if(!$changes&&is_array($after)&&isset($after['kind']))$changes[]=t('history_reason').': '.(string)($r['details']??'');
    return array_map('app_relative_path_text',$changes);
}
function history_technical_details(array $r): array {
    return [
        'timestamp'=>fmt_local((string)$r['ts']),'event_id'=>(string)$r['event_id'],'user'=>(string)$r['user_login'],'sh'=>(string)($r['sh']??'—'),
        'event'=>(string)$r['event_type'],'before'=>history_mask_value($r['previous_value']??null),'after'=>history_mask_value($r['new_value']??null),
        'revision'=>(string)($r['revision']??'—'),'source'=>app_relative_path_text((string)($r['source']??'—')),'details'=>history_mask_value(function_exists('history_display_details')?history_display_details((string)($r['details']??'')):(string)($r['details']??'')),'ip'=>history_mask_ip($r['ip_address']??null)
    ];
}
if(!$partial)page_header(t('admin_history'));
?>
<?php if(!$partial):?>
<form class="searchbar history-filters" method="get" action="index.php"><input type="hidden" name="p" value="history"><label><?=h('SH')?><input name="sh" value="<?=h($sh)?>"></label><label><?=h(t('th_user'))?><input name="user" value="<?=h($user)?>"></label><label><?=h(t('th_event'))?><input name="type" value="<?=h($type)?>"></label><label><?=h(t('from_date'))?><input type="date" name="from" value="<?=h($from)?>"></label><label><?=h(t('to_date'))?><input type="date" name="to" value="<?=h($to)?>"></label><label class="history-hide-session-check"><input type="hidden" name="hide_session" value="0"><input type="checkbox" name="hide_session" value="1" <?=$hideSession?'checked':''?>> <?=h(t('history_hide_session'))?></label><button><?=h(t('filter'))?></button></form>
<?php endif;?>
<section class="history-timeline" aria-label="<?=h(t('history'))?>">
<?php foreach($rows as $r):$changes=history_timeline_changes($r);$cat=history_event_category((string)$r['event_type']);$catIcon=['session'=>'key','system'=>'settings','operational'=>'package'][$cat];?><article class="history-event history-cat-<?=h($cat)?>">
 <header><span class="history-cat-icon" title="<?=h(t('history_cat_'.$cat))?>" aria-hidden="true"><?=nav_icon($catIcon)?></span><time datetime="<?=h(date('c',strtotime((string)$r['ts'].' UTC')))?>"><?=h(fmt_local($r['ts']))?></time><span>·</span><span><?=h($r['user_login'])?></span><span>·</span><strong><?=h(history_event_label((string)$r['event_type']))?></strong><?php if(!$partial&&$r['sh']):?><a class="history-sh" href="<?=h(app_url('detail',['sh'=>$r['sh']]))?>"><?=h($r['sh'])?></a><?php endif;?></header>
 <?php if($changes):?><ul><?php foreach($changes as $change):?><li><?=h($change)?></li><?php endforeach;?></ul><?php endif;?>
</article><?php endforeach;?>
<?php if(!$rows):?><p class="muted"><?=h(t('no_records'))?></p><?php endif;?>
</section>
<?php if(!$partial&&$totalPages>1):?><nav class="pagination" aria-label="<?=h(t('pagination'))?>"><span><?=h(t('page_number'))?> <?=$pageNumber?> / <?=$totalPages?> · <?=$totalRows?> <?=h(t('records'))?></span><div><?php if($pageNumber>1):?><a class="btn btn-secondary btn-sm" href="<?=h(app_url('history',array_merge($historyPaginationParams,['page'=>1])))?>">«</a><a class="btn btn-secondary btn-sm" href="<?=h(app_url('history',array_merge($historyPaginationParams,['page'=>$pageNumber-1])))?>">‹</a><?php endif;?><?php for($p=max(1,$pageNumber-2);$p<=min($totalPages,$pageNumber+2);$p++):?><a class="btn <?=$p===$pageNumber?'primary':'btn-secondary'?> btn-sm" href="<?=h(app_url('history',array_merge($historyPaginationParams,['page'=>$p])))?>" <?=$p===$pageNumber?'aria-current="page"':''?>><?=$p?></a><?php endfor;?><?php if($pageNumber<$totalPages):?><a class="btn btn-secondary btn-sm" href="<?=h(app_url('history',array_merge($historyPaginationParams,['page'=>$pageNumber+1])))?>">›</a><a class="btn btn-secondary btn-sm" href="<?=h(app_url('history',array_merge($historyPaginationParams,['page'=>$totalPages])))?>">»</a><?php endif;?></div></nav><?php endif;?>
<?php if(!$partial):?>
<?php /* v1.3.0-pl7: customer review actions (undo) are admins only, like the review page */ $canReviewCustomers=function_exists('can')&&can('customers.review')&&function_exists('current_user')&&((current_user()['role']??'')==='admin'); ?><details class="history-technical"><summary class="btn btn-secondary"><?=h(t('history_details_toggle'))?></summary><div class="tablewrap"><table class="grid history-table"><colgroup><col width="10%"><col width="9%"><col width="7%"><col width="6%"><col width="10%"><col width="12%"><col width="12%"><col width="4%"><col width="5%"><col width="14%"><?php if($canReviewCustomers):?><col width="5%"><col width="6%"><?php else:?><col width="11%"><?php endif;?></colgroup><thead><tr><th><?=h(t('th_timestamp'))?></th><th><?=h(t('event_id'))?></th><th><?=h(t('th_user'))?></th><th>SH</th><th><?=h(t('th_event'))?></th><th><?=h(t('before'))?></th><th><?=h(t('after'))?></th><th><?=h(t('revision'))?></th><th><?=h(t('source'))?></th><th><?=h(t('th_details'))?></th><th class="<?=$canReviewCustomers?'':'actions-heading'?>"><?=h(t('ip'))?></th><?php if($canReviewCustomers):?><th class="actions-heading"><?=h(t('th_actions'))?></th><?php endif;?></tr></thead><tbody><?php foreach($rows as $r):$d=history_technical_details($r);?><tr><td><?=h($d['timestamp'])?></td><td><code><?=h($d['event_id'])?></code></td><td><?=h($d['user'])?></td><td><?=h($d['sh'])?></td><td><?=h(history_event_label($d['event']))?></td><td><?=h($d['before'])?></td><td><?=h($d['after'])?></td><td><?=h($d['revision'])?></td><td><?=h($d['source'])?></td><td><?=h($d['details'])?></td><td class="<?=$canReviewCustomers?'':'history-row-actions'?>"><?=h($d['ip'])?></td><?php if($canReviewCustomers):?><td class="history-row-actions"><?php if(($r['source']??'')==='auto'&&in_array((string)$r['event_type'],['Customer updated','Customer address normalized'],true)&&preg_match('/customer #\d+/',(string)$r['details'])):?><form method="post" action="<?=h(app_url('customers-review'))?>"><?=csrf_field()?><input type="hidden" name="action" value="undo_auto"><input type="hidden" name="history_id" value="<?=(int)$r['id']?>"><button class="btn btn-sm btn-secondary"><?=h(t('customer_undo'))?></button></form><?php else:?>—<?php endif;?></td><?php endif;?></tr><?php endforeach;?></tbody></table></div></details>
<?php endif;?>
<?php if($partial):?><div class="history-partial-end"></div><?php else:page_footer();endif;?>
