<?php
/**
 * S3-compatible destination (Amazon S3, R2, Google Cloud Storage, Wasabi, B2, Spaces, MinIO).
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Bundles in an S3-compatible bucket.
 */
final class S3Destination implements Destination {
    /** S3 requires at least 5 MiB for every part except the last. */
    public const PART_SIZE = 8388608;

    /** Parts one upload is planned with; S3 allows 10,000. */
    private const PLANNED_PARTS = 9000;

    /** @var S3Client */
    private $client;
    /** @var string */
    private $prefix;
    /** @var string */
    private $label;
    /** @var string */
    private $bucket;
    /** @var bool */
    private $plainHttp = false;

    /**
     * @param array<string, mixed> $config Cloud settings with decrypted secrets.
     * @throws \InvalidArgumentException When the configuration is incomplete.
     */
    public function __construct(array $config) {
        $providers = Cloud::providers();
        $provider  = $providers[$config['provider']] ?? null;
        if ($provider === null || ($provider['kind'] ?? '') !== 's3') {
            throw new \InvalidArgumentException(esc_html__('Choose a storage provider.', 'slice-backup'));
        }
        foreach (array('bucket' => __('bucket', 'slice-backup'), 'access_key' => __('access key', 'slice-backup'), 'secret_key' => __('secret key', 'slice-backup')) as $field => $label) {
            if (trim((string) ($config[$field] ?? '')) === '') {
                /* translators: %s: field name. */
                throw new \InvalidArgumentException(esc_html(sprintf(__('The %s is missing.', 'slice-backup'), $label)));
            }
        }

        $isCustom = $config['provider'] === 'minio';
        $region   = trim((string) $config['region']) !== '' ? trim((string) $config['region']) : (string) $provider['region'];
        $endpoint = $isCustom ? trim((string) $config['endpoint']) : (string) $provider['endpoint'];
        if ($config['provider'] === 'r2') {
            $account = (string) preg_replace('/[^a-f0-9]/', '', strtolower((string) $config['account_id']));
            if ($account === '') {
                throw new \InvalidArgumentException(esc_html__('The Cloudflare account ID is missing.', 'slice-backup'));
            }
            $endpoint = str_replace('{account}', $account, $endpoint);
        }
        $endpoint = str_replace('{region}', rawurlencode($region), $endpoint);
        if ($endpoint === '' || !preg_match('#^https?://#i', $endpoint)) {
            throw new \InvalidArgumentException(esc_html__('Enter the endpoint URL of your storage server, for example https://minio.example.com:9000', 'slice-backup'));
        }
        if (!$isCustom && !wp_http_validate_url($endpoint)) {
            throw new \InvalidArgumentException(esc_html__('The storage endpoint is not a valid URL.', 'slice-backup'));
        }

        $bucket = trim((string) $config['bucket']);
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{1,62}$/', $bucket) !== 1) {
            throw new \InvalidArgumentException(esc_html__('The bucket name can only hold letters, numbers, dots, hyphens and underscores (2 to 63 characters).', 'slice-backup'));
        }
        if ($isCustom) {
            self::assertEndpointAllowed($endpoint, !empty($config['endpoint_private_ok']));
            if (empty($config['path_style'])) {
                // The request then goes to "bucket.host", which can be another place than the host alone.
                self::assertEndpointAllowed((string) preg_replace('#^(https?://)#i', '${1}' . $bucket . '.', $endpoint), !empty($config['endpoint_private_ok']));
            }
        }

