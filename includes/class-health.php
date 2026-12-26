<?php
/**
 * Backup health: turns the run history, schedule, storage and verification results into a
 * simple answer to "is my site actually protected?".
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Backup health summary. Read-only: it reads stored results and settings and never contacts
 * cloud storage, so it is cheap enough to show on every page load.
 */
final class Health {
    /** Newest runs looked at for failures. */
    private const RECENT_RUNS = 10;

    /** Without a schedule, a backup older than this is "getting old". */
    private const MANUAL_WARN_DAYS = 7;

    /** Without a schedule, a backup older than this is "at risk". */
    private const MANUAL_BAD_DAYS = 30;

    /**
     * Gathers the facts from this site. Everything here is a local read.
     *
     * @return array<string, mixed>
     */
    public static function facts(): array {
        $settings = Plugin::settings();
        $schedule = (array) $settings['schedule'];

        $runs = get_site_option(Verifier::OPTION_RUNS, array());
        // Recovery points taken before updates are not full backups: they never count here.
        $runs = is_array($runs)
            ? array_values(
                array_filter(
                    $runs,
                    static function ($run): bool {
                        return is_array($run) && ((string) ($run['origin'] ?? '')) !== 'pre_update';
                    }
                )
            )
            : array();

        $lastSuccess = 0;
        $lastBundle  = '';
        foreach ($runs as $run) {
            if (!empty($run['ok']) && (string) ($run['bundle'] ?? '') !== '' && self::holdsDatabase((string) $run['bundle'], $run['db'] ?? null)) {
                $lastSuccess = (int) ($run['time'] ?? 0);
                $lastBundle  = (string) $run['bundle'];
                break;
            }
        }
        $noted = array(); // Whether each backup in the history holds the database.
        foreach ($runs as $run) {
            if (!empty($run['ok']) && (string) ($run['bundle'] ?? '') !== '' && isset($run['db'])) {
                $noted[(string) $run['bundle']] = !empty($run['db']);
            }
        }
        $newest = self::newestBundle($noted);
        if ($newest['time'] > $lastSuccess) { // Backups made before the history existed, or added from elsewhere.
            $lastSuccess = $newest['time'];
            $lastBundle  = $newest['name'];
        }

        $failures = 0;
        foreach (array_slice($runs, 0, self::RECENT_RUNS) as $run) {
            if (isset($run['ok']) && !$run['ok']) {
                $failures++;
            }
        }

        $verifiedName = Verifier::newestVerified();
        $verifiedAt   = 0;
        if ($verifiedName !== '') {
            $record     = Verifier::readSidecar($verifiedName);
            $verifiedAt = $record !== null ? (int) strtotime($record['verified_at']) : 0;
        }
        $latestLevel = $lastBundle !== '' ? Verifier::summary($lastBundle)['level'] : 'none';
        // With "delete the server copy after uploading" the results next to the file are gone too: use the history.
        $history = Verifier::history();
        if ($latestLevel === 'none' && isset($history[$lastBundle])) {
            $latestLevel = $history[$lastBundle]['level'];
        }
        foreach ($history as $run) {
            if (in_array($run['level'], array('verified', 'partial'), true)) {
                $verifiedAt = max($verifiedAt, $run['time']);
                break;
            }
        }

        $frequency = (string) $schedule['frequency'];
        $known     = wp_get_schedules();
        $interval  = isset($known[$frequency]['interval']) ? (int) $known[$frequency]['interval'] : DAY_IN_SECONDS;

        return array(
            'now'            => time(),
            'lastSuccess'    => $lastSuccess,
            'lastRunFailed'  => isset($runs[0]['ok']) && !$runs[0]['ok'],
            'recentFailures' => $failures,
            'lastError'      => isset($runs[0]['ok']) && !$runs[0]['ok'] ? (string) ($runs[0]['error'] ?? '') : '',
            'verifyEnabled'  => !empty($settings['verify_backups']),
            'verifiedAt'     => $verifiedAt,
            'latestLevel'    => $latestLevel,
            'scheduled'      => !empty($schedule['enabled']),
            'interval'       => max(HOUR_IN_SECONDS, $interval),
            'nextRun'        => Scheduler::nextRun(),
            'cloud'          => Cloud::isConfigured() ? Cloud::describe() : '',
            'cloudUpload'    => (!empty($schedule['enabled']) && !empty($schedule['upload'])) || !empty($settings['cloud']['auto_upload']),
            'cloudCopy'      => $lastBundle !== '' && !empty($history[$lastBundle]['remote']),
            'exposed'        => SystemCheck::isExposed(),
            'rotationError'  => (string) get_site_option(Retention::OPTION_ERROR, ''),
            'encrypted'      => substr($lastBundle, -8) === '.slicebk',
            'haveBackup'     => $lastSuccess > 0,
            'preUpdate'      => array(
                'enabled' => !empty($settings['pre_update']['enabled']),
                'last'    => PreUpdate::last(),
            ),
            'keep'           => array(
                'manual'  => (int) $settings['retention_count'],
                'daily'   => (int) $schedule['keep_daily'],
                'weekly'  => (int) $schedule['keep_weekly'],
                'monthly' => (int) $schedule['keep_monthly'],
            ),
        );
    }

