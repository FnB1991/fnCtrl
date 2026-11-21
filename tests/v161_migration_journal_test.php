<?php

declare(strict_types=1);

/*
 * v1.6.1 (Entrega 1C.3c-1) — Migration Journal Core (app/core/migration_journal.php), on disposable folders.
 *
 * Every failure point of the durable write is produced through a JournalFileOps wrapper around the real file system
 * (FaultyOps): open, short write, write error, fflush, file fsync, close, chmod, rename and parent-folder fsync.
 * The "SQL" protected by guardStarted() is a closure that counts its calls: it must never run unless the started
 * record is durable. No database is used.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/app/core/migration_journal.php';

$failures = 0;
function mj_check(string $label, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
    if (!$ok) {
        $failures++;
    }
}

/** Real file system with one configurable failure. */
final class FaultyOps implements JournalFileOps
{
    private NativeJournalFileOps $real;
    /** @var array<int,string> handle id => path */
    private array $paths = [];
    public int $hits = 0;
    /** @var list<array{0:string,1:string}> every operation with its path, in order */
    public array $log = [];
    /** an extra path (substring) whose open() always fails, e.g. the UNCONFIRMED marker */
    public string $alsoFailOpenOf = '';
    /** extra failures for the marker file: 'fsync' or 'close' on a path containing $markerFailPath */
    public string $markerFail = '';
    public string $markerFailPath = '/UNCONFIRMED';
    /** fail every folder fsync of a path containing this substring (not only the n-th one) */
    public string $alwaysFailFsyncDirOf = '';

    /** @param string $fail operation to fail; $match substring of the path it applies to; $nth fail on the n-th match */
    public function __construct(public string $fail = '', public string $match = '', public int $nth = 1)
    {
        $this->real = new NativeJournalFileOps();
    }

    private function trip(string $op, string $path): bool
    {
        $this->log[] = [$op === 'write_short' ? 'write' : $op, $path];
        if ($op === 'write_short') {
            array_pop($this->log); // logged once by write()
        }
        if ($op !== $this->fail || ($this->match !== '' && !str_contains($path, $this->match))) {
            return false;
        }
        $this->hits++;
        return $this->hits === $this->nth;
    }

    private function pathOf(mixed $h): string
    {
        return $this->paths[(int)$h] ?? '';
    }

    public function open(string $path, string $mode): mixed
    {
        if ($this->alsoFailOpenOf !== '' && str_contains($path, $this->alsoFailOpenOf)) {
            return false;
        }
        if ($this->trip('open', $path)) {
            return false;
        }
        $h = $this->real->open($path, $mode);
        if ($h !== false) {
            $this->paths[(int)$h] = $path;
        }
        return $h;
    }

    public function write(mixed $handle, string $data): int|false
    {
        $p = $this->pathOf($handle);
        if ($this->trip('write_short', $p)) {
            return $this->real->write($handle, substr($data, 0, intdiv(strlen($data), 2))); // interrupted write
        }
        if ($this->trip('write', $p)) {
            return false;
        }
        return $this->real->write($handle, $data);
    }

    public function flush(mixed $handle): bool
    {
        return $this->trip('flush', $this->pathOf($handle)) ? false : $this->real->flush($handle);
    }

    public function fsync(mixed $handle): bool
    {
        if ($this->markerFail === 'fsync' && str_contains($this->pathOf($handle), $this->markerFailPath)) {
            return false;
        }
        return $this->trip('fsync', $this->pathOf($handle)) ? false : $this->real->fsync($handle);
    }

    public function close(mixed $handle): bool
    {
        $fail = $this->trip('close', $this->pathOf($handle)) || ($this->markerFail === 'close' && str_contains($this->pathOf($handle), $this->markerFailPath));
        $this->real->close($handle);
        return !$fail;
    }

    public function chmod(string $path, int $mode): bool
    {
        return $this->trip('chmod', $path) ? false : $this->real->chmod($path, $mode);
    }

    public function rename(string $from, string $to): bool
    {
        return $this->trip('rename', $from . ' -> ' . $to) ? false : $this->real->rename($from, $to);
    }

    public function unlink(string $path): bool
    {
        return $this->real->unlink($path);
    }

    public function mkdir(string $path, int $mode): bool
    {
        return $this->trip('mkdir', $path) ? false : $this->real->mkdir($path, $mode);
    }

