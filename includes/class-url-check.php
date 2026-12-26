<?php
/**
 * Compares the public URL list stored in a backup (urls.ndjson) with this site, after a restore.
 *
 * For every listed item it asks: does this content still exist here, and at which address?
 *   same        - same address, nothing to do;
 *   moved       - the same content (same type and ID) now has another address;
 *   suggested   - the ID is gone, but an item of the same type with the same slug exists
 *                 (a guess: shown for review, never applied automatically);
 *   unresolved  - nothing found.
 *
 * Only items that are not "same" are written to a report file next to the backup; the counts
 * are kept in an option. Nothing is redirected here: this is the check and the report.
 *
 * The list is untrusted input: every line is validated, sizes are capped and no value from the
 * file is ever used to build a redirect target.
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Address check.
 */
final class UrlCheck {
    /** Option with the summary of the latest check. */
    public const OPTION = 'slice_backup_urlcheck';

    /** Suffix of the report file kept next to the backup. */
    public const REPORT_SUFFIX = '.urlcheck.ndjson';

    /** Rows kept in the report (the counts stay exact). */
    public const MAX_ROWS = 50000;

    /** Longest accepted line of the list. */
    private const MAX_LINE = 4096;

    /** Largest list file that is read. */
    private const MAX_FILE_BYTES = 67108864;

    /** Rows resolved per slice of work between time checks. */
    private const BATCH = 50;

    /* ------------------------------------------------------------------ */
    /* Pure helpers                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * Validates one line of urls.ndjson. Returns null for anything unexpected.
     *
     * @return array{b: int, t: string, i: int, s: string, p: string}|null
     */
    public static function parseLine(string $line): ?array {
        if ($line === '' || strlen($line) > self::MAX_LINE) {
            return null;
        }
        $data = json_decode($line, true);
        if (!is_array($data)) {
            return null;
        }
        $type = $data['t'] ?? null;
        $path = $data['p'] ?? null;
        if (!is_string($type) || preg_match('/^(home|term:[a-z0-9_\-]{1,40}|[a-z0-9_\-]{1,40})$/', $type) !== 1) {
            return null;
        }
        if (!is_string($path) || !self::validPath($path)) {
            return null;
        }
        $id   = $data['i'] ?? 0;
        $blog = $data['b'] ?? 0;
        $slug = $data['s'] ?? '';
        if (!is_int($id) || $id < 0 || !is_int($blog) || $blog < 0 || !is_string($slug) || strlen($slug) > 200) {
            return null;
        }
        return array('b' => $blog, 't' => $type, 'i' => $id, 's' => $slug, 'p' => $path);
    }

    /**
     * A path as stored in the list: starts with a single "/", no scheme or host, no control characters.
     */
    public static function validPath(string $path): bool {
        return $path !== ''
            && strlen($path) <= 2000
            && $path[0] === '/'
            && substr($path, 0, 2) !== '//'
            && strpos($path, '\\') === false
            && preg_match('/[\x00-\x1F\x7F]/', $path) !== 1;
    }

    /**
     * Decides what an item is, from what was found on this site.
     *
     * @param string|null $byId   Current path of the item with the same type and ID (null: none).
     * @param string|null $bySlug Current path of an item of the same type with the same slug (null: none).
     * @return array{class: string, new: string, reason: string} class is same, moved, suggested or unresolved.
     */
    public static function decide(string $oldPath, ?string $byId, ?string $bySlug, string $reasonIfNone): array {
        if ($byId !== null) {
            return $byId === $oldPath
                ? array('class' => 'same', 'new' => $byId, 'reason' => '')
                : array('class' => 'moved', 'new' => $byId, 'reason' => '');
        }
        if ($bySlug !== null) {
            return $bySlug === $oldPath
                ? array('class' => 'same', 'new' => $bySlug, 'reason' => '')
                : array('class' => 'suggested', 'new' => $bySlug, 'reason' => 'same type and slug, different ID');
        }
        return array('class' => 'unresolved', 'new' => '', 'reason' => $reasonIfNone);
    }

