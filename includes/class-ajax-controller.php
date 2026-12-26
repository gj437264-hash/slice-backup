<?php
/**
 * admin-ajax endpoints used by the admin screen.
 *
 * Every handler checks the capability and a nonce before reading input, except the
 * job tick and job cancel, which are authorized by the job's random 40-character token
 * (so a restore can keep running, or be cancelled, after the database, and with it the
 * user's session, has been replaced). Input is sanitized where it is read: post() for
 * text, url() for URLs, secret() for passwords and keys (see there).
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * AJAX handlers.
 */
final class AjaxController {
    private const ACTIONS = array(
        'slice_backup_job_start'     => 'jobStart',
        'slice_backup_job_status'    => 'jobStatus',
        'slice_backup_job_cancel'    => 'jobCancel',
        'slice_backup_list'          => 'listBundles',
        'slice_backup_inspect'       => 'inspect',
        'slice_backup_delete'        => 'delete',
        'slice_backup_upload_chunk'  => 'uploadChunk',
        'slice_backup_save_settings' => 'saveSettings',
        'slice_backup_estimate'      => 'estimate',
        'slice_backup_report'        => 'lastReport',
        'slice_backup_probe'         => 'probe',
        'slice_backup_download'      => 'download',
        'slice_backup_urlcheck_csv'  => 'urlCheckCsv',
        'slice_backup_redirects'     => 'redirects',
        'slice_backup_redirects_test' => 'redirectsTest',
        'slice_backup_redirect_map_csv' => 'redirectMapCsv',
        'slice_backup_cloud_test'    => 'cloudTest',
        'slice_backup_cloud_list'    => 'cloudList',
        'slice_backup_cloud_delete'  => 'cloudDelete',
        'slice_backup_schedule_now'  => 'scheduleNow',
        'slice_backup_peer_key'      => 'peerKey',
        'slice_backup_peer_revoke'   => 'peerRevoke',
        'slice_backup_peer_check'    => 'peerCheck',
        'slice_backup_dropbox_start' => 'dropboxStart',
        'slice_backup_dropbox_finish' => 'dropboxFinish',
        'slice_backup_rollback_info'    => 'rollbackInfo',
        'slice_backup_rollback_undo'    => 'rollbackUndo',
        'slice_backup_rollback_discard' => 'rollbackDiscard',
        'slice_backup_log_download'     => 'logDownload',
    );

    public static function init(): void {
        foreach (self::ACTIONS as $action => $method) {
            add_action('wp_ajax_' . $action, array(__CLASS__, $method));
        }
        add_action('wp_ajax_slice_backup_job_tick', array(__CLASS__, 'jobTick'));
        add_action('wp_ajax_nopriv_slice_backup_job_tick', array(__CLASS__, 'jobTick'));
        // A restore replaces the users table and logs the admin out; the job token still allows cancelling.
        add_action('wp_ajax_nopriv_slice_backup_job_cancel', array(__CLASS__, 'jobCancel'));
    }

    private static function guard(): void {
        if (!Plugin::currentUserCan()) {
            wp_send_json_error(array('message' => __('You do not have permission to do this.', 'slice-backup')), 403);
        }
        if (!check_ajax_referer('slice_backup_admin', 'nonce', false)) {
            wp_send_json_error(array('message' => __('Your session has expired. Reload the page and try again.', 'slice-backup'), 'code' => 'bad_nonce'), 403);
        }
    }

    /**
     * POST fields that hold a password, passphrase, secret key or private key. They are read
     * with secret() instead of post(): see there.
     */
    private const SECRET_FIELDS = array('passphrase', 'secret_key', 'sftp_password', 'sftp_key', 'sftp_key_pass');

    /** POST fields that hold a URL; read with url(). */
    private const URL_FIELDS = array('endpoint', 'webhook', 'url', 'old_url', 'new_url');

    /**
     * Reads a POST field as a sanitized single-line text value. Call only after guard()
     * (or, for the job tick and cancel, before the job token is checked).
     */
    private static function post(string $key, string $default = ''): string {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in guard(), or the job token is checked by the caller.
        return isset($_POST[$key]) && is_scalar($_POST[$key]) ? sanitize_text_field(wp_unslash((string) $_POST[$key])) : $default;
    }

    /**
     * Reads a POST field holding a URL, sanitized with esc_url_raw(). Call only after guard().
     */
    private static function url(string $key): string {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in guard().
        return isset($_POST[$key]) && is_scalar($_POST[$key]) ? esc_url_raw(wp_unslash((string) $_POST[$key])) : '';
    }

