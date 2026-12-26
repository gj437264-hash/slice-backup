<?php
/**
 * Redirects for a site that moved: old host or old folder to this site, and moved addresses.
 *
 * What this can and cannot do (see the readme): it only sees requests that reach THIS site. A rule
 * for an old domain works when that domain also points at this server. For an old domain that stays
 * on the old server, redirects belong on that server.
 *
 * Safety model:
 *  - A rule stores only a SOURCE (host and optional path prefix). The destination is always this
 *    site's own home URL. A stored or requested value can never choose where a visitor is sent.
 *  - The request host is used only to compare with stored hosts, never to build the destination.
 *  - The path map holds old path => new path pairs taken from this site's own permalinks by the
 *    address check, each validated as a local path. It is used only when WordPress would show a 404.
 *  - Never active for admin, login, cron, AJAX, REST, XML-RPC, WP-CLI or non-GET requests, and a
 *    wp-config.php constant (SLICE_BACKUP_DISABLE_REDIRECTS) switches everything off.
 *  - wp_safe_redirect() is used as a second check on the final address.
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Redirect rules, path map and the front-end handler.
 */
final class Redirects {
    public const OPTION       = 'slice_backup_redirects';
    public const PATHS_OPTION = 'slice_backup_redirect_paths';
    public const MAX_RULES    = 50;
    public const MAX_PATHS    = 5000;
    private const MAX_QUERY   = 2000;
    private const MAX_PATH    = 2000;
    private const MAX_PREFIX  = 200;

    public static function init(): void {
        add_action('template_redirect', array(__CLASS__, 'handle'), 1);
    }

    /* ------------------------------------------------------------------ */
    /* Pure helpers (unit-tested)                                          */
    /* ------------------------------------------------------------------ */

    /**
     * A host name without port, lower case, or '' when it is not a valid name.
     */
    public static function normalizeHost(string $host): string {
        $host = strtolower(trim($host));
        $host = (string) preg_replace('/:\d{1,5}$/', '', $host);
        $host = rtrim($host, '.');
        if ($host === '' || strlen($host) > 253) {
            return '';
        }
        return preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/', $host) === 1 ? $host : '';
    }

    /**
     * A path prefix: '' (whole site) or "/a/b" without a trailing slash. Null when invalid.
     */
    public static function normalizePrefix(string $prefix): ?string {
        $prefix = trim($prefix);
        if ($prefix === '' || $prefix === '/') {
            return '';
        }
        if ($prefix[0] !== '/') {
            $prefix = '/' . $prefix;
        }
        // Letters outside ASCII as a browser sends them, and one spelling for the codes.
        $prefix = (string) preg_replace_callback('/[\x80-\xff]/', static function (array $m): string {
            return rawurlencode($m[0]);
        }, $prefix);
        $prefix = self::sameCase(rtrim($prefix, '/'));
        if (strlen($prefix) > self::MAX_PREFIX || strpos($prefix, '//') !== false || strpos($prefix, '..') !== false) {
            return null;
        }
        if (preg_match('#^/[A-Za-z0-9._~%!$&\'()*+,;=:@/-]+$#', $prefix) !== 1) {
            return null;
        }
        return $prefix;
    }

    /**
     * %xx codes in capital letters: %d0 and %D0 mean the same. The length does not change.
     */
    public static function sameCase(string $path): string {
        return (string) preg_replace_callback('/%[0-9a-f]{2}/i', static function (array $m): string {
            return strtoupper($m[0]);
        }, $path);
    }

    /**
     * Checks a rule against this site. Returns the cleaned rule, or an error text.
     *
     * @return array{host: string, prefix: string, error: string}
     */
    public static function validateRule(string $host, string $prefix, string $currentHost, string $homePath): array {
        $cleanHost   = self::normalizeHost($host);
        $cleanPrefix = self::normalizePrefix($prefix);
        $result      = array('host' => $cleanHost, 'prefix' => (string) $cleanPrefix, 'error' => '');
        if ($cleanHost === '') {
            $result['error'] = __('Enter the old domain name only, for example old-site.com (no https:// and no path).', 'slice-backup');
        } elseif ($cleanPrefix === null) {
            $result['error'] = __('The old folder must look like /blog or /old/shop, with letters, numbers and simple punctuation only.', 'slice-backup');
        } elseif ($cleanHost === $currentHost && $cleanPrefix === '') {
            $result['error'] = __('That rule would send this site to itself. Use a different domain, or give an old folder.', 'slice-backup');
        } elseif ($cleanHost === $currentHost && $homePath !== '' && ($homePath === $cleanPrefix || strpos($homePath . '/', $cleanPrefix . '/') === 0)) {
            $result['error'] = __('That folder contains this site\'s own address, so the redirect would loop.', 'slice-backup');
        }
        return $result;
    }