    public function fsyncDir(string $dir): bool
    {
        if ($this->alwaysFailFsyncDirOf !== '' && str_contains($dir, $this->alwaysFailFsyncDirOf)) {
            $this->log[] = ['fsync_dir', $dir];
            return false;
        }
        return $this->trip('fsync_dir', $dir) ? false : $this->real->fsyncDir($dir);
    }

    public function read(string $path): string|false
    {
        return $this->real->read($path);
    }
}

$tmpBase = sys_get_temp_dir() . '/fnctrl-mj-' . bin2hex(random_bytes(6));
mkdir($tmpBase, 0700);
register_shutdown_function(static function () use ($tmpBase): void {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmpBase, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        // a link (runs/ or journal.json as a symbolic link) is removed itself, never followed
        ($f->isLink() || !$f->isDir()) ? @unlink($f->getPathname()) : @rmdir($f->getPathname());
    }
    @rmdir($tmpBase);
});
$n = 0;
$freshDir = static function () use ($tmpBase, &$n): string {
    $d = $tmpBase . '/m' . ++$n;
    mkdir($d, 02750);
    return $d;
};
$fp = MigrationJournal::fingerprint('db.internal', 3306, 'cmrweb');
$fpOther = MigrationJournal::fingerprint('db.internal', 3306, 'otherdb');
$expectThrow = static function (callable $f, string $class, string $contains = ''): ?string {
    try {
        $f();
    } catch (Throwable $e) {
        return ($e instanceof $class && ($contains === '' || str_contains($e->getMessage(), $contains))) ? null : get_class($e) . ': ' . $e->getMessage();
    }
    return 'no exception';
};
$tmpFiles = static fn (string $d): array => array_merge(glob($d . '/*.tmp') ?: [], glob($d . '/runs/*.tmp') ?: []);
$snapshot = static function (string $d): array {
    $out = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS)) as $f) {
        $out[substr($f->getPathname(), strlen($d))] = hash_file('sha256', $f->getPathname());
    }
    ksort($out);
    return $out;
};

// ---- identity
mj_check('fingerprint: 64-hex, deterministic, no plaintext host or database', preg_match('/^[0-9a-f]{64}$/', $fp) === 1 && $fp === MigrationJournal::fingerprint('DB.internal', 3306, 'cmrweb') && $fp !== $fpOther && !str_contains($fp, 'cmrweb'));
mj_check('run id: timestamp plus 16 random bytes (32 hex)', preg_match('/^\d{8}-\d{6}-[0-9a-f]{32}$/', MigrationJournal::newRunId()) === 1 && MigrationJournal::newRunId() !== MigrationJournal::newRunId());
mj_check('known-outcome classification disabled', MIGRATION_KNOWN_OUTCOMES_ENABLED === false);

// ---- happy path with terminal archive
$d = $freshDir();
$j = new MigrationJournal($d, $fp);
mj_check('no journal and no runs: state none', $j->state()['status'] === 'none');
$runId = $j->beginRun('update', ['sql_mode' => 'STRICT_TRANS_TABLES']);
$seenOnDisk = null;
$calls = 0;
$result = $j->guardStarted('023_x.sql#1', ['kind' => 'statement', 'migration' => '023_x.sql', 'index' => 1, 'sha256' => str_repeat('a', 64)], static function () use ($j, &$seenOnDisk, &$calls): string {
    $calls++;
    $disk = json_decode((string)file_get_contents($j->journalPath()), true);
    $seenOnDisk = $disk['steps'][0]['state'] ?? null;
    return 'ran';
});
mj_check('guardStarted: the action runs once and returns its result', $calls === 1 && $result === 'ran');
mj_check('guardStarted: when the action runs, "started" is already on disk', $seenOnDisk === 'started');
$j->completeStep('023_x.sql#1');
$j->finishRun('finished');
$state = $j->state();
$archive = $j->archivePath($runId);
mj_check('finished run: journal archived with the archive SHA-256', $state['status'] === 'finished' && $state['journal']['archive'] === 'archived' && $state['journal']['archive_sha256'] === hash_file('sha256', $archive));
mj_check('journal and archive files are 0640, no temporary file left', (fileperms($j->journalPath()) & 0777) === 0640 && (fileperms($archive) & 0777) === 0640 && $tmpFiles($d) === []);
$stored = (string)file_get_contents($j->journalPath()) . (string)file_get_contents($archive);
mj_check('journal stores the fingerprint, never host or database name', str_contains($stored, $fp) && !str_contains($stored, 'cmrweb') && !str_contains($stored, 'db.internal'));
$before = $snapshot($d);
$j->state();
mj_check('state() never modifies anything', $snapshot($d) === $before);
$run2 = $j->beginRun('database_page');
mj_check('a new run may start after a finished and archived run', $run2 !== $runId && $j->state()['status'] === 'open');

