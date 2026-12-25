<?php
/**
 * Grandfather-father-son retention for scheduled backups.
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Grandfather-father-son retention for scheduled backups.
 */
final class Retention {
    /** Option holding why old cloud backups could not be deleted at the last run. */
    public const OPTION_ERROR = 'slice_backup_retention_error';

    /**
     * Picks which items to delete: keeps the newest item of each of the last $daily days,
     * $weekly ISO weeks and $monthly months.
     *
     * @param array<int, array{name: string, time: int}> $items
     * @return string[] Names to delete.
     */
    public static function gfs(array $items, int $daily, int $weekly, int $monthly): array {
        usort(
            $items,
            static function (array $a, array $b): int {
                return $b['time'] <=> $a['time'];
            }
        );

        $keep = array();
        foreach (array(array('Y-m-d', $daily), array('o-W', $weekly), array('Y-m', $monthly)) as $rule) {
            list($format, $limit) = $rule;
            $seen = array();
            foreach ($items as $item) {
                if (count($seen) >= $limit) {
                    break;
                }
                $period = wp_date($format, $item['time']);
                if (!isset($seen[$period])) {
                    $seen[$period]       = true;
                    $keep[$item['name']] = true;
                }
            }
        }

        $delete = array();
        foreach ($items as $item) {
            if (!isset($keep[$item['name']])) {
                $delete[] = $item['name'];
            }
        }
        return $delete;
    }

    /**
     * gfs() for backups of which some failed verification. Those are counted on their own, so a
     * failed backup never takes the place of a good one from the same day, week or month.
     *
     * @param array<int, array{name: string, time: int, failed: bool}> $items
     * @return string[] Names to delete.
     */
    public static function select(array $items, int $daily, int $weekly, int $monthly): array {
        $delete = array();
        foreach (array(false, true) as $failed) {
            $group = array_values(array_filter($items, static function (array $item) use ($failed): bool {
                return !empty($item['failed']) === $failed;
            }));
            $delete = array_merge($delete, self::gfs($group, $daily, $weekly, $monthly));
        }
        return $delete;
    }

    /**
     * Time a scheduled bundle was created, from its name (…-auto-…-YYYYMMDD-HHMMSS-…).
     */
    public static function timeFromName(string $name, int $fallback): int {
        if (preg_match('/-(\d{8})-(\d{6})-[a-z0-9]+\.(zip|slicebk)$/', $name, $m)) {
            $time = strtotime($m[1] . 'T' . $m[2] . 'Z');
            if ($time !== false) {
                return $time;
            }
        }
        return $fallback;
    }

    /**
     * Time of a scheduled bundle in cloud storage. The date inside a name is written by whoever
     * created the object, so a planted name with a far-future date could otherwise take a
     * "keep" slot from real backups: the storage's own modified time bounds it, and no time is
     * ever later than $now.
     */
    public static function remoteTime(string $name, int $modified, int $now): int {
        $fromName = self::timeFromName($name, $modified > 0 ? $modified : $now);
        $time     = $modified > 0 ? min($fromName, $modified) : $fromName;
        return min($time, $now);
    }

    /**
     * Applies GFS retention to scheduled bundles, locally and in cloud storage.
     *
     * @return string[] Deleted names.
     */
    public static function applySchedule(): array {
        $schedule = Plugin::settings()['schedule'];
        $daily    = max(1, (int) $schedule['keep_daily']);
        $weekly   = max(0, (int) $schedule['keep_weekly']);
        $monthly  = max(0, (int) $schedule['keep_monthly']);
        $deleted  = array();
        $error    = '';
        // The newest backup that passed verification is never rotated out.
        $verified = Verifier::newestVerified();
        $history  = Verifier::history();

        $local = array();
        foreach (Storage::listBundles() as $bundle) {
            // A bundle uploaded from another site is never deleted automatically.
            if ($bundle['scheduled'] && Storage::isOwnBundle($bundle)) {
                $local[] = array(
                    'name'   => $bundle['filename'],
                    'time'   => self::timeFromName($bundle['filename'], (int) $bundle['created']),
                    'failed' => ($bundle['verification']['level'] ?? '') === 'failed',
                );
            }
        }
        foreach (self::select($local, $daily, $weekly, $monthly) as $name) {
            if ($name === $verified) {
                continue;
            }
            try {
                if (Storage::delete($name)) {
                    $deleted[] = $name;
                }
            } catch (\Throwable $e) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
                // Already gone.
            }
        }

        if (Cloud::isConfigured()) {
            try {
                // The local file and its verification result may be gone ("delete the server copy after
                // uploading"), so the newest good copy in the cloud is known from the history.
                $verifiedRemote = '';
                foreach ($history as $name => $run) {
                    if ($run['remote'] && in_array($run['level'], array('verified', 'partial'), true)) {
                        $verifiedRemote = $name;
                        break;
                    }
                }
                $remote = array();
                foreach (Cloud::listBundles() as $object) {
                    // Only bundles this site surely made: a folder shared with another site (or with
                    // anything else) must never have its backups rotated by this site's schedule. Names
                    // from earlier versions do not prove it, so those also have to be in this site's history.
                    $name = $object['filename'];
                    if (Storage::isScheduledName($name) && (Storage::hasSiteMark($name) || (isset($history[$name]) && Storage::isOwnName($name)))) {
                        $remote[] = array(
                            'name'   => $name,
                            'time'   => self::remoteTime($name, (int) $object['modified'], time()),
                            'failed' => ($history[$name]['level'] ?? Verifier::summary($name)['level']) === 'failed',
                        );
                    }
                }
                foreach (self::select($remote, $daily, $weekly, $monthly) as $name) {
                    if ($name === $verified || $name === $verifiedRemote) {
                        continue;
                    }
                    try {
                        Cloud::delete($name);
                        $deleted[] = 'cloud:' . $name;
                    } catch (\Throwable $e) { // One that cannot be deleted must not keep the others.
                        $error = $error !== '' ? $error : Plugin::errorText($e);
                    }
                }
            } catch (\Throwable $e) {
                $error = Plugin::errorText($e);
            }
        }
        // Shown in the health summary until a later run works.
        if ($error !== '') {
            update_site_option(self::OPTION_ERROR, substr($error, 0, 300));
        } elseif (get_site_option(self::OPTION_ERROR, '') !== '') {
            delete_site_option(self::OPTION_ERROR);
        }

        return $deleted;
    }
}
