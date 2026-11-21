<?php

declare(strict_types=1);

/*
 * v1.6.1 (Entrega 1C.3c-1) — Migration Journal Core.
 *
 * A durable record of a migration run, kept in storage/migrations/journal.json, with one archived copy per finished
 * run in storage/migrations/runs/<run_id>.json. This file only persists and validates the journal; it executes no
 * SQL and knows nothing about connections, locks or migrations (later deliveries 1C.3c-2..6 use it).
 *
 * Guarantees:
 * - Every write is atomic and durable, with every return value checked: unique temporary file opened with "xb",
 *   full fwrite, fflush, chmod 0640 (while still open, so the permission change is covered by the file fsync), fsync
 *   of the file, fclose, rename over the target, fsync of the parent folder. Any failure throws
 *   JournalDurabilityException.
 * - A failed parent-folder fsync AFTER the rename leaves a new journal that is visible but not confirmed. The
 *   journal then tries to write the persistent block marker UNCONFIRMED (storage/migrations/UNCONFIRMED). While the
 *   marker EXISTS, state() refuses and no run can start, in any process and after a restart; only an operator removes
 *   it after checking (repair procedure, 1C.3e). The exception reports which of three outcomes happened:
 *     marker written and synchronised (file write + fflush + fsync + fclose and folder fsync all succeeded);
 *     marker visible but not confirmed as durable (it exists, but a write/fsync/fclose or the folder fsync failed,
 *       or it already existed): it blocks while it exists, but it may not survive a crash of the machine;
 *     marker not created: nothing blocks other processes; the exception says so explicitly.
 *   No durability is claimed beyond what the file system confirmed.
 * - guardStarted() runs the given action ONLY after the "started" record of that step is durably written. If it
 *   cannot be confirmed, the action (later: the SQL statement) is never called. Steps are strictly sequential: a new
 *   step is refused while any earlier step of the run is "started" or "unknown" (checked on the journal on disk, so
 *   it holds across instances and processes).
 * - Reading fails closed (MigrationJournalException): UNCONFIRMED marker, unreadable, linked, corrupt or structurally
 *   invalid journal (strict schema: required/forbidden fields per state, no unknown fields, consistent run, step and
 *   archive states), database fingerprint mismatch, journal missing while archived runs exist, runs/ as a link, or a
 *   terminal run whose archive is missing, incomplete or different. A new run can only start after a cleanly finished
 *   and archived run (or when no run ever existed); open or failed runs need recovery (1C.3c-3).
 * - Terminal ordering: 1) journal with the terminal status and archive "pending"; 2) runs/<run_id>.json; 3) journal
 *   with archive "archived" and the archive's SHA-256. A failure at 2) or 3) blocks new runs until repaired.
 * - meta (run) and info (step) only accept the explicit fields below, with types and sizes checked: no host,
 *   database name, user, DSN, credentials, SQL text or customer data can be stored through them.
 * - Known-outcome error classification is disabled (MIGRATION_KNOWN_OUTCOMES_ENABLED): every failed step is "unknown".
 * - Error messages are sanitised (quoted literals and given secrets redacted, length capped).
 * - Automatic retention of runs/ is disabled.
 */

/** Known-outcome classification (K1/K2/K3) stays disabled until it is validated on MariaDB 11.8.10 (staging). */
const MIGRATION_KNOWN_OUTCOMES_ENABLED = false;

/** The journal cannot be trusted (corrupt, missing, inconsistent, other database, archive incomplete, unconfirmed). */
final class MigrationJournalException extends RuntimeException
{
}

/** A journal write could not be confirmed as durable. Nothing that depends on it may run. */
final class JournalDurabilityException extends RuntimeException
{
}

/** The file system operations the journal needs; replaceable so every failure point can be tested. */
interface JournalFileOps
{
    /** @return resource|false */
    public function open(string $path, string $mode): mixed;

    /** @param resource $handle */
    public function write(mixed $handle, string $data): int|false;

    /** @param resource $handle */
    public function flush(mixed $handle): bool;

    /** @param resource $handle */
    public function fsync(mixed $handle): bool;

    /** @param resource $handle */
    public function close(mixed $handle): bool;

    public function chmod(string $path, int $mode): bool;

