<?php
/**
 * Lists the public URLs of the site (home, published posts and pages, term archives) so a
 * backup carries them. After a restore or migration, the destination site can compare its own
 * addresses with this list: which old addresses still exist, which moved, which are gone.
 *
 * Only what any visitor can already request is listed: published content of public post types
 * (no drafts, private or password-protected posts) and archives of public taxonomies that have
 * content. The list is written one JSON object per line, a page of the database at a time.
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Builds the URL list stored in a bundle as urls.ndjson.
 */
final class UrlInventory {
    /** Name of the list inside the bundle. */
    public const FILE = 'urls.ndjson';

    /** Entries kept at most (about 25 MB); a larger site is marked as truncated. */
    public const MAX_ENTRIES = 250000;

    /** Rows read from the database per query. */
    private const PAGE = 200;

    /**
     * @param array<string, mixed> $context Export context (multisite mode and site).
     * @return array<string, mixed> Resumable state.
     * @throws \RuntimeException When the list file cannot be created.
     */
    public function begin(array $context, string $file): array {
        $sites = array(0); // 0 = the current site on a single install.
        if (is_multisite()) {
            $mode = (string) ($context['multisite_mode'] ?? 'entire_network');
            if ($mode === 'subsite' && (int) ($context['subsite_id'] ?? 0) > 0) {
                $sites = array((int) $context['subsite_id']);
            } else {
                $sites = DbUtil::siteIds();
            }
        }
        if (file_put_contents($file, '') === false) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            throw new \RuntimeException(esc_html__('Could not create the URL list. Check free disk space and folder permissions.', 'slice-backup'));
        }
        return array(
            'file'      => $file,
            'sites'     => array_values($sites),
            'si'        => 0,
            'phase'     => 'home',
            'last'      => 0,
            'count'     => 0,
            'truncated' => false,
        );
    }

    /**
     * Writes URLs until the deadline. Returns true when the list is complete.
     *
     * @param array<string, mixed> $state
     * @throws \RuntimeException When the file cannot be written.
     */
    public function step(array &$state, float $deadline): bool {
        $handle = fopen((string) $state['file'], 'ab'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        if (!$handle) {
            throw new \RuntimeException(esc_html__('Could not write the URL list.', 'slice-backup'));
        }
        $switched = false;
        try {
            while ((int) $state['si'] < count($state['sites'])) {
                $blog = (int) $state['sites'][(int) $state['si']];
                if ($blog > 0 && (!$switched || get_current_blog_id() !== $blog)) {
                    switch_to_blog($blog);
                    $switched = true;
                }
                $finished = $this->siteStep($handle, $state, $blog, $deadline);
                if ($switched) {
                    restore_current_blog();
                    $switched = false;
                }
                if (!$finished) {
                    return false; // Out of time, or the entry cap was reached (handled below).
                }
                $state['si']++;
                $state['phase'] = 'home';
                $state['last']  = 0;
                if (!empty($state['truncated']) || microtime(true) >= $deadline) {
                    break;
                }
            }
        } finally {
            if ($switched) {
                restore_current_blog();
            }
            fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        }
        return (int) $state['si'] >= count($state['sites']) || !empty($state['truncated']);
    }

    /**
     * One site, in the current blog context. Returns true when the site is finished.
     *
     * @param resource             $handle
     * @param array<string, mixed> $state
     */
    private function siteStep($handle, array &$state, int $blog, float $deadline): bool {
        global $wpdb;
        $home = untrailingslashit((string) home_url());

        if ($state['phase'] === 'home') {
            $this->write($handle, $state, array('b' => $blog, 't' => 'home', 'p' => '/'));
            $state['phase'] = 'posts';
            $state['last']  = 0;
        }

        if ($state['phase'] === 'posts') {
            $types = array_values(array_diff(array_keys((array) get_post_types(array('public' => true))), array('attachment')));
            while (!empty($types)) {
                $marks = implode(',', array_fill(0, count($types), '%s'));
                $args  = array_merge(array((int) $state['last']), $types, array(self::PAGE));
                $rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $args holds one value per placeholder.
                        "SELECT ID, post_type, post_name, post_parent, post_date, post_date_gmt, post_status, guid FROM {$wpdb->posts} WHERE ID > %d AND post_status = 'publish' AND post_password = '' AND post_type IN ($marks) ORDER BY ID ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
                        $args
                    ),
                    ARRAY_A
                );
                if (!is_array($rows) || empty($rows)) {
                    break;
                }
                foreach ($rows as $row) {
                    $state['last'] = (int) $row['ID'];
                    $url           = get_permalink(new \WP_Post((object) $row));
                    $path          = is_string($url) ? self::relative($url, $home) : null;
                    if ($path !== null) {
                        $this->write($handle, $state, self::postRecord($row, $path, $blog));
                    }
                    if (!empty($state['truncated'])) {
                        return true;
                    }
                }
                if (microtime(true) >= $deadline) {
                    return false;
                }
            }
            $state['phase'] = 'terms';
            $state['last']  = 0;
        }

        if ($state['phase'] === 'terms') {
            $taxonomies = array_values(array_diff(array_keys((array) get_taxonomies(array('public' => true))), array('post_format')));
            while (!empty($taxonomies)) {
                $marks = implode(',', array_fill(0, count($taxonomies), '%s'));
                $args  = array_merge(array((int) $state['last']), $taxonomies, array(self::PAGE));
                $rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $args holds one value per placeholder.
                        "SELECT t.term_id, t.slug, tt.taxonomy FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE t.term_id > %d AND tt.count > 0 AND tt.taxonomy IN ($marks) ORDER BY t.term_id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
                        $args
                    ),
                    ARRAY_A
                );
                if (!is_array($rows) || empty($rows)) {
                    break;
                }
                foreach ($rows as $row) {
                    $state['last'] = (int) $row['term_id'];
                    $url           = get_term_link((int) $row['term_id'], (string) $row['taxonomy']);
                    $path          = is_string($url) ? self::relative($url, $home) : null;
                    if ($path !== null) {
                        $this->write($handle, $state, self::termRecord($row, $path, $blog));
                    }
                    if (!empty($state['truncated'])) {
                        return true;
                    }
                }
                if (microtime(true) >= $deadline) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * @param resource             $handle
     * @param array<string, mixed> $state
     * @param array<string, mixed> $record
     * @throws \RuntimeException When the disk is full.
     */
    private function write($handle, array &$state, array $record): void {
        if ((int) $state['count'] >= self::MAX_ENTRIES) {
            $state['truncated'] = true;
            return;
        }
        $line = wp_json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($line) || fwrite($handle, $line . "\n") !== strlen($line) + 1) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
            throw new \RuntimeException(esc_html__('Writing the URL list failed. The disk may be full.', 'slice-backup'));
        }
        $state['count']++;
    }

    /* ------------------------------------------------------------------ */
    /* Pure helpers (no WordPress calls)                                   */
    /* ------------------------------------------------------------------ */

    /**
     * The part of $url after the site's home address ("/about/", "/?p=12"), or null when the
     * URL does not belong to this home address (for example a filtered permalink on another host).
     */
    public static function relative(string $url, string $home): ?string {
        $home = rtrim($home, '/');
        if ($url === $home) {
            return '/';
        }
        if (strncmp($url, $home . '/', strlen($home) + 1) !== 0 && strncmp($url, $home . '?', strlen($home) + 1) !== 0) {
            return null;
        }
        $rest = substr($url, strlen($home));
        if ($rest === '' || $rest[0] === '?') {
            $rest = '/' . $rest;
        }
        // Fragments never reach a server; control characters have no place in a path.
        $hash = strpos($rest, '#');
        if ($hash !== false) {
            $rest = substr($rest, 0, $hash);
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $rest) === 1 || strlen($rest) > 2000) {
            return null;
        }
        return $rest;
    }

    /**
     * @param array<string, mixed> $row A posts-table row.
     * @return array<string, mixed>
     */
    public static function postRecord(array $row, string $path, int $blog): array {
        return array(
            'b' => $blog,
            't' => (string) $row['post_type'],
            'i' => (int) $row['ID'],
            's' => (string) $row['post_name'],
            'p' => $path,
        );
    }

    /**
     * @param array<string, mixed> $row A term row with taxonomy.
     * @return array<string, mixed>
     */
    public static function termRecord(array $row, string $path, int $blog): array {
        return array(
            'b' => $blog,
            't' => 'term:' . (string) $row['taxonomy'],
            'i' => (int) $row['term_id'],
            's' => (string) $row['slug'],
            'p' => $path,
        );
    }
}
