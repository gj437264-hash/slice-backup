<?php
/**
 * Progress tracking for the switch-over phase of a restore.
 *
 * Earlier versions (up to 1.1.2) wrote a temporary must-use plugin into the must-use plugins
 * folder while a restore ran. That is no longer done: no code of this plugin is written there
 * (the only files a restore puts there are the site's own must-use plugins, when the user
 * restores that part), it never changes which plugins are active on its own, and it does not
 * touch automatic updates. A restore now protects the site differently:
 *
 *  - the new database and the plugin/theme folders are prepared next to the live ones and
 *    switched over in one step;
 *  - the compatibility check runs in the same request as the switch-over, while the plugins
 *    that were already loaded are still the ones running, and deactivates restored plugins
 *    that cannot run on this server;
 *  - a heartbeat file in the job's own folder shows whether the restore keeps making
 *    progress, so one that stalls is nudged along and, after two hours, ended safely.
 *
 * This class keeps that heartbeat and removes the must-use plugin an older version may have
 * left behind.
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Heartbeat of a restore's switch-over phase, and clean-up of files written by older versions.
 */
final class RestoreGuard {
    /** File name an older version wrote to the must-use plugins folder. Kept so it is still recognised. */
    public const FILE = '0-slice-backup-restore-guard.php';

    /** Settings file name an older version wrote to the must-use plugins folder. */
    public const CONFIG_FILE = 'slice-backup-restore-guard.json';

    /** Marker that identifies files written by older versions of this plugin. */
    private const SIGNATURE = 'slice-backup-restore-guard';

    /** A restore with no progress for this long is ended safely. */
    public const MAX_IDLE_SECONDS = 7200;

    /** After this long without progress the restore is driven from any request (cron, visitors). */
    public const KICK_AFTER_SECONDS = 90;

    /**
     * The must-use plugins folder. Only used to recognise and clean up files an older
     * version wrote there; nothing is written to it any more.
     */
    public static function dir(): string {
        return wp_normalize_path(untrailingslashit((string) WPMU_PLUGIN_DIR));
    }

    public static function path(): string {
        return self::dir() . '/' . self::FILE;
    }

    public static function legacyConfigPath(): string {
        return self::dir() . '/' . self::CONFIG_FILE;
    }

    private static function flag(Job $job): string {
        return wp_normalize_path($job->workDir() . '/heartbeat.flag');
    }

    /**
     * Seconds since the restore last made progress, or null when it is not being watched.
     */
    public static function idleSeconds(Job $job): ?int {
        $flag = self::flag($job);
        clearstatcache(true, $flag);
        return is_file($flag) ? max(0, time() - (int) filemtime($flag)) : null;
    }

    /**
     * Starts watching a restore's switch-over phase.
     */
    public static function begin(Job $job): void {
        Storage::filesystem()->put_contents(self::flag($job), (string) time(), 0644);
        $job->data['guard'] = true;
    }

    /**
     * Shows that the restore is making progress.
     */
    public static function heartbeat(Job $job): void {
        if ($job->type !== 'restore' || empty($job->data['guard'])) {
            return;
        }
        $flag = self::flag($job);
        if (is_file($flag)) {
            Storage::filesystem()->touch($flag);
        } else {
            Storage::filesystem()->put_contents($flag, (string) time(), 0644);
        }
    }

    /**
     * Stops watching a restore, and removes files an older version left in the must-use
     * plugins folder (only when they carry this plugin's marker).
     */
    public static function remove(?Job $job = null): void {
        foreach (array(self::path(), self::legacyConfigPath()) as $file) {
            if (!is_file($file)) {
                continue;
            }
            $head = (string) file_get_contents($file, false, null, 0, 600); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
            if (strpos($head, self::SIGNATURE) !== false) {
                wp_delete_file($file);
                if (function_exists('opcache_invalidate') && substr($file, -4) === '.php') {
                    @opcache_invalidate($file, true); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                }
            }
        }
        if ($job !== null) {
            wp_delete_file(self::flag($job));
            $job->data['guard'] = false;
        }
    }

    /**
     * Whether an older version's must-use plugin is still in place.
     */
    public static function hasLegacyFile(): bool {
        return is_file(self::path()) || is_file(self::legacyConfigPath());
    }
}
