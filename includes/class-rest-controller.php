<?php
/**
 * REST API for headless automation (authenticate with Application Passwords).
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Routes under /wp-json/slice-backup/v1/.
 */
final class RestController {
    public const NAMESPACE_V1 = 'slice-backup/v1';

    public static function init(): void {
        add_action('rest_api_init', array(__CLASS__, 'registerRoutes'));
        add_filter('rest_pre_serve_request', array(__CLASS__, 'serveRaw'), 10, 3);
    }

    public static function registerRoutes(): void {
        $permission = array(__CLASS__, 'checkPermission');

        register_rest_route(
            self::NAMESPACE_V1,
            '/export',
            array(
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => array(__CLASS__, 'export'),
                'permission_callback' => $permission,
            )
        );
        register_rest_route(
            self::NAMESPACE_V1,
            '/restore',
            array(
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => array(__CLASS__, 'restore'),
                'permission_callback' => $permission,
                'args'                => array(
                    'filename' => array(
                        'type'              => 'string',
                        'required'          => true,
                        'sanitize_callback' => 'sanitize_file_name',
                    ),
                ),
            )
        );
        register_rest_route(
            self::NAMESPACE_V1,
            '/backups',
            array(
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => array(__CLASS__, 'listBundles'),
                'permission_callback' => $permission,
            )
        );
        register_rest_route(
            self::NAMESPACE_V1,
            '/delete_backup',
            array(
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => array(__CLASS__, 'delete'),
                'permission_callback' => $permission,
                'args'                => array(
                    'file' => array(
                        'type'              => 'string',
                        'required'          => true,
                        'sanitize_callback' => 'sanitize_file_name',
                    ),
                ),
            )
        );
        register_rest_route(
            self::NAMESPACE_V1,
            '/settings',
            array(
                array(
                    'methods'             => \WP_REST_Server::READABLE,
                    'callback'            => array(__CLASS__, 'getSettings'),
                    'permission_callback' => $permission,
                ),
                array(
                    'methods'             => \WP_REST_Server::CREATABLE,
                    'callback'            => array(__CLASS__, 'saveSettings'),
                    'permission_callback' => $permission,
                ),
            )
        );
        // Site-to-site transfer routes (HMAC-signed with the transfer key).
        $signed = array(Peer::class, 'verify');
        foreach (array('ping', 'upload', 'restore', 'export', 'download') as $route) {
            register_rest_route(
                self::NAMESPACE_V1,
                '/peer/' . $route,
                array(
                    'methods'             => \WP_REST_Server::CREATABLE,
                    'callback'            => array(__CLASS__, 'peer' . ucfirst($route)),
                    'permission_callback' => $signed,
                )
            );
        }
        // Job progress is authorized by the job's own random token: a restore replaces the
        // database (and with it the transfer key), but the sender must keep following it.
        register_rest_route(
            self::NAMESPACE_V1,
            '/peer/job',
            array(
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => array(__CLASS__, 'peerJob'),
                'permission_callback' => array(__CLASS__, 'checkJobToken'),
            )
        );

        register_rest_route(
            self::NAMESPACE_V1,
            '/status',
            array(
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => array(__CLASS__, 'status'),
                'permission_callback' => $permission,
            )
        );
    }

    /**
     * Cookie-authenticated requests are nonce-checked by WordPress core; other auth
     * methods (Application Passwords) are handled by core as well.
     *
     * @return true|\WP_Error
     */
    public static function checkPermission() {
        if (Plugin::currentUserCan()) {
            return true;
        }
        return new \WP_Error('rest_forbidden', __('You do not have permission to do this.', 'slice-backup'), array('status' => rest_authorization_required_code()));
    }

    /**
     * @return array<string, mixed>
     */
    private static function params(\WP_REST_Request $request): array {
        $params = $request->get_json_params();
        if (!is_array($params) || empty($params)) {
            $params = $request->get_params();
        }
        return is_array($params) ? $params : array();
    }

    private static function error(\Throwable $e): \WP_Error {
        return new \WP_Error('slice_backup_error', Plugin::errorText($e), array('status' => $e instanceof \InvalidArgumentException ? 400 : 500));
    }

    /**
     * @return \WP_REST_Response|\WP_Error
     */
    public static function export(\WP_REST_Request $request) {
        try {
            $result                = (new MigratorEngine())->executeExport(self::params($request));
            $result['downloadUrl'] = Storage::downloadUrl($result['bundleFile']);
            return rest_ensure_response($result);
        } catch (\Throwable $e) {
            return self::error($e);
        }
    }