    /**
     * What changed between the address the backup came from and this site's address.
     *
     * @return array{changed: bool, codes: string[], oldBase: string, newBase: string}
     */
    public static function describeChange(string $oldHome, string $newHome): array {
        $old = self::parts($oldHome);
        $new = self::parts($newHome);
        $codes = array();
        if ($old['scheme'] !== $new['scheme']) {
            $codes[] = 'scheme';
        }
        if ($old['host'] !== $new['host']) {
            $stripWww = static function (string $host): string {
                return strpos($host, 'www.') === 0 ? substr($host, 4) : $host;
            };
            $codes[] = $stripWww($old['host']) === $stripWww($new['host']) ? 'www' : 'host';
        }
        if ($old['port'] !== $new['port']) {
            $codes[] = 'port';
        }
        if ($old['path'] !== $new['path']) {
            $codes[] = 'path';
        }
        return array(
            'changed' => !empty($codes),
            'codes'   => $codes,
            'oldBase' => $old['base'],
            'newBase' => $new['base'],
        );
    }

    /**
     * @return array{scheme: string, host: string, port: string, path: string, base: string}
     */
    private static function parts(string $url): array {
        $p      = wp_parse_url(trim($url));
        $p      = is_array($p) ? $p : array();
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        $host   = strtolower((string) ($p['host'] ?? ''));
        $port   = isset($p['port']) ? (string) $p['port'] : '';
        $path   = rtrim((string) ($p['path'] ?? ''), '/');
        return array(
            'scheme' => $scheme,
            'host'   => $host,
            'port'   => $port,
            'path'   => $path,
            'base'   => ($scheme !== '' ? $scheme . '://' : '') . $host . ($port !== '' ? ':' . $port : '') . $path,
        );
    }

    /* ------------------------------------------------------------------ */
    /* Report files                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * @throws \InvalidArgumentException When $bundle is not a valid bundle name.
     */
    public static function reportPath(string $bundle): string {
        if (!Storage::isBundleName($bundle)) {
            throw new \InvalidArgumentException('Invalid bundle name.');
        }
        return Storage::dir() . '/' . $bundle . self::REPORT_SUFFIX;
    }

    public static function deleteReport(string $bundle): void {
        if (Storage::isBundleName($bundle)) {
            wp_delete_file(self::reportPath($bundle));
        }
    }

    /**
     * The latest check, for display.
     *
     * @return array<string, mixed>|null
     */
    public static function summary(): ?array {
        $data = get_site_option(self::OPTION);
        if (!is_array($data) || empty($data['time'])) {
            return null;
        }
        $counts = array();
        foreach (array('total', 'same', 'moved', 'suggested', 'unresolved') as $key) {
            $counts[$key] = max(0, (int) ($data['counts'][$key] ?? 0));
        }
        $codes = array();
        foreach ((array) ($data['change']['codes'] ?? array()) as $code) {
            if (in_array($code, array('scheme', 'host', 'www', 'port', 'path'), true)) {
                $codes[] = $code;
            }
        }
        return array(
            'time'      => (int) $data['time'],
            'bundle'    => sanitize_file_name((string) ($data['bundle'] ?? '')),
            'counts'    => $counts,
            'change'    => array(
                'codes'   => $codes,
                'oldBase' => esc_url_raw((string) ($data['change']['oldBase'] ?? '')),
                'newBase' => esc_url_raw((string) ($data['change']['newBase'] ?? '')),
            ),
            'truncated' => !empty($data['truncated']),
            'listCut'   => !empty($data['listCut']),
        );
    }

