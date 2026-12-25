<?php
/**
 * Scheduled backups, GFS retention and notifications.
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Runs backups on a schedule through WP-Cron.
 */
final class Scheduler {
    public const HOOK         = 'slice_backup_scheduled_backup';
    public const OPTION_LAST  = 'slice_backup_schedule_last';

    public static function init(): void {
        add_filter('cron_schedules', array(__CLASS__, 'intervals')); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected
        add_action(self::HOOK, array(__CLASS__, 'realign'), 5);
        add_action(self::HOOK, array(__CLASS__, 'run'));
        add_action(MigratorEngine::TICK_HOOK, array(MigratorEngine::class, 'cronTick'));
        add_action(RestoreRollback::CLEANUP_HOOK, array(RestoreRollback::class, 'cleanup'));
    }

    /**
     * @param array<string, array<string, mixed>> $schedules
     * @return array<string, array<string, mixed>>
     */
    public static function intervals(array $schedules): array {
        $schedules['slice_backup_weekly']  = array('interval' => WEEK_IN_SECONDS, 'display' => __('Once a week', 'slice-backup'));
        $schedules['slice_backup_monthly'] = array('interval' => 30 * DAY_IN_SECONDS, 'display' => __('Once every 30 days', 'slice-backup'));
        return $schedules;
    }

    /**
     * @return array<string, string>
     */
    public static function frequencies(): array {
        return array(
            'twicedaily'   => __('Every 12 hours', 'slice-backup'),
            'daily'        => __('Daily', 'slice-backup'),
            'slice_backup_weekly'  => __('Weekly', 'slice-backup'),
            'slice_backup_monthly' => __('Monthly', 'slice-backup'),
        );
    }

    /**
     * Re-creates the cron event from the saved settings.
     */
    public static function reschedule(): void {
        wp_clear_scheduled_hook(self::HOOK);
        $schedule = Plugin::settings()['schedule'];
        if (empty($schedule['enabled'])) {
            return;
        }
        wp_schedule_event(self::firstRun($schedule), (string) $schedule['frequency'], self::HOOK);
    }

    /**
     * Next run time for the chosen time of day (site time zone) and weekday.
     *
     * @param array<string, mixed> $schedule
     */
    public static function firstRun(array $schedule): int {
        $tz  = wp_timezone();
        $now = new \DateTimeImmutable('now', $tz);
        list($h, $m) = array_map('intval', explode(':', (string) $schedule['time'] . ':0'));
        $next = $now->setTime($h, $m);

        if ($schedule['frequency'] === 'slice_backup_weekly') {
            $days = ((int) $schedule['weekday'] - (int) $next->format('w') + 7) % 7;
            $next = $next->modify('+' . $days . ' days');
            if ($next <= $now) {
                $next = $next->modify('+7 days');
            }
        } elseif ($next <= $now) {
            $next = $next->modify('+1 day');
        }
        return $next->getTimestamp();
    }

    /**
     * Cron callback, before the backup: plans the next run at the chosen time of day. WordPress repeats
     * an event after a fixed number of seconds, so it would move by an hour when summer time begins or
     * ends, and stay late after one late run.
     */
    public static function realign(): void {
        $schedule = Plugin::settings()['schedule'];
        if (empty($schedule['enabled'])) {
            return;
        }
        $next = self::nextAfter($schedule, new \DateTimeImmutable('now', wp_timezone()));
        wp_clear_scheduled_hook(self::HOOK);
        wp_schedule_event($next, (string) $schedule['frequency'], self::HOOK);
    }

    /**
     * The run after one that starts at $now (in the site's time zone).
     *
     * @param array<string, mixed> $schedule
     */
    public static function nextAfter(array $schedule, \DateTimeImmutable $now): int {
        list($h, $m) = array_map('intval', explode(':', (string) $schedule['time'] . ':0'));
        // A run can start a little early (a clock that is behind): never plan the same one again.
        $after = $now->modify('+1 hour');
        $day   = $now->setTime($h, $m);
        switch ((string) $schedule['frequency']) {
            case 'twicedaily':
                $slots = array($day, $now->setTime(($h + 12) % 24, $m), $day->modify('+1 day'), $now->modify('+1 day')->setTime(($h + 12) % 24, $m));
                break;
            case 'slice_backup_weekly':
                $first = $day->modify('+' . (((int) $schedule['weekday'] - (int) $day->format('w') + 7) % 7) . ' days');
                $slots = array($first, $first->modify('+7 days'), $first->modify('+14 days'));
                break;
            case 'slice_backup_monthly':
                $slots = array($day->modify('+30 days'));
                break;
            default:
                $slots = array($day, $day->modify('+1 day'), $day->modify('+2 days'));
        }
        usort($slots, static function (\DateTimeImmutable $a, \DateTimeImmutable $b): int {
            return $a <=> $b;
        });
        foreach ($slots as $slot) {
            if ($slot > $after) {
                return $slot->getTimestamp();
            }
        }
        return $now->getTimestamp() + DAY_IN_SECONDS;
    }

    public static function nextRun(): ?int {
        $next = wp_next_scheduled(self::HOOK);
        return $next ? (int) $next : null;
    }

    /**
     * Cron callback: starts a backup job and lets it continue in the background.
     */
    public static function run(): void {
        $schedule = Plugin::settings()['schedule'];
        if (empty($schedule['enabled'])) {
            return;
        }

        $options = array(
            'export_type'        => (string) $schedule['preset'],
            'encrypt'            => !empty($schedule['encrypt']),
            'upload'             => !empty($schedule['upload']),
            'delete_local'       => !empty($schedule['upload']) && !empty($schedule['delete_local']),
            'exclude_spam'       => true,
            'exclude_transients' => true,
        );

        try {
            $job = MigratorEngine::startExport($options, 'schedule');
        } catch (\Throwable $e) {
            update_site_option(self::OPTION_LAST, array('time' => time(), 'status' => 'failed', 'error' => Plugin::errorText($e), 'file' => ''));
            Notifier::send(false, __('The scheduled backup could not start.', 'slice-backup') . ' ' . Plugin::errorText($e), array());
            return;
        }

        MigratorEngine::tick($job, (float) Plugin::settings()['step_seconds']);
    }
}