// ---- every failure point of the "started" write: the action never runs
$points = [
    ['open', 'cannot create the temporary'],
    ['write_short', 'failed at write'],
    ['write', 'failed at write'],
    ['flush', 'failed at flush'],
    ['fsync', 'failed at fsync'],
    ['close', 'failed at close'],
    ['chmod', 'failed at chmod'],
    ['rename', 'failed at rename'],
    ['fsync_dir', 'durability is unconfirmed'],
];
foreach ($points as [$point, $message]) {
    $d = $freshDir();
    (new MigrationJournal($d, $fp))->beginRun('update');
    $journalBefore = (string)file_get_contents($d . '/journal.json');
    $ops = new FaultyOps($point, $point === 'fsync_dir' ? $d : '.tmp');
    $jf = new MigrationJournal($d, $fp, $ops);
    // An object counter: arrow functions capture variables by value, so a plain $calls would never change here.
    $sql = new class {
        public int $calls = 0;
    };
    $err = $expectThrow(static fn () => $jf->guardStarted('s#1', ['kind' => 'statement'], static function () use ($sql): void {
        $sql->calls++;
    }), JournalDurabilityException::class, $message);
    mj_check("{$point} failure: JournalDurabilityException ({$message})", $err === null, (string)$err);
    mj_check("{$point} failure: the protected action (SQL) did NOT run", $sql->calls === 0);
    if ($point === 'fsync_dir') {
        mj_check('fsync_dir failure: renamed but treated as unconfirmed (exception raised, no execution)', $err === null && $sql->calls === 0);
    } else {
        mj_check("{$point} failure: previous journal unchanged and no temporary file left", (string)file_get_contents($d . '/journal.json') === $journalBefore && $tmpFiles($d) === []);
    }
}

$d = $freshDir();
(new MigrationJournal($d, $fp))->beginRun('update');
$jf = new MigrationJournal($d, $fp, new FaultyOps());
$sql = new class {
    public int $calls = 0;
};
$expectThrow(static fn () => $jf->guardStarted('s#1', ['kind' => 'statement'], static function () use ($sql): void {
    $sql->calls++;
}), JournalDurabilityException::class);
mj_check('control: with no failure the same counter records exactly one execution', $sql->calls === 1);

// ---- interrupted temporary file from a crash does not affect the journal
$d = $freshDir();
$j = new MigrationJournal($d, $fp);
$j->beginRun('update');
file_put_contents($d . '/journal.json.deadbeefcafe.tmp', '{"format":1,"run_id":"partial');
mj_check('stale partial temporary file: journal still valid and open', $j->state()['status'] === 'open');
$j->guardStarted('s#1', ['kind' => 'statement'], static fn (): bool => true);
mj_check('stale partial temporary file: new writes still work', ($j->state()['journal']['steps'][0]['state'] ?? '') === 'started');

// ---- fail-closed reading
$d = $freshDir();
file_put_contents($d . '/journal.json', '{"format":1, "run_id": ');
mj_check('corrupt JSON: state() refuses', $expectThrow(static fn () => (new MigrationJournal($d, $fp))->state(), MigrationJournalException::class, 'not valid JSON') === null);
mj_check('corrupt JSON: no new run', $expectThrow(static fn () => (new MigrationJournal($d, $fp))->beginRun('update'), MigrationJournalException::class) === null);

$d = $freshDir();
(new MigrationJournal($d, $fp))->beginRun('update');
mj_check('database fingerprint mismatch: refused', $expectThrow(static fn () => (new MigrationJournal($d, $fpOther))->state(), MigrationJournalException::class, 'fingerprint mismatch') === null);

