<?php
/**
 * The safety copy kept after a restore, so the restore can be undone.
 *
 * A restore never writes over the live database or plugin/theme folders while it
 * works: it fills staging tables and folders, then swaps them in at the end. The
 * tables and folders it replaced are kept (renamed) as a safety copy. "Undo" swaps
 * them back; "Delete safety copy" frees the space. Only the most recent restore's
 * copy is kept.
 *
 * Not covered: uploads, languages, WordPress core and root files, which a restore
 * copies over the existing files.
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

// Swapping and dropping whole tables is the purpose of this class.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

/**
 * Undo and clean-up of a restore.
 */
final class RestoreRollback {
    /**
     * Start of the hidden folder name (inside plugins/, themes/) holding replaced folders.
     * Each restore adds a random suffix, so the safety copy never sits at a path anyone can
     * guess, and prepareHelperDir() blocks web access to it as well.
     */
    public const OLD_DIR_PREFIX = '.slice-backup-old-';

    /**
     * Start of the hidden folder name (inside plugins/, themes/) holding a restore's new
     * folders until the swap. Each restore adds a random suffix, so the folder never sits at
     * a path anyone can guess.
     */
    public const STAGING_DIR = '.slice-backup-staging';

    /** Hidden folder used briefly while undoing. */
    private const TRASH_DIR = '.slice-backup-trash';

    /** Site option holding the safety-copy record. */
    public const OPTION = 'slice_backup_rollback';

    /** WP-Cron event that deletes the safety copy once it is old enough. */
    public const CLEANUP_HOOK = 'slice_backup_cleanup_safety_copy';

    /** How long a restore's safety copy is kept before it is deleted automatically. */
    public const KEEP_SECONDS = 7 * DAY_IN_SECONDS;

    /**
     * The safety-copy record lives in the database, not in a file: it is privileged data
     * (it names the tables and folders an undo would swap back) and belongs nowhere a
     * visitor could reach.
     *
     * @return array<string, mixed>|null
     */
    public static function load(): ?array {
        $record = get_site_option(self::OPTION, null);
        if ($record === null) {
            $record = self::importLegacyFile();
        }
        if (!is_array($record)) {
            return null;
        }
        $record = self::withoutHidden($record);
        return self::isValid($record) ? $record : null;
    }

    /**
     * Versions up to 2.4.0 also recorded hidden files such as .DS_Store, which no undo needs and which
     * made the whole record invalid. They are dropped, so those safety copies can still be used.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private static function withoutHidden(array $record): array {
        if (isset($record['folders']) && is_array($record['folders'])) {
            $record['folders'] = array_values(array_filter($record['folders'], static function ($folder): bool {
                return !is_array($folder) || !is_string($folder['live'] ?? null) || strpos(basename(wp_normalize_path($folder['live'])), '.') !== 0;
            }));
        }
        return $record;
    }

    /**
     * Whether a safety-copy record only names things a restore of this plugin creates: folders
     * directly inside the plugins or themes folder (with their "old" copy in a hidden folder next
     * to them) and database tables of this site or this plugin's own safety-copy tables. The record
     * is read from the database, where it is data like any other, and undo and discard delete and
     * rename what it names.
     *
     * @param array<string, mixed> $record
     */
    public static function isValid(array $record): bool {
        global $wpdb;

        if (!isset($record['basePrefix']) || (string) $record['basePrefix'] !== (string) $wpdb->base_prefix) {
            return false;
        }

        $roots = array(wp_normalize_path(untrailingslashit(WP_PLUGIN_DIR)), wp_normalize_path(untrailingslashit(get_theme_root())));
        foreach ((array) ($record['folders'] ?? array()) as $folder) {
            if (!is_array($folder) || !isset($folder['live']) || !is_string($folder['live'])) {
                return false;
            }
            $live = wp_normalize_path($folder['live']);
            $name = basename($live);
            if (!in_array(dirname($live), $roots, true) || !self::isFolderName($name)) {
                return false;
            }
            if (!empty($folder['old'])) {
                $old = is_string($folder['old']) ? wp_normalize_path($folder['old']) : '';
                if ($old === '' || basename($old) !== $name || dirname(dirname($old)) !== dirname($live) || strpos(basename(dirname($old)), self::OLD_DIR_PREFIX) !== 0 || preg_match('/^[A-Za-z0-9._-]+$/', basename(dirname($old))) !== 1) {
                    return false;
                }
            }
        }

        foreach ((array) ($record['tables'] ?? array()) as $table) {
            if (!is_array($table) || !isset($table['live']) || !is_string($table['live'])) {
                return false;
            }
            // Any other name is possible (wp_my-table) and always quoted: one such table must not make the whole copy unusable.
            if (strpos($table['live'], (string) $wpdb->base_prefix) !== 0 || preg_match('/[\x00-\x1F\x7F]/', $table['live']) === 1 || DbUtil::isInternalTable($table['live'])) {
                return false;
            }
            // The kept table is this table's own copy.
            if (!empty($table['old']) && (!is_string($table['old']) || preg_match('/^slbko[a-z0-9]{3}_(.+)$/sD', $table['old'], $m) !== 1 || strcasecmp($m[1], substr($table['live'], strlen((string) $wpdb->base_prefix))) !== 0)) {
                return false;
            }
        }
        return true;
    }

