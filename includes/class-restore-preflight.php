<?php
/**
 * Before a restore starts: which parts of it this server will let the plugin write.
 *
 * On managed hosting the host owns some folders (WordPress core, the site root, must-use plugins,
 * sometimes plugins or themes). A restore that tries to write there fails file by file, halfway
 * through. This class looks at each folder a part of the restore writes to, and the restore then
 * leaves out the parts that cannot be written, says so, and carries on with the rest.
 *
 * It changes nothing of the site: it only asks the file system (on Windows WordPress's own
 * wp_is_writable() briefly creates and removes a temporary file to test a folder), and it can only
 * take parts OUT of a restore, never add one. Nothing from a request or from a bundle is used here: the folders are
 * WordPress's own constants and functions, and the messages name a folder relative to the
 * WordPress folder, never an absolute server path.
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Write checks for the parts of a restore.
 */
final class RestorePreflight {
    /** How many levels up to look for an existing parent of a folder that does not exist yet. */
    private const MAX_PARENTS = 8;

    /**
     * The folders a part of the restore writes into (the same ones MigratorEngine::filesStep uses).
     * The database has none: it is written through the database connection.
     *
     * @return string[]
     */
    public static function targets(string $component): array {
        $root = untrailingslashit(ABSPATH);
        switch ($component) {
            case 'uploads':
                $uploads = wp_upload_dir(null, false);
                return array((string) ($uploads['basedir'] ?? ''));
            case 'plugins':
                return array((string) WP_PLUGIN_DIR);
            case 'themes':
                return array((string) get_theme_root());
            case 'mu_plugins':
                return array((string) WPMU_PLUGIN_DIR);
            case 'languages':
                return array((string) WP_LANG_DIR);
            case 'root_files':
                return array($root);
            case 'wp_core':
                return array($root, $root . '/wp-admin', $root . '/wp-includes');
        }
        return array();
    }

    /**
     * Whether one part can be written.
     *
     * @return array{status: string, reason: string} status is "ok", "blocked" or "na" (no folder involved).
     */
    public static function check(string $component, array &$memo = array()): array {
        $dirs = self::targets($component);
        if ($dirs === array()) {
            return array('status' => 'na', 'reason' => '');
        }
        foreach ($dirs as $dir) {
            // One answer per folder per run (the WordPress folder is asked for twice otherwise).
            if (!isset($memo[$dir])) {
                $memo[$dir] = self::problem($dir);
            }
            $problem = $memo[$dir];
            if ($problem !== '') {
                return array('status' => 'blocked', 'reason' => sprintf($problem, self::label($dir)));
            }
        }
        return array('status' => 'ok', 'reason' => '');
    }

    /**
     * The result for every part, for the restore screen.
     *
     * @return array<string, array{status: string, reason: string}>
     */
    public static function report(): array {
        $report = array();
        $memo   = array();
        foreach (MigratorEngine::COMPONENTS as $component) {
            $report[$component] = self::check($component, $memo);
        }
        return $report;
    }

    /**
     * Takes the parts that cannot be written out of a restore.
     *
     * @param array<string, bool> $want Component => wanted.
     * @return array{0: array<string, bool>, 1: array<string, string>} The reduced $want, and component => reason for each part left out.
     */
    public static function apply(array $want): array {
        $skipped = array();
        $memo    = array();
        foreach ($want as $component => $wanted) {
            if (!$wanted) {
                continue;
            }
            $result = self::check((string) $component, $memo);
            if ($result['status'] === 'blocked') {
                $want[$component]    = false; // Only ever switched off, never on.
                $skipped[$component] = $result['reason'];
            }
        }
        return array($want, $skipped);
    }

    /**
     * A sprintf() format naming the problem with a folder, or '' when it can be written.
     */
    private static function problem(string $dir): string {
        $dir = untrailingslashit(wp_normalize_path($dir));
        if ($dir === '') {
            return __('The folder for this part could not be found.', 'slice-backup');
        }
        if (is_dir($dir)) {
            /* translators: %s: folder, relative to the WordPress folder. */
            return wp_is_writable($dir) ? '' : __('Your host does not let this site change %s.', 'slice-backup');
        }
        if (file_exists($dir)) {
            /* translators: %s: folder, relative to the WordPress folder. */
            return __('%s is not a folder.', 'slice-backup');
        }

        // It does not exist yet: the restore can create it only if the nearest folder above it can be written.
        $parent = dirname($dir);
        for ($level = 0; $level < self::MAX_PARENTS && !is_dir($parent) && dirname($parent) !== $parent; $level++) {
            $parent = dirname($parent);
        }
        if (is_dir($parent) && wp_is_writable($parent)) {
            return '';
        }
        /* translators: %s: folder, relative to the WordPress folder. */
        return __('%s does not exist and cannot be created here.', 'slice-backup');
    }

    /**
     * A folder named for a message: relative to the WordPress folder, never an absolute path.
     */
    private static function label(string $dir): string {
        $path = untrailingslashit(wp_normalize_path($dir));
        $root = untrailingslashit(wp_normalize_path(ABSPATH));
        if ($root !== '' && ($path === $root || strpos($path, $root . '/') === 0)) {
            $relative = ltrim(substr($path, strlen($root)), '/');
            return $relative === '' ? __('the WordPress folder', 'slice-backup') : $relative;
        }
        return basename($path);
    }
}
