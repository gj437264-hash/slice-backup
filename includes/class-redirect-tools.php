<?php
/**
 * Helpers around the redirect rules: rules to paste on the old server, a tester that sends a few
 * requests to THIS site, and a redirect map for a spreadsheet.
 *
 * Nothing here writes a server file or contacts another site. The tester only requests addresses
 * of this site (the old domain is sent as a Host header, never as the address that is fetched).
 * Snippet text is built only from values that were validated first, and is returned for the admin
 * to copy.
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Snippets, tester and map rows.
 */
final class RedirectTools {
    public const MAX_JOBS   = 25;
    public const TIME_LIMIT = 20.0;

    /* ------------------------------------------------------------------ */
    /* Rules for the old server (pure)                                     */
    /* ------------------------------------------------------------------ */

    /**
     * Apache, Nginx and IIS text that redirects an old domain (and optional folder) to this site.
     * Returns null when a value has characters that cannot be written safely in those formats.
     *
     * @return array{apache: string, nginx: string, iis: string}|null
     */
    public static function snippets(string $host, string $prefix, string $newHome): ?array {
        $host = Redirects::normalizeHost($host);
        if ($host === '' || preg_match('#^(/[A-Za-z0-9._~-]+)*$#', $prefix) !== 1 || strlen($prefix) > 200 || strpos($prefix, '..') !== false) {
            return null;
        }
        $parts = wp_parse_url($newHome);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || !in_array($parts['scheme'], array('http', 'https'), true)) {
            return null;
        }
        $newHost = Redirects::normalizeHost((string) $parts['host']);
        $path    = isset($parts['path']) ? rtrim((string) $parts['path'], '/') : '';
        $port    = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        if ($newHost === '' || isset($parts['query']) || isset($parts['fragment']) || strpos($path, '..') !== false || preg_match('#^(/[A-Za-z0-9._~-]+)*$#', $path) !== 1) {
            return null;
        }
        $dest = $parts['scheme'] . '://' . $newHost . $port . $path; // No trailing slash.

        $bare     = (string) preg_replace('/^www\./', '', $host);
        $hostRe   = '^(www\.)?' . str_replace('.', '\.', $bare) . '$';
        $names    = $bare . ' www.' . $bare;
        $folder   = ltrim($prefix, '/');
        $folderRe = str_replace('.', '\.', $folder);
        $label    = $host . ($prefix !== '' ? $prefix : '');

        // Apache and IIS match against the path below the folder their rules file is in, which may be the
        // old domain's root or the old site's own folder: the folder is optional in the pattern, and a
        // condition on the whole address keeps other paths out.
        $apachePattern = $prefix === '' ? '^(.*)$' : '^(?:' . $folderRe . '(?:/|$))?(.*)$';
        $apache        = "# Permanent (301) redirect of {$label} to {$dest}\n"
            . "# Put this in the .htaccess file of the OLD site, above its other rewrite rules.\n"
            . "<IfModule mod_rewrite.c>\n"
            . "RewriteEngine On\n"
            . "RewriteCond %{HTTP_HOST} {$hostRe} [NC]\n"
            . ($prefix === '' ? '' : "RewriteCond %{REQUEST_URI} ^/{$folderRe}(/|$)\n")
            . "RewriteRule {$apachePattern} {$dest}/$1 [R=301,L]\n"
            . "</IfModule>\n";

        // Nginx (a server block for the old domain on the old server).
        $nginx = "# Permanent (301) redirect of {$label} to {$dest}\n"
            . "# Add to the Nginx configuration of the OLD site, then reload Nginx.\n"
            . "server {\n"
            . "    listen 80;\n"
            . "    server_name {$names};\n";
        if ($prefix === '') {
            $nginx .= "    return 301 {$dest}\$request_uri;\n";
        } else {
            $nginx .= "    location ~ ^/{$folderRe}(?:/(.*))?\$ {\n"
                . "        return 301 {$dest}/\$1\$is_args\$args;\n"
                . "    }\n";
        }
        $nginx .= "}\n";

        // IIS (web.config of the old site, inside system.webServer > rewrite > rules).
        $iisPattern = $apachePattern;
        $iis        = "<!-- Permanent (301) redirect of " . self::xml($label) . " to " . self::xml($dest) . " -->\n"
            . "<!-- Add this rule to the web.config of the OLD site, inside system.webServer > rewrite > rules. -->\n"
            . '<rule name="' . self::xml('Redirect ' . $label) . "\" stopProcessing=\"true\">\n"
            . '  <match url="' . self::xml($iisPattern) . "\" />\n"
            . "  <conditions>\n"
            . '    <add input="{HTTP_HOST}" pattern="' . self::xml($hostRe) . "\" />\n"
            . ($prefix === '' ? '' : '    <add input="{URL}" pattern="' . self::xml('^/' . $folderRe . '(/|$)') . "\" />\n")
            . "  </conditions>\n"
            . '  <action type="Redirect" url="' . self::xml($dest . '/{R:1}') . "\" redirectType=\"Permanent\" />\n"
            . "</rule>\n";

