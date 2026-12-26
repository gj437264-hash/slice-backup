<?php
/**
 * A resumable background job (export, restore, cloud upload or cloud download).
 *
 * Job state lives in a JSON file inside the protected storage folder, not in the
 * database, so it survives a restore that replaces the database.
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Job state and locking.
 */
final class Job {
    /** A running job not touched for this long is considered stalled (it can be resumed or cancelled). */
    public const STALL_SECONDS = 600;

    /** How a string that is not UTF-8 is marked in the state file (see encode()). */
    private const HEX       = 'slicebk:hex';
    private const HEX_PAIRS = 'slicebk:hex-pairs';

    /** @var string */
    public $id = '';
    /** @var string export|restore|upload|download */
    public $type = '';
    /** @var string running|done|failed|cancelled */
    public $status = 'running';
    /** @var string[] */
    public $steps = array();
    /** @var int */
    public $stepIndex = 0;
    /** @var array<string, mixed> Options the job was started with. */
    public $options = array();
    /** @var array<string, mixed> Per-step resumable state. */
    public $state = array();
    /** @var array<string, mixed> Data shared between steps (paths, names, report). */
    public $data = array();
    /** @var array{label: string, percent: float, detail: string} */
    public $progress = array('label' => '', 'percent' => 0.0, 'detail' => '');
    /** @var string */
    public $error = '';
    /** @var string Random secret that authorizes ticks (also after the user table is replaced). */
    public $token = '';
    /** @var string Random value the token is made from, when the token itself is not stored (see newToken()). */
    public $seed = '';
    /** @var string manual|schedule|cli|rest */
    public $origin = 'manual';
    /** @var int */
    public $created = 0;
    /** @var int */
    public $updated = 0;
    /** @var string[] Non-fatal problems collected along the way. */
    public $warnings = array();
    /**
     * Crash recovery: per-step slow-down level, and the crashes seen at the current position.
     *
     * @var array{levels?: array<string, int>, cursor?: string, crashes?: int, total?: int, lastError?: string, note?: string}
     */
    public $recovery = array();