    /**
     * @return \WP_REST_Response|\WP_Error
     */
    public static function restore(\WP_REST_Request $request) {
        try {
            $params = self::params($request);
            return rest_ensure_response((new MigratorEngine())->executeRestore((string) $request->get_param('filename'), $params));
        } catch (\Throwable $e) {
            return self::error($e);
        }
    }

    /**
     * @return \WP_REST_Response|\WP_Error
     */
    public static function listBundles() {
        try {
            return rest_ensure_response(array('success' => true, 'backups' => Storage::listBundles()));
        } catch (\Throwable $e) {
            return self::error($e);
        }
    }

    /**
     * @return \WP_REST_Response|\WP_Error
     */
    public static function delete(\WP_REST_Request $request) {
        try {
            $deleted = Storage::delete((string) $request->get_param('file'));
            return rest_ensure_response(array('success' => $deleted));
        } catch (\Throwable $e) {
            return self::error($e);
        }
    }

    /**
     * @return \WP_REST_Response
     */
    public static function getSettings() {
        return rest_ensure_response(Plugin::publicSettings()); // Without the sealed secrets, as in the admin screen.
    }

    /**
     * @return \WP_REST_Response
     */
    public static function saveSettings(\WP_REST_Request $request) {
        Plugin::saveSettings(self::params($request));
        return rest_ensure_response(array('success' => true, 'settings' => Plugin::publicSettings()));
    }

    /* Site-to-site transfer ------------------------------------------------ */

    /**
     * @return \WP_REST_Response
     */
    public static function peerPing() {
        global $wpdb;
        return rest_ensure_response(
            array(
                'site'        => (string) get_option('siteurl'),
                'name'        => (string) get_bloginfo('name'),
                'version'     => SLICE_BACKUP_VERSION,
                'wp'          => get_bloginfo('version'),
                'php'         => PHP_VERSION,
                'multisite'   => is_multisite(),
                'prefix'      => (string) $wpdb->base_prefix,
                'chunkSize'   => min(Peer::CHUNK, Plugin::uploadChunkSize()),
                'busy'        => Job::active() !== null,
                'keyExpires'  => (int) Plugin::settings()['peer']['expires'],
            )
        );
    }

    /**
     * Receives one piece of a pushed bundle (raw body).
     *
     * @return \WP_REST_Response|\WP_Error
     */
    public static function peerUpload(\WP_REST_Request $request) {
        try {
            $result = Storage::receiveChunk(
                (string) $request->get_param('upload_id'),
                (float) $request->get_param('offset'),
                (float) $request->get_param('total'),
                (string) $request->get_param('filename'),
                null,
                (string) $request->get_body()
            );
            if (isset($result['expected'])) {
                return new \WP_Error('slice_backup_offset', 'offset_mismatch', array('status' => 409, 'expected' => $result['expected']));
            }
            return rest_ensure_response($result);
        } catch (\Throwable $e) {
            return self::error($e);
        }
    }

    /**
     * @return \WP_REST_Response|\WP_Error
     */
    public static function peerRestore(\WP_REST_Request $request) {
        try {
            $params  = (array) $request->get_json_params();
            $options = array(
                // Plugins and themes are only changed when the user ticks the option on this site's own
                // restore screen (or passes --isolate to WP-CLI), never because a request asks for it.
                'isolate_conflicts' => false,
                // A passphrase must reach the decryption step byte for byte, so it is not run through a
                // text sanitizer; the job keeps it only sealed (encrypted) and never outputs it.
                'passphrase'        => isset($params['passphrase']) && is_scalar($params['passphrase']) ? (string) $params['passphrase'] : '',
            );
            foreach (MigratorEngine::COMPONENTS as $key) {
                // Server config files and WordPress core are never restored at another site's
                // request, whatever it asks for: only this site's own administrator can do that.
                $options['restore_' . $key] = !in_array($key, array('root_files', 'wp_core'), true) && !empty($params['restore_' . $key]);
            }
            $job = MigratorEngine::startRestore(sanitize_file_name((string) ($params['filename'] ?? '')), $options, 'peer');
            MigratorEngine::scheduleBackgroundTick($job);
            // The push is over: from here the sender follows the job with the job's own token. The key
            // (which can run a restore) is not needed again, so it stops working now.
            Peer::revoke();
            return rest_ensure_response(array('id' => $job->id, 'token' => $job->token));
        } catch (\Throwable $e) {
            return self::error($e);
        }
    }

