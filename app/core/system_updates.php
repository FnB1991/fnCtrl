<?php
declare(strict_types=1);

class UpdateMigrationFailure extends RuntimeException {}
/** 1C.2: the files were restored and verified, but the history entry could not be persisted (maintenance stays on). */
final class UpdateRollbackHistoryFailure extends RuntimeException {}
/** 1C.3a: files deployed and migrations done, but the "applied" entry could not be persisted (maintenance stays on). */
final class UpdateAppliedHistoryFailure extends RuntimeException {}
function update_root(): string { return dirname(__DIR__,2); }
function update_storage(string $part=''): string { $base=update_root().'/storage/updates'; return $part===''?$base:$base.'/'.$part; }
function update_dirs(): void { foreach(['incoming','staging','backup','history'] as $d){$p=update_storage($d);if(!is_dir($p)&&!mkdir($p,0750,true)&&!is_dir($p))throw new RuntimeException(t('err_update_dir_create',['dir'=>$d]));if(!is_writable($p))throw new RuntimeException(t('err_update_dir_write',['dir'=>$d]));} $deny=update_storage('.htaccess');if(!is_file($deny))file_put_contents($deny,"Require all denied\nOptions -Indexes\n"); }
function update_safe_path(string $path): bool {
 if($path===''||str_contains($path,"\0")||preg_match('/[\x00-\x1F\x7F]/',$path)||str_contains($path,'\\')||str_starts_with($path,'/')||preg_match('/^[A-Za-z]:/',$path))return false;
 $parts=explode('/',$path);foreach($parts as $part)if($part===''||$part==='.'||$part==='..')return false;
 foreach($parts as $part)if($part==='storage'||$part==='install.lock'||$part==='config.php')return false;
 // UE-2026-11: the removed web installer must never come back through a package (CLAUDE.md §11 packaging rule, now enforced).
 if(count($parts)>=2&&$parts[0]==='public'&&$parts[1]==='install')return false;
 return true;
}
/**
 * v1.2.7-pl22: signed updates. v1.4.0-pl6: the author's update keys are fixed in app/core/product.php. As soon as
 * that list has a key, EVERY package must carry manifest.sig (base64 detached Ed25519 signature of manifest.json,
 * which holds the SHA-256 of every file, so the signature covers the whole package), and config.php can no longer
 * name a key (otherwise anyone could sign their own packages). The config.php key is only used while the fixed list
 * is still empty (installations before the author's keys existed). No key at all = packages install as before.
 * @return list<string> raw public keys
 */
function update_signing_public_keys(): array {
 $fixed=product_update_public_keys();
 $list=$fixed!==[]?array_values($fixed):[];
 if($list===[]){$b64=trim((string)($GLOBALS['CONFIG']['updates']['public_key']??''));if($b64!=='')$list=[$b64];}
 if($list===[])return [];
 if(!function_exists('sodium_crypto_sign_verify_detached'))throw new RuntimeException(t('err_update_signature_unavailable'));
 $keys=[];foreach($list as $b64){$key=base64_decode(trim((string)$b64),true);if($key===false||strlen($key)!==SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES)throw new RuntimeException(t('err_update_signature_key'));$keys[]=$key;}
 return $keys;
}
function update_signing_public_key(): ?string { $k=update_signing_public_keys(); return $k[0]??null; }
function update_signing_enabled(): bool { try { return update_signing_public_keys()!==[]; } catch(Throwable $e) { return true; } }
function update_verify_signature(string $manifestRaw, string|false $signature): void {
 $keys=update_signing_public_keys();
 if($keys===[])return;
 if($signature===false||trim($signature)==='')throw new RuntimeException(t('err_update_unsigned'));
 $sig=base64_decode(trim($signature),true);
 if($sig===false||strlen($sig)!==SODIUM_CRYPTO_SIGN_BYTES)throw new RuntimeException(t('err_update_signature_invalid'));
 foreach($keys as $key)if(sodium_crypto_sign_verify_detached($sig,$manifestRaw,$key))return;
 throw new RuntimeException(t('err_update_signature_invalid'));
}
function update_manifest(string $zipPath): array {
 if(!class_exists(ZipArchive::class))throw new RuntimeException(t('err_zip_required'));
 $z=new ZipArchive();if($z->open($zipPath)!==true)throw new RuntimeException(t('err_zip_corrupt'));
 try {
  $raw=$z->getFromName('manifest.json');if($raw===false)throw new RuntimeException(t('err_manifest_missing'));
  update_verify_signature($raw,$z->getFromName('manifest.sig'));
  $m=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
  if(is_array($m)){ if(!array_key_exists('delete',$m))$m['delete']=[]; if(!array_key_exists('migrations',$m))$m['migrations']=[]; }
  if(!is_array($m)||($m['app']??'')!=='fnControl'||!preg_match('/^\d+\.\d+\.\d+(?:-[A-Za-z0-9.-]+)?$/',(string)($m['version']??''))||!preg_match('/^\d+\.\d+\.\d+(?:-[A-Za-z0-9.-]+)?$/',(string)($m['requires']??''))||!is_array($m['files']??null)||!is_array($m['delete'])||!is_array($m['migrations']))throw new RuntimeException(t('err_manifest_structure'));
  $listed=[];$all=['manifest.json'];
  for($i=0;$i<$z->numFiles;$i++){$st=$z->statIndex($i);$name=(string)$st['name'];$all[]=$name;$checkedName=rtrim($name,'/');if($checkedName!==''&&!update_safe_path($checkedName))throw new RuntimeException(t('err_zip_path',['path'=>$name]));$opsys=0;$attr=0;if($z->getExternalAttributesIndex($i,$opsys,$attr) && $opsys===ZipArchive::OPSYS_UNIX && (($attr>>16)&0170000)===0120000)throw new RuntimeException(t('err_zip_symlink',['path'=>$name]));if(str_ends_with($name,'/'))continue;if($name!=='manifest.json'&&!update_safe_path($name))throw new RuntimeException(t('err_zip_path',['path'=>$name]));}
  foreach($m['files'] as $f){if(!is_array($f)||!update_safe_path((string)($f['path']??''))||!preg_match('/^[a-f0-9]{64}$/',(string)($f['sha256']??'')))throw new RuntimeException(t('err_manifest_file'));$path=$f['path'];if(isset($listed[$path]))throw new RuntimeException(t('err_manifest_duplicate',['path'=>$path]));$listed[$path]=$f['sha256'];$data=$z->getFromName($path);if($data===false)throw new RuntimeException(t('err_manifest_missing_file',['path'=>$path]));if(!hash_equals($f['sha256'],hash('sha256',$data)))throw new RuntimeException(t('err_manifest_hash',['path'=>$path]));}
  foreach($m['delete'] as $path)if(!is_string($path)||!update_safe_path($path)||isset($listed[$path]))throw new RuntimeException(t('err_manifest_delete'));
  foreach($m['migrations'] as $migration)if(!is_string($migration)||!preg_match('/^\d{3}_[A-Za-z0-9_-]+\.sql$/',$migration)||!isset($listed['sql/migrations/'.$migration]))throw new RuntimeException(t('err_manifest_migration',['migration'=>(string)$migration]));
  foreach($all as $name)if(!str_ends_with($name,'/')&&!in_array($name,['manifest.json','manifest.sig'],true)&&!isset($listed[$name]))throw new RuntimeException(t('err_zip_undeclared',['path'=>$name]));
  return $m;
 } finally {$z->close();}
}
function update_validate(string $zipPath): array {
 update_dirs();if(PHP_VERSION_ID<80300)throw new RuntimeException(t('err_php_required'));if(!is_file($zipPath)||filesize($zipPath)>min(ini_bytes('upload_max_filesize'),ini_bytes('post_max_size')))throw new RuntimeException(t('err_zip_size'));$m=update_manifest($zipPath);$current=trim((string)file_get_contents(update_root().'/VERSION'));if(($m['requires']??'')!==$current)throw new RuntimeException(t('err_version_requires',['requires'=>$m['requires'],'current'=>$current]));if(version_compare($m['version'],$current,'<=') && $m['version']!==$current.'-test')throw new RuntimeException(t('err_version_higher'));
 $needed=0;foreach($m['files'] as $f){$dest=update_root().'/'.$f['path'];$needed+=strlen((string)file_get_contents_from_zip($zipPath,$f['path']));$dir=dirname($dest);while(!is_dir($dir)&&$dir!==update_root())$dir=dirname($dir);if(!is_writable($dir))throw new RuntimeException(t('err_dest_write',['path'=>dirname($f['path'])]));}foreach($m['delete'] as $f){$dest=update_root().'/'.$f;if(is_file($dest))$needed+=filesize($dest);}
 if(disk_free_space(update_root())<$needed*3+5*1024*1024)throw new RuntimeException(t('err_disk_space'));return $m;
}
function file_get_contents_from_zip(string $zipPath,string $entry): string { $z=new ZipArchive();if($z->open($zipPath)!==true)throw new RuntimeException(t('err_zip_read'));try{$v=$z->getFromName($entry);if($v===false)throw new RuntimeException(t('err_zip_entry'));return $v;}finally{$z->close();} }
function update_lock_path(): string { return update_storage('update.lock'); }
function update_history_file(): string { return update_storage('history/updates.json'); }
function update_history_add(string $status,string $from,string $to,string $detail='',string $updateId=''): bool { $detail=app_relative_path_text($detail);$f=update_history_file();$a=is_file($f)?json_decode((string)file_get_contents($f),true):[];if(!is_array($a))$a=[];$u=current_user();array_unshift($a,['at'=>date('c'),'status'=>$status,'from'=>$from,'to'=>$to,'user'=>$u['login']??'system','detail'=>$detail]+($updateId!==''?['update_id'=>$updateId]:[]));$a=array_slice($a,0,100);$json=json_encode($a,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);if($json===false)return false;/* 1C.2: never truncate the history on an encoding failure */$written=@file_put_contents($f,$json,LOCK_EX)===strlen($json);@chmod($f,0640);/* UE-2026-11: append-only audit trail, never truncated */$audited=update_audit_append(['event'=>$status,'from'=>$from,'to'=>$to,'detail'=>$detail]+($updateId!==''?['update_id'=>$updateId]:[]));try{add_history(null,'System update '.$status,null,['from'=>$from,'to'=>$to,'detail'=>$detail]+($updateId!==''?['update_id'=>$updateId]:[]));}catch(Throwable $e){}return $written&&$audited;/* 1C.2: false when the entry was not persisted (UE-2026-11: in the history AND the audit log) */}
/**
 * UE-2026-11: append-only audit log (storage/updates/history/audit.log, one JSON object per line). Unlike updates.json
 * (kept to the latest 100 entries for the page) it is never truncated by the application, so every update attempt,
 * refusal and denied confirmation stays traceable. Returns false when the line could not be written completely.
 * @param array<string,mixed> $entry
 */
