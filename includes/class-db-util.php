<?php
/**
 * Small database helpers shared by the dumper, importer and search-replace engine.
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

// A backup tool must read the site's tables directly and uncached; table and column
// names come from SHOW TABLES / SHOW COLUMNS and are passed through %i placeholders.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Database utility helpers.
 */
final class DbUtil {
    /** Every option this plugin keeps, on any version. A bundle's copy of them is never used. */
    public const OWN_OPTIONS = array(
        'slice_backup_settings',
        'slice_backup_last_report',
        'slice_backup_db_version',
        'slice_backup_lock',
        'slice_backup_schedule_last',
        'slice_backup_retention_error',
        'slice_backup_rollback',
        'slice_backup_runs',
        'slice_backup_preupdate_last',
        'slice_backup_urlcheck',
        'slice_backup_redirects',
        'slice_backup_redirect_paths',
        'slice_backup_encrypted_names',
    );

    /** @var array<string, array<int, array{name: string, type: string, generated: bool}>> Column lists read during this request. */
    private static $columnCache = array();

    /**
     * Whether a table exists and actually holds data the normal way (a real table, not
     * just a name SHOW TABLES happens to list). Used to confirm a RENAME TABLE really
     * took effect, since some non-MySQL compatibility layers accept the statement
     * without error and silently do nothing.
     */
    public static function tableExists(string $table): bool {
        global $wpdb;
        $wpdb->get_var($wpdb->prepare('SELECT 1 FROM %i LIMIT 1', $table));
        if ($wpdb->last_error === '') {
            return true;
        }
        // A read that fails (a time limit on the host, say) does not prove the table is missing.
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        return $found !== null || $wpdb->last_error !== '';
    }

    /**
     * Whether the last statement lost a value: a result larger than the server's max_allowed_packet
     * becomes NULL (or stays short) with only a warning.
     */
    public static function valueWasLost(): bool {
        global $wpdb;
        foreach ((array) $wpdb->get_results('SHOW WARNINGS', ARRAY_A) as $warning) {
            if (is_array($warning) && (int) ($warning['Code'] ?? 0) === 1301) {
                return true;
            }
        }
        return false;
    }

    /**
     * Lists base tables (not views) that start with the given prefix.
     *
     * @param string|null $prefix Table prefix. Defaults to $wpdb->base_prefix.
     * @return string[]
     */
    public static function tables(?string $prefix = null): array {
        global $wpdb;

        $prefix   = $prefix ?? (string) $wpdb->base_prefix;
        $internal = self::isInternalTable($prefix . 'x');
        $rows     = $wpdb->get_results('SHOW FULL TABLES', ARRAY_N);
        $tables   = array();

        foreach ((array) $rows as $row) {
            if (!is_array($row) || !isset($row[0], $row[1])) {
                continue;
            }
            if (strtoupper((string) $row[1]) !== 'BASE TABLE') {
                continue;
            }
            $name = (string) $row[0];
            // Restore staging tables and safety copies are never part of the site's own tables.
            if (!$internal && self::isInternalTable($name)) {
                continue;
            }
            if ($prefix === '' || strpos($name, $prefix) === 0) {
                $tables[] = $name;
            }
        }

        sort($tables);
        return $tables;
    }

    /**
     * Tables that start with this site's prefix but belong to another WordPress in the same database
     * (prefix "wp_shop_" next to "wp_"): a longer prefix that has its own options and posts tables.
     * A prefix with a number also needs its own users table, so network sites are not taken for one.
     *
     * @param string[] $tables Tables that start with $base.
     * @return string[]
     */
    public static function otherSitesTables(array $tables, string $base): array {
        $have     = array_flip($tables);
        $prefixes = array();
        foreach ($tables as $table) {
            if (preg_match('/^' . preg_quote($base, '/') . '(.+_)options$/sD', $table, $m) !== 1 || !isset($have[$base . $m[1] . 'posts'])) {
                continue;
            }
            if (preg_match('/^\d+_$/D', $m[1]) === 1 && !isset($have[$base . $m[1] . 'users'])) {
                continue;
            }
            $prefixes[] = $base . $m[1];
        }
        /** Filters the table prefixes of other sites, which are left out of backups and restores. */
        $prefixes = (array) apply_filters('slice_backup_other_site_prefixes', $prefixes, $base);

        return array_values(array_filter($tables, static function (string $table) use ($prefixes): bool {
            foreach ($prefixes as $prefix) {
                if (is_string($prefix) && $prefix !== '' && strpos($table, $prefix) === 0) {
                    return true;
                }
            }
            return false;
        }));
    }