    /**
     * Whether a backup holds the database: as noted when it was made, otherwise judged by its name.
     *
     * @param mixed $noted Null when it was not noted (earlier versions).
     */
    private static function holdsDatabase(string $name, $noted): bool {
        return $noted !== null ? !empty($noted) : preg_match('/-media-\d{8}-\d{6}-/', $name) !== 1;
    }

    /**
     * Modification time and name of the newest bundle in the backup folder (names only, no zip reads).
     *
     * @param array<string, bool> $noted Backup name => whether it holds the database, from the history.
     * @return array{time: int, name: string}
     */
    private static function newestBundle(array $noted): array {
        $best = array('time' => 0, 'name' => '');
        try {
            $dir = Storage::dir();
        } catch (\Throwable $e) {
            return $best;
        }
        foreach ((array) scandir($dir) as $file) {
            if (!is_string($file) || !Storage::isBundleName($file) || PreUpdate::isRecoveryPoint($file) || !is_file($dir . '/' . $file)) {
                continue;
            }
            $time = (int) filemtime($dir . '/' . $file);
            if ($time <= $best['time'] || !Storage::isOwnName($file)) { // Uploaded from another site: it cannot bring this one back.
                continue;
            }
            $db = $noted[$file] ?? null;
            if ($db === null && preg_match('/-custom-\d{8}-\d{6}-/', $file) === 1 && substr($file, -4) === '.zip') {
                // A custom backup the history does not know: its manifest says what it holds.
                $manifest = Storage::summarizeManifest(Storage::readManifest($dir . '/' . $file));
                $db       = $manifest !== null && in_array('db', $manifest['components'], true);
            }
            if (self::holdsDatabase($file, $db)) { // Files only: the site cannot be brought back with it.
                $best = array('time' => $time, 'name' => $file);
            }
        }
        return $best;
    }

