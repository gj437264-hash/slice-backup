<?php
/**
 * Recovery points taken automatically just before WordPress installs an update.
 *
 * A recovery point is a small, normal Slice Backup bundle: the database plus the one plugin or
 * theme folder that is about to be replaced (core updates: database only). It is made inside
 * the update request, so it is kept small and time-boxed. It never blocks or fails an update:
 * if it cannot be made, the reason is recorded and the update goes ahead.
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Pre-update recovery points.
 */
final class PreUpdate {
    /** Option holding the outcome of the most recent attempt. */
    public const OPTION_LAST = 'slice_backup_preupdate_last';

    /** Marker in the file name of a recovery point. */
    public const NAME_MARK = '-preupdate-';

    /** Larger databases are not dumped during an update request (the file-only point is still made). */
    public const MAX_DB_BYTES = 157286400;

    /** A plugin or theme folder larger than this is not copied. */
    public const MAX_FOLDER_BYTES = 104857600;

    /** A plugin or theme folder with more files than this is not copied. */
    public const MAX_FOLDER_FILES = 20000;

    /** Seconds all recovery points of one browser request may take together. */
    private const BUDGET_INTERACTIVE = 25;

    /** Seconds one recovery point may take in cron or WP-CLI. */
    private const BUDGET_BACKGROUND = 120;

    /** Seconds all recovery points of one cron or WP-CLI run may take together. */
    private const TOTAL_BACKGROUND = 600;

    /** With less time left than this, a recovery point is not started. */
    private const MIN_SECONDS = 2;

    /** @var float Seconds spent on recovery points in this request. */
    private static $spent = 0.0;

    /** @var bool Whether saving the database took too long, so it is not tried again in this request. */
    private static $dbTooSlow = false;

    /** @var array<string, bool> Packages already handled in this request. */
    private static $handled = array();

    /** @var bool Whether this request already saved the database. */
    private static $dbSaved = false;

    /** @var string[] Recovery points made in this request. */
    private static $made = array();

    public static function init(): void {
        add_filter('upgrader_pre_install', array(__CLASS__, 'beforeInstall'), 10, 2);
        // WordPress does not run "upgrader_pre_install" for its own updates.
        add_filter('upgrader_pre_download', array(__CLASS__, 'beforeCoreDownload'), 10, 3);
    }

    public static function enabled(): bool {
        $settings = Plugin::settings();
        return !empty($settings['pre_update']['enabled']);
    }

    /**
     * Whether a bundle file name belongs to a recovery point.
     */
    public static function isRecoveryPoint(string $name): bool {
        return strpos($name, self::NAME_MARK) !== false;
    }

    /**
     * Filter on "upgrader_pre_install". Always returns the response unchanged.
     *
     * @param mixed                $response  True, or a WP_Error from an earlier filter.
     * @param array<string, mixed> $hookExtra What is being updated.
     * @return mixed
     */
    public static function beforeInstall($response, $hookExtra = array()) {
        if (is_wp_error($response) || !self::enabled()) {
            return $response;
        }
        try {
            self::createFor(is_array($hookExtra) ? $hookExtra : array());
        } catch (\Throwable $e) {
            self::note('failed', Plugin::errorText($e), '', '');
        }
        return $response;
    }

    /**
     * Filter on "upgrader_pre_download": the last hook before WordPress replaces its own files.
     * Acts only on a core update and always returns the reply unchanged. A package that is
     * downloaded again in the same request (a rollback) does not make a second recovery point.
     *
     * @param mixed  $reply    False, or what an earlier filter answered.
     * @param string $package  Address of the package.
     * @param mixed  $upgrader The upgrader that is running.
     * @return mixed
     */
    public static function beforeCoreDownload($reply, $package = '', $upgrader = null) {
        if (!is_wp_error($reply) && $upgrader instanceof \Core_Upgrader) {
            self::beforeInstall(true, array('type' => 'core', 'action' => 'update'));
        }
        return $reply;
    }

    /**
     * The package that is about to be updated, from the upgrader's hook data.
     *
     * @param array<string, mixed> $extra
     * @return array{type: string, slug: string}|null Null for anything that is not a plugin, theme or core update.
     */
    public static function target(array $extra): ?array {
        if ((string) ($extra['action'] ?? '') === 'install') {
            return null; // A new plugin or theme replaces nothing.
        }
        $type = sanitize_key((string) ($extra['type'] ?? ''));
        if ($type === '') {
            // WordPress's bulk updates (the Updates screen, WP-CLI) send only the item key, with no "type".
            if (!empty($extra['plugin'])) {
                $type = 'plugin';
            } elseif (!empty($extra['theme'])) {
                $type = 'theme';
            }
        }
        if ($type === 'plugin') {
            $raw  = (string) ($extra['plugin'] ?? '');
            $slug = strpos($raw, '/') !== false ? (string) strtok($raw, '/') : $raw;
        } elseif ($type === 'theme') {
            $slug = (string) ($extra['theme'] ?? '');
        } elseif ($type === 'core') {
            $slug = 'core';
        } else {
            return null;
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/', $slug) !== 1 || strpos($slug, '..') !== false) {
            return null;
        }
        return array('type' => $type, 'slug' => $slug);
    }