    public function rename(string $from, string $to): bool;

    public function unlink(string $path): bool;

    public function mkdir(string $path, int $mode): bool;

    public function fsyncDir(string $dir): bool;

    public function read(string $path): string|false;
}

/** Real file system. */
final class NativeJournalFileOps implements JournalFileOps
{
    public function open(string $path, string $mode): mixed
    {
        return @fopen($path, $mode);
    }

    public function write(mixed $handle, string $data): int|false
    {
        return @fwrite($handle, $data);
    }

    public function flush(mixed $handle): bool
    {
        return @fflush($handle);
    }

    public function fsync(mixed $handle): bool
    {
        return @fsync($handle);
    }

    public function close(mixed $handle): bool
    {
        return @fclose($handle);
    }

    public function chmod(string $path, int $mode): bool
    {
        return @chmod($path, $mode);
    }

    public function rename(string $from, string $to): bool
    {
        return @rename($from, $to);
    }

    public function unlink(string $path): bool
    {
        return @unlink($path);
    }

    public function mkdir(string $path, int $mode): bool
    {
        return @mkdir($path, $mode);
    }

    public function fsyncDir(string $dir): bool
    {
        $h = @fopen($dir, 'r');
        if ($h === false) {
            return false;
        }
        $synced = @fsync($h);
        $closed = @fclose($h);
        return $synced && $closed;
    }

    public function read(string $path): string|false
    {
        return @file_get_contents($path);
    }
}

final class MigrationJournal
{
    public const FORMAT = 1;
    public const UNCONFIRMED_MARKER = 'UNCONFIRMED';
    private const ENTRIES = ['update', 'database_page', 'installer'];
    private const RUN_STATUSES = ['open', 'finished', 'failed'];
    private const STEP_STATES = ['started', 'completed', 'unknown'];
    private const MAX_STEPS = 10000;
    private const MAX_FIELD_BYTES = 2048;
    private const RUN_ID = '/^\d{8}-\d{6}-[0-9a-f]{32}$/';
    private const SHA256 = '/^[0-9a-f]{64}$/';
    private const TIMESTAMP = '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/';
    private const STEP_KEY = '/^[A-Za-z0-9_.#:-]{1,200}$/';

    private readonly JournalFileOps $ops;

    public function __construct(
        private readonly string $dir,
        private readonly string $dbFingerprint,
        ?JournalFileOps $ops = null
    ) {
        if (preg_match(self::SHA256, $dbFingerprint) !== 1) {
            throw new InvalidArgumentException('database fingerprint must be a SHA-256 hex string');
        }
        $this->ops = $ops ?? new NativeJournalFileOps();
    }

    /** SHA-256 identity of a database; host, port and name are never stored in plaintext. */
    public static function fingerprint(string $host, int $port, string $database): string
    {
        return hash('sha256', "fnctrl-db-v1\n" . strtolower($host) . ':' . $port . '/' . $database);
    }

    /** Timestamp plus 16 random bytes (128 bits). */
    public static function newRunId(): string
    {
        return date('Ymd-His') . '-' . bin2hex(random_bytes(16));
    }

    public function journalPath(): string
    {
        return $this->dir . '/journal.json';
    }

    public function archivePath(string $runId): string
    {
        return $this->dir . '/runs/' . $runId . '.json';
    }

    public function unconfirmedMarkerPath(): string
    {
        return $this->dir . '/' . self::UNCONFIRMED_MARKER;
    }

    /**
     * Current state; never modifies anything. Throws MigrationJournalException when it cannot be trusted.
     * @return array{status:string, journal:?array<string,mixed>}
     */
    public function state(): array
    {
        if (file_exists($this->unconfirmedMarkerPath()) || is_link($this->unconfirmedMarkerPath())) {
            throw new MigrationJournalException('a journal write could not be confirmed as durable (UNCONFIRMED marker); no run is allowed until an operator checks and repairs it');
        }
        $this->assertRunsNotLinked();
        $path = $this->journalPath();
        if (is_link($path)) {
            throw new MigrationJournalException('journal.json is a symbolic link');
        }
        if (!file_exists($path)) {
            if ($this->archivedRuns() !== []) {
                throw new MigrationJournalException('journal.json is missing although archived runs exist');
            }
            return ['status' => 'none', 'journal' => null];
        }
        $journal = $this->readValidated($path);
        if ($journal['status'] !== 'open') {
            $this->verifyArchive($journal);
        }
        return ['status' => $journal['status'], 'journal' => $journal];
    }

