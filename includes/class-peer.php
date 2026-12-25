<?php
/**
 * Site-to-site transfer: push a bundle to another WordPress site, or pull one from it.
 *
 * The receiving site generates a transfer key (URL + key ID + 256-bit secret) that expires.
 * Every request is signed with HMAC-SHA256 over the method, route, timestamp, a random nonce
 * and the body hash; requests older than 5 minutes or with a reused nonce are rejected.
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Transfer keys, request signing and the HTTP client for site-to-site transfers.
 */
final class Peer {
    public const PREFIX      = 'slicebk1.';
    private const MAX_SKEW   = 300;
    public const CHUNK       = 8388608;

    /* Keys (receiving side) ------------------------------------------------ */

    /**
     * Creates a new transfer key for this site, replacing any previous one.
     */
    public static function generateKey(int $hours): string {
        $hours  = max(1, min(168, $hours));
        $id     = strtolower(wp_generate_password(12, false));
        $secret = self::b64url(random_bytes(32));

        $s         = Plugin::settings();
        $s['peer'] = array(
            'receive_enabled' => true,
            'key_id'          => $id,
            'secret_sealed'   => Crypto::seal($secret),
            'expires'         => time() + $hours * HOUR_IN_SECONDS,
        );
        Plugin::replaceSettings($s);

        return self::PREFIX . self::b64url(
            (string) wp_json_encode(
                array(
                    'u' => rest_url(RestController::NAMESPACE_V1 . '/'),
                    'k' => $id,
                    's' => $secret,
                )
            )
        );
    }

    /**
     * Whether keys for plain http sites and for addresses on a private network (two local
     * sites, an intranet) may be used. Off by default; turn it on for a development setup with
     * add_filter('slice_backup_peer_allow_insecure', '__return_true').
     */
    public static function allowInsecure(): bool {
        return (bool) apply_filters('slice_backup_peer_allow_insecure', false);
    }

    public static function revoke(): void {
        $s         = Plugin::settings();
        $s['peer'] = array('receive_enabled' => false, 'key_id' => '', 'secret_sealed' => '', 'expires' => 0);
        Plugin::replaceSettings($s);
    }

