<?php
/**
 * Foreign keys and CHECK constraints while a restore swaps database tables.
 *
 * Constraint names belong to the whole database, not to a table, so a table that is built next
 * to the live one cannot use the same names. And a foreign key follows the table it points at
 * when that table is renamed: a live table the backup does not hold would end up pointing at the
 * safety copy. This class gives the staged tables free names, and after the swap (and after an
 * undo) puts the original names and the original targets back.
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

// Changing constraints of the tables a restore swaps is the purpose of this class.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

/**
 * Constraint names and foreign key targets.
 */
final class TableConstraints {
    /** Start of the names given to foreign keys that cannot have their own name yet. */
    private const TEMP_NAME = 'slbkc_';

    /** What a foreign key may do; anything else is not written into a statement. */
    private const RULES = array('RESTRICT', 'CASCADE', 'SET NULL', 'NO ACTION', 'SET DEFAULT');

    /**
     * Gives the constraints of a staged table names that are free in this database.
     *
     * @param string $sql         CREATE TABLE statement as SHOW CREATE TABLE writes it, already on the staging prefix.
     * @param string $sourceTable The table's name in the backup.
     * @param string $stageTable  The table's staging name.
     * @return array{0: string, 1: array<int, array{temp: string, name: string}>} The statement, and the foreign
     *                                                                            keys to give their own name back later.
     */
    public static function stageNames(string $sql, string $sourceTable, string $stageTable): array {
        $rename = array();
        // One constraint per line; a line break inside a quoted text is written as "\n", so a line never starts in one.
        $result = preg_replace_callback(
            '/^(\s+CONSTRAINT )`((?:[^`]|``)+)`(?= (FOREIGN KEY|CHECK)\b)/m',
            static function (array $m) use ($sourceTable, $stageTable, &$rename): string {
                $name = str_replace('``', '`', $m[2]);
                $kind = $m[3];
                $auto = $kind === 'CHECK' ? '_chk_' : '_ibfk_';

                // Names the server made from the table's name: it changes them itself when the table is renamed.
                if (strpos($name, $sourceTable . $auto) === 0) {
                    $free = $stageTable . substr($name, strlen($sourceTable));
                    if (strlen($free) <= 64) {
                        return $m[1] . DbUtil::ident($free);
                    }
                }
                if ($kind === 'CHECK') {
                    // Giving a CHECK its name back would copy the whole table, and nothing refers to it by name.
                    return $m[1] . DbUtil::ident(self::isTaken($name) ? self::freeCheckName($name) : $name);
                }
                if (!self::isTaken($name)) {
                    return $m[1] . DbUtil::ident($name);
                }
                $temp     = self::tempName($stageTable, $name);
                $rename[] = array('temp' => $temp, 'name' => $name);
                return $m[1] . DbUtil::ident($temp);
            },
            $sql
        );
        return is_string($result) ? array($result, $rename) : array($sql, array());
    }

    private static function tempName(string $table, string $name): string {
        return self::TEMP_NAME . substr(hash('sha256', $table . '|' . $name), 0, 32);
    }

    /**
     * The name with a short random ending in place of an earlier one, so it does not grow with every restore.
     */
    private static function freeCheckName(string $name): string {
        $base = substr((string) preg_replace('/_slbk[0-9a-f]{6}$/', '', $name), 0, 40);
        $base = (string) preg_replace('/[\x80-\xff]+$/', '', $base); // Never half of a multibyte character.
        return $base . '_slbk' . bin2hex(random_bytes(3));
    }

    /**
     * Whether a constraint of this name exists in the database.
     */
    private static function isTaken(string $name): bool {
        global $wpdb;

        $count = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = %s', $name));
        DbUtil::releaseMemory();
        return (int) $count > 0;
    }