    /**
     * A single folder name: no path separators, no control characters, not "." or ".." and not
     * hidden. Spaces and non-ASCII letters are fine (plugin folders have them).
     */
    private static function isFolderName(string $name): bool {
        return $name !== '' && $name !== '.' && $name !== '..' && $name[0] !== '.' && preg_match('/[\/\\\\\x00-\x1F\x7F]/', $name) !== 1;
    }

    /**
     * @param array<string, mixed> $record
     */
    public static function save(array $record): void {
        update_site_option(self::OPTION, $record);
    }

    /**
     * Forgets the safety copy (after an undo or a discard).
     */
    private static function forget(): void {
        update_site_option(self::OPTION, false);
        wp_clear_scheduled_hook(self::CLEANUP_HOOK);
    }

    /**
     * Schedules the one clean-up event, for the moment the safety copy is KEEP_SECONDS old.
     * Does nothing when there is no safety copy. Any earlier event is replaced, so there is
     * never more than one.
     */
    public static function scheduleCleanup(): void {
        $record = self::load();
        if ($record === null) {
            return;
        }
        wp_clear_scheduled_hook(self::CLEANUP_HOOK);
        wp_schedule_single_event(max((int) ($record['created'] ?? 0) + self::KEEP_SECONDS, time() + MINUTE_IN_SECONDS), self::CLEANUP_HOOK);
    }

    /**
     * The scheduled clean-up. Removes leftover staging folders, and deletes the safety copy (the
     * replaced plugin and theme folders and database tables) once it is KEEP_SECONDS old. The
     * replaced folders hold old code that must not stay in a folder a web server may serve.
     * Waits while a job is running, because a restore may be using these folders.
     */
    public static function cleanup(): void {
        try {
            Job::exclusive(static function (): void {
                self::cleanupLocked();
            });
        } catch (\RuntimeException $e) {
            // An undo or a delete is running: look again later.
            wp_clear_scheduled_hook(self::CLEANUP_HOOK);
            wp_schedule_single_event(time() + HOUR_IN_SECONDS, self::CLEANUP_HOOK);
        }
    }

    private static function cleanupLocked(): void {
        try {
            $busy = Job::active() !== null;
        } catch (\Throwable $e) {
            $busy = false;
        }
        if ($busy) {
            wp_clear_scheduled_hook(self::CLEANUP_HOOK);
            wp_schedule_single_event(time() + HOUR_IN_SECONDS, self::CLEANUP_HOOK);
            return;
        }

        $roots = array(wp_normalize_path(untrailingslashit(WP_PLUGIN_DIR)), wp_normalize_path(untrailingslashit(get_theme_root())));
        foreach ($roots as $root) {
            self::purgeStagingDirs($root);
        }

        wp_cache_flush();
        $record = self::load();
        if ($record !== null && time() < (int) ($record['created'] ?? 0) + self::KEEP_SECONDS) {
            self::scheduleCleanup();
            return;
        }
        if ($record !== null) {
            self::discardLocked();
        }
        // With no safety copy left, any safety-copy folder still on disk is an orphan.
        foreach ($roots as $root) {
            self::purgeOldDirs($root);
        }
    }