    /**
     * Reads a password, passphrase, cloud secret key or SSH private key. Call only after guard().
     *
     * These are not passed through a text sanitizer on purpose: it would strip characters
     * such as "<", "%41" or line breaks that are valid in a password or a key, and the value
     * would then no longer match. Such a value is never output, stored in plain text or put
     * into a query: it is only handed to the encryption / SFTP code and saved sealed
     * (encrypted) with Crypto::seal().
     */
    private static function secret(string $key): string {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified in guard(); a secret must be kept byte for byte (see above).
        return isset($_POST[$key]) && is_scalar($_POST[$key]) ? (string) wp_unslash($_POST[$key]) : '';
    }

    private static function flag(string $key, bool $default = false): bool {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in guard().
        return isset($_POST[$key]) ? MigratorEngine::truthy(self::post($key)) : $default;
    }

    private static function fail(\Throwable $e): void {
        $status = $e instanceof \InvalidArgumentException ? 400 : 500;
        wp_send_json_error(array('message' => Plugin::errorText($e)), $status);
    }

    /**
     * @return array<string, mixed>
     */
    private static function jobPayload(Job $job, bool $withToken): array {
        $data = $job->toArray();
        if ($withToken) {
            $data['token'] = $job->token;
        }
        return $data;
    }

    /* Jobs ---------------------------------------------------------------- */

    public static function jobStart(): void {
        self::guard();

        try {
            $type = sanitize_key(self::post('type'));
            switch ($type) {
                case 'export':
                    $options = array(
                        'export_type'                => sanitize_key(self::post('export_type', 'full')),
                        'multisite_mode'             => self::post('multisite_mode') === 'subsite' ? 'subsite' : 'entire_network',
                        'subsite_id'                 => absint(self::post('subsite_id', '0')),
                        'convert_subsite_standalone' => self::flag('convert_subsite_standalone'),
                        'exclude_spam'               => self::flag('exclude_spam'),
                        'exclude_revisions'          => self::flag('exclude_revisions'),
                        'exclude_transients'         => self::flag('exclude_transients'),
                        'encrypt'                    => self::flag('encrypt'),
                        'passphrase'                 => self::secret('passphrase'),
                        'upload'                     => self::flag('upload'),
                        'delete_local'               => self::flag('delete_local'),
                        'push_key'                   => self::flag('push') ? self::post('push_key') : '',
                        'push_restore'               => self::flag('push_restore'),
                    );
                    foreach (MigratorEngine::COMPONENTS as $key) {
                        $options['include_' . $key] = self::flag('include_' . $key);
                    }
                    $job = MigratorEngine::startExport($options);
                    break;

                case 'restore':
                    $options = array(
                        'old_url'            => self::url('old_url'),
                        'new_url'            => self::url('new_url'),
                        'old_network_domain' => sanitize_text_field(self::post('old_network_domain')),
                        'new_network_domain' => sanitize_text_field(self::post('new_network_domain')),
                        'isolate_conflicts'  => self::flag('isolate_conflicts', false),
                        'allow_damaged'      => self::flag('allow_damaged', false),
                        'passphrase'         => self::secret('passphrase'),
                    );
                    foreach (MigratorEngine::COMPONENTS as $key) {
                        $options['restore_' . $key] = self::flag('restore_' . $key);
                    }
                    $job = MigratorEngine::startRestore(sanitize_file_name(self::post('filename')), $options);
                    break;

                case 'upload':
                    $job = MigratorEngine::startUpload(sanitize_file_name(self::post('filename')));
                    break;

                case 'download':
                    $job = MigratorEngine::startDownload(sanitize_file_name(self::post('filename')));
                    break;

                case 'pull':
                    $job = MigratorEngine::startPull(self::post('key'), array('export_type' => sanitize_key(self::post('export_type', 'full'))));
                    break;

                case 'link_import':
                    $job = MigratorEngine::startLinkImport(self::url('url'));
                    break;

                default:
                    throw new \InvalidArgumentException(esc_html__('Unknown job type.', 'slice-backup'));
            }

            MigratorEngine::scheduleBackgroundTick($job);
            wp_send_json_success(self::jobPayload($job, true));
        } catch (\Throwable $e) {
            self::fail($e);
        }
    }

    /**
     * Advances the active job. Authorized by the job token (no nonce, works without a session).
     */
    public static function jobTick(): void {
        // Authorized by the job's secret token, or by a recent signature made from it (background
        // ticks send the signature, never the token), checked right below.
        $id    = self::post('job');
        $token = self::post('token');

        $job = Job::load($id);
        if ($job === null || !($job->checkToken($token) || $job->checkTickSignature(self::post('sig'), (int) self::post('ts')))) {
            wp_send_json_error(array('message' => __('Unknown or expired job.', 'slice-backup')), 403);
        }

        if ($job->status === 'running') {
            $job = MigratorEngine::tick($job, (float) Plugin::settings()['step_seconds']);
        }
        wp_send_json_success(self::jobPayload($job, false));
    }

