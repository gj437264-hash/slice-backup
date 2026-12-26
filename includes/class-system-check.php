<?php
/**
 * Real server diagnostics and size estimates.
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

// Diagnostics read live server values (max_allowed_packet, table sizes); caching them would be wrong.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Environment checks shown on the System tab.
 */
final class SystemCheck {
    private const PROBE_TRANSIENT = 'slice_backup_web_probe';

    /**
     * @return array<int, array{id: string, label: string, value: string, status: string, help: string}>
     */
    public static function run(): array {
        global $wpdb;

        $rows = array();

        $php       = PHP_VERSION;
        $phpStatus = version_compare($php, SLICE_BACKUP_MIN_PHP, '<') ? 'fail' : 'ok';
        $rows[]    = self::row(
            'php',
            __('PHP version', 'slice-backup'),
            $php,
            $phpStatus,
            $phpStatus === 'fail' ? __('This PHP version is too old for Slice Backup. Ask your host for the PHP version named in the plugin requirements, or a newer one.', 'slice-backup') : ''
        );

        $rows[] = self::row('wp', __('WordPress version', 'slice-backup'), get_bloginfo('version'), version_compare(get_bloginfo('version'), SLICE_BACKUP_MIN_WP, '<') ? 'fail' : 'ok');

        $zip    = class_exists('ZipArchive');
        $rows[] = self::row(
            'zip',
            __('PHP zip extension', 'slice-backup'),
            $zip ? __('Enabled', 'slice-backup') : __('Missing', 'slice-backup'),
            $zip ? 'ok' : 'fail',
            $zip ? '' : __('Required to create and restore bundles. Ask your host to enable the "zip" PHP extension.', 'slice-backup')
        );

        $crypto = Crypto::available();
        $rows[] = self::row(
            'openssl',
            __('Encryption (OpenSSL AES-256-GCM)', 'slice-backup'),
            $crypto ? __('Available', 'slice-backup') : __('Missing', 'slice-backup'),
            $crypto ? 'ok' : 'warn',
            $crypto ? '' : __('Encrypted bundles and stored cloud keys need the PHP OpenSSL extension.', 'slice-backup')
        );

        $sockets = function_exists('fsockopen') && strpos((string) ini_get('disable_functions'), 'fsockopen') === false;
        $rows[]  = self::row(
            'sftp',
            __('SFTP support', 'slice-backup'),
            $sockets ? __('Available (bundled phpseclib)', 'slice-backup') : __('Unavailable', 'slice-backup'),
            $sockets ? 'ok' : 'warn',
            $sockets
                ? (extension_loaded('gmp') || extension_loaded('openssl') ? '' : __('Works, but the PHP gmp or openssl extension would make connections faster.', 'slice-backup'))
                : __('The host disabled fsockopen(), so this server cannot open SFTP connections.', 'slice-backup')
        );

        $cronDisabled = defined('DISABLE_WP_CRON') && DISABLE_WP_CRON;
        $next         = Scheduler::nextRun();
        $overdue      = $next !== null && $next < time() - HOUR_IN_SECONDS;
        $cronValue    = $cronDisabled ? __('Disabled in wp-config.php (needs a server cron job)', 'slice-backup') : __('Enabled', 'slice-backup');
        if ($next !== null) {
            $cronValue .= ' · ' . sprintf(
                /* translators: %s: date and time. */
                __('next backup %s', 'slice-backup'),
                wp_date((string) get_option('date_format') . ' ' . (string) get_option('time_format'), $next)
            );
        }
        $rows[] = self::row(
            'cron',
            __('WP-Cron (scheduled backups)', 'slice-backup'),
            $cronValue,
            $overdue ? 'fail' : ($cronDisabled ? 'warn' : 'ok'),
            $overdue
                ? __('A scheduled backup is more than an hour late, so WP-Cron is not running. Add a server cron job that calls wp-cron.php every 5 minutes.', 'slice-backup')
                : __('WP-Cron runs when people visit the site. On low-traffic sites, add a server cron job that calls wp-cron.php every 5 minutes so schedules run on time.', 'slice-backup')
        );

        $tokenizer = function_exists('token_get_all');
        $rows[]    = self::row(
            'tokenizer',
            __('PHP tokenizer extension', 'slice-backup'),
            $tokenizer ? __('Enabled', 'slice-backup') : __('Missing', 'slice-backup'),
            $tokenizer ? 'ok' : 'warn',
            $tokenizer ? '' : __('Without it, the PHP 8 code check during restore is skipped.', 'slice-backup')
        );

        try {
            $dir      = Storage::dir();
            $writable = wp_is_writable($dir);
            $rows[]   = self::row(
                'storage',
                __('Backup folder', 'slice-backup'),
                self::relativePath($dir),
                $writable ? 'ok' : 'fail',
                $writable ? '' : __('The folder is not writable. Fix its permissions so bundles can be saved.', 'slice-backup')
            );

            $others = Storage::otherSitesFolders();
            if ($others > 0) {
                $rows[] = self::row(
                    'storage_shared',
                    __('Shared backup location', 'slice-backup'),
                    sprintf(
                        /* translators: %d: number of folders. */
                        _n('%d other backup folder, not used by this site', '%d other backup folders, not used by this site', $others, 'slice-backup'),
                        $others
                    ),
                    // With no backup of its own, "other folder" may well be where this site's backups are.
                    glob($dir . '/*.{zip,slicebk}', GLOB_BRACE) ? 'ok' : 'warn',
                    __('They belong to other sites that use the same SLICE_BACKUP_DIR, or to this site from before it moved. Each site keeps its own folder and never opens another one.', 'slice-backup')
                );
            }

            $left = Storage::leftBehind();
            if (Storage::customParentIgnored()) {
                $rows[] = self::row('storage_dir', __('SLICE_BACKUP_DIR', 'slice-backup'), __('Not used', 'slice-backup'), 'warn', __('The folder set in wp-config.php does not exist, is not a full path, or PHP may not open it, so backups are still kept in the uploads folder. Create the folder or correct the path.', 'slice-backup'));
            } elseif ($left > 0) {
                $rows[] = self::row(
                    'storage_dir',
                    __('SLICE_BACKUP_DIR', 'slice-backup'),
                    sprintf(
                        /* translators: %d: number of backups. */
                        _n('%d backup is still in the old folder', '%d backups are still in the old folder', $left, 'slice-backup'),
                        $left
                    ),
                    'warn',
                    sprintf(
                        /* translators: %s: folder. */
                        __('New backups go to the new folder, but the server could not move the old ones. Move the files from %s into the backup folder shown above, or delete them.', 'slice-backup'),
                        self::relativePath(Storage::defaultRoot())
                    )
                );
            }

            $free = function_exists('disk_free_space') ? @disk_free_space($dir) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            if ($free !== false) {
                $rows[] = self::row(
                    'disk',
                    __('Free disk space', 'slice-backup'),
                    size_format((float) $free, 1),
                    $free < GB_IN_BYTES ? 'warn' : 'ok',
                    $free < GB_IN_BYTES ? __('A restore needs room for the bundle plus its extracted contents (about twice the bundle size).', 'slice-backup') : ''
                );
            }
        } catch (\Throwable $e) {
            $rows[] = self::row('storage', __('Backup folder', 'slice-backup'), __('Unavailable', 'slice-backup'), 'fail', Plugin::errorText($e));
        }

        $memory      = (string) ini_get('memory_limit');
        $memoryBytes = $memory === '-1' ? PHP_INT_MAX : wp_convert_hr_to_bytes($memory);
        $rows[]      = self::row(
            'memory',
            __('PHP memory limit', 'slice-backup'),
            $memory === '-1' ? __('Unlimited', 'slice-backup') : $memory,
            $memoryBytes < 128 * MB_IN_BYTES ? 'warn' : 'ok',
            $memoryBytes < 128 * MB_IN_BYTES ? __('128 MB or more is recommended.', 'slice-backup') : ''
        );

        $time   = (int) ini_get('max_execution_time');
        $rows[] = self::row(
            'time',
            __('Max execution time', 'slice-backup'),
            $time === 0 ? __('Unlimited', 'slice-backup') : sprintf(
                /* translators: %d: seconds. */
                _n('%d second', '%d seconds', $time, 'slice-backup'),
                $time
            ),
            'ok',
            sprintf(
                /* translators: %d: seconds. */
                __('Backups and restores run in steps of %d seconds each and resume automatically, so server and proxy time limits do not stop them.', 'slice-backup'),
                (int) Plugin::settings()['step_seconds']
            )
        );

        $rows[] = self::row(
            'upload',
            __('Upload limit per request', 'slice-backup'),
            size_format(wp_max_upload_size()),
            'info',
            __('Bundles of any size are uploaded in smaller pieces, so this limit does not cap the bundle size.', 'slice-backup')
        );

        $packet = (int) $wpdb->get_var('SELECT @@max_allowed_packet');
        if ($packet > 0) {
            $rows[] = self::row(
                'packet',
                __('MySQL max_allowed_packet', 'slice-backup'),
                size_format($packet),
                $packet < 2 * MB_IN_BYTES ? 'warn' : 'ok',
                $packet < 2 * MB_IN_BYTES ? __('Very large single values (for example big serialized options) may fail to import.', 'slice-backup') : ''
            );
        }

        $rows[] = self::row('db', __('Database server', 'slice-backup'), (string) $wpdb->db_server_info(), 'info');

        $rows[] = self::row(
            'multisite',
            __('Multisite', 'slice-backup'),
            is_multisite()
                ? sprintf(
                    /* translators: %d: number of sites. */
                    _n('Network with %d site', 'Network with %d sites', (int) get_blog_count(), 'slice-backup'),
                    (int) get_blog_count()
                )
                : __('Single site', 'slice-backup'),
            'info'
        );

        return $rows;
    }