    /** Starts a new run. Only after no run at all or a cleanly finished and archived one. */
    public function beginRun(string $entry, array $meta = []): string
    {
        if (!in_array($entry, self::ENTRIES, true)) {
            throw new InvalidArgumentException('unknown journal entry point: ' . $entry);
        }
        self::checkMeta($meta, InvalidArgumentException::class);
        $state = $this->state();
        if ($state['status'] !== 'none' && $state['status'] !== 'finished') {
            throw new MigrationJournalException('the previous migration run is ' . $state['status'] . ' and needs recovery; no new run is started');
        }
        $runId = self::newRunId();
        $this->writeJournal([
            'format' => self::FORMAT,
            'run_id' => $runId,
            'db_fingerprint' => $this->dbFingerprint,
            'entry' => $entry,
            'status' => 'open',
            'created_at' => gmdate('c'),
            'meta' => $meta,
            'steps' => [],
            'archive' => 'none',
        ]);
        return $runId;
    }

    /**
     * Records "started" for $key durably, then runs $action. If the record cannot be confirmed as durable, $action is
     * never called (JournalDurabilityException).
     */
    public function guardStarted(string $key, array $info, callable $action): mixed
    {
        if (preg_match(self::STEP_KEY, $key) !== 1) {
            throw new InvalidArgumentException('invalid step key');
        }
        self::checkInfo($info, InvalidArgumentException::class);
        $journal = $this->openRun();
        foreach ($journal['steps'] as $step) {
            if ($step['key'] === $key) {
                throw new MigrationJournalException('step ' . $key . ' was already started in this run');
            }
            if ($step['state'] !== 'completed') {
                // Sequential executor: nothing may run after a step whose outcome is not confirmed.
                throw new MigrationJournalException('step ' . $step['key'] . ' is ' . $step['state'] . '; no further step may start in this run');
            }
        }
        if (count($journal['steps']) >= self::MAX_STEPS) {
            throw new MigrationJournalException('too many steps in one run');
        }
        $journal['steps'][] = ['key' => $key, 'state' => 'started', 'started_at' => gmdate('c'), 'info' => $info];
        $this->writeJournal($journal);
        return $action();
    }

    public function completeStep(string $key): void
    {
        $this->setStep($key, 'completed', null);
    }

    /** A failed step is "unknown": known-outcome classification is disabled (MIGRATION_KNOWN_OUTCOMES_ENABLED). */
    public function failStep(string $key, Throwable $error, array $redact = []): void
    {
        $this->setStep($key, 'unknown', self::sanitizeError($error, $redact));
    }

    /** Terminal ordering: journal (terminal, archive pending) → runs/<run_id>.json → journal (archived + hash). */
    public function finishRun(string $status): void
    {
        if ($status !== 'finished' && $status !== 'failed') {
            throw new InvalidArgumentException('terminal status must be finished or failed');
        }
        $journal = $this->openRun();
        if ($status === 'finished') {
            foreach ($journal['steps'] as $step) {
                if ($step['state'] !== 'completed') {
                    throw new MigrationJournalException('a run with step ' . $step['key'] . ' in state ' . $step['state'] . ' cannot finish cleanly');
                }
            }
        }
        $journal['status'] = $status;
        $journal['finished_at'] = gmdate('c');
        $journal['archive'] = 'pending';
        $this->writeJournal($journal);
        $this->assertRunsNotLinked();
        $runs = $this->dir . '/runs';
        if (!is_dir($runs)) {
            if (!$this->ops->mkdir($runs, 0750)) {
                throw new JournalDurabilityException('the runs archive folder could not be created; new runs are blocked until repaired');
            }
            $this->confirmDir($this->dir, 'the runs archive folder could not be confirmed as durable');
        }
        $archive = $this->encode($journal);
        $this->writeDurably($this->archivePath($journal['run_id']), $archive);
        $journal['archive'] = 'archived';
        $journal['archive_sha256'] = hash('sha256', $archive);
        $this->writeJournal($journal);
    }