    /**
     * Every foreign key of this database.
     *
     * @return array<int, array{name: string, table: string, columns: string[], refTable: string, refColumns: string[], onDelete: string, onUpdate: string}>
     */
    private static function foreignKeys(): array {
        global $wpdb;

        $rows = $wpdb->get_results(
            'SELECT k.CONSTRAINT_NAME AS fk_name, k.TABLE_NAME AS fk_table, k.COLUMN_NAME AS fk_column,
                k.REFERENCED_TABLE_NAME AS ref_table, k.REFERENCED_COLUMN_NAME AS ref_column,
                r.DELETE_RULE AS on_delete, r.UPDATE_RULE AS on_update
            FROM information_schema.KEY_COLUMN_USAGE k
            JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME
            WHERE k.CONSTRAINT_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME IS NOT NULL
            ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION',
            ARRAY_A
        );
        DbUtil::releaseMemory();

        $keys = array();
        foreach ((array) $rows as $row) {
            $id = $row['fk_table'] . '|' . $row['fk_name'];
            if (!isset($keys[$id])) {
                $keys[$id] = array(
                    'name'       => (string) $row['fk_name'],
                    'table'      => (string) $row['fk_table'],
                    'columns'    => array(),
                    'refTable'   => (string) $row['ref_table'],
                    'refColumns' => array(),
                    'onDelete'   => (string) $row['on_delete'],
                    'onUpdate'   => (string) $row['on_update'],
                );
            }
            $keys[$id]['columns'][]    = (string) $row['fk_column'];
            $keys[$id]['refColumns'][] = (string) $row['ref_column'];
        }
        return array_values($keys);
    }

