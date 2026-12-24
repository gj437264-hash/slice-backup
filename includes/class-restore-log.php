<?php
/**
 * Detailed log of what a job did, kept as a report for later.
 *
 * Every step, timing, recovered crash, compatibility finding and action taken
 * (plugins deactivated or a theme switched when the user chose that, tables and folders swapped)
 * is written to a log file in the job folder. When the job ends the log is kept in
 * the protected backup folder, where it can be downloaded from the admin screen.
 * Actions the site owner may need to follow up on are also collected in a short list
 * that is shown with the restore report.
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Job log and saved reports.
 */
final class RestoreLog {
    public const INFO    = 'info';
    public const ACTION  = 'action';
    public const WARNING = 'warning';
    public const ERROR   = 'error';

    /** Saved reports kept in the backup folder. */
    private const KEEP_REPORTS = 20;

    /** Actions listed in the on-screen report (the log file has all of them). */
    private const MAX_ACTIONS = 200;

    private static function file(Job $job): string {
        return $job->workDir() . '/job.log';
    }

    /**
     * Adds a line to the job's log. Actions, warnings and errors are also kept for the
     * on-screen report, together with the recommended follow-up.
     *
     * @param array<string, mixed> $context Extra details (written as JSON).
     */
    public static function add(Job $job, string $level, string $message, array $context = array(), string $followUp = ''): void {
        // One entry is one line: a name that came from a bundle must not be able to start a line of its own.
        $message  = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $message));
        $followUp = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $followUp));

        $line = sprintf(
            "[%s UTC] %-7s %-9s %s%s%s\n",
            gmdate('Y-m-d H:i:s'),
            strtoupper($level),
            $job->step() !== '' ? $job->step() : '-',
            $message,
            empty($context) ? '' : ' ' . wp_json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $followUp !== '' ? "\n" . str_repeat(' ', 38) . '→ ' . $followUp : ''
        );
        file_put_contents(self::file($job), $line, FILE_APPEND); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

        if ($level !== self::INFO) {
            $actions = (array) ($job->data['actions'] ?? array());
            if (count($actions) < self::MAX_ACTIONS) {
                $actions[] = array(
                    'level'    => $level,
                    'message'  => $message,
                    'followUp' => $followUp,
                    'time'     => time(),
                );
                $job->data['actions'] = $actions;
            }
        }
    }

    /**
     * Keeps the log in the backup folder (job folders are temporary) and returns its name.
     */
    public static function persist(Job $job, string $status = ''): string {
        $source = self::file($job);
        if (!is_file($source)) {
            return '';
        }
        $dir = self::reportsDir();
        if ($dir === '') {
            return '';
        }

        $name   = sprintf('%s-%s-%s.log', $job->type, gmdate('Ymd-His', $job->created ?: time()), substr($job->id, -8));
        $header = sprintf(
            "Slice Backup %s report\nJob: %s\nStarted: %s UTC\nEnded: %s UTC\nResult: %s%s\nSite: %s\nPHP %s, WordPress %s, memory limit %s\n%s\n\n",
            $job->type,
            $job->id,
            gmdate('Y-m-d H:i:s', $job->created ?: time()),
            gmdate('Y-m-d H:i:s'),
            // The engine saves a successful report before it marks the job complete.
            $status !== '' ? $status : ($job->status === 'running' && $job->error === '' ? 'completed' : $job->status),
            $job->error !== '' ? ' (' . $job->error . ')' : '',
            (string) ($job->options['_siteUrl'] ?? home_url()),
            PHP_VERSION,
            get_bloginfo('version'),
            MemoryBudget::limitLabel(),
            str_repeat('=', 72)
        );

        $target = $dir . '/' . $name;
        $out    = fopen($target, 'wb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        $in     = fopen($source, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        if (!$out || !$in) {
            return '';
        }
        fwrite($out, $header); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
        if ($job->type === 'restore') {
            fwrite($out, self::summaryText($job)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
        }
        stream_copy_to_stream($in, $out);

        $actions = array_filter((array) ($job->data['actions'] ?? array()), static function ($a): bool {
            return ($a['followUp'] ?? '') !== '';
        });
        if (!empty($actions)) {
            fwrite($out, "\n" . str_repeat('=', 72) . "\nTO DO\n"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
            foreach ($actions as $i => $action) {
                fwrite($out, sprintf("%d. %s\n   → %s\n", $i + 1, $action['message'], $action['followUp'])); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
            }
        }
        fclose($in); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose($out); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

        self::prune();
        $job->data['logFile'] = $name;
        return $name;
    }

    /**
     * A plain-language summary of a restore, written above the step-by-step lines. Values that came
     * from a bundle are kept to one line each.
     */
    private static function summaryText(Job $job): string {
        $summary = (array) ($job->data['summary'] ?? array());
        $labels  = Plugin::components();
        $lines   = array();
        $line    = static function (string $text): string {
            return trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text));
        };

        /* translators: %s: backup file name. */
        $lines[] = sprintf(__('Backup file: %s', 'slice-backup'), $line((string) ($job->options['filename'] ?? '')));

        if (isset($summary['database'])) {
            $db = (array) $summary['database'];
            /* translators: 1: number of database commands, 2: number of errors. */
            $lines[] = sprintf(__('Database: %1$d commands run, %2$d errors.', 'slice-backup'), (int) ($db['statements'] ?? 0), (int) ($db['errors'] ?? 0));
            foreach (array_slice((array) ($db['errorSamples'] ?? array()), 0, 10) as $sample) {
                /* translators: %s: database error message. */
                $lines[] = sprintf(__('Database error: %s', 'slice-backup'), $line((string) $sample));
            }
        }
        if (!empty($summary['replace']['from']) && ($summary['replace']['from'] !== ($summary['replace']['to'] ?? ''))) {
            $replace = (array) $summary['replace'];
            /* translators: 1: old address, 2: new address, 3: rows, 4: tables. */
            $lines[] = sprintf(__('Addresses: %1$s changed to %2$s (%3$d rows in %4$d tables).', 'slice-backup'), $line((string) $replace['from']), $line((string) ($replace['to'] ?? '')), (int) ($replace['rowsUpdated'] ?? 0), (int) ($replace['tables'] ?? 0));
        }
        foreach ((array) ($summary['files'] ?? array()) as $key => $stats) {
            $label = isset($labels[$key]) ? $labels[$key]['label'] : $line((string) $key);
            /* translators: 1: part name, 2: files copied, 3: files that failed. */
            $lines[] = sprintf(__('%1$s: %2$d files restored, %3$d failed.', 'slice-backup'), $label, (int) ($stats['copied'] ?? 0), (int) ($stats['failed'] ?? 0));
        }
        $compat = (array) ($job->data['report']['summary'] ?? array());
        if (!empty($compat)) {
            /* translators: 1: fine, 2: warnings, 3: conflicts. */
            $lines[] = sprintf(__('PHP compatibility of plugins and themes: %1$d OK, %2$d warnings, %3$d conflicts.', 'slice-backup'), (int) ($compat['compatibleCount'] ?? 0), (int) ($compat['warningCount'] ?? 0), (int) ($compat['conflictCount'] ?? 0));
        }
        foreach ((array) ($job->data['report']['items'] ?? array()) as $item) {
            if (($item['status'] ?? 'compatible') === 'compatible') {
                continue;
            }
            $lines[] = $line(($item['name'] ?? '') . ': ' . ($item['issue'] ?? '') . ' ' . ($item['actionTaken'] ?? '') . ' ' . ($item['recommendation'] ?? ''));
        }
        foreach ((array) ($summary['notes'] ?? array()) as $note) {
            $lines[] = $line((string) $note);
        }
        foreach (array_slice((array) ($summary['skippedEntries'] ?? array()), 0, 50) as $entry) {
            /* translators: %s: file path inside the backup. */
            $lines[] = sprintf(__('Damaged file skipped: %s', 'slice-backup'), $line((string) $entry));
        }

        return __('SUMMARY', 'slice-backup') . "\n" . implode("\n", $lines) . "\n" . str_repeat('=', 72) . "\n\n"
            . __('STEP BY STEP', 'slice-backup') . "\n";
    }

    /**
     * The folder for saved reports (inside the protected backup folder).
     */
    public static function reportsDir(): string {
        $dir = Storage::dir() . '/reports';
        if (!is_dir($dir) && !wp_mkdir_p($dir)) {
            return '';
        }
        if (!is_file($dir . '/index.php')) {
            file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
        }
        return $dir;
    }

    /**
     * Nonce-protected admin-ajax download URL for a saved report.
     */
    public static function downloadUrl(string $name): string {
        if ($name === '') {
            return '';
        }
        return add_query_arg(
            array(
                'action' => 'slice_backup_log_download',
                'file'   => rawurlencode($name),
                'nonce'  => wp_create_nonce('slice_backup_log_download'),
            ),
            admin_url('admin-ajax.php')
        );
    }

    /**
     * Full path of a saved report.
     *
     * @throws \InvalidArgumentException For invalid or missing names.
     */
    public static function path(string $name): string {
        if (!preg_match('/^[a-z]+-\d{8}-\d{6}-[a-z0-9]{8}\.log$/', $name) || !is_file(self::reportsDir() . '/' . $name)) {
            throw new \InvalidArgumentException(esc_html__('That report was not found.', 'slice-backup'));
        }
        return self::reportsDir() . '/' . $name;
    }

    /**
     * Keeps only the newest reports.
     */
    private static function prune(): void {
        $files = glob(self::reportsDir() . '/*.log');
        if (!is_array($files) || count($files) <= self::KEEP_REPORTS) {
            return;
        }
        usort(
            $files,
            static function (string $a, string $b): int {
                return (int) filemtime($b) <=> (int) filemtime($a);
            }
        );
        foreach (array_slice($files, self::KEEP_REPORTS) as $old) {
            wp_delete_file($old);
        }
    }
}
