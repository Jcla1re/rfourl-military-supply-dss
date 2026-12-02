<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;

/**
 * The Auditing tables (B3) and the triggers that keep them honest, in one place, for the
 * migrations, demo:reset and the dataset seed commands.
 *
 *  - cash_count:        saved counts are final (no UPDATE, no DELETE).
 *  - stock_count_line:  a submitted line's numbers are final (an UPDATE that changes them, or a
 *                       DELETE of a submitted line, is refused). Its reason can change only while
 *                       its count's status is exactly StockCount::REASONS ('Reasons needed'): frozen
 *                       once the count is sent, approved, applied or rejected (an audit record).
 *                       open_item_id stays writable. Draft lines can still be changed or removed.
 *
 * MySQL / MariaDB use SIGNAL, SQLite (the tests) RAISE(ABORT): the same rules on both, so the
 * tests prove what production does. Like inventory_log's triggers, these only stop row UPDATE /
 * DELETE: DROP TABLE (demo:reset) and dropping the triggers first (the seed commands) still work.
 */
final class AuditTables
{
    /** Children first. */
    public const TABLES = ['stock_count_line', 'stock_count', 'cash_count'];

    /** Trigger name => [table, event]. */
    public const TRIGGERS = [
        'stock_count_line_locked'    => ['stock_count_line', 'UPDATE'],
        'stock_count_line_no_delete' => ['stock_count_line', 'DELETE'],
        // A second BEFORE UPDATE trigger (MariaDB 10.2.3+ / MySQL 5.7.2+): added by the migration
        // FreezeStockCountReasons, whose down() drops only this one.
        'stock_count_line_reason_frozen' => ['stock_count_line', 'UPDATE'],
        'cash_count_no_update'       => ['cash_count', 'UPDATE'],
        'cash_count_no_delete'       => ['cash_count', 'DELETE'],
    ];

    /** The columns of a submitted stock_count_line that may never change. */
    private const LOCKED_LINE_COLUMNS = ['count_id', 'item_id', 'counted_qty', 'expected_qty', 'unit_cost', 'last_log_id', 'submitted'];

    private const MESSAGES = [
        'stock_count_line_locked'    => 'stock_count_line: a submitted count cannot be changed',
        'stock_count_line_no_delete' => 'stock_count_line: a submitted count cannot be deleted',
        'stock_count_line_reason_frozen' => 'stock_count_line: a reason can only change while the count needs reasons',
        'cash_count_no_update'       => 'cash_count is final: saved counts cannot be edited',
        'cash_count_no_delete'       => 'cash_count is final: saved counts cannot be deleted',
    ];

    /** (Re)creates the triggers of $table (or of every Auditing table that exists, when null). */
    public static function createTriggers(BaseConnection $db, ?string $table = null): void
    {
        foreach (self::TRIGGERS as $name => [$on, $event]) {
            if (($table !== null && $on !== $table) || ! $db->tableExists($on)) {
                continue;
            }
            $db->query('DROP TRIGGER IF EXISTS ' . self::name($db, $name));
            $db->query(self::sql($db, $name));
        }
    }

    public static function dropTriggers(BaseConnection $db): void
    {
        foreach (array_keys(self::TRIGGERS) as $name) {
            $db->query('DROP TRIGGER IF EXISTS ' . self::name($db, $name));
        }
    }

    /** Drops one trigger (FreezeStockCountReasons::down()). */
    public static function dropTrigger(BaseConnection $db, string $name): void
    {
        $db->query('DROP TRIGGER IF EXISTS ' . self::name($db, $name));
    }

    /** How many of the Auditing triggers are present (MySQL: information_schema; SQLite: sqlite_master). */
    public static function triggerCount(BaseConnection $db): int
    {
        $names = array_map(static fn (string $n): string => self::name($db, $n), array_keys(self::TRIGGERS));
        $in    = implode(',', array_fill(0, count($names), '?'));
        $sql   = $db->getPlatform() === 'MySQLi'
            ? "SELECT COUNT(*) AS c FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND trigger_name IN ({$in})"
            : "SELECT COUNT(*) AS c FROM sqlite_master WHERE type = 'trigger' AND name IN ({$in})";

        return (int) ($db->query($sql, $names)->getRow()->c ?? 0);
    }

    /**
     * demo:reset, before the snapshot is restored: drops the Auditing tables (their triggers go with
     * them). A snapshot that has them recreates them; an older one leaves them to the migrations.
     * Without this, rows from before the reset would survive it (the dump only replaces its own
     * tables) and could never be cleared (the triggers refuse DELETE).
     */
    public static function dropTables(BaseConnection $db): void
    {
        $forge = \Config\Database::forge($db);
        foreach (self::TABLES as $t) {
            $forge->dropTable($t, true);
        }
    }

    /**
     * The seed commands, inside their transaction and with the triggers dropped first (dropTriggers):
     * empties the Auditing tables, which point at the products and sales being replaced.
     *
     * @return array<string, int> rows deleted per table
     */
    public static function clear(BaseConnection $db): array
    {
        $done = [];
        foreach (self::TABLES as $t) {
            if ($db->tableExists($t)) {
                $db->query('DELETE FROM ' . $db->escapeIdentifiers($db->prefixTable($t)));
                $done[$t] = $db->affectedRows();
            }
        }

        return $done;
    }

    private static function name(BaseConnection $db, string $name): string
    {
        return $db->DBPrefix . $name;
    }

    private static function sql(BaseConnection $db, string $name): string
    {
        [$table, $event] = self::TRIGGERS[$name];
        $mysql = $db->getPlatform() === 'MySQLi';
        $on    = $db->escapeIdentifiers($db->prefixTable($table));
        $msg   = self::MESSAGES[$name];
        $head  = 'CREATE TRIGGER ' . self::name($db, $name) . " BEFORE {$event} ON {$on} FOR EACH ROW ";

        $when = null; // the condition, when the trigger is not unconditional
        if ($name === 'stock_count_line_locked') {
            $same = array_map(static fn (string $c): string => $mysql ? "NEW.{$c} <=> OLD.{$c}" : "NEW.{$c} IS OLD.{$c}", self::LOCKED_LINE_COLUMNS);
            $when = 'OLD.submitted = 1 AND NOT (' . implode(' AND ', $same) . ')';
        } elseif ($name === 'stock_count_line_no_delete') {
            $when = 'OLD.submitted = 1';
        } elseif ($name === 'stock_count_line_reason_frozen') {
            // The exact stored status (the constant the code writes), never the on-screen label.
            // COALESCE: a line whose count is missing is refused too.
            $same   = $mysql ? 'NEW.reason <=> OLD.reason' : 'NEW.reason IS OLD.reason';
            $counts = $db->escapeIdentifiers($db->prefixTable('stock_count'));
            $when   = "NOT ({$same}) AND COALESCE((SELECT sc.status FROM {$counts} sc WHERE sc.count_id = OLD.count_id), '') <> " . $db->escape(StockCount::REASONS);
        }

        if ($mysql) {
            $signal = "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$msg}'";

            return $head . ($when === null ? $signal : "BEGIN IF {$when} THEN {$signal}; END IF; END");
        }

        return $head . ($when === null ? '' : "WHEN {$when} ") . "BEGIN SELECT RAISE(ABORT, '{$msg}'); END";
    }
}