    /**
     * The first rows of a class from the report file (for the review table).
     *
     * @return array<int, array{c: string, b: int, t: string, i: int, p: string, n: string, r: string}>
     */
    public static function rows(string $bundle, string $class, int $limit): array {
        $out = array();
        try {
            $path = self::reportPath($bundle);
        } catch (\InvalidArgumentException $e) {
            return $out;
        }
        $handle = is_file($path) ? fopen($path, 'rb') : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        if (!$handle) {
            return $out;
        }
        while (count($out) < $limit && ($line = fgets($handle, self::MAX_LINE + 2)) !== false) {
            $row = json_decode(trim($line), true);
            if (!is_array($row) || ($row['c'] ?? '') !== $class) {
                continue;
            }
            $out[] = array(
                'c' => $class,
                'b' => max(0, (int) ($row['b'] ?? 0)),
                't' => substr((string) ($row['t'] ?? ''), 0, 60),
                'i' => (int) ($row['i'] ?? 0),
                'p' => self::validPath((string) ($row['p'] ?? '')) ? (string) $row['p'] : '',
                'n' => self::validPath((string) ($row['n'] ?? '')) ? (string) $row['n'] : '',
                'r' => substr((string) ($row['r'] ?? ''), 0, 120),
            );
        }
        fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        return $out;
    }

    /* ------------------------------------------------------------------ */
    /* The check (resumable)                                               */
    /* ------------------------------------------------------------------ */

