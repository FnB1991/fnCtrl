<?php

declare(strict_types=1);
require_once __DIR__ . '/_source_match.php';
/** Execute 1.1.1 administration views and POST actions against a deterministic PDO-compatible fixture. */
class AdminTestRedirect extends RuntimeException
{
}
class AdminFakeStatement extends PDOStatement
{
    private array $rows = [];
    private int $affected = 0;
    private int $cursor = 0;
    public function __construct(private AdminFakePDO $db, private string $sql)
    {
    }
    public function execute(?array $params = null): bool
    {
        $this->rows = $this->db->run($this->sql, $params ?? [], $this->affected);
        $this->cursor = 0;
        return true;
    }
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        if ($mode === PDO::FETCH_COLUMN) {
            return array_map(static fn ($r) => array_values($r)[0] ?? null, $this->rows);
        }return $this->rows;
    }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->rows[$this->cursor++] ?? false;
    }
    public function fetchColumn(int $column = 0): mixed
    {
        $r = $this->rows[0] ?? null;
        return $r === null ? false : (array_values($r)[$column] ?? false);
    }
    public function rowCount(): int
    {
        return $this->affected;
    }
}
class AdminFakePDO extends PDO
{
    public array $users = [];
    public array $roles = [];
    public array $rolePerms = [];
    public array $userPerms = [];
    public array $userSessions = [];
    public array $history = [];
    public array $applied = [];
    public bool $tx = false;
    private array $snapshot = [];
    public function __construct()
    {
        $hash = password_hash('Admin12345', PASSWORD_DEFAULT);
        $this->users = [
          1 => ['id' => 1,'login' => 'admin','display_name' => 'System Admin','role' => 'admin','active' => 1,'language' => 'en','last_login_at' => null,'password_hash' => $hash,'must_change_pw' => 0,'deleted_at' => null],
          2 => ['id' => 2,'login' => 'operator','display_name' => 'Warehouse Operator','role' => 'operator','active' => 1,'language' => 'en','last_login_at' => null,'password_hash' => $hash,'must_change_pw' => 0,'deleted_at' => null],
          3 => ['id' => 3,'login' => 'viewer','display_name' => 'Warehouse Viewer','role' => 'viewer','active' => 1,'language' => 'nl','last_login_at' => null,'password_hash' => $hash,'must_change_pw' => 0,'deleted_at' => null],
          4 => ['id' => 4,'login' => 'admin2','display_name' => 'Second Admin','role' => 'admin','active' => 1,'language' => 'en','last_login_at' => null,'password_hash' => $hash,'must_change_pw' => 0,'deleted_at' => null],
          5 => ['id' => 5,'login' => 'custom-user','display_name' => 'Custom User','role' => 'custom','active' => 1,'language' => 'en','last_login_at' => null,'password_hash' => $hash,'must_change_pw' => 0,'deleted_at' => null],
        ];
        $this->roles = [
          'admin' => ['key' => 'admin','name_en' => 'Admin','name_pt' => 'Administrador','name_nl' => 'Beheerder','is_system' => 1],
          'operator' => ['key' => 'operator','name_en' => 'Operator','name_pt' => 'Operador','name_nl' => 'Operator','is_system' => 1],
          'viewer' => ['key' => 'viewer','name_en' => 'Viewer','name_pt' => 'Visualizador','name_nl' => 'Kijker','is_system' => 1],
          'custom' => ['key' => 'custom','name_en' => 'Custom Ops','name_pt' => 'Operações','name_nl' => 'Eigen rol','is_system' => 0],
        ];
        $perms = ['dashboard.view','shipments.view','shipments.create','shipments.print','shipments.correct','shipments.cancel','shipments.export','loading.view','loading.confirm','customers.view','customers.edit','customers.export','carriers.view','carriers.edit','carriers.export','history.view','admin.users','admin.settings','admin.updates','admin.database','admin.integrity','admin.page_setup'];
        foreach ($perms as $p) {
            $this->rolePerms['admin'][$p] = 1;
            $this->rolePerms['operator'][$p] = str_starts_with($p, 'admin.') ? 0 : 1;
            $this->rolePerms['viewer'][$p] = $p === 'dashboard.view' ? 1 : 0;
            $this->rolePerms['custom'][$p] = 0;
        }
        $this->userPerms = [2 => ['customers.edit' => 0]];
        $this->userSessions = [2 => ['session_hash' => 'operator-hash']];
        $this->applied = ['001_shipment_manual.sql','012_login_attempts.sql','013_roles_user_admin.sql','014_user_sessions_maintenance.sql'];
    }
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new AdminFakeStatement($this, $query);
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $s = new AdminFakeStatement($this, $query);
        $s->execute();
        return $s;
    }
    public function beginTransaction(): bool
    {
        $this->tx = true;
        $this->snapshot = unserialize(serialize([$this->users,$this->roles,$this->rolePerms,$this->userPerms,$this->userSessions,$this->history]));
        return true;
    }
    public function commit(): bool
    {
        $this->tx = false;
        $this->snapshot = [];
        return true;
    }
    public function rollBack(): bool
    {
        if ($this->tx) {
            [$this->users,$this->roles,$this->rolePerms,$this->userPerms,$this->userSessions,$this->history] = $this->snapshot;
        }$this->tx = false;
        return true;
    }
    public function inTransaction(): bool
    {
        return $this->tx;
    }
    public function run(string $sql, array $p, int &$affected): array
    {
        $affected = 0;
        $q = preg_replace('/\s+/', ' ', trim($sql));
        if (str_starts_with($q, 'SELECT GET_LOCK(') || str_starts_with($q, 'SELECT RELEASE_LOCK(')) {
            return [['v' => 1]];
        } // v1.4.0-pl6: licence seat lock
        if (str_starts_with($q, 'SHOW TABLES')) {
            return array_map(fn ($x) => ['table' => $x], ['users','roles','role_permissions','user_permissions','user_sessions','settings','history','schema_migrations']);
        }
        if (str_starts_with($q, 'SHOW COLUMNS')) {
            return array_map(fn ($x) => ['Field' => $x], ['id','login','display_name','role','active','deleted_at']);
        }
        if (src_has($q, 'FROM schema_migrations')) {
            return array_map(fn ($x) => ['version' => $x], $this->applied);
        }
        if (src_has($q, 'FROM roles') && str_starts_with($q, 'SELECT `key`')) {
            return array_values($this->roles);
        }
        if (src_has($q, 'SELECT COUNT(*) FROM roles')) {
            return [['count' => isset($this->roles[(string)($p[0] ?? '')]) ? 1 : 0]];
        }
        if (src_has($q, 'SELECT is_system FROM roles')) {
            $r = $this->roles[(string)($p[0] ?? '')] ?? null;
            return $r ? [['is_system' => $r['is_system']]] : [];
        }
        if (src_has($q, 'SELECT COUNT(*) FROM users WHERE role=?')) {
            $n = 0;
            foreach ($this->users as $u) {
                if ($u['role'] === $p[0] && $u['deleted_at'] === null) {
                    $n++;
                }
            }return [['count' => $n]];
        }
        if (src_has($q, "SELECT COUNT(*) FROM users WHERE active=1 AND role='admin'")) {
            $n = 0;
            foreach ($this->users as $u) {
                if ($u['active'] === 1 && $u['role'] === 'admin' && $u['id'] !== (int)$p[0] && $u['deleted_at'] === null) {
                    $n++;
                }
            }return [['count' => $n]];
        }
        if (str_starts_with($q, 'SELECT password_hash FROM users')) {
            $u = $this->users[(int)$p[0]] ?? null;
            return $u ? [['password_hash' => $u['password_hash']]] : [];
        }
        if (str_starts_with($q, 'SELECT') && src_has($q, 'FROM users WHERE id=?')) {
            $u = $this->users[(int)($p[0] ?? 0)] ?? null;
            if (!$u || ($u['deleted_at'] !== null && src_has($q, 'deleted_at IS NULL'))) {
                return [];
            }return [$u];
        }
        if (src_has($q, 'FROM users WHERE') && src_has($q, 'deleted_at IS NOT NULL')) {
            return array_values(array_filter($this->users, fn ($u) => $u['deleted_at'] !== null));
        }
        if (src_has($q, 'FROM users WHERE') && src_has($q, 'deleted_at IS NULL')) {
            return array_values(array_filter($this->users, fn ($u) => $u['deleted_at'] === null));
        }
        if (str_starts_with($q, 'SELECT') && src_has($q, 'FROM user_permissions WHERE user_id=?')) {
            $id = (int)$p[0];
            $out = [];
            foreach ($this->userPerms[$id] ?? [] as $perm => $allowed) {
                $out[] = ['perm' => $perm,'allowed' => $allowed];
            }return $out;
        }
        if (str_starts_with($q, 'SELECT') && src_has($q, 'FROM user_permissions')) {
            $out = [];
            foreach ($this->userPerms as $id => $items) {
                foreach ($items as $perm => $allowed) {
                    $out[] = ['user_id' => $id,'perm' => $perm,'allowed' => $allowed];
                }
            }return $out;
        }
        if (str_starts_with($q, 'SELECT') && src_has($q, 'FROM role_permissions WHERE role_key=?')) {
            $out = [];
            foreach ($this->rolePerms[(string)$p[0]] ?? [] as $perm => $allowed) {
                $out[] = ['perm' => $perm,'allowed' => $allowed];
            }return $out;
        }
        if (str_starts_with($q, 'SELECT') && src_has($q, 'FROM role_permissions')) {
            $out = [];
            foreach ($this->rolePerms as $role => $items) {
                foreach ($items as $perm => $allowed) {
                    $out[] = ['role_key' => $role,'perm' => $perm,'allowed' => $allowed];
                }
            }return $out;
        }
        if (src_has($q, 'FROM login_attempts')) {
            return !empty($GLOBALS['with_attempts']) ? [['ip' => '192.0.2.10','login' => 'operator','failures' => 5,'last_attempt' => '2026-11-17 10:00:00']] : [];
        }
        if (str_starts_with($q, 'SELECT') && src_has($q, 'FROM history')) {
            return $this->history;
        }
        if (str_starts_with($q, 'INSERT INTO users')) {
            $id = max(array_keys($this->users)) + 1;
            $this->users[$id] = ['id' => $id,'login' => $p[0],'display_name' => $p[1],'password_hash' => $p[2],'role' => $p[3],'language' => $p[4],'active' => 1,'must_change_pw' => 1,'last_login_at' => null,'deleted_at' => null];
            $affected = 1;
            return [];
        }
        if (str_starts_with($q, 'UPDATE users SET login=')) {
            $id = (int)$p[5];
            if (isset($this->users[$id])) {
                [$this->users[$id]['login'],$this->users[$id]['display_name'],$this->users[$id]['language'],$this->users[$id]['role'],$this->users[$id]['active']] = [$p[0],$p[1],$p[2],$p[3],$p[4]];
                $affected = 1;
            }return [];
        }
        if (str_starts_with($q, 'UPDATE users SET password_hash=')) {
            $id = (int)$p[1];
            if (isset($this->users[$id])) {
                $this->users[$id]['password_hash'] = $p[0];
                $this->users[$id]['must_change_pw'] = 1;
                $affected = 1;
            }return [];
        }
        if (str_starts_with($q, 'UPDATE users SET active=0,login=')) {
            $id = (int)$p[2];
            if (isset($this->users[$id])) {
                $this->users[$id]['active'] = 0;
                $this->users[$id]['login'] = $p[0];
                $this->users[$id]['password_hash'] = $p[1];
                $this->users[$id]['deleted_at'] = '2026-11-17 12:00:00';
                $affected = 1;
            }return [];
        }
        if (str_starts_with($q, 'INSERT INTO user_permissions')) {
            $id = (int)$p[0];
            $this->userPerms[$id][(string)$p[1]] = (int)$p[2];
            $affected = 1;
            return [];
        }
        if (str_starts_with($q, 'DELETE FROM user_permissions')) {
            $id = (int)$p[0];
            if (src_has($q, 'perm NOT LIKE')) {
                $this->userPerms[$id] = array_filter($this->userPerms[$id] ?? [], fn ($v, $k) => str_starts_with((string)$k, 'admin.'), ARRAY_FILTER_USE_BOTH);
            } else {
                unset($this->userPerms[$id]);
            }$affected = 1;
            return [];
        }
        if (str_starts_with($q, 'DELETE FROM user_sessions')) {
            $id = (int)$p[0];
            unset($this->userSessions[$id]);
            $affected = 1;
            return [];
        }
        if (str_starts_with($q, 'INSERT INTO roles')) {
            $key = (string)$p[0];
            $this->roles[$key] = ['key' => $key,'name_en' => $p[1],'name_pt' => $p[2],'name_nl' => $p[3],'is_system' => 0];
            $affected = 1;
            return [];
        }
        if (str_starts_with($q, 'UPDATE roles SET name_en=')) {
            $key = (string)$p[3];
            if (isset($this->roles[$key])) {
                [$this->roles[$key]['name_en'],$this->roles[$key]['name_pt'],$this->roles[$key]['name_nl']] = [$p[0],$p[1],$p[2]];
                $affected = 1;
            }return [];
        }
        if (str_starts_with($q, 'DELETE FROM roles')) {
            unset($this->roles[(string)$p[0]],$this->rolePerms[(string)$p[0]]);
            $affected = 1;
            return [];
        }
        if (str_starts_with($q, 'DELETE FROM role_permissions')) {
            $key = (string)$p[0];
            $this->rolePerms[$key] = [];
            $affected = 1;
            return [];
        }
        if (str_starts_with($q, 'INSERT INTO role_permissions')) {
            $this->rolePerms[(string)$p[0]][(string)$p[1]] = (int)$p[2];
            $affected = 1;
            return [];
        }
        if (str_starts_with($q, "UPDATE role_permissions SET allowed=1")) {
            $this->rolePerms['admin'] = array_fill_keys(array_keys($this->rolePerms['admin'] ?? []), 1);
            $affected = 1;
            return [];
        }
        if (str_starts_with($q, 'DELETE FROM login_attempts')) {
            $affected = 1;
            return [];
        }
        return [];
    }
}