    /**
     * @param array<string, mixed> $extra
     */
    private static function createFor(array $extra): void {
        $target = self::target($extra);
        if ($target === null) {
            return;
        }
        $key = $target['type'] . ':' . $target['slug'];
        if (isset(self::$handled[$key])) {
            return;
        }
        self::$handled[$key] = true;

        $name  = $target['type'] === 'core' ? 'core' : $target['type'] . '-' . $target['slug'];
        $label = $target['type'] === 'core' ? 'WordPress' : $target['type'] . ' ' . $target['slug'];
        if (Job::active() !== null) {
            self::note('skipped', __('Another backup or restore was running.', 'slice-backup'), '', $label);
            return;
        }

        // Size limits: this runs inside the update request.
        $folder = '';
        if ($target['type'] === 'plugin') {
            $folder = wp_normalize_path(WP_PLUGIN_DIR . '/' . $target['slug']);
        } elseif ($target['type'] === 'theme') {
            $folder = wp_normalize_path(get_theme_root() . '/' . $target['slug']);
        }
        if ($folder !== '' && !self::fitsFolder($folder)) {
            self::note('skipped', __('The plugin or theme folder is too large to copy during an update.', 'slice-backup'), '', $label);
            return;
        }

        if (self::secondsLeft() < self::MIN_SECONDS) {
            self::note('skipped', __('The time for recovery points in one run was used up by the updates before it.', 'slice-backup'), '', $label);
            return;
        }

        $withDb = !self::$dbSaved && !self::$dbTooSlow;
        $notes  = !self::$dbSaved && self::$dbTooSlow ? __('Saving the database took too long, so only the files were saved.', 'slice-backup') : '';
        if ($withDb && self::databaseBytes() > self::MAX_DB_BYTES) {
            $withDb = false;
            if ($folder === '') {
                self::note('skipped', __('The database is too large to save during an update. Use scheduled backups.', 'slice-backup'), '', $label);
                return;
            }
            $notes = __('The database is too large to save during an update, so only the files were saved.', 'slice-backup');
        }
        if (!$withDb && $folder === '') {
            return; // Core update, database already saved by an earlier package in this request.
        }

        $settings = Plugin::settings();
        if (!empty($settings['encryption']['by_default']) && Plugin::storedPassphrase() === '') {
            // Backups are meant to be encrypted but the passphrase cannot be read (the site's keys changed, or it
            // was removed): a recovery point would be written unencrypted. Make none, and say why.
            self::note('skipped', __('Encryption is on for backups but its passphrase cannot be read, so no recovery point was made. Save the passphrase again under Settings > Encryption.', 'slice-backup'), '', $label);
            return;
        }
        $options = array(
            'include_db'         => $withDb,
            'include_plugins'    => $target['type'] === 'plugin',
            'include_themes'     => $target['type'] === 'theme',
            'only_plugins'       => $target['type'] === 'plugin' ? array($target['slug']) : array(),
            'only_themes'        => $target['type'] === 'theme' ? array($target['slug']) : array(),
            'file_label'         => 'preupdate-' . $name,
            'exclude_spam'       => true,
            'exclude_transients' => true,
            'encrypt'            => !empty($settings['encryption']['by_default']) && Plugin::storedPassphrase() !== '',
            'upload'             => false,
        );

        $job = MigratorEngine::startExport($options, 'pre_update');
        $job = self::runWithinBudget($job);
        if ($job->status === 'running') {
            MigratorEngine::cancel($job);
            if ($withDb) {
                self::$dbTooSlow = true; // The next plugin would only wait for the same again.
            }
            self::note('skipped', __('It took too long to make during the update, so it was cancelled.', 'slice-backup'), '', $label);
            return;
        }
        if ($job->status !== 'done') {
            self::note('failed', $job->error, '', $label);
            return;
        }

        if ($withDb) {
            self::$dbSaved = true;
        }
        $result = (array) ($job->data['result'] ?? array());
        self::note('done', $notes, (string) ($result['bundleFile'] ?? ''), $label);
        self::$made[] = (string) ($result['bundleFile'] ?? '');
        self::prune((int) $settings['pre_update']['keep'], self::$made);
    }

    private static function runWithinBudget(Job $job): Job {
        $start    = microtime(true);
        $deadline = $start + self::secondsLeft();
        while ($job->status === 'running' && microtime(true) < $deadline) {
            $job = MigratorEngine::tick($job, min(10.0, max(2.0, $deadline - microtime(true))));
            if ($job->status === 'running') {
                usleep(50000);
            }
        }
        self::$spent += microtime(true) - $start;
        return $job;
    }

