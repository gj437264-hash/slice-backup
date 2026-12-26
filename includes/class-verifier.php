<?php
/**
 * Backup verification: checks that a finished bundle is complete and uncorrupted.
 *
 * Every check reads the bundle and never extracts it. Steps are resumable and time-budgeted
 * like the rest of the job engine.
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Bundle verification and the stored verification results.
 */
final class Verifier {
    /** Option holding the newest backup runs (also the data source for a future health dashboard). */
    public const OPTION_RUNS = 'slice_backup_runs';

    /** Runs kept in the history. */
    public const MAX_RUNS = 50;

    /** Block size for the whole-file digest (a multiple of the 1 MB encryption chunk). */
    public const BLOCK = 8388608;

    /** Encryption chunks per digest block. */
    public const CHUNKS_PER_BLOCK = 8;

    /** Files larger than this are not read back (a zip entry cannot be resumed part-way). */
    public const MAX_ENTRY_BYTES = 536870912;

    /** Suffix of the file that stores a bundle's result. */
    public const SIDECAR_SUFFIX = '.verify.json';

    private const READ_SIZE   = 1048576;
    private const MAX_FAILS   = 10;
    private const LEVELS      = array('verified', 'partial', 'failed');
    private const CHECK_NAMES = array('structure', 'database', 'content', 'digest', 'encryption', 'remote');

    /* ------------------------------------------------------------------ */
    /* Zip checks: structure, SQL completeness, per-file CRC               */
    /* ------------------------------------------------------------------ */