    /**
     * Tries to download a test file from the backup folder over HTTP. If that works,
     * backups are publicly downloadable (typical on Nginx, which ignores .htaccess).
     *
     * @return array{id: string, label: string, value: string, status: string, help: string}
     */
    public static function webAccessProbe(bool $force = false): array {
        $label  = __('Backups hidden from the web', 'slice-backup');
        $cached = get_site_transient(self::PROBE_TRANSIENT);
        if (!$force && is_array($cached) && ($cached['status'] ?? '') !== 'fail') { // A failure is tested again, so a fix shows at once.
            return $cached;
        }

        try {
            $dir = Storage::dir();
        } catch (\Throwable $e) {
            return self::row('probe', $label, __('Unknown', 'slice-backup'), 'warn', Plugin::errorText($e));
        }

        if (Storage::url() === '') {
            $row = self::row('probe', $label, __('Yes, outside the WordPress folder', 'slice-backup'), 'ok');
            set_site_transient(self::PROBE_TRANSIENT, $row, 12 * HOUR_IN_SECONDS);
            return $row;
        }

        $name  = 'probe-' . strtolower(wp_generate_password(16, false)) . '.txt';
        $token = wp_generate_password(24, false);
        file_put_contents($dir . '/' . $name, $token); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writes a throw-away probe file to test whether the backup folder is reachable from the web.

        $response = wp_remote_get(
            Storage::url() . '/' . $name,
            array(
                'timeout'     => 8,
                'redirection' => 0,
                'sslverify'   => (bool) apply_filters('https_local_ssl_verify', false), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter.
            )
        );
        wp_delete_file($dir . '/' . $name);

        if (is_wp_error($response)) {
            $row = self::row(
                'probe',
                $label,
                __('Could not test', 'slice-backup'),
                'warn',
                __('The server could not make a request to itself. Check manually that files in the backup folder cannot be opened in a browser.', 'slice-backup')
            );
        } elseif (!in_array((int) wp_remote_retrieve_response_code($response), array(200, 401, 403, 404, 410), true)) {
            // A redirect, a rate limit or a server error says nothing about whether the file is protected.
            $row = self::row(
                'probe',
                $label,
                __('Could not test', 'slice-backup'),
                'warn',
                __('The test request got an unexpected answer. Check manually that files in the backup folder cannot be opened in a browser.', 'slice-backup')
            );
        } elseif ((int) wp_remote_retrieve_response_code($response) === 200 && trim((string) wp_remote_retrieve_body($response)) === $token) {
            $row = self::row(
                'probe',
                $label,
                __('No - publicly reachable', 'slice-backup'),
                'fail',
                sprintf(
                    /* translators: %s: Nginx config snippet. */
                    __('Your web server ignores the .htaccess protection (common with Nginx). Backups sit in a folder with a random name, but anyone who learns the address of a backup could download it. Ask your host to add the rule below, set SLICE_BACKUP_DIR in wp-config.php to a folder outside the website, or turn on encryption. Rule: %s', 'slice-backup'),
                    'location ^~ ' . preg_replace('#/[a-f0-9]{32}$#', '', (string) wp_parse_url(Storage::url(), PHP_URL_PATH)) . '/ { deny all; }'
                )
            );
        } else {
            $row = self::row('probe', $label, __('Yes', 'slice-backup'), 'ok');
        }

        set_site_transient(self::PROBE_TRANSIENT, $row, 12 * HOUR_IN_SECONDS);
        return $row;
    }