    /**
     * @return \WP_REST_Response|\WP_Error
     */
    public static function peerExport(\WP_REST_Request $request) {
        try {
            $params = (array) $request->get_json_params();
            $job    = MigratorEngine::startExport(
                array(
                    'export_type'        => sanitize_key((string) ($params['export_type'] ?? 'full')),
                    'exclude_spam'       => true,
                    'exclude_transients' => true,
                ),
                'peer'
            );
            MigratorEngine::scheduleBackgroundTick($job);
            return rest_ensure_response(array('id' => $job->id, 'token' => $job->token));
        } catch (\Throwable $e) {
            return self::error($e);
        }
    }

    /**
     * The job a /peer/job request names, if its token matches; null otherwise.
     */
    private static function tokenJob(\WP_REST_Request $request): ?Job {
        $params = $request->get_json_params();
        $params = is_array($params) ? $params : array();
        $id     = isset($params['id']) && is_scalar($params['id']) ? sanitize_text_field((string) $params['id']) : '';
        $token  = isset($params['token']) && is_scalar($params['token']) ? sanitize_text_field((string) $params['token']) : '';
        if ($id === '' || $token === '') {
            return null;
        }
        $job = Job::load($id);
        return $job !== null && $job->checkToken($token) ? $job : null;
    }

    /**
     * REST permission callback for /peer/job: the request must name an existing job and
     * carry that job's random 40-character token (compared in constant time). The token is
     * handed only to the site that started the job, over its HMAC-signed peer request.
     *
     * @return true|\WP_Error
     */
    public static function checkJobToken(\WP_REST_Request $request) {
        $job = self::tokenJob($request);
        if ($job === null) {
            return new \WP_Error('slice_backup_peer_denied', __('Unknown or expired job.', 'slice-backup'), array('status' => 403));
        }
        Peer::setResponseSecret($job->token); // The answer is signed with the job's token (see Peer::responseSignature()).
        return true;
    }

    /**
     * Advances and reports a job started by the other site. Authorized by checkJobToken().
     *
     * @return \WP_REST_Response|\WP_Error
     */
    public static function peerJob(\WP_REST_Request $request) {
        $job = self::tokenJob($request);
        if ($job === null) {
            return new \WP_Error('slice_backup_peer_denied', __('Unknown or expired job.', 'slice-backup'), array('status' => 403));
        }
        if ($job->status === 'running') {
            $job = MigratorEngine::tick($job, min(25.0, (float) Plugin::settings()['step_seconds']));
        }
        return rest_ensure_response($job->toArray());
    }

    /**
     * Sends a byte range of a bundle (raw body) so the other site can pull it.
     *
     * @return \WP_Error|void
     */
    public static function peerDownload(\WP_REST_Request $request) {
        try {
            $data = Storage::readRange(sanitize_file_name((string) $request->get_param('filename')), (float) $request->get_param('offset'), (int) $request->get_param('length'));
        } catch (\Throwable $e) {
            return self::error($e);
        }
        $response = new \WP_REST_Response($data, 200);
        $response->header('Content-Type', 'application/octet-stream');
        $response->header('X-Slice-Backup-Raw', '1');
        return $response;
    }

    /**
     * Sends peer/download responses as raw bytes instead of JSON.
     *
     * @param bool              $served
     * @param \WP_HTTP_Response $result
     */
    public static function serveRaw($served, $result, \WP_REST_Request $request): bool {
        $prefix = '/' . self::NAMESPACE_V1 . '/peer/';
        if ($served || !($result instanceof \WP_REST_Response) || strpos($request->get_route(), $prefix) !== 0) {
            return (bool) $served;
        }
        $secret = Peer::responseSecret();
        $nonce  = (string) $request->get_header('x_slice_backup_nonce');
        if ($secret === '' || $nonce === '') {
            return false; // Not an authorized request (or an error before that): WordPress sends the answer as it is.
        }

        $headers = $result->get_headers();
        $raw     = !empty($headers['X-Slice-Backup-Raw']) && is_string($result->get_data());
        // The body is built here (the same JSON WordPress would send) so that exactly these bytes are signed.
        $body = $raw ? (string) $result->get_data() : (string) wp_json_encode($result->get_data());
        $name = substr($request->get_route(), strlen($prefix));

        header('X-Slice-Backup-Response: ' . Peer::responseSignature($secret, $name, (int) $result->get_status(), $nonce, $body));
        header('Content-Length: ' . strlen($body));
        echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary bundle data, or JSON built by wp_json_encode().
        return true;
    }

    /**
     * @return \WP_REST_Response
     */
    public static function status() {
        return rest_ensure_response(
            array(
                'status'       => 'ready',
                'version'      => SLICE_BACKUP_VERSION,
                'php_version'  => PHP_VERSION,
                'is_multisite' => is_multisite(),
                'checks'       => SystemCheck::run(),
            )
        );
    }
}
