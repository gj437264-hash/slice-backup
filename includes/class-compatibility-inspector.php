<?php
/**
 * Safe extraction plus a plugin/theme compatibility check for the destination server.
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

// After a restore, the active plugin lists of the just-imported tables must be edited
// directly (the object cache still holds the old site's values). Identifiers use %i.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Extracts archives defensively and finds plugins/themes that would crash on this PHP version.
 *
 * Severity model:
 *  - conflict: would stop the site from loading (requires a newer PHP, or uses syntax that
 *    PHP 8 refuses to compile). Only reported, unless the user chose the opt-in protection on
 *    the restore screen: then restored plugins are deactivated and an affected active theme
 *    is replaced by one that is already installed.
 *  - warning:  calls a function removed in PHP 8 (each(), create_function()). Only the code
 *    path that calls it fails, so it is reported but left active.
 */
class CompatibilityInspector {
    /** A bundle with more entries than this is refused before anything is written. */
    private const MAX_ENTRIES           = 2000000;
    /** Free space that must remain after unpacking. */
    private const DISK_MARGIN_BYTES     = 67108864;
    private const MAX_FILES_PER_PACKAGE = 800;
    private const MAX_FILE_BYTES        = 1572864;
    private const TIME_BUDGET_SECONDS   = 25;
    private const SKIP_DIRS             = array('node_modules', 'tests', 'test', '.git', '.github', 'bower_components');

    /** @var float */
    private $deadline = 0.0;

    /**
     * Receives (level, message, context, followUp) for every action this class takes.
     *
     * @var callable|null
     */
    private $logger = null;

    public function setLogger(?callable $logger): void {
        $this->logger = $logger;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function log(string $level, string $message, array $context = array(), string $followUp = ''): void {
        if ($this->logger !== null) {
            ($this->logger)($level, $message, $context, $followUp);
        }
    }

    /**
     * Extracts every entry, skipping (and reporting) unreadable ones instead of aborting.
     * Aborts before writing anything if any entry tries to escape the target folder.
     *
     * @return array{success: bool, corrupted_skipped: string[]}
     * @throws \RuntimeException When the archive contains a path traversal entry.
     */
    public function resilientExtract(\ZipArchive $zip, string $targetDir): array {
        $targetDir = rtrim(wp_normalize_path($targetDir), '/');
        wp_mkdir_p($targetDir);

        $count = $zip->numFiles;
        for ($i = 0; $i < $count; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name === false) {
                continue;
            }
            try {
                SecuritySanitizer::assertPathInJail($name, $targetDir);
            } catch (\Throwable $e) {
                throw new \RuntimeException(
                    esc_html(/* translators: %s: archive entry name. */
                    sprintf(__('Unsafe archive: the entry "%s" points outside the extraction folder. Restore stopped.', 'slice-backup'), $name))
                );
            }
        }

        $skipped = array();
        for ($i = 0; $i < $count; $i++) {
            if ($i % 200 === 0 && function_exists('set_time_limit')) {
                @set_time_limit(0); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- long-running step; each step is still time-budgeted.
            }

            $name = $zip->getNameIndex($i);
            if ($name === false) {
                $skipped[] = sprintf('#%d', $i);
                continue;
            }

            $path = SecuritySanitizer::assertPathInJail($name, $targetDir);
            if (substr($name, -1) === '/') {
                wp_mkdir_p($path);
                continue;
            }
            wp_mkdir_p(dirname($path));

            $in = $zip->getStream($name);
            if (!$in) {
                $skipped[] = $name;
                continue;
            }
            $out = fopen($path, 'wb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
            if (!$out) {
                fclose($in); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                $skipped[] = $name;
                continue;
            }

            $ok = true;
            while (!feof($in)) {
                $chunk = fread($in, 1048576); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
                if ($chunk === false) {
                    $ok = false;
                    break;
                }
                if ($chunk !== '' && fwrite($out, $chunk) === false) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
                    fclose($in);  // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                    fclose($out); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                    throw new \RuntimeException(esc_html__('Extraction failed while writing to disk. The disk may be full.', 'slice-backup'));
                }
            }
            fclose($in);  // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            fclose($out); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

            if (!$ok) {
                wp_delete_file($path);
                $skipped[] = $name;
            }
        }

        return array(
            'success'           => true,
            'corrupted_skipped' => $skipped,
        );
    }