    /**
     * Replaces a foreign key by the same one under another name or with another target. Existing rows
     * are not checked (as with any restore), so this does not depend on the size of the table.
     *
     * @param array{name: string, table: string, columns: string[], refTable: string, refColumns: string[], onDelete: string, onUpdate: string} $key
     */
    private static function rebuild(array $key, string $name, string $refTable): bool {
        global $wpdb;

        if (!in_array($key['onDelete'], self::RULES, true) || !in_array($key['onUpdate'], self::RULES, true)) {
            return false;
        }
        $list = static function (array $columns): string {
            return implode(', ', array_map(array(DbUtil::class, 'ident'), $columns));
        };
        $table = 'ALTER TABLE ' . DbUtil::ident($key['table']);
        $drop  = ' DROP FOREIGN KEY ' . DbUtil::ident($key['name']);
        $add   = static function (string $target) use ($key, $name, $list): string {
            return ' ADD CONSTRAINT ' . DbUtil::ident($name) . ' FOREIGN KEY (' . $list($key['columns']) . ') REFERENCES '
                . DbUtil::ident($target) . ' (' . $list($key['refColumns']) . ')'
                . ($key['onDelete'] !== 'NO ACTION' ? ' ON DELETE ' . $key['onDelete'] : '') // The default, on every server.
                . ($key['onUpdate'] !== 'NO ACTION' ? ' ON UPDATE ' . $key['onUpdate'] : '');
        };

        if ($name !== $key['name']) {
            // One statement: the key is never missing in between.
            return $wpdb->query($table . $drop . ',' . $add($refTable)) !== false; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Identifiers quoted by DbUtil::ident(), rules from a fixed list.
        }
        // The same name cannot be dropped and added in one statement on every server.
        if ($wpdb->query($table . $drop) === false) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- As above.
            return false;
        }
        if ($wpdb->query($table . $add($refTable)) !== false) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- As above.
            return true;
        }
        $wpdb->query($table . $add($key['refTable'])); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- As above: back to what it was.
        return false;
    }

    /**
     * Gives foreign keys of live tables their own names back after a swap. A table of the safety
     * copy that still has the name gets another one, which is returned so an undo can reverse it.
     *
     * @param array<int, array{table: string, temp: string, name: string}> $names Live table, name it has now, name it should have.
     * @return array{changed: array<int, array{table: string, temp: string, name: string}>, failed: string[]}
     *               changed: what to do after an undo, with the live name of the table.
     */
    public static function restoreNames(array $names, string $livePrefix, string $oldPrefix): array {
        $changed = array();
        $failed  = array();
        if ($names === array()) {
            return array('changed' => $changed, 'failed' => $failed);
        }
        self::withoutChecks(static function () use ($names, $livePrefix, $oldPrefix, &$changed, &$failed): void {
            foreach ($names as $item) {
                $keys   = self::foreignKeys();
                $holder = null;
                $own    = null;
                foreach ($keys as $key) {
                    if (strcasecmp($key['name'], $item['name']) === 0) {
                        $holder = $key;
                    }
                    if ($key['name'] === $item['temp'] && strcasecmp($key['table'], $item['table']) === 0) {
                        $own = $key;
                    }
                }
                // Already renamed before the server stopped: still needed for an undo.
                foreach ($oldPrefix !== '' ? $keys : array() as $key) {
                    if (strpos($key['table'], $oldPrefix) === 0 && $key['name'] === self::tempName($key['table'], $item['name'])) {
                        $changed[] = array('table' => $livePrefix . substr($key['table'], strlen($oldPrefix)), 'temp' => $key['name'], 'name' => $item['name']);
                    }
                }
                if ($own === null) {
                    continue; // The table could not be restored, or this was already done.
                }
                if ($holder !== null) {
                    if ($oldPrefix === '' || strpos($holder['table'], $oldPrefix) !== 0) {
                        $failed[] = $item['name']; // Another live table uses this name.
                        continue;
                    }
                    $temp = self::tempName($holder['table'], $holder['name']);
                    if (!self::rebuild($holder, $temp, $holder['refTable'])) {
                        $failed[] = $item['name'];
                        continue;
                    }
                    $changed[] = array('table' => $livePrefix . substr($holder['table'], strlen($oldPrefix)), 'temp' => $temp, 'name' => $holder['name']);
                }
                if (!self::rebuild($own, $item['name'], $own['refTable'])) {
                    $failed[] = $item['name'];
                }
            }
        });
        return array('changed' => $changed, 'failed' => $failed);
    }

    /**
     * Points foreign keys of live tables at the live table again. A key followed its target when
     * that was renamed out of the way; the table it belongs to stayed where it is.
     *
     * @param string $fromPrefix Prefix the targets were renamed to (safety copy, or the tables an undo removes).
     * @return string[] Names of foreign keys that could not be changed.
     */
    public static function repoint(string $fromPrefix, string $livePrefix): array {
        $failed = array();
        if (!DbUtil::isInternalTable($fromPrefix . 'x')) {
            return $failed;
        }
        $todo = array();
        foreach (self::foreignKeys() as $key) {
            if (strpos($key['refTable'], $fromPrefix) === 0 && !DbUtil::isInternalTable($key['table'])) {
                $todo[] = $key;
            }
        }
        if ($todo === array()) {
            return $failed;
        }
        $live = DbUtil::tables($livePrefix);
        self::withoutChecks(static function () use ($todo, $live, $fromPrefix, $livePrefix, &$failed): void {
            foreach ($todo as $key) {
                $target = $livePrefix . substr($key['refTable'], strlen($fromPrefix));
                if (!in_array($target, $live, true) || !self::rebuild($key, $key['name'], $target)) {
                    $failed[] = $key['name'];
                }
            }
        });
        return $failed;
    }

    /**
     * Runs $work with foreign key checks off, then puts the setting back.
     *
     * @return mixed What $work returns.
     */
    public static function withoutChecks(callable $work) {
        global $wpdb;

        if (!($wpdb->dbh instanceof \mysqli)) {
            return $work();
        }
        $before = $wpdb->get_var('SELECT @@SESSION.foreign_key_checks');
        $wpdb->query('SET FOREIGN_KEY_CHECKS = 0');
        try {
            return $work();
        } finally {
            if ((string) $before !== '0') {
                $wpdb->query('SET FOREIGN_KEY_CHECKS = 1');
            }
        }
    }
}