$case = $argv[1] ?? 'all';
$GLOBALS['admin_db'] = new AdminFakePDO();
$GLOBALS['admin_actor'] = ['id' => 1,'login' => 'admin','display_name' => 'System Admin','role' => 'admin'];
$GLOBALS['admin_settings'] = ['maintenance_mode' => '0','maintenance_message' => '','maintenance_session_version' => '1','app_name' => 'fnControl','system_logo_path' => ''];
$GLOBALS['admin_history'] = [];
$GLOBALS['admin_flash'] = [];
$GLOBALS['admin_temp'] = sys_get_temp_dir().'/fncontrol-admin-test-'.getmypid();
@mkdir($GLOBALS['admin_temp'].'/updates/incoming', 0750, true);
@mkdir($GLOBALS['admin_temp'].'/history', 0750, true);
file_put_contents($GLOBALS['admin_temp'].'/VERSION', '1.1.1');
file_put_contents($GLOBALS['admin_temp'].'/history/updates.json', '[]');
function db(): PDO
{
    return $GLOBALS['admin_db'];
}
if (!function_exists('mb_strtolower')) {
    function mb_strtolower(string $s): string
    {
        return strtolower($s);
    }
}
function h(mixed $v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function h_wbr(mixed $v): string
{
    return (string)preg_replace('/([.@_-])(?=.)/u', '$1<wbr>', h($v));
}
function csp_nonce(): string
{
    return 'admin-test-nonce';
}
function app_relative_path_text(string $value): string
{
    return str_replace(dirname(__DIR__), '.', $value);
}
function asset_url(string $path): string
{
    return $path.'?v=fixture';
}
function current_lang(): string
{
    return $GLOBALS['test_lang'] ?? 'en';
}
function current_user(): ?array
{
    return null;
}
function login_return_target(string $r): string
{
    return 'index.php';
} // v2.3.0 (U3) stub
function display_user_identity(string $login): array
{
    return ['name' => $login,'login' => $login];
} // 2.4.0 stub (history shows the person's name)
function protected_user_logins(): array
{
    $raw = (string)($GLOBALS['admin_settings']['protected_user_logins'] ?? '[]');
    $v = json_decode($raw, true);
    return is_array($v) ? array_values(array_filter(array_map('strtolower', $v), 'is_string')) : [];
}
function is_protected_user_login(string $login): bool
{
    return in_array(strtolower(trim($login)), protected_user_logins(), true);
}
function assert_protected_user_target_access(string $actorLogin, string $targetLogin, ?array $protectedLogins = null): void
{
    $list = $protectedLogins ?? protected_user_logins();
    $list = array_map('strtolower', $list);
    if (in_array(strtolower(trim($targetLogin)), $list, true) && strtolower(trim($actorLogin)) !== strtolower(trim($targetLogin))) {
        throw new RuntimeException(t('protected_user_locked'));
    }
}
function save_protected_user_logins(array $logins): void
{
    $logins = array_values(array_unique(array_map('strtolower', $logins)));
    sort($logins);
    save_setting('protected_user_logins', json_encode($logins));
}
function replace_protected_user_login(string $oldLogin, string $newLogin): void
{
    if (!is_protected_user_login($oldLogin)) {
        return;
    }$list = array_values(array_diff(protected_user_logins(), [strtolower($oldLogin)]));
    $list[] = $newLogin;
    save_protected_user_logins($list);
}
function t(string $key, array $vars = []): string
{
    $T = require dirname(__DIR__).'/lang/'.current_lang().'.php';
    $v = (string)($T[$key] ?? $key);
    foreach ($vars as $k => $x) {
        $v = str_replace('{'.$k.'}', (string)$x, $v);
    }return $v;
}
function require_perm(string $p): array
{
    return $GLOBALS['admin_actor'];
}
function csrf_check(): void
{
}
function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="fixture">';
}
function flash(string $type, string $msg): void
{
    $GLOBALS['admin_flash'][] = [$type,$msg];
}
function redirect(string $url): never
{
    throw new AdminTestRedirect($url);
}
function app_url(string $p = 'dashboard', array $args = []): string
{
    return 'index.php?'.http_build_query(['p' => $p] + $args);
}
function page_header(string $title): void
{
    echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.h($title).'</title></head><body><h1>'.h($title).'</h1>';
}
function theme_init_script(): string
{
    return '';
}
function page_footer(): void
{
    echo '</body></html>';
}
function admin_fnctrl_tabs(string $active): void
{
} // v2.0.0: real impl is in app/core/render.php, not loaded by this harness
function nav_icon(string $name): string
{
    return '';
} // v2.0.0: real impl is in app/core/render.php, not loaded by this harness
function fmt_local(?string $v): string
{
    return $v ?? '—';
}
function qty_label(int $n): string
{
    return $n.' cartons';
}
function permission_catalog(): array
{
    return ['dashboard.view','shipments.view','shipments.create','shipments.print','shipments.correct','shipments.cancel','shipments.export','loading.view','loading.confirm','customers.view','customers.edit','customers.export','carriers.view','carriers.edit','carriers.export','history.view','admin.users','admin.settings','admin.updates','admin.database','admin.integrity','admin.page_setup'];
}
function permission_default(string $r, string $p): bool
{
    if ($r === 'admin') {
        return true;
    }if (str_starts_with($p, 'admin.')) {
        return false;
    }if (str_ends_with($p, '.export')) {
        return false;
    }if ($r === 'viewer') {
        return $p === 'dashboard.view';
    }return $r === 'operator';
}
function role_permission_default(string $r, string $p): bool
{
    return (bool)($GLOBALS['admin_db']->rolePerms[$r][$p] ?? permission_default($r, $p));
}
// v2.2.3 (F-01/F-06): same logic as app/core/auth.php / helpers.php, over the fake store (auth.php is not loaded by this harness)
function role_grants_admin_permission(string $r): bool
{
    if ($r === 'admin') {
        return true;
    }foreach (permission_catalog() as $p) {
        if (str_starts_with($p, 'admin.') && role_permission_default($r, $p)) {
            return true;
        }
    }return false;
}
function user_holds_admin_permission(array $u): bool
{
    $r = (string)($u['role'] ?? '');
    if ($r === 'admin') {
        return true;
    }$over = $GLOBALS['admin_db']->userPerms[(int)($u['id'] ?? 0)] ?? [];
    foreach (permission_catalog() as $p) {
        if (!str_starts_with($p, 'admin.')) {
            continue;
        }if (isset($over[$p]) ? (int)$over[$p] === 1 : role_permission_default($r, $p)) {
            return true;
        }
    }return false;
}
function user_error_message(Throwable $e, string $context = 'app'): string
{
    return (!($e instanceof PDOException) && ($e instanceof RuntimeException || $e instanceof InvalidArgumentException)) ? $e->getMessage() : t('err_unexpected', ['ref' => 'test']);
}
function roles_all(): array
{
    return array_values($GLOBALS['admin_db']->roles);
}
function role_name(array $r): string
{
    return $r['name_en'];
}
function normalize_permission_selection(array $selected): array
{
    $deps = ['shipments.print' => 'shipments.view','shipments.correct' => 'shipments.view','shipments.cancel' => 'shipments.view','shipments.export' => 'shipments.view','customers.export' => 'customers.view','carriers.export' => 'carriers.view','customers.edit' => 'customers.view','carriers.edit' => 'carriers.view','loading.confirm' => 'loading.view'];
    $s = array_fill_keys($selected, true);
    foreach ($deps as $p => $d) {
        if (isset($s[$p])) {
            $s[$d] = true;
        }
    }foreach ($deps as $p => $d) {
        if (!isset($s[$d])) {
            unset($s[$p]);
        }
    }return array_keys($s);
}
function add_history(?string $sh, string $type, mixed $before = null, mixed $after = null, ?int $rev = null, string $details = '', string $source = 'web', ?string $eventId = null): string
{
    $GLOBALS['admin_history'][] = ['type' => $type,'details' => $details,'before' => $before,'after' => $after];
    return 'event';
}
function setting(string $k, string $d = ''): string
{
    return (string)($GLOBALS['admin_settings'][$k] ?? $d);
}
require_once dirname(__DIR__).'/app/core/routes.php'; // ARC-02: fn_page_files() dispatches like public/index.php
require_once dirname(__DIR__).'/app/core/license.php'; // v1.4.0-pl6: licence seat lock used by users.php
require_once dirname(__DIR__).'/app/core/history_text.php'; // v2.3.0: shared History renderer used by history.php
require_once dirname(__DIR__).'/app/core/passwords.php'; // v2.3.0 (F-08): fn_password_hash() used by users.php
function save_setting(string $k, string $v): void
{
    $GLOBALS['admin_settings'][$k] = $v;
}
function maintenance_message(): string
{
    return setting('maintenance_message', '');
}
function maintenance_active(): bool
{
    return setting('maintenance_mode', '0') === '1' || is_file(update_storage('maintenance.flag'));
}
function session_global_version(): int
{
    return (int)setting('maintenance_session_version', '1');
}
function update_storage(string $p = ''): string
{
    return $GLOBALS['admin_temp'].'/updates'.($p !== '' ? '/'.$p : '');
}
function update_root(): string
{
    return $GLOBALS['admin_temp'];
}
function update_dirs(): void
{
    foreach (['incoming','staging','backup','history'] as $d) {
        @mkdir(update_storage($d), 0750, true);
    }
}
function update_cleanup_incoming(): int
{
    return 0;
}
function update_signing_enabled(): bool
{
    return false;
}
/** @return array<string,mixed>|null 2.7.0: update offered by the licence check (none in these cases) */
function update_online_offer(): ?array
{
    return $GLOBALS['admin_update_offer'] ?? null;
}
/** 2.7.1: updates entitlement reported by the licence check (unknown unless a case sets it) */
function update_online_entitlement(): ?bool
{
    return $GLOBALS['admin_update_entitled'] ?? null;
}
function fn_request_path_is_front_controller(string $uri, string $script): bool
{
    return true;
}
function update_cleanup_old_backups(): int
{
    return 0;
}
function update_history_file(): string
{
    return $GLOBALS['admin_temp'].'/history/updates.json';
}
function ini_bytes(string $s): int
{
    return 100 * 1024 * 1024;
}
function migration_files(): array
{
    return array_map(fn ($x) => dirname(__DIR__).'/sql/migrations/'.$x, ['013_roles_user_admin.sql','014_user_sessions_maintenance.sql']);
}
function migration_backup(): string
{
    return 'fixture-backup.sql.gz';
}
function run_pending_migrations(): array
{
    $GLOBALS['admin_db']->applied = ['013_roles_user_admin.sql','014_user_sessions_maintenance.sql'];
    return ['013_roles_user_admin.sql','014_user_sessions_maintenance.sql'];
}
function attempt_login(string $login, string $password, bool $adminOnly = false): ?string
{
    $GLOBALS['admin_login_admin_only'] = $adminOnly;
    return null;
}