    /**
     * @return array{url: string, id: string, secret: string}
     * @throws \InvalidArgumentException When the key is malformed.
     */
    public static function parseKey(string $key): array {
        $key = trim(preg_replace('/\s+/', '', $key) ?? '');
        if (strpos($key, self::PREFIX) !== 0) {
            throw new \InvalidArgumentException(esc_html__('This is not a transfer key. Generate one on the other site on the Migration tab.', 'slice-backup'));
        }
        $json = base64_decode(strtr(substr($key, strlen(self::PREFIX)), '-_', '+/'), true); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
        $data = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($data) || empty($data['u']) || empty($data['k']) || empty($data['s']) || !is_string($data['u']) || !is_string($data['k']) || !is_string($data['s']) || preg_match('#^https?://#i', $data['u']) !== 1) {
            throw new \InvalidArgumentException(esc_html__('The transfer key is damaged. Copy it again.', 'slice-backup'));
        }
        // The key can restore plugins and the database on the other site and its bundles are not
        // encrypted on the way, so it is only used over https (see allowInsecure()).
        if (!self::allowInsecure() && stripos($data['u'], 'https://') !== 0) {
            throw new \InvalidArgumentException(esc_html__('This transfer key points to a site that does not use https, so it was refused: the bundle would travel unprotected. Put the other site on https and create a new key.', 'slice-backup'));
        }
        return array('url' => trailingslashit((string) $data['u']), 'id' => (string) $data['k'], 'secret' => (string) $data['s']);
    }

    /* Verification (receiving side) --------------------------------------- */

    /**
     * REST permission callback for signed peer routes.
     *
     * @return true|\WP_Error
     */
    public static function verify(\WP_REST_Request $request) {
        $deny = static function (string $message) {
            return new \WP_Error('slice_backup_peer_denied', $message, array('status' => 403));
        };

        $peer = Plugin::settings()['peer'];
        if (empty($peer['receive_enabled']) || (string) $peer['key_id'] === '') {
            return $deny(__('Site-to-site transfers are not enabled on this site.', 'slice-backup'));
        }
        if ((int) $peer['expires'] < time()) {
            return $deny(__('The transfer key has expired. Generate a new one on this site.', 'slice-backup'));
        }

        $id        = (string) $request->get_header('x_slice_backup_key');
        $timestamp = (int) $request->get_header('x_slice_backup_time');
        $nonce     = (string) $request->get_header('x_slice_backup_nonce');
        $signature = (string) $request->get_header('x_slice_backup_signature');

        if (!hash_equals((string) $peer['key_id'], $id)) {
            return $deny(__('Unknown transfer key.', 'slice-backup'));
        }
        if (abs(time() - $timestamp) > self::MAX_SKEW) {
            return $deny(__('The request is too old or the two servers\' clocks differ by more than 5 minutes.', 'slice-backup'));
        }
        if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/', $nonce)) {
            return $deny(__('Invalid request.', 'slice-backup'));
        }

        // "rest_route" is how WordPress addresses the route with plain permalinks, not a parameter the
        // sender added. The route itself is signed separately, from the one actually being served.
        $query = $request->get_query_params();
        unset($query['rest_route']);

        $secret   = Crypto::open((string) $peer['secret_sealed']);
        $expected = self::signature($secret, $request->get_method(), self::routeName($request->get_route()), $timestamp, $nonce, (string) $request->get_body(), self::canonicalQuery($query));
        if ($secret === '' || !hash_equals($expected, $signature)) {
            return $deny(__('Invalid transfer signature. Check that the key was copied completely.', 'slice-backup'));
        }

        // The answer to this request is signed with the same secret (see responseSignature()).
        self::$responseSecret = $secret;

        // Single use: a captured request cannot be replayed. The nonce is claimed with a single
        // INSERT IGNORE (see claimNonce()), so of two simultaneous copies exactly one succeeds.
        if (!self::claimNonce($nonce)) {
            return $deny(__('This request was already used.', 'slice-backup'));
        }

        return true;
    }

    /** @var string Secret the answer to the request being served is signed with ('' = not a signed request). */
    private static $responseSecret = '';

    /**
     * Sets the secret the answer to the current request is signed with. A request authorized by a
     * job token (the progress route) answers with a signature made from that token, because the
     * transfer key may have been revoked by then.
     */
    public static function setResponseSecret(string $secret): void {
        self::$responseSecret = $secret;
    }

    public static function responseSecret(): string {
        return self::$responseSecret;
    }

    /**
     * Signature of an answer: ties the body, the HTTP status and the route to the request's own
     * nonce, so an answer can neither be changed, nor swapped for another one, nor replayed.
     */
    public static function responseSignature(string $secret, string $route, int $status, string $nonce, string $body): string {
        return hash_hmac('sha256', implode("\n", array('response', $route, (string) $status, $nonce, hash('sha256', $body))), $secret);
    }

    /**
     * Claims a nonce so it can never be accepted twice. Returns false when it was already
     * claimed (a replay).
     *
     * The claim is one INSERT IGNORE on the options table, whose option_name column has a
     * UNIQUE key: the database lets exactly one of any number of concurrent inserts for the
     * same name succeed, and the others affect zero rows. (add_option() is not used: it runs
     * INSERT ... ON DUPLICATE KEY UPDATE, which can report success for a duplicate whose
     * value differs, and a transient can be evicted early.) The stored value is the time
     * after which the nonce no longer matters, because the timestamp check already rejects
     * anything older than MAX_SKEW. Expired claims are swept now and then on this same path.
     */
    private static function claimNonce(string $nonce): bool {
        global $wpdb;

        $key     = 'slice_backup_peer_n_' . md5($nonce);
        $expires = time() + 2 * self::MAX_SKEW;

        // Direct query on purpose: the atomic claim needs INSERT IGNORE, and the row is never read through the options cache.
        $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $key,
                (string) $expires
            )
        );
        if ((int) $wpdb->rows_affected !== 1) {
            return false;
        }

        if (wp_rand(1, 50) === 1) {
            $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $wpdb->prepare(
                    "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    $wpdb->esc_like('slice_backup_peer_n_') . '%',
                    time()
                )
            );
        }

        return true;
    }

    private static function routeName(string $route): string {
        $prefix = '/' . RestController::NAMESPACE_V1 . '/peer/';
        return strpos($route, $prefix) === 0 ? substr($route, strlen($prefix)) : $route;
    }

    /**
     * @param array<string, mixed> $query
     */
    private static function canonicalQuery(array $query): string {
        ksort($query);
        $parts = array();
        foreach ($query as $k => $v) {
            if (is_scalar($v)) {
                $parts[] = rawurlencode((string) $k) . '=' . rawurlencode((string) $v);
            }
        }
        return implode('&', $parts);
    }

    public static function signature(string $secret, string $method, string $route, int $timestamp, string $nonce, string $body, string $query): string {
        $payload = implode("\n", array(strtoupper($method), $route, $query, (string) $timestamp, $nonce, hash('sha256', $body)));
        return hash_hmac('sha256', $payload, $secret);
    }

    /* Client (sending side) ------------------------------------------------ */

    /**
     * Sends a signed request to the other site.
     *
     * @param array{url: string, id: string, secret: string} $key
     * @param array<string, scalar>                         $query
     * @return array{code: int, json: array<string, mixed>, body: string}
     * @throws PeerError On network or remote errors.
     */
    public static function request(array $key, string $route, string $body = '', array $query = array(), bool $raw = false, int $timeout = 120): array {
        $timestamp = time();
        $nonce     = self::b64url(random_bytes(18));
        $qs        = self::canonicalQuery($query);
        $headers   = array(
            'X-Slice-Backup-Key'       => $key['id'],
            'X-Slice-Backup-Time'      => (string) $timestamp,
            'X-Slice-Backup-Nonce'     => $nonce,
            'X-Slice-Backup-Signature' => self::signature($key['secret'], 'POST', $route, $timestamp, $nonce, $body, $qs),
            'Content-Type'     => $raw ? 'application/octet-stream' : 'application/json',
        );
        // The other site's REST address already has a "?" when it uses plain permalinks.
        $url = $key['url'] . 'peer/' . $route;
        if ($qs !== '') {
            $url .= (strpos($url, '?') === false ? '?' : '&') . $qs;
        }

        // The address came from a pasted key: it must not point this server at itself or at a
        // private network (wp_http_validate_url also limits the port).
        if (!self::allowInsecure() && !wp_http_validate_url($url)) {
            throw PeerError::make(__('The other site\'s address in this key is not a public address (it points to this server, a private network or an unusual port), so it was not contacted.', 'slice-backup'), 0); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- PeerError::make() escapes the message with esc_html().
        }

        $response = wp_remote_post(
            $url,
            array(
                'reject_unsafe_urls' => !self::allowInsecure(),
                'timeout'     => $timeout,
                'redirection' => 0,
                'limit_response_size' => 33554432, // More than any answer of the other site, a piece of a bundle included.
                'headers'     => $headers,
                'body'        => $body,
                'sslverify'   => (bool) apply_filters('slice_backup_peer_sslverify', true),
            )
        );
        if (is_wp_error($response)) {
            // PeerError::make() escapes the message.
            $error = PeerError::make(
                /* translators: %s: error. */
                sprintf(__('Could not reach the other site: %s', 'slice-backup'), $response->get_error_message()),
                0
            );
            throw $error;
        }

        $code   = (int) wp_remote_retrieve_response_code($response);
        $text   = (string) wp_remote_retrieve_body($response);
        $json   = json_decode($text, true);
        $isJson = is_array($json);

        if ($code >= 200 && $code < 300) {
            // The other site signs what it sends. A signature that is there must be right; one that is
            // missing is tolerated only for an https address (an older Slice Backup on the other site,
            // and TLS already protects the answer), never for plain http.
            $given = wp_remote_retrieve_header($response, 'x-slice-backup-response');
            $given = is_string($given) ? $given : '';
            if ($route === 'job') {
                $request = json_decode($body, true);
                $secret  = is_array($request) && isset($request['token']) && is_string($request['token']) ? $request['token'] : '';
            } else {
                $secret = $key['secret'];
            }
            $valid = $given !== '' && $secret !== '' && hash_equals(self::responseSignature($secret, $route, $code, $nonce, $text), $given);
            if (!$valid && ($given !== '' || stripos($key['url'], 'https://') !== 0)) {
                throw PeerError::make(__('The answer from the other site could not be verified (its signature is missing or wrong), so it was not used. Both sites need Slice Backup 2.1 or newer for transfers over plain http.', 'slice-backup'), 0); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- PeerError::make() escapes the message with esc_html().
            }
            return array('code' => $code, 'json' => $isJson ? $json : array(), 'body' => $text);
        }

        $message = $isJson ? (string) ($json['message'] ?? '') : '';
        if ($code === 404 && $message === '') {
            $message = __('The other site does not have Slice Backup active, or its REST API is blocked.', 'slice-backup');
        }
        $error = PeerError::make(
            /* translators: 1: HTTP status, 2: message. */
            sprintf(__('The other site refused the request (HTTP %1$d): %2$s', 'slice-backup'), $code, $message !== '' ? $message : wp_strip_all_tags(substr($text, 0, 200))),
            $code,
            $isJson ? $json : array()
        );
        throw $error;
    }

    /**
     * Checks a key and returns the other site's details.
     *
     * @param array{url: string, id: string, secret: string} $key
     * @return array<string, mixed>
     */
    public static function ping(array $key): array {
        return self::request($key, 'ping', '{}', array(), false, 20)['json'];
    }

    /**
     * Seals a pasted key for storage inside a job.
     */
    public static function sealKey(string $key): string {
        self::parseKey($key);
        return Crypto::seal(trim($key));
    }

    /**
     * @return array{url: string, id: string, secret: string}
     */
    public static function openKey(string $sealed): array {
        return self::parseKey(Crypto::open($sealed));
    }

    private static function b64url(string $bytes): string {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '='); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
    }
}