    /**
     * Error details safe to store: class, SQLSTATE, driver code and a message with quoted literals and the given
     * secrets (host, database, user ...) redacted, at most 300 characters.
     * @return array{class:string, sqlstate:?string, driver_code:?int, message:string}
     */
    public static function sanitizeError(Throwable $e, array $redact = []): array
    {
        $sqlstate = null;
        $driver = null;
        if ($e instanceof PDOException && is_array($e->errorInfo)) {
            $sqlstate = is_string($e->errorInfo[0] ?? null) && preg_match('/^[0-9A-Z]{5}$/', $e->errorInfo[0]) === 1 ? $e->errorInfo[0] : null;
            $driver = is_int($e->errorInfo[1] ?? null) ? $e->errorInfo[1] : null;
        }
        $message = $e->getMessage();
        foreach ($redact as $secret) {
            if (is_string($secret) && $secret !== '') {
                $message = str_ireplace($secret, '[redacted]', $message);
            }
        }
        $message = (string)preg_replace(["/'(?:[^'\\\\]|\\\\.|'')*'/s", '/"(?:[^"\\\\]|\\\\.|"")*"/s', '/`[^`]*`/'], ["'?'", '"?"', '`?`'], $message);
        $message = trim((string)preg_replace('/\s+/', ' ', $message));
        if (strlen($message) > 300) {
            $message = substr($message, 0, 297) . '...';
        }
        return ['class' => substr(get_class($e), 0, 120), 'sqlstate' => $sqlstate, 'driver_code' => $driver, 'message' => $message];
    }

    // ------------------------------------------------------------------ field schemas

    /**
     * meta: only these run-level fields. Values that could identify the server or hold secrets are not accepted.
     * @param class-string<Throwable> $exception
     */
    private static function checkMeta(mixed $meta, string $exception): void
    {
        $rules = [
            'sql_mode' => static fn (mixed $v): bool => is_string($v) && strlen($v) <= 300 && preg_match('/^[A-Z_,]*$/', $v) === 1,
            'update_id' => static fn (mixed $v): bool => is_string($v) && preg_match('/^\d{8}-\d{6}-[0-9a-f]{8}$/', $v) === 1,
            'from_version' => static fn (mixed $v): bool => is_string($v) && preg_match('/^\d+\.\d+\.\d+(?:-[A-Za-z0-9.-]{1,30})?$/', $v) === 1,
            'to_version' => static fn (mixed $v): bool => is_string($v) && preg_match('/^\d+\.\d+\.\d+(?:-[A-Za-z0-9.-]{1,30})?$/', $v) === 1,
            'php_version' => static fn (mixed $v): bool => is_string($v) && preg_match('/^\d+\.\d+\.\d+[A-Za-z0-9.-]{0,20}$/', $v) === 1,
            'server_version' => static fn (mixed $v): bool => is_string($v) && preg_match('/^[0-9][A-Za-z0-9.+_-]{0,59}$/', $v) === 1,
            'autocommit' => static fn (mixed $v): bool => is_bool($v),
            'all_innodb' => static fn (mixed $v): bool => is_bool($v),
        ];
        self::checkFields('meta', $meta, $rules, [], $exception);
    }

    /**
     * info: only these step-level fields (identifiers, counters and hashes; never SQL text or data).
     * @param class-string<Throwable> $exception
     */
    private static function checkInfo(mixed $info, string $exception): void
    {
        $rules = [
            'kind' => static fn (mixed $v): bool => in_array($v, ['infra', 'statement', 'hook', 'record'], true),
            'migration' => static fn (mixed $v): bool => is_string($v) && ($v === 'schema.sql' || preg_match('/^\d{3}_[A-Za-z0-9_-]{1,100}\.sql$/', $v) === 1),
            'index' => static fn (mixed $v): bool => is_int($v) && $v >= 1 && $v <= 100000,
            'line' => static fn (mixed $v): bool => is_int($v) && $v >= 1 && $v <= 10000000,
            'sha256' => static fn (mixed $v): bool => is_string($v) && preg_match(self::SHA256, $v) === 1,
            'statement_type' => static fn (mixed $v): bool => in_array($v, ['ddl', 'dml', 'set', 'dynamic', 'other'], true),
            'hook' => static fn (mixed $v): bool => is_string($v) && preg_match('/^[a-z_]{1,64}$/', $v) === 1,
            'connection_id' => static fn (mixed $v): bool => is_int($v) && $v >= 0,
        ];
        self::checkFields('info', $info, $rules, ['kind'], $exception);
    }