    /**
     * The active job (with its token, so a reloaded page can keep driving it), or a finished job by ID.
     */
    public static function jobStatus(): void {
        self::guard();
        $id  = self::post('job');
        $job = $id !== '' ? Job::load($id) : Job::active();
        wp_send_json_success(array('job' => $job !== null ? self::jobPayload($job, $job->status === 'running') : null));
    }

    public static function jobCancel(): void {
        // Authorized by the job's secret token, checked right below, or else by guard().
        $id    = self::post('job');
        $token = self::post('token');
        if ($id !== '' && $token !== '') {
            $job = Job::load($id);
            if ($job !== null && $job->checkToken($token)) {
                if ($job->status === 'running') {
                    MigratorEngine::cancel($job);
                }
                wp_send_json_success(array('cancelled' => true));
            }
        }

        self::guard();
        $job = Job::active();
        if ($job !== null) {
            MigratorEngine::cancel($job);
        }
        wp_send_json_success(array('cancelled' => $job !== null));
    }

    public static function scheduleNow(): void {
        self::guard();
        try {
            if (!Plugin::settings()['schedule']['enabled']) {
                throw new \InvalidArgumentException(esc_html__('Turn on scheduled backups first.', 'slice-backup'));
            }
            $schedule = Plugin::settings()['schedule'];
            $job      = MigratorEngine::startExport(
                array(
                    'export_type'        => (string) $schedule['preset'],
                    'encrypt'            => !empty($schedule['encrypt']),
                    'upload'             => !empty($schedule['upload']),
                    'delete_local'       => !empty($schedule['upload']) && !empty($schedule['delete_local']),
                    'exclude_spam'       => true,
                    'exclude_transients' => true,
                ),
                'schedule'
            );
            MigratorEngine::scheduleBackgroundTick($job);
            wp_send_json_success(self::jobPayload($job, true));
        } catch (\Throwable $e) {
            self::fail($e);
        }
    }

    /* Bundles -------------------------------------------------------------- */

    public static function listBundles(): void {
        self::guard();

        try {
            $bundles = Storage::listBundles();
            $total   = 0.0;
            foreach ($bundles as $bundle) {
                $total += (float) $bundle['sizeBytes'];
            }
            wp_send_json_success(
                array(
                    'bundles'        => $bundles,
                    'totalSize'      => size_format($total, 1),
                    'currentSiteUrl' => untrailingslashit((string) get_option('siteurl')),
                    'cloudReady'     => Cloud::isConfigured(),
                )
            );
        } catch (\Throwable $e) {
            self::fail($e);
        }
    }