    /**
     * Version 1.1.0 and earlier kept this record in rollback.json in the backup folder.
     * Read it once, move it into the database and delete the file.
     *
     * @return array<string, mixed>|false
     */
    private static function importLegacyFile() {
        $record = false;
        try {
            $file = Storage::dir() . '/rollback.json';
            if (is_file($file)) {
                $data = json_decode((string) file_get_contents($file), true); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                wp_delete_file($file);
                if (is_array($data)) {
                    $record = $data;
                }
            }
        } catch (\Throwable $e) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
            // No backup folder (yet): there is nothing to carry over.
        }
        update_site_option(self::OPTION, $record);
        return $record;
    }

    /**
     * A fresh, unguessable folder name for this restore's safety copy.
     */
    public static function newOldDirName(): string {
        return self::OLD_DIR_PREFIX . strtolower(wp_generate_password(16, false));
    }

    /**
     * A fresh, unguessable folder name for one restore's staging folder.
     */
    public static function newStagingDirName(): string {
        return self::STAGING_DIR . '-' . strtolower(wp_generate_password(16, false));
    }

    /**
     * Whether a folder name is one of this plugin's own working folders (safety copy, staging or
     * undo scratch). They sit next to the plugins and themes but are not part of the site, so a
     * backup never includes them and a restore never takes them from a bundle.
     */
    public static function isHelperDir(string $name): bool {
        return stripos($name, self::OLD_DIR_PREFIX) === 0
            || stripos($name, self::STAGING_DIR) === 0
            || strcasecmp($name, '.slice-backup-old') === 0 // Older versions used one fixed name.
            || strcasecmp($name, self::TRASH_DIR) === 0;
    }

    /**
     * Deletes every staging folder left in $root, whatever its random suffix.
     */
    public static function purgeStagingDirs(string $root): void {
        $entries = is_dir($root) ? @scandir($root) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A folder the host does not let this site list is simply skipped.
        foreach (is_array($entries) ? $entries : array() as $entry) {
            if (is_string($entry) && strpos($entry, self::STAGING_DIR) === 0) {
                self::delete($root . '/' . $entry);
            }
        }
    }

    /**
     * Creates one of this plugin's hidden working folders and blocks direct web access to it.
     */
    public static function prepareHelperDir(string $dir): void {
        Storage::protectDirectory($dir);
    }

    /**
     * Deletes every safety-copy folder left in $root, whatever its random suffix.
     */
    public static function purgeOldDirs(string $root): void {
        $entries = is_dir($root) ? @scandir($root) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A folder the host does not let this site list is simply skipped.
        foreach (is_array($entries) ? $entries : array() as $entry) {
            if (!is_string($entry) || strpos($entry, self::OLD_DIR_PREFIX) !== 0) {
                continue;
            }
            self::delete($root . '/' . $entry);
        }
        // Older versions used one fixed name.
        self::delete($root . '/.slice-backup-old');
    }

    /**
     * Summary for the admin screen, or null when there is no safety copy.
     *
     * @return array<string, mixed>|null
     */
    public static function info(): ?array {
        $record = self::load();
        if ($record === null) {
            return null;
        }
        $tables  = array_filter((array) ($record['tables'] ?? array()), static function ($t): bool {
            return !empty($t['old']);
        });
        $folders = array_filter((array) ($record['folders'] ?? array()), static function ($f): bool {
            return !empty($f['old']);
        });
        return array(
            'created' => (int) ($record['created'] ?? 0),
            'when'    => wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) ($record['created'] ?? 0)),
            'bundle'  => (string) ($record['bundle'] ?? ''),
            'tables'  => count($tables),
            'folders' => count($folders),
        );
    }

    /* ------------------------------------------------------------------ */
    /* Tables                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Renames tables. On MySQL all renames happen in one atomic statement: either all
     * of them or none.
     *
     * @param array<int, array{0: string, 1: string}> $pairs From => to, in order.
     * @throws \RuntimeException When the database refuses.
     */
    public static function renameTables(array $pairs): void {
        global $wpdb;
        if (empty($pairs)) {
            return;
        }
        if ($wpdb->dbh instanceof \mysqli) {
            $parts = array();
            foreach ($pairs as $pair) {
                $parts[] = DbUtil::ident($pair[0]) . ' TO ' . DbUtil::ident($pair[1]);
            }
            if ($wpdb->query('RENAME TABLE ' . implode(', ', $parts)) === false) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Identifiers quoted by DbUtil::ident().
                throw new \RuntimeException(esc_html(sprintf(
                    /* translators: %s: database error. */
                    __('Swapping the database tables failed: %s', 'slice-backup'),
                    $wpdb->last_error
                )));
            }
            return;
        }
        // Other database drivers: one table at a time.
        foreach ($pairs as $pair) {
            if ($wpdb->query('ALTER TABLE ' . DbUtil::ident($pair[0]) . ' RENAME TO ' . DbUtil::ident($pair[1])) === false) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Identifiers quoted by DbUtil::ident().
                throw new \RuntimeException(esc_html(sprintf(
                    /* translators: %s: database error. */
                    __('Swapping the database tables failed: %s', 'slice-backup'),
                    $wpdb->last_error
                )));
            }
        }
    }

    /**
     * Deletes staging or safety-copy tables. Foreign keys between them do not matter: all of them go.
     *
     * @param string[] $tables
     * @return string[] Tables the database would not delete.
     */
    public static function dropTables(array $tables): array {
        global $wpdb;

        $left = array();
        TableConstraints::withoutChecks(static function () use ($tables, $wpdb, &$left): void {
            foreach ($tables as $table) {
                if ($table !== '' && DbUtil::isInternalTable($table) && $wpdb->query('DROP TABLE IF EXISTS ' . DbUtil::ident($table)) === false) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Identifier quoted by DbUtil::ident().
                    $left[] = $table;
                }
            }
        });
        return $left;
    }

    /* ------------------------------------------------------------------ */
    /* Folders                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Moves a file or folder (same file system, so it is a quick rename).
     */
    public static function move(string $from, string $to): bool {
        if (!file_exists($from)) {
            return false;
        }
        $parent = dirname($to);
        $name   = basename($parent);
        if (strpos($name, self::OLD_DIR_PREFIX) === 0 || $name === self::TRASH_DIR || strpos($name, self::STAGING_DIR) === 0) {
            // The safety copy, the staging folder and the undo's scratch folder all have to
            // live next to the live folders so each swap is a single rename. Block direct web
            // access to them, so code waiting there - replaced, possibly vulnerable, or not
            // yet checked against this server - is never executable at a path anyone could
            // request.
            self::prepareHelperDir($parent);
        } else {
            wp_mkdir_p($parent);
        }
        if (file_exists($to)) {
            self::delete($to);
        }
        return @rename($from, $to); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
    }

    public static function delete(string $path): void {
        if (is_file($path) && !is_link($path)) {
            wp_delete_file($path);
        } else {
            Storage::removeDirectory($path); // A folder, or a link or junction (removed, never entered).
        }
    }

    /* ------------------------------------------------------------------ */
    /* Undo / discard                                                      */
    /* ------------------------------------------------------------------ */

    /**
     * Puts the site back as it was before the last restore.
     *
     * @return array{tables: int, folders: int}
     * @throws \RuntimeException When there is nothing to undo or the swap fails.
     */
    public static function undo(): array {
        return Job::exclusive(static fn(): array => self::undoLocked());
    }

    /**
     * undo() once the lock is held.
     *
     * @return array{tables: int, folders: int}
     */
    private static function undoLocked(): array {
        // Another request may have used the safety copy since this one read its options.
        wp_cache_flush();
        $record = self::load();
        if ($record === null) {
            throw new \RuntimeException(esc_html__('There is no safety copy to go back to.', 'slice-backup'));
        }
        if (Job::active() !== null) {
            throw new \RuntimeException(esc_html__('A backup or restore is running. Wait for it to finish first.', 'slice-backup'));
        }
        self::prepare();

        // Tables: restored ones go aside, the kept originals come back, in one atomic rename. A table
        // that is gone by now (its plugin was deleted after the restore) must not stop all the others.
        $prefix = (string) $record['basePrefix'];
        $trash  = DbUtil::internalPrefix('s');
        $exists = self::existingTables();
        $pairs  = array();
        $drop   = array();
        $back   = 0;
        $kept   = 0;
        foreach ((array) ($record['tables'] ?? array()) as $table) {
            $live = (string) $table['live'];
            $old  = (string) ($table['old'] ?? '');
            if ($old !== '') {
                $kept++;
                if (!$exists($old)) {
                    continue; // Nothing to put back: what is live now stays.
                }
            }
            if ($exists($live)) {
                $away    = $trash . substr($live, strlen($prefix));
                $pairs[] = array($live, $away);
                $drop[]  = $away;
            }
            if ($old !== '') {
                $pairs[] = array($old, $live);
                $back++;
            }
        }
        if ($kept > 0 && $back === 0) {
            throw new \RuntimeException(esc_html__('The tables of the safety copy are no longer in the database, so the restore cannot be undone. Nothing was changed.', 'slice-backup'));
        }
        self::renameTables($pairs);
        if ($pairs !== array()) {
            // The record lived in the database that was just moved aside. Save what is left to do in the
            // one that is live now, so a stop from here on can be finished with another "Undo".
            wp_cache_flush();
            self::save(array_merge($record, array('tables' => array())));
            self::scheduleCleanup();
            // Tables the backup did not hold stayed in place; their foreign keys followed the tables just moved aside.
            TableConstraints::repoint($trash, $prefix);
            self::dropTables($drop);
            TableConstraints::restoreNames(self::constraintNames($record), $prefix, '');
        }

        // Folders: the same, one folder at a time.
        $folders = 0;
        foreach ((array) ($record['folders'] ?? array()) as $index => $folder) {
            $live = (string) $folder['live'];
            $away = dirname($live) . '/' . self::TRASH_DIR . '/' . basename($live);
            // A folder whose kept original is gone (already put back, or removed by hand) is left
            // as it is: there would be nothing to replace it with.
            if (!empty($folder['old']) && !file_exists((string) $folder['old'])) {
                continue;
            }
            // The restored folder is deleted only once the kept one is in its place: when a move
            // fails, nothing is deleted and what is still to do stays on record for another try.
            if (file_exists($live) && !self::move($live, $away)) {
                self::keepForRetry($record, $index);
            }
            if (!empty($folder['old']) && !self::move((string) $folder['old'], $live)) {
                self::move($away, $live);
                self::keepForRetry($record, $index);
            }
            self::delete($away);
            $folders++;
        }
        self::tidy($record);
        self::forget();
        wp_cache_flush();

        return array('tables' => $back, 'folders' => $folders);
    }

    /**
     * A function that tells whether a table exists now, comparing names the way this server does.
     *
     * @return callable(string): bool
     */
    private static function existingTables(): callable {
        global $wpdb;

        $anyCase = (int) $wpdb->get_var('SELECT @@lower_case_table_names') > 0;
        $names   = array();
        foreach ((array) $wpdb->get_col('SHOW TABLES') as $name) {
            $names[$anyCase ? strtolower((string) $name) : (string) $name] = true;
        }
        return static function (string $name) use ($names, $anyCase): bool {
            return isset($names[$anyCase ? strtolower($name) : $name]);
        };
    }

    /**
     * The foreign keys of the kept tables that were given another name (only well-formed entries).
     *
     * @param array<string, mixed> $record
     * @return array<int, array{table: string, temp: string, name: string}>
     */
    private static function constraintNames(array $record): array {
        $names = array();
        foreach ((array) ($record['constraints'] ?? array()) as $item) {
            if (is_array($item) && is_string($item['table'] ?? null) && is_string($item['temp'] ?? null) && is_string($item['name'] ?? null)
                && strpos($item['table'], (string) $record['basePrefix']) === 0 && preg_match('/^slbkc_[0-9a-f]{32}$/', $item['temp']) === 1 && $item['name'] !== '' && strlen($item['name']) <= 256
            ) {
                $names[] = array('table' => $item['table'], 'temp' => $item['temp'], 'name' => $item['name']);
            }
        }
        return $names;
    }
    /**
     * Ends an undo that could not move a folder. The tables are already back, so the record kept
     * (in the database that is live now) lists only the folders from this one on.
     *
     * @param array<string, mixed> $record
     * @throws \RuntimeException Always.
     */
    private static function keepForRetry(array $record, int $from): void {
        $record['tables']  = array();
        $record['folders'] = array_slice(array_values((array) $record['folders']), $from);
        self::save($record);
        throw new \RuntimeException(esc_html(sprintf(
            /* translators: %s: folder name. */
            __('The folder %s could not be put back, so nothing of it was deleted. Close anything that has its files open, check the folder permissions, then try "Undo this restore" again.', 'slice-backup'),
            basename((string) $record['folders'][0]['live'])
        )));
    }

    /**
     * Deletes the safety copy to free space.
     *
     * @return array{tables: int, folders: int}
     * @throws \RuntimeException When the database would not delete some of the tables.
     */
    public static function discard(): array {
        return Job::exclusive(static fn(): array => self::discardLocked());
    }

    /**
     * discard() once the lock is held.
     *
     * @return array{tables: int, folders: int}
     */
    private static function discardLocked(): array {
        wp_cache_flush();
        $record = self::load();
        if ($record === null) {
            return array('tables' => 0, 'folders' => 0);
        }
        self::prepare();

        $tables = array();
        foreach ((array) ($record['tables'] ?? array()) as $table) {
            if (!empty($table['old'])) {
                $tables[] = (string) $table['old'];
            }
        }
        // A live table must not keep a foreign key to a table that is about to go (restores made with
        // earlier versions left some behind).
        if ($tables !== array() && preg_match('/^slbko[a-z0-9]{3}_/', $tables[0], $m) === 1) {
            TableConstraints::repoint($m[0], (string) $record['basePrefix']);
        }
        $left = self::dropTables($tables);

        $folders = 0;
        foreach ((array) ($record['folders'] ?? array()) as $folder) {
            if (!empty($folder['old'])) {
                self::delete((string) $folder['old']);
                $folders++;
            }
        }
        self::tidy($record);
        self::forget();

        if ($left !== array()) {
            throw new \RuntimeException(esc_html(sprintf(
                /* translators: %s: comma-separated table names. */
                __('The safety copy was removed, but the database would not delete these tables: %s. Delete them with your host\'s database tool.', 'slice-backup'),
                implode(', ', array_slice($left, 0, 20))
            )));
        }
        return array('tables' => count($tables), 'folders' => $folders);
    }

    private static function prepare(): void {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- Deleting a large safety copy can take a while.
        }
        ignore_user_abort(true);
    }

    /**
     * Removes the empty helper folders.
     *
     * @param array<string, mixed> $record
     */
    private static function tidy(array $record): void {
        $dirs = array();
        foreach ((array) ($record['folders'] ?? array()) as $folder) {
            $dirs[dirname((string) $folder['live']) . '/' . self::TRASH_DIR] = true;
            if (!empty($folder['old'])) {
                $dirs[dirname((string) $folder['old'])] = true;
            }
        }
        foreach (array_keys($dirs) as $dir) {
            self::removeIfEmpty($dir);
        }
    }

    /**
     * Removes a helper folder once nothing but its web-access protection is left in it.
     */
    private static function removeIfEmpty(string $dir): void {
        if (!is_dir($dir) || strpos(basename($dir), '.slice-backup-') !== 0) {
            return;
        }
        $entries = @scandir($dir); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A folder the host does not let this site list is left alone.
        if (!is_array($entries)) {
            return;
        }
        $left = array_diff(
            $entries,
            array_merge(array('.', '..'), Storage::PROTECTION_FILES)
        );
        if (count($left) === 0) {
            Storage::removeDirectory($dir);
        }
    }
}
