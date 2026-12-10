<?php
/**
 * Path jail that prevents "Zip Slip" directory traversal (CWE-22) during extraction, and
 * the safe summary of wp-config.php that is stored in a bundle.
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Archive path validation and wp-config.php summary.
 */
final class SecuritySanitizer {
    /**
     * Constants whose value is kept in the wp-config.php copy stored in a bundle. Everything
     * else is left out, so a secret can never travel off-site however wp-config.php declares
     * it: through define() or const, through a variable assigned earlier, a function call, a
     * concatenation or an include. Authentication keys, salts, the cookie hash, the
     * database user name and the database password are not on this list, and are never copied.
     */
    private const WP_CONFIG_KEPT_CONSTANTS = array(
        'DB_NAME',
        'DB_HOST',
        'DB_CHARSET',
        'DB_COLLATE',
        'WP_HOME',
        'WP_SITEURL',
        'WPLANG',
        'WP_DEBUG',
        'WP_DEBUG_LOG',
        'WP_DEBUG_DISPLAY',
        'SCRIPT_DEBUG',
        'WP_CACHE',
        'WP_MEMORY_LIMIT',
        'WP_MAX_MEMORY_LIMIT',
        'DISABLE_WP_CRON',
        'ALTERNATE_WP_CRON',
        'WP_POST_REVISIONS',
        'AUTOSAVE_INTERVAL',
        'EMPTY_TRASH_DAYS',
        'DISALLOW_FILE_EDIT',
        'DISALLOW_FILE_MODS',
        'FORCE_SSL_ADMIN',
        'CONCATENATE_SCRIPTS',
        'WP_AUTO_UPDATE_CORE',
        'AUTOMATIC_UPDATER_DISABLED',
        'WP_ALLOW_MULTISITE',
        'MULTISITE',
        'SUBDOMAIN_INSTALL',
        'DOMAIN_CURRENT_SITE',
        'PATH_CURRENT_SITE',
        'SITE_ID_CURRENT_SITE',
        'BLOG_ID_CURRENT_SITE',
    );

    /**
     * Returns a safe, human-readable summary of wp-config.php for a backup bundle.
     *
     * Only defines of the constants listed in WP_CONFIG_KEPT_CONSTANTS whose value is a plain
     * literal (a quoted string without variables, a number, true, false or null), and a
     * literal $table_prefix, are copied. Every other line is dropped, including keys, salts,
     * the cookie hash and the database user name and password, so nothing secret is ever written to the
     * bundle. The copy documents the source site's configuration; it is never executed or
     * applied.
     */
    public static function redactWpConfig(string $contents): string {
        $names  = implode('|', array_map('preg_quote', self::WP_CONFIG_KEPT_CONSTANTS));
        $single = "'[^'\\\\\r\n]*'";
        $double = '"[^"\\\\$\r\n]*"';
        $value  = '(?:' . $single . '|' . $double . '|-?\d+|true|false|null)';
        $lines  = array(
            '<?php',
            '// Summary of wp-config.php written by Slice Backup.',
            '// Only non-secret settings are listed. Authentication keys and salts, the cookie hash,',
            '// the database user name and password and all other code were left out on purpose.',
        );

        // Comments are removed first, so a commented-out define() is not copied.
        $code = (string) preg_replace('~/\*.*?\*/~s', '', $contents);
        $code = (string) preg_replace('~^[ \t]*(?://|#)[^\r\n]*$~m', '', $code);

        $pattern = '~^[ \t]*\\\\?define\s*\(\s*([\'"])(' . $names . ')\1\s*,\s*(' . $value . ')\s*\)\s*;~m';
        if (preg_match_all($pattern, $code, $found, PREG_SET_ORDER)) {
            foreach ($found as $match) {
                $lines[] = "define('" . $match[2] . "', " . $match[3] . ');';
            }
        }
        if (preg_match('~^[ \t]*\$table_prefix\s*=\s*(\'[A-Za-z0-9_]*\'|"[A-Za-z0-9_]*")\s*;~m', $code, $prefix)) {
            $lines[] = '$table_prefix = ' . $prefix[1] . ';';
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Resolves an archive entry name inside $baseDirectory, or throws if it would escape it.
     *
     * @throws \RuntimeException When the entry is unsafe.
     */
    public static function assertPathInJail(string $relativePath, string $baseDirectory): string {
        if (strpos($relativePath, "\0") !== false) {
            throw new \RuntimeException(esc_html(sprintf('Null byte in archive entry: %s', $relativePath)));
        }

        $clean = str_replace('\\', '/', $relativePath);

        // Absolute paths and Windows drive letters / stream wrappers are never valid entries.
        if (preg_match('#^(/|[A-Za-z]:|[A-Za-z][A-Za-z0-9+.-]*://)#', $clean)) {
            throw new \RuntimeException(esc_html(sprintf('Absolute path in archive entry: %s', $relativePath)));
        }

        $parts = array();
        foreach (explode('/', $clean) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                throw new \RuntimeException(esc_html(sprintf('Directory traversal in archive entry: %s', $relativePath)));
            }
            $parts[] = $part;
        }

        $base   = rtrim(wp_normalize_path((string) (realpath($baseDirectory) ?: $baseDirectory)), '/');
        $target = $base . '/' . implode('/', $parts);

        $isWindows   = DIRECTORY_SEPARATOR === '\\';
        $haystack    = $isWindows ? strtolower($target) : $target;
        $needle      = $isWindows ? strtolower($base . '/') : $base . '/';
        if (strpos($haystack . '/', $needle) !== 0) {
            throw new \RuntimeException(esc_html(sprintf('Archive entry escapes the extraction folder: %s', $relativePath)));
        }

        return $target;
    }
}