    public static function inspect(): void {
        global $wpdb;
        self::guard();

        try {
            $name      = sanitize_file_name(self::post('filename'));
            $path      = Storage::path($name);
            $encrypted = Crypto::isEncryptedFile($path);
            $warnings  = array();
            $raw       = null;

            if ($encrypted) {
                $passphrase = self::secret('passphrase');
                if ($passphrase === '') {
                    $passphrase = Plugin::storedPassphrase();
                }
                if ($passphrase === '') {
                    wp_send_json_success(array('filename' => $name, 'formattedSize' => size_format(Storage::filesize($path), 1), 'encrypted' => true, 'needsPassphrase' => true, 'manifest' => null, 'warnings' => array()));
                }
                try {
                    $raw = Crypto::readEncryptedManifest($path, $passphrase);
                } catch (\Throwable $e) {
                    wp_send_json_success(array('filename' => $name, 'formattedSize' => size_format(Storage::filesize($path), 1), 'encrypted' => true, 'needsPassphrase' => true, 'passphraseError' => Plugin::errorText($e), 'manifest' => null, 'warnings' => array()));
                }
            } else {
                $raw = Storage::readManifest($path);
            }

            $manifest = Storage::summarizeManifest($raw);

            if (!$encrypted && Storage::wasEncrypted($name)) {
                $warnings[] = Storage::downgradeMessage();
            }

            if ($manifest === null) {
                $warnings[] = __('This file has no bundle.json manifest, so its contents and source site are unknown. It may not be a Slice Backup bundle.', 'slice-backup');
            } else {
                if ($manifest['isMultisite'] && !is_multisite()) {
                    $warnings[] = __('This bundle was made from a multisite network, but this site is a single site. Only the main site will work after restoring.', 'slice-backup');
                }
                if (!$manifest['isMultisite'] && is_multisite()) {
                    $warnings[] = __('This bundle is from a single site, but this is a multisite network. Restoring the database replaces the main site and the network\'s users table.', 'slice-backup');
                }
                if ($manifest['multisiteMode'] === 'subsite' && !$manifest['standalone']) {
                    $warnings[] = __('This bundle holds one network site plus the whole network\'s users table. Restoring it overwrites all network users.', 'slice-backup');
                }
                if ($manifest['tablePrefix'] !== '' && $manifest['tablePrefix'] !== $wpdb->base_prefix) {
                    $warnings[] = sprintf(
                        /* translators: 1: bundle table prefix, 2: this site's prefix. */
                        __('The bundle uses table prefix "%1$s"; it will be converted to this site\'s prefix "%2$s" automatically.', 'slice-backup'),
                        $manifest['tablePrefix'],
                        $wpdb->base_prefix
                    );
                }
                if ($manifest['phpVersion'] !== '' && (int) $manifest['phpVersion'] < 8 && (int) PHP_VERSION >= 8) {
                    $warnings[] = sprintf(
                        /* translators: 1: source PHP version, 2: this server's PHP version. */
                        __('The source site ran PHP %1$s and this server runs PHP %2$s. Old plugins or themes may not work; the compatibility check lists them, and deactivates them only if you tick that option.', 'slice-backup'),
                        $manifest['phpVersion'],
                        PHP_VERSION
                    );
                }
                if ($manifest['wpVersion'] !== '' && version_compare($manifest['wpVersion'], get_bloginfo('version'), '>') && !in_array('wp_core', $manifest['components'], true)) {
                    $warnings[] = sprintf(
                        /* translators: 1: bundle WordPress version, 2: this site's WordPress version. */
                        __('The bundle is from WordPress %1$s, which is newer than this site (%2$s). Update WordPress first, or the database may not match.', 'slice-backup'),
                        $manifest['wpVersion'],
                        get_bloginfo('version')
                    );
                }
            }

            wp_send_json_success(
                array(
                    'filename'      => $name,
                    'formattedSize' => size_format(Storage::filesize($path), 1),
                    'encrypted'     => $encrypted,
                    'manifest'      => $manifest,
                    'warnings'      => $warnings,
                    // Which parts of a restore this server will let the plugin write (reasons name folders relative to WordPress).
                    'preflight'     => self::preflightReport(),
                )
            );
        } catch (\Throwable $e) {
            self::fail($e);
        }
    }

    /**
     * The restore preflight for the screen. A failure here must not break reading the backup: the
     * server checks again when the restore starts.
     *
     * @return array<string, array{status: string, reason: string}>
     */
    private static function preflightReport(): array {
        try {
            return RestorePreflight::report();
        } catch (\Throwable $e) {
            return array();
        }
    }

    public static function delete(): void {
        self::guard();
        try {
            $name = sanitize_file_name(self::post('file'));
            if (!Storage::delete($name)) {
                throw new \RuntimeException(esc_html__('The file could not be deleted. Check the folder permissions.', 'slice-backup'));
            }
            wp_send_json_success(array('deleted' => $name));
        } catch (\Throwable $e) {
            self::fail($e);
        }
    }

    /**
     * Receives one piece of an upload and appends it (see the readme for the protocol).
     */
    public static function uploadChunk(): void {
        self::guard();

        try {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Verified in guard(); tmp_name is a server path.
            $tmp = isset($_FILES['chunk']['tmp_name']) ? (string) $_FILES['chunk']['tmp_name'] : '';
            if ($tmp === '' || !is_uploaded_file($tmp)) {
                throw new \InvalidArgumentException(esc_html__('No upload data was received. The piece may exceed the server upload limit.', 'slice-backup'));
            }

            $result = Storage::receiveChunk(self::post('upload_id'), (float) self::post('offset', '0'), (float) self::post('total_size', '0'), self::post('filename'), $tmp);
            if (isset($result['expected'])) {
                wp_send_json_error(array('code' => 'offset_mismatch', 'expected' => $result['expected'], 'message' => __('Upload out of sync; resuming.', 'slice-backup')), 409);
            }
            wp_send_json_success($result);
        } catch (\Throwable $e) {
            self::fail($e);
        }
    }

    /* Settings ------------------------------------------------------------- */