    /**
     * @param array<string,callable(mixed):bool> $rules
     * @param list<string> $required
     * @param class-string<Throwable> $exception
     */
    private static function checkFields(string $what, mixed $value, array $rules, array $required, string $exception): void
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new $exception($what . ' must be an object');
        }
        foreach ($required as $key) {
            if (!array_key_exists($key, $value)) {
                throw new $exception($what . '.' . $key . ' is required');
            }
        }
        foreach ($value as $key => $v) {
            if (!is_string($key) || !isset($rules[$key])) {
                throw new $exception($what . ' field not allowed: ' . (is_string($key) ? $key : '#'));
            }
            if (!$rules[$key]($v)) {
                throw new $exception($what . '.' . $key . ' has an invalid value');
            }
        }
        if (strlen((string)json_encode($value)) > self::MAX_FIELD_BYTES) {
            throw new $exception($what . ' is too large');
        }
    }

    // ------------------------------------------------------------------ internals

    /** @return array<string,mixed> */
    private function openRun(): array
    {
        $state = $this->state();
        if ($state['status'] !== 'open' || $state['journal'] === null) {
            throw new MigrationJournalException('no open migration run');
        }
        return $state['journal'];
    }

    private function setStep(string $key, string $stateName, ?array $error): void
    {
        $journal = $this->openRun();
        foreach ($journal['steps'] as $i => $step) {
            if ($step['key'] === $key) {
                if ($step['state'] !== 'started') {
                    throw new MigrationJournalException('step ' . $key . ' is already ' . $step['state']);
                }
                $journal['steps'][$i]['state'] = $stateName;
                $journal['steps'][$i]['finished_at'] = gmdate('c');
                if ($error !== null) {
                    $journal['steps'][$i]['error'] = $error;
                }
                $this->writeJournal($journal);
                return;
            }
        }
        throw new MigrationJournalException('step ' . $key . ' was never started');
    }

    private function assertRunsNotLinked(): void
    {
        if (is_link($this->dir . '/runs')) {
            throw new MigrationJournalException('the runs archive folder is a symbolic link');
        }
    }

    /** @return list<string> */
    private function archivedRuns(): array
    {
        return glob($this->dir . '/runs/*.json') ?: [];
    }

    private function encode(array $journal): string
    {
        $json = json_encode($journal, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new JournalDurabilityException('the journal could not be encoded');
        }
        return $json . "\n";
    }

    private function writeJournal(array $journal): void
    {
        $this->validate($journal, InvalidArgumentException::class);
        $this->writeDurably($this->journalPath(), $this->encode($journal));
    }

    /**
     * Atomic, durable replacement of $path: open "xb" → fwrite (complete) → fflush → chmod 0640 → fsync → fclose →
     * rename → fsync of the folder. Throws JournalDurabilityException on any failure.
     */
    private function writeDurably(string $path, string $content): void
    {
        $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $h = $this->ops->open($tmp, 'xb');
        if ($h === false) {
            throw new JournalDurabilityException('cannot create the temporary journal file');
        }
        $step = 'write';
        $ok = $this->ops->write($h, $content) === strlen($content);
        if ($ok) {
            $step = 'flush';
            $ok = $this->ops->flush($h);
        }
        if ($ok) {
            $step = 'chmod';
            $ok = $this->ops->chmod($tmp, 0640); // before the fsync: the permission change is synchronised with it
        }
        if ($ok) {
            $step = 'fsync';
            $ok = $this->ops->fsync($h);
        }
        $closed = $this->ops->close($h);
        if ($ok && !$closed) {
            $step = 'close';
            $ok = false;
        }
        if ($ok) {
            $step = 'rename';
            $ok = $this->ops->rename($tmp, $path);
        }
        if (!$ok) {
            $this->ops->unlink($tmp);
            throw new JournalDurabilityException('journal write failed at ' . $step . '; the previous journal is unchanged');
        }
        $this->confirmDir(dirname($path), 'the folder could not be synchronised after the rename; durability is unconfirmed');
    }

    /**
     * fsync of a folder after a visible change. On failure the change is visible but not confirmed: the persistent
     * UNCONFIRMED marker is written so that no process accepts this state, then JournalDurabilityException is thrown.
     */
    private function confirmDir(string $dir, string $message): void
    {
        if ($this->ops->fsyncDir($dir)) {
            return;
        }
        $suffix = match ($this->writeUnconfirmedMarker($message)) {
            'durable' => '; new runs are blocked by the UNCONFIRMED marker (written and synchronised) until an operator repairs it',
            'visible' => '; new runs are blocked by the UNCONFIRMED marker while it exists, but the marker itself is NOT confirmed as durable and may not survive a crash',
            default => '; WARNING: the UNCONFIRMED block marker could not be created either; other processes are NOT blocked',
        };
        throw new JournalDurabilityException($message . $suffix);
    }

    /**
     * @return 'durable'|'visible'|'missing' durable: written and synchronised (file and folder); visible: it exists but
     *         its durability is not confirmed (or it already existed); missing: it could not be created.
     */
    private function writeUnconfirmedMarker(string $reason): string
    {
        $marker = $this->unconfirmedMarkerPath();
        if (file_exists($marker)) {
            return 'visible'; // an earlier marker: present, but this call cannot confirm its durability
        }
        $h = $this->ops->open($marker, 'xb');
        if ($h === false) {
            return file_exists($marker) ? 'visible' : 'missing';
        }
        $data = gmdate('c') . ' ' . $reason . "\n";
        $synced = $this->ops->write($h, $data) === strlen($data) && $this->ops->flush($h) && $this->ops->fsync($h);
        $closed = $this->ops->close($h);
        $dirSynced = $this->ops->fsyncDir($this->dir);
        clearstatcache(true, $marker);
        if (!file_exists($marker)) {
            return 'missing';
        }
        return $synced && $closed && $dirSynced ? 'durable' : 'visible';
    }

    /** @return array<string,mixed> */
    private function readValidated(string $path): array
    {
        $raw = $this->ops->read($path);
        if (!is_string($raw)) {
            throw new MigrationJournalException('journal.json cannot be read');
        }
        $journal = json_decode($raw, true);
        if (!is_array($journal)) {
            throw new MigrationJournalException('journal.json is not valid JSON');
        }
        $this->validate($journal, MigrationJournalException::class);
        if (!hash_equals($this->dbFingerprint, $journal['db_fingerprint'])) {
            throw new MigrationJournalException('journal.json belongs to another database (fingerprint mismatch)');
        }
        return $journal;
    }

    /**
     * Strict schema: only states the code itself produces are accepted.
     * @param class-string<Throwable> $exception
     */
    private function validate(array $j, string $exception): void
    {
        $bad = static function (string $what) use ($exception): never {
            throw new $exception('journal.json is invalid: ' . $what);
        };
        $terminal = in_array($j['status'] ?? null, ['finished', 'failed'], true);
        $allowed = ['format', 'run_id', 'db_fingerprint', 'entry', 'status', 'created_at', 'meta', 'steps', 'archive', 'finished_at', 'archive_sha256'];
        if (array_diff(array_keys($j), $allowed) !== []) {
            $bad('unknown field');
        }
        if (($j['format'] ?? null) !== self::FORMAT) {
            $bad('format');
        }
        if (!is_string($j['run_id'] ?? null) || preg_match(self::RUN_ID, $j['run_id']) !== 1) {
            $bad('run_id');
        }
        if (!is_string($j['db_fingerprint'] ?? null) || preg_match(self::SHA256, $j['db_fingerprint']) !== 1) {
            $bad('db_fingerprint');
        }
        if (!in_array($j['entry'] ?? null, self::ENTRIES, true)) {
            $bad('entry');
        }
        if (!in_array($j['status'] ?? null, self::RUN_STATUSES, true)) {
            $bad('status');
        }
        if (!is_string($j['created_at'] ?? null) || preg_match(self::TIMESTAMP, $j['created_at']) !== 1) {
            $bad('created_at');
        }
        if ($terminal !== array_key_exists('finished_at', $j) || ($terminal && (!is_string($j['finished_at']) || preg_match(self::TIMESTAMP, $j['finished_at']) !== 1))) {
            $bad('finished_at (required exactly for finished/failed runs)');
        }
        $archive = $j['archive'] ?? null;
        if ($terminal ? !in_array($archive, ['pending', 'archived'], true) : $archive !== 'none') {
            $bad('archive state for status ' . $j['status']);
        }
        if (($archive === 'archived') !== array_key_exists('archive_sha256', $j) || ($archive === 'archived' && (!is_string($j['archive_sha256']) || preg_match(self::SHA256, $j['archive_sha256']) !== 1))) {
            $bad('archive_sha256 (required exactly when archived)');
        }
        try {
            self::checkMeta($j['meta'] ?? null, MigrationJournalException::class);
        } catch (MigrationJournalException $e) {
            $bad($e->getMessage());
        }
        if (!is_array($j['steps'] ?? null) || !array_is_list($j['steps']) || count($j['steps']) > self::MAX_STEPS) {
            $bad('steps');
        }
        $keys = [];
        foreach ($j['steps'] as $step) {
            if (!is_array($step) || array_diff(array_keys($step), ['key', 'state', 'started_at', 'info', 'finished_at', 'error']) !== []) {
                $bad('step fields');
            }
            if (!is_string($step['key'] ?? null) || preg_match(self::STEP_KEY, $step['key']) !== 1 || !in_array($step['state'] ?? null, self::STEP_STATES, true)) {
                $bad('step key/state');
            }
            if (!is_string($step['started_at'] ?? null) || preg_match(self::TIMESTAMP, $step['started_at']) !== 1) {
                $bad('step started_at');
            }
            $done = $step['state'] !== 'started';
            if ($done !== array_key_exists('finished_at', $step) || ($done && (!is_string($step['finished_at']) || preg_match(self::TIMESTAMP, $step['finished_at']) !== 1))) {
                $bad('step finished_at');
            }
            if (($step['state'] === 'unknown') !== array_key_exists('error', $step)) {
                $bad('step error (required exactly for unknown steps)');
            }
            if ($step['state'] === 'unknown') {
                $error = $step['error'];
                if (!is_array($error) || array_keys($error) !== ['class', 'sqlstate', 'driver_code', 'message']
                    || !is_string($error['class']) || strlen($error['class']) > 120
                    || !($error['sqlstate'] === null || (is_string($error['sqlstate']) && preg_match('/^[0-9A-Z]{5}$/', $error['sqlstate']) === 1))
                    || !($error['driver_code'] === null || is_int($error['driver_code']))
                    || !is_string($error['message']) || strlen($error['message']) > 300) {
                    $bad('step error');
                }
            }
            try {
                self::checkInfo($step['info'] ?? null, MigrationJournalException::class);
            } catch (MigrationJournalException $e) {
                $bad($e->getMessage());
            }
            if (isset($keys[$step['key']])) {
                $bad('duplicate step ' . $step['key']);
            }
            $keys[$step['key']] = true;
            if ($j['status'] === 'finished' && $step['state'] !== 'completed') {
                $bad('finished run with a step that is not completed');
            }
        }
    }

    /** A terminal journal must point at a complete archive with the recorded SHA-256. */
    private function verifyArchive(array $journal): void
    {
        if ($journal['archive'] !== 'archived') {
            throw new MigrationJournalException('the archive of run ' . $journal['run_id'] . ' is incomplete; new runs are blocked until it is repaired');
        }
        $path = $this->archivePath($journal['run_id']);
        $raw = is_link($path) ? false : $this->ops->read($path);
        if (!is_string($raw)) {
            throw new MigrationJournalException('the archive of run ' . $journal['run_id'] . ' is missing');
        }
        if (!hash_equals($journal['archive_sha256'], hash('sha256', $raw))) {
            throw new MigrationJournalException('the archive of run ' . $journal['run_id'] . ' does not match the journal');
        }
    }
}