    /**
     * Runs $work with the connection in UTC. TIMESTAMP values are shown and read in the session's
     * time zone, so a dump made in one zone and imported in another would shift them.
     *
     * @return mixed What $work returns.
     */
    public static function inUtc(callable $work) {
        global $wpdb;

        $before = (string) $wpdb->get_var('SELECT @@session.time_zone');
        $wpdb->query("SET time_zone = '+00:00'");
        try {
            return $work();
        } finally {
            if ($before !== '') {
                $wpdb->query($wpdb->prepare('SET time_zone = %s', $before));
            }
        }
    }

    /**
     * Columns the database sets to "now" by itself whenever their row changes.
     *
     * @return string[]
     */
    public static function selfUpdatingColumns(string $table): array {
        global $wpdb;

        $names = array();
        foreach ((array) $wpdb->get_results($wpdb->prepare('SHOW COLUMNS FROM %i', $table)) as $row) {
            if (isset($row->Field) && stripos((string) ($row->Extra ?? ''), 'on update') !== false) {
                $names[] = (string) $row->Field;
            }
        }
        return $names;
    }

    /**
     * Quotes an SQL identifier (table or column name).
     */
    public static function ident(string $name): string {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    /**
     * Returns the single-column primary key of a table, or null when keyset pagination
     * ("rows after this key") is unsafe: no primary key, a composite one, a generated one, or a
     * type that the database does not sort and compare the same way when the key is written back
     * into a query (ENUM and SET sort by number but compare as text, FLOAT is rounded, ...).
     * Reading such a table by key would silently skip rows.
     *
     * @return array{column: string, numeric: bool, type: string}|null
     */
    public static function primaryKey(string $table): ?array {
        global $wpdb;

        $keys = $wpdb->get_results($wpdb->prepare('SHOW KEYS FROM %i WHERE Key_name = %s', $table, 'PRIMARY'));
        if (!is_array($keys) || count($keys) !== 1 || !isset($keys[0]->Column_name)) {
            return null;
        }

        $column = (string) $keys[0]->Column_name;
        foreach (self::columns($table) as $col) {
            if ($col['name'] === $column) {
                $numeric = (bool) preg_match('/^(?:(?:tiny|small|medium|big)?int|integer|decimal|numeric)\b/i', $col['type']);
                $ordered = $numeric || preg_match('/^(?:(?:var)?char|(?:tiny|medium|long)?text|(?:var)?binary|(?:tiny|medium|long)?blob|date|datetime|timestamp|time|year)\b/i', $col['type']) === 1;
                if (!$ordered || $col['generated']) {
                    return null;
                }
                return array(
                    'column'  => $column,
                    'numeric' => $numeric,
                    'type'    => $col['type'],
                );
            }
        }

        return null;
    }

    /**
     * A prepared "key compared with a value" fragment for keyset pagination. A number is written
     * as the digits the database returned, never through a PHP integer: an unsigned BIGINT can be
     * larger than PHP_INT_MAX, and an exact DECIMAL would be rounded.
     *
     * @param array{column: string, numeric: bool} $pk
     * @param string                               $operator One of "=", ">" and "<=".
     * @param int|string                           $value
     */
    public static function keyCondition(array $pk, string $operator, $value): string {
        global $wpdb;

        if (!in_array($operator, array('=', '>', '<='), true)) {
            throw new \InvalidArgumentException('Invalid operator.');
        }
        return $pk['numeric']
            ? $wpdb->prepare('%i', $pk['column']) . ' ' . $operator . ' ' . self::numberLiteral($value)
            : $wpdb->prepare('%i', $pk['column']) . ' ' . $operator . ' ' . $wpdb->prepare('%s', (string) $value);
    }

    /**
     * A whole or decimal number exactly as the database returned it, for use in a statement.
     *
     * @param int|string $value
     * @throws \RuntimeException When it is not a plain number.
     */
    public static function numberLiteral($value): string {
        $text = (string) $value;
        if (preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D', $text) !== 1) {
            throw new \RuntimeException(esc_html__('The database returned an unexpected value for a number.', 'slice-backup'));
        }
        return $text;
    }

    /**
     * Makes wpdb send its next query as it is, without looking for text that does not fit the
     * table's character set. That check splits the whole statement with regular expressions, which
     * fail on a statement of a few megabytes: a row with a large binary value is then refused.
     * wpdb's own switch for it is protected, and setting it from outside is silently ignored.
     * Use it only when the text is known to be valid.
     */
    public static function skipTextCheck(): void {
        global $wpdb;

        if ($wpdb instanceof \wpdb) {
            \Closure::bind(
                function (): void {
                    $this->check_current_query = false;
                },
                $wpdb,
                \wpdb::class
            )();
        }
    }

    /**
     * Whether a statement of the dump holds only text the server will store unchanged: valid
     * UTF-8, or a statement for a table with binary columns (whose bytes are not text). Any other
     * statement is left to wpdb's own check, which refuses it instead of cutting the text off.
     */
    public static function isStorableText(string $sql, string $table): bool {
        if (preg_match('//u', $sql) === 1) {
            return true;
        }
        foreach (self::columns($table) as $column) {
            if (preg_match('/^(?:(?:var)?binary|(?:tiny|medium|long)?blob|geometry|geometrycollection|geomcollection|(?:multi)?(?:point|linestring|polygon))\b/', $column['type']) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * Runs $work with the database connection set to utf8mb4, then puts the site's own character
     * set back. The dump file is always utf8mb4: reading or writing it through a latin1 (or gbk ...)
     * connection would change or lose every character outside ASCII. wpdb's own setting is changed
     * too, so a connection that drops and is reopened meanwhile gets the same character set.
     *
     * @return mixed What $work returns.
     */
    public static function withUtf8mb4(callable $work) {
        global $wpdb;

        if (!($wpdb->dbh instanceof \mysqli) || !$wpdb->has_cap('utf8mb4') || $wpdb->dbh->character_set_name() === 'utf8mb4') {
            return $work();
        }
        $charset = $wpdb->charset;
        $collate = $wpdb->collate;
        $session = $wpdb->dbh->character_set_name();

        $wpdb->charset = 'utf8mb4';
        $wpdb->collate = '';
        $wpdb->set_charset($wpdb->dbh);
        try {
            return $work();
        } finally {
            $wpdb->charset = $charset;
            $wpdb->collate = $collate;
            // DB_CHARSET can be empty: the connection then goes back to what it was.
            $wpdb->set_charset($wpdb->dbh, (string) $charset !== '' ? $charset : $session, $collate);
        }
    }

    /**
     * The columns that give the rows of a table one fixed order: the primary key (also a
     * composite one), or, for a table without a primary key, every column. Used to page through
     * a table that keyset pagination cannot handle, so that no row is read twice or skipped
     * between two requests.
     *
     * @return string[]
     */
    public static function orderColumns(string $table): array {
        global $wpdb;

        $keys = $wpdb->get_results($wpdb->prepare('SHOW KEYS FROM %i WHERE Key_name = %s', $table, 'PRIMARY'));
        $cols = array();
        foreach ((array) $keys as $key) {
            if (isset($key->Column_name, $key->Seq_in_index)) {
                $cols[(int) $key->Seq_in_index] = (string) $key->Column_name;
            }
        }
        if ($cols !== array()) {
            ksort($cols);
            return array_values($cols);
        }
        return array_column(self::columns($table), 'name');
    }

    /**
     * Lists the columns of a table, also invisible ones ("SELECT *" leaves those out).
     *
     * @return array<int, array{name: string, type: string, generated: bool}> generated: computed by
     *                                                                        the database, never written.
     */
    public static function columns(string $table): array {
        global $wpdb;

        // A step asks for the same table twice (primary key, then column list): ask the server once.
        if (isset(self::$columnCache[$table])) {
            return self::$columnCache[$table];
        }

        $rows    = $wpdb->get_results($wpdb->prepare('SHOW COLUMNS FROM %i', $table));
        $columns = array();
        foreach ((array) $rows as $row) {
            if (isset($row->Field, $row->Type)) {
                $columns[] = array(
                    'name'      => (string) $row->Field,
                    'type'      => strtolower((string) $row->Type),
                    // "DEFAULT_GENERATED" (MySQL 8) is only a default written as an expression.
                    'generated' => preg_match('/\b(?:VIRTUAL|STORED|PERSISTENT)\b/i', (string) ($row->Extra ?? '')) === 1,
                );
            }
        }
        if ($columns !== array()) { // A failed read is not remembered.
            if (count(self::$columnCache) >= 20) {
                self::$columnCache = array();
            }
            self::$columnCache[$table] = $columns;
        }
        return $columns;
    }

    /**
     * Forgets the column lists kept for this request. Call it after a table is created,
     * altered, dropped or renamed within the same request.
     */
    public static function flushSchemaCache(): void {
        self::$columnCache = array();
    }

    /**
     * Whether a column type can hold text that may contain URLs.
     */
    public static function isTextType(string $type): bool {
        return (bool) preg_match('/^((var)?char|(tiny|medium|long)?text|json)\b/i', $type);
    }

    /**
     * Lists all options tables (the main one plus one per network site).
     *
     * @param string|null $base Table prefix (defaults to the site's; a restore passes its staging prefix).
     * @return string[]
     */
    public static function optionsTables(?string $base = null): array {
        global $wpdb;

        $base   = $base ?? (string) $wpdb->base_prefix;
        $result = array();
        foreach (self::tables($base) as $table) {
            $rest = substr($table, strlen($base));
            if ($rest === 'options' || preg_match('/^\d+_options$/', $rest)) {
                $result[] = $table;
            }
        }
        return $result;
    }

    /**
     * Makes the staged copy of the database carry this site's own Slice Backup options (its
     * settings with the cloud secrets, the transfer key, redirect rules and so on) instead of
     * whatever a bundle holds under those names. A bundle comes from another site, or from an
     * attacker: its copy of these options must never replace the live ones.
     *
     * A name can be written so that it does not start with "slice_backup_" but the database still
     * treats it as the same name (an invisible character in front, a letter with an accent). Such
     * rows are removed too, and the result is checked before anything goes live.
     *
     * @param string $stagePrefix Prefix of the staging tables.
     * @throws \RuntimeException When this site's own options could not be kept.
     */
    public static function carryOwnOptions(string $stagePrefix): void {
        global $wpdb;

        $base   = (string) $wpdb->base_prefix;
        $like   = $wpdb->esc_like('slice_backup_') . '%';
        $notNon = $wpdb->esc_like('slice_backup_peer_n_') . '%'; // Short-lived replay markers: not carried.

        // Live table, staged table, name column, columns copied. Fixed strings, never request data.
        $sets = array();
        foreach (self::optionsTables($base) as $live) {
            $sets[] = array($live, $stagePrefix . substr($live, strlen($base)), 'option_name', 'option_name, option_value, autoload', 'option_id');
        }
        if (is_multisite()) {
            $sets[] = array($base . 'sitemeta', $stagePrefix . 'sitemeta', 'meta_key', 'site_id, meta_key, meta_value', 'meta_id');
        }

        $staged = self::tables($stagePrefix);
        foreach ($sets as $set) {
            list($live, $stage, $name, $columns, $id) = $set;
            if (!in_array($stage, $staged, true)) {
                continue;
            }
            $ok  = $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE {$name} LIKE %s", $stage, $like)) !== false; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Column names are fixed strings above.
            $ok  = $ok && self::removeLookalikes($stage, $name, $id);
            $ok  = $ok && $wpdb->query($wpdb->prepare("INSERT INTO %i ({$columns}) SELECT {$columns} FROM %i WHERE {$name} LIKE %s AND {$name} NOT LIKE %s", $stage, $live, $like, $notNon)) !== false; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Column names are fixed strings above.
            // The staged table must now hold no other row the database takes for one of these names.
            if (!$ok || array_diff(self::ownNames($stage, $name), self::ownNames($live, $name, $like)) !== array()) {
                throw new \RuntimeException(esc_html__('This site\'s own Slice Backup settings could not be carried over to the restored database, so the restore was stopped. Nothing on the live site was changed.', 'slice-backup'));
            }
        }
    }

    /**
     * Removes rows from a staged options table whose name the database, or a reader, would take for one
     * of this plugin's options.
     */
    private static function removeLookalikes(string $table, string $name, string $id): bool {
        global $wpdb;

        $marks = implode(', ', array_fill(0, count(self::OWN_OPTIONS), '%s'));
        self::skipTextCheck();
        if ($wpdb->query($wpdb->prepare("DELETE FROM %i WHERE {$name} IN ({$marks})", array_merge(array($table), self::OWN_OPTIONS))) === false) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- A fixed column name, and one %s per option name.
            return false;
        }

        // Names with anything but printable ASCII in them (few, usually none).
        $rows = $wpdb->get_results($wpdb->prepare("SELECT {$id} AS id, {$name} AS name FROM %i WHERE HEX({$name}) NOT REGEXP %s", $table, '^([2-6][0-9A-F]|7[0-9A-E])*$'), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Column names are fixed strings.
        if (!is_array($rows) || $wpdb->last_error !== '') {
            return false;
        }
        foreach ($rows as $row) {
            $plain = strtolower((string) preg_replace('/[^\x21-\x7E]+/', '', (string) $row['name']));
            if (preg_match('/^(?:_(?:site_)?transient_(?:timeout_)?)?slice_backup_/', $plain) === 1
                && $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE {$id} = %s", $table, (string) $row['id'])) === false) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- A fixed column name.
                return false;
            }
        }
        return true;
    }

    /**
     * The names an options table holds that the database considers equal to this plugin's option names.
     *
     * @param string $like Only names that also match this pattern ('' = all).
     * @return string[]
     */
    private static function ownNames(string $table, string $name, string $like = ''): array {
        global $wpdb;

        $marks = implode(', ', array_fill(0, count(self::OWN_OPTIONS), '%s'));
        $sql   = $wpdb->prepare("SELECT {$name} FROM %i WHERE {$name} IN ({$marks})", array_merge(array($table), self::OWN_OPTIONS)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- A fixed column name, and one %s per option name.
        if ($like !== '') {
            $sql .= $wpdb->prepare(" AND {$name} LIKE %s", $like); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A fixed column name.
        }
        $names = array_map('strval', (array) $wpdb->get_col($sql)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared above.
        if ($wpdb->last_error !== '') {
            $names[] = $table; // Never equal to the other table's answer.
        }
        sort($names);
        return $names;
    }

    /**
     * Prefix for restore staging tables ("s") or the safety copy kept for undo ("o").
     */
    public static function internalPrefix(string $kind): string {
        do {
            $prefix = 'slbk' . ($kind === 'o' ? 'o' : 's') . strtolower(wp_generate_password(3, false)) . '_';
        } while (!empty(self::tables($prefix)));
        return $prefix;
    }

    /**
     * Whether a table belongs to a restore's staging area or safety copy.
     */
    public static function isInternalTable(string $name): bool {
        return (bool) preg_match('/^slbk[so][a-z0-9]{3}_/', $name);
    }

    /**
     * Frees wpdb result buffers so long loops keep a flat memory profile.
     */
    public static function releaseMemory(): void {
        global $wpdb;

        $wpdb->flush();
        if (defined('SAVEQUERIES') && SAVEQUERIES) {
            $wpdb->queries = array();
        }
    }

    /**
     * Whether the database server knows a collation.
     */
    public static function supportsCollation(string $collation): bool {
        global $wpdb;

        $found = $wpdb->get_var($wpdb->prepare('SHOW COLLATION LIKE %s', $collation));
        return is_string($found) && $found !== '';
    }

    /**
     * IDs of all sites in the network (empty on single site).
     *
     * @return int[]
     */
    public static function siteIds(): array {
        if (!is_multisite() || !function_exists('get_sites')) {
            return array();
        }
        return array_map('intval', (array) get_sites(array('fields' => 'ids', 'number' => 0)));
    }
}