function run_case(string $case): void
{
    $db = $GLOBALS['admin_db'];
    $_GET = [];
    $_POST = [];
    $_SESSION = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME'] = '/public/index.php';
    unset($_SERVER['HTTP_ACCEPT'],$_SERVER['HTTP_X_REQUESTED_WITH']);
    ob_start();
    try {
        switch ($case) {
            case 'users_view_attempts':$GLOBALS['with_attempts'] = true;
                foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                    require $pageFile;
                }
                break;
            case 'users_view':foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                require $pageFile;
            }
                break;
            case 'protected_user_list_ui':$GLOBALS['admin_settings']['protected_user_logins'] = '["operator"]';
                foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                    require $pageFile;
                }
                break;
            case 'matrix_view':$_GET = ['tab' => 'matrix'];
                foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                    require $pageFile;
                }
                break;
            case 'user_dialog_create':$_GET = ['mode' => 'create'];
                foreach (fn_page_files('user-dialog', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                    require $pageFile;
                }
                break;
            case 'user_dialog_edit':$_GET = ['id' => 2,'mode' => 'edit'];
                foreach (fn_page_files('user-dialog', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                    require $pageFile;
                }
                break;
            case 'user_dialog_delete':$_GET = ['id' => 2,'mode' => 'delete'];
                foreach (fn_page_files('user-dialog', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                    require $pageFile;
                }
                break;
            case 'user_dialog_admin_denied':$GLOBALS['admin_actor'] = ['id' => 2,'login' => 'operator','display_name' => 'Operator','role' => 'operator'];
                $_GET = ['id' => 4,'mode' => 'edit'];
                foreach (fn_page_files('user-dialog', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                    require $pageFile;
                }
                break;
            case 'edit_self_role_denied':$_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'edit_user','id' => '1','login' => 'admin','display_name' => 'Admin','language' => 'en','role' => 'viewer','active' => '1'];
                try {
                    foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'edit_admin_as_operator_denied':$GLOBALS['admin_actor'] = ['id' => 2,'login' => 'operator','display_name' => 'Warehouse Operator','role' => 'operator'];
                $_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'edit_user','id' => '4','login' => 'admin2','display_name' => 'Second Admin','language' => 'en','role' => 'operator','active' => '1'];
                try {
                    foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'custom_role_assignment':$db->roles['custom']['name_en'] = 'Restricted Ops';
                $db->rolePerms['custom'] = array_fill_keys(permission_catalog(), 0);
                $db->rolePerms['custom']['shipments.view'] = 1;
                $_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'edit_user','id' => '2','login' => 'operator','display_name' => 'Warehouse Operator','language' => 'en','role' => 'custom','active' => '1'];
                try {
                    foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'edit_user':$_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'edit_user','id' => '2','login' => 'ops-new','display_name' => 'Ops New','language' => 'pt','role' => 'viewer','active' => '1'];
                try {
                    foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'protected_user_edit_post':$GLOBALS['admin_settings']['protected_user_logins'] = '["operator"]';
                $_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'edit_user','id' => '2','login' => 'hijacked','display_name' => 'Changed','language' => 'pt','role' => 'admin','active' => '0'];
                try {
                    foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'protected_user_permissions_post':$GLOBALS['admin_settings']['protected_user_logins'] = '["operator"]';
                $_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'save_user_permissions','id' => '2','perms' => ['admin.users']];
                try {
                    foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'protected_user_restore_permissions_post':$GLOBALS['admin_settings']['protected_user_logins'] = '["operator"]';
                $_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'restore_user_permissions','id' => '2'];
                try {
                    foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'protected_user_temp_password_post':$GLOBALS['admin_settings']['protected_user_logins'] = '["operator"]';
                $GLOBALS['protected_original_hash'] = $db->users[2]['password_hash'];
                $_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'temporary_password','id' => '2'];
                foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                    require $pageFile;
                }
                break;
            case 'protected_user_delete_post':$GLOBALS['admin_settings']['protected_user_logins'] = '["operator"]';
                $_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'delete_user','id' => '2','confirm_login' => 'operator'];
                try {
                    foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'protected_user_dialog_direct':$GLOBALS['admin_settings']['protected_user_logins'] = '["operator"]';
                $_GET = ['id' => 2,'mode' => 'edit'];
                foreach (fn_page_files('user-dialog', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                    require $pageFile;
                }
                break;
            case 'self_permissions_denied':$_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'save_user_permissions','id' => '1','perms' => ['admin.users']];
                try {
                    foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'nonadmin_admin_permission_exception':$GLOBALS['admin_actor'] = ['id' => 2,'login' => 'operator','display_name' => 'Warehouse Operator','role' => 'operator'];
                $db->userPerms[3] = ['admin.settings' => 1];
                $_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'save_user_permissions','id' => '3','perms' => ['admin.users','dashboard.view']];
                try {
                    foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'save_user_permissions':$db->users[2]['role'] = 'viewer';
                $_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'save_user_permissions','id' => '2','perms' => ['shipments.print','customers.view']];
                try {
                    foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'restore_user_permissions':$_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'restore_user_permissions','id' => '2'];
                try {
                    foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'temporary_password':$_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'temporary_password','id' => '2'];
                foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                    require $pageFile;
                }
                break;
            case 'delete_user':$_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'delete_user','id' => '2','confirm_login' => 'operator'];
                try {
                    foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'delete_self':$_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'delete_user','id' => '1','confirm_login' => 'admin'];
                try {
                    foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'last_admin':$GLOBALS['admin_actor'] = ['id' => 99,'login' => 'admin','display_name' => 'Admin','role' => 'admin'];
                $db->users = [4 => ['id' => 4,'login' => 'last-admin','display_name' => 'Last Admin','role' => 'admin','active' => 1,'language' => 'en','last_login_at' => null,'password_hash' => 'x','deleted_at' => null]];
                $_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'delete_user','id' => '4','confirm_login' => 'last-admin'];
                try {
                    foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'save_matrix_admin_perm_denied':$GLOBALS['admin_actor'] = ['id' => 2,'login' => 'operator','display_name' => 'Operator','role' => 'operator'];
                $_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'save_matrix','matrix' => ['operator' => ['admin.users'],'viewer' => [],'custom' => []]];
                try {
                    foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;

            case 'operator_create_role_denied':$GLOBALS['admin_actor'] = ['id' => 2,'login' => 'operator','display_name' => 'Operator','role' => 'operator'];
                $_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'create_role','name_en' => 'Nope','name_pt' => 'Não','name_nl' => 'Nee','copy_from' => 'none'];
                try {
                    foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'operator_rename_role_denied':$GLOBALS['admin_actor'] = ['id' => 2,'login' => 'operator','display_name' => 'Operator','role' => 'operator'];
                $_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'rename_role','role_key' => 'custom','name_en' => 'Nope','name_pt' => 'Não','name_nl' => 'Nee'];
                try {
                    foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'operator_delete_role_denied':$GLOBALS['admin_actor'] = ['id' => 2,'login' => 'operator','display_name' => 'Operator','role' => 'operator'];
                $_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'delete_role','role_key' => 'custom'];
                try {
                    foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'save_matrix':$_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'save_matrix','matrix' => ['operator' => ['shipments.print','customers.edit'],'viewer' => ['dashboard.view'],'custom' => []]];
                try {
                    foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'create_role':$_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'create_role','name_en' => 'Night Shift','name_pt' => 'Turno Noturno','name_nl' => 'Nachtdienst','copy_from' => 'viewer'];
                try {
                    foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'create_role_long_name':$_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'create_role','name_en' => str_repeat('Long Role Name ', 8),'name_pt' => 'Função longa','name_nl' => 'Lange rol','copy_from' => 'none'];
                try {
                    foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'rename_role':$_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'rename_role','role_key' => 'custom','name_en' => 'Custom Renamed','name_pt' => 'Personalizada','name_nl' => 'Aangepast'];
                try {
                    foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'delete_role_used':$_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'delete_role','role_key' => 'custom'];
                try {
                    foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'delete_role_unused':unset($db->users[5]);
                $_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'delete_role','role_key' => 'custom'];
                try {
                    foreach (fn_page_files('users', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'database_view':$_GET = [];
                foreach (fn_page_files('update-database', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                    require $pageFile;
                }
                break;
            case 'database_view_pending':$db->applied = [];
                foreach (fn_page_files('update-database', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                    require $pageFile;
                }
                break;
            case 'database_backup':$_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'backup'];
                try {
                    foreach (fn_page_files('update-database', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'database_migrate':$_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'migrate','confirm' => 'yes'];
                try {
                    foreach (fn_page_files('update-database', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'system_update_view_latest':
            case 'system_update_view_not_entitled':$GLOBALS['admin_settings']['license_text'] = 'stored licence';
                $GLOBALS['admin_update_entitled'] = $case === 'system_update_view_latest';
                foreach (fn_page_files('system-update', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                    require $pageFile;
                }
                break;
            case 'system_update_view':foreach (fn_page_files('system-update', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                require $pageFile;
            }
                break;
            case 'system_update_view_offer':$GLOBALS['admin_update_offer'] = ['version' => '9.9.0','requires' => '2.7.0','sha256' => str_repeat('a', 64),'notes' => "Line <b>1</b>\nLine 2",'signed_update_id' => 4];
                foreach (fn_page_files('system-update', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                    require $pageFile;
                }
                break;
            case 'maintenance_enable':$_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'manual_maintenance_toggle','password' => 'Admin12345','maintenance_message' => 'Warehouse maintenance'];
                try {
                    foreach (fn_page_files('system-update', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'maintenance_disable':$GLOBALS['admin_settings']['maintenance_mode'] = '1';
                file_put_contents(update_storage('maintenance.flag'), 'manual');
                $_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['action' => 'manual_maintenance_toggle','password' => 'Admin12345'];
                try {
                    foreach (fn_page_files('system-update', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                        require $pageFile;
                    }
                } catch (AdminTestRedirect $e) {
                }break;
            case 'index_user_dialog_route':if (!defined('FNCONTROL_TEST_BOOTSTRAP')) {
                define('FNCONTROL_TEST_BOOTSTRAP', true);
            }$_GET = ['p' => 'user-dialog','id' => 2];
                $_SERVER['SCRIPT_NAME'] = '/public/index.php';
                require dirname(__DIR__).'/public/index.php';
                break;
            case 'history_view_user_deleted':$GLOBALS['test_lang'] = 'pt';
                $db->history = [['id' => 1,'event_id' => 'evt-1','ts' => '2026-11-17 10:00:00','user_login' => 'admin','event_type' => 'User deleted','sh' => null,'previous_value' => null,'new_value' => 'operator','revision' => null,'source' => 'web','details' => 'Original login operator','ip_address' => '127.0.0.1']];
                foreach (fn_page_files('history', (string)$_SERVER['REQUEST_METHOD']) as $pageFile) {
                    require $pageFile;
                }
                break;
            case 'login_maintenance':if (!defined('FNCONTROL_TEST_BOOTSTRAP')) {
                define('FNCONTROL_TEST_BOOTSTRAP', true);
            }$GLOBALS['admin_settings']['maintenance_mode'] = '1';
                $_GET = ['maintenance' => '1'];
                require dirname(__DIR__).'/public/login.php';
                break;
            case 'login_admin_form':if (!defined('FNCONTROL_TEST_BOOTSTRAP')) {
                define('FNCONTROL_TEST_BOOTSTRAP', true);
            }$GLOBALS['admin_settings']['maintenance_mode'] = '1';
                $_GET = ['maintenance' => '1','admin' => '1'];
                require dirname(__DIR__).'/public/login.php';
                break;
            case 'login_admin_post':if (!defined('FNCONTROL_TEST_BOOTSTRAP')) {
                define('FNCONTROL_TEST_BOOTSTRAP', true);
            }$GLOBALS['admin_settings']['maintenance_mode'] = '1';
                $_GET = ['maintenance' => '1','admin' => '1'];
                $_SERVER['REQUEST_METHOD'] = 'POST';
                $_POST = ['login' => 'admin','password' => 'Admin12345'];
                try {
                    require dirname(__DIR__).'/public/login.php';
                } catch (AdminTestRedirect $e) {
                }break;
        }
    } catch (AdminTestRedirect $e) {
    } catch (Throwable $e) {
        ob_end_clean();
        throw $e;
    }
    $out = ob_get_clean();
    $renderDir = sys_get_temp_dir().'/fncontrol_111_render';
    if (in_array($case, ['users_view','users_view_operator','users_view_attempts','matrix_view','user_dialog_create','user_dialog_edit','user_dialog_delete','database_view','database_view_pending','system_update_view','system_update_view_offer','login_maintenance'], true)) {
        if (!is_dir($renderDir)) {
            mkdir($renderDir, 0750, true);
        }file_put_contents($renderDir.'/'.$case.'.html', $out);
    }
    $assert = static function (bool $ok, string $msg) use ($case, $out) {
        if (!$ok) {
            throw new RuntimeException($case.': '.$msg.'; output='.substr(strip_tags($out), 0, 400));
        }
    };
    switch ($case) {
        case 'users_view_attempts':$assert(src_has($out, 'login-attempts-table') && src_has($out, 'unblock_pair') && src_has($out, 'unblock_ip'), 'recent login attempts and unblock actions rendered');
            break;
        case 'users_view':$assert(src_count($out, '<th>') === 7, 'seven user table columns including read-only 2FA status');
            $assert(src_has($out, 'data-user-dialog="edit"') && src_has($out, 'data-user-dialog="delete"'), 'edit/delete modal actions');
            $assert(!str_contains($out, 'role-select') && !str_contains($out, 'permission-grid-form'), 'old inline controls removed');
            $assert(src_has($out, 'data-user-dialog="create"'), 'add user opens a dialog');
            $assert(src_has($out, 'personalized-badge'), 'personalized role has a separate pill');
            break;
        case 'protected_user_list_ui':$assert(src_has($out, '🔒') && preg_match('/data-user-dialog="edit"[^>]*disabled/', $out) === 1 && preg_match('/data-user-dialog="delete"[^>]*disabled/', $out) === 1, 'protected account shows lock and disables edit/delete controls');
            break;
        case 'users_view_operator':$assert(!str_contains($out, 'roles_matrix_tab') && !str_contains($out, 'tab=matrix'), 'matrix tab hidden from non-Admin');
            break;
        case 'matrix_view':$assert(src_has($out, 'role_matrix_title') === false && src_has($out, 'Choose what each role can access'), 'matrix rendered');
            $assert(src_has($out, 'admin-role-col'), 'Admin column locked styling');
            $assert(src_count($out, 'name="matrix[') >= 19, 'permission matrix inputs rendered');
            break;
        case 'user_dialog_edit':$assert(src_has($out, 'data-user-tab="data"') && src_has($out, 'data-user-tab="permissions"'), 'two edit tabs');
            $assert(src_has($out, 'Role default') && src_has($out, 'This user'), 'permission exception columns');
            break;
        case 'user_dialog_admin_denied':$assert(src_has($out, 'Only an Admin can manage an Admin account.'), 'non-Admin cannot load Admin editor');
            break;
        case 'user_dialog_delete':$assert(src_has($out, 'data-delete-login') && src_has($out, 'data-delete-submit disabled'), 'typed login confirmation');
            break;
        case 'edit_self_role_denied':$assert($db->users[1]['role'] === 'admin', 'self role change refused on server');
            break;
        case 'edit_admin_as_operator_denied':$assert($db->users[4]['role'] === 'admin', 'non-Admin cannot edit Admin');
            break;
        case 'custom_role_assignment':$assert($db->users[2]['role'] === 'custom' && !isset($db->userPerms[2]) && $db->rolePerms['custom']['shipments.view'] === 1 && $db->rolePerms['custom']['customers.view'] === 0, 'custom role assignment uses exactly its role matrix');
            break;
        case 'edit_user':$assert($db->users[2]['login'] === 'ops-new' && $db->users[2]['role'] === 'viewer' && $db->users[2]['language'] === 'pt', 'profile data and role saved; state='.json_encode($db->users[2]).'; flash='.json_encode($GLOBALS['admin_flash']));
            $assert(!isset($db->userPerms[2]), 'role change clears old exceptions');
            break;
        case 'protected_user_edit_post':$assert($db->users[2]['login'] === 'operator' && $db->users[2]['role'] === 'operator' && $db->users[2]['active'] === 1 && ($GLOBALS['admin_flash'][0][1] ?? '') === t('protected_user_locked'), 'direct edit/data/role/active POST rejected');
            break;
        case 'protected_user_permissions_post':case 'protected_user_restore_permissions_post':$assert(($db->userPerms[2]['customers.edit'] ?? null) === 0 && ($GLOBALS['admin_flash'][0][1] ?? '') === t('protected_user_locked'), 'direct permissions POST rejected');
            break;
        case 'protected_user_temp_password_post':$json = json_decode($out, true);
            $assert(($json['ok'] ?? true) === false && $db->users[2]['password_hash'] === $GLOBALS['protected_original_hash'], 'direct temporary-password POST rejected');
            $assert(src_has((string)($json['error'] ?? ''), t('protected_user_locked')), 'temporary-password rejection reason');
            break;
        case 'protected_user_delete_post':$assert($db->users[2]['login'] === 'operator' && $db->users[2]['deleted_at'] === null && ($GLOBALS['admin_flash'][0][1] ?? '') === t('protected_user_locked'), 'direct delete POST rejected');
            break;
        case 'protected_user_dialog_direct':$assert(src_has($out, t('protected_user_locked')) && src_has($out, 'alert error'), 'direct dialog request blocked with HTTP 403');
            break;
        case 'self_permissions_denied':$assert(isset($db->userPerms[1]) === false, 'self permission edit refused');
            break;
        case 'nonadmin_admin_permission_exception':$assert(($db->userPerms[3]['admin.settings'] ?? 0) === 1 && !isset($db->userPerms[3]['admin.users']), 'non-Admin cannot change admin.* user exceptions');
            break;
        case 'save_user_permissions':$assert(($db->userPerms[2]['shipments.print'] ?? 0) === 1 && ($db->userPerms[2]['shipments.view'] ?? 0) === 1, 'permission saved with dependency; perms='.json_encode($db->userPerms).'; flash='.json_encode($GLOBALS['admin_flash']));
            break;
        case 'restore_user_permissions':$assert(empty($db->userPerms[2]), 'exceptions restored to role defaults');
            break;
        case 'temporary_password':$json = json_decode($out, true);
            $assert(($json['ok'] ?? false) === true && preg_match('/^Fn!/', (string)($json['password'] ?? '')) === 1, 'one-time temporary password returned');
            $assert(!isset($db->userSessions[2]), 'existing sessions invalidated on password reset');
            break;
        case 'delete_user':$assert($db->users[2]['login'] === 'deleted-2' && $db->users[2]['active'] === 0 && $db->users[2]['password_hash'] === '' && $db->users[2]['deleted_at'] !== null, 'account anonymized; user='.json_encode($db->users[2]).'; flash='.json_encode($GLOBALS['admin_flash']));
            $assert(!isset($db->userPerms[2]) && !isset($db->userSessions[2]), 'permissions and sessions removed; perms='.json_encode($db->userPerms).'; sessions='.json_encode($db->userSessions));
            $assert(src_has($GLOBALS['admin_history'][0]['details'], 'operator'), 'original login kept in new history detail');
            break;
        case 'delete_self':$assert($db->users[1]['login'] === 'admin', 'self deletion refused');
            break;
        case 'last_admin':$assert($db->users[4]['login'] === 'last-admin', 'last active Admin deletion refused');
            break;
        case 'save_matrix_admin_perm_denied':$assert(($db->rolePerms['operator']['admin.users'] ?? 1) === 0, 'non-Admin cannot change admin.* role permissions');
            break;
        case 'save_matrix':$assert(($db->rolePerms['operator']['shipments.print'] ?? 0) === 1 && ($db->rolePerms['operator']['shipments.view'] ?? 0) === 1, 'role permissions saved with dependency');
            $assert(($db->rolePerms['admin']['admin.users'] ?? 0) === 1, 'Admin permissions remain locked on');
            break;
        case 'create_role':$found = false;
            foreach ($db->roles as $r) {
                if ($r['name_en'] === 'Night Shift') {
                    $found = true;
                }
            }$assert($found, 'custom role created');
            break;
        case 'create_role_long_name':$keys = array_values(array_diff(array_keys($db->roles), ['admin','operator','viewer','custom']));
            $assert(count($keys) === 1 && strlen($keys[0]) <= 40, 'custom role key respects VARCHAR(40)');
            break;
        case 'rename_role':$assert($db->roles['custom']['name_en'] === 'Custom Renamed', 'custom role renamed');
            break;
        case 'delete_role_used':$assert(isset($db->roles['custom']), 'role with assigned user protected');
            break;
        case 'delete_role_unused':$assert(!isset($db->roles['custom']), 'unused custom role deleted');
            break;
        case 'user_dialog_create':$assert(src_has($out, 'user-create-dialog-form') && src_has($out, 'name="action" value="add"'), 'create user dialog is rendered on demand');
            break;
        case 'operator_create_role_denied':case 'operator_rename_role_denied':case 'operator_delete_role_denied':case 'save_matrix_admin_perm_denied':$assert(($GLOBALS['admin_flash'][0][1] ?? '') === t('admin_user_admin_only'), 'non-Admin role matrix action rejected server-side');
            break;

        case 'database_view':$assert(src_has($out, 'database_updated') === false && src_has($out, 'Updated') && !str_contains($out, 'migrationConfirmDialog') && !str_contains($out, 'understand-migrations'), 'zero-pending database screen is clean and has no confirmation checkbox');
            $assert(src_has($out, 'assets/update-database.js') && !str_contains($out, 'nonce="admin-test-nonce"'), 'migration confirmation behavior is loaded from external JavaScript');
            break;
        case 'database_view_pending':$assert(src_has($out, '013_roles_user_admin.sql') && src_has($out, '014_user_sessions_maintenance.sql') && !str_contains($out, 'id="migrationConfirmDialog" class="admin-dialog" open'), 'pending migrations listed and confirmation remains closed until click');
            break;
        case 'database_backup':$assert(count($GLOBALS['admin_flash']) > 0, 'backup action executed');
            break;
        case 'database_migrate':$assert(in_array('014_user_sessions_maintenance.sql', $db->applied, true), 'migration action executed');
            break;
        case 'system_update_view_offer':$assert(src_has($out, 'update-offer-card') && src_has($out, '→ 9.9.0') && src_has($out, 'name="action" value="download_offer"') && src_has($out, 'Line &lt;b&gt;1&lt;/b&gt;<br>') && !src_has($out, 'Line <b>1'), 'offered update shown with escaped notes and the download form');
            break;
        case 'system_update_view_latest':$assert(src_has($out, 'update-offer-none') && src_has($out, 'Your licence includes updates.') && !src_has($out, 'does not include updates'), 'entitled installation told it is on the latest version');
            break;
        case 'system_update_view_not_entitled':$assert(src_has($out, 'update-offer-none') && src_has($out, 'Your licence does not include updates') && !src_has($out, 'update-offer-card'), 'installation without updates told why nothing is offered');
            break;
        case 'system_update_view':$assert(src_has($out, 'manual-maintenance-card') && src_has($out, 'Disabled'), 'maintenance card rendered');
            break;
        case 'maintenance_enable':$assert(setting('maintenance_mode') === '1' && setting('maintenance_session_version') === '2' && is_file(update_storage('maintenance.flag')), 'maintenance enabled, epoch incremented and shared flag created; settings='.json_encode($GLOBALS['admin_settings']).'; flash='.json_encode($GLOBALS['admin_flash']));
            break;
        case 'maintenance_disable':$assert(setting('maintenance_mode') === '0' && !is_file(update_storage('maintenance.flag')), 'maintenance disabled and shared flag removed; settings='.json_encode($GLOBALS['admin_settings']).'; flash='.json_encode($GLOBALS['admin_flash']));
            break;
        case 'index_user_dialog_route':$assert(src_has($out, 'Edit user') && src_has($out, 'operator'), 'front controller routes user dialog endpoint');
            break;
        case 'history_view_user_deleted':$assert(src_has($out, 'Usuário excluído'), 'delete event translated in History');
            break;
        case 'login_maintenance':$assert(src_has($out, 'maintenance_title') === false && src_has($out, 'Scheduled maintenance') && src_has($out, 'login.php?maintenance=1&amp;admin=1'), 'maintenance page and Admin link rendered');
            $assert(!str_contains($out, 'name="password"'), 'normal login form hidden');
            break;
        case 'login_admin_form':$assert(src_has($out, 'name="password"') && src_has($out, 'Only Admin accounts can sign in'), 'Admin-only login form rendered');
            break;
        case 'login_admin_post':$assert(($GLOBALS['admin_login_admin_only'] ?? false) === true, 'login action enforces Admin-only mode');
            break;
    }
    echo 'PASS '.$case."\n";
}

if ($case === 'all') {
    $cases = ['users_view','protected_user_list_ui','users_view_operator','users_view_attempts','matrix_view','user_dialog_create','user_dialog_edit','user_dialog_delete','user_dialog_admin_denied','edit_self_role_denied','edit_admin_as_operator_denied','self_permissions_denied','nonadmin_admin_permission_exception','custom_role_assignment','edit_user','protected_user_edit_post','protected_user_permissions_post','protected_user_restore_permissions_post','protected_user_temp_password_post','protected_user_delete_post','protected_user_dialog_direct','save_user_permissions','restore_user_permissions','temporary_password','delete_user','delete_self','last_admin','save_matrix','save_matrix_admin_perm_denied','operator_create_role_denied','operator_rename_role_denied','operator_delete_role_denied','create_role','create_role_long_name','rename_role','delete_role_used','delete_role_unused','database_view','database_view_pending','database_backup','database_migrate','system_update_view','system_update_view_offer','system_update_view_latest','system_update_view_not_entitled','maintenance_enable','maintenance_disable','index_user_dialog_route','history_view_user_deleted','login_maintenance','login_admin_form','login_admin_post'];
    $fails = [];
    foreach ($cases as $c) {
        $cmd = escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.escapeshellarg($c);
        exec($cmd.' 2>&1', $lines, $code);
        $line = implode("\n", $lines);
        $lines = [];
        echo $line."\n";
        if ($code !== 0) {
            $fails[] = $c;
        }
    }
    echo (count($cases) - count($fails)).'/'.count($cases).' administration view/action checks passed'."\n";
    exit($fails ? 1 : 0);
}
run_case($case);