$invalid = [
    'unknown status' => ['status' => 'running'],
    'unknown entry' => ['entry' => 'cron'],
    'bad run id' => ['run_id' => '../../etc'],
    'open run with archive pending' => ['archive' => 'pending'],
    'steps not a list' => ['steps' => ['a' => 1]],
    'unknown step state' => ['steps' => [['key' => 'x', 'state' => 'failed_known', 'started_at' => '2026-11-21T10:00:00+00:00', 'info' => ['kind' => 'statement']]]],
    'duplicate step key' => ['steps' => [['key' => 'x', 'state' => 'started', 'started_at' => '2026-11-21T10:00:00+00:00', 'info' => ['kind' => 'statement']], ['key' => 'x', 'state' => 'started', 'started_at' => '2026-11-21T10:00:00+00:00', 'info' => ['kind' => 'statement']]]],
    'unknown top-level field' => ['host' => 'db.internal'],
    'open run with finished_at' => ['finished_at' => '2026-11-21T10:00:00+00:00'],
    'open run with archive_sha256' => ['archive_sha256' => str_repeat('a', 64)],
    'unknown meta field (plaintext host)' => ['meta' => ['host' => 'db.internal']],
    'meta with a bad value' => ['meta' => ['sql_mode' => "x'; DROP"]],
    'step without info' => ['steps' => [['key' => 'x', 'state' => 'started', 'started_at' => '2026-11-21T10:00:00+00:00']]],
    'step info with SQL text' => ['steps' => [['key' => 'x', 'state' => 'started', 'started_at' => '2026-11-21T10:00:00+00:00', 'info' => ['kind' => 'statement', 'sql' => 'UPDATE customers SET x=1']]]],
    'completed step without finished_at' => ['steps' => [['key' => 'x', 'state' => 'completed', 'started_at' => '2026-11-21T10:00:00+00:00', 'info' => ['kind' => 'statement']]]],
    'unknown step without error' => ['steps' => [['key' => 'x', 'state' => 'unknown', 'started_at' => '2026-11-21T10:00:00+00:00', 'finished_at' => '2026-11-21T10:00:01+00:00', 'info' => ['kind' => 'statement']]]],
    'error on a completed step' => ['steps' => [['key' => 'x', 'state' => 'completed', 'started_at' => '2026-11-21T10:00:00+00:00', 'finished_at' => '2026-11-21T10:00:01+00:00', 'info' => ['kind' => 'statement'], 'error' => ['class' => 'E', 'sqlstate' => null, 'driver_code' => null, 'message' => 'x']]]],
    'step key with illegal characters' => ['steps' => [['key' => '../x', 'state' => 'started', 'started_at' => '2026-11-21T10:00:00+00:00', 'info' => ['kind' => 'statement']]]],
    'bad timestamp' => ['created_at' => 'yesterday'],
    'format 2' => ['format' => 2],
];
foreach ($invalid as $label => $patch) {
    $d = $freshDir();
    $j = new MigrationJournal($d, $fp);
    $j->beginRun('update');
    $data = json_decode((string)file_get_contents($d . '/journal.json'), true);
    file_put_contents($d . '/journal.json', json_encode(array_merge($data, $patch)));
    mj_check("invalid structure ({$label}): refused", $expectThrow(static fn () => $j->state(), MigrationJournalException::class, 'invalid') === null);
}

$d = $freshDir();
$target = $freshDir();
(new MigrationJournal($target, $fp))->beginRun('update');
symlink($target . '/journal.json', $d . '/journal.json');
mj_check('journal.json as a symbolic link: refused', $expectThrow(static fn () => (new MigrationJournal($d, $fp))->state(), MigrationJournalException::class, 'symbolic link') === null);

$terminalCases = [
    'finished run without finished_at' => static function (array $j): array { unset($j['finished_at']); return $j; },
    'pending archive with archive_sha256' => static function (array $j): array { $j['archive'] = 'pending'; return $j; },
    'archived without archive_sha256' => static function (array $j): array { unset($j['archive_sha256']); return $j; },
    'finished run with a started step' => static function (array $j): array { $j['steps'][] = ['key' => 'y', 'state' => 'started', 'started_at' => '2026-11-21T10:00:00+00:00', 'info' => ['kind' => 'statement']]; return $j; },
    'terminal run with archive none' => static function (array $j): array { $j['archive'] = 'none'; unset($j['archive_sha256']); return $j; },
];
foreach ($terminalCases as $label => $mutate) {
    $d = $freshDir();
    $j = new MigrationJournal($d, $fp);
    $j->beginRun('update');
    $j->finishRun('finished');
    $data = json_decode((string)file_get_contents($d . '/journal.json'), true);
    file_put_contents($d . '/journal.json', json_encode($mutate($data)));
    mj_check("invalid terminal structure ({$label}): refused", $expectThrow(static fn () => $j->state(), MigrationJournalException::class, 'invalid') === null);
}

