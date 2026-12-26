<?php
/**
 * Builds bundle archives in resumable steps:
 *  1. scan:    walk the selected folders and write a file list to disk;
 *  2. archive: add files from the list to the zip, a batch per request.
 * Memory stays flat because neither step holds the whole file list in memory.
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Bundle archive builder.
 */
class StreamingArchiver {
    /** Already-compressed formats are stored as-is, which is much faster. */
    private const STORE_EXTENSIONS = array('jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic', 'zip', 'gz', 'tgz', 'bz2', 'xz', 'rar', '7z', 'mp3', 'm4a', 'ogg', 'mp4', 'm4v', 'mov', 'webm', 'pdf', 'woff', 'woff2');

    /** Files per zip flush: libzip keeps queued files open until close(). */
    private const FILES_PER_BATCH = 500;

    /** How often one batch is redone because files in it vanished. */
    private const MAX_RETRIES = 5;

    /** The most one grown batch may hold (see batchSize()). */
    private const MAX_BATCH_FILES = 5000;
    private const MAX_BATCH_BYTES = 1073741824;

    /** How many names of left-out files are kept to show. */
    private const NAMES_KEPT = 10;

    /** Root-level files carried by the "server config files" component. */
    public const ROOT_FILES_PATTERN = '/^(wp-config\.php|\.htaccess|robots\.txt|web\.config|favicon\.ico|ads\.txt|app-ads\.txt|google[a-z0-9]+\.html|BingSiteAuth\.xml|sitemap[A-Za-z0-9_-]*\.xml)$/iD'; // D: a name ending in a line break is not a match.