function update_audit_append(array $entry): bool
{
    $user = function_exists('current_user') ? current_user() : null;
    $line = json_encode(
        ['at' => date('c'), 'user' => $user['login'] ?? 'system', 'user_id' => $user['id'] ?? null,
            'ip' => PHP_SAPI === 'cli' ? 'cli' : (string)($_SERVER['REMOTE_ADDR'] ?? '')] + $entry,
        JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    if ($line === false) {
        return false;
    }
    $dir = update_storage('history');
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
        return false;
    }
    $file = $dir . '/audit.log';
    $line .= "\n";
    $ok = @file_put_contents($file, $line, FILE_APPEND | LOCK_EX) === strlen($line);
    @chmod($file, 0640);
    return $ok;
}

/**
 * UE-2026-11: checks the administrator's password for an update operation; a wrong password is recorded in the audit
 * log (never the password itself) and stops the operation.
 * @param array<string,mixed> $user
 */
function update_require_admin_password(array $user, string $password, string $operation): void
{
    $q = db()->prepare('SELECT password_hash FROM users WHERE id=?');
    $q->execute([$user['id'] ?? 0]);
    if (!password_verify($password, (string)$q->fetchColumn())) {
        update_audit_append(['event' => 'denied', 'operation' => $operation, 'reason' => 'wrong administrator password']);
        throw new RuntimeException(t('err_admin_password'));
    }
}

/**
 * UE-2026-11: a run that changes the installation must not be cut short by the PHP time limit or by the browser
 * disconnecting (an interruption is recoverable, but avoiding it is better).
 */
function update_run_unbounded(): void
{
    @ignore_user_abort(true);
    if (function_exists('set_time_limit')) {
        @set_time_limit(0);
    }
}

/** UE-2026-11: run state file. It exists only while an update run (or rollback) is in progress or unresolved. */
function update_run_state_path(): string
{
    return update_storage('run-state.json');
}

/** @return list<string> phases in which a process is (or was, if interrupted) actively changing the installation */
function update_running_phases(): array
{
    return ['prepare', 'backup', 'deploy', 'migrations', 'finalize', 'rollback'];
}

/**
 * Reads the run state. Null when no run is in progress or unresolved; ['phase' => 'corrupt'] when the file exists but
 * cannot be read or decoded (treated as unsafe everywhere).
 * @return array<string,mixed>|null
 */
function update_run_state_read(): ?array
{
    $path = update_run_state_path();
    clearstatcache(true, $path);
    if (!file_exists($path)) {
        return null;
    }
    $raw = @file_get_contents($path);
    $state = $raw === false ? null : json_decode($raw, true);
    if (!is_array($state) || !is_string($state['phase'] ?? null) || !is_string($state['update_id'] ?? null)) {
        return ['phase' => 'corrupt', 'update_id' => '', 'from' => '', 'to' => ''];
    }
    return $state;
}

/**
 * Writes the run state atomically (temporary file, fsync, rename). Throws when it cannot be written: without it an
 * interruption could not be detected, so no application file may change.
 * @param array<string,mixed> $state
 */
function update_run_state_write(array $state): void
{
    $state['updated_at'] = date('c');
    $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false || !update_write_atomic(update_run_state_path(), $json)) {
        throw new RuntimeException(t('err_update_state_write'));
    }
    @chmod(update_run_state_path(), 0640);
}

/** @return array<string,mixed> run state fields of $ctx (without the phase) */
function update_ctx_state(UpdateApplyContext $ctx): array
{
    return [
        'format' => 1,
        'kind' => 'apply',
        'update_id' => $ctx->updateId,
        'from' => $ctx->from,
        'to' => $ctx->to,
        'backup' => $ctx->backup,
        'stage' => $ctx->stage,
        'started_at' => $ctx->startedAt,
        'previous_flag' => $ctx->previousFlag,
        'previous_state' => $ctx->previousState,
    ];
}

/** Sets the phase of the run state of $ctx (critical: throws when it cannot be written). */
function update_run_state_phase(UpdateApplyContext $ctx, string $phase): void
{
    update_run_state_write(['phase' => $phase] + update_ctx_state($ctx));
}

/** Removes the run state; false when it still exists afterwards. */
function update_run_state_clear(): bool
{
    $path = update_run_state_path();
    if (is_file($path)) {
        @unlink($path);
    }
    clearstatcache(true, $path);
    return !file_exists($path);
}

/**
 * Puts back the run state and maintenance flag that existed before a run started (verified rollback / recovery of a
 * run that changed nothing): an earlier unresolved state and its maintenance stay exactly as they were, a manual
 * maintenance flag is kept, and when nothing existed both are removed.
 * @param array<string,mixed>|null $previousState
 */
function update_restore_previous(?string $previousFlag, ?array $previousState): void
{
    $flag = update_storage('maintenance.flag');
    if ($previousState !== null) {
        update_run_state_write($previousState);
    } else {
        update_run_state_clear();
    }
    if ($previousFlag !== null) {
        if (@file_put_contents($flag, $previousFlag, LOCK_EX) !== strlen($previousFlag)) {
            throw new RuntimeException(t('maintenance_flag_write_failed'));
        }
    } elseif (is_file($flag)) {
        @unlink($flag); // if this fails, maintenance simply stays on (safe direction)
    }
}

/** True when nobody holds the update lock (the lock is taken and released immediately). */
function update_lock_is_free(): bool
{
    $h = @fopen(update_lock_path(), 'c');
    if ($h === false) {
        return false;
    }
    $free = flock($h, LOCK_EX | LOCK_NB);
    if ($free) {
        flock($h, LOCK_UN);
    }
    fclose($h);
    return $free;
}

/**
 * The state of an interrupted run: a running phase is recorded but no process holds the lock (the PHP process died,
 * was killed or hit a time/memory limit). Null otherwise.
 * @return array<string,mixed>|null
 */
function update_interrupted_state(): ?array
{
    $state = update_run_state_read();
    if ($state === null || !in_array($state['phase'], update_running_phases(), true)) {
        return null;
    }
    return update_lock_is_free() ? $state : null;
}

/** A maintenance flag written by the manual maintenance switch (plain text) and not by the updater (JSON object). */
function update_flag_is_manual(string $content): bool
{
    return !str_starts_with(ltrim($content), '{');
}

/**
 * Migrations present in sql/migrations/ and not recorded in schema_migrations (read-only).
 * @return list<string>
 */
function update_pending_migrations(): array
{
    migration_table_ready();
    $done = db()->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
    $pending = [];
    foreach (migration_files() as $file) {
        if (!in_array(basename($file), $done, true)) {
            $pending[] = basename($file);
        }
    }
    return $pending;
}

/**
 * UE-2026-11: reasons why maintenance mode must NOT be switched off now (empty = safe). Each item is
 * [translation key, placeholders]. A failed or interrupted update after the migrations started can only be closed
 * when no migration is pending and every deployed file still has its package hash; an interrupted run must be
 * recovered first; an unverified rollback must be retried.
 * @return list<array{0:string,1:array<string,string>}>
 */
function update_maintenance_exit_blockers(): array
{
    if (!update_lock_is_free()) {
        return [['err_update_running', []]];
    }
    $state = update_run_state_read();
    if ($state === null) {
        return [];
    }
    $phase = (string)$state['phase'];
    if ($phase === 'corrupt') {
        return [['err_update_state_unreadable', []]];
    }
    if (in_array($phase, update_running_phases(), true)) {
        return [['err_update_interrupted_recover', ['phase' => $phase]]];
    }
    if ($phase === 'rollback_incomplete') {
        return [['err_maint_rollback_incomplete', []]];
    }
    if (!in_array($phase, ['migration_failed', 'finalize_failed'], true)) {
        return [['err_update_state_unreadable', []]];
    }
    $blockers = [];
    try {
        $pending = update_pending_migrations();
        if ($pending !== []) {
            $blockers[] = ['err_maint_migrations_pending', ['count' => (string)count($pending)]];
        }
    } catch (Throwable $e) {
        $blockers[] = ['err_maint_db_unverified', []];
    }
    $inv = update_read_inventory((string)($state['backup'] ?? ''), (string)$state['update_id'], (string)($state['to'] ?? ''));
    if ($inv === null) {
        $blockers[] = ['err_maint_files_mismatch', ['path' => 'inventory.json']];
        return $blockers;
    }
    foreach ($inv['deployed'] as $rel => $sha) {
        $expected = $rel === 'VERSION' ? hash('sha256', $inv['to'] . "\n") : $sha;
        if (update_path_state(update_root() . '/' . $rel) !== $expected) {
            $blockers[] = ['err_maint_files_mismatch', ['path' => (string)$rel]];
            return $blockers;
        }
    }
    foreach ($inv['deleted'] as $rel) {
        if (update_path_state(update_root() . '/' . $rel) !== null) {
            $blockers[] = ['err_maint_files_mismatch', ['path' => (string)$rel]];
            return $blockers;
        }
    }
    if ((string)@file_get_contents(update_root() . '/VERSION') !== $inv['to'] . "\n") {
        $blockers[] = ['err_maint_files_mismatch', ['path' => 'VERSION']];
    }
    return $blockers;
}

/**
 * UE-2026-11: verifies the database dump written by migration_backup() before anything else happens: the file exists
 * in storage/backups (or at the absolute path given), is not empty, its gzip stream decompresses completely to the end
 * marker (a truncated or corrupt dump fails) and holds at least one table section. Read-only.
 * @return array{path:string,bytes:int,sha256:string,tables:int}
 */