    /**
     * Does the path equal the prefix or sit below it?
     */
    public static function hasPrefix(string $path, string $prefix): bool {
        if ($prefix === '') {
            return true;
        }
        $path   = self::sameCase($path);
        $prefix = self::sameCase($prefix);
        return $path === $prefix || strpos($path, $prefix . '/') === 0;
    }

    /**
     * The first active rule that matches, preferring the longest prefix.
     *
     * @param array<int, array<string, mixed>> $rules
     * @return array<string, mixed>|null
     */
    public static function matchRule(array $rules, string $host, string $path): ?array {
        $best = null;
        foreach ($rules as $rule) {
            if (empty($rule['active']) || (string) $rule['host'] !== $host || !self::hasPrefix($path, (string) $rule['prefix'])) {
                continue;
            }
            if ($best === null || strlen((string) $rule['prefix']) > strlen((string) $best['prefix'])) {
                $best = $rule;
            }
        }
        return $best;
    }

    /**
     * What is left of the path once the rule's prefix is removed. Always starts with "/".
     */
    public static function restPath(string $path, string $prefix): string {
        $rest = $prefix === '' ? $path : substr($path, strlen($prefix));
        return '/' . ltrim($rest, '/');
    }

    /**
     * Splits REQUEST_URI into a safe path and query. Null for anything unusual.
     *
     * @return array{path: string, query: string}|null
     */
    public static function cleanRequestTarget(string $uri): ?array {
        if ($uri === '' || $uri[0] !== '/' || strlen($uri) > self::MAX_PATH + self::MAX_QUERY + 1) {
            return null;
        }
        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $uri) === 1) {
            return null;
        }
        $uri   = explode('#', $uri, 2)[0];
        $parts = explode('?', $uri, 2);
        $path  = '/' . ltrim($parts[0], '/');
        $query = $parts[1] ?? '';
        if (strlen($path) > self::MAX_PATH || strlen($query) > self::MAX_QUERY) {
            return null;
        }
        return array('path' => $path, 'query' => $query);
    }

    /**
     * Admin, login, cron, REST and similar paths are never redirected.
     */
    public static function isProtectedTarget(string $path, string $query): bool {
        if (preg_match('#(^|/)(wp-admin|wp-login\.php|wp-cron\.php|wp-json|xmlrpc\.php|wp-comments-post\.php)(/|$)#i', $path) === 1) {
            return true;
        }
        return preg_match('/(^|&)rest_route=/', $query) === 1;
    }

    /**
     * The final address: this site's home URL plus the remaining path and query.
     */
    public static function destination(string $homeUrl, string $rest, string $query): string {
        return rtrim($homeUrl, '/') . $rest . ($query !== '' ? '?' . $query : '');
    }

    /**
     * Old path to this site's new path, trying with and without a trailing slash.
     *
     * @param array<string, string> $map
     */
    public static function lookupPath(array $map, string $relative): ?string {
        // WordPress writes the codes of a non-Latin slug in small letters, browsers in capitals.
        $capital = self::sameCase($relative);
        $small   = (string) preg_replace_callback('/%[0-9A-F]{2}/', static function (array $m): string {
            return strtolower($m[0]);
        }, $capital);
        foreach (array_unique(array($relative, $small, $capital)) as $form) {
            foreach (array($form, rtrim($form, '/') . '/', rtrim($form, '/')) as $key) {
                if ($key !== '' && isset($map[$key]) && is_string($map[$key])) {
                    return $map[$key];
                }
            }
        }
        return null;
    }

    /**
     * A rule that the detected change suggests, or null when none makes sense.
     *
     * @param array<string, mixed> $change From UrlCheck::describeChange().
     * @return array{host: string, prefix: string}|null
     */
    public static function suggest(array $change, string $currentHost, string $homePath): ?array {
        if (empty($change['changed']) || empty($change['oldBase'])) {
            return null;
        }
        $codes = (array) ($change['codes'] ?? array());
        if (!in_array('host', $codes, true) && !in_array('www', $codes, true) && !in_array('path', $codes, true)) {
            return null; // Only the protocol or port changed: the web server or CDN should handle that.
        }
        $old    = wp_parse_url((string) $change['oldBase']);
        $host   = is_array($old) && isset($old['host']) ? (string) $old['host'] : '';
        $prefix = is_array($old) && isset($old['path']) ? (string) $old['path'] : '';
        $rule   = self::validateRule($host, $prefix, $currentHost, $homePath);
        return $rule['error'] === '' ? array('host' => $rule['host'], 'prefix' => $rule['prefix']) : null;
    }

    /* ------------------------------------------------------------------ */
    /* Stored data                                                         */
    /* ------------------------------------------------------------------ */

    /**
     * @return array<string, mixed>
     */
    private static function stored(): array {
        $data = get_option(self::OPTION, array());
        return is_array($data) ? $data : array();
    }

    /**
     * @param array<string, mixed> $data
     * @return array<int, array{id: string, host: string, prefix: string, active: bool, created: int}>
     */
    private static function cleanRules(array $data): array {
        $rules = array();
        foreach ((array) ($data['rules'] ?? array()) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $host   = self::normalizeHost((string) ($row['host'] ?? ''));
            $prefix = self::normalizePrefix((string) ($row['prefix'] ?? ''));
            $id     = preg_replace('/[^a-f0-9]/', '', (string) ($row['id'] ?? ''));
            if ($host === '' || $prefix === null || $id === '' || $id === null) {
                continue;
            }
            $rules[] = array(
                'id'      => substr($id, 0, 16),
                'host'    => $host,
                'prefix'  => $prefix,
                'active'  => !empty($row['active']),
                'created' => (int) ($row['created'] ?? 0),
            );
            if (count($rules) >= self::MAX_RULES) {
                break;
            }
        }
        return $rules;
    }

    /**
     * @return array<int, array{id: string, host: string, prefix: string, active: bool, created: int}>
     */
    public static function rules(): array {
        return self::cleanRules(self::stored());
    }

    private static function currentHost(): string {
        $host = wp_parse_url((string) home_url(), PHP_URL_HOST);
        return self::normalizeHost(is_string($host) ? $host : '');
    }

    private static function homePath(): string {
        $path = wp_parse_url((string) home_url(), PHP_URL_PATH);
        return is_string($path) ? rtrim($path, '/') : '';
    }

    /**
     * Everything the admin card shows.
     *
     * @return array<string, mixed>
     */
    public static function state(): array {
        $data    = self::stored();
        $summary = UrlCheck::summary();
        $counts  = is_array($summary) ? (array) $summary['counts'] : array();
        $suggest = null;
        if (is_array($summary)) {
            $suggest = self::suggest((array) $summary['change'], self::currentHost(), self::homePath());
            if ($suggest !== null) {
                foreach (self::rules() as $rule) {
                    if ($rule['host'] === $suggest['host'] && $rule['prefix'] === $suggest['prefix']) {
                        $suggest = null; // Already added.
                        break;
                    }
                }
            }
        }
        $home  = (string) home_url();
        $rules = array();
        foreach (self::rules() as $rule) {
            // Text for the OLD server, only for a rule whose domain is not this site's own.
            $rule['snippets'] = $rule['host'] !== self::currentHost() ? RedirectTools::snippets($rule['host'], $rule['prefix'], $home) : null;
            $rules[]          = $rule;
        }
        return array(
            'home'       => $home,
            'mapCsvUrl'  => is_array($summary) && (string) $summary['bundle'] !== '' ? add_query_arg(array('action' => 'slice_backup_redirect_map_csv', 'nonce' => wp_create_nonce('slice_backup_download')), admin_url('admin-ajax.php')) : '',
            'rules'      => $rules,
            'suggestion' => $suggest,
            'currentHost' => self::currentHost(),
            'disabled'   => self::disabledByConstant(),
            'paths'      => array(
                'active'    => !empty($data['paths_active']),
                'count'     => (int) ($data['paths_count'] ?? 0),
                'moved'     => (int) ($counts['moved'] ?? 0),
                'suggested' => (int) ($counts['suggested'] ?? 0),
                'available' => is_array($summary) && (string) $summary['bundle'] !== '',
            ),
        );
    }

    private static function disabledByConstant(): bool {
        return defined('SLICE_BACKUP_DISABLE_REDIRECTS') && SLICE_BACKUP_DISABLE_REDIRECTS;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function save(array $data): void {
        update_option(self::OPTION, $data, true);
    }

    /**
     * Runs one change from the admin screen and returns the new state.
     *
     * @param array<string, string> $args Already sanitized text values.
     * @return array<string, mixed>
     * @throws \InvalidArgumentException When the change is refused.
     */
    public static function apply(string $op, array $args): array {
        $data          = self::stored();
        $rules         = self::cleanRules($data);
        $data['rules'] = $rules;

        switch ($op) {
            case 'add':
            case 'add_detected':
                if (count($rules) >= self::MAX_RULES) {
                    throw new \InvalidArgumentException(esc_html__('You have reached the limit of 50 redirect rules.', 'slice-backup'));
                }
                $host   = (string) ($args['host'] ?? '');
                $prefix = (string) ($args['prefix'] ?? '');
                if ($op === 'add_detected') {
                    // Taken from the stored address check, never from the request.
                    $suggest = self::state()['suggestion'];
                    if (!is_array($suggest)) {
                        throw new \InvalidArgumentException(esc_html__('There is no detected change to turn into a rule.', 'slice-backup'));
                    }
                    $host   = (string) $suggest['host'];
                    $prefix = (string) $suggest['prefix'];
                }
                $rule = self::validateRule($host, $prefix, self::currentHost(), self::homePath());
                if ($rule['error'] !== '') {
                    throw new \InvalidArgumentException(esc_html($rule['error']));
                }
                foreach ($rules as $existing) {
                    if ($existing['host'] === $rule['host'] && $existing['prefix'] === $rule['prefix']) {
                        throw new \InvalidArgumentException(esc_html__('That rule already exists.', 'slice-backup'));
                    }
                }
                // New rules start switched off, so they can be reviewed before they affect visitors.
                $rules[] = array(
                    'id'      => bin2hex(random_bytes(6)),
                    'host'    => $rule['host'],
                    'prefix'  => $rule['prefix'],
                    'active'  => false,
                    'created' => time(),
                );
                break;

            case 'toggle':
            case 'delete':
                $id    = preg_replace('/[^a-f0-9]/', '', (string) ($args['id'] ?? ''));
                $found = false;
                foreach ($rules as $key => $rule) {
                    if ($rule['id'] !== $id) {
                        continue;
                    }
                    $found = true;
                    if ($op === 'delete') {
                        unset($rules[$key]);
                    } else {
                        $rules[$key]['active'] = \SliceBackup\MigratorEngine::truthy($args['active'] ?? '');
                    }
                }
                if (!$found) {
                    throw new \InvalidArgumentException(esc_html__('That rule no longer exists. Reload the page.', 'slice-backup'));
                }
                $rules = array_values($rules);
                break;

            case 'paths_apply':
                $count = self::buildPathMap(\SliceBackup\MigratorEngine::truthy($args['include_suggested'] ?? ''));
                $data['paths_count']  = $count;
                // Permanent redirects stay in browsers: a new list waits to be switched on, after a look.
                $data['paths_active'] = false;
                break;

            case 'paths_toggle':
                $data['paths_active'] = (int) ($data['paths_count'] ?? 0) > 0 && \SliceBackup\MigratorEngine::truthy($args['active'] ?? '');
                break;

            case 'paths_clear':
                delete_option(self::PATHS_OPTION);
                $data['paths_count']  = 0;
                $data['paths_active'] = false;
                break;

            default:
                throw new \InvalidArgumentException(esc_html__('Unknown action.', 'slice-backup'));
        }

        $data['rules'] = $rules;
        self::save($data);
        return self::state();
    }

    /**
     * Stores old path => new path from the latest address check. Returns how many pairs were stored.
     * The pairs come from the report file written by this plugin, not from the request.
     */
    private static function buildPathMap(bool $includeSuggested): int {
        $summary = UrlCheck::summary();
        if (!is_array($summary) || (string) $summary['bundle'] === '') {
            throw new \InvalidArgumentException(esc_html__('Run the address check first (it runs after a restore).', 'slice-backup'));
        }
        $blog = is_multisite() ? (int) get_current_blog_id() : 0;
        $map  = array();
        $classes = $includeSuggested ? array('moved', 'suggested') : array('moved');
        foreach ($classes as $class) {
            foreach (UrlCheck::rows((string) $summary['bundle'], $class, self::MAX_PATHS) as $row) {
                if (count($map) >= self::MAX_PATHS) {
                    break 2;
                }
                if ((int) $row['b'] !== 0 && (int) $row['b'] !== $blog) {
                    continue;
                }
                $old = (string) $row['p'];
                $new = (string) $row['n'];
                if ($new === '' || $old === $new || !UrlCheck::validPath($old) || !UrlCheck::validPath($new) || strpos($old, '?') !== false || isset($map[$old])) {
                    continue;
                }
                $map[$old] = $new;
            }
        }
        if ($map === array()) {
            delete_option(self::PATHS_OPTION);
            return 0;
        }
        update_option(self::PATHS_OPTION, $map, false);
        return count($map);
    }

    /* ------------------------------------------------------------------ */
    /* Front end                                                           */
    /* ------------------------------------------------------------------ */

    /**
     * Sends a 301 when an active rule or the path map applies. Does nothing otherwise.
     */
    public static function handle(): void {
        if (self::disabledByConstant() || is_admin() || wp_doing_ajax() || wp_doing_cron()) {
            return;
        }
        if ((defined('REST_REQUEST') && REST_REQUEST) || (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST) || (defined('WP_CLI') && WP_CLI)) {
            return;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Compared with fixed words only.
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : '';
        if ($method !== 'GET' && $method !== 'HEAD') {
            return;
        }

        $data      = self::stored();
        $rules     = array_filter(self::cleanRules($data), static function (array $rule): bool {
            return $rule['active'];
        });
        if ($rules !== array()) {
            // Checked again: the site's own address can have changed since a rule was added, and the rule would loop now.
            $current  = self::currentHost();
            $homeNow  = self::homePath();
            $rules    = array_filter($rules, static function (array $rule) use ($current, $homeNow): bool {
                return self::validateRule($rule['host'], $rule['prefix'], $current, $homeNow)['error'] === '';
            });
        }
        $pathsOn   = !empty($data['paths_active']);
        if ($rules === array() && !$pathsOn) {
            return;
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Cleaned by cleanRequestTarget() and normalizeHost() before any use.
        $target = self::cleanRequestTarget(isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '');
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- See above.
        $host   = self::normalizeHost(isset($_SERVER['HTTP_HOST']) ? (string) $_SERVER['HTTP_HOST'] : '');
        if ($target === null || $host === '' || self::isProtectedTarget($target['path'], $target['query'])) {
            return;
        }

        $home = (string) home_url();
        $dest = '';
        $rule = self::matchRule(array_values($rules), $host, $target['path']);
        if ($rule !== null) {
            // A rule for another host is always safe to apply: that host only reaches us because it was pointed here.
            // A rule for this host (an old folder) is applied only when WordPress has no page for the address.
            if ($rule['host'] !== self::currentHost() || is_404()) {
                $dest = self::destination($home, self::restPath($target['path'], (string) $rule['prefix']), $target['query']);
            }
        } elseif ($pathsOn && is_404() && $host === self::currentHost()) {
            $map = get_option(self::PATHS_OPTION, array());
            $homePath = self::homePath();
            $relative = ($homePath !== '' && self::hasPrefix($target['path'], $homePath)) ? self::restPath($target['path'], $homePath) : $target['path'];
            $new = is_array($map) ? self::lookupPath($map, $relative) : null;
            if ($new !== null && UrlCheck::validPath($new)) {
                $dest = self::destination($home, $new, $target['query']);
            }
        }
        if ($dest === '') {
            return;
        }

        // Never redirect to the address that was asked for.
        $parts = wp_parse_url($dest);
        $same  = is_array($parts)
            && self::normalizeHost((string) ($parts['host'] ?? '')) === $host
            && (string) ($parts['path'] ?? '/') === $target['path']
            && (string) ($parts['query'] ?? '') === $target['query'];
        if ($same) {
            return;
        }

        wp_safe_redirect($dest, 301, 'Slice Backup');
        exit;
    }
}
