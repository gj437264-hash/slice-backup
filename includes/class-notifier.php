<?php
/**
 * Email and webhook notifications for scheduled backups.
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Email and webhook notifications for scheduled backups.
 */
final class Notifier {
    /**
     * @param array<string, mixed>|null $result
     */
    public static function backupResult(bool $success, Job $job, ?array $result): void {
        update_site_option(
            Scheduler::OPTION_LAST,
            array(
                'time'   => time(),
                'status' => $success ? 'done' : 'failed',
                'error'  => $success ? '' : $job->error,
                'file'   => $success ? (string) ($result['bundleFile'] ?? '') : '',
                'size'   => $success ? (string) ($result['formattedSize'] ?? '') : '',
            )
        );

        $verifyLevel  = $success ? (string) ($result['verification']['level'] ?? 'none') : 'none';
        $verifyFailed = $verifyLevel === 'failed';

        $message = $success
            ? sprintf(
                /* translators: 1: file name, 2: size. */
                __('Scheduled backup created: %1$s (%2$s).', 'slice-backup'),
                (string) ($result['bundleFile'] ?? ''),
                (string) ($result['formattedSize'] ?? '')
            )
            : sprintf(
                /* translators: %s: error message. */
                __('Scheduled backup failed: %s', 'slice-backup'),
                $job->error
            );

        // Only a summary leaves the site: no download link, file list or other site details.
        $summary = array(
            'job'          => $job->id,
            'file'         => $success ? (string) ($result['bundleFile'] ?? '') : '',
            'sizeBytes'    => $success ? (float) ($result['sizeBytes'] ?? 0) : 0,
            'size'         => $success ? (string) ($result['formattedSize'] ?? '') : '',
            'encrypted'    => $success && !empty($result['encrypted']),
            'uploaded'     => $success && !empty($result['uploaded']),
            'error'        => $job->error,
            'warnings'     => array_values(array_map('strval', (array) $job->warnings)),
            'verification' => $verifyLevel,
        );
        if ($verifyFailed) {
            // The file exists but is not trustworthy: report it like a failed backup.
            $message = sprintf(
                /* translators: 1: file name, 2: what verification found. */
                __('Scheduled backup %1$s was created but FAILED verification: %2$s', 'slice-backup'),
                (string) ($result['bundleFile'] ?? ''),
                implode(' ', array_map('strval', (array) ($result['verification']['messages'] ?? array())))
            );
        }
        self::send($success && !$verifyFailed, $message, $summary);
    }

    /**
     * @param array<string, mixed> $details
     */
    public static function send(bool $success, string $message, array $details): void {
        $schedule = Plugin::settings()['schedule'];
        $site     = (string) get_option('siteurl');

        $email = (string) $schedule['notify_email'];
        $when  = (string) $schedule['notify_on'];
        if (is_email($email) && ($when === 'always' || (!$success && $when === 'failure'))) {
            $subject = sprintf(
                /* translators: 1: site host, 2: status. */
                __('[%1$s] Backup %2$s', 'slice-backup'),
                wp_parse_url($site, PHP_URL_HOST),
                $success ? __('succeeded', 'slice-backup') : __('FAILED', 'slice-backup')
            );
            $body = $message . "\n\n" . sprintf(
                /* translators: %s: admin URL. */
                __('Manage backups: %s', 'slice-backup'),
                Plugin::adminUrl('backups')
            );
            wp_mail($email, $subject, $body);
        }

        $webhook = (string) $schedule['webhook'];
        if ($webhook !== '' && wp_http_validate_url($webhook)) {
            // wp_safe_remote_post refuses private/internal addresses (SSRF protection).
            wp_safe_remote_post(
                $webhook,
                array(
                    'timeout' => 10,
                    'headers' => array('Content-Type' => 'application/json'),
                    'body'    => (string) wp_json_encode(
                        array(
                            'event'   => $success ? 'backup.succeeded' : 'backup.failed',
                            'site'    => $site,
                            'message' => $message,
                            'time'    => gmdate('c'),
                            'details' => $details,
                        )
                    ),
                )
            );
        }
    }
}