    /**
     * @param string               $listFile   urls.ndjson from the bundle.
     * @param string               $reportFile Where non-matching rows are written.
     * @param array<string, mixed> $manifest   The bundle's manifest.
     * @return array<string, mixed> Resumable state.
     * @throws \RuntimeException When the report cannot be created.
     */
    public function begin(string $listFile, string $reportFile, array $manifest): array {
        if (file_put_contents($reportFile, '') === false) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            throw new \RuntimeException(esc_html__('Could not create the address report.', 'slice-backup'));
        }
        $size = Storage::filesize($listFile);
        return array(
            'list'    => $listFile,
            'report'  => $reportFile,
            'offset'  => 0,
            'size'    => min($size, (float) self::MAX_FILE_BYTES),
            'listCut' => $size > self::MAX_FILE_BYTES,
            'counts'  => array('total' => 0, 'same' => 0, 'moved' => 0, 'suggested' => 0, 'unresolved' => 0),
            'rows'    => 0,
            'cut'     => false,
            'change'  => self::describeChange((string) ($manifest['home'] ?? ''), (string) home_url()),
        );
    }

    /**
     * Resolves list items until the deadline. Returns true when the list is finished.
     *
     * @param array<string, mixed> $state
     * @throws \RuntimeException When a file cannot be read or written.
     */
    public function step(array &$state, float $deadline): bool {
        $in  = fopen((string) $state['list'], 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        $out = fopen((string) $state['report'], 'ab'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        if (!$in || !$out) {
            throw new \RuntimeException(esc_html__('Could not open the address list or report.', 'slice-backup'));
        }
        fseek($in, (int) $state['offset']);
        $done  = false;
        $first = true;
        try {
            while ($first || microtime(true) < $deadline) {
                $first = false;
                for ($n = 0; $n < self::BATCH; $n++) {
                    if ((float) $state['offset'] >= (float) $state['size']) {
                        $done = true;
                        break 2;
                    }
                    $line = fgets($in, self::MAX_LINE + 2);
                    if ($line === false) {
                        $done = true;
                        break 2;
                    }
                    $state['offset'] = ftell($in);
                    if (substr($line, -1) !== "\n" && strlen($line) > self::MAX_LINE) {
                        // An over-long line: skip the rest of it.
                        do {
                            $more = fgets($in, 8192);
                        } while ($more !== false && substr($more, -1) !== "\n");
                        $state['offset'] = ftell($in);
                        continue;
                    }
                    $record = self::parseLine(trim($line));
                    if ($record === null || $record['t'] === 'home') {
                        continue;
                    }
                    $this->checkOne($out, $state, $record);
                }
            }
        } finally {
            fclose($in);  // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            fclose($out); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        }
        return $done;
    }

    /**
     * @param resource             $out
     * @param array<string, mixed> $state
     * @param array{b: int, t: string, i: int, s: string, p: string} $record
     */
    private function checkOne($out, array &$state, array $record): void {
        $switched = false;
        if ($record['b'] > 0 && is_multisite()) {
            if (!get_site($record['b'])) {
                $this->count($out, $state, $record, self::decide($record['p'], null, null, 'site not found'));
                return;
            }
            switch_to_blog($record['b']);
            $switched = true;
        }
        try {
            $decision = $this->resolve($record);
        } finally {
            if ($switched) {
                restore_current_blog();
            }
        }
        $this->count($out, $state, $record, $decision);
    }

    /**
     * Looks the item up on this site (current blog) and decides.
     *
     * @param array{b: int, t: string, i: int, s: string, p: string} $record
     * @return array{class: string, new: string, reason: string}
     */
    private function resolve(array $record): array {
        global $wpdb;
        $home = untrailingslashit((string) home_url());

        if (strpos($record['t'], 'term:') === 0) {
            $taxonomy = substr($record['t'], 5);
            if (!taxonomy_exists($taxonomy)) {
                return self::decide($record['p'], null, null, 'taxonomy not available here');
            }
            $byId = null;
            $term = $record['i'] > 0 ? get_term($record['i'], $taxonomy) : null;
            if ($term instanceof \WP_Term) {
                $link = get_term_link($term);
                $byId = is_string($link) ? UrlInventory::relative($link, $home) : null;
            }
            $bySlug = null;
            if ($byId === null && $record['s'] !== '') {
                $other = get_term_by('slug', $record['s'], $taxonomy);
                if ($other instanceof \WP_Term) {
                    $link   = get_term_link($other);
                    $bySlug = is_string($link) ? UrlInventory::relative($link, $home) : null;
                }
            }
            return self::decide($record['p'], $byId, $bySlug, 'term not found');
        }

        if (!post_type_exists($record['t'])) {
            return self::decide($record['p'], null, null, 'post type not available here');
        }
        $byId = null;
        if ($record['i'] > 0) {
            $row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $wpdb->prepare("SELECT ID, post_type, post_name, post_parent, post_date, post_date_gmt, post_status, guid FROM {$wpdb->posts} WHERE ID = %d AND post_type = %s AND post_status = 'publish' AND post_password = ''", $record['i'], $record['t']), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                ARRAY_A
            );
            if (is_array($row)) {
                $link = get_permalink(new \WP_Post((object) $row));
                $byId = is_string($link) ? UrlInventory::relative($link, $home) : null;
            }
        }
        $bySlug = null;
        if ($byId === null && $record['s'] !== '') {
            $row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $wpdb->prepare("SELECT ID, post_type, post_name, post_parent, post_date, post_date_gmt, post_status, guid FROM {$wpdb->posts} WHERE post_name = %s AND post_type = %s AND post_status = 'publish' AND post_password = '' ORDER BY ID ASC LIMIT 1", $record['s'], $record['t']), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                ARRAY_A
            );
            if (is_array($row)) {
                $link   = get_permalink(new \WP_Post((object) $row));
                $bySlug = is_string($link) ? UrlInventory::relative($link, $home) : null;
            }
        }
        return self::decide($record['p'], $byId, $bySlug, 'not found or no longer public');
    }

    /**
     * @param resource                                               $out
     * @param array<string, mixed>                                   $state
     * @param array{b: int, t: string, i: int, s: string, p: string} $record
     * @param array{class: string, new: string, reason: string}      $decision
     */
    private function count($out, array &$state, array $record, array $decision): void {
        $state['counts']['total']++;
        $state['counts'][$decision['class']]++;
        if ($decision['class'] === 'same') {
            return;
        }
        if ((int) $state['rows'] >= self::MAX_ROWS) {
            $state['cut'] = true;
            return;
        }
        $line = wp_json_encode(
            array(
                'c' => $decision['class'],
                'b' => $record['b'],
                't' => $record['t'],
                'i' => $record['i'],
                'p' => $record['p'],
                'n' => $decision['new'],
                'r' => $decision['reason'],
            ),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        if (!is_string($line) || fwrite($out, $line . "\n") !== strlen($line) + 1) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
            throw new \RuntimeException(esc_html__('Writing the address report failed. The disk may be full.', 'slice-backup'));
        }
        $state['rows']++;
    }

    /**
     * Checks a stored bundle against this site in one call (WP-CLI: no request time limit).
     * An encrypted bundle is decrypted to a temporary file, which is deleted afterwards.
     *
     * @return array<string, mixed> The summary (see summary()).
     * @throws \InvalidArgumentException When the name is invalid or an encrypted bundle has no passphrase.
     * @throws \RuntimeException When the bundle has no URL list or cannot be read.
     */
    public static function runStored(string $bundle, string $passphrase = ''): array {
        $path      = Storage::path($bundle);
        $encrypted = Crypto::isEncryptedFile($path);
        if ($encrypted && $passphrase === '') {
            throw new \InvalidArgumentException(esc_html__('This backup is encrypted. Provide its passphrase.', 'slice-backup'));
        }
        $plain = '';
        $list  = '';
        try {
            $zipPath = $path;
            if ($encrypted) {
                $plain = Storage::tempFile('urlcheck', 'tmp'); // Not .zip: a copy left by a stopped request is not a backup.
                $dec   = array();
                do {
                    $done = Crypto::decryptStep($path, $plain, $passphrase, $dec, microtime(true) + 10);
                } while (!$done);
                $zipPath = $plain;
            }
            $list = Storage::tempFile('urls', 'ndjson');
            self::extractList($zipPath, $list);
            $manifest = Storage::readManifest($zipPath);
            $manifest = is_array($manifest) ? $manifest : array();

            $check = new self();
            $state = $check->begin($list, self::reportPath($bundle), $manifest);
            do {
                $done = $check->step($state, microtime(true) + 10);
            } while (!$done);
            self::finish($state, $bundle, !empty($manifest['urls']['truncated']));
        } finally {
            foreach (array($plain, $list) as $temp) {
                if ($temp !== '') {
                    wp_delete_file($temp);
                }
            }
        }
        $summary = self::summary();
        if ($summary === null) {
            throw new \RuntimeException(esc_html__('The address check did not produce a result.', 'slice-backup'));
        }
        return $summary;
    }

    /**
     * Copies urls.ndjson out of a bundle, never more than the size cap.
     *
     * @throws \RuntimeException When the bundle has no list or it cannot be copied.
     */
    private static function extractList(string $zipPath, string $target): void {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new \RuntimeException(esc_html__('The backup could not be opened.', 'slice-backup'));
        }
        try {
            $stream = $zip->getStream(UrlInventory::FILE);
            if (!is_resource($stream)) {
                throw new \RuntimeException(esc_html__('This backup has no list of web addresses (it was made before the list existed, or without a database).', 'slice-backup'));
            }
            $out = fopen($target, 'wb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
            if (!$out) {
                fclose($stream); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                throw new \RuntimeException(esc_html__('Could not write a temporary file.', 'slice-backup'));
            }
            $copied = 0;
            while (!feof($stream) && $copied < self::MAX_FILE_BYTES) {
                $buffer = fread($stream, 1048576); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
                if (!is_string($buffer) || $buffer === '') {
                    break;
                }
                $copied += strlen($buffer);
                if (fwrite($out, $buffer) !== strlen($buffer)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
                    fclose($stream); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                    fclose($out);    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                    throw new \RuntimeException(esc_html__('Could not write a temporary file.', 'slice-backup'));
                }
            }
            fclose($stream); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            fclose($out);    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        } finally {
            $zip->close();
        }
    }

    /**
     * Stores the summary of a finished check.
     *
     * @param array<string, mixed> $state
     */
    public static function finish(array $state, string $bundle, bool $listTruncatedInBundle): void {
        $data = array(
            'time'      => time(),
            'bundle'    => sanitize_file_name($bundle),
            'counts'    => (array) $state['counts'],
            'change'    => (array) $state['change'],
            'truncated' => !empty($state['cut']) || !empty($listTruncatedInBundle),
            'listCut'   => !empty($state['listCut']),
        );
        if (is_multisite()) {
            update_site_option(self::OPTION, $data);
        } else {
            update_option(self::OPTION, $data, false);
        }
    }
}
