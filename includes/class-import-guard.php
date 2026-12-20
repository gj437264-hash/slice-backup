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
                '/^SET\s+(?:NAMES\s+[a-z0-9_]+(?:\s+COLLATE\s+[a-z0-9_]+)?|(?:FOREIGN_KEY_CHECKS|UNIQUE_CHECKS)\s*=\s*[01]|SQL_MODE\s*=\s*\'(?:NO_AUTO_VALUE_ON_ZERO)?\'|time_zone\s*=\s*\'[-+0-9:]+\')\s*;\s*$/i',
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

        // Columns are backticked names, so the header ends at VALUES. An INSERT can only write the
        // table it names, and its values must be data: see valuesAreData().
        if (preg_match('/^INSERT INTO `([^`]+)`(?:\s*\((?:\s*`[^`]+`\s*,?)+\))?\s*VALUES\b/', $sql, $m) === 1) {
            return self::staged($m[1], $stagePrefix) && self::valuesAreData($sql);
        }

        // "UPDATE `t` SET": a single table straight after UPDATE, so no JOIN, no table list,
        // no alias that could name a second table.
        if (preg_match('/^UPDATE `([^`]+)`\s+SET\s/', $sql, $m) === 1) {
            return self::staged($m[1], $stagePrefix) && self::valuesAreData($sql);
        }

        return false;
    }

    /**
     * Whether the values of an INSERT or UPDATE are data: no sub-query that could read a live table
     * (its result would end up in a staged row, and so on the site), and none of the functions that
     * read a file, stall the server or take a lock.
     *
     * Most statements contain none of these words anywhere, which one fast scan settles. Only a
     * statement that does (a post that talks about SELECT) is looked at again with the quoted text
     * and the quoted names taken out. A statement that cannot be read that way is refused.
     */
    private static function valuesAreData(string $sql): bool {
        $words = 'select|sleep|benchmark|load_file|union|outfile|dumpfile|get_lock|release_lock|master_pos_wait';
        if (preg_match('/' . $words . '/i', $sql) === 0) {
            return true; // 0 = no match; false (an engine limit) falls through to the careful check.
        }
        $plain = self::withoutLiterals($sql);
        if ($plain === null) {
            return false;
        }
        $plain = preg_replace('/`[^`]*+`/', '', $plain);
        if (!is_string($plain)) {
            return false;
        }
        return preg_match('/\b(?:' . $words . ')\b/i', $plain) !== 1;
    }

    /**
     * The statement with every single-quoted text replaced by '' (a backslash escapes the next
     * character, a doubled quote is a quote). Walks the text with strpos/strcspn instead of a regular
     * expression, so a multi-megabyte row costs no more than its length. Null when a quote is not closed.
     */
    private static function withoutLiterals(string $sql): ?string {
        $out = '';
        $len = strlen($sql);
        $pos = 0;
        while ($pos < $len) {
            $quote = strpos($sql, "'", $pos);
            if ($quote === false) {
                return $out . substr($sql, $pos);
            }
            $out .= substr($sql, $pos, $quote - $pos) . "''";
            $i    = $quote + 1;
            while (true) {
                $i += strcspn($sql, "\\'", $i);
                if ($i >= $len) {
                    return null;
                }
                if ($sql[$i] === '\\') {
                    $i += 2;
                    continue;
                }
                if (($sql[$i + 1] ?? '') === "'") {
                    $i += 2; // A doubled quote inside the text.
                    continue;
                }
                $i++;
                break;
            }
            $pos = $i;
        }
        return $out;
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

        // WordPress's own translation files are PHP: "<?php return array(...);" made of text and numbers only.
        // From a bundle one is copied only when it really is that, never when it holds code.
        if ($component === 'languages' && substr($lower, -9) === '.l10n.php') {
            return !self::isDataOnlyPhp($path);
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
            $text = self::smallText($path, 65536);
            return $text === null || !($lower === '.htaccess' ? self::isProtectionHtaccess($text) : self::isProtectionWebConfig($text));
        }
        return false;
    }

    /**
     * Whether a server config file from the bundle's root folder (".htaccess", "web.config") must not
     * be copied. A site's own file holds rewrite rules, so unlike a media folder's file it cannot be
     * limited to "deny" lines; what is refused is anything that hands files to a script handler or
     * another content type, changes PHP settings, or proxies to another address.
     */
    public static function blocksRootConfig(string $name, string $path): bool {
        $lower = strtolower($name);
        if ($lower !== '.htaccess' && $lower !== 'web.config') {
            return false;
        }
        $text = self::smallText($path, 262144);
        if ($text === null) {
            return true;
        }
        if ($lower === '.htaccess') {
            return preg_match('/^\s*(?:AddHandler|SetHandler|AddType|ForceType|AddOutputFilter|AddInputFilter|SetOutputFilter|SetInputFilter|RemoveHandler|RemoveType|Action|Script|ScriptAlias|php_value|php_flag|php_admin_value|php_admin_flag|auto_prepend_file|auto_append_file|Options\s[^\n]*\+?ExecCGI|SetEnvIf|PassEnv|ProxyPass|ProxyPassMatch|ProxyRemote|LoadModule)\b/im', $text) === 1
                || preg_match('/\bRewrite(?:Rule|Cond)\b[^\n]*\[[^\]\n]*\b(?:T|H|P|proxy|type|handler)\b/i', $text) === 1;
        }
        return preg_match('/<(?:handlers|fastCgi|httpRuntime|system\.web|isapiFilters|modules|globalModules|httpProtocol)\b|scriptProcessor|<add\s[^>]*(?:path|type|scriptProcessor)=/i', $text) === 1;
    }

    /**
     * The file's text when it is a regular file no bigger than $max bytes, otherwise null.
     */
    private static function smallText(string $path, int $max): ?string {
        if (!is_file($path) || is_link($path)) {
            return null;
        }
        $size = (int) filesize($path);
        if ($size > $max) {
            return null;
        }
        return $size > 0 ? (string) file_get_contents($path) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a small file unpacked from the bundle.
    }

    /**
     * An .htaccess that only protects a folder: comments, blank lines and these lines, nothing else
     * (an allow-list: a directive nobody thought of is refused, not let through).
     */
    private static function isProtectionHtaccess(string $text): bool {
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: array() as $line) {
            $line = trim((string) $line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $ok = preg_match(
                '~^(?:</?IfModule\b[^>\n]*>|</?Files(?:Match)?\b[^>\n]*>|Require\s+(?:all\s+denied|all\s+granted|ip\s+[0-9a-fA-F:./ ]+)|Order\s+(?:deny,\s*allow|allow,\s*deny)|(?:Deny|Allow)\s+from\s+(?:all|[0-9a-fA-F:./]+)|Options(?:\s+-[A-Za-z]+)+|IndexIgnore\s+\*)$~i',
                $line
            );
            if ($ok !== 1) {
                return false;
            }
        }
        return true;
    }

    /**
     * A web.config that only protects a folder: the one this plugin writes (white space aside).
     */
    private static function isProtectionWebConfig(string $text): bool {
        $known = '<?xmlversion="1.0"encoding="UTF-8"?><configuration><system.webServer><security><requestFiltering><fileExtensionsallowUnlisted="false"/></requestFiltering></security></system.webServer></configuration>';
        return preg_replace('/\s+/', '', $text) === $known;
    }

    /**
     * Whether a PHP file is only data: "<?php return array(...);" built from text, numbers, true, false
     * and null. Decided with the tokenizer; without it, nothing is accepted.
     */
    private static function isDataOnlyPhp(string $path): bool {
        $text = self::smallText($path, 8388608);
        if ($text === null || !function_exists('token_get_all')) {
            return false;
        }
        $returned = false;
        foreach (token_get_all($text) as $token) {
            if (!is_array($token)) {
                if (strpos('[](),;-', $token) === false) {
                    return false;
                }
                continue;
            }
            $id = $token[0];
            if ($id === T_RETURN) {
                if ($returned) {
                    return false;
                }
                $returned = true;
                continue;
            }
            if (in_array($id, array(T_OPEN_TAG, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_ARRAY, T_CONSTANT_ENCAPSED_STRING, T_LNUMBER, T_DNUMBER, T_DOUBLE_ARROW), true)) {
                continue;
            }
            if ($id === T_STRING && in_array(strtolower((string) $token[1]), array('true', 'false', 'null'), true)) {
                continue;
            }
            return false;
        }
        return $returned;
    }

    /**
     * Whether a file is the "Silence is golden" stub: PHP comments and nothing else.
     *
     * Decided with PHP's own tokenizer, not a regular expression. A "//" comment ends at "?>" in
     * PHP, so a pattern that lets a comment run to the end of the line also accepts a second PHP
     * block after a "?>" on the same line. Here only the open tag, comments and white space are
     * allowed; a closing tag may follow only if nothing but white space comes after it.
     */
    private static function isSilentIndex(string $path): bool {
        if (!is_file($path) || (int) filesize($path) > 512) {
            return false;
        }
        $text = (string) file_get_contents($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a tiny file unpacked from the bundle.
        if (strncmp($text, "\xEF\xBB\xBF", 3) === 0) {
            $text = substr($text, 3); // UTF-8 byte order mark.
        }
        if (!function_exists('token_get_all')) {
            // No tokenizer on this server: accept only the exact stubs WordPress and plugins write.
            $plain = trim(str_replace("\r\n", "\n", $text));
            return in_array($plain, array('<?php // Silence is golden.', "<?php\n// Silence is golden."), true);
        }

        $closed = false;
        foreach (token_get_all($text) as $token) {
            $id    = is_array($token) ? $token[0] : null;
            $value = is_array($token) ? (string) $token[1] : (string) $token;
            if ($closed) {
                // After the closing tag only white space may follow (it is tokenized as inline HTML).
                if ($id === T_INLINE_HTML && trim($value) === '') {
                    continue;
                }
                return false;
            }
            if ($id === T_OPEN_TAG || $id === T_COMMENT || $id === T_DOC_COMMENT || $id === T_WHITESPACE) {
                continue;
            }
            if ($id === T_CLOSE_TAG) {
                $closed = true;
                continue;
            }
            return false; // Code, text outside the PHP tags, the short echo tag, or anything else.
        }
        return true;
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

        // "CREATE TABLE t (LIKE live)" copies the layout of another table.
        if (preg_match('/^CREATE TABLE `[^`]+`\s*\(\s*LIKE\b/i', $sql) === 1) {
            return false;
        }

        // Take out quoted strings and identifiers (comments and defaults may say "select"), then
        // look for the keywords.
        $plain = preg_replace(array('/\'(?>[^\'\\\\]++|\\\\.|\'\')*+\'/s', '/`[^`]*+`/'), '', $sql);
        if (!is_string($plain)) {
            return false;
        }
        if (preg_match('/\bSELECT\b/i', $plain) === 1) {
            return false;
        }
        // Table options that reach outside the table: a MERGE table over other tables, a federated or
        // connected remote table, a data folder, an engine that is not a normal storage engine.
        return preg_match('/\b(?:UNION|CONNECTION|DATA\s+DIRECTORY|INDEX\s+DIRECTORY)\b|\bENGINE\s*=\s*(?:MRG_MYISAM|MERGE|FEDERATED|FEDERATEDX|CONNECT|SPIDER|SEQUENCE|BLACKHOLE)\b/i', $plain) !== 1;
    }
}