function update_verify_db_backup(string $name): array
{
    $path = str_contains($name, '/') ? $name : update_root() . '/storage/backups/' . basename($name);
    clearstatcache(true, $path);
    if ($name === '' || !is_file($path) || (int)filesize($path) === 0) {
        throw new RuntimeException(t('err_db_backup_invalid') . ' (missing or empty)');
    }
    $h = @fopen($path, 'rb');
    $ctx = function_exists('inflate_init') ? inflate_init(ZLIB_ENCODING_GZIP) : false;
    if ($h === false || $ctx === false) {
        throw new RuntimeException(t('err_db_backup_invalid') . ' (unreadable)');
    }
    $tables = 0;
    $carry = '';
    $ended = false;
    try {
        while (!feof($h)) {
            $chunk = fread($h, 1 << 16);
            if ($chunk === false) {
                throw new RuntimeException(t('err_db_backup_invalid') . ' (read error)');
            }
            $out = @inflate_add($ctx, $chunk, ZLIB_SYNC_FLUSH);
            if ($out === false) {
                throw new RuntimeException(t('err_db_backup_invalid') . ' (corrupt gzip stream)');
            }
            $text = $carry . $out;
            $tables += substr_count($text, "-- Table ") - substr_count($carry, "-- Table ");
            $carry = substr($text, -16);
            if (inflate_get_status($ctx) === ZLIB_STREAM_END) {
                $ended = true;
            }
        }
    } finally {
        fclose($h);
    }
    if (!$ended) {
        throw new RuntimeException(t('err_db_backup_invalid') . ' (truncated gzip stream)');
    }
    if ($tables < 1) {
        throw new RuntimeException(t('err_db_backup_invalid') . ' (no table in the dump)');
    }
    $sha = hash_file('sha256', $path);
    return ['path' => $path, 'bytes' => (int)filesize($path), 'sha256' => (string)$sha, 'tables' => $tables];
}
function integrity_ignored(string $path): bool { $path=str_replace('\\','/',ltrim($path,'/')); return str_starts_with($path,'app/Lib/QR/cache/'); }
/**
 * Writes the integrity baseline (CHECKSUMS-<version>.sha256 and CHECKSUMS.sha256). 1C.3a review: each file is written
 * through a temporary file with fsync and an atomic rename, so a failed or partial write leaves the previous file
 * untouched, and each result is read back and compared with the generated content, so an old baseline can never pass
 * for the new one. The folder scan may throw (the caller records that as a warning).
 * @return list<string> problems; empty only when both files are verified to hold the new baseline
 */
function update_integrity_baseline(string $version): array
{
    $root = update_root();
    $lines = [];
    foreach (['app', 'public', 'lang', 'bin'] as $dir) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile() || $f->isLink()) {
                continue;
            }
            $rel = $dir . '/' . str_replace('\\', '/', $it->getSubPathName());
            if (integrity_ignored($rel)) {
                continue;
            }
            $sha = @hash_file('sha256', $f->getPathname());
            if ($sha === false) {
                // An empty hash must never enter the baseline: stop before either CHECKSUMS file is written.
                throw new RuntimeException('cannot hash ' . $rel);
            }
            $lines[] = $sha . '  ' . $rel;
        }
    }
    sort($lines, SORT_STRING);
    $payload = implode("\n", $lines) . "\n";
    $expected = hash('sha256', $payload);
    $problems = [];
    foreach (['CHECKSUMS-' . $version . '.sha256', 'CHECKSUMS.sha256'] as $name) {
        $path = update_storage($name);
        if (!update_write_atomic($path, $payload)) {
            $problems[] = $name . ' could not be written (previous file, if any, kept)';
            continue;
        }
        clearstatcache(true, $path);
        $written = is_file($path) ? @file_get_contents($path) : false;
        if ($written === false || !hash_equals($expected, hash('sha256', $written))) {
            $problems[] = $name . ' does not hold the new baseline after writing';
        }
    }
    @chmod(update_storage('CHECKSUMS.sha256'), 0640);
    return $problems;
}
function update_make_plan(string $zipPath): array { $m=update_validate($zipPath);$create=[];$replace=[];foreach($m['files'] as $f){$p=update_root().'/'.$f['path'];if(is_file($p))$replace[]=$f['path'];else$create[]=$f['path'];}return ['manifest'=>$m,'create'=>$create,'replace'=>$replace,'delete'=>$m['delete']]; }
/**
 * v1.6.1: state of one update_apply() run, passed between its steps (Entrega 1A refactor).
 * Entrega 1C.1: file inventory. A path the package replaces or deletes is only in $existing once its backup copy has
 * been verified; a path the package creates is in $created. A file that existed but whose backup failed is in neither
 * list, so the rollback never touches it.
 */
final class UpdateApplyContext
{
    /** @var array<string,string> existing files with a VERIFIED backup copy: relative path => sha256 of the original */
    public array $existing = [];
    /** @var array<string,bool> paths that did not exist before and are created by the package */
    public array $created = [];
    /** @var array<string,string> 1C.2: every package file => its expected SHA-256 once deployed */
    public array $deployed = [];
    /** @var list<string> 1C.2: paths the package deletes */
    public array $deleted = [];
    public string $dbBackup = '';
    /** 1C.3a: set the moment migration execution starts. From then on old application files are never restored. */
    public bool $migrationsStarted = false;
    /** UE-2026-11: maintenance flag content and run state that existed before this run (null = none), restored when
     * the run is rolled back or recovered without leaving changes. */
    public ?string $previousFlag = null;
    /** @var array<string,mixed>|null */
    public ?array $previousState = null;
    public string $startedAt = '';
    /** UE-2026-11: true once the "deploy" phase is recorded (application files may change from then on). */
    public bool $deployStarted = false;
    /** UE-2026-11: verified database dump (path, bytes, sha256, tables). @var array<string,mixed> */
    public array $dbBackupInfo = [];

    public function __construct(
        public readonly string $root,
        public readonly string $from,
        public readonly string $to,
        public readonly string $updateId,
        public readonly string $backup,
        public readonly string $stage,
        public readonly string $maintenance,
        public readonly string $versionBackup
    ) {
    }
}

/**
 * Takes the update lock (non-blocking). On failure it throws without closing the handle, as before.
 * @return resource
 */
function update_lock_acquire(): mixed
{
    $lock = fopen(update_lock_path(), 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException(t('err_update_running'));
    }
    return $lock;
}

/** @param resource $lock */
function update_lock_release(mixed $lock): void
{
    flock($lock, LOCK_UN);
    fclose($lock);
}

/** Versions, timestamped backup/staging folders and the maintenance flag path of this run (VERSION is read twice, as before). */
function update_apply_context(array $m): UpdateApplyContext
{
    $root = update_root();
    $from = trim((string)file_get_contents($root . '/VERSION'));
    $to = $m['version'];
    $stamp = date('Ymd-His') . '-' . bin2hex(random_bytes(4));
    return new UpdateApplyContext(
        $root,
        $from,
        $to,
        $stamp,
        update_storage('backup/' . $to . '-' . $stamp),
        update_storage('staging/' . $to . '-' . $stamp),
        update_storage('maintenance.flag'),
        (string)file_get_contents($root . '/VERSION')
    );
}

function update_prepare_dirs(UpdateApplyContext $ctx): void
{
    if (!mkdir($ctx->backup, 0750, true) || !mkdir($ctx->stage, 0750, true)) {
        throw new RuntimeException(t('err_backup_stage'));
    }
}

function update_maintenance_begin(UpdateApplyContext $ctx): void
{
    // UE-2026-11: the write is checked. Without the flag users could work on a half-updated installation, so the update
    // stops here, before any application file changes.
    $data = (string)json_encode(['from' => $ctx->from, 'to' => $ctx->to, 'update_id' => $ctx->updateId, 'started' => date('c')]);
    if (@file_put_contents($ctx->maintenance, $data, LOCK_EX) !== strlen($data)) {
        throw new RuntimeException(t('maintenance_flag_write_failed'));
    }
}

/** Database dump (migration_backup) plus the run's notes in the backup folder. */
function update_backup_database(UpdateApplyContext $ctx, array $m): void
{
    $ctx->dbBackup = migration_backup();
    // UE-2026-11: the dump is proven readable and complete before any file changes; an unusable backup stops the update.
    $ctx->dbBackupInfo = update_verify_db_backup($ctx->dbBackup);
    @chmod($ctx->dbBackupInfo['path'], 0640);
    $notes = [
        'DATABASE_BACKUP.txt' => $ctx->dbBackup . "\nsha256 " . $ctx->dbBackupInfo['sha256'] . "\nbytes " . $ctx->dbBackupInfo['bytes']
            . "\ntables " . $ctx->dbBackupInfo['tables'] . "\n",
        'manifest.json' => (string)json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        'VERSION.before' => $ctx->versionBackup,
    ];
    foreach ($notes as $name => $content) {
        // 1C.1: the backup notes are needed to understand and revert an update, so a failed write stops it.
        if (file_put_contents($ctx->backup . '/' . $name, $content) !== strlen($content)) {
            throw new RuntimeException(t('err_backup_file', ['path' => $name]));
        }
        @chmod($ctx->backup . '/' . $name, 0640);
    }
}

/**
 * 1C.1: copies one existing file to the backup folder and proves the copy: the backup folder must exist after mkdir,
 * the copy must succeed and the copy's SHA-256 must equal $expectedSha (the original's hash taken before copying).
 */
function update_backup_copy_verified(string $src, string $dst, string $rel, string $expectedSha): void
{
    $dir = dirname($dst);
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException(t('err_backup_file', ['path' => $rel]));
    }
    if (!copy($src, $dst)) {
        throw new RuntimeException(t('err_backup_file', ['path' => $rel]));
    }
    $copySha = hash_file('sha256', $dst);
    if ($copySha === false || !hash_equals($expectedSha, $copySha)) {
        @unlink($dst); // a bad copy must not stay in the backup folder looking like a valid one
        throw new RuntimeException(t('err_backup_file', ['path' => $rel]));
    }
    @chmod($dst, 0640); // UE-2026-11: backups readable only by the owner and its group
}

/**
 * Backs up every existing file that will be replaced or deleted and builds the inventory (1C.1). An existing file is
 * only recorded as protected AFTER its verified copy; a path that exists but is not a regular file cannot be protected
 * and stops the update before anything is changed.
 */
