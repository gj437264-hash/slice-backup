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
        // PASSWORD, no GLOBAL, no user variables. Only character sets in which a quote or a
        // backslash is never part of another character, so the checks below read text as the
        // server does.
        if (preg_match('/^SET\s/i', $sql) === 1) {
            return preg_match(
                '/^SET\s+(?:NAMES\s+(?:utf8mb4|utf8mb3|utf8|latin1)(?:\s+COLLATE\s+[a-z0-9_]+)?|(?:FOREIGN_KEY_CHECKS|UNIQUE_CHECKS)\s*=\s*[01]|SQL_MODE\s*=\s*\'(?:NO_AUTO_VALUE_ON_ZERO)?\'|time_zone\s*=\s*\'[-+0-9:]+\')\s*;\s*$/i',
                $sql
            ) === 1;
        }

        // One table, nothing after it: a comma-separated list would drop more than one.
        if (preg_match('/^DROP TABLE IF EXISTS `([^`]+)`\s*;\s*$/', $sql, $m) === 1) {
            return self::staged($m[1], $stagePrefix);
        }

        if (strncmp($sql, 'CREATE TABLE `', 14) === 0) {
            return self::createIsSelfContained($sql, $stagePrefix);
        }
        if (strncmp($sql, 'INSERT INTO `', 13) === 0) {
            return self::isDataInsert($sql, $stagePrefix);
        }
        if (strncmp($sql, 'UPDATE `', 8) === 0) {
            return self::isDataUpdate($sql, $stagePrefix);
        }

        return false;
    }

    /*
     * INSERT and UPDATE are read from start to end against the exact shapes the dumper writes,
     * instead of being searched for forbidden words. Everything outside quoted text must be a
     * part of that shape, so there is no place for a sub-query, a function, a comment or a
     * double-quoted string. The readers below walk the statement once and copy none of its values,
     * so a multi-megabyte row costs no more than its length.
     */

    /**
     * INSERT INTO `t` [(`c`, ...)] VALUES (data, ...)[, (data, ...)];
     */
    private static function isDataInsert(string $sql, string $stagePrefix): bool {
        $p     = 11; // Length of "INSERT INTO".
        $table = self::readName($sql, $p);
        if ($table === null || !self::staged($table, $stagePrefix)) {
            return false;
        }
        if (self::eat($sql, $p, '(')) {
            do {
                if (self::readName($sql, $p) === null) {
                    return false;
                }
            } while (self::eat($sql, $p, ','));
            if (!self::eat($sql, $p, ')')) {
                return false;
            }
        }
        if (!self::eat($sql, $p, 'VALUES')) {
            return false;
        }
        do {
            if (!self::eat($sql, $p, '(')) {
                return false;
            }
            do {
                if (!self::readData($sql, $p)) {
                    return false;
                }
            } while (self::eat($sql, $p, ','));
            if (!self::eat($sql, $p, ')')) {
                return false;
            }
        } while (self::eat($sql, $p, ','));
        return self::atEnd($sql, $p);
    }

    /**
     * UPDATE `t` SET `c` = CONCAT(`c`, 'text') [WHERE `k` = data [AND CHAR_LENGTH(`c`) = data]];
     * The only UPDATE the dumper writes: it appends the next piece of a very large value.
     */
    private static function isDataUpdate(string $sql, string $stagePrefix): bool {
        $p     = 6; // Length of "UPDATE".
        $table = self::readName($sql, $p);
        if ($table === null || !self::staged($table, $stagePrefix) || !self::eat($sql, $p, 'SET')) {
            return false;
        }
        $column = self::readName($sql, $p);
        if ($column === null || !self::eat($sql, $p, '=') || !self::eat($sql, $p, 'CONCAT') || !self::eat($sql, $p, '(')
            || self::readName($sql, $p) !== $column || !self::eat($sql, $p, ',') || !self::readText($sql, $p) || !self::eat($sql, $p, ')')) {
            return false;
        }
        if (self::eat($sql, $p, 'WHERE')) {
            if (self::readName($sql, $p) === null || !self::eat($sql, $p, '=') || !self::readData($sql, $p)) {
                return false;
            }
            if (self::eat($sql, $p, 'AND')
                && (!self::eat($sql, $p, 'CHAR_LENGTH') || !self::eat($sql, $p, '(') || self::readName($sql, $p) === null
                    || !self::eat($sql, $p, ')') || !self::eat($sql, $p, '=') || !self::readData($sql, $p))) {
                return false;
            }
        }
        return self::atEnd($sql, $p);
    }

    /** Skips white space, then consumes $expected if it comes next. */
    private static function eat(string $sql, int &$p, string $expected): bool {
        $p += strspn($sql, " \t\r\n", $p);
        if (substr($sql, $p, strlen($expected)) !== $expected) {
            return false;
        }
        $p += strlen($expected);
        return true;
    }

    /** Only a closing semicolon and white space are left. */
    private static function atEnd(string $sql, int $p): bool {
        if (!self::eat($sql, $p, ';')) {
            return false;
        }
        $p += strspn($sql, " \t\r\n", $p);
        return $p === strlen($sql);
    }

    /** A backticked name (a doubled backtick is a backtick), or null. */
    private static function readName(string $sql, int &$p): ?string {
        if (!self::eat($sql, $p, '`')) {
            return null;
        }
        $name = '';
        while (true) {
            $end = strpos($sql, '`', $p);
            if ($end === false) {
                return null;
            }
            $name .= substr($sql, $p, $end - $p);
            $p     = $end + 1;
            if (($sql[$p] ?? '') !== '`') {
                return $name;
            }
            $name .= '`';
            $p++;
        }
    }

    /**
     * Passes over one single-quoted text (a backslash escapes the next character, a doubled
     * quote is a quote) without copying it. False when there is none or it is not closed.
     */
    private static function readText(string $sql, int &$p): bool {
        if (!self::eat($sql, $p, "'")) {
            return false;
        }
        $len = strlen($sql);
        while (true) {
            $p += strcspn($sql, "\\'", $p);
            if ($p >= $len) {
                return false;
            }
            if ($sql[$p] === '\\') {
                $p += 2;
                if ($p > $len) {
                    return false;
                }
                continue;
            }
            if (($sql[$p + 1] ?? '') === "'") {
                $p += 2; // A doubled quote inside the text.
                continue;
            }
            $p++;
            return true;
        }
    }

    /** One plain value: quoted text, NULL or a number. */
    private static function readData(string $sql, int &$p): bool {
        $p += strspn($sql, " \t\r\n", $p);
        if (($sql[$p] ?? '') === "'") {
            return self::readText($sql, $p);
        }
        if (self::eat($sql, $p, 'NULL')) {
            return true;
        }
        if (preg_match('/\G-?(?:0x[0-9A-Fa-f]+|[0-9]+(?:\.[0-9]+)?(?:[eE][-+]?[0-9]+)?)/', $sql, $m, 0, $p) !== 1) {
            return false;
        }
        $p += strlen($m[0]);
        return true;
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
            // The server joins a line that ends in a backslash with the next one before it reads it.
            $text = (string) preg_replace('/\\\\\r?\n/', '', $text);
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
     * Whether a PHP file is only data: "<?php return VALUE;" and nothing else, as WordPress writes
     * its translation files. Parsed with the tokenizer against that grammar, not checked token by
     * token: a text or an array followed by "(" would be a function call. Without the tokenizer,
     * nothing is accepted.
     */
    private static function isDataOnlyPhp(string $path): bool {
        $text = self::smallText($path, 8388608);
        // No raw NUL byte: with zend.multibyte on, PHP would read such a file as UTF-16 or UTF-32
        // and run something other than what is checked here. A written file has "\0" spelled out.
        if ($text === null || strpos($text, "\0") !== false || !function_exists('token_get_all')) {
            return false;
        }
        $tokens = array();
        foreach (token_get_all($text) as $token) {
            if (is_array($token) && ($token[0] === T_WHITESPACE || $token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)) {
                continue;
            }
            $tokens[] = is_array($token) ? $token[0] : $token;
            if (is_array($token) && $token[0] === T_STRING) {
                // Only the three constants are data; any other bare name is not.
                if (!in_array(strtolower($token[1]), array('true', 'false', 'null'), true)) {
                    return false;
                }
            }
        }
        if (($tokens[0] ?? null) !== T_OPEN_TAG || ($tokens[1] ?? null) !== T_RETURN) {
            return false;
        }
        $i = 2;
        return self::dataValue($tokens, $i, 0) && ($tokens[$i] ?? null) === ';' && count($tokens) === $i + 1;
    }

    /**
     * Passes over one constant value: a text (also texts joined with ".", which is how a plural
     * form's "\0" separator is written), a number, true, false, null, or an array of values.
     *
     * @param array<int, int|string> $tokens
     */
    private static function dataValue(array $tokens, int &$i, int $depth): bool {
        $token = $tokens[$i++] ?? null;
        if ($token === T_CONSTANT_ENCAPSED_STRING) {
            while (($tokens[$i] ?? null) === '.') {
                if (($tokens[$i + 1] ?? null) !== T_CONSTANT_ENCAPSED_STRING) {
                    return false;
                }
                $i += 2;
            }
            return true;
        }
        if ($token === '-') {
            $token = $tokens[$i++] ?? null;
            return $token === T_LNUMBER || $token === T_DNUMBER;
        }
        if ($token === T_LNUMBER || $token === T_DNUMBER || $token === T_STRING) {
            return true;
        }
        if ($token === T_ARRAY && ($tokens[$i] ?? null) === '(') {
            $i++;
            $close = ')';
        } elseif ($token === '[') {
            $close = ']';
        } else {
            return false;
        }
        if ($depth >= 32) {
            return false;
        }
        while (($tokens[$i] ?? null) !== $close) {
            if (!self::dataValue($tokens, $i, $depth + 1)) {
                return false;
            }
            if (($tokens[$i] ?? null) === T_DOUBLE_ARROW) {
                $i++;
                if (!self::dataValue($tokens, $i, $depth + 1)) {
                    return false;
                }
            }
            if (($tokens[$i] ?? null) === ',') {
                $i++;
            } elseif (($tokens[$i] ?? null) !== $close) {
                return false;
            }
        }
        $i++;
        return true;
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
        if (strpos($text, "\0") !== false) {
            return false; // PHP could read it as UTF-16 or UTF-32 and run what a comment seems to hold.
        }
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

    /** Functions with an effect outside the table; no table definition needs them. */
    private const BLOCKED_FUNCTIONS = array('LOAD_FILE', 'SLEEP', 'BENCHMARK', 'GET_LOCK', 'RELEASE_LOCK', 'RELEASE_ALL_LOCKS', 'IS_FREE_LOCK', 'IS_USED_LOCK', 'MASTER_POS_WAIT', 'SOURCE_POS_WAIT', 'MASTER_GTID_WAIT', 'WAIT_FOR_EXECUTED_GTID_SET');

    /** Storage engines a restored table may use: ones that keep their own data. */
    private const ENGINES = array('INNODB', 'MYISAM', 'ARIA', 'MEMORY', 'HEAP', 'ARCHIVE', 'CSV', 'ROCKSDB', 'TOKUDB', 'NDB', 'NDBCLUSTER', 'MROONGA', 'COLUMNSTORE');

    /**
     * A CREATE TABLE that only defines a table: nothing that reads another table ("SELECT",
     * "TABLE", "LIKE"), no foreign key outside the staging set, no engine or option that reaches
     * outside the table.
     *
     * The statement is split into words, names, texts and punctuation first, so a quote inside a
     * comment or a name cannot hide a part of it. Each token carries the number of the stretch it
     * is in: a server skips a "version comment" that is newer than itself, so a rule that reads
     * several tokens together requires them to be in the same stretch.
     */
    private static function createIsSelfContained(string $sql, string $stagePrefix): bool {
        $tokens = self::tokens($sql);
        if ($tokens === null || count($tokens) < 6) {
            return false;
        }

        // CREATE TABLE `name` ( `first_column` ...  as SHOW CREATE TABLE writes it.
        if ($tokens[2][0] !== 'i' || !self::staged($tokens[2][1], $stagePrefix) || $tokens[3][1] !== '(' || $tokens[4][0] !== 'i' || $tokens[4][2] !== 0) {
            return false;
        }

        $last  = count($tokens) - 1;
        $depth = 0;
        $index = false; // Inside the definition of a key: only there can a quoted name be followed by "(10)", a prefix length.
        foreach ($tokens as $n => list($type, $value, $stretch)) {
            if ($type === 'p' && ($value === '(' || $value === ')')) {
                $depth += $value === '(' ? 1 : -1;
            }
            if ($depth === 1 && $type === 'p' && ($value === '(' || $value === ',')) {
                $index = in_array($tokens[$n + 1][1] ?? '', array('PRIMARY', 'UNIQUE', 'KEY', 'INDEX', 'FULLTEXT', 'SPATIAL'), true) && ($tokens[$n + 1][0] ?? '') === 'w';
            }
            // A quoted name works as a function name too: `sleep`(5) runs like SLEEP(5) on some servers.
            if ($type === 'i' && ($tokens[$n + 1][1] ?? '') === '(' && !$index && in_array(strtoupper(trim($value)), self::BLOCKED_FUNCTIONS, true)) {
                return false;
            }
            if ($type === 'p') {
                if (($value === ';') !== ($n === $last)) {
                    return false; // One statement, ending where it should.
                }
                continue;
            }
            if ($type !== 'w') {
                continue;
            }
            if (in_array($value, array('SELECT', 'UNION', 'CONNECTION', 'DIRECTORY', 'OUTFILE', 'DUMPFILE'), true)
                || in_array($value, self::BLOCKED_FUNCTIONS, true)
                || ($value === 'TABLE' && $n !== 1)) {
                return false;
            }
            // "VALUES ROW(...)" is a query that can call functions; a partition says LESS THAN or IN.
            if ($value === 'VALUES') {
                $next = $tokens[$n + 1] ?? null;
                if ($next === null || ($next[1] !== 'LESS' && $next[1] !== 'IN') || $next[2] !== $stretch) {
                    return false;
                }
            }
            if ($value === 'REFERENCES') {
                $name = $tokens[$n + 1] ?? null;
                $open = $tokens[$n + 2] ?? null;
                if ($name === null || $open === null || $name[0] !== 'i' || !self::staged($name[1], $stagePrefix) || $open[1] !== '(' || $name[2] !== $stretch || $open[2] !== $stretch) {
                    return false;
                }
            }
            if ($value === 'ENGINE') {
                $at     = ($tokens[$n + 1][1] ?? '') === '=' ? $n + 2 : $n + 1;
                $engine = $tokens[$at] ?? null;
                if ($engine === null || !in_array(strtoupper($engine[1]), self::ENGINES, true) || $engine[2] !== $stretch) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Splits a CREATE TABLE statement. Null for anything SHOW CREATE TABLE does not write: a
     * plain, "--" or "#" comment, a double quote, an unclosed quote or comment, or a version
     * comment that contains comment marks inside quoted text.
     *
     * @return array<int, array{0: string, 1: string, 2: int}>|null Type (w word, i name, s text,
     *                                                              p punctuation), value, stretch.
     */
    private static function tokens(string $sql): ?array {
        $tokens    = array();
        $len       = strlen($sql);
        $p         = 0;
        $stretch   = 0;
        $inComment = false;
        while (true) {
            $p += strspn($sql, " \t\r\n", $p);
            if ($p >= $len) {
                return $inComment ? null : $tokens;
            }
            $c     = $sql[$p];
            $start = $p;
            if ($c === "'" || $c === '`') {
                if ($c === "'") {
                    if (!self::readText($sql, $p)) {
                        return null;
                    }
                    $token = array('s', substr($sql, $start + 1, $p - $start - 2), $stretch);
                } else {
                    $name = self::readName($sql, $p);
                    if ($name === null) {
                        return null;
                    }
                    $token = array('i', $name, $stretch);
                }
                // A server that skips the comment looks for its end without reading quotes.
                if ($inComment && (strpos($token[1], '*/') !== false || strpos($token[1], '/*') !== false)) {
                    return null;
                }
                $tokens[] = $token;
                continue;
            }
            // A server takes 5 or 6 digits after "!" as the version number; other digits are SQL
            // ("/*!1e0SELECT" runs a SELECT). Only the form SHOW CREATE TABLE writes is accepted.
            if (!$inComment && preg_match('~\G/\*M?!(?:[0-9]{5,6}(?=[ \t\r\n])|(?![0-9]))~', $sql, $m, 0, $p) === 1) {
                $inComment = true;
                $stretch++;
                $p += strlen($m[0]);
                continue;
            }
            if ($inComment && substr($sql, $p, 2) === '*/') {
                $inComment = false;
                $stretch++;
                $p += 2;
                continue;
            }
            if ($c === '#' || substr($sql, $p, 2) === '--' || substr($sql, $p, 2) === '/*') {
                return null;
            }
            // A number ends without a space after it: the server reads "1e0SELECT" as 1e0, SELECT.
            // Letters glued to such a number are refused. Plain digits followed by letters are one
            // word to the server too: a name such as 1col, which partition clauses do not quote.
            if (preg_match('/\G[0-9]+[A-Za-z_$][A-Za-z0-9_$]*/', $sql, $m, 0, $p) === 1
                && preg_match('/^(?:[0-9]+[eE][0-9]|0x[0-9A-Fa-f]|0b[01])/', $m[0]) !== 1) {
                $tokens[] = array('w', strtoupper($m[0]), $stretch);
                $p       += strlen($m[0]);
                continue;
            }
            if (preg_match('/\G(?:0x[0-9A-Fa-f]+|0b[01]+|(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][-+]?[0-9]+)?)/', $sql, $m, 0, $p) === 1) {
                $p += strlen($m[0]);
                if (preg_match('/\G[A-Za-z0-9_$\x80-\xff]/', $sql, $unused, 0, $p) === 1) {
                    return null;
                }
                $tokens[] = array('w', strtoupper($m[0]), $stretch);
                continue;
            }
            // Unquoted words are ASCII keywords; names are backticked. Other bytes are refused
            // (in latin1 some of them are white space to the server).
            if (preg_match('/\G[A-Za-z_][A-Za-z0-9_$]*/', $sql, $m, 0, $p) === 1) {
                $tokens[] = array('w', strtoupper($m[0]), $stretch);
                $p       += strlen($m[0]);
                continue;
            }
            if (strpos('(),.=+-*/<>!|&^~%;', $c) === false) {
                return null;
            }
            $tokens[] = array('p', $c, $stretch);
            $p++;
        }
    }
}