    public static function saveSettings(): void {
        self::guard();

        try {
            $section = sanitize_key(self::post('section', 'general'));
            $input   = array();
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in guard().
            foreach (array_keys($_POST) as $key) {
                $key = sanitize_key((string) $key);
                if (in_array($key, self::SECRET_FIELDS, true)) {
                    $input[$key] = self::secret($key);
                } elseif (in_array($key, self::URL_FIELDS, true)) {
                    $input[$key] = self::url($key);
                } else {
                    $input[$key] = self::post($key);
                }
            }
            Plugin::saveSettings($input, $section);
            wp_send_json_success(
                array(
                    'settings'   => Plugin::publicSettings(),
                    'nextRun'    => Scheduler::nextRun(),
                    'nextRunSite' => Scheduler::nextRun() ? Plugin::siteTime((int) Scheduler::nextRun()) : '',
                    'cloudReady' => Cloud::isConfigured(),
                    'message'    => __('Settings saved.', 'slice-backup'),
                )
            );
        } catch (\Throwable $e) {
            self::fail($e);
        }
    }

    public static function cloudTest(): void {
        self::guard();

        try {
            $saved  = Cloud::config();
            $host   = trim(sanitize_text_field(self::post('sftp_host')));
            $port   = max(1, min(65535, absint(self::post('sftp_port', '22'))));
            // Secret fields left empty mean "keep the saved value", but only for the server or endpoint
            // the value was saved for: it is never sent to a different one.
            $sameServer = $host === (string) $saved['sftp_host'] && $port === (int) $saved['sftp_port'];
            $sameTarget = sanitize_key(self::post('provider')) === (string) $saved['provider'] && self::url('endpoint') === (string) $saved['endpoint'];
            $shownFingerprint = self::post('sftp_fingerprint');
            if (preg_match('#^SHA256:[A-Za-z0-9+/]{43}$#', $shownFingerprint) !== 1) {
                $shownFingerprint = '';
            }
            $secret = static function (string $field) use ($saved, $sameServer, $sameTarget): string {
                $value = self::secret($field);
                if ($value !== '') {
                    return $value;
                }
                $keep = strpos($field, 'sftp_') === 0 ? $sameServer : $sameTarget;
                return $keep ? (string) ($saved[$field] ?? '') : '';
            };
            $config = array(
                'provider'         => sanitize_key(self::post('provider')),
                'access_key'       => sanitize_text_field(self::post('access_key')),
                'secret_key'       => $secret('secret_key'),
                'bucket'           => sanitize_text_field(self::post('bucket')),
                'region'           => sanitize_text_field(self::post('region')),
                'endpoint'         => self::url('endpoint'),
                'account_id'       => sanitize_text_field(self::post('account_id')),
                'path_style'       => self::flag('path_style', true),
                'endpoint_private_ok' => self::flag('endpoint_private_ok'),
                'path'             => Cloud::cleanPath(sanitize_key(self::post('provider')), self::post('path')),
                'sftp_host'        => $host,
                'sftp_port'        => $port,
                'sftp_user'        => sanitize_text_field(self::post('sftp_user')),
                'sftp_auth'        => self::post('sftp_auth') === 'key' ? 'key' : 'password',
                'sftp_password'    => $secret('sftp_password'),
                'sftp_key'         => $secret('sftp_key'),
                'sftp_key_pass'    => $secret('sftp_key_pass'),
                // A changed host must be verified from scratch.
                // The saved fingerprint for the same server; otherwise the one the admin was shown by the first test.
                'sftp_fingerprint' => ($sameServer && !self::flag('sftp_forget_key') && (string) $saved['sftp_fingerprint'] !== '') ? (string) $saved['sftp_fingerprint'] : $shownFingerprint,
                'dropbox_app_key'  => sanitize_text_field(self::post('dropbox_app_key')),
                'dropbox_refresh'  => (string) $saved['dropbox_refresh'],
                'dropbox_account'  => (string) $saved['dropbox_account'],
            );
            wp_send_json_success(Cloud::test($config));
        } catch (\Throwable $e) {
            self::fail($e);
        }
    }

    public static function cloudList(): void {
        self::guard();
        try {
            if (!Cloud::isConfigured()) {
                wp_send_json_success(array('configured' => false, 'items' => array()));
            }
            $items = array();
            foreach (Cloud::listBundles() as $object) {
                $items[] = array(
                    'filename'      => $object['filename'],
                    'sizeBytes'     => $object['size'],
                    'formattedSize' => size_format($object['size'], 1),
                    'modified'      => $object['modified'],
                    'modifiedDate'  => wp_date((string) get_option('date_format') . ' ' . (string) get_option('time_format'), $object['modified']),
                );
            }
            wp_send_json_success(
                array(
                    'configured' => true,
                    'items'      => $items,
                    'label'      => Cloud::describe(),
                )
            );
        } catch (\Throwable $e) {
            self::fail($e);
        }
    }