function update_backup_files(UpdateApplyContext $ctx, array $m): void
{
    $packagePaths = array_column($m['files'], 'path');
    foreach ($m['files'] as $f) {
        $ctx->deployed[$f['path']] = $f['sha256'];
    }
    $ctx->deleted = array_values($m['delete']);
    foreach (array_unique(array_merge($packagePaths, $m['delete'])) as $rel) {
        $src = $ctx->root . '/' . $rel;
        if (is_file($src)) {
            $sha = hash_file('sha256', $src);
            if ($sha === false) {
                throw new RuntimeException(t('err_backup_file', ['path' => $rel]));
            }
            update_backup_copy_verified($src, $ctx->backup . '/' . $rel, $rel, $sha);
            $ctx->existing[$rel] = $sha;
        } elseif (file_exists($src) || is_link($src)) {
            throw new RuntimeException(t('err_backup_file', ['path' => $rel]));
        } elseif (in_array($rel, $packagePaths, true)) {
            $ctx->created[$rel] = true;
        }
    }
    // 1C.2: the inventory identifies this update and its backup for the rollback and the manual Revert. It is written
    // before any production file changes; without it the update does not continue.
    $inventory = ['format' => 1, 'created_at' => date('c'), 'backup_complete' => true] + update_inventory_from_context($ctx);
    if (!update_write_atomic($ctx->backup . '/inventory.json', (string)json_encode($inventory, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES))) {
        throw new RuntimeException(t('err_backup_file', ['path' => 'inventory.json']));
    }
    @chmod($ctx->backup . '/inventory.json', 0640);
}

/** Extracts the package files to the staging folder, checking each hash again. */
function update_stage_files(UpdateApplyContext $ctx, string $zipPath, array $m): void
{
    $z = new ZipArchive();
    if ($z->open($zipPath) !== true) {
        throw new RuntimeException(t('err_zip_reopen'));
    }
    try {
        foreach ($m['files'] as $f) {
            $rel = $f['path'];
            $data = $z->getFromName($rel);
            if ($data === false || !hash_equals($f['sha256'], hash('sha256', $data))) {
                throw new RuntimeException(t('err_hash_changed', ['path' => $rel]));
            }
            $tmp = $ctx->stage . '/' . $rel;
            $dir = dirname($tmp);
            if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
                throw new RuntimeException(t('err_backup_stage'));
            }
            if (file_put_contents($tmp, $data, LOCK_EX) !== strlen($data)) {
                throw new RuntimeException(t('err_backup_stage'));
            }
            @chmod($tmp, 0640);
        }
    } finally {
        $z->close();
    }
}

/** Replaces each package file (except VERSION) through a temporary copy and rename. */
function update_swap_files(UpdateApplyContext $ctx, array $m): void
{
    foreach ($m['files'] as $f) {
        $rel = $f['path'];
        if ($rel === 'VERSION') {
            continue;
        }
        $dest = $ctx->root . '/' . $rel;
        $dir = dirname($dest);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException(t('err_dest_create', ['path' => $dir]));
        }
        $tmp = $dest . '.fnupdate.tmp';
        if (!copy($ctx->stage . '/' . $rel, $tmp)) {
            @unlink($tmp); // UE-2026-11: no partial temporary copy is left next to the application files
            throw new RuntimeException(t('err_dest_stage', ['path' => $rel]));
        }
        if (!rename($tmp, $dest)) {
            @unlink($tmp);
            throw new RuntimeException(t('err_dest_replace', ['path' => $rel]));
        }
    }
}

function update_delete_files(UpdateApplyContext $ctx, array $m): void
{
    foreach ($m['delete'] as $rel) {
        $p = $ctx->root . '/' . $rel;
        if (is_file($p) && !unlink($p)) {
            throw new RuntimeException(t('err_dest_delete', ['path' => $rel]));
        }
    }
}

/** Removes the old web installer (public/install/install.lock and the folder), errors ignored as before. */
function update_remove_installer(UpdateApplyContext $ctx): void
{
    if (is_file($ctx->root . '/public/install/install.lock')) {
        @unlink($ctx->root . '/public/install/install.lock');
    }
    if (is_dir($ctx->root . '/public/install')) {
        @rmdir($ctx->root . '/public/install');
    }
}

function update_write_version(UpdateApplyContext $ctx): void
{
    // 1C.1: the new VERSION is written completely and flushed to disk before it replaces the old one.
    $newVersion = $ctx->root . '/VERSION.tmp';
    $content = $ctx->to . "\n";
    $h = @fopen($newVersion, 'wb');
    if ($h === false) {
        throw new RuntimeException(t('err_version_write'));
    }
    $written = fwrite($h, $content);
    $flushed = fflush($h) && fsync($h);
    fclose($h);
    if ($written !== strlen($content) || !$flushed) {
        @unlink($newVersion);
        throw new RuntimeException(t('err_version_write'));
    }
    if (!rename($newVersion, $ctx->root . '/VERSION')) {
        throw new RuntimeException(t('err_version_write'));
    }
}

/**
 * Runs the pending migrations. On failure: history "migration_failed" and UpdateMigrationFailure (files stay, SQL is not
 * rolled back, maintenance stays on), exactly as before.
 * @return list<string>
 */