    /**
     * Seconds the next recovery point may take. A bulk update has the site in maintenance mode while
     * it waits, so the updates of one request share the time.
     */
    private static function secondsLeft(): float {
        if (wp_doing_cron() || (defined('WP_CLI') && WP_CLI)) {
            return min((float) self::BUDGET_BACKGROUND, self::TOTAL_BACKGROUND - self::$spent);
        }
        return self::BUDGET_INTERACTIVE - self::$spent;
    }

    /**
     * Whether a plugin or theme folder (or single file) is small enough to copy.
     */
    public static function fitsFolder(string $path): bool {
        if (is_file($path)) {
            return (float) filesize($path) <= self::MAX_FOLDER_BYTES;
        }
        if (!is_dir($path)) {
            return true; // Nothing there to copy.
        }
        $bytes = 0.0;
        $files = 0;
        try {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $item) {
                if ($item->isLink() || !$item->isFile()) {
                    continue;
                }
                $files++;
                $bytes += (float) $item->getSize();
                if ($files > self::MAX_FOLDER_FILES || $bytes > self::MAX_FOLDER_BYTES) {
                    return false;
                }
            }
        } catch (\Throwable $e) {
            return false;
        }
        return true;
    }

    /**
     * Size of this site's database tables in bytes (0 when the server will not say).
     */
    private static function databaseBytes(): float {
        global $wpdb;
        $like = $wpdb->esc_like((string) $wpdb->base_prefix) . '%';
        $size = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->prepare('SELECT SUM(data_length + index_length) FROM information_schema.TABLES WHERE table_schema = %s AND table_name LIKE %s', DB_NAME, $like)
        );
        return $size === null ? 0.0 : (float) $size;
    }

    /**
     * Records the outcome of the latest attempt (shown in Settings and the health summary).
     */
    private static function note(string $status, string $reason, string $bundle, string $target): void {
        update_site_option(
            self::OPTION_LAST,
            array(
                'time'   => time(),
                'status' => in_array($status, array('done', 'skipped', 'failed'), true) ? $status : 'failed',
                'reason' => substr(sanitize_text_field($reason), 0, 200),
                'bundle' => sanitize_file_name($bundle),
                'target' => substr(sanitize_text_field($target !== '' ? $target : __('an update', 'slice-backup')), 0, 140),
            )
        );
    }

    /**
     * Keeps the newest $keep recovery points and deletes the rest. Other backups are never touched.
     *
     * A run saves the database only once, with its first item, so in a run of many updates that point is
     * the oldest one. It must outlive the run: what this run made, and the newest point that holds the
     * database, stay even beyond the limit.
     *
     * @param string[] $protect Names that are never deleted (the points of this run).
     * @return string[] Deleted names.
     */
    public static function prune(int $keep, array $protect = array()): array {
        $keep  = max(1, $keep);
        $dir   = Storage::dir();
        $found = array();
        foreach ((array) scandir($dir) as $file) {
            // Only this site's own: an uploaded recovery point of another site is never deleted by itself.
            if (is_string($file) && Storage::isBundleName($file) && self::isRecoveryPoint($file) && Storage::isOwnName($file) && is_file($dir . '/' . $file)) {
                $found[$file] = (int) filemtime($dir . '/' . $file);
            }
        }
        arsort($found);
        $names   = array_keys($found);
        $surplus = array_slice($names, $keep);
        if ($surplus === array()) {
            return array();
        }
        $history = Verifier::history();
        foreach ($names as $file) { // Newest first.
            if (self::holdsDatabase($file, $history[$file]['db'] ?? null)) {
                $protect[] = $file;
                break;
            }
        }
        $deleted = array();
        foreach ($surplus as $file) {
            if (!in_array($file, $protect, true) && Storage::delete($file)) {
                $deleted[] = $file;
            }
        }
        return $deleted;
    }

    /**
     * Whether a recovery point holds the database: as noted when it was made, or from its manifest. An
     * encrypted one that was not noted cannot be looked into, so it counts as holding it.
     */
    private static function holdsDatabase(string $file, ?bool $noted): bool {
        if ($noted !== null) {
            return $noted;
        }
        if (strtolower(substr($file, -8)) === '.slicebk') {
            return true;
        }
        $manifest = Storage::readManifest(Storage::dir() . '/' . $file);
        return is_array($manifest) && !empty($manifest['components']['database']);
    }

    /**
     * The latest attempt, for display.
     *
     * @return array{time: int, status: string, reason: string, bundle: string, target: string}|null
     */
    public static function last(): ?array {
        $data = get_site_option(self::OPTION_LAST);
        if (!is_array($data) || empty($data['time'])) {
            return null;
        }
        return array(
            'time'   => (int) $data['time'],
            'status' => in_array((string) ($data['status'] ?? ''), array('done', 'skipped', 'failed'), true) ? (string) $data['status'] : 'failed',
            'reason' => (string) ($data['reason'] ?? ''),
            'bundle' => (string) ($data['bundle'] ?? ''),
            'target' => (string) ($data['target'] ?? ''),
        );
    }
}