    public static function cloudDelete(): void {
        self::guard();
        try {
            Cloud::delete(sanitize_file_name(self::post('file')));
            wp_send_json_success(array('deleted' => true));
        } catch (\Throwable $e) {
            self::fail($e);
        }
    }

    /* Site-to-site transfer ------------------------------------------------ */

    public static function peerKey(): void {
        self::guard();
        $key = Peer::generateKey(absint(self::post('hours', '1')));
        // A key for a site without https is refused by the sender (see Peer::parseKey): say so now, not after it is pasted.
        $warning = strpos(rest_url(), 'https://') !== 0 && !Peer::allowInsecure()
            ? __('This site does not use https, so the other site will refuse this key. Move this site to https first.', 'slice-backup')
            : '';
        wp_send_json_success(array('key' => $key, 'expires' => (int) Plugin::settings()['peer']['expires'], 'warning' => $warning));
    }

    public static function peerRevoke(): void {
        self::guard();
        Peer::revoke();
        wp_send_json_success(array('revoked' => true));
    }

    public static function peerCheck(): void {
        self::guard();
        try {
            $info = Peer::ping(Peer::parseKey(self::post('key')));
            wp_send_json_success(
                array(
                    'site'    => (string) ($info['site'] ?? ''),
                    'name'    => (string) ($info['name'] ?? ''),
                    'version' => (string) ($info['version'] ?? ''),
                    'wp'      => (string) ($info['wp'] ?? ''),
                    'php'     => (string) ($info['php'] ?? ''),
                    'busy'    => !empty($info['busy']),
                )
            );
        } catch (\Throwable $e) {
            self::fail($e);
        }
    }

    /* Dropbox -------------------------------------------------------------- */

    /**
     * Starts the Dropbox connection: remembers a PKCE verifier and returns the approval URL.
     */
    public static function dropboxStart(): void {
        self::guard();
        $appKey = sanitize_text_field(self::post('app_key'));
        if ($appKey === '') {
            wp_send_json_error(array('message' => __('Enter your Dropbox app key first.', 'slice-backup')), 400);
        }
        $verifier = DropboxDestination::newVerifier();
        set_transient('slice_backup_dropbox_pkce_' . get_current_user_id(), Crypto::seal($verifier . '|' . $appKey), 30 * MINUTE_IN_SECONDS);
        wp_send_json_success(array('url' => DropboxDestination::authorizeUrl($appKey, $verifier)));
    }

    /**
     * Finishes the Dropbox connection with the code the user pasted.
     */
    public static function dropboxFinish(): void {
        self::guard();
        try {
            $stored = Crypto::open((string) get_transient('slice_backup_dropbox_pkce_' . get_current_user_id()));
            if ($stored === '' || strpos($stored, '|') === false) {
                throw new \InvalidArgumentException(esc_html__('The connection request expired. Click "Connect Dropbox" again.', 'slice-backup'));
            }
            list($verifier, $appKey) = explode('|', $stored, 2);
            $result = DropboxDestination::exchangeCode($appKey, sanitize_text_field(self::post('code')), $verifier);
            delete_transient('slice_backup_dropbox_pkce_' . get_current_user_id());

            $s                             = Plugin::settings();
            $s['cloud']['provider']        = 'dropbox';
            $s['cloud']['dropbox_app_key'] = $appKey;
            Plugin::replaceSettings($s);
            Plugin::saveDropboxConnection($result['refresh'], $result['account']);

            wp_send_json_success(
                array(
                    'account' => $result['account'],
                    /* translators: %s: Dropbox account name. */
                    'message' => sprintf(__('Dropbox connected: %s', 'slice-backup'), $result['account'] !== '' ? $result['account'] : __('account linked', 'slice-backup')),
                )
            );
        } catch (\Throwable $e) {
            self::fail($e);
        }
    }

    /* Misc ----------------------------------------------------------------- */

    public static function estimate(): void {
        self::guard();

        // Shown next to the estimate so a backup that may not fit is noticed before it starts.
        $free = false;
        try {
            $free = function_exists('disk_free_space') ? @disk_free_space(Storage::dir()) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Not available on every host; the screen then shows nothing.
        } catch (\Throwable $e) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
            // The estimate is still useful without the free space.
        }