        $this->bucket    = $bucket;
        $this->plainHttp = stripos($endpoint, 'http://') === 0;
        $this->label     = (string) $provider['label'];
        $this->prefix = Cloud::prefix($config);
        $this->client = new S3Client(
            $endpoint,
            $region,
            $this->bucket,
            trim((string) $config['access_key']),
            (string) $config['secret_key'],
            $isCustom ? !empty($config['path_style']) : (bool) $provider['pathStyle']
        );
    }

    /**
     * Whether an endpoint needs the admin's explicit OK: plain http, or an address on this server or
     * a private network. Internet addresses over https never do.
     */
    public static function endpointNeedsPrivateOk(string $endpoint): bool {
        $parts = wp_parse_url($endpoint);
        if (!is_array($parts) || empty($parts['host'])) {
            return false; // Not a usable address: refused elsewhere.
        }
        return strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || self::hostIsPrivate((string) $parts['host']);
    }

    /**
     * Addresses that are never a storage server: cloud metadata services (169.254.0.0/16, fe80::/10,
     * 100.100.100.200, fd00:ec2::254), "this host" (0.0.0.0, ::) and the metadata names, also when a
     * name leads to one of them. Refused whatever the settings say.
     */
    public static function hostIsForbidden(string $host): bool {
        $name = self::plainName($host);
        if ($name === 'metadata.google.internal' || $name === 'metadata') {
            return true;
        }
        foreach (self::addresses($host) as $ip) {
            if (self::addressIsForbidden($ip)) {
                return true;
            }
        }
        return false;
    }

    private static function addressIsForbidden(string $ip): bool {
        if (strpos($ip, ':') === false) {
            $long = ip2long($ip);
            return $long !== false && ((($long >> 16) & 0xFFFF) === 0xA9FE || ($long >> 24) === 0 || $ip === '100.100.100.200'); // 169.254/16 and 0/8
        }
        $packed = inet_pton($ip);
        if ($packed === false) {
            return true;
        }
        $inner = self::innerAddress($packed);
        if ($inner !== '') {
            return self::addressIsForbidden($inner);
        }
        return $packed === str_repeat("\0", 16) || (ord($packed[0]) === 0xFE && (ord($packed[1]) & 0xC0) === 0x80) || $packed === inet_pton('fd00:ec2::254');
    }

    private static function addressIsPrivate(string $ip): bool {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false || self::addressIsForbidden($ip)) {
            return true;
        }
        if (strpos($ip, ':') === false) {
            return ((ip2long($ip) >> 22) & 0x3FF) === ((100 << 2) | 1); // 100.64/10: shared by a provider's network.
        }
        $inner = self::innerAddress((string) inet_pton($ip));
        return $inner !== '' && self::addressIsPrivate($inner);
    }

    /**
     * The IPv4 address inside an IPv6 one that only stands for it (::ffff:1.2.3.4, the NAT64 prefix
     * 64:ff9b::, 6to4 2002::, and the old ::1.2.3.4), or ''.
     */
    private static function innerAddress(string $packed): string {
        if (strlen($packed) !== 16) {
            return '';
        }
        $start = substr($packed, 0, 12);
        if ($start === str_repeat("\0", 10) . "\xFF\xFF" || $start === "\x00\x64\xFF\x9B" . str_repeat("\0", 8)
            || ($start === str_repeat("\0", 12) && substr($packed, 12, 3) !== "\0\0\0")) {
            return implode('.', array_map('ord', str_split(substr($packed, 12))));
        }
        if (substr($packed, 0, 2) === "\x20\x02") {
            return implode('.', array_map('ord', str_split(substr($packed, 2, 4))));
        }
        return '';
    }

    private static function plainName(string $host): string {
        return strtolower(rtrim(trim($host, '[]'), '.'));
    }

    /**
     * Every address a host stands for: the one it is written as, or what its name resolves to (once
     * per host per request). Empty when the name does not resolve here; the request will say so.
     *
     * @return string[]
     */
    private static function addresses(string $host): array {
        static $known = array();

        $name = self::plainName($host);
        if (isset($known[$name])) {
            return $known[$name];
        }
        $ip = self::hostAddress($name);
        if ($ip !== '') {
            $list = array($ip);
        } elseif ($name === '' || strpos($name, '.') === false) {
            $list = array();
        } else {
            $list = (array) gethostbynamel($name);
            if (function_exists('dns_get_record')) {
                foreach ((array) @dns_get_record($name, DNS_AAAA) as $record) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Warns when there is no DNS server; the address check then uses the IPv4 answer.
                    if (is_array($record) && isset($record['ipv6'])) {
                        $list[] = (string) $record['ipv6'];
                    }
                }
            }
            $list = array_values(array_filter($list, static function ($address): bool {
                return is_string($address) && filter_var($address, FILTER_VALIDATE_IP) !== false;
            }));
        }
        $known[$name] = $list;
        return $list;
    }

    /**
     * Loopback, private, reserved and local-looking hosts (a name is resolved once).
     */
    public static function hostIsPrivate(string $host): bool {
        $name = self::plainName($host);
        if (self::hostAddress($name) === '' && ($name === 'localhost' || strpos($name, '.') === false || preg_match('/\.(?:localhost|local|internal|lan|home\.arpa|intranet|corp)$/', $name) === 1)) {
            return true;
        }
        foreach (self::addresses($host) as $ip) {
            if (self::addressIsPrivate($ip)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The IP address a host is written as, or '' for a name. Also the short, octal and hexadecimal
     * forms (127.1, 0251.0376.0251.0376, 0xa9fea9fe) that the system's own functions accept.
     */
    private static function hostAddress(string $host): string {
        $host = self::plainName($host);
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $host;
        }
        $parts = explode('.', $host);
        if (count($parts) > 4) {
            return '';
        }
        $numbers = array();
        foreach ($parts as $part) {
            if (preg_match('/^(?:0x[0-9a-f]{1,8}|0[0-7]{0,11}|[1-9][0-9]{0,9})$/', $part) !== 1) {
                return '';
            }
            $numbers[] = (int) (strpos($part, '0x') === 0 ? hexdec($part) : ($part[0] === '0' ? octdec($part) : $part));
        }
        $last  = (int) array_pop($numbers);
        $value = 0;
        foreach ($numbers as $i => $number) {
            if ($number > 255) {
                return '';
            }
            $value += $number << (24 - 8 * $i);
        }
        if ($last >= 2 ** (32 - 8 * count($numbers))) {
            return '';
        }
        return (string) long2ip($value + $last);
    }

    /**
     * @throws \InvalidArgumentException When the endpoint may not be used.
     */
    private static function assertEndpointAllowed(string $endpoint, bool $privateOk): void {
        $parts = wp_parse_url($endpoint);
        if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new \InvalidArgumentException(esc_html__('The endpoint must be a plain address such as https://minio.example.com:9000, without a user name or password in it.', 'slice-backup'));
        }
        if (self::hostIsForbidden((string) $parts['host'])) {
            throw new \InvalidArgumentException(esc_html__('This address belongs to a cloud metadata service or to "this host" and cannot be used as a storage endpoint.', 'slice-backup'));
        }
        if (!$privateOk && self::endpointNeedsPrivateOk($endpoint)) {
            throw new \InvalidArgumentException(esc_html__('This endpoint uses plain http, or an address on this server or a private network. If that is your own storage server, tick "My storage server is on my own network, or uses plain http" and save.', 'slice-backup'));
        }
    }

    public function test(): string {
        $key = $this->prefix . '.slicebk-connection-test-' . strtolower(wp_generate_password(8, false));
        $this->client->putObject($key, 'Slice Backup connection test', 'text/plain');
        $found = false;
        foreach ($this->client->listObjects($key) as $item) {
            if ($item['key'] === $key) {
                $found = true;
            }
        }
        $this->client->deleteObject($key);
        if (!$found) {
            throw new \RuntimeException(esc_html__('The test file was written but did not show up in the bucket listing. Check the key\'s list permission.', 'slice-backup'));
        }
        $message = sprintf(
            /* translators: 1: provider name, 2: bucket name. */
            __('Connected to %1$s bucket "%2$s". Writing, listing and deleting files all work.', 'slice-backup'),
            $this->label,
            $this->bucket
        );
        if ($this->plainHttp) {
            $message .= ' ' . __('Note: this endpoint uses plain http, so the backups travel without encryption on the way. Encrypt them under Settings > Encryption.', 'slice-backup');
        }
        return $message;
    }

    public function listBundles(): array {
        $items = array();
        foreach ($this->client->listObjects($this->prefix) as $object) {
            $name = substr($object['key'], strlen($this->prefix));
            if (strpos($name, '/') === false && Storage::isBundleName($name)) {
                $items[] = array('filename' => $name, 'size' => $object['size'], 'modified' => $object['modified']);
            }
        }
        return $items;
    }

    public function delete(string $filename): void {
        $this->client->deleteObject($this->prefix . $filename);
    }

    public function uploadStep(string $path, string $filename, array &$state, float $deadline): bool {
        $key  = $this->prefix . $filename;
        $size = Storage::filesize($path);

        if ($size <= self::PART_SIZE) {
            $client = $this->client;
            $this->storedDespite(
                $key,
                $size,
                static function () use ($client, $key, $path): void {
                    $client->putObject($key, (string) file_get_contents($path)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                }
            );
            $state['offset'] = $size;
            return true;
        }

        $new = empty($state['uploadId']);
        if ($new) {
            // Larger parts for a very large bundle, in whole MB (some services want all parts equal).
            $partSize = max((float) self::PART_SIZE, ceil($size / self::PLANNED_PARTS / MB_IN_BYTES) * MB_IN_BYTES);
            $state    = array('uploadId' => $this->client->createMultipart($key), 'key' => $key, 'offset' => 0.0, 'part' => 1, 'etags' => array(), 'partSize' => $partSize);
        }

        $handle = fopen($path, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        if (!$handle) {
            throw new \RuntimeException(esc_html__('Could not read the bundle for uploading.', 'slice-backup'));
        }
        $client = $this->client;
        try {
            $first = true;
            while ((float) $state['offset'] < $size && ($first || microtime(true) < $deadline)) {
                $first = false;
                Crypto::seek($handle, (float) $state['offset']);
                $body   = (string) stream_get_contents($handle, (int) ($state['partSize'] ?? self::PART_SIZE));
                if ($body === '') {
                    throw new \RuntimeException(esc_html__('Could not read the bundle for uploading.', 'slice-backup'));
                }
                $number = (int) $state['part'];
                $id     = (string) $state['uploadId'];
                $etag   = Cloud::withRetry(
                    static function () use ($client, $key, $id, $number, $body): string {
                        return $client->uploadPart($key, $id, $number, $body);
                    },
                    $deadline
                );
                $state['etags'][(string) $number] = $etag;
                $state['part']   = $number + 1;
                $state['offset'] = (float) $state['offset'] + strlen($body);
            }
        } catch (\Throwable $e) {
            if ($new) {
                // Nobody else knows of this upload yet: end it, or its parts stay stored and billed.
                try {
                    $this->client->abortMultipart($key, (string) $state['uploadId']);
                } catch (\Throwable $ignored) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
                }
                $state = array();
            }
            throw $e;
        } finally {
            fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        }

        if ((float) $state['offset'] < $size) {
            return false;
        }
        $etags = array();
        foreach ((array) $state['etags'] as $number => $etag) {
            $etags[(int) $number] = (string) $etag;
        }
        $client = $this->client;
        $id     = (string) $state['uploadId'];
        $this->storedDespite(
            $key,
            $size,
            static function () use ($client, $key, $id, $etags): void {
                $client->completeMultipart($key, $id, $etags);
            }
        );
        return true;
    }

    /**
     * Runs the request that stores a file. When it reports a failure but the file is there with the
     * right size, only the answer was lost.
     *
     * @throws \Throwable What $store threw, when the file is not there.
     */
    private function storedDespite(string $key, float $size, callable $store): void {
        try {
            $store();
        } catch (\Throwable $e) {
            try {
                $stored = $this->client->headObject($key);
            } catch (\Throwable $ignored) {
                $stored = null;
            }
            if ($stored === null || (float) $stored !== $size) {
                throw $e;
            }
        }
    }

    public function abortUpload(array $state): void {
        if (!empty($state['uploadId']) && !empty($state['key'])) {
            $this->client->abortMultipart((string) $state['key'], (string) $state['uploadId']);
        }
    }

    public function downloadStep(string $filename, string $target, array &$state, float $deadline): bool {
        $key    = $this->prefix . $filename;
        $client = $this->client;

        if (!isset($state['size'])) {
            $size = $client->headObject($key);
            if ($size === null) {
                /* translators: %s: file name. */
                throw new \RuntimeException(esc_html(sprintf(__('%s was not found in cloud storage.', 'slice-backup'), $filename)));
            }
            file_put_contents($target, ''); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            $state = array('size' => $size, 'offset' => 0.0);
        }

        $size  = (float) $state['size'];
        $first = true;
        while ((float) $state['offset'] < $size && ($first || microtime(true) < $deadline)) {
            $first = false;
            $start = (float) $state['offset'];
            $end   = min($size, $start + self::PART_SIZE) - 1;
            $body  = Cloud::withRetry(
                static function () use ($client, $key, $start, $end): string {
                    return $client->getRange($key, $start, $end);
                },
                $deadline
            );
            Cloud::assertRangeLength($body, $start, $end);
            Cloud::appendChunk($target, $body);
            $state['offset'] = $start + strlen($body);
        }
        return (float) $state['offset'] >= $size;
    }
}
