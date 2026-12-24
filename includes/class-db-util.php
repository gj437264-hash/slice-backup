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
    /** @var array<string, array<int, array{name: string, type: string}>> Column lists read during this request. */
    private static $columnCache = array();

    /**
     * Whether a table exists and actually holds data the normal way (a real table, not
     * just a name SHOW TABLES happens to list). Used to confirm a RENAME TABLE really
     * took effect, since some non-MySQL compatibility layers accept the statement
     * without error and silently do nothing.
     */
    public static function tableExists(string $table): bool {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table)) !== null && $wpdb->last_error === '';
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
     * Quotes an SQL identifier (table or column name).
     */
    public static function ident(string $name): string {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    /**
     * Returns the single-column primary key of a table, or null if the table has
     * no primary key or a composite one (keyset pagination is unsafe in that case).
     *
     * @return array{column: string, numeric: bool}|null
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
                return array(
                    'column'  => $column,
                    'numeric' => (bool) preg_match('/^(tiny|small|medium|big)?int\b/i', $col['type']),
                );
            }
        }

        return null;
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
     * Lists the columns of a table.
     *
     * @return array<int, array{name: string, type: string}>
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
                    'name' => (string) $row->Field,
                    'type' => strtolower((string) $row->Type),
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
     * @param string $stagePrefix Prefix of the staging tables.
     */
    public static function carryOwnOptions(string $stagePrefix): void {
        global $wpdb;

        $base   = (string) $wpdb->base_prefix;
        $like   = $wpdb->esc_like('slice_backup_') . '%';
        $notNon = $wpdb->esc_like('slice_backup_peer_n_') . '%'; // Short-lived replay markers: not carried.

        // Live table, staged table, name column, columns copied. Fixed strings, never request data.
        $sets = array();
        foreach (self::optionsTables($base) as $live) {
            $sets[] = array($live, $stagePrefix . substr($live, strlen($base)), 'option_name', 'option_name, option_value, autoload');
        }
        if (is_multisite()) {
            $sets[] = array($base . 'sitemeta', $stagePrefix . 'sitemeta', 'meta_key', 'site_id, meta_key, meta_value');
        }

        $staged = self::tables($stagePrefix);
        foreach ($sets as $set) {
            list($live, $stage, $name, $columns) = $set;
            if (!in_array($stage, $staged, true)) {
                continue;
            }
            $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE {$name} LIKE %s", $stage, $like)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Column names are fixed strings above.
            $wpdb->query($wpdb->prepare("INSERT INTO %i ({$columns}) SELECT {$columns} FROM %i WHERE {$name} LIKE %s AND {$name} NOT LIKE %s", $stage, $live, $like, $notNon)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Column names are fixed strings above.
        }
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