        wp_send_json_success(
            array(
                'sizes'     => SystemCheck::estimateSizes(),
                'freeBytes' => $free === false ? null : (float) $free,
            )
        );
    }

    public static function lastReport(): void {
        self::guard();
        $report = get_site_option(Plugin::OPTION_REPORT);
        if (is_array($report)) {
            // Rebuilt for this request: the stored nonce may have been created by an
            // unauthenticated background request when the restore finished, and would not
            // verify for whoever is viewing the report now.
            $report['logUrl'] = RestoreLog::downloadUrl((string) ($report['logFile'] ?? ''));
        }
        wp_send_json_success(array('report' => is_array($report) ? $report : null));
    }

    /**
     * Whether a safety copy from the last restore is available, and what it covers.
     */
    public static function rollbackInfo(): void {
        self::guard();
        wp_send_json_success(array('rollback' => RestoreRollback::info()));
    }

    /**
     * Puts the site back as it was before the last restore.
     */
    public static function rollbackUndo(): void {
        self::guard();
        try {
            $result = RestoreRollback::undo();
            wp_send_json_success(array(
                'message' => sprintf(
                    /* translators: 1: number of tables, 2: number of folders. */
                    __('Restore undone: %1$d database tables and %2$d plugin/theme folders were put back.', 'slice-backup'),
                    $result['tables'],
                    $result['folders']
                ),
            ));
        } catch (\Throwable $e) {
            self::fail($e);
        }
    }

    /**
     * Deletes the safety copy of the last restore to free up space.
     */
    public static function rollbackDiscard(): void {
        self::guard();
        try {
            $result = RestoreRollback::discard();
            wp_send_json_success(array(
                'message' => sprintf(
                    /* translators: 1: number of tables, 2: number of folders. */
                    __('Safety copy deleted: %1$d database tables and %2$d plugin/theme folders were removed.', 'slice-backup'),
                    $result['tables'],
                    $result['folders']
                ),
            ));
        } catch (\Throwable $e) {
            self::fail($e);
        }
    }

    /**
     * Streams a saved restore/backup log. Uses its own nonce because the link is opened
     * directly by the browser.
     */
    public static function logDownload(): void {
        if (!Plugin::currentUserCan()) {
            wp_die(esc_html__('You do not have permission to download reports.', 'slice-backup'), '', array('response' => 403));
        }
        $nonce = isset($_GET['nonce']) ? sanitize_text_field(wp_unslash($_GET['nonce'])) : '';
        if (!wp_verify_nonce($nonce, 'slice_backup_log_download')) {
            wp_die(esc_html__('This download link has expired. Reload the page and try again.', 'slice-backup'), '', array('response' => 403));
        }
        $name = isset($_GET['file']) && is_scalar($_GET['file']) ? sanitize_file_name(wp_unslash((string) $_GET['file'])) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        try {
            $path = RestoreLog::path($name);
        } catch (\Throwable $e) {
            wp_die(esc_html(Plugin::errorText($e)), '', array('response' => 404));
        }
        Storage::streamFile($path, 'text/plain; charset=utf-8');
    }

    public static function probe(): void {
        self::guard();
        wp_send_json_success(array('row' => SystemCheck::webAccessProbe(self::flag('force'))));
    }

    /**
     * Changes redirect rules or the moved-address map and returns the new state. The operation is
     * checked against a fixed list in Redirects::apply(); the rule text is validated there.
     */
    public static function redirects(): void {
        self::guard();
        try {
            $state = Redirects::apply(
                self::post('op'),
                array(
                    'host'              => self::post('host'),
                    // As typed: sanitize_text_field() would remove %xx codes and so widen the rule. Redirects::normalizePrefix() checks it.
                    'prefix'            => isset($_POST['prefix']) && is_scalar($_POST['prefix']) ? trim((string) wp_unslash($_POST['prefix'])) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked in guard(); only a fixed set of characters is accepted.
                    'id'                => self::post('id'),
                    'active'            => self::post('active'),
                    'include_suggested' => self::post('include_suggested'),
                )
            );
            wp_send_json_success(array('state' => $state));
        } catch (\Throwable $e) {
            self::fail($e);
        }
    }

    /**
     * Sends a few test requests to this site through the active redirects and returns what happened.
     */
    public static function redirectsTest(): void {
        self::guard();
        try {
            wp_send_json_success(RedirectTools::test());
        } catch (\Throwable $e) {
            self::fail($e);
        }
    }

    /**
     * Sends the old and new addresses from the latest address check as a CSV file (for a spreadsheet or
     * for the old server's redirect rules). Uses the download nonce because the browser opens the link.
     */
    public static function redirectMapCsv(): void {
        if (!Plugin::currentUserCan()) {
            wp_die(esc_html__('You do not have permission to download this file.', 'slice-backup'), '', array('response' => 403));
        }
        $nonce = isset($_GET['nonce']) ? sanitize_text_field(wp_unslash($_GET['nonce'])) : '';
        if (!wp_verify_nonce($nonce, 'slice_backup_download')) {
            wp_die(esc_html__('This download link has expired. Reload the page and try again.', 'slice-backup'), '', array('response' => 403));
        }
        $summary = UrlCheck::summary();
        if ($summary === null || $summary['bundle'] === '') {
            wp_die(esc_html__('There is no address report yet.', 'slice-backup'), '', array('response' => 404));
        }
        $bundle = (string) $summary['bundle'];
        $rows   = array_merge(
            UrlCheck::rows($bundle, 'moved', UrlCheck::MAX_ROWS),
            UrlCheck::rows($bundle, 'suggested', UrlCheck::MAX_ROWS)
        );
        $homes = array(); // On a network every site has its own address.
        if (is_multisite()) {
            foreach (array_unique(array_column($rows, 'b')) as $blog) {
                if ((int) $blog > 0) {
                    $homes[(int) $blog] = (string) get_home_url((int) $blog);
                }
            }
        }
        $lines = RedirectTools::mapRows($rows, (string) $summary['change']['oldBase'], (string) home_url(), $homes);

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="redirect-map.csv"');
        header('X-Content-Type-Options: nosniff');
        $out = fopen('php://output', 'wb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        if (!$out) {
            exit;
        }
        $safe = static function (string $cell): string {
            // A spreadsheet runs a cell that starts with one of these as a formula.
            return $cell !== '' && strpbrk($cell[0], "=+-@\t\r") !== false ? "'" . $cell : $cell;
        };
        fputcsv($out, array('old_address', 'new_address', 'match'));
        foreach ($lines as $line) {
            fputcsv($out, array($safe($line[0]), $safe($line[1]), $line[2]));
        }
        fclose($out); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        exit;
    }

    /**
     * Sends the latest address check as a CSV file. Uses the download nonce because the link is
     * opened by the browser. The report is whichever check is stored, never a name from the request.
     */
    public static function urlCheckCsv(): void {
        if (!Plugin::currentUserCan()) {
            wp_die(esc_html__('You do not have permission to download this report.', 'slice-backup'), '', array('response' => 403));
        }
        $nonce = isset($_GET['nonce']) ? sanitize_text_field(wp_unslash($_GET['nonce'])) : '';
        if (!wp_verify_nonce($nonce, 'slice_backup_download')) {
            wp_die(esc_html__('This download link has expired. Reload the page and try again.', 'slice-backup'), '', array('response' => 403));
        }
        $summary = UrlCheck::summary();
        if ($summary === null || $summary['bundle'] === '') {
            wp_die(esc_html__('There is no address report yet.', 'slice-backup'), '', array('response' => 404));
        }

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="address-check.csv"');
        header('X-Content-Type-Options: nosniff');
        $out = fopen('php://output', 'wb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        if (!$out) {
            exit;
        }
        $safe = static function (string $cell): string {
            // A spreadsheet runs a cell that starts with one of these as a formula.
            return $cell !== '' && strpbrk($cell[0], "=+-@\t\r") !== false ? "'" . $cell : $cell;
        };
        fputcsv($out, array('status', 'type', 'id', 'old_path', 'new_path', 'note'));
        $labels = array('moved' => 'moved', 'suggested' => 'suggested (review)', 'unresolved' => 'not found');
        foreach ($labels as $class => $label) {
            foreach (UrlCheck::rows((string) $summary['bundle'], $class, UrlCheck::MAX_ROWS) as $row) {
                fputcsv($out, array($label, $safe($row['t']), (string) $row['i'], $safe($row['p']), $safe($row['n']), $safe($row['r'])));
            }
        }
        fclose($out); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        exit;
    }

    /**
     * Streams a bundle. Uses its own nonce because the link is opened by the browser.
     */
    public static function download(): void {
        if (!Plugin::currentUserCan()) {
            wp_die(esc_html__('You do not have permission to download bundles.', 'slice-backup'), '', array('response' => 403));
        }
        $nonce = isset($_GET['nonce']) ? sanitize_text_field(wp_unslash($_GET['nonce'])) : '';
        if (!wp_verify_nonce($nonce, 'slice_backup_download')) {
            wp_die(esc_html__('This download link has expired. Reload the Backups page and try again.', 'slice-backup'), '', array('response' => 403));
        }

        $name = isset($_GET['file']) && is_scalar($_GET['file']) ? sanitize_file_name(wp_unslash((string) $_GET['file'])) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        try {
            $path = Storage::path($name);
        } catch (\Throwable $e) {
            wp_die(esc_html(Plugin::errorText($e)), '', array('response' => 404));
        }

        Storage::streamFile($path);
    }
}