        return array('apache' => $apache, 'nginx' => $nginx, 'iis' => $iis);
    }

    private static function xml(string $text): string {
        return htmlspecialchars($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /* ------------------------------------------------------------------ */
    /* Redirect map (pure)                                                 */
    /* ------------------------------------------------------------------ */

    /**
     * Rows for a spreadsheet: the old address, the new address and how sure the match is.
     *
     * @param array<int, array{c: string, p: string, n: string}> $rows From UrlCheck::rows().
     * @param array<int, string>                                 $sites Network site ID => its address.
     * @return array<int, array{0: string, 1: string, 2: string}>
     */
    public static function mapRows(array $rows, string $oldBase, string $home, array $sites = array()): array {
        $oldBase = preg_match('#^https?://[A-Za-z0-9.-]+(:\d{1,5})?(/[A-Za-z0-9._~/-]*)?$#', $oldBase) === 1 ? rtrim($oldBase, '/') : '';
        $home    = rtrim($home, '/');
        $out     = array();
        foreach ($rows as $row) {
            if ($row['p'] === '' || $row['n'] === '') {
                continue;
            }
            $site   = rtrim((string) ($sites[(int) ($row['b'] ?? 0)] ?? $home), '/');
            // A site in a folder of the network had the same folder under the old address.
            $folder = strpos($site, $home . '/') === 0 ? substr($site, strlen($home)) : '';
            $out[]  = array(
                $oldBase . $folder . $row['p'],
                $site . $row['n'],
                $row['c'] === 'moved' ? 'moved' : 'review',
            );
        }
        return $out;
    }

    /* ------------------------------------------------------------------ */
    /* Tester (pure parts)                                                 */
    /* ------------------------------------------------------------------ */

    /**
     * What the first request showed: ok, different, none or error.
     */
    public static function verdict(int $status, string $location, string $expected): string {
        if ($status === 0) {
            return 'error';
        }
        if (in_array($status, array(301, 302, 303, 307, 308), true)) {
            // %e6 and %E6 are the same letter: WordPress stores one spelling and sends the other.
            if (Redirects::sameCase($location) !== Redirects::sameCase($expected)) {
                return 'different';
            }
            return $status === 301 || $status === 308 ? 'ok' : 'temporary';
        }
        return 'none';
    }

    /**
     * What the destination does: ok, notfound, chain, loop or other.
     */
    public static function chainVerdict(int $status, string $location, string $original): string {
        if ($status === 0) {
            return 'other';
        }
        if ($status >= 200 && $status < 300) {
            return 'ok';
        }
        if ($status === 404 || $status === 410) {
            return 'notfound';
        }
        if ($status >= 300 && $status < 400) {
            return Redirects::sameCase($location) === Redirects::sameCase($original) ? 'loop' : 'chain';
        }
        return 'other';
    }

    /**
     * The requests to make, at most MAX_JOBS. Every URL starts with this site's own origin.
     *
     * @param array<int, array<string, mixed>> $rules   Active rules.
     * @param array<string, string>            $pathMap Old path to new path (used only when the map is on).
     * @param array<int, string>               $samples Paths of real pages on this site, such as "/about/".
     * @return array<int, array{label: string, url: string, host: string, expected: string}>
     */
    public static function buildJobs(array $rules, array $pathMap, array $samples, string $currentHost, string $home, int $max = self::MAX_JOBS): array {
        $parts  = wp_parse_url($home);
        $origin = is_array($parts) && isset($parts['scheme'], $parts['host']) ? $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . (int) $parts['port'] : '') : '';
        if ($origin === '') {
            return array();
        }
        $jobs = array();
        $add  = static function (string $label, string $requestPath, string $host, string $expected) use (&$jobs, $origin, $max): void {
            if (count($jobs) < $max && UrlCheck::validPath($requestPath)) {
                $jobs[] = array('label' => $label, 'url' => $origin . $requestPath, 'host' => $host, 'expected' => $expected);
            }
        };
        $samples = array_values(array_unique(array_merge(array('/'), $samples)));

        foreach ($rules as $rule) {
            $host   = (string) $rule['host'];
            $prefix = (string) $rule['prefix'];
            if ($host !== $currentHost) {
                // The old domain, answered by this site: same path on the new address.
                foreach (array_slice($samples, 0, 6) as $path) {
                    $rest = $prefix === '' ? $path : $prefix . ($path === '/' ? '' : $path);
                    $add($host . $prefix . $path, $rest, $host, Redirects::destination($home, Redirects::restPath($rest, $prefix), ''));
                }
            } elseif ($prefix !== '') {
                // An old folder on this host: a page that does not exist under it.
                $rest = $prefix . '/slice-backup-test/';
                $add($host . $rest, $rest, '', Redirects::destination($home, Redirects::restPath($rest, $prefix), ''));
            }
        }
        $homePath = is_array($parts) && isset($parts['path']) ? rtrim((string) $parts['path'], '/') : '';
        foreach (array_slice($pathMap, 0, 5, true) as $old => $new) {
            $add($old, $homePath . $old, '', Redirects::destination($home, (string) $new, ''));
        }
        return $jobs;
    }

    /**
     * Runs the jobs through $fetch(url, hostHeader) until the deadline.
     *
     * @param array<int, array{label: string, url: string, host: string, expected: string}> $jobs
     * @param callable(string, string): array{status: int, location: string, error: string} $fetch
     * @return array{results: array<int, array<string, string>>, cut: bool}
     */
    public static function run(array $jobs, callable $fetch, float $deadline): array {
        $results = array();
        $cut     = false;
        foreach ($jobs as $index => $job) {
            if (microtime(true) > $deadline) {
                $cut = true;
                break;
            }
            $first   = $fetch($job['url'], $job['host']);
            $verdict = self::verdict((int) $first['status'], (string) $first['location'], $job['expected']);
            $row     = array(
                'label'    => $job['label'],
                'expected' => $job['expected'],
                'status'   => (string) $first['status'],
                'location' => (string) $first['location'],
                'verdict'  => $verdict,
                'after'    => '',
                'error'    => substr((string) $first['error'], 0, 160),
            );
            // Look at where a good redirect leads, for the first few only (it doubles the requests).
            if ($verdict === 'ok' && $index < 10) {
                $second       = $fetch($job['expected'], '');
                $row['after'] = self::chainVerdict((int) $second['status'], (string) $second['location'], $job['url']);
            }
            $results[] = $row;
        }
        return array('results' => $results, 'cut' => $cut);
    }

    /* ------------------------------------------------------------------ */
    /* WordPress side                                                      */
    /* ------------------------------------------------------------------ */

    /**
     * Paths of a few real pages, so the test uses addresses visitors would use.
     *
     * @return array<int, string>
     */
    private static function samplePaths(): array {
        $home  = untrailingslashit((string) home_url());
        $paths = array();
        $posts = get_posts(array('post_type' => array('post', 'page'), 'post_status' => 'publish', 'numberposts' => 5, 'has_password' => false, 'orderby' => 'date', 'order' => 'DESC'));
        foreach ($posts as $post) {
            $link = get_permalink($post);
            $rel  = is_string($link) ? UrlInventory::relative($link, $home) : null;
            if ($rel !== null && strpos($rel, '?') === false) {
                $paths[] = $rel;
            }
        }
        $terms = get_terms(array('taxonomy' => 'category', 'hide_empty' => true, 'number' => 2));
        if (is_array($terms)) {
            foreach ($terms as $term) {
                $link = get_term_link($term);
                $rel  = is_string($link) ? UrlInventory::relative($link, $home) : null;
                if ($rel !== null && strpos($rel, '?') === false) {
                    $paths[] = $rel;
                }
            }
        }
        return $paths;
    }

    /**
     * Sends the test requests (to this site only) and returns the results.
     *
     * @return array{results: array<int, array<string, string>>, cut: bool, tested: int}
     * @throws \InvalidArgumentException When nothing is switched on.
     */
    public static function test(): array {
        $rules = array_values(array_filter(Redirects::rules(), static function (array $rule): bool {
            return $rule['active'];
        }));
        $data    = get_option(Redirects::OPTION, array());
        $pathMap = is_array($data) && !empty($data['paths_active']) ? get_option(Redirects::PATHS_OPTION, array()) : array();
        $pathMap = is_array($pathMap) ? $pathMap : array();
        if ($rules === array() && $pathMap === array()) {
            throw new \InvalidArgumentException(esc_html__('Turn on a rule or the moved-address list first, then test it.', 'slice-backup'));
        }
        $home = (string) home_url();
        $host = wp_parse_url($home, PHP_URL_HOST);
        $jobs = self::buildJobs($rules, $pathMap, self::samplePaths(), Redirects::normalizeHost(is_string($host) ? $host : ''), $home);

        $fetch = static function (string $url, string $hostHeader): array {
            $response = wp_safe_remote_get($url, array(
                'redirection' => 0,
                'timeout'     => 5,
                'user-agent'  => 'Slice Backup redirect test',
                'headers'     => $hostHeader !== '' ? array('Host' => $hostHeader) : array(),
            ));
            if (is_wp_error($response)) {
                return array('status' => 0, 'location' => '', 'error' => $response->get_error_message());
            }
            $location = wp_remote_retrieve_header($response, 'location');
            return array(
                'status'   => (int) wp_remote_retrieve_response_code($response),
                'location' => is_array($location) ? (string) reset($location) : (string) $location,
                'error'    => '',
            );
        };
        $out           = self::run($jobs, $fetch, microtime(true) + self::TIME_LIMIT);
        $out['tested'] = count($out['results']);
        return $out;
    }
}