    /**
     * Checks the archive structure and reads every file back against its stored CRC.
     * Returns true when finished. Findings are in $state['failed'] (list of {code, entry}).
     *
     * @param array<string, mixed> $state          Resumable state, initially empty.
     * @param int                  $minEntries     The archive must hold at least this many entries.
     * @param int                  $expectedTables Table count written to the SQL end marker (0 = do not compare).
     */
    public static function zipStep(string $path, int $minEntries, bool $hasDb, int $expectedTables, array &$state, float $deadline): bool {
        if (empty($state)) {
            $state = array(
                'opened'  => false,
                'i'       => 0,
                'n'       => 0,
                'checked' => 0,
                'skipped' => 0,
                'sqlSeen' => false,
                'failed'  => array(),
            );
        }
        if (!class_exists('ZipArchive')) {
            self::fail($state, 'zip_ext', '');
            return true;
        }

        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CHECKCONS) !== true) {
            self::fail($state, 'zip_open', '');
            return true;
        }

        try {
            if (empty($state['opened'])) {
                $state['opened'] = true;
                $state['n']      = (int) $zip->numFiles;
                if ($state['n'] < $minEntries) {
                    self::fail($state, 'entry_count', '');
                }
                $json     = self::manifestText($zip);
                $manifest = is_string($json) ? json_decode($json, true) : null;
                if (!is_array($manifest) || ($manifest['format'] ?? '') !== 'slice-backup-v1') {
                    self::fail($state, 'manifest', 'bundle.json');
                }
                if ($hasDb && $zip->locateName('database.sql') === false) {
                    self::fail($state, 'sql_missing', 'database.sql');
                }
            }

            $first = true;
            while ((int) $state['i'] < (int) $state['n'] && ($first || microtime(true) < $deadline)) {
                $first = false;
                $stat  = $zip->statIndex((int) $state['i']);
                $state['i']++;
                if (!is_array($stat)) {
                    self::fail($state, 'entry_stat', '');
                    continue;
                }
                $name = (string) $stat['name'];
                if (!self::safeEntryName($name)) {
                    self::fail($state, 'unsafe_name', $name);
                    continue;
                }
                if (substr($name, -1) === '/') {
                    continue;
                }
                $isSql = $name === 'database.sql';
                $size  = (float) $stat['size'];
                if (!$isSql && $size > self::MAX_ENTRY_BYTES) {
                    $state['skipped']++;
                    continue;
                }
                $tail = '';
                if (self::crcMatches($zip, $name, $size, (int) $stat['crc'], $isSql, $tail, $state)) {
                    $state['checked']++;
                }
                if ($isSql) {
                    $state['sqlSeen'] = true;
                    if (preg_match('/-- Slice Backup dump complete: tables=(\d+)\s*$/', $tail, $found) !== 1) {
                        self::fail($state, 'sql_end', $name);
                    } elseif ($expectedTables > 0 && (int) $found[1] !== $expectedTables) {
                        self::fail($state, 'sql_tables', $name);
                    }
                }
            }
        } finally {
            $zip->close();
        }

        if ((int) $state['i'] < (int) $state['n']) {
            return false;
        }
        if ($hasDb && empty($state['sqlSeen']) && !self::hasFailure($state, 'sql_missing')) {
            self::fail($state, 'sql_missing', 'database.sql');
        }
        return true;
    }

    /**
     * Streams one entry, comparing its CRC-32 and size with the archive's central directory.
     *
     * @param array<string, mixed> $state
     */
    private static function crcMatches(\ZipArchive $zip, string $name, float $size, int $crc, bool $keepTail, string &$tail, array &$state): bool {
        $stream = $zip->getStream($name);
        if (!is_resource($stream)) {
            self::fail($state, 'entry_read', $name);
            return false;
        }
        $ctx  = hash_init('crc32b');
        $read = 0.0;
        $ok   = true;
        while (!feof($stream)) {
            $buffer = fread($stream, self::READ_SIZE); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
            if (!is_string($buffer) || $buffer === '') {
                break;
            }
            $read += strlen($buffer);
            if ($read > $size) { // More data than the archive declares: stop instead of reading on.
                $ok = false;
                break;
            }
            hash_update($ctx, $buffer);
            if ($keepTail) {
                $tail = substr($tail . $buffer, -512);
            }
        }
        fclose($stream); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

        if (!$ok || $read !== $size) {
            self::fail($state, 'entry_size', $name);
            return false;
        }
        if (!hash_equals(sprintf('%08x', $crc & 0xFFFFFFFF), hash_final($ctx))) {
            self::fail($state, 'crc', $name);
            return false;
        }
        return true;
    }

    /**
     * Archive entry names that are never acceptable: empty, NUL, absolute, drive letter or ".." segments.
     */
    public static function safeEntryName(string $name): bool {
        return $name !== ''
            && strpos($name, "\0") === false
            && $name[0] !== '/'
            && preg_match('#^[A-Za-z]:#', $name) !== 1
            && preg_match('#(^|/)\.\.(/|$)#', $name) !== 1;
    }

    /* ------------------------------------------------------------------ */
    /* Whole-file digest                                                   */
    /* ------------------------------------------------------------------ */

    /**
     * Block-list digest of a file: SHA-256 of each 8 MB block, then SHA-256 of those digests.
     * (A running hash cannot be saved between steps on PHP 7.4, a list of block digests can.)
     * Returns true when finished; the result is in $state['digest'] and $state['size'].
     *
     * @param array<string, mixed> $state Resumable state, initially empty.
     * @throws \RuntimeException When the file cannot be read or changes.
     */
    public static function digestStep(string $path, array &$state, float $deadline): bool {
        if (empty($state)) {
            $state = array('offset' => 0.0, 'blocks' => '');
        }
        $size   = Storage::filesize($path);
        $handle = fopen($path, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        if (!$handle) {
            throw new \RuntimeException(esc_html__('Could not open the bundle to verify it.', 'slice-backup'));
        }
        try {
            Crypto::seek($handle, (float) $state['offset']);
            $first = true;
            while ((float) $state['offset'] < $size && ($first || microtime(true) < $deadline)) {
                $first = false;
                $ctx   = hash_init('sha256');
                $left  = self::BLOCK;
                $got   = 0;
                while ($left > 0) {
                    $buffer = fread($handle, min(self::READ_SIZE, $left)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
                    if (!is_string($buffer) || $buffer === '') {
                        break;
                    }
                    hash_update($ctx, $buffer);
                    $left -= strlen($buffer);
                    $got  += strlen($buffer);
                }
                if ($got === 0) {
                    throw new \RuntimeException(esc_html__('The bundle changed while it was being verified.', 'slice-backup'));
                }
                $state['blocks'] .= hash_final($ctx);
                $state['offset']  = (float) $state['offset'] + $got;
            }
        } finally {
            fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        }

        if ((float) $state['offset'] < $size) {
            return false;
        }
        $state['digest'] = self::combine((string) $state['blocks']);
        $state['size']   = $size;
        return true;
    }

    /**
     * Decrypts an encrypted bundle in memory and builds the same block-list digest over the
     * plain data. Returns true when finished; the result is in $state['digest'] and $state['size'].
     *
     * @param array<string, mixed> $state Resumable state, initially empty.
     * @throws \RuntimeException On a wrong passphrase, tampering or truncation.
     */
    public static function plainDigestStep(string $path, string $passphrase, array &$state, float $deadline): bool {
        if (empty($state)) {
            $state = array('c' => array(), 'blocks' => '', 'bytes' => 0.0);
        }
        $ctx  = null;
        $sink = static function (string $plain, int $index, bool $final) use (&$state, &$ctx): void {
            if ($index % self::CHUNKS_PER_BLOCK === 0 || $ctx === null) {
                $ctx = hash_init('sha256');
            }
            hash_update($ctx, $plain);
            $state['bytes'] = (float) $state['bytes'] + strlen($plain);
            if ($index % self::CHUNKS_PER_BLOCK === self::CHUNKS_PER_BLOCK - 1 || $final) {
                $state['blocks'] .= hash_final($ctx);
                $ctx              = null;
            }
        };
        $done = Crypto::plainStream($path, $passphrase, $state['c'], $deadline, $sink, self::CHUNKS_PER_BLOCK);
        if (!$done) {
            return false;
        }
        $state['digest'] = self::combine((string) $state['blocks']);
        $state['size']   = (float) $state['bytes'];
        return true;
    }

    private static function combine(string $blocks): string {
        $raw = $blocks === '' ? '' : (string) hex2bin($blocks);
        return hash('sha256', $raw);
    }

    /* ------------------------------------------------------------------ */
    /* Verifying a bundle that is already stored (WP-CLI)                  */
    /* ------------------------------------------------------------------ */

    /**
     * Verifies a stored bundle from start to finish in one call and updates its stored result.
     * Meant for WP-CLI, where there is no request time limit. An encrypted bundle is decrypted
     * to a temporary file (deleted afterwards), so it needs free disk space for one plain copy.
     *
     * @return array{level: string, checks: array<string, string>, messages: string[], skipped: int}
     * @throws \InvalidArgumentException When the name is invalid or an encrypted bundle has no passphrase.
     * @throws \RuntimeException When the bundle does not exist.
     */
    public static function verifyStored(string $bundle, string $passphrase = ''): array {
        $path      = Storage::path($bundle);
        $encrypted = Crypto::isEncryptedFile($path);
        if ($encrypted && $passphrase === '') {
            throw new \InvalidArgumentException(esc_html__('This backup is encrypted. Provide its passphrase.', 'slice-backup'));
        }

        $failed  = array();
        $skipped = 0;
        $digest  = '';
        $temp    = '';
        $hasDb   = false;
        try {
            $zipPath = $path;
            if ($encrypted) {
                $temp  = Storage::tempFile('verify', 'tmp'); // Not .zip: a copy left by a stopped request is not a backup.
                $plain = array();
                do {
                    $done = Crypto::decryptStep($path, $temp, $passphrase, $plain, microtime(true) + 10);
                } while (!$done);
                $zipPath = $temp;
            }
            $manifest = Storage::readManifest($zipPath);
            $hasDb    = is_array($manifest) && !empty($manifest['components']['database']);

            $zipState = array();
            do {
                $done = self::zipStep($zipPath, 1 + ($hasDb ? 1 : 0), $hasDb, 0, $zipState, microtime(true) + 10);
            } while (!$done);
            $failed  = (array) $zipState['failed'];
            $skipped = (int) $zipState['skipped'];

            $digestState = array();
            do {
                $done = self::digestStep($path, $digestState, microtime(true) + 10);
            } while (!$done);
            $digest = (string) $digestState['digest'];
        } catch (\RuntimeException $e) {
            $failed[] = array('code' => $encrypted ? 'encryption' : 'io_error', 'entry' => '');
        } finally {
            if ($temp !== '') {
                wp_delete_file($temp);
            }
        }

        $earlier = self::readSidecar($bundle);
        $missing = $earlier !== null ? $earlier['missing'] : array();
        $result  = self::evaluate($failed, array('hasDb' => $hasDb, 'encrypted' => $encrypted, 'skipped' => $skipped, 'remote' => 'na', 'dbShort' => in_array('rows_missing', $missing, true), 'missed' => in_array('files_missing', $missing, true)));
        // A passphrase that does not open the file says nothing about the backup itself, so it must not replace
        // an earlier good result (a damaged encrypted file looks the same, but a typing mistake is far more likely).
        $unopened = false;
        foreach ($failed as $item) {
            if (($item['code'] ?? '') === 'encryption') {
                $unopened = true;
            }
        }
        try {
            if ($unopened) {
                throw new \RuntimeException('Not stored.');
            }
            self::writeSidecar(
                $bundle,
                array(
                    'v'              => 1,
                    'bundle'         => $bundle,
                    'size'           => Storage::filesize($path),
                    'digest'         => $digest !== '' ? $digest : str_repeat('0', 64),
                    'missing'        => $missing,
                    'block'          => self::BLOCK,
                    'level'          => $result['level'],
                    'checks'         => $result['checks'],
                    'verified_at'    => gmdate('c'),
                    'plugin_version' => SLICE_BACKUP_VERSION,
                )
            );
        } catch (\Throwable $e) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
            // The result is still returned; only the stored copy is missing.
        }

        $messages = array();
        foreach ($failed as $item) {
            $messages[] = self::describe((string) ($item['code'] ?? ''));
        }
        foreach ($missing as $code) {
            $messages[] = self::describe($code);
        }
        return array(
            'level'    => $result['level'],
            'checks'   => $result['checks'],
            'messages' => array_values(array_unique($messages)),
            'skipped'  => $skipped,
        );
    }

    /* ------------------------------------------------------------------ */
    /* Findings and levels                                                 */
    /* ------------------------------------------------------------------ */

    /**
     * @param array<string, mixed> $state
     */
    private static function fail(array &$state, string $code, string $entry): void {
        $state['failed'][] = array('code' => $code, 'entry' => substr($entry, 0, 160));
        if (count($state['failed']) > self::MAX_FAILS) {
            $state['failed'] = array_slice($state['failed'], 0, self::MAX_FAILS);
        }
    }

    /**
     * @param array<string, mixed> $state
     */
    private static function hasFailure(array $state, string $code): bool {
        foreach ((array) $state['failed'] as $item) {
            if (($item['code'] ?? '') === $code) {
                return true;
            }
        }
        return false;
    }

    /**
     * Which check a finding belongs to.
     */
    public static function checkOf(string $code): string {
        if (in_array($code, array('sql_missing', 'sql_end', 'sql_tables'), true)) {
            return 'database';
        }
        if (in_array($code, array('crc', 'entry_size', 'entry_read'), true)) {
            return 'content';
        }
        if (in_array($code, array('digest_mismatch', 'size_mismatch', 'io_error', 'changed'), true)) {
            return 'digest';
        }
        if ($code === 'encryption') {
            return 'encryption';
        }
        if (in_array($code, array('remote_missing', 'remote_size'), true)) {
            return 'remote';
        }
        return 'structure';
    }

    /**
     * Turns the findings into per-check results and one overall level.
     *
     * @param array<int, array{code: string, entry: string}> $failed
     * @param array<string, mixed>                           $context hasDb, encrypted, skipped, remote ('pass', 'fail', 'skip' or 'na').
     * @return array{level: string, checks: array<string, string>}
     */
    /** The most bytes of bundle.json that are read: a real one is a few kilobytes. */
    public const MAX_MANIFEST_BYTES = 262144;

    /**
     * The text of bundle.json inside an archive, or null when it is missing or larger than
     * MAX_MANIFEST_BYTES. A crafted file must not be able to make every later request decode
     * megabytes of JSON.
     */
    public static function manifestText(\ZipArchive $zip): ?string {
        $stat = $zip->statName('bundle.json');
        if (!is_array($stat) || (int) $stat['size'] > self::MAX_MANIFEST_BYTES) {
            return null;
        }
        $text = $zip->getFromName('bundle.json', self::MAX_MANIFEST_BYTES);
        return is_string($text) ? $text : null;
    }

    public static function evaluate(array $failed, array $context): array {
        $checks = array(
            'structure'  => 'pass',
            'database'   => empty($context['hasDb']) ? 'na' : (!empty($context['dbShort']) ? 'skip' : 'pass'),
            'content'    => !empty($context['skipped']) || !empty($context['missed']) ? 'skip' : 'pass',
            'digest'     => 'pass',
            'encryption' => !empty($context['encrypted']) ? 'pass' : 'na',
            'remote'     => (string) ($context['remote'] ?? 'na'),
        );
        foreach ($failed as $item) {
            $check = self::checkOf((string) ($item['code'] ?? ''));
            if ($checks[$check] !== 'na') {
                $checks[$check] = 'fail';
            }
        }
        if (in_array('fail', $checks, true)) {
            return array('level' => 'failed', 'checks' => $checks);
        }
        if ($checks['content'] === 'skip' || $checks['database'] === 'skip' || $checks['remote'] === 'skip') {
            return array('level' => 'partial', 'checks' => $checks);
        }
        return array('level' => 'verified', 'checks' => $checks);
    }

    /**
     * Readable text for a finding code.
     */
    public static function describe(string $code): string {
        $texts = array(
            'zip_ext'         => __('The PHP zip extension is not available, so the archive could not be checked.', 'slice-backup'),
            'zip_open'        => __('The archive is damaged or incomplete.', 'slice-backup'),
            'entry_count'     => __('The archive holds fewer files than were added to it.', 'slice-backup'),
            'manifest'        => __('The backup details file (bundle.json) is missing or invalid.', 'slice-backup'),
            'entry_stat'      => __('A file entry in the archive could not be read.', 'slice-backup'),
            'unsafe_name'     => __('The archive contains a file with an unsafe name.', 'slice-backup'),
            'sql_missing'     => __('The database file is missing from the archive.', 'slice-backup'),
            'sql_end'         => __('The database file is incomplete: its end marker is missing.', 'slice-backup'),
            'sql_tables'      => __('The database file lists a different number of tables than were exported.', 'slice-backup'),
            'rows_missing'    => __('Not every row of every database table could be read when the backup was made.', 'slice-backup'),
            'files_missing'   => __('Some files or folders could not be read when the backup was made, so they are not in it.', 'slice-backup'),
            'crc'             => __('A file in the archive does not match its checksum.', 'slice-backup'),
            'entry_size'      => __('A file in the archive has the wrong size.', 'slice-backup'),
            'entry_read'      => __('A file in the archive could not be read back.', 'slice-backup'),
            'digest_mismatch' => __('The stored file differs from what was written.', 'slice-backup'),
            'size_mismatch'   => __('The stored file has a different size than what was written.', 'slice-backup'),
            'io_error'        => __('The bundle could not be read back to verify it.', 'slice-backup'),
            'changed'         => __('The bundle changed while it was being verified.', 'slice-backup'),
            'encryption'      => __('The encrypted bundle could not be opened with the passphrase, or it is damaged.', 'slice-backup'),
            'remote_missing'  => __('The copy in cloud storage was not found after the upload.', 'slice-backup'),
            'remote_size'     => __('The copy in cloud storage has a different size than the local file.', 'slice-backup'),
        );
        return $texts[$code] ?? __('A verification check failed.', 'slice-backup');
    }

    /* ------------------------------------------------------------------ */
    /* Stored results                                                      */
    /* ------------------------------------------------------------------ */

    /**
     * Where the result for a bundle is kept: next to it, so a restore (which replaces the
     * database) does not lose it.
     *
     * @throws \InvalidArgumentException When $bundle is not a valid bundle name.
     */
    public static function sidecarPath(string $bundle): string {
        if (!Storage::isBundleName($bundle)) {
            throw new \InvalidArgumentException('Invalid bundle name.');
        }
        return Storage::dir() . '/' . $bundle . self::SIDECAR_SUFFIX;
    }

    /**
     * @param array<string, mixed> $record
     */
    public static function writeSidecar(string $bundle, array $record): void {
        $json = wp_json_encode($record);
        if (!is_string($json)) {
            return;
        }
        Storage::filesystem()->put_contents(self::sidecarPath($bundle), $json, defined('FS_CHMOD_FILE') ? FS_CHMOD_FILE : 0644);
    }

    public static function deleteSidecar(string $bundle): void {
        if (Storage::isBundleName($bundle)) {
            wp_delete_file(self::sidecarPath($bundle));
        }
    }

    /**
     * Reads and validates a stored result. Anything unexpected is treated as "not verified".
     *
     * @return array{level: string, verified_at: string, size: float, digest: string, checks: array<string, string>}|null
     */
    public static function readSidecar(string $bundle): ?array {
        if (!Storage::isBundleName($bundle)) {
            return null;
        }
        $path = self::sidecarPath($bundle);
        if (!is_file($path) || Storage::filesize($path) > 8192) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Small local file this plugin wrote.
        if (!is_array($data) || (int) ($data['v'] ?? 0) !== 1 || ($data['bundle'] ?? '') !== $bundle) {
            return null;
        }
        $digest = (string) ($data['digest'] ?? '');
        $level  = (string) ($data['level'] ?? '');
        if (preg_match('/^[a-f0-9]{64}$/', $digest) !== 1 || !in_array($level, self::LEVELS, true)) {
            return null;
        }
        $checks = array();
        foreach (self::CHECK_NAMES as $name) {
            $value          = (string) (((array) ($data['checks'] ?? array()))[$name] ?? 'na');
            $checks[$name] = in_array($value, array('pass', 'fail', 'skip', 'na'), true) ? $value : 'na';
        }
        return array(
            'level'       => $level,
            'verified_at' => sanitize_text_field(substr((string) ($data['verified_at'] ?? ''), 0, 40)),
            'size'        => (float) ($data['size'] ?? 0),
            'digest'      => $digest,
            'checks'      => $checks,
            // What the backup lacked when it was made: checking the file again cannot find that out.
            'missing'     => array_values(array_intersect(array('rows_missing', 'files_missing'), array_filter((array) ($data['missing'] ?? array()), 'is_string'))),
        );
    }

    /**
     * The small shape the saved-backups list shows.
     *
     * @return array{level: string, at: string}
     */
    public static function summary(string $bundle): array {
        $record = self::readSidecar($bundle);
        if ($record === null) {
            return array('level' => 'none', 'at' => '');
        }
        $time = strtotime($record['verified_at']);
        return array(
            'level' => $record['level'],
            'at'    => $time ? wp_date((string) get_option('date_format') . ' ' . (string) get_option('time_format'), $time) : '',
        );
    }

    /**
     * The newest local bundle whose stored result is Verified or Verified (partial). Retention
     * never deletes it, so a failed or unchecked newer backup cannot push out the last good one.
     */
    public static function newestVerified(): string {
        $best     = '';
        $bestTime = 0;
        foreach ((array) scandir(Storage::dir()) as $file) {
            if (!is_string($file) || !Storage::isBundleName($file) || !is_file(Storage::dir() . '/' . $file) || PreUpdate::isRecoveryPoint($file)) { // A recovery point is not a full backup.
                continue;
            }
            $record = self::readSidecar($file);
            if ($record === null || $record['level'] === 'failed') {
                continue;
            }
            $time = (int) strtotime($record['verified_at']);
            if ($time >= $bestTime) {
                $bestTime = $time;
                $best     = $file;
            }
        }
        return $best;
    }

    /**
     * The backups in the history by file name, newest first.
     *
     * @return array<string, array{level: string, remote: bool, time: int}>
     */
    public static function history(): array {
        $runs = get_site_option(self::OPTION_RUNS, array());
        $list = array();
        foreach (is_array($runs) ? $runs : array() as $run) {
            $name = is_array($run) ? (string) ($run['bundle'] ?? '') : '';
            if ($name !== '' && !empty($run['ok']) && !isset($list[$name])) {
                $list[$name] = array('level' => (string) ($run['level'] ?? 'none'), 'remote' => !empty($run['remote']), 'time' => (int) ($run['time'] ?? 0), 'db' => isset($run['db']) ? !empty($run['db']) : null);
            }
        }
        return $list;
    }

    /**
     * Notes in the history that a backup was uploaded to cloud storage later.
     */
    public static function markUploaded(string $bundle): void {
        $runs = get_site_option(self::OPTION_RUNS, array());
        if (!is_array($runs)) {
            return;
        }
        foreach ($runs as $i => $run) {
            if (is_array($run) && ($run['bundle'] ?? '') === $bundle && empty($run['remote'])) {
                $runs[$i]['remote'] = true;
                self::saveRuns($runs);
                return;
            }
        }
    }

    /**
     * Adds a backup run to the history (newest first, capped).
     *
     * @param array<string, mixed> $run
     */
    public static function recordRun(array $run): void {
        $clean = array(
            'time'   => time(),
            'origin' => sanitize_key((string) ($run['origin'] ?? 'manual')),
            'bundle' => sanitize_file_name((string) ($run['bundle'] ?? '')),
            'level'  => in_array((string) ($run['level'] ?? ''), array_merge(self::LEVELS, array('none')), true) ? (string) $run['level'] : 'none',
            'remote' => !empty($run['remote']),
            'db'     => !array_key_exists('db', $run) || !empty($run['db']),
            'ok'     => !array_key_exists('ok', $run) || !empty($run['ok']),
            'error'  => substr(sanitize_text_field((string) ($run['error'] ?? '')), 0, 160),
        );
        $runs = get_site_option(self::OPTION_RUNS, array());
        $runs = is_array($runs) ? $runs : array();
        array_unshift($runs, $clean);
        self::saveRuns(array_slice($runs, 0, self::MAX_RUNS));
    }

    /**
     * @param array<int, mixed> $runs
     */
    private static function saveRuns(array $runs): void {
        if (is_multisite()) {
            update_site_option(self::OPTION_RUNS, $runs);
        } else {
            update_option(self::OPTION_RUNS, $runs, false);
        }
    }
}