// ---- B1: chmod happens while the file is open, BEFORE its fsync
$d = $freshDir();
$rec = new FaultyOps();
(new MigrationJournal($d, $fp, $rec))->beginRun('update');
$order = array_values(array_map(static fn (array $e): string => $e[0], array_filter($rec->log, static fn (array $e): bool => str_contains($e[1], 'journal.json') || ($e[0] === 'fsync_dir' && $e[1] === $d))));
mj_check('write order: open, write, flush, chmod, fsync, close, rename, folder fsync', $order === ['open', 'write', 'flush', 'chmod', 'fsync', 'close', 'rename', 'fsync_dir'], json_encode($order));

// ---- B2: a folder fsync failure after a visible rename blocks every later run, also in a new process
$d = $freshDir();
(new MigrationJournal($d, $fp))->beginRun('update');
// fsync_dir calls in finishRun: 1 journal "pending", 2 parent after mkdir runs/, 3 runs/ after the archive, 4 journal "archived"
$jf = new MigrationJournal($d, $fp, new FaultyOps('fsync_dir', $d, 4));
$err = $expectThrow(static fn () => $jf->finishRun('finished'), JournalDurabilityException::class, 'blocked by the UNCONFIRMED marker');
mj_check('final journal folder fsync fails: finishRun reports unconfirmed durability', $err === null, (string)$err);
$disk = json_decode((string)file_get_contents($d . '/journal.json'), true);
mj_check('final journal folder fsync fails: the "archived" journal IS visible (the dangerous case)', ($disk['archive'] ?? '') === 'archived');
$fresh = new MigrationJournal($d, $fp); // a new process
mj_check('final journal folder fsync fails: UNCONFIRMED marker written', is_file($d . '/UNCONFIRMED'));
mj_check('final journal folder fsync fails: state() refuses in a new process', $expectThrow(static fn () => $fresh->state(), MigrationJournalException::class, 'UNCONFIRMED') === null);
mj_check('final journal folder fsync fails: no new run in a new process', $expectThrow(static fn () => $fresh->beginRun('update'), MigrationJournalException::class, 'UNCONFIRMED') === null);
$d = $freshDir();
(new MigrationJournal($d, $fp))->beginRun('update');
$jf = new MigrationJournal($d, $fp, new FaultyOps('fsync_dir', $d));
$expectThrow(static fn () => $jf->guardStarted('s#1', ['kind' => 'statement'], static fn (): bool => true), JournalDurabilityException::class);
mj_check('started folder fsync fails: UNCONFIRMED marker blocks every later access', is_file($d . '/UNCONFIRMED') && $expectThrow(static fn () => (new MigrationJournal($d, $fp))->state(), MigrationJournalException::class, 'UNCONFIRMED') === null);
$d = $freshDir();
(new MigrationJournal($d, $fp))->beginRun('update');
$ops = new FaultyOps('fsync_dir', $d);
$ops->alsoFailOpenOf = '/UNCONFIRMED';
$jf = new MigrationJournal($d, $fp, $ops);
$err = $expectThrow(static fn () => $jf->guardStarted('s#1', ['kind' => 'statement'], static fn (): bool => true), JournalDurabilityException::class, 'marker could not be created either; other processes are NOT blocked');
mj_check('marker cannot be created: the exception says so explicitly (other processes NOT blocked)', $err === null, (string)$err);

