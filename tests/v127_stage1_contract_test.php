<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$m=file_get_contents($root.'/sql/migrations/021_customer_quality.sql');
foreach(['ADD COLUMN IF NOT EXISTS identity_key','ADD INDEX IF NOT EXISTS idx_customer_identity','CREATE TABLE IF NOT EXISTS customer_review_items','customers.review','customers.merge','INSERT IGNORE INTO settings'] as $needle)if(!str_contains($m,$needle))throw new RuntimeException("Migration missing $needle");
if(preg_match('/^\s*SELECT\b/im',$m))throw new RuntimeException('Standalone SELECT found in migration');
$view=file_get_contents($root.'/app/views/customers.php');
if(strpos($view, "activeFilter=(string)(\$_GET['active']??'1')")===false)throw new RuntimeException('Customers default filter is not active');
if(!str_contains($view,'customer_review_items'))throw new RuntimeException('Review count missing');
$settings=file_get_contents($root.'/app/views/settings.php');
foreach(['customer_auto_normalize','customer_auto_reuse','customer_bulk_verify','customer_reverify_days'] as $k)if(!str_contains($settings,$k))throw new RuntimeException("Missing setting $k");
$ship=file_get_contents($root.'/app/core/shipments.php');
if(!str_contains($ship,'customer_identity_key($snapshot)')||!str_contains($ship,'find_matching_customer($snapshot,$pdo)'))throw new RuntimeException('Shipment customer identity/reuse missing');
if(!str_contains($ship,'customer_quality_record_review')||!str_contains($ship,'customer_quality_find_suspects'))throw new RuntimeException('CMR quality warnings/suspects missing');
if(!str_contains($view,'find_matching_customer(')||!str_contains($view,'customer_quality_find_suspects'))throw new RuntimeException('Customer create/import reuse or suspect queue missing');
if(!str_contains($view,'customer_quality_record_review'))throw new RuntimeException('CSV/customer quality review recording missing');
if(!str_contains($view,"'country_mismatch'"))throw new RuntimeException('OSM country mismatch review missing');
if(!str_contains($view,'customer_verified'))throw new RuntimeException('Verified address badge missing');
if(!str_contains($view,'customer_quality_active'))throw new RuntimeException('Customer totals missing');
$quality=file_get_contents($root.'/app/core/customer_quality.php');
if(!str_contains($quality,'function customer_quality_rebuild_keys')||!str_contains($quality,'WHERE identity_key IS NULL'))throw new RuntimeException('Incremental identity-key backfill missing');

echo "v1.2.7 stage 1 migration/settings/customers/CMR contract: PASS\n";