    /**
     * Refuses to unpack when the sizes the archive declares do not fit in the free disk space
     * (with a margin), or exceed the optional limit set with the slice_backup_max_unpacked_bytes filter.
     *
     * @throws \RuntimeException When the bundle would not fit.
     */
    public static function assertRoomToUnpack(float $declaredBytes, string $targetDir): void {
        $limit = (float) apply_filters('slice_backup_max_unpacked_bytes', 0);
        if ($limit > 0 && $declaredBytes > $limit) {
            throw new \RuntimeException(esc_html__('The unpacked bundle would be larger than the limit set for this site, so it was not unpacked.', 'slice-backup'));
        }
        $free = function_exists('disk_free_space') ? @disk_free_space($targetDir) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Not available on every host; the check is skipped then.
        if ($free !== false && $declaredBytes + self::DISK_MARGIN_BYTES > (float) $free) {
            throw new \RuntimeException(
                esc_html(sprintf(
                    /* translators: 1: size needed, 2: free space. */
                    __('There is not enough free disk space to unpack this bundle. It needs about %1$s and %2$s is free. Nothing on the live site was changed.', 'slice-backup'),
                    size_format($declaredBytes, 1),
                    size_format((float) $free, 1)
                ))
            );
        }
    }

    /**
     * Resumable extraction. Validates every entry name on the first call, then extracts
     * entries until the deadline. Returns true when finished.
     *
     * @param array<string, mixed> $state
     * @throws \RuntimeException On unsafe archives or disk errors.
     */
    public function extractStep(string $zipPath, string $targetDir, array &$state, float $deadline): bool {
        $zip  = new \ZipArchive();
        $code = $zip->open($zipPath);
        if ($code !== true) {
            throw new \RuntimeException(
                esc_html(/* translators: %s: zip error code. */
                sprintf(__('Could not open the bundle (zip error %s). The file may be incomplete or is not a zip archive.', 'slice-backup'), (string) $code))
            );
        }

        $targetDir = rtrim(wp_normalize_path($targetDir), '/');
        $count     = $zip->numFiles;

        try {
            if (empty($state['validated'])) {
                wp_mkdir_p($targetDir);
                if ($count > self::MAX_ENTRIES) {
                    throw new \RuntimeException(esc_html__('This bundle holds an unreasonable number of files, so it was not unpacked.', 'slice-backup'));
                }
                $declared = 0.0;
                for ($i = 0; $i < $count; $i++) {
                    $name = $zip->getNameIndex($i);
                    if ($name === false) {
                        continue;
                    }
                    try {
                        SecuritySanitizer::assertPathInJail($name, $targetDir);
                    } catch (\Throwable $e) {
                        throw new \RuntimeException(
                            esc_html(/* translators: %s: archive entry name. */
                            sprintf(__('Unsafe archive: the entry "%s" points outside the extraction folder. Restore stopped.', 'slice-backup'), $name))
                        );
                    }
                    $stat      = $zip->statIndex($i);
                    $declared += is_array($stat) ? (float) $stat['size'] : 0.0;
                }
                self::assertRoomToUnpack($declared, $targetDir);
                $state = array('validated' => true, 'index' => 0, 'total' => $count, 'skipped' => array());
            }

            $first = true;
            while ((int) $state['index'] < $count && ($first || microtime(true) < $deadline)) {
                $first = false;
                $i     = (int) $state['index'];
                $state['index'] = $i + 1;

                $name = $zip->getNameIndex($i);
                if ($name === false) {
                    $state['skipped'][] = sprintf('#%d', $i);
                    continue;
                }
                $path = SecuritySanitizer::assertPathInJail($name, $targetDir);
                if (substr($name, -1) === '/') {
                    wp_mkdir_p($path);
                    continue;
                }
                wp_mkdir_p(dirname($path));

                $stat     = $zip->statIndex($i);
                $declared = is_array($stat) ? (float) $stat['size'] : 0.0;
                $written  = 0.0;
                $in = $zip->getStream($name);
                $out = $in ? fopen($path, 'wb') : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
                if (!$in || !$out) {
                    if ($in) {
                        fclose($in); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                    }
                    $state['skipped'][] = $name;
                    continue;
                }

                $ok = true;
                while (!feof($in)) {
                    $chunk = fread($in, 1048576); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
                    if ($chunk === false) {
                        $ok = false;
                        break;
                    }
                    if ($chunk !== '' && fwrite($out, $chunk) === false) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
                        fclose($in);  // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                        fclose($out); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                        throw new \RuntimeException(esc_html__('Extraction failed while writing to disk. The disk may be full.', 'slice-backup'));
                    }
                    $written += strlen($chunk);
                    if ($written > $declared) {
                        // The entry is larger than the archive says it is: stop before it fills the disk.
                        fclose($in);  // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                        fclose($out); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                        wp_delete_file($path);
                        throw new \RuntimeException(esc_html__('An entry in the bundle is larger than the archive says. The bundle is damaged or unsafe, so the restore stopped.', 'slice-backup'));
                    }
                }
                fclose($in);  // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                fclose($out); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                if (!$ok) {
                    wp_delete_file($path);
                    $state['skipped'][] = $name;
                }
            }
        } finally {
            $zip->close();
        }

        return (int) $state['index'] >= $count;
    }

    /**
     * Audits the extracted plugins and themes against this server's PHP and WordPress versions.
     *
     * @param array<string, mixed> $manifest
     * @param array<string, bool>  $scope    Which components will be restored: plugins, themes.
     * @return array<string, mixed>
     */
    public function inspectCompatibility(string $extractDir, array $manifest, array $scope): array {
        $this->deadline = microtime(true) + self::TIME_BUDGET_SECONDS;

        $sourcePhp = isset($manifest['php_version']) ? (string) $manifest['php_version'] : '';
        $targetPhp = PHP_VERSION;
        $items     = array();

        if (!empty($scope['plugins']) && is_dir($extractDir . '/plugins')) {
            foreach ($this->subdirectories($extractDir . '/plugins') as $slug) {
                $item = $this->auditPlugin($slug, $extractDir . '/plugins/' . $slug, $targetPhp);
                if ($item !== null) {
                    $items[] = $item;
                }
            }
        }

        if (!empty($scope['themes']) && is_dir($extractDir . '/themes')) {
            foreach ($this->subdirectories($extractDir . '/themes') as $slug) {
                $items[] = $this->auditTheme($slug, $extractDir . '/themes/' . $slug, $targetPhp);
            }
        }

        $summary = array(
            'totalInspected'  => count($items),
            'compatibleCount' => 0,
            'warningCount'    => 0,
            'conflictCount'   => 0,
        );
        foreach ($items as $item) {
            $summary[$item['status'] . 'Count']++;
        }

        // Show problems first.
        $order = array('conflict' => 0, 'warning' => 1, 'compatible' => 2);
        usort(
            $items,
            static function (array $a, array $b) use ($order): int {
                return ($order[$a['status']] <=> $order[$b['status']]) ?: strcasecmp($a['name'], $b['name']);
            }
        );

        $sourceMajor = (int) $sourcePhp;
        $targetMajor = (int) $targetPhp;

        return array(
            'sourcePhp'       => $sourcePhp !== '' ? $sourcePhp : __('Unknown', 'slice-backup'),
            'targetPhp'       => $targetPhp,
            'isMajorPhpShift' => $sourcePhp !== '' && $sourceMajor < 8 && $targetMajor >= 8,
            'timedOut'        => microtime(true) > $this->deadline,
            'summary'         => $summary,
            'items'           => $items,
        );
    }

    /**
     * Applies the user's choice about restored plugins and themes that cannot run on this server.
     *
     * With $optIn false (the default on the restore screen) nothing is changed: every conflict
     * stays as restored, and the report says so. With $optIn true, restored plugins that cannot
     * run here are deactivated with deactivate_plugins(), and an active theme that cannot run is
     * replaced by a theme that is already installed. Must run after the database import so it
     * acts on the imported settings.
     *
     * @param array<string, mixed> $report Updated in place with the action taken per item.
     */
    public function applyShield(array &$report, bool $optIn): void {
        $report['shieldApplied'] = $optIn;
        if (empty($report['items'])) {
            return;
        }

        $plugins = array();
        $themes  = array();
        foreach ($report['items'] as $index => $item) {
            if ($item['status'] !== 'conflict') {
                continue;
            }
            if ($item['type'] === 'plugin') {
                $plugins[$item['slug']] = $index;
            } else {
                $themes[$item['slug']] = $index;
            }
        }

        if (!$optIn) {
            foreach ($plugins as $index) {
                $report['items'][$index]['actionTaken'] = __('Not changed. If this plugin is active and causes a fatal error, WordPress recovery mode pauses it; update or deactivate it from the Plugins screen.', 'slice-backup');
            }
            foreach ($themes as $index) {
                $report['items'][$index]['actionTaken'] = __('Not changed. If this theme is active and causes a fatal error, WordPress recovery mode pauses it; update it or activate another theme from Appearance > Themes.', 'slice-backup');
            }
            return;
        }

        if (!empty($plugins)) {
            $deactivated = $this->deactivatePlugins(array_keys($plugins));
            foreach ($plugins as $slug => $index) {
                if (in_array($slug, $deactivated, true)) {
                    $report['items'][$index]['actionTaken'] = __('Deactivated so the site can load. Its files and settings were restored unchanged.', 'slice-backup');
                } else {
                    $report['items'][$index]['actionTaken'] = __('Restored. It was not active, so nothing was changed.', 'slice-backup');
                }
            }
        }

        if (!empty($themes)) {
            wp_cache_delete('alloptions', 'options');
            $active   = array((string) get_option('stylesheet'), (string) get_option('template'));
            $affected = array_intersect($active, array_keys($themes));

            $fallback = null;
            if (!empty($affected)) {
                // Only a theme that is already installed is used; nothing is downloaded.
                $fallback = $this->fallbackTheme(array_keys($themes));
                if ($fallback !== null) {
                    switch_theme($fallback);
                    $this->log(
                        RestoreLog::ACTION,
                        sprintf(
                            /* translators: 1: comma-separated list of theme folder names, 2: theme now active. */
                            __('The active theme (%1$s) is not compatible with this server, so "%2$s" was activated instead.', 'slice-backup'),
                            implode(', ', $affected),
                            $fallback
                        ),
                        array(),
                        __('Update the original theme to a version that supports this server, then switch back to it from Appearance > Themes.', 'slice-backup')
                    );
                }
            }

            foreach ($themes as $slug => $index) {
                if (!in_array($slug, $affected, true)) {
                    $report['items'][$index]['actionTaken'] = __('Restored. It is not the active theme, so nothing was changed.', 'slice-backup');
                } elseif ($fallback !== null) {
                    $report['items'][$index]['actionTaken'] = sprintf(
                        /* translators: %s: theme folder name. */
                        __('Was the active theme. Switched to "%s" so the site can load.', 'slice-backup'),
                        $fallback
                    );
                } else {
                    $report['items'][$index]['actionTaken'] = __('Active theme, but no other compatible theme is installed, so nothing was changed. Install a compatible theme and activate it.', 'slice-backup');
                    $this->log(
                        RestoreLog::ERROR,
                        __('The active theme is not compatible with this server, and no other compatible theme is installed.', 'slice-backup'),
                        array('slug' => $slug),
                        __('Install and activate a compatible theme from Appearance > Themes.', 'slice-backup')
                    );
                }
            }
        }
    }

    /**
     * Must-use plugins cannot be deactivated, so one that fails on this server's PHP would
     * break every request. Returns the top-level entries (files or folders) of a staged
     * must-use plugins folder that would fail, with the reason.
     *
     * @return array<string, string> Entry name => issue.
     */
    public function muPluginConflicts(string $dir): array {
        if (!is_dir($dir) || version_compare(PHP_VERSION, '8.0.0', '<')) {
            return array();
        }
        $this->deadline = microtime(true) + self::TIME_BUDGET_SECONDS;
        $conflicts      = array();
        foreach ((array) scandir($dir) as $entry) {
            if (!is_string($entry) || $entry === '.' || $entry === '..') {
                continue;
            }
            $path    = $dir . '/' . $entry;
            $finding = null;
            if (is_dir($path)) {
                $finding = $this->scanDirectory($path);
            } elseif (strtolower(pathinfo($entry, PATHINFO_EXTENSION)) === 'php' && filesize($path) <= self::MAX_FILE_BYTES) {
                $finding = $this->scanFile($path);
            }
            if ($finding !== null && $finding['severity'] === 'fatal') {
                $conflicts[$entry] = (string) $finding['issue'];
            }
        }
        return $conflicts;
    }

    /**
     * Folder names directly inside a directory (plugin or theme slugs).
     *
     * @return string[]
     */
    public function folderNames(string $dir): array {
        return $this->subdirectories($dir);
    }

    /**
     * Makes sure the site can boot after a restore that stopped early: deactivates the given
     * plugins, and moves off the active theme when it is one of the given (possibly
     * incomplete) themes or is missing on this server.
     *
     * @param string[] $pluginSlugs
     * @param string[] $themeSlugs     Themes that may be incomplete.
     * @param string[] $preferredThemes Themes to fall back to first (this server's own theme).
     * @return string[] Names of what was switched off.
     */
    public function safeBoot(array $pluginSlugs, array $themeSlugs, array $preferredThemes = array()): array {
        $off = empty($pluginSlugs) ? array() : $this->deactivatePlugins($pluginSlugs);

        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('template', 'options');
        wp_cache_delete('stylesheet', 'options');
        $root     = get_theme_root();
        $active   = array_unique(array((string) get_option('stylesheet'), (string) get_option('template')));
        $affected = array();
        foreach ($active as $theme) {
            if ($theme !== '' && (in_array($theme, $themeSlugs, true) || !is_dir($root . '/' . $theme))) {
                $affected[] = $theme;
            }
        }
        if (empty($affected)) {
            return array_values(array_unique($off));
        }

        $exclude  = array_values(array_unique(array_merge($themeSlugs, $affected)));
        $fallback = null;
        foreach ($preferredThemes as $candidate) {
            $candidate = (string) $candidate;
            if ($candidate !== '' && !in_array($candidate, $exclude, true) && is_file($root . '/' . $candidate . '/style.css')) {
                $fallback = $candidate;
                break;
            }
        }
        if ($fallback === null) {
            $fallback = $this->fallbackTheme($exclude);
        }
        if ($fallback !== null) {
            switch_theme($fallback);
            $this->log(
                RestoreLog::ACTION,
                sprintf(
                    /* translators: 1: comma-separated list of theme folder names, 2: theme now active. */
                    __('The active theme (%1$s) was not usable on this server, so "%2$s" was activated instead.', 'slice-backup'),
                    implode(', ', $affected),
                    $fallback
                ),
                array(),
                __('Restore or update the original theme, then switch back to it from Appearance > Themes.', 'slice-backup')
            );
            $off = array_merge($off, $affected);
        } else {
            $this->log(
                RestoreLog::ERROR,
                sprintf(
                    /* translators: %s: comma-separated list of theme folder names. */
                    __('The active theme (%s) is not usable on this server, and no fallback theme could be activated. The site has no active theme.', 'slice-backup'),
                    implode(', ', $affected)
                ),
                array(),
                __('Install and activate any theme from Appearance > Themes as soon as possible.', 'slice-backup')
            );
        }
        return array_values(array_unique($off));
    }

    /**
     * @return string[] Sub-folder names.
     */
    private function subdirectories(string $dir): array {
        $result = array();
        foreach ((array) scandir($dir) as $entry) {
            if (is_string($entry) && $entry !== '.' && $entry !== '..' && is_dir($dir . '/' . $entry)) {
                $result[] = $entry;
            }
        }
        return $result;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function auditPlugin(string $slug, string $dir, string $targetPhp): ?array {
        $main = $this->findMainPluginFile($dir, $slug);
        if ($main === null) {
            return null;
        }

        $headers = get_file_data(
            $main,
            array(
                'Name'        => 'Plugin Name',
                'RequiresPHP' => 'Requires PHP',
                'RequiresWP'  => 'Requires at least',
            )
        );
        $name = $headers['Name'] !== '' ? $headers['Name'] : $slug;

        return $this->evaluate('plugin', $slug, $name, basename($main), $dir, $headers, $targetPhp);
    }

    /**
     * @return array<string, mixed>
     */
    private function auditTheme(string $slug, string $dir, string $targetPhp): array {
        $headers = array('Name' => '', 'RequiresPHP' => '', 'RequiresWP' => '');
        if (is_readable($dir . '/style.css')) {
            $headers = get_file_data(
                $dir . '/style.css',
                array(
                    'Name'        => 'Theme Name',
                    'RequiresPHP' => 'Requires PHP',
                    'RequiresWP'  => 'Requires at least',
                )
            );
        }
        $name = $headers['Name'] !== '' ? $headers['Name'] : $slug;

        return $this->evaluate('theme', $slug, $name, 'style.css', $dir, $headers, $targetPhp);
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    private function evaluate(string $type, string $slug, string $name, string $file, string $dir, array $headers, string $targetPhp): array {
        $item = array(
            'name'           => $name,
            'slug'           => $slug,
            'type'           => $type,
            'status'         => 'compatible',
            'issue'          => __('No problems found.', 'slice-backup'),
            'recommendation' => '',
            'file'           => $file,
            'actionTaken'    => __('Restored.', 'slice-backup'),
        );

        $requiresPhp = trim((string) $headers['RequiresPHP']);
        if ($requiresPhp !== '' && version_compare($targetPhp, $requiresPhp, '<')) {
            $item['status']         = 'conflict';
            $item['issue']          = sprintf(
                /* translators: 1: required PHP version, 2: current PHP version. */
                __('Requires PHP %1$s or newer, but this server runs PHP %2$s.', 'slice-backup'),
                $requiresPhp,
                $targetPhp
            );
            $item['recommendation'] = sprintf(
                /* translators: %s: PHP version. */
                __('Upgrade the server to PHP %s, or install an older release of this package.', 'slice-backup'),
                $requiresPhp
            );
            return $item;
        }

        if (version_compare($targetPhp, '8.0.0', '>=')) {
            $finding = $this->scanDirectory($dir);
            if ($finding !== null) {
                $item['status']         = $finding['severity'] === 'fatal' ? 'conflict' : 'warning';
                $item['issue']          = $finding['issue'];
                $item['file']           = $finding['file'] . ($finding['line'] > 0 ? ':' . $finding['line'] : '');
                $item['recommendation'] = __('Update to a release that supports PHP 8, or ask the developer for a fix.', 'slice-backup');
                return $item;
            }
        }

        $requiresWp = trim((string) $headers['RequiresWP']);
        if ($requiresWp !== '' && version_compare(get_bloginfo('version'), $requiresWp, '<')) {
            $item['status']         = 'warning';
            $item['issue']          = sprintf(
                /* translators: %s: WordPress version. */
                __('Requires WordPress %s or newer.', 'slice-backup'),
                $requiresWp
            );
            $item['recommendation'] = __('Update WordPress on this site.', 'slice-backup');
        }

        return $item;
    }

    /**
     * Scans PHP files of one plugin/theme. Returns the most severe finding, or null.
     *
     * @return array{severity: string, issue: string, file: string, line: int}|null
     */
    private function scanDirectory(string $dir): ?array {
        $dir   = rtrim(wp_normalize_path($dir), '/');
        $skip  = self::SKIP_DIRS;
        $files = 0;
        $warn  = null;

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveCallbackFilterIterator(
                    new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                    static function (\SplFileInfo $current) use ($skip): bool {
                        return !($current->isDir() && in_array(strtolower($current->getFilename()), $skip, true));
                    }
                ),
                \RecursiveIteratorIterator::LEAVES_ONLY,
                \RecursiveIteratorIterator::CATCH_GET_CHILD
            );

            foreach ($iterator as $file) {
                if (microtime(true) > $this->deadline || $files >= self::MAX_FILES_PER_PACKAGE) {
                    break;
                }
                if (!$file->isFile() || strtolower($file->getExtension()) !== 'php' || $file->getSize() > self::MAX_FILE_BYTES) {
                    continue;
                }
                $files++;

                $finding = $this->scanFile($file->getPathname());
                if ($finding === null) {
                    continue;
                }
                $finding['file'] = ltrim(substr(wp_normalize_path($file->getPathname()), strlen($dir)), '/');
                if ($finding['severity'] === 'fatal') {
                    return $finding;
                }
                if ($warn === null) {
                    $warn = $finding;
                }
            }
        } catch (\Throwable $e) {
            return $warn;
        }

        return $warn;
    }

    /**
     * Uses PHP's own tokenizer, so comments, strings and inline JavaScript (for example
     * jQuery's $.each()) never cause false positives.
     *
     * @return array{severity: string, issue: string, file: string, line: int}|null
     */
    private function scanFile(string $path): ?array {
        $code = file_get_contents($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        if (!is_string($code) || $code === '') {
            return null;
        }

        // Cheap pre-filter before tokenizing.
        $maybeCurly = preg_match('/\$[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*\s*\{/', $code) === 1;
        $maybeCall  = stripos($code, 'create_function') !== false || preg_match('/\beach\s*\(/i', $code) === 1;
        if ((!$maybeCurly && !$maybeCall) || !function_exists('token_get_all')) {
            return null;
        }

        $tokens = @token_get_all($code); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        $ignore = array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT);
        $sig    = array();
        foreach ($tokens as $token) {
            if (is_array($token)) {
                if (!in_array($token[0], $ignore, true)) {
                    $sig[] = array($token[0], $token[1], (int) $token[2]);
                }
            } else {
                $sig[] = array(0, $token, 0);
            }
        }

        // Tokens that make "$var {" legal: property declarations and PHP 8.4 property hooks.
        $declarationPrev = self::tokenIds(array('T_PUBLIC', 'T_PROTECTED', 'T_PRIVATE', 'T_VAR', 'T_STATIC', 'T_READONLY', 'T_STRING', 'T_ARRAY', 'T_CALLABLE', 'T_NAME_QUALIFIED', 'T_NAME_FULLY_QUALIFIED', 'T_ABSTRACT', 'T_FINAL'));
        // Tokens before "each(" that mean it is not a call to the removed global function.
        $notGlobalCall = self::tokenIds(array('T_OBJECT_OPERATOR', 'T_NULLSAFE_OBJECT_OPERATOR', 'T_DOUBLE_COLON', 'T_FUNCTION', 'T_NEW', 'T_CONST', 'T_NS_SEPARATOR', 'T_USE'));

        $declared = array('each' => false, 'create_function' => false);
        $n        = count($sig);
        for ($i = 0; $i < $n - 1; $i++) {
            if ($sig[$i][0] === T_FUNCTION && $sig[$i + 1][0] === T_STRING) {
                $fn = strtolower($sig[$i + 1][1]);
                if (isset($declared[$fn])) {
                    $declared[$fn] = true;
                }
            }
        }

        $fqName  = defined('T_NAME_FULLY_QUALIFIED') ? constant('T_NAME_FULLY_QUALIFIED') : -1;
        $warning = null;

        for ($i = 0; $i < $n; $i++) {
            list($id, $text, $line) = $sig[$i];
            $next = $sig[$i + 1] ?? null;
            $prev = $sig[$i - 1] ?? null;

            if ($maybeCurly && $id === T_VARIABLE && $next !== null && $next[0] === 0 && $next[1] === '{') {
                if ($prev === null || (!in_array($prev[0], $declarationPrev, true) && $prev[1] !== '?')) {
                    return array(
                        'severity' => 'fatal',
                        'issue'    => sprintf(
                            /* translators: %s: PHP variable name. */
                            __('Uses the curly-brace offset syntax (%s{…}) that PHP 8 no longer accepts. The file cannot be loaded and would crash the site.', 'slice-backup'),
                            $text
                        ),
                        'file'     => '',
                        'line'     => $line,
                    );
                }
            }

            if ($warning === null && $maybeCall && ($id === T_STRING || $id === $fqName) && $next !== null && $next[1] === '(') {
                $fn = strtolower(ltrim($text, '\\'));
                if (isset($declared[$fn]) && !$declared[$fn]) {
                    if ($id === T_STRING && $prev !== null && in_array($prev[0], $notGlobalCall, true)) {
                        continue;
                    }
                    $warning = array(
                        'severity' => 'warning',
                        'issue'    => sprintf(
                            /* translators: %s: PHP function name. */
                            __('Calls %s(), which was removed in PHP 8. The feature that uses it will fail with an error.', 'slice-backup'),
                            $fn
                        ),
                        'file'     => '',
                        'line'     => $line,
                    );
                }
            }
        }

        return $warning;
    }

    /**
     * Maps token constant names to values, ignoring ones this PHP version does not define.
     *
     * @param string[] $names
     * @return int[]
     */
    private static function tokenIds(array $names): array {
        $ids = array();
        foreach ($names as $name) {
            if (defined($name)) {
                $ids[] = (int) constant($name);
            }
        }
        return $ids;
    }

    private function findMainPluginFile(string $dir, string $slug): ?string {
        $candidate = $dir . '/' . $slug . '.php';
        if (is_file($candidate) && $this->hasPluginHeader($candidate)) {
            return $candidate;
        }
        foreach ((array) scandir($dir) as $entry) {
            if (is_string($entry) && substr($entry, -4) === '.php' && $this->hasPluginHeader($dir . '/' . $entry)) {
                return $dir . '/' . $entry;
            }
        }
        return null;
    }

    private function hasPluginHeader(string $file): bool {
        $head = file_get_contents($file, false, null, 0, 8192); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        return is_string($head) && stripos($head, 'Plugin Name:') !== false;
    }

    /**
     * Deactivates plugins, given by folder name, with WordPress's own deactivate_plugins():
     * network-wide on a network, then on every site. Deactivation hooks are not run ($silent),
     * because the code of a plugin that cannot run on this server must not be loaded.
     *
     * @param string[] $slugs Plugin folder names.
     * @return string[] Slugs that were active somewhere and are now deactivated.
     */
    private function deactivatePlugins(array $slugs): array {
        if (!function_exists('deactivate_plugins') || !function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        // The database was just replaced, so what the object cache holds is out of date.
        wp_cache_flush();

        $self  = plugin_basename(SLICE_BACKUP_FILE);
        $files = array();
        foreach (array_keys(get_plugins()) as $file) {
            foreach ($slugs as $slug) {
                if ($file !== $self && ($file === $slug . '.php' || strpos($file, $slug . '/') === 0)) {
                    $files[$file] = $slug;
                }
            }
        }

        $deactivated = array();
        if (!empty($files)) {
            if (is_multisite()) {
                $network = array_values(array_filter(array_keys($files), 'is_plugin_active_for_network'));
                if (!empty($network)) {
                    deactivate_plugins($network, true, true);
                    foreach ($network as $file) {
                        $deactivated[] = $files[$file];
                    }
                }
                foreach (get_sites(array('fields' => 'ids', 'number' => 0)) as $siteId) {
                    switch_to_blog((int) $siteId);
                    $active = array_values(array_filter(array_keys($files), 'is_plugin_active'));
                    if (!empty($active)) {
                        deactivate_plugins($active, true, false);
                        foreach ($active as $file) {
                            $deactivated[] = $files[$file];
                        }
                    }
                    restore_current_blog();
                }
            } else {
                $active = array_values(array_filter(array_keys($files), 'is_plugin_active'));
                if (!empty($active)) {
                    deactivate_plugins($active, true);
                    foreach ($active as $file) {
                        $deactivated[] = $files[$file];
                    }
                }
            }
        }

        wp_cache_flush();
        $deactivated = array_values(array_unique($deactivated));
        foreach ($deactivated as $slug) {
            $this->log(
                RestoreLog::ACTION,
                sprintf(
                    /* translators: %s: plugin folder name. */
                    __('Plugin "%s" was deactivated because it is not compatible with this server.', 'slice-backup'),
                    $slug
                ),
                array('slug' => $slug),
                __('Update this plugin, or confirm it works on this server, then reactivate it from the Plugins screen.', 'slice-backup')
            );
        }
        return $deactivated;
    }

    /**
     * Finds an installed, error-free theme that is not in $exclude, preferring the default theme.
     *
     * @param string[] $exclude
     */
    private function fallbackTheme(array $exclude): ?string {
        $candidates = array();
        if (defined('WP_DEFAULT_THEME')) {
            $candidates[] = (string) WP_DEFAULT_THEME;
        }

        $themes = wp_get_themes(array('errors' => false));
        $names  = array_keys($themes);
        rsort($names);
        foreach ($names as $name) {
            if (strpos((string) $name, 'twenty') === 0) {
                $candidates[] = (string) $name;
            }
        }
        foreach ($names as $name) {
            $candidates[] = (string) $name;
        }

        foreach (array_unique($candidates) as $candidate) {
            if (in_array($candidate, $exclude, true) || !isset($themes[$candidate])) {
                continue;
            }
            $theme = $themes[$candidate];
            if ($theme->parent() && in_array($theme->get_template(), $exclude, true)) {
                continue;
            }
            return $candidate;
        }
        return null;
    }
}