// ---- UNCONFIRMED marker outcomes are reported exactly
$markerCase = static function (callable $configure) use ($freshDir, $fp, $expectThrow): array {
    $d = $freshDir();
    (new MigrationJournal($d, $fp))->beginRun('update');
    $ops = new FaultyOps('fsync_dir', $d); // the journal's folder fsync (1st) fails
    $configure($ops, $d);
    $message = '';
    try {
        (new MigrationJournal($d, $fp, $ops))->guardStarted('s#1', ['kind' => 'statement'], static fn (): bool => true);
    } catch (JournalDurabilityException $e) {
        $message = $e->getMessage();
    }
    $blocked = $expectThrow(static fn () => (new MigrationJournal($d, $fp))->state(), MigrationJournalException::class, 'UNCONFIRMED') === null;
    return [$message, $blocked, is_file($d . '/UNCONFIRMED')];
};
[$m, $blocked, $exists] = $markerCase(static function (FaultyOps $o, string $d): void {
});
mj_check('marker written and synchronised: reported as such, blocks', str_contains($m, '(written and synchronised)') && $blocked && $exists, $m);
[$m, $blocked, $exists] = $markerCase(static function (FaultyOps $o, string $d): void {
    $o->alwaysFailFsyncDirOf = $d;
});
mj_check('marker visible but its folder fsync failed: NOT claimed durable, still blocks', str_contains($m, 'NOT confirmed as durable') && !str_contains($m, 'written and synchronised') && $blocked && $exists, $m);
[$m, $blocked, $exists] = $markerCase(static function (FaultyOps $o, string $d): void {
    $o->markerFail = 'fsync';
});
mj_check('marker file fsync failed: NOT claimed durable, still blocks', str_contains($m, 'NOT confirmed as durable') && $blocked && $exists, $m);
[$m, $blocked, $exists] = $markerCase(static function (FaultyOps $o, string $d): void {
    $o->markerFail = 'close';
});
mj_check('marker fclose failed: NOT claimed durable, still blocks', str_contains($m, 'NOT confirmed as durable') && $blocked && $exists, $m);
$d = $freshDir();
(new MigrationJournal($d, $fp))->beginRun('update');
file_put_contents($d . '/UNCONFIRMED', "earlier\n");
$ops = new FaultyOps('fsync_dir', $d);
$m = '';
try {
    // the earlier marker already blocks openRun(); write directly through a run that is not blocked yet
    (new MigrationJournal($d, $fp, $ops))->state();
} catch (MigrationJournalException $e) {
    $m = $e->getMessage();
}
mj_check('an existing marker blocks before anything is written', str_contains($m, 'UNCONFIRMED'));

// ---- strictly sequential steps, also across instances
$d = $freshDir();
$j = new MigrationJournal($d, $fp);
$j->beginRun('update');
$j->guardStarted('a#1', ['kind' => 'statement'], static fn (): bool => true); // left "started"
$seq = static function (MigrationJournal $journal, string $key): array {
    $sql = new class {
        public int $calls = 0;
    };
    $message = '';
    try {
        $journal->guardStarted($key, ['kind' => 'statement'], static function () use ($sql): void {
            $sql->calls++;
        });
    } catch (MigrationJournalException $e) {
        $message = $e->getMessage();
    }
    return [$message, $sql->calls];
};
[$m, $c] = $seq($j, 'b#2');
mj_check('a second step is refused while the first is still started; its action does not run', str_contains($m, 'a#1 is started') && $c === 0, $m);
[$m, $c] = $seq(new MigrationJournal($d, $fp), 'b#2');
mj_check('the same refusal from a new instance loading the journal', str_contains($m, 'a#1 is started') && $c === 0, $m);
$j->failStep('a#1', new RuntimeException('lost connection'));
[$m, $c] = $seq(new MigrationJournal($d, $fp), 'b#2');
mj_check('a second step is refused after the first became unknown; its action does not run', str_contains($m, 'a#1 is unknown') && $c === 0, $m);
mj_check('refused steps are not recorded', count((new MigrationJournal($d, $fp))->state()['journal']['steps']) === 1);
$d = $freshDir();
$j = new MigrationJournal($d, $fp);
$j->beginRun('update');
$j->guardStarted('a#1', ['kind' => 'statement'], static fn (): bool => true);
$j->completeStep('a#1');
[$m, $c] = $seq(new MigrationJournal($d, $fp), 'b#2');
mj_check('control: after the first step completed, the second runs', $m === '' && $c === 1, $m);