    public static function root(): string {
        $dir = Storage::dir() . '/jobs';
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }
        return $dir;
    }

    /**
     * The file that names the running job, or '' when there is none. Its own name ends in random
     * characters: on a web server that ignores .htaccess, someone who knows the backup folder must
     * not be able to look up the running job, and through its state the name of the backup.
     */
    private static function activePointer(): string {
        foreach ((array) scandir(self::root()) as $entry) {
            if (is_string($entry) && preg_match('/^active(?:-[a-z0-9]{16})?$/', $entry) === 1) { // "active": started by an earlier version.
                return self::root() . '/' . $entry;
            }
        }
        return '';
    }

    /**
     * Creates and registers a new job. Only one job may be active at a time.
     *
     * @param string[]             $steps
     * @param array<string, mixed> $options
     * @throws \RuntimeException When another job is running.
     */
    public static function create(string $type, array $steps, array $options, string $origin): self {
        $active = self::active();
        if ($active !== null) {
            if (!$active->isStalled()) {
                throw new \RuntimeException(esc_html__('Another backup or restore is already running. Wait for it to finish or cancel it, then try again.', 'slice-backup'));
            }
            // Through the engine, so a stalled restore is ended safely (staging removed or the live site checked, heartbeat cleared).
            if (!MigratorEngine::endStalled($active, __('Stopped because it stalled and a new job was started.', 'slice-backup'))) {
                throw new \RuntimeException(esc_html__('Another backup or restore is still finishing. Try again in a minute.', 'slice-backup'));
            }
        }

        $job          = new self();
        $job->id      = gmdate('Ymd-His') . '-' . strtolower(wp_generate_password(8, false));
        $job->type    = $type;
        $job->steps   = array_values($steps);
        $job->options = $options;
        $job->origin  = $origin;
        $job->newToken();
        $job->created = time();
        // Saved now: a restore replaces siteurl, and background ticks must keep reaching this server.
        $job->options['_ajaxUrl'] = admin_url('admin-ajax.php');
        $job->options['_siteUrl'] = home_url();

        wp_mkdir_p($job->workDir());

        try {
            self::exclusive(static function () use ($job): void {
                $job->save();
                // Under the lock: fails if another request registered a job at the same moment.
                $handle = self::activePointer() === '' ? @fopen(self::root() . '/active-' . strtolower(wp_generate_password(16, false)), 'x') : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
                if (!$handle) {
                    throw new \RuntimeException(esc_html__('Another backup or restore is already running.', 'slice-backup'));
                }
                fwrite($handle, $job->id); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
                fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            });
        } catch (\RuntimeException $e) {
            Storage::removeDirectory($job->workDir());
            throw $e;
        }
        return $job;
    }

    /**
     * Sets the job's token. Where wp-config.php holds real security keys, the token is made from
     * them and a random value, and only that value is stored: someone who can read the state file
     * (a web server that ignores .htaccess) does not get control of the job. Without such keys the
     * salt lives in the database, which a restore replaces, so the token has to be stored.
     */
    private function newToken(): void {
        $key  = defined('AUTH_KEY') ? (string) AUTH_KEY : '';
        $salt = defined('AUTH_SALT') ? (string) AUTH_SALT : '';
        // WordPress ignores keys that are placeholders or repeated, and uses ones from the database.
        if (strlen($key) < 32 || strlen($salt) < 32 || wp_salt('auth') !== $key . $salt) {
            $this->token = wp_generate_password(40, false);
            return;
        }
        $this->seed  = wp_generate_password(40, false);
        $this->token = self::deriveToken($this->id, $this->seed);
    }

    private static function deriveToken(string $id, string $seed): string {
        return substr(hash_hmac('sha256', 'slicebk-job|' . $id . '|' . $seed, wp_salt('auth')), 0, 40);
    }

    /**
     * Runs $work while holding the lock shared by starting a job and by undoing or deleting a
     * restore's safety copy, so those never run at the same time. The lock is a file in the backup
     * folder (not a database row: an undo swaps the database) and is released by the system if the
     * request dies.
     *
     * @return mixed What $work returns.
     * @throws \RuntimeException When another request holds the lock for more than a few seconds.
     */
    public static function exclusive(callable $work) {
        $handle = fopen(self::root() . '/exclusive.lock', 'c'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        if (!$handle) {
            throw new \RuntimeException(esc_html__('Could not write to the backup folder.', 'slice-backup'));
        }
        try {
            $until = microtime(true) + 5;
            while (!flock($handle, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $until) {
                    throw new \RuntimeException(esc_html__('A safety copy is being put back or deleted. Wait for it to finish, then try again.', 'slice-backup'));
                }
                usleep(100000);
            }
            return $work();
        } finally {
            fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing releases the lock.
        }
    }

    /**
     * Whether a job is registered, without creating or changing anything (for every page view).
     */
    public static function isRegistered(): bool {
        $dir = Storage::existingDir();
        foreach ($dir !== '' && is_dir($dir . '/jobs') ? (array) scandir($dir . '/jobs') : array() as $entry) {
            if (is_string($entry) && preg_match('/^active(?:-[a-z0-9]{16})?$/', $entry) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * The currently registered job, or null.
     */
    public static function active(): ?self {
        $pointer = self::activePointer();
        if ($pointer === '' || !is_file($pointer)) {
            return null;
        }
        $id  = trim((string) file_get_contents($pointer)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        if ($id === '' && time() - (int) filemtime($pointer) < 10) {
            return null; // Another request is writing its job's id at this moment.
        }
        $job = $id !== '' ? self::load($id) : null;
        if ($job === null && $id !== '') {
            $busy = self::unreadable($id);
            if ($busy !== null) {
                return $busy;
            }
        }
        if ($job === null || $job->status !== 'running') {
            wp_delete_file($pointer);
            return null;
        }
        return $job;
    }

    /**
     * A job whose state this user may not read (WP-CLI running as another user) is still running as
     * far as this request knows. A stand-in keeps a second job from starting; after a day without a
     * write it is taken for dead.
     */
    private static function unreadable(string $id): ?self {
        $file = preg_match('/^[0-9]{8}-[0-9]{6}-[a-z0-9]{8}$/', $id) === 1 ? self::root() . '/' . $id . '/state.json' : '';
        if ($file === '' || !is_file($file) || is_readable($file) || time() - (int) filemtime($file) > DAY_IN_SECONDS) {
            return null;
        }
        $job          = new self();
        $job->id      = $id;
        $job->updated = (int) filemtime($file);
        return $job;
    }

    public static function load(string $id): ?self {
        if (!preg_match('/^[0-9]{8}-[0-9]{6}-[a-z0-9]{8}$/', $id)) {
            return null;
        }
        $file = self::root() . '/' . $id . '/state.json';
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }
        $json = (string) file_get_contents($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        $raw  = json_decode($json, true);
        if (!is_array($raw)) {
            return null;
        }
        if (strpos($json, '"slicebk:hex') !== false) {
            $raw = self::unwrapBytes($raw);
        }
        // The file must describe the job whose folder it is in: the work folder is built from this
        // id, so a state file that names another id (or a path) is refused.
        if (!isset($raw['id']) || $raw['id'] !== $id) {
            return null;
        }
        $job = new self();
        foreach (get_object_vars($job) as $key => $default) {
            if (array_key_exists($key, $raw)) {
                $job->$key = $raw[$key];
            }
        }
        if (is_string($job->seed) && $job->seed !== '') {
            $job->token = self::deriveToken($job->id, $job->seed);
        }
        // The shape the engine relies on; anything else is not a job this plugin wrote.
        if (!is_string($job->token) || !is_string($job->type) || !is_string($job->status) || !is_int($job->stepIndex)
            || !is_array($job->steps) || !is_array($job->options) || !is_array($job->state) || !is_array($job->data)
        ) {
            return null;
        }
        return $job;
    }

    /**
     * JSON that keeps every byte. A binary row key (where a backup or an address change stopped in a
     * table) is not valid UTF-8, and wp_json_encode() would silently change it: such strings are
     * written as hex, and load() turns them back.
     *
     * @param mixed $data
     * @return string|false
     */
    public static function encode($data) {
        $json = json_encode($data); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- wp_json_encode() rewrites bytes that are not UTF-8, which must not happen here.
        if ($json === false && json_last_error() === JSON_ERROR_UTF8) {
            $json = json_encode(self::wrapBytes($data)); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
        }
        return $json;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function wrapBytes($value) {
        if (is_string($value)) {
            return preg_match('//u', $value) === 1 ? $value : array(self::HEX => bin2hex($value));
        }
        if (!is_array($value)) {
            return $value;
        }
        $out   = array();
        $pairs = false;
        foreach ($value as $key => $item) {
            $pairs     = $pairs || (is_string($key) && preg_match('//u', $key) !== 1);
            $out[$key] = self::wrapBytes($item);
        }
        if (!$pairs) {
            return $out;
        }
        $list = array(); // A key that is not UTF-8 (a file or folder name) cannot be a JSON key.
        foreach ($out as $key => $item) {
            $list[] = array(self::wrapBytes(is_int($key) ? $key : (string) $key), $item);
        }
        return array(self::HEX_PAIRS => $list);
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function unwrapBytes($value) {
        if (!is_array($value)) {
            return $value;
        }
        if (count($value) === 1 && isset($value[self::HEX]) && is_string($value[self::HEX]) && preg_match('/^(?:[a-f0-9]{2})+$/D', $value[self::HEX]) === 1) {
            return (string) hex2bin($value[self::HEX]);
        }
        $out = array();
        if (count($value) === 1 && isset($value[self::HEX_PAIRS]) && is_array($value[self::HEX_PAIRS])) {
            foreach ($value[self::HEX_PAIRS] as $pair) {
                if (is_array($pair) && array_key_exists(0, $pair) && array_key_exists(1, $pair)) {
                    $key = self::unwrapBytes($pair[0]);
                    if (is_string($key) || is_int($key)) {
                        $out[$key] = self::unwrapBytes($pair[1]);
                    }
                }
            }
            return $out;
        }
        foreach ($value as $key => $item) {
            $out[$key] = self::unwrapBytes($item);
        }
        return $out;
    }

    /**
     * Writes the state atomically (temp file + rename). A failed write (full disk)
     * keeps the previous state file instead of replacing it with a broken one.
     */
    public function save(): bool {
        $this->updated = time();
        $file          = $this->workDir() . '/state.json';
        $tmp           = $file . '.tmp';
        $vars          = get_object_vars($this);
        if ($this->seed !== '') {
            unset($vars['token']); // Never written: see newToken().
        }
        $json          = self::encode($vars);
        if (!is_string($json) || $json === '') {
            return false; // The state cannot be encoded (a damaged value): keep the last good file, do not replace it with an empty one.
        }
        $written = file_put_contents($tmp, $json); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
        if ($written === strlen($json)) {
            // The state holds the job's token and sealed secrets: readable by this server's user only.
            Storage::filesystem()->chmod($tmp, 0600);
            return (bool) @rename($tmp, $file); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
        }
        wp_delete_file($tmp);
        return false;
    }

    /**
     * Marks a tick as running. If the PHP process dies without clearing it (fatal error,
     * out of memory, killed by the host), the next tick finds the marker and knows.
     */
    public function markInflight(string $cursor): void {
        file_put_contents($this->workDir() . '/inflight', $cursor); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
    }

    public function clearInflight(): void {
        $file = $this->workDir() . '/inflight';
        if (is_file($file)) {
            wp_delete_file($file);
        }
    }

    /**
     * The tick that died without clearing its marker: its cursor, and the PHP error the
     * shutdown handler added (empty when the process was killed outright). Null if none.
     *
     * @return array{cursor: string, error: string}|null
     */
    public function abandonedInflight(): ?array {
        $file = $this->workDir() . '/inflight';
        if (!is_file($file)) {
            return null;
        }
        $parts = explode("\n", (string) file_get_contents($file), 2); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        return array('cursor' => trim($parts[0]), 'error' => trim($parts[1] ?? ''));
    }

    /**
     * Asks the request that is working on the job to cancel it (it holds the tick lock,
     * so it stops at a safe point and cleans up itself).
     */
    public function requestCancel(): void {
        file_put_contents($this->workDir() . '/cancel.request', (string) time()); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
    }

    public function cancelRequested(): bool {
        return is_file($this->workDir() . '/cancel.request');
    }

    public function workDir(): string {
        return self::root() . '/' . $this->id;
    }

    public function step(): string {
        return $this->steps[$this->stepIndex] ?? '';
    }

    public function isStalled(): bool {
        return $this->status === 'running' && (time() - $this->updated) > self::STALL_SECONDS;
    }

    /**
     * Proof that a background tick comes from this server, without sending the token itself:
     * a signature of the job and the time. A tick request goes to the URL saved when the job
     * started, so it must not carry anything that gives control of the job to whoever receives it.
     */
    public function tickSignature(int $time): string {
        return hash_hmac('sha256', 'tick|' . $this->id . '|' . $time, $this->token);
    }

    /**
     * Whether a tick signature is genuine and recent (5 minutes either way).
     */
    public function checkTickSignature(string $signature, int $time): bool {
        return $signature !== '' && $this->token !== '' && abs(time() - $time) <= 300 && hash_equals($this->tickSignature($time), $signature);
    }

    public function checkToken(string $token): bool {
        return $token !== '' && hash_equals($this->token, $token);
    }

    public function finish(): void {
        $this->status   = 'done';
        $this->progress = array('label' => __('Finished', 'slice-backup'), 'percent' => 100.0, 'detail' => '');
        $this->save();
        $this->release();
    }

    public function fail(string $message): void {
        $this->status = 'failed';
        $this->error  = $message;
        $this->save();
        $this->release();
    }

    public function cancel(): void {
        $this->status = 'cancelled';
        $this->error  = __('Cancelled.', 'slice-backup');
        $this->save();
        $this->release();
    }

    private function release(): void {
        $pointer = self::activePointer();
        if ($pointer !== '' && is_file($pointer) && trim((string) file_get_contents($pointer)) === $this->id) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
            wp_delete_file($pointer);
        }
    }

    /**
     * Prevents two requests from working on the same job at once.
     *
     * @return resource|null Lock handle, or null when another request holds it.
     */
    public function lockTick() {
        $handle = fopen($this->workDir() . '/tick.lock', 'c'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        if (!$handle) {
            return null;
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            return null;
        }
        return $handle;
    }

    /**
     * @param resource $handle
     */
    public function unlockTick($handle): void {
        flock($handle, LOCK_UN);
        fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    }

    /**
     * Public view of the job for the UI (never includes the token).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array {
        return array(
            'id'       => $this->id,
            'type'     => $this->type,
            'status'   => $this->status,
            'step'     => $this->step(),
            'progress' => $this->progress,
            'error'    => $this->error,
            'warnings' => $this->warnings,
            'result'   => $this->status === 'done' ? ($this->data['result'] ?? null) : null,
            'stalled'  => $this->isStalled(),
            'recovery' => (string) ($this->recovery['note'] ?? ''),
            'logFile'    => (string) ($this->data['logFile'] ?? ''),
            // Built fresh for whoever is viewing this response (the admin's own browser, not
            // whichever request happened to finish the job): a background loopback or cron
            // request runs with no logged-in user, so a link built at finish time could be
            // tied to the wrong (anonymous) account and fail nonce checks for everyone else.
            'logUrl'     => RestoreLog::downloadUrl((string) ($this->data['logFile'] ?? '')),
            'bundleUrl'  => Storage::downloadUrl((string) ($this->data['result']['bundleFile'] ?? '')),
            'actions'  => $this->status === 'running' ? array() : array_values((array) ($this->data['actions'] ?? array())),
            'origin'   => $this->origin,
            'created'  => $this->created,
            'updated'  => $this->updated,
        );
    }

    /**
     * Deletes the work folders of finished jobs older than a day.
     */
    public static function cleanupOld(): void {
        $root   = self::root();
        $active = self::active();
        foreach ((array) scandir($root) as $entry) {
            if (!is_string($entry) || !preg_match('/^[0-9]{8}-[0-9]{6}-[a-z0-9]{8}$/', $entry)) {
                continue;
            }
            if ($active !== null && $active->id === $entry) {
                continue;
            }
            $state = $root . '/' . $entry . '/state.json';
            $age   = is_file($state) ? time() - (int) filemtime($state) : PHP_INT_MAX;
            if ($age > DAY_IN_SECONDS) {
                Storage::removeDirectory($root . '/' . $entry);
            }
        }
    }
}
