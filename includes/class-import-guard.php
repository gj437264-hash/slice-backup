<?php
/**
 * What a bundle may write during a restore: which statements of its database.sql may run, and
 * which files of its "uploads" and "languages" folders may be copied.
 *
 * Decides whether one statement of a bundle's database.sql may run during a restore.
 *
 * A restore imports the dump into staging tables (a random prefix) and swaps them in at the
 * end, so nothing in a bundle should be able to touch a live table. The statement has to be
 * checked as a whole for that to be true: a check of the first table name alone lets
 * `DROP TABLE IF EXISTS staging, live_table` or `UPDATE staging JOIN live_table SET ...`
 * through. Only the exact statement shapes the dumper writes are accepted; everything else is
 * skipped and reported.
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Allow-list for the statements of a bundled SQL dump.
 */
final class ImportGuard {
    /**
     * WordPress's own tables (single site and network), without the table prefix.
     */
    private const CORE_TABLES = array(
        'options', 'posts', 'postmeta', 'users', 'usermeta', 'terms', 'term_taxonomy', 'term_relationships',
        'termmeta', 'comments', 'commentmeta', 'links', 'blogs', 'blogmeta', 'blog_versions',
        'registration_log', 'signups', 'site', 'sitemeta',
    );

    /**
     * Whether the statement is one the dumper writes, and writes only to a table whose name
     * starts with $stagePrefix. The statement must already have its table prefix rewritten.
     */
    public static function allows(string $sql, string $stagePrefix): bool {
        if ($stagePrefix === '') {
            return false;
        }

        // Session settings the dump begins and ends with. Nothing else may be set: no
        // PASSWORD, no GLOBAL, no user variables.
        if (preg_match('/^SET\s/i', $sql) === 1) {
            return preg_match(
                '/^SET\s+(?:NAMES\s+[a-z0-9_]+(?:\s+COLLATE\s+[a-z0-9_]+)?|(?:FOREIGN_KEY_CHECKS|UNIQUE_CHECKS)\s*=\s*[01]|SQL_MODE\s*=\s*\'[A-Z_,]*\'|time_zone\s*=\s*\'[-+0-9:]+\')\s*;\s*$/i',
                $sql
            ) === 1;
        }

        // One table, nothing after it: a comma-separated list would drop more than one.
        if (preg_match('/^DROP TABLE IF EXISTS `([^`]+)`\s*;\s*$/', $sql, $m) === 1) {
            return self::staged($m[1], $stagePrefix);
        }

        if (preg_match('/^CREATE TABLE `([^`]+)`\s*\(/', $sql, $m) === 1) {
            return self::staged($m[1], $stagePrefix) && self::createIsSelfContained($sql, $stagePrefix);
        }

        // Columns are backticked names, so the header ends at VALUES and the (large) rows
        // are never scanned. An INSERT can only write the table it names.
        if (preg_match('/^INSERT INTO `([^`]+)`(?:\s*\((?:\s*`[^`]+`\s*,?)+\))?\s*VALUES\b/', $sql, $m) === 1) {
            return self::staged($m[1], $stagePrefix);
        }

        // "UPDATE `t` SET": a single table straight after UPDATE, so no JOIN, no table list,
        // no alias that could name a second table.
        if (preg_match('/^UPDATE `([^`]+)`\s+SET\s/', $sql, $m) === 1) {
            return self::staged($m[1], $stagePrefix);
        }

        return false;
    }

    /**
     * Whether a statement that failed or was skipped leaves the staged database incomplete in a
     * way that must stop the restore: it builds or fills one of WordPress's own tables (options,
     * posts, users ...), or the table it names cannot be read. A failure on another table (a
     * plugin table this server does not support) is only reported, as before.
     *
     * The statement must already have its table prefix rewritten to $stagePrefix.
     */
    public static function isCritical(string $sql, string $stagePrefix): bool {
        if (preg_match('/^(?:CREATE TABLE|INSERT INTO)\s/', $sql) !== 1) {
            return false; // Only statements that create or fill a table lose data.
        }
        if (preg_match('/^(?:CREATE TABLE|INSERT INTO)\s+`([^`]+)`/', $sql, $m) !== 1) {
            return true; // The table name cannot be read: the statement is damaged.
        }
        $name = (string) $m[1];
        if ($stagePrefix !== '' && strpos($name, $stagePrefix) === 0) {
            $name = substr($name, strlen($stagePrefix));
        }
        if (preg_match('/^[A-Za-z0-9_$]+$/', $name) !== 1) {
            return true; // Not a possible table name: damaged.
        }
        return preg_match('/^(?:[0-9]+_)?(?:' . implode('|', self::CORE_TABLES) . ')$/', $name) === 1;
    }