function update_run_migrations(UpdateApplyContext $ctx): array
{
    // 1C.3a: irreversible boundary. Once SQL may have run, restoring the old files would pair old code with a new or
    // partly migrated schema, so update_apply() never rolls files back after this line.
    $ctx->migrationsStarted = true;
    try {
        $ran = run_pending_migrations();
    } catch (Throwable $e) {
        // UE-2026-11: the run state records the unresolved failure, so maintenance cannot be switched off until the
        // database is confirmed (no pending migration) and the deployed files still verify.
        try {
            update_run_state_phase($ctx, 'migration_failed');
        } catch (Throwable) {
            // The state stays "migrations", which is treated as an interrupted run after the boundary (same safety).
        }
        update_history_add('migration_failed', $ctx->from, $ctx->to, 'Migration error; SQL was not rolled back; backup=' . $ctx->backup . '; ' . $e->getMessage(), $ctx->updateId);
        throw new UpdateMigrationFailure('Files were deployed, but a migration failed. SQL was not rolled back. Maintenance mode remains enabled. Database backup: ' . $ctx->dbBackup . '. Error: ' . $e->getMessage());
    }
    // UE-2026-11: which migrations this update ran, for the manual Revert (old code on a migrated schema needs an
    // explicit acknowledgement). A failed write is not fatal: a missing file is treated as "migrations may have run".
    $json = (string)json_encode(['update_id' => $ctx->updateId, 'migrations' => array_values($ran)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (update_write_atomic($ctx->backup . '/migrations.json', $json)) {
        @chmod($ctx->backup . '/migrations.json', 0640);
    }
    return $ran;
}

/** Every package file must exist with its manifest hash. */
function update_verify_deployed(UpdateApplyContext $ctx, array $m): void
{
    foreach ($m['files'] as $f) {
        $p = $ctx->root . '/' . $f['path'];
        if (!is_file($p) || !hash_equals($f['sha256'], hash_file('sha256', $p))) {
            throw new RuntimeException(t('err_post_integrity', ['path' => $f['path']]));
        }
    }
    // UE-2026-11: every path the package deletes must really be gone.
    foreach ($m['delete'] as $rel) {
        if (update_path_state($ctx->root . '/' . $rel) !== null) {
            throw new RuntimeException(t('err_post_integrity', ['path' => $rel]));
        }
    }
}

/**
 * Finalisation after successful migrations (1C.3a, decision M2). Runs after the irreversible boundary, so it never
 * restores files: non-critical failures (OPcache reset, integrity baseline / CHECKSUMS) become warnings in the
 * "applied" entry. The "applied" entry itself is critical: if it cannot be persisted, maintenance stays on and
 * UpdateAppliedHistoryFailure is thrown (files and database stay as they are).
 * @param list<string> $migrations
 */
function update_finalize(UpdateApplyContext $ctx, array $migrations): void
{
    $warnings = [];
    try {
        // opcache_reset() reports failure by returning false (also when OPcache is disabled for this SAPI): never
        // treat that as a cleared cache.
        if (function_exists('opcache_reset') && @opcache_reset() !== true) {
            $warnings[] = 'OPcache reset returned false (cache not cleared: OPcache disabled for this SAPI or reset refused)';
        }
    } catch (Throwable $e) {
        $warnings[] = 'OPcache reset failed: ' . $e->getMessage();
    }
    try {
        foreach (update_integrity_baseline($ctx->to) as $problem) {
            $warnings[] = 'integrity baseline (CHECKSUMS): ' . $problem;
        }
    } catch (Throwable $e) {
        $warnings[] = 'integrity baseline (CHECKSUMS) failed: ' . $e->getMessage();
    }
    $detail = 'Backup ' . $ctx->backup . '; DB ' . $ctx->dbBackup . '; migrations ' . implode(',', $migrations)
        . ($warnings === [] ? '' : '; WARNING: ' . implode('; ', $warnings));
    if (!update_history_add('applied', $ctx->from, $ctx->to, $detail, $ctx->updateId)) {
        throw new UpdateAppliedHistoryFailure(t('err_update_history_write'));
    }
    // UE-2026-11: the run is complete: its state is removed (an earlier unresolved migration failure is resolved by
    // this successful fix-forward update). A manual maintenance flag that existed before the update is put back.
    if (!update_run_state_clear()) {
        throw new UpdateAppliedHistoryFailure(t('err_update_state_write'));
    }
    if ($ctx->previousFlag !== null && update_flag_is_manual($ctx->previousFlag)) {
        @file_put_contents($ctx->maintenance, $ctx->previousFlag, LOCK_EX);
    } else {
        @unlink($ctx->maintenance);
    }
    $GLOBALS['LAST_UPDATE_BACKUP'] = $ctx->backup;
}

/**
 * 1C.2: state of one path. SHA-256 of a regular file, null when nothing exists there, 'not-a-file' when something
 * else (a folder) is in the way, 'unreadable' when the file cannot be hashed.
 */
function update_path_state(string $path): ?string
{
    clearstatcache(true, $path);
    if (is_file($path)) {
        $sha = @hash_file('sha256', $path);
        return $sha === false ? 'unreadable' : $sha;
    }
    return file_exists($path) || is_link($path) ? 'not-a-file' : null;
}

/** 1C.2: writes $content completely through "$path.tmp" (fsync) and renames it; false on any failure. */
function update_write_atomic(string $path, string $content): bool
{
    $tmp = $path . '.tmp';
    $h = @fopen($tmp, 'wb');
    if ($h === false) {
        return false;
    }
    $ok = fwrite($h, $content) === strlen($content) && fflush($h) && fsync($h);
    fclose($h);
    if (!$ok || !@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/**
 * 1C.2: rollback inventory of the running update, in the same shape as inventory.json.
 * @return array<string,mixed>
 */
function update_inventory_from_context(UpdateApplyContext $ctx): array
{
    $created = [];
    foreach (array_keys($ctx->created) as $rel) {
        $created[$rel] = $ctx->deployed[$rel] ?? '';
    }
    return [
        'update_id' => $ctx->updateId,
        'from' => $ctx->from,
        'to' => $ctx->to,
        'existing' => $ctx->existing,
        'created' => $created,
        'deployed' => $ctx->deployed,
        'deleted' => $ctx->deleted,
        'version_before' => $ctx->versionBackup,
    ];
}

/** @return list<string> package/deletion paths the rollback leaves alone because they are in no inventory list */
function update_inventory_untouched(array $inv): array
{
    $all = array_unique(array_merge(array_keys($inv['deployed']), $inv['deleted']));
    return array_values(array_diff($all, array_keys($inv['existing']), array_keys($inv['created'])));
}

/**
 * 1C.2: READ-ONLY pre-check of a rollback. Every inventory path is classified before anything is changed:
 * - existing file: "intact" (original hash), "restore" (absent, or still the deployed content, AND a backup copy with
 *   the original hash exists) or a problem (any other content, or no valid backup copy) — never overwritten;
 * - created file: "absent" (nothing to do), "remove" (still exactly the deployed content) or a problem (other
 *   content) — never deleted;
 * - VERSION (when it is not itself an inventory file): "intact", "version" (still the new version) or a problem.
 * @return array{actions:list<array<string,mixed>>, problems:list<array<string,mixed>>}
 */
function update_rollback_plan(string $root, string $backupDir, array $inv): array
{
    $actions = [];
    $problems = [];
    $newVersionSha = hash('sha256', $inv['to'] . "\n");
    foreach ($inv['existing'] as $rel => $sha) {
        $cur = update_path_state($root . '/' . $rel);
        $newShas = array_filter([$inv['deployed'][$rel] ?? null, $rel === 'VERSION' ? $newVersionSha : null]);
        if ($cur === $sha) {
            $actions[] = ['op' => 'intact', 'path' => $rel, 'expected_sha' => $sha, 'before_sha' => $cur];
            continue;
        }
        if ($cur !== null && !in_array($cur, $newShas, true)) {
            $problems[] = ['op' => 'restore', 'path' => $rel, 'expected_sha' => $sha, 'before_sha' => $cur, 'error' => 'unexpected_content'];
            continue;
        }
        $copy = $backupDir === '' ? null : update_path_state($backupDir . '/' . $rel);
        if ($copy !== $sha) {
            $problems[] = ['op' => 'restore', 'path' => $rel, 'expected_sha' => $sha, 'before_sha' => $cur, 'backup_sha' => $copy, 'error' => 'backup_copy_invalid'];
            continue;
        }
        $actions[] = ['op' => 'restore', 'path' => $rel, 'expected_sha' => $sha, 'before_sha' => $cur];
    }
    foreach ($inv['created'] as $rel => $sha) {
        $cur = update_path_state($root . '/' . $rel);
        if ($cur === null) {
            $actions[] = ['op' => 'absent', 'path' => $rel, 'expected_sha' => $sha, 'before_sha' => null];
        } elseif ($cur === $sha) {
            $actions[] = ['op' => 'remove', 'path' => $rel, 'expected_sha' => $sha, 'before_sha' => $cur];
        } else {
            $problems[] = ['op' => 'remove', 'path' => $rel, 'expected_sha' => $sha, 'before_sha' => $cur, 'error' => 'unexpected_content'];
        }
    }
    if (!isset($inv['existing']['VERSION'])) {
        $cur = is_file($root . '/VERSION') ? (string)@file_get_contents($root . '/VERSION') : null;
        if ($cur === $inv['version_before']) {
            $actions[] = ['op' => 'intact', 'path' => 'VERSION', 'expected' => $inv['version_before']];
        } elseif ($cur === $inv['to'] . "\n") {
            $actions[] = ['op' => 'version', 'path' => 'VERSION', 'expected' => $inv['version_before'], 'before' => $cur];
        } else {
            $problems[] = ['op' => 'version', 'path' => 'VERSION', 'expected' => $inv['version_before'], 'before' => $cur, 'error' => 'unexpected_content'];
        }
    }
    return ['actions' => $actions, 'problems' => $problems];
}

/** 1C.2: puts one verified backup copy back: copy to .rollback.tmp, check hash, rename, check hash again. */
function update_rollback_restore_one(string $dest, string $saved, string $sha): array
{
    $dir = dirname($dest);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        return ['ok' => false, 'error' => 'mkdir_failed'];
    }
    $tmp = $dest . '.rollback.tmp';
    if (!@copy($saved, $tmp)) {
        @unlink($tmp);
        return ['ok' => false, 'error' => 'copy_failed'];
    }
    if (update_path_state($tmp) !== $sha) {
        @unlink($tmp);
        return ['ok' => false, 'error' => 'copy_hash_mismatch'];
    }
    if (!@rename($tmp, $dest)) {
        @unlink($tmp);
        return ['ok' => false, 'error' => 'rename_failed'];
    }
    return ['ok' => true];
}

/**
 * 1C.2: executes ONLY the actions of a completed plan (paths with a problem are not touched), then checks every
 * inventory path again.
 * @return array{operations:list<array<string,mixed>>, final:list<array<string,mixed>>, ok:bool}
 */
function update_rollback_execute(string $root, string $backupDir, array $inv, array $plan): array
{
    $operations = [];
    foreach ($plan['actions'] as $a) {
        $dest = $root . '/' . $a['path'];
        // Revalidate immediately before any write or delete: the path must still be exactly what the plan observed.
        if (in_array($a['op'], ['restore', 'remove'], true) && update_path_state($dest) !== $a['before_sha']) {
            $a['ok'] = false;
            $a['error'] = 'changed_since_check';
            $a['now_sha'] = update_path_state($dest);
            $operations[] = $a;
            continue;
        }
        if ($a['op'] === 'version' && (is_file($root . '/VERSION') ? (string)@file_get_contents($root . '/VERSION') : null) !== $a['before']) {
            $a['ok'] = false;
            $a['error'] = 'changed_since_check';
            $operations[] = $a;
            continue;
        }
        if ($a['op'] === 'restore') {
            $a += update_rollback_restore_one($dest, $backupDir . '/' . $a['path'], (string)$a['expected_sha']);
        } elseif ($a['op'] === 'remove') {
            $removed = @unlink($dest);
            clearstatcache(true, $dest);
            $a['ok'] = $removed && !file_exists($dest);
            if (!$a['ok']) {
                $a['error'] = 'unlink_failed';
            }
        } elseif ($a['op'] === 'version') {
            $a['ok'] = update_write_atomic($root . '/VERSION', $inv['version_before']);
            if (!$a['ok']) {
                $a['error'] = 'version_write_failed';
            }
        } else {
            $a['ok'] = true;
        }
        $operations[] = $a;
    }
    $final = [];
    foreach ($inv['existing'] as $rel => $sha) {
        $after = update_path_state($root . '/' . $rel);
        $final[] = ['path' => $rel, 'expected_sha' => $sha, 'after_sha' => $after, 'ok' => $after === $sha];
    }
    foreach (array_keys($inv['created']) as $rel) {
        $after = update_path_state($root . '/' . $rel);
        $final[] = ['path' => $rel, 'expected' => 'absent', 'after_sha' => $after, 'ok' => $after === null];
    }
    $version = is_file($root . '/VERSION') ? (string)@file_get_contents($root . '/VERSION') : null;
    $final[] = ['path' => 'VERSION', 'expected' => $inv['version_before'], 'actual' => $version, 'ok' => $version === $inv['version_before']];
    $ok = true;
    foreach (array_merge($operations, $final) as $row) {
        $ok = $ok && $row['ok'] === true;
    }
    return ['operations' => $operations, 'final' => $final, 'ok' => $ok];
}

/** 1C.2: writes a rollback report (one file per attempt) to the backup folder, or to history/ when that fails. */
function update_rollback_report(array $report, string $backupDir): ?string
{
    $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return null;
    }
    // Names sort in creation order (microseconds), so the latest attempt is always the last file.
    $now = microtime(true);
    $name = 'rollback-report-' . date('Ymd-His', (int)$now) . '-' . sprintf('%06d', (int)(($now - floor($now)) * 1000000)) . '-' . bin2hex(random_bytes(3)) . '.json';
    $fallbackName = 'rollback-report-' . preg_replace('/[^0-9A-Za-z.-]/', '_', (string)($report['update_id'] ?? '')) . '-' . substr($name, 16);
    foreach ([[$backupDir, $name], [update_storage('history'), $fallbackName]] as [$dir, $file]) {
        if ($dir !== '' && is_dir($dir) && update_write_atomic($dir . '/' . $file, $json)) {
            return $dir . '/' . $file;
        }
    }
    return null;
}

/**
 * 1C.2: one rollback attempt (plan unless given, execute, report). "verified" only when the plan had no problem, every
 * operation and the final check passed AND the report was written.
 * @return array{verified:bool, report_path:?string, summary:string, problems:list<array<string,mixed>>}
 */
function update_rollback_run(string $kind, string $root, string $backupDir, string $stageDir, array $inv, ?Throwable $trigger, ?array $plan = null): array
{
    $started = date('c');
    $plan ??= update_rollback_plan($root, $backupDir, $inv);
    $exec = update_rollback_execute($root, $backupDir, $inv, $plan);
    if (function_exists('opcache_reset')) {
        @opcache_reset();
    }
    $done = $plan['problems'] === [] && $exec['ok'];
    $report = [
        'format' => 1,
        'kind' => $kind,
        'update_id' => $inv['update_id'],
        'from' => $inv['from'],
        'to' => $inv['to'],
        'started_at' => $started,
        'finished_at' => date('c'),
        'result' => $done ? 'verified' : 'incomplete',
        'operations' => $exec['operations'],
        'problems' => $plan['problems'],
        'final' => $exec['final'],
        'untouched' => update_inventory_untouched($inv),
        'backup_dir' => $backupDir,
        'staging_dir' => $stageDir,
    ];
    if ($trigger !== null) {
        $report['trigger'] = ['class' => get_class($trigger), 'message' => $trigger->getMessage()];
    }
    $path = update_rollback_report($report, $backupDir);
    $failed = count(array_filter($exec['operations'], static fn (array $o): bool => $o['ok'] !== true));
    $summary = sprintf(
        'Rollback %s: %d operations ok, %d failed, %d refused; report %s',
        $done && $path !== null ? 'verified' : 'incomplete',
        count($exec['operations']) - $failed,
        $failed,
        count($plan['problems']),
        $path ?? 'NOT WRITTEN'
    );
    return ['verified' => $done && $path !== null, 'report_path' => $path, 'summary' => $summary, 'problems' => $plan['problems']];
}

/** 1C.2: makes sure maintenance mode stays on after an incomplete recovery. */
function update_rollback_keep_maintenance(string $flag, string $updateId): bool
{
    if (is_file($flag)) {
        return true;
    }
    $data = (string)json_encode(['rollback_incomplete' => $updateId, 'at' => date('c')]);
    return file_put_contents($flag, $data, LOCK_EX) === strlen($data);
}

/** 1C.2: history entry and maintenance flag after a rollback attempt; returns whether it was verified. */
/**
 * UE-2026-11: $restore (when given) carries the run state of this rollback ('state') and what existed before the run
 * ('previous_flag', 'previous_state'). A verified rollback puts those back instead of simply deleting the flag, so an
 * earlier unresolved failure or a manual maintenance keeps its maintenance; an incomplete one records the
 * "rollback_incomplete" run state, which blocks switching maintenance off.
 * @param array<string,mixed>|null $restore
 */
function update_rollback_conclude(array $run, string $from, string $to, string $updateId, string $flag, string $detail, ?array $restore = null): bool
{
    if ($run['verified']) {
        // The "rolled back" entry decides what the next Revert may do, so it must be persisted BEFORE maintenance ends.
        if (!update_history_add('rolled back', $from, $to, $detail . '; ' . $run['summary'], $updateId)) {
            update_rollback_keep_maintenance($flag, $updateId);
            throw new UpdateRollbackHistoryFailure(t('err_rollback_history_write'));
        }
        if ($restore !== null) {
            try {
                update_restore_previous($restore['previous_flag'] ?? null, $restore['previous_state'] ?? null);
            } catch (Throwable $e) {
                update_rollback_keep_maintenance($flag, $updateId);
                throw $e;
            }
            return true;
        }
        if (is_file($flag)) {
            @unlink($flag); // if this fails, the Updates page keeps showing "update maintenance active" (1C.5)
        }
        return true;
    }
    if ($restore !== null) {
        try {
            update_run_state_write(['phase' => 'rollback_incomplete', 'report' => $run['report_path']] + (array)$restore['state']);
        } catch (Throwable) {
            // The state stays "rollback" and is reported as an interrupted rollback: maintenance stays on either way.
        }
    }
    $kept = update_rollback_keep_maintenance($flag, $updateId);
    update_history_add('rollback_incomplete', $from, $to, $detail . '; ' . $run['summary'] . ($kept ? '; maintenance mode stays on' : '; WARNING: maintenance.flag could not be written'), $updateId);
    return false;
}

/**
 * Rollback after a file/deployment failure (not after UpdateMigrationFailure). 1C.2: verifiable. Only paths of the
 * inventory are considered ($existing restored, $created removed); a full read-only plan runs first, unexpected content
 * is never overwritten or deleted, every operation is checked and a report is written. "rolled back" only when all of
 * it is verified; otherwise "rollback_incomplete" with maintenance kept on and backup/staging preserved.
 * This function never throws: the caller always rethrows the ORIGINAL exception.
 */
function update_rollback_files(UpdateApplyContext $ctx, Throwable $e): void
{
    try {
        update_history_add('failed', $ctx->from, $ctx->to, 'File deployment failed: ' . $e->getMessage(), $ctx->updateId);
        $restore = null;
        if ($ctx->startedAt !== '') {
            // UE-2026-11: run started through update_apply(): record the rollback phase (an interruption from here on is
            // recovered from the inventory) and restore what existed before the run once the rollback is verified.
            $restore = ['state' => update_ctx_state($ctx), 'previous_flag' => $ctx->previousFlag, 'previous_state' => $ctx->previousState];
            // Before the deploy phase no application file changed: the recorded phase stays (prepare/backup), so an
            // interruption of this rollback is recovered as "nothing changed" (VERSION checked).
            if ($ctx->deployStarted) {
                try {
                    update_run_state_phase($ctx, 'rollback');
                } catch (Throwable) {
                    // Not fatal: the deploy phase stays recorded and is recovered the same way.
                }
            }
        }
        // Roll back files only for file/deployment failures. SQL migrations are deliberately not reversed.
        $run = update_rollback_run('auto', $ctx->root, is_dir($ctx->backup) ? $ctx->backup : '', $ctx->stage, update_inventory_from_context($ctx), $e);
        update_rollback_conclude($run, $ctx->from, $ctx->to, $ctx->updateId, $ctx->maintenance, $e->getMessage(), $restore);
    } catch (Throwable $secondary) {
        try {
            update_rollback_keep_maintenance($ctx->maintenance, $ctx->updateId);
            update_history_add('rollback_incomplete', $ctx->from, $ctx->to, 'Rollback error: ' . $secondary->getMessage() . '; original error: ' . $e->getMessage(), $ctx->updateId);
        } catch (Throwable) {
            // Nothing more can be recorded; the original exception is still rethrown by update_apply().
        }
    }
}

/**
 * Applies a validated package: lock, context, folders, maintenance, database and file backup, staging, swap,
 * deletions, installer removal, VERSION, integrity check, migrations, finalisation. Before the migrations any failure
 * rolls the files back (verifiably, 1C.2); from the start of the migrations on (1C.3a) no failure restores files.
 */
function update_apply(string $zipPath, array $m): void
{
    try {
        $lock = update_lock_acquire();
    } catch (Throwable $e) {
        update_audit_append(['event' => 'refused', 'operation' => 'apply', 'to' => (string)($m['version'] ?? ''), 'reason' => 'update lock held by another run']);
        throw $e;
    }
    update_run_unbounded();
    try {
        $ctx = update_apply_context($m);
        // UE-2026-11: no new run while an earlier one is interrupted, being rolled back or not verifiably rolled back.
        // Only an unresolved migration failure may be followed by a (fix-forward) update. Checked BEFORE the try block
        // below, so a refusal never triggers a rollback or touches the earlier run's maintenance flag.
        $previous = update_run_state_read();
        if ($previous !== null && !in_array($previous['phase'], ['migration_failed', 'finalize_failed'], true)) {
            update_audit_append(['event' => 'refused', 'operation' => 'apply', 'to' => $ctx->to, 'reason' => 'unresolved run state ' . $previous['phase'], 'blocking_update_id' => $previous['update_id']]);
            throw new RuntimeException(t('err_update_state_unresolved', ['phase' => (string)$previous['phase']]));
        }
        if ($previous !== null) {
            unset($previous['previous_state'], $previous['previous_flag']);
        }
        $ctx->previousState = $previous;
        $flagNow = is_file($ctx->maintenance) ? @file_get_contents($ctx->maintenance) : null;
        $ctx->previousFlag = $flagNow === false ? '' : $flagNow;
        $ctx->startedAt = date('c');
        // UE-2026-11: "started" is recorded by the run itself, with its update_id, after the lock is held and before
        // anything is created; an attempt that cannot be recorded does not start (nothing to roll back).
        if (!update_history_add('started', $ctx->from, $ctx->to, 'Package validated; update ' . $ctx->updateId, $ctx->updateId)) {
            throw new RuntimeException(t('err_update_history_start'));
        }
    } catch (Throwable $e) {
        update_lock_release($lock);
        throw $e;
    }
    try {
        update_prepare_dirs($ctx);
        update_run_state_phase($ctx, 'prepare');
        update_maintenance_begin($ctx);
        update_run_state_phase($ctx, 'backup');
        update_backup_database($ctx, $m);
        update_backup_files($ctx, $m);
        update_stage_files($ctx, $zipPath, $m);
        // UE-2026-11: from here on application files change; an interruption is recovered from inventory.json.
        update_run_state_phase($ctx, 'deploy');
        $ctx->deployStarted = true;
        update_swap_files($ctx, $m);
        update_delete_files($ctx, $m);
        update_remove_installer($ctx);
        update_write_version($ctx);
        // 1C.3a: the deployed files are verified BEFORE any migration; a mismatch is still a plain file rollback.
        update_verify_deployed($ctx, $m);
        update_run_state_phase($ctx, 'migrations');
        $migrations = update_run_migrations($ctx);
        update_run_state_phase($ctx, 'finalize');
        update_finalize($ctx, $migrations);
    } catch (Throwable $e) {
        if ($e instanceof UpdateMigrationFailure) {
            throw $e;
        }
        if ($ctx->migrationsStarted) {
            // After the boundary: never restore old files. Keep maintenance on and let the caller see the error.
            update_rollback_keep_maintenance($ctx->maintenance, $ctx->updateId);
            try {
                update_run_state_phase($ctx, 'finalize_failed');
            } catch (Throwable) {
                // The running phase stays recorded: treated as an interrupted run after the boundary (same safety).
            }
            throw $e;
        }
        update_rollback_files($ctx, $e);
        throw $e;
    } finally {
        update_lock_release($lock);
    }
}

/**
 * UE-2026-11: recovery of an interrupted run (the process died while a running phase was recorded). Lock first; the
 * decision depends only on the recorded phase:
 * - prepare/backup: no application file had changed. VERSION must still be the old one; the earlier state and
 *   maintenance flag are put back ("interrupted" + "recovered" in the history).
 * - deploy/rollback: the files are rolled back from the verified inventory.json exactly like the automatic rollback
 *   (read-only plan first, unexpected content never overwritten, verified, report written). Leftover temporary
 *   copies of the run are removed first. Not verified = "rollback_incomplete", maintenance stays on.
 * - migrations/finalize: the database may be partly migrated; nothing is restored. The state becomes
 *   "migration_failed"/"finalize_failed", maintenance stays on and can only end once no migration is pending and
 *   the deployed files verify (update_maintenance_exit_blockers()).
 * @return string the outcome: recovered | rolled_back | rollback_incomplete | migration_failed | finalize_failed
 */
function update_recover_interrupted(): string
{
    try {
        $lock = update_lock_acquire();
    } catch (Throwable $e) {
        update_audit_append(['event' => 'refused', 'operation' => 'recover', 'reason' => 'update lock held by another run']);
        throw $e;
    }
    update_run_unbounded();
    try {
        return update_recover_interrupted_locked();
    } finally {
        update_lock_release($lock);
    }
}

/** Body of update_recover_interrupted(); the caller holds the update lock. */
function update_recover_interrupted_locked(): string
{
    $state = update_run_state_read();
    if ($state === null || !in_array($state['phase'], update_running_phases(), true)) {
        throw new RuntimeException(t('err_update_nothing_to_recover'));
    }
    $phase = (string)$state['phase'];
    $id = (string)$state['update_id'];
    $from = (string)($state['from'] ?? '');
    $to = (string)($state['to'] ?? '');
    $flag = update_storage('maintenance.flag');
    update_rollback_keep_maintenance($flag, $id);
    update_history_add('interrupted', $from, $to, 'Update run interrupted during phase ' . $phase . '; recovery started', $id);
    $base = $state;
    unset($base['phase'], $base['report']);
    if (in_array($phase, ['prepare', 'backup'], true)) {
        $versionBefore = (string)@file_get_contents((string)($state['backup'] ?? '') . '/VERSION.before');
        $now = (string)@file_get_contents(update_root() . '/VERSION');
        if (trim($now) !== $from || ($versionBefore !== '' && $now !== $versionBefore)) {
            update_run_state_write(['phase' => 'rollback_incomplete'] + $base);
            update_history_add('rollback_incomplete', $from, $to, 'Interrupted before deployment, but VERSION is not the previous version; nothing restored; maintenance mode stays on', $id);
            return 'rollback_incomplete';
        }
        $previousState = is_array($state['previous_state'] ?? null) ? $state['previous_state'] : null;
        $previousFlag = is_string($state['previous_flag'] ?? null) ? $state['previous_flag'] : null;
        if (!update_history_add('recovered', $from, $to, 'Interrupted before any application file changed; previous state restored', $id)) {
            throw new UpdateRollbackHistoryFailure(t('err_rollback_history_write'));
        }
        update_restore_previous($previousFlag, $previousState);
        return 'recovered';
    }
    if (in_array($phase, ['migrations', 'finalize'], true)) {
        $final = $phase === 'migrations' ? 'migration_failed' : 'finalize_failed';
        update_run_state_write(['phase' => $final] + $base);
        update_history_add('migration_failed', $from, $to, 'Update run interrupted during phase ' . $phase . '; the database may be partly migrated; files are NOT restored; maintenance mode stays on', $id);
        return $final;
    }
    // deploy / rollback: restore the files from the verified inventory.
    $backup = (string)($state['backup'] ?? '');
    $inv = is_dir($backup) ? update_read_inventory($backup, $id, $to) : null;
    if ($inv === null) {
        update_run_state_write(['phase' => 'rollback_incomplete'] + $base);
        update_history_add('rollback_incomplete', $from, $to, 'Interrupted run cannot be rolled back: no verified inventory.json; maintenance mode stays on', $id);
        return 'rollback_incomplete';
    }
    update_run_state_write(['phase' => 'rollback'] + $base);
    $root = update_root();
    // Temporary copies of this run (regular files or anything else that is not a folder) are removed first.
    $leftovers = [$root . '/VERSION.tmp'];
    foreach (array_keys($inv['deployed']) as $rel) {
        $leftovers[] = $root . '/' . $rel . '.fnupdate.tmp';
        $leftovers[] = $root . '/' . $rel . '.rollback.tmp';
    }
    foreach ($leftovers as $tmp) {
        clearstatcache(true, $tmp);
        if ((file_exists($tmp) || is_link($tmp)) && !is_dir($tmp)) {
            @unlink($tmp);
        }
    }
    $run = update_rollback_run('recovery', $root, $backup, (string)($state['stage'] ?? ''), $inv, null);
    $restore = [
        'state' => $base,
        'previous_flag' => is_string($state['previous_flag'] ?? null) ? $state['previous_flag'] : null,
        'previous_state' => is_array($state['previous_state'] ?? null) ? $state['previous_state'] : null,
    ];
    if (($state['kind'] ?? 'apply') === 'manual') {
        // A manual Revert never changes what existed before it except the flag it set itself.
        $restore['previous_flag'] = null;
    }
    $ok = update_rollback_conclude($run, $from, $to, $id, $flag, 'Recovery of an interrupted run (phase ' . $phase . ')', $restore);
    return $ok ? 'rolled_back' : 'rollback_incomplete';
}

/**
 * 1C.2: reads and checks the inventory.json of one update. Null when the backup is legacy or not trustworthy.
 * @return array<string,mixed>|null
 */
function update_read_inventory(string $backupDir, string $updateId, string $to): ?array
{
    $inv = json_decode((string)@file_get_contents($backupDir . '/inventory.json'), true);
    if (!is_array($inv) || ($inv['format'] ?? null) !== 1 || ($inv['update_id'] ?? null) !== $updateId || ($inv['to'] ?? null) !== $to
        || ($inv['backup_complete'] ?? false) !== true || !is_string($inv['version_before'] ?? null) || !is_string($inv['from'] ?? null)) {
        return null;
    }
    foreach (['existing', 'created', 'deployed', 'deleted'] as $key) {
        if (!is_array($inv[$key] ?? null)) {
            return null;
        }
    }
    foreach (['existing', 'created', 'deployed'] as $key) {
        foreach ($inv[$key] as $rel => $sha) {
            if (!is_string($rel) || !update_safe_path($rel) || !is_string($sha) || !preg_match('/^[0-9a-f]{64}$/', $sha)) {
                return null;
            }
        }
    }
    foreach ($inv['deleted'] as $rel) {
        if (!is_string($rel) || !update_safe_path($rel)) {
            return null;
        }
    }
    // Consistency between the lists.
    $deployed = $inv['deployed'];
    $deleted = $inv['deleted'];
    if (count(array_unique($deleted)) !== count($deleted) || array_intersect($deleted, array_keys($deployed)) !== []
        || array_intersect_key($inv['existing'], $inv['created']) !== []) {
        return null;
    }
    foreach ($inv['created'] as $rel => $sha) {
        if (($deployed[$rel] ?? null) !== $sha) {
            return null; // a created file must be a package file with the same hash
        }
    }
    foreach (array_keys($deployed) as $rel) {
        if (!isset($inv['existing'][$rel]) && !isset($inv['created'][$rel])) {
            return null; // every package file either existed (backed up) or was created
        }
    }
    foreach (array_keys($inv['existing']) as $rel) {
        if (!isset($deployed[$rel]) && !in_array($rel, $deleted, true)) {
            return null; // a backed-up file must be replaced or deleted by the package
        }
    }
    // Consistency with the validated manifest stored in the same backup.
    $manifest = json_decode((string)@file_get_contents($backupDir . '/manifest.json'), true);
    if (!is_array($manifest) || ($manifest['version'] ?? null) !== $to || !is_array($manifest['files'] ?? null) || !is_array($manifest['delete'] ?? [])) {
        return null;
    }
    $manifestFiles = [];
    foreach ($manifest['files'] as $f) {
        if (!is_array($f) || !is_string($f['path'] ?? null) || !is_string($f['sha256'] ?? null)) {
            return null;
        }
        $manifestFiles[$f['path']] = $f['sha256'];
    }
    ksort($manifestFiles);
    ksort($deployed);
    if ($manifestFiles !== $deployed || array_values((array)($manifest['delete'] ?? [])) !== array_values($deleted)) {
        return null;
    }
    // Consistency with the backup itself.
    if ((string)@file_get_contents($backupDir . '/VERSION.before') !== $inv['version_before']) {
        return null;
    }
    if (isset($inv['existing']['VERSION']) && $inv['existing']['VERSION'] !== hash('sha256', $inv['version_before'])) {
        return null;
    }
    foreach ($inv['existing'] as $rel => $sha) {
        if (update_path_state($backupDir . '/' . $rel) !== $sha) {
            return null; // every original must have its verified copy
        }
    }
    return $inv;
}

/**
 * 1C.2: manual Revert of the latest update (no authentication here: see update_rollback_latest()).
 * The update is found by its own update_id (never by "newest folder of that version"); legacy backups without a
 * trustworthy inventory and updates whose migration failed are refused; a full read-only pre-check must pass before
 * anything changes, and the files are then restored like the automatic rollback, under maintenance.
 * @return string path of the rollback report
 */
function update_revert_latest_files(bool $schemaAcknowledged = false): string
{
    // The lock is taken FIRST: history and inventory are read, and the decision is made, only while it is held.
    try {
        $lock = update_lock_acquire();
    } catch (Throwable $e) {
        update_audit_append(['event' => 'refused', 'operation' => 'revert', 'reason' => 'update lock held by another run']);
        throw $e;
    }
    update_run_unbounded();
    try {
        return update_revert_latest_locked($schemaAcknowledged);
    } finally {
        update_lock_release($lock);
    }
}

/** Body of update_revert_latest_files(); the caller holds the update lock. */
function update_revert_latest_locked(bool $schemaAcknowledged = false): string
{
    // UE-2026-11: no Revert while a run is in progress/interrupted or after a failure past the migration boundary.
    // Only a "rollback_incomplete" state may be retried by the Revert.
    $runState = update_run_state_read();
    if ($runState !== null && $runState['phase'] !== 'rollback_incomplete') {
        update_audit_append(['event' => 'refused', 'operation' => 'revert', 'reason' => 'unresolved run state ' . $runState['phase']]);
        throw new RuntimeException(t('err_update_state_unresolved', ['phase' => (string)$runState['phase']]));
    }
    $hist = json_decode((string)@file_get_contents(update_history_file()), true) ?: [];
    $failedIds = [];
    foreach ($hist as $h) {
        // UE-2026-11: an interrupted run that was rolled back by the recovery counts like a failed attempt.
        if (in_array($h['status'] ?? '', ['failed', 'interrupted'], true) && (string)($h['update_id'] ?? '') !== '') {
            $failedIds[(string)$h['update_id']] = true;
        }
    }
    $target = null;
    $recoveredIds = [];
    foreach ($hist as $h) { // newest first
        $status = (string)($h['status'] ?? '');
        $id = (string)($h['update_id'] ?? '');
        if ($status === 'rolled back') {
            if ($id !== '' && isset($failedIds[$id])) {
                $recoveredIds[$id] = true; // a failed attempt that was recovered: the update before it is still current
                continue;
            }
            throw new RuntimeException(t('err_no_update_revert')); // the latest update was already reverted
        }
        if (!in_array($status, ['applied', 'migration_failed', 'rollback_incomplete'], true) || ($id !== '' && isset($recoveredIds[$id]))) {
            continue;
        }
        $target = $h;
        break;
    }
    if ($target === null) {
        throw new RuntimeException(t('err_no_update_revert'));
    }
    if ($target['status'] === 'migration_failed') {
        throw new RuntimeException(t('err_revert_migration_failed'));
    }
    $id = (string)($target['update_id'] ?? '');
    $to = (string)($target['to'] ?? '');
    if (!preg_match('/^\d{8}-\d{6}-[0-9a-f]{8}$/', $id) || !preg_match('/^[0-9A-Za-z.+-]+$/', $to)) {
        throw new RuntimeException(t('err_revert_legacy_backup'));
    }
    $backup = update_storage('backup/' . $to . '-' . $id);
    $inv = is_dir($backup) ? update_read_inventory($backup, $id, $to) : null;
    if ($inv === null || $inv['from'] !== (string)($target['from'] ?? '')) {
        throw new RuntimeException(t('err_revert_legacy_backup'));
    }
    if ($runState !== null && $runState['update_id'] !== $id) {
        throw new RuntimeException(t('err_update_state_unresolved', ['phase' => (string)$runState['phase']]));
    }
    // UE-2026-11: database migrations are never reverted. When this update ran migrations, or when that cannot be
    // confirmed (no migrations.json), the old code would run on the migrated schema: explicit acknowledgement needed.
    $migrationsRan = update_backup_migrations_ran($backup);
    if ($migrationsRan !== false && !$schemaAcknowledged) {
        update_audit_append(['event' => 'refused', 'operation' => 'revert', 'update_id' => $id, 'reason' => 'schema acknowledgement missing (migrations ' . ($migrationsRan === null ? 'unknown' : 'ran') . ')']);
        throw new RuntimeException(t('err_revert_schema_ack'));
    }
    $root = update_root();
    $flag = update_storage('maintenance.flag');
    $plan = update_rollback_plan($root, $backup, $inv);
    if ($plan['problems'] !== []) {
        $path = update_rollback_report([
            'format' => 1, 'kind' => 'manual', 'update_id' => $id, 'from' => $inv['from'], 'to' => $to,
            'started_at' => date('c'), 'result' => 'refused', 'problems' => $plan['problems'], 'backup_dir' => $backup,
        ], $backup);
        throw new RuntimeException(t('err_revert_state_changed', ['path' => app_relative_path_text((string)$path)]));
    }
    $flagBefore = is_file($flag) ? @file_get_contents($flag) : null;
    if (!update_rollback_keep_maintenance($flag, $id)) {
        throw new RuntimeException(t('maintenance_flag_write_failed'));
    }
    $stage = update_storage('staging/' . $to . '-' . $id);
    $stateBase = ['format' => 1, 'kind' => 'manual', 'update_id' => $id, 'from' => $inv['from'], 'to' => $to, 'backup' => $backup,
        'stage' => $stage, 'started_at' => date('c'), 'previous_flag' => null, 'previous_state' => null];
    update_run_state_write(['phase' => 'rollback'] + $stateBase);
    $run = update_rollback_run('manual', $root, $backup, $stage, $inv, null, $plan);
    $note = 'Manual revert. Database migrations are NOT reverted' . ($migrationsRan === false ? ' (this update ran none)' : ' (acknowledged by the administrator)') . '. Files restored from ' . $backup;
    // A manual maintenance flag that existed before the Revert stays; an updater flag ends with the verified Revert.
    $restore = ['state' => $stateBase, 'previous_flag' => is_string($flagBefore) && update_flag_is_manual($flagBefore) ? $flagBefore : null, 'previous_state' => null];
    if (!update_rollback_conclude($run, $inv['from'], $to, $id, $flag, $note, $restore)) {
        throw new RuntimeException(t('err_rollback_incomplete', ['path' => app_relative_path_text((string)$run['report_path'])]));
    }
    return (string)$run['report_path'];
}

/**
 * UE-2026-11: whether the update of this backup ran database migrations: true/false from migrations.json, null when
 * that file is missing or unreadable (legacy backup, or the write failed): unknown is never treated as "none".
 */
function update_backup_migrations_ran(string $backupDir): ?bool
{
    $data = json_decode((string)@file_get_contents($backupDir . '/migrations.json'), true);
    if (!is_array($data) || !is_array($data['migrations'] ?? null)) {
        return null;
    }
    return $data['migrations'] !== [];
}

/** Manual Revert: admin password check, then update_revert_latest_files() (1C.2; UE-2026-11: audited, schema acknowledgement). */
function update_rollback_latest(string $password, bool $schemaAcknowledged = false): void
{
    $u = require_perm('admin.updates');
    update_require_admin_password($u, $password, 'revert');
    update_revert_latest_files($schemaAcknowledged);
}

/** UE-2026-11: recovery of an interrupted run from the Updates page (admin password, audited). */
function update_recover_latest(string $password): string
{
    $u = require_perm('admin.updates');
    update_require_admin_password($u, $password, 'recover');
    return update_recover_interrupted();
}
/**
 * 1C.2: true when a backup folder must be kept as evidence by the cleanup: its latest rollback report (in the folder or
 * the history/ fallback, matched by update_id) is not verified or unreadable, or the history shows that the latest
 * rollback event of that update is not a verified "rolled back". "refused" reports changed nothing and are ignored.
 */
function update_backup_has_incomplete_rollback(string $dir): bool
{
    $updateId = preg_match('/-(\d{8}-\d{6}-[0-9a-f]{8})$/', basename($dir), $mm) ? $mm[1] : '';
    $reports = glob($dir . '/rollback-report-*.json') ?: [];
    if ($updateId !== '') {
        $reports = array_merge($reports, glob(update_storage('history') . '/rollback-report-' . $updateId . '-*.json') ?: []);
    }
    $latest = null;
    $latestKey = '';
    foreach ($reports as $file) {
        $r = json_decode((string)@file_get_contents($file), true);
        if (!is_array($r)) {
            return true; // cannot be confirmed: keep
        }
        if (($r['result'] ?? '') === 'refused') {
            continue;
        }
        $key = preg_match('/(\d{8}-\d{6}-\d{6})-[0-9a-f]{6}\.json$/', $file, $km) ? $km[1] : '';
        if ($latest === null || strcmp($key, $latestKey) > 0) {
            $latest = $r;
            $latestKey = $key;
        }
    }
    if ($latest !== null && ($latest['result'] ?? '') !== 'verified') {
        return true;
    }
    if ($updateId !== '') {
        // A missing history file means "no history"; an existing one that cannot be read or decoded into a list of
        // entries means the rollback state cannot be confirmed, so the backup is kept.
        $file = update_history_file();
        $hist = [];
        if (file_exists($file)) {
            $raw = @file_get_contents($file);
            $hist = $raw === false ? null : json_decode($raw, true);
            if (!is_array($hist) || !array_is_list($hist)) {
                return true;
            }
            foreach ($hist as $h) {
                if (!is_array($h)) {
                    return true;
                }
            }
        }
        foreach ($hist as $h) { // newest first
            if ((string)($h['update_id'] ?? '') !== $updateId || !in_array($h['status'] ?? '', ['failed', 'interrupted', 'recovered', 'rolled back', 'rollback_incomplete'], true)) {
                continue;
            }
            // a failure or incomplete rollback without a later verified one (UE-2026-11: "recovered" = interrupted run
            // that had changed nothing, verified by the recovery)
            return !in_array($h['status'], ['rolled back', 'recovered'], true);
        }
    }
    return false;
}
function update_cleanup_old_backups(): int { $n=0;foreach(glob(update_storage('backup/*'),GLOB_ONLYDIR)?:[] as $d)if(filemtime($d)<time()-90*86400&&!update_backup_has_incomplete_rollback($d)){$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $f){$f->isDir()?@rmdir($f->getPathname()):@unlink($f->getPathname());}@rmdir($d);$n++;}return $n; }

function update_remove_incoming(string $zipPath): void { $base=realpath(update_storage('incoming'));$real=realpath($zipPath);if($base&&$real&&str_starts_with($real,$base.DIRECTORY_SEPARATOR)&&is_file($real))@unlink($real); }
function update_cleanup_incoming(): int { $n=0;foreach(glob(update_storage('incoming').'/*.zip')?:[] as $f)if(is_file($f)&&filemtime($f)<time()-86400){@unlink($f);$n++;}return $n; }
/**
 * Switches off the updater's maintenance mode. UE-2026-11: refused (and audited) while update_maintenance_exit_blockers()
 * reports an unsafe state; when it closes an unresolved migration failure, the run state is resolved and recorded.
 */
function update_exit_maintenance(string $password): void
{
    $u = require_perm('admin.updates');
    update_require_admin_password($u, $password, 'maintenance_off');
    $version = trim((string)@file_get_contents(update_root() . '/VERSION'));
    $blockers = update_maintenance_exit_blockers();
    if ($blockers !== []) {
        update_audit_append(['event' => 'refused', 'operation' => 'maintenance_off', 'reason' => implode(', ', array_column($blockers, 0))]);
        throw new RuntimeException(t($blockers[0][0], $blockers[0][1]));
    }
    $state = update_run_state_read();
    if ($state !== null) {
        update_history_add('resolved', (string)($state['from'] ?? ''), (string)($state['to'] ?? ''), 'Unresolved ' . $state['phase'] . ' closed by the administrator: no pending migration, deployed files verified', (string)$state['update_id']);
        if (!update_run_state_clear()) {
            throw new RuntimeException(t('err_update_state_write'));
        }
    }
    $f = update_storage('maintenance.flag');
    if (is_file($f)) {
        @unlink($f);
    }
    update_history_add('maintenance_disabled', $version, $version, 'Maintenance mode manually disabled by Admin.');
}