    /**
     * Turns facts into a state, a headline and one row per thing worth knowing. Pure: the same
     * facts always give the same answer.
     *
     * Row status is 'ok', 'warn' or 'bad'. The overall state is the worst of the rows that
     * decide protection (backup age, verification, schedule, failures); where the copy is stored
     * and encryption only ever raise a warning.
     *
     * @param array<string, mixed> $f Facts from facts().
     * @return array{state: string, headline: string, summary: string, rows: array<int, array{key: string, label: string, status: string, text: string}>}
     */
    public static function evaluate(array $f): array {
        $now  = (int) $f['now'];
        $rows = array();
        $row  = static function (string $key, string $label, string $status, string $text) use (&$rows): void {
            $rows[] = array('key' => $key, 'label' => $label, 'status' => $status, 'text' => $text);
        };
        $ago = static function (int $time) use ($now): string {
            return sprintf(
                /* translators: %s: time span such as "3 hours". */
                __('%s ago', 'slice-backup'),
                human_time_diff($time, $now)
            );
        };

        // How old a backup may be before it counts as stale.
        $warnAfter = !empty($f['scheduled']) ? 2 * (int) $f['interval'] : self::MANUAL_WARN_DAYS * DAY_IN_SECONDS;
        $badAfter  = !empty($f['scheduled']) ? 4 * (int) $f['interval'] : self::MANUAL_BAD_DAYS * DAY_IN_SECONDS;
        $badAfter  = max($badAfter, 3 * DAY_IN_SECONDS);

        // 1. Last successful backup.
        if (empty($f['haveBackup'])) {
            $row('last_backup', __('Last successful backup', 'slice-backup'), 'bad', __('No backup of this site with its database has been made yet.', 'slice-backup'));
        } else {
            $age    = $now - (int) $f['lastSuccess'];
            $status = $age > $badAfter ? 'bad' : ($age > $warnAfter ? 'warn' : 'ok');
            $row('last_backup', __('Last successful backup', 'slice-backup'), $status, $ago((int) $f['lastSuccess']));
        }

        // 2. Last verified backup.
        if (!empty($f['haveBackup'])) {
            if ($f['latestLevel'] === 'failed') {
                $row('verified', __('Last verified backup', 'slice-backup'), 'bad', __('The newest backup failed verification. Create a new backup.', 'slice-backup'));
            } elseif ((int) $f['verifiedAt'] > 0) {
                $age    = $now - (int) $f['verifiedAt'];
                $status = $age > $badAfter ? 'bad' : ($age > $warnAfter ? 'warn' : 'ok');
                $row('verified', __('Last verified backup', 'slice-backup'), $status, $ago((int) $f['verifiedAt']));
            } elseif (empty($f['verifyEnabled'])) {
                $row('verified', __('Last verified backup', 'slice-backup'), 'warn', __('Verification is turned off, so no backup has been checked.', 'slice-backup'));
            } else {
                $row('verified', __('Last verified backup', 'slice-backup'), 'warn', __('None yet. The next backup will be verified.', 'slice-backup'));
            }
        }

        // 3. Schedule.
        if (empty($f['scheduled'])) {
            $row('schedule', __('Next scheduled run', 'slice-backup'), 'warn', __('No schedule. Slice Backup only runs when you start it. If your host already backs up this site every day, that may be enough.', 'slice-backup'));
        } elseif (empty($f['nextRun'])) {
            $row('schedule', __('Next scheduled run', 'slice-backup'), 'bad', __('A schedule is on, but nothing is queued. Re-save the schedule settings.', 'slice-backup'));
        } elseif ((int) $f['nextRun'] < $now - HOUR_IN_SECONDS) {
            $row('schedule', __('Next scheduled run', 'slice-backup'), 'bad', __('The scheduled backup is more than an hour late. WP-Cron may not be running; add a server cron job for wp-cron.php.', 'slice-backup'));
        } else {
            $when = (int) $f['nextRun'] <= $now
                ? __('due now', 'slice-backup')
                : sprintf(
                    /* translators: %s: time span such as "3 hours". */
                    __('in %s', 'slice-backup'),
                    human_time_diff($now, (int) $f['nextRun'])
                );
            $row('schedule', __('Next scheduled run', 'slice-backup'), 'ok', $when);
        }

        // 4. Where the backups are kept.
        if ((string) $f['cloud'] !== '' && !empty($f['cloudCopy'])) {
            $row('storage', __('Storage', 'slice-backup'), 'ok', sprintf(
                /* translators: %s: cloud storage name. */
                __('The newest backup is also in %s.', 'slice-backup'),
                (string) $f['cloud']
            ));
        } elseif ((string) $f['cloud'] !== '' && !empty($f['cloudUpload'])) {
            // Uploads were turned on after the newest backup, or that one was made without uploading.
            $row('storage', __('Storage', 'slice-backup'), 'warn', sprintf(
                /* translators: %s: cloud storage name. */
                __('Uploads to %s are turned on, but the newest backup is not there yet.', 'slice-backup'),
                (string) $f['cloud']
            ));
        } elseif ((string) $f['cloud'] !== '') {
            $row('storage', __('Storage', 'slice-backup'), 'warn', sprintf(
                /* translators: %s: cloud storage name. */
                __('%s is set up, but backups are not uploaded to it. Turn uploads on in the schedule, or under Settings > Cloud storage for manual backups.', 'slice-backup'),
                (string) $f['cloud']
            ));
        } else {
            $row('storage', __('Storage', 'slice-backup'), 'warn', __('Only on this server. Your host may also back up this site, but for a copy you control, add cloud storage under Settings or download your backups.', 'slice-backup'));
        }

        if (!empty($f['exposed'])) {
            $row('exposed', __('Hidden from the web', 'slice-backup'), 'warn', !empty($f['encrypted'])
                ? __('Your web server would hand out a backup to anyone who has its address. The newest one is encrypted, but fix it as described on the System tab.', 'slice-backup')
                : __('Your web server would hand out a backup to anyone who has its address, and the newest one is not encrypted. Fix it as described on the System tab, and turn on encryption until then.', 'slice-backup'));
        }

        // 5. Encryption (of the newest backup).
        if (!empty($f['haveBackup'])) {
            $row(
                'encryption',
                __('Encryption', 'slice-backup'),
                !empty($f['encrypted']) ? 'ok' : 'warn',
                !empty($f['encrypted']) ? __('The newest backup is encrypted.', 'slice-backup') : __('The newest backup is not encrypted. It may contain passwords and personal data.', 'slice-backup')
            );
        }

        // 6. Retention (information only).
        $keep = (array) $f['keep'];
        $text = !empty($f['scheduled'])
            ? sprintf(
                /* translators: 1: daily count, 2: weekly count, 3: monthly count. */
                __('Scheduled backups: newest %1$d daily, %2$d weekly, %3$d monthly.', 'slice-backup'),
                (int) $keep['daily'],
                (int) $keep['weekly'],
                (int) $keep['monthly']
            )
            : '';
        $manual = (int) $keep['manual'] > 0
            ? sprintf(
                /* translators: %d: number of backups. */
                _n('Manual backups: newest %d.', 'Manual backups: newest %d.', (int) $keep['manual'], 'slice-backup'),
                (int) $keep['manual']
            )
            : __('Manual backups: all are kept.', 'slice-backup');
        $row('retention', __('Retention', 'slice-backup'), 'ok', trim($text . ' ' . $manual));

        if ((string) ($f['rotationError'] ?? '') !== '') {
            $row('rotation', __('Old cloud backups', 'slice-backup'), 'warn', trim(__('At the last run, not all old backups could be deleted from cloud storage.', 'slice-backup') . ' ' . (string) $f['rotationError']));
        }

        // Recovery points before updates (only when turned on).
        $pre = isset($f['preUpdate']) && is_array($f['preUpdate']) ? $f['preUpdate'] : array();
        if (!empty($pre['enabled'])) {
            $last  = isset($pre['last']) && is_array($pre['last']) ? $pre['last'] : null;
            $label = __('Before updates', 'slice-backup');
            if ($last === null) {
                $row('recovery', $label, 'ok', __('Turned on. No update has run yet.', 'slice-backup'));
            } elseif ($last['status'] === 'done') {
                $row('recovery', $label, 'ok', sprintf(
                    /* translators: 1: what was updated, 2: time span such as "3 hours ago". */
                    __('Last recovery point: %1$s, %2$s.', 'slice-backup'),
                    (string) $last['target'],
                    $ago((int) $last['time'])
                ));
            } else {
                $row('recovery', $label, 'warn', trim(sprintf(
                    /* translators: 1: what was updated, 2: time span such as "3 hours ago". */
                    __('No recovery point for %1$s, %2$s.', 'slice-backup'),
                    (string) $last['target'],
                    $ago((int) $last['time'])
                ) . ' ' . (string) $last['reason']));
            }
        }

        // 7. Recent failures.
        if (!empty($f['lastRunFailed'])) {
            $row('failures', __('Recent failures', 'slice-backup'), 'bad', trim(__('The latest backup attempt failed.', 'slice-backup') . ' ' . (string) $f['lastError']));
        } elseif ((int) $f['recentFailures'] > 0) {
            $row('failures', __('Recent failures', 'slice-backup'), 'warn', sprintf(
                /* translators: %d: number of failed attempts. */
                _n('%d of the last 10 attempts failed.', '%d of the last 10 attempts failed.', (int) $f['recentFailures'], 'slice-backup'),
                (int) $f['recentFailures']
            ));
        } else {
            $row('failures', __('Recent failures', 'slice-backup'), 'ok', __('None.', 'slice-backup'));
        }

        // Overall state: only the rows that decide whether a restore would work.
        $deciding = array('last_backup', 'verified', 'schedule', 'failures');
        $worst    = 'ok';
        $issues   = array();
        foreach ($rows as $item) {
            if (!in_array($item['key'], $deciding, true) || $item['status'] === 'ok') {
                continue;
            }
            $issues[] = $item['text'];
            if ($item['status'] === 'bad' || $worst === 'ok') {
                $worst = $item['status'];
            }
        }
        foreach ($rows as $item) {
            if ($item['status'] === 'warn' && !in_array($item['key'], $deciding, true)) {
                $issues[] = $item['text'];
                if ($worst === 'ok') {
                    $worst = 'warn';
                }
            }
        }

        if (empty($f['haveBackup'])) {
            $state    = 'none';
            $headline = __('No backups yet', 'slice-backup');
            $summary  = __('Create a backup to start protecting this site.', 'slice-backup');
        } elseif ($worst === 'bad') {
            $state    = 'bad';
            $headline = __('Your site is at risk', 'slice-backup');
            $summary  = (string) ($issues[0] ?? '');
        } elseif ($worst === 'warn') {
            $state    = 'warn';
            $headline = __('Protected, with a few suggestions', 'slice-backup');
            $summary  = (string) ($issues[0] ?? __('See the items marked below.', 'slice-backup'));
        } else {
            $state    = 'ok';
            $headline = __('Your site is protected', 'slice-backup');
            $summary  = __('A recent backup exists and has been verified.', 'slice-backup');
        }

        return array('state' => $state, 'headline' => $headline, 'summary' => $summary, 'rows' => $rows);
    }
}