    /**
     * What the last test of the backup folder found: true when backups could be downloaded by anyone
     * who has their address. Never starts a test itself.
     */
    public static function isExposed(): bool {
        $row = get_site_transient(self::PROBE_TRANSIENT);
        return is_array($row) && ($row['status'] ?? '') === 'fail';
    }

    /**
     * Approximate size of each component. Stops counting files after a time budget.
     *
     * @return array<string, array{bytes: float, partial: bool}>
     */
    public static function estimateSizes(): array {
        global $wpdb;

        $deadline = microtime(true) + 8.0;
        $sizes    = array();

        $db             = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT SUM(data_length + index_length) FROM information_schema.TABLES WHERE table_schema = %s AND table_name LIKE %s',
                DB_NAME,
                $wpdb->esc_like((string) $wpdb->base_prefix) . '%'
            )
        );
        $sizes['db'] = array('bytes' => (float) $db, 'partial' => false);

        $uploads = wp_upload_dir(null, false);
        $storage = '';
        try {
            Storage::dir();
            $storage = Storage::root();
        } catch (\Throwable $e) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
            // Nothing to exclude.
        }

        $dirs = array(
            'uploads'    => array(array((string) $uploads['basedir']), array($storage, Storage::defaultRoot())),
            'plugins'    => array(array(WP_PLUGIN_DIR), array(untrailingslashit(SLICE_BACKUP_PATH))),
            'themes'     => array(array(get_theme_root()), array()),
            'mu_plugins' => array(array(WPMU_PLUGIN_DIR), array()),
            'languages'  => array(array(WP_LANG_DIR), array()),
            'wp_core'    => array(array(ABSPATH . 'wp-admin', ABSPATH . WPINC), array()),
        );

        foreach ($dirs as $key => $spec) {
            $bytes   = 0.0;
            $partial = false;
            foreach ($spec[0] as $path) {
                $result   = self::directorySize((string) $path, $spec[1], $deadline);
                $bytes   += $result['bytes'];
                $partial  = $partial || $result['partial'];
            }
            $sizes[$key] = array('bytes' => $bytes, 'partial' => $partial);
        }

        $root = 0.0;
        foreach ((array) scandir(ABSPATH) as $file) {
            if (is_string($file) && preg_match(StreamingArchiver::ROOT_FILES_PATTERN, $file) && is_file(ABSPATH . $file)) {
                $root += (float) filesize(ABSPATH . $file);
            }
        }
        $sizes['root_files'] = array('bytes' => $root, 'partial' => false);

        return $sizes;
    }

    /**
     * @param string[] $exclude
     * @return array{bytes: float, partial: bool}
     */
    private static function directorySize(string $dir, array $exclude, float $deadline): array {
        $dir = rtrim(wp_normalize_path($dir), '/');
        if (!is_dir($dir)) {
            return array('bytes' => 0.0, 'partial' => false);
        }

        $exclude = array_filter(
            array_map(
                static function (string $path): string {
                    return rtrim(wp_normalize_path($path), '/');
                },
                $exclude
            )
        );

        $bytes = 0.0;
        $count = 0;
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveCallbackFilterIterator(
                    new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                    static function (\SplFileInfo $current) use ($exclude): bool {
                        $path = wp_normalize_path($current->getPathname());
                        if ($current->isDir() && RestoreRollback::isHelperDir($current->getFilename())) {
                            return false; // Left out of backups, so left out of the size estimate.
                        }
                        foreach ($exclude as $ex) {
                            if ($path === $ex || strpos($path, $ex . '/') === 0) {
                                return false;
                            }
                        }
                        return true;
                    }
                ),
                \RecursiveIteratorIterator::LEAVES_ONLY,
                \RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            foreach ($iterator as $file) {
                if ($file->isFile()) {
                    $bytes += (float) $file->getSize();
                }
                if (++$count % 1000 === 0 && microtime(true) > $deadline) {
                    return array('bytes' => $bytes, 'partial' => true);
                }
            }
        } catch (\Throwable $e) {
            return array('bytes' => $bytes, 'partial' => true);
        }

        return array('bytes' => $bytes, 'partial' => false);
    }

    private static function relativePath(string $path): string {
        $abs = wp_normalize_path(ABSPATH);
        return strpos($path, $abs) === 0 ? '/' . ltrim(substr($path, strlen($abs)), '/') : $path;
    }

    /**
     * @return array{id: string, label: string, value: string, status: string, help: string}
     */
    private static function row(string $id, string $label, string $value, string $status, string $help = ''): array {
        return array(
            'id'     => $id,
            'label'  => $label,
            'value'  => $value,
            'status' => $status,
            'help'   => $help,
        );
    }
}