    /**
     * Builds the bundle.json manifest.
     *
     * @param array<string, bool>  $components
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function manifest(array $components, array $context, bool $hasDatabase, string $origin): array {
        global $wpdb;

        $mode       = $context['multisite_mode'] ?? 'entire_network';
        $subsiteId  = (int) ($context['subsite_id'] ?? 0);
        $standalone = !empty($context['convert_subsite_standalone']);
        $isSubsite  = is_multisite() && $mode === 'subsite' && $subsiteId > 0;

        return array(
            'format'         => 'slice-backup-v1',
            'plugin_version' => SLICE_BACKUP_VERSION,
            'version'        => SLICE_BACKUP_VERSION,
            'wp_version'     => get_bloginfo('version'),
            'php_version'    => PHP_VERSION,
            'mysql_version'  => $wpdb->db_version(),
            'siteurl'        => $isSubsite ? get_site_url($subsiteId) : (string) get_option('siteurl'),
            'home'           => $isSubsite ? get_home_url($subsiteId) : (string) get_option('home'),
            'table_prefix'   => (string) $wpdb->base_prefix,
            'created_at'     => gmdate('c'),
            'origin'         => $origin,
            'components'     => array(
                'database'   => $hasDatabase,
                'uploads'    => !empty($components['uploads']),
                'plugins'    => !empty($components['plugins']),
                'themes'     => !empty($components['themes']),
                'mu_plugins' => !empty($components['mu_plugins']),
                'languages'  => !empty($components['languages']),
                'root_files' => !empty($components['root_files']),
                'wp_core'    => !empty($components['wp_core']),
            ),
            'multisite'      => array(
                'is_multisite'               => is_multisite() && !($isSubsite && $standalone),
                'multisite_mode'             => $isSubsite ? 'subsite' : 'entire_network',
                'subsite_id'                 => $isSubsite ? $subsiteId : null,
                'convert_subsite_standalone' => $isSubsite && $standalone,
                'network_domain'             => is_multisite() && defined('DOMAIN_CURRENT_SITE') ? (string) DOMAIN_CURRENT_SITE : '',
            ),
        );
    }

    /* ------------------------------------------------------------------ */
    /* Step 1: scan                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * @param array<string, bool>  $components
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function beginScan(array $components, array $context, string $listFile): array {
        $mode       = $context['multisite_mode'] ?? 'entire_network';
        $subsiteId  = (int) ($context['subsite_id'] ?? 0);
        $standalone = !empty($context['convert_subsite_standalone']);
        $isSubsite  = is_multisite() && $mode === 'subsite' && $subsiteId > 0;

        $uploads   = wp_upload_dir(null, false);
        $uploadDir = rtrim(wp_normalize_path((string) $uploads['basedir']), '/');
        $selfDir   = rtrim(wp_normalize_path(SLICE_BACKUP_PATH), '/');
        Storage::dir();
        $storage   = Storage::root(); // Holds the storage folder: nothing in it belongs in a bundle.
        $default   = Storage::defaultRoot(); // The same, from before SLICE_BACKUP_DIR was set.

        $queue    = array();
        $excludes = array();
        $missed   = array();
        $add      = static function (string $dir, string $prefix, string $component, array $exclude) use (&$queue, &$excludes, &$missed, $storage, $default): void {
            $dir = rtrim(wp_normalize_path($dir), '/');
            if ($dir === '' || !is_dir($dir)) {
                return;
            }
            if (!is_readable($dir)) {
                $missed[] = $prefix . '/';
                return;
            }
            /** Filters absolute paths left out of a bundle component. */
            $exclude = (array) apply_filters('slice_backup_export_exclude_paths', $exclude, $component);
            $exclude = array_merge($exclude, array($storage, $default)); // Never a backup inside a backup.
            $excludes[$component] = array_values(array_unique(array_merge(
                $excludes[$component] ?? array(),
                array_map(
                    static function ($p): string {
                        return rtrim(wp_normalize_path((string) $p), '/');
                    },
                    $exclude
                )
            )));
            $queue[] = array($dir, $prefix, $component);
        };

        if (!empty($components['uploads'])) {
            if ($isSubsite && $subsiteId > 1) {
                // Ask the target site for its own basedir rather than guessing the modern
                // "/sites/<id>" layout: this also resolves correctly for a site still using
                // the legacy "blogs.dir" layout (ms_files_rewriting) or a custom upload path.
                switch_to_blog($subsiteId);
                $siteUploads = wp_upload_dir(null, false);
                $siteDir     = rtrim(wp_normalize_path((string) $siteUploads['basedir']), '/');
                restore_current_blog();
                $add($siteDir, $standalone ? 'uploads' : 'uploads/sites/' . $subsiteId, 'uploads', array($storage));
            } elseif ($isSubsite) {
                $add($uploadDir, 'uploads', 'uploads', array($storage, $uploadDir . '/sites'));
            } else {
                $add($uploadDir, 'uploads', 'uploads', array($storage));
            }
        }
        // A recovery point taken before an update holds only the folders named in the context.
        if (!empty($components['themes'])) {
            $add(get_theme_root(), 'themes', 'themes', self::allBut(get_theme_root(), $context['only_themes'] ?? null));
        }
        if (!empty($components['plugins'])) {
            $add(WP_PLUGIN_DIR, 'plugins', 'plugins', array_merge(array($selfDir), self::allBut(WP_PLUGIN_DIR, $context['only_plugins'] ?? null)));
        }
        if (!empty($components['mu_plugins'])) {
            $add(WPMU_PLUGIN_DIR, 'mu-plugins', 'mu_plugins', array(RestoreGuard::path(), RestoreGuard::legacyConfigPath()));
        }
        if (!empty($components['languages'])) {
            $add(WP_LANG_DIR, 'languages', 'languages', array());
        }
        if (!empty($components['wp_core'])) {
            $add(ABSPATH . 'wp-admin', 'core/wp-admin', 'wp_core', array());
            $add(ABSPATH . WPINC, 'core/' . WPINC, 'wp_core', array());
        }

        // Single root-level files go straight into the list.
        $lines = '';
        $files = 0;
        $bytes = 0.0;
        foreach ((array) scandir(ABSPATH) as $file) {
            if (!is_string($file) || !is_file(ABSPATH . $file) || !is_readable(ABSPATH . $file)) {
                continue;
            }
            if (!empty($components['root_files']) && preg_match(self::ROOT_FILES_PATTERN, $file)) {
                $source = ABSPATH . $file;
                if (strtolower($file) === 'wp-config.php') { // Windows and macOS also load it as "WP-Config.php".
                    // Never carry the live auth keys/salts or DB password off-site. The
                    // redacted copy is a work file: it goes into the job's own folder under
                    // wp-content/uploads, under an unguessable name and a .txt extension so
                    // it is never a loose executable PHP file, and it is deleted with the job.
                    $redacted = dirname($listFile) . '/wp-config-redacted-' . strtolower(wp_generate_password(20, false)) . '.txt';
                    $written  = file_put_contents($redacted, SecuritySanitizer::redactWpConfig((string) file_get_contents($source))); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                    if ($written === false) {
                        // Rather than fall back to the original, leave wp-config.php out.
                        continue;
                    }
                    $source = $redacted;
                }
                $lines .= self::line('root/' . $file, $source);
                $files++;
                $bytes += (float) filesize($source);
            }
            if (!empty($components['wp_core']) && $file !== 'wp-config.php' && preg_match('/^(index|xmlrpc|wp-[a-z-]+)\.php$/', $file)) {
                $lines .= self::line('core/' . $file, ABSPATH . $file);
                $files++;
                $bytes += (float) filesize(ABSPATH . $file);
            }
        }
        file_put_contents($listFile, $lines); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

        return array(
            'list'     => $listFile,
            'queue'    => $queue,
            'excludes' => $excludes,
            'missed'   => count($missed),
            'missedNames' => array_slice($missed, 0, self::NAMES_KEPT),
            'files'    => $files,
            'bytes'    => $bytes,
        );
    }

    /**
     * Paths directly inside $dir that are not in $keep. Used to restrict a component to a few
     * folders. Returns nothing to exclude when $keep is not a list (the whole folder is wanted).
     *
     * @param mixed $keep List of entry names to keep, or null.
     * @return string[]
     */
    private static function allBut(string $dir, $keep): array {
        if (!is_array($keep)) {
            return array();
        }
        $dir     = rtrim(wp_normalize_path($dir), '/');
        $wanted  = array_map('strval', $keep);
        $exclude = array();
        foreach ((array) @scandir($dir) as $entry) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            if (!is_string($entry) || $entry === '.' || $entry === '..' || in_array($entry, $wanted, true)) {
                continue;
            }
            $exclude[] = $dir . '/' . $entry;
        }
        return $exclude;
    }

    /**
     * Walks folders from the queue until the deadline. Returns true when done.
     *
     * @param array<string, mixed> $state
     */
    public static function scanStep(array &$state, float $deadline): bool {
        $first = true;
        while (!empty($state['queue']) && ($first || microtime(true) < $deadline)) {
            $first = false;
            list($dir, $prefix, $component) = array_shift($state['queue']);
            $exclude = $state['excludes'][$component] ?? array();
            $entries = @scandir($dir); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            if (!is_array($entries)) {
                self::missed($state, $prefix . '/');
                continue;
            }

            $lines = 'D' . "\t" . $prefix . "\n";
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                if (strpbrk($entry, "\t\n\r") !== false) {
                    self::missed($state, $prefix . '/' . str_replace(array("\t", "\n", "\r"), ' ', $entry));
                    continue;
                }
                $path = $dir . '/' . $entry;
                foreach ($exclude as $ex) {
                    if ($path === $ex || strpos($path, $ex . '/') === 0) {
                        continue 2;
                    }
                }
                if (is_dir($path)) {
                    if (RestoreRollback::isHelperDir($entry)) {
                        continue;
                    }
                    if (is_link($path)) {
                        self::missed($state, $prefix . '/' . $entry . '/');
                    } else {
                        $state['queue'][] = array($path, $prefix . '/' . $entry, $component);
                    }
                } elseif (is_file($path) && !is_link($path) && is_readable($path)) { // A symlinked file could point anywhere the web server can read (wp-config.php, say).
                    $lines .= self::line($prefix . '/' . $entry, $path);
                    $state['files']++;
                    $state['bytes'] += (float) @filesize($path); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                } else {
                    self::missed($state, $prefix . '/' . $entry); // A link, an unreadable file, or not a file at all.
                }
            }
            file_put_contents((string) $state['list'], $lines, FILE_APPEND); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
        }
        return empty($state['queue']);
    }

    /**
     * Counts a file or folder that is not going into the backup, and keeps the first few names.
     *
     * @param array<string, mixed> $state
     */
    private static function missed(array &$state, string $name): void {
        $state['missed'] = (int) ($state['missed'] ?? 0) + 1;
        if ($state['missed'] <= self::NAMES_KEPT) {
            $state['missedNames'][] = $name;
        }
    }

    public static function line(string $zipPath, string $absPath): string {
        return 'F' . "\t" . $zipPath . "\t" . wp_normalize_path($absPath) . "\n";
    }

    /* ------------------------------------------------------------------ */
    /* Step 2: archive                                                     */
    /* ------------------------------------------------------------------ */

    /**
     * @param array<string, mixed> $manifest
     * @return array<string, mixed>
     */
    public static function beginArchive(string $listFile, ?string $sqlFile, array $manifest, string $archivePath, int $totalFiles, float $totalBytes): array {
        return array(
            'list'       => $listFile,
            'sql'        => $sqlFile,
            'manifest'   => $manifest,
            'archive'    => $archivePath,
            'pos'        => 0,
            'started'    => false,
            'added'      => 0,
            'addedBytes' => 0.0,
            'total'      => $totalFiles,
            'totalBytes' => $totalBytes,
        );
    }

    /**
     * How much the next batch may add. Closing the archive writes all of it out again, so equal
     * batches take time in proportion to the square of its size; batches that grow with it do not.
     * After a request was stopped ($grow false) the batches stay small.
     *
     * @param array<string, mixed> $state
     * @return array{bytes: float, files: int}
     */
    public static function batchSize(array $state, float $byteBudget, bool $grow): array {
        $grow = $grow && empty($state['retries']); // A batch that had to be redone is not made larger.
        return array(
            'bytes' => $grow ? max($byteBudget, min((float) ($state['addedBytes'] ?? 0), (float) self::MAX_BATCH_BYTES)) : $byteBudget,
            'files' => $grow ? max(self::FILES_PER_BATCH, min((int) ($state['added'] ?? 0), self::MAX_BATCH_FILES)) : self::FILES_PER_BATCH,
        );
    }

    /**
     * Adds the next batch of files. Returns true when the archive is complete.
     *
     * @param array<string, mixed> $state
     * @throws \RuntimeException When the archive cannot be written.
     */
    public static function archiveStep(array &$state, float $deadline, float $byteBudget, int $fileBudget = self::FILES_PER_BATCH): bool {
        if (!class_exists('ZipArchive')) {
            throw new \RuntimeException(esc_html__('The PHP zip extension (ZipArchive) is required. Ask your host to enable it.', 'slice-backup'));
        }

        $before = $state;
        $queued = array();
        $zip    = new \ZipArchive();
        $flags  = empty($state['started']) ? \ZipArchive::CREATE | \ZipArchive::OVERWRITE : 0;
        if ($zip->open((string) $state['archive'], $flags) !== true) {
            throw new \RuntimeException(esc_html__('Could not open the bundle file for writing. Check free disk space and folder permissions.', 'slice-backup'));
        }

        if (empty($state['started'])) {
            $zip->addFromString('bundle.json', (string) wp_json_encode($state['manifest'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            if (!empty($state['sql']) && is_file((string) $state['sql'])) {
                $zip->addFile((string) $state['sql'], 'database.sql');
            }
            $state['started'] = true;
        }

        $list = fopen((string) $state['list'], 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        if (!$list) {
            $zip->close();
            throw new \RuntimeException(esc_html__('The file list for the bundle is missing.', 'slice-backup'));
        }
        fseek($list, (int) $state['pos']);

        $batchFiles = 0;
        $batchBytes = 0.0;
        $eof        = false;
        while (true) {
            if ($batchFiles > 0 && ($batchFiles >= $fileBudget || $batchBytes >= $byteBudget || microtime(true) >= $deadline)) {
                break;
            }
            $line = fgets($list);
            if ($line === false) {
                $eof = true;
                break;
            }
            $state['pos'] = ftell($list);
            $parts        = explode("\t", rtrim($line, "\n"));

            if ($parts[0] === 'D' && isset($parts[1])) {
                $zip->addEmptyDir($parts[1]);
            } elseif ($parts[0] === 'F' && isset($parts[1], $parts[2]) && is_readable($parts[2])) {
                if ($zip->addFile($parts[2], $parts[1])) {
                    $queued[] = $parts[2];
                    $extension = strtolower(pathinfo($parts[1], PATHINFO_EXTENSION));
                    if (in_array($extension, self::STORE_EXTENSIONS, true) && method_exists($zip, 'setCompressionName')) {
                        $zip->setCompressionName($parts[1], \ZipArchive::CM_STORE);
                    }
                    $size        = (float) @filesize($parts[2]); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                    $batchBytes += $size;
                    $batchFiles++;
                    $state['added']++;
                    $state['addedBytes'] += $size;
                } else {
                    self::missed($state, $parts[1]);
                }
            } elseif ($parts[0] === 'F' && isset($parts[1])) {
                self::missed($state, $parts[1]); // Gone or unreadable since it was listed.
            }
        }
        fclose($list); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        unset($state['retries']);

        if (!@$zip->close()) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            // A file deleted while it waited to be written (a cache file, say): do the batch again,
            // which now leaves it out.
            foreach ($queued as $path) {
                clearstatcache(true, $path);
                if (!is_readable($path) && (int) ($before['retries'] ?? 0) < self::MAX_RETRIES) {
                    $state            = $before;
                    $state['retries'] = (int) ($before['retries'] ?? 0) + 1;
                    return false;
                }
            }
            throw new \RuntimeException(esc_html__('Could not write to the bundle. The disk may be full.', 'slice-backup'));
        }

        return $eof;
    }
}