// ---- B3: meta and info only accept the explicit fields
$d = $freshDir();
$j = new MigrationJournal($d, $fp);
foreach ([
    'plaintext host' => ['host' => 'db.internal'],
    'database name' => ['database' => 'cmrweb'],
    'dsn' => ['dsn' => 'mysql:host=x;dbname=y'],
    'password' => ['password' => 'secret'],
    'sql_mode with quotes' => ['sql_mode' => "STRICT'"],
    'oversized sql_mode' => ['sql_mode' => str_repeat('A', 400)],
    'wrong type' => ['autocommit' => 1],
    'list instead of object' => ['STRICT'],
] as $label => $meta) {
    mj_check("meta rejected ({$label})", $expectThrow(static fn () => $j->beginRun('update', $meta), InvalidArgumentException::class) === null);
}
mj_check('meta rejected: nothing was written', !file_exists($d . '/journal.json'));
$okRun = $j->beginRun('update', ['sql_mode' => 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION', 'autocommit' => true, 'all_innodb' => true, 'from_version' => '1.6.0', 'to_version' => '1.6.1', 'php_version' => '8.5.12', 'server_version' => '11.8.10-MariaDB-ubu2404']);
mj_check('meta accepted with the allowed fields', $j->state()['status'] === 'open');
foreach ([
    'missing kind' => ['migration' => '023_x.sql'],
    'SQL text' => ['kind' => 'statement', 'sql' => 'DELETE FROM customers'],
    'customer data' => ['kind' => 'hook', 'customer' => 'ACME'],
    'bad migration name' => ['kind' => 'statement', 'migration' => '../../etc/passwd'],
    'bad hash' => ['kind' => 'statement', 'sha256' => 'abc'],
    'negative index' => ['kind' => 'statement', 'index' => -1],
    'unknown kind' => ['kind' => 'shell'],
] as $label => $info) {
    $sql = new class {
        public int $calls = 0;
    };
    $err = $expectThrow(static fn () => $j->guardStarted('k#' . md5($label), $info, static function () use ($sql): void {
        $sql->calls++;
    }), InvalidArgumentException::class);
    mj_check("info rejected ({$label}), action not run", $err === null && $sql->calls === 0, (string)$err);
}
mj_check('info rejected: no step recorded', $j->state()['journal']['steps'] === []);

// ---- runs/ as a symbolic link
$d = $freshDir();
$other = $freshDir();
mkdir($other . '/runs');
symlink($other . '/runs', $d . '/runs');
$j = new MigrationJournal($d, $fp);
mj_check('runs/ as a symbolic link: state() refuses', $expectThrow(static fn () => $j->state(), MigrationJournalException::class, 'symbolic link') === null);
mj_check('runs/ as a symbolic link: no run, nothing archived into it', $expectThrow(static fn () => $j->beginRun('update'), MigrationJournalException::class) === null && glob($other . '/runs/*') === []);

// ---- missing journal with archived runs, missing / tampered archives
$d = $freshDir();
$j = new MigrationJournal($d, $fp);
$r = $j->beginRun('update');
$j->finishRun('finished');
unlink($d . '/journal.json');
mj_check('journal missing although archived runs exist: refused (no new run)', $expectThrow(static fn () => $j->beginRun('update'), MigrationJournalException::class, 'missing although archived runs exist') === null);

$d = $freshDir();
$j = new MigrationJournal($d, $fp);
$r = $j->beginRun('update');
$j->finishRun('finished');
unlink($j->archivePath($r));
mj_check('terminal archive missing: refused (no new run)', $expectThrow(static fn () => $j->beginRun('update'), MigrationJournalException::class, 'is missing') === null);

$d = $freshDir();
$j = new MigrationJournal($d, $fp);
$r = $j->beginRun('update');
$j->finishRun('finished');
file_put_contents($j->archivePath($r), "tampered\n");
mj_check('terminal archive changed: refused', $expectThrow(static fn () => $j->state(), MigrationJournalException::class, 'does not match') === null);

// ---- archive creation failures block new runs until repaired
$archiveFailures = [
    'runs folder cannot be created' => new FaultyOps('mkdir', '/runs'),
    'runs folder not synchronised' => null, // built per folder below
    'archive file write fails' => new FaultyOps('write', '/runs/'),
    'archive rename fails' => new FaultyOps('rename', '/runs/'),
    'archive folder fsync fails' => new FaultyOps('fsync_dir', '/runs'),
    'final journal update fails' => new FaultyOps('rename', '/journal.json', 2),
];
foreach ($archiveFailures as $label => $ops) {
    $d = $freshDir();
    (new MigrationJournal($d, $fp))->beginRun('update');
    if ($label === 'runs folder not synchronised') {
        $ops = new FaultyOps('fsync_dir', $d, 2); // 1: journal "pending" write, 2: parent fsync after mkdir runs/
    }
    $jf = new MigrationJournal($d, $fp, $ops);
    $err = $expectThrow(static fn () => $jf->finishRun('finished'), JournalDurabilityException::class);
    mj_check("archive failure ({$label}): finishRun reports it", $err === null, (string)$err);
    $j = new MigrationJournal($d, $fp);
    mj_check("archive failure ({$label}): state refuses (archive incomplete, missing or unconfirmed)", $expectThrow(static fn () => $j->state(), MigrationJournalException::class) === null);
    mj_check("archive failure ({$label}): no new run while archival is incomplete", $expectThrow(static fn () => $j->beginRun('update'), MigrationJournalException::class) === null);
}

// ---- runs that need recovery: never a silent restart
$d = $freshDir();
$j = new MigrationJournal($d, $fp);
$j->beginRun('update');
mj_check('open run: no new run', $expectThrow(static fn () => $j->beginRun('update'), MigrationJournalException::class, 'is open') === null);
$j->guardStarted('s#1', ['kind' => 'statement'], static fn (): bool => true);
$j->failStep('s#1', new RuntimeException('boom'));
mj_check('failed step is recorded as unknown (classification disabled)', ($j->state()['journal']['steps'][0]['state'] ?? '') === 'unknown');
mj_check('a run with an unknown step cannot finish cleanly', $expectThrow(static fn () => $j->finishRun('finished'), MigrationJournalException::class, 'cannot finish cleanly') === null);
$j->finishRun('failed');
mj_check('failed (archived) run: state failed, no new run', $j->state()['status'] === 'failed' && $expectThrow(static fn () => $j->beginRun('update'), MigrationJournalException::class, 'needs recovery') === null);
$d = $freshDir();
$j = new MigrationJournal($d, $fp);
$j->beginRun('update');
$j->guardStarted('s#1', ['kind' => 'statement'], static fn (): bool => true);
mj_check('the same step cannot be started twice in a run', $expectThrow(static fn () => $j->guardStarted('s#1', ['kind' => 'statement'], static fn (): bool => true), MigrationJournalException::class, 'already started') === null);
mj_check('a step cannot be completed twice', ($j->completeStep('s#1') ?? true) && $expectThrow(static fn () => $j->completeStep('s#1'), MigrationJournalException::class, 'already completed') === null);
mj_check('no step operations without an open run', $expectThrow(static fn () => (new MigrationJournal($freshDir(), $fp))->guardStarted('x', ['kind' => 'statement'], static fn (): bool => true), MigrationJournalException::class, 'no open migration run') === null);

// ---- error sanitisation
$pdoE = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'ACME B.V. Main Street 1' for key 'uq_customer'");
$pdoE->errorInfo = ['23000', 1062, "Duplicate entry 'ACME B.V. Main Street 1' for key 'uq_customer'"];
$s = MigrationJournal::sanitizeError($pdoE);
mj_check('sanitize: SQLSTATE and driver code kept', $s['sqlstate'] === '23000' && $s['driver_code'] === 1062 && $s['class'] === 'PDOException');
mj_check('sanitize: quoted literals (customer data) redacted', !str_contains($s['message'], 'ACME') && str_contains($s['message'], "'?'"));
$conn = new PDOException('SQLSTATE[HY000] [2002] php_network_getaddresses: getaddrinfo for db.internal failed; database cmrweb, user cmr_app');
$s = MigrationJournal::sanitizeError($conn, ['db.internal', 'cmrweb', 'cmr_app']);
mj_check('sanitize: given secrets (host, database, user) redacted', !str_contains($s['message'], 'db.internal') && !str_contains($s['message'], 'cmrweb') && !str_contains($s['message'], 'cmr_app'));
$s = MigrationJournal::sanitizeError(new RuntimeException(str_repeat('x', 1000) . "\n\nmore"));
mj_check('sanitize: message capped at 300 characters, single line', strlen($s['message']) === 300 && !str_contains($s['message'], "\n"));
$d = $freshDir();
$j = new MigrationJournal($d, $fp);
$j->beginRun('update');
$j->guardStarted('s#1', ['kind' => 'statement'], static fn (): bool => true);
$j->failStep('s#1', $pdoE);
mj_check('failStep stores only the sanitised error', !str_contains((string)file_get_contents($d . '/journal.json'), 'ACME') && ($j->state()['journal']['steps'][0]['error']['driver_code'] ?? null) === 1062);

echo 'migration journal: ' . ($failures === 0 ? 'all checks passed' : $failures . ' failed checks') . "\n";
exit($failures === 0 ? 0 : 1);