    /**
     * Whether a file from the bundle's "uploads" or "languages" folder must not be copied.
     *
     * Restoring media or translations must not be a way to put code on the server. PHP files and
     * `.user.ini` are never copied from these two folders (WordPress's own `*.l10n.php`
     * translation files are the one exception, in languages). A `.htaccess` or `web.config` is
     * copied when it only protects a folder (WooCommerce and others rely on that) and refused
     * when it hands files to a script handler or changes PHP settings.
     *
     * @param string $component 'uploads' or 'languages'.
     * @param string $name      File name.
     * @param string $path      Where the file was unpacked (read only for .htaccess and web.config).
     */
    public static function blocksFile(string $component, string $name, string $path): bool {
        if ($component !== 'uploads' && $component !== 'languages') {
            return false;
        }
        $lower = strtolower($name);

        if ($component === 'languages' && substr($lower, -9) === '.l10n.php') {
            return false;
        }
        // The "Silence is golden" index.php that WordPress and many plugins put in a folder: a comment only, no code.
        if ($lower === 'index.php' && self::isSilentIndex($path)) {
            return false;
        }
        if (preg_match('/\.(?:php[0-9]*|phtml|pht|phps|phar|inc|shtml?|cgi|pl|py|asp|aspx|jsp)(?:\.|$)/', $lower) === 1) {
            return true; // Also "x.php.jpg": some servers run the first known extension.
        }
        if ($lower === '.user.ini' || $lower === 'php.ini') {
            return true;
        }
        if ($lower === '.htaccess' || $lower === 'web.config') {
            $size = is_file($path) ? (int) filesize($path) : 0;
            if ($size > 65536) {
                return true;
            }
            $text = $size > 0 ? (string) file_get_contents($path) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a small file unpacked from the bundle.
            return preg_match('/AddHandler|SetHandler|AddType|AddOutputFilter|php_value|php_flag|php_admin|auto_(?:prepend|append)_file|ExecCGI|RemoveHandler|Action\s|RewriteRule[^\n]*\.php|<handlers|fastCgi|scriptProcessor|<add\s[^>]*path/i', $text) === 1;
        }
        return false;
    }

    private static function isSilentIndex(string $path): bool {
        if (!is_file($path) || (int) filesize($path) > 512) {
            return false;
        }
        $text = (string) file_get_contents($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a tiny file unpacked from the bundle.
        return preg_match('~^\xEF?\xBB?\xBF?<\?php\s*(?:(?://|#)[^\r\n]*\s*|/\*(?:(?!\*/).)*\*/\s*)*(?:\?>\s*)?$~s', $text) === 1;
    }

    private static function staged(string $table, string $stagePrefix): bool {
        return strpos($table, $stagePrefix) === 0;
    }

    /**
     * A CREATE TABLE that only defines columns: no "AS SELECT" copy from another table, and no
     * foreign key to a table outside the staging set.
     */
    private static function createIsSelfContained(string $sql, string $stagePrefix): bool {
        if (preg_match_all('/REFERENCES\s+`([^`]+)`/i', $sql, $refs) > 0) {
            foreach ($refs[1] as $referenced) {
                if (!self::staged((string) $referenced, $stagePrefix)) {
                    return false;
                }
            }
        }

        // Take out quoted strings and identifiers (comments and defaults may say "select"), then
        // look for the keyword.
        $plain = preg_replace(array('/\'(?>[^\'\\\\]++|\\\\.|\'\')*+\'/s', '/`[^`]*+`/'), '', $sql);
        if (!is_string($plain)) {
            return false;
        }
        return preg_match('/\bSELECT\b/i', $plain) !== 1;
    }
}
