<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * inventory_log.log_type gets STOCK_COUNT, added at the END of the list: the stock change written
 * when a stock count is approved (or the owner's own count is applied), one row per item with a
 * difference, note "Count #N · <reason>".
 *
 * Same checked method as AddVoidToSalesTransaction: the column's real value list is read first and
 * the migration refuses (changing nothing) unless it is exactly the six known values, so it never
 * overwrites a list it doesn't know. Adding a value at the end of an ENUM changes no stored row
 * (MySQL 8 / MariaDB 10.3+ do it in place), so the add-only triggers (UPDATE / DELETE) never fire.
 * up() and down() can both be run again safely. SQLite (the tests) has a plain text column: nothing
 * to do there.
 */
class AddStockCountToInventoryLogType extends Migration
{
    private const LOG_TYPES_BEFORE = ['MANUAL_ADJUSTMENT', 'RESTOCK', 'SALE', 'RETURN', 'DAMAGED_LOST', 'SALE_VOID'];
    private const LOG_TYPES_AFTER  = [...self::LOG_TYPES_BEFORE, 'STOCK_COUNT'];

    public function up()
    {
        if ($this->db->getPlatform() !== 'MySQLi') {
            return;
        }

        $values = $this->logTypeValues();
        if ($values === self::LOG_TYPES_AFTER) {
            return; // already done
        }
        if ($values !== self::LOG_TYPES_BEFORE) {
            throw new \RuntimeException('inventory_log.log_type is not the expected ENUM(' . implode(',', self::LOG_TYPES_BEFORE)
                . '); it is ENUM(' . implode(',', $values ?? []) . '). Nothing was changed.');
        }

        $this->db->query($this->logTypeSql(self::LOG_TYPES_AFTER));
        if ($this->logTypeValues() !== self::LOG_TYPES_AFTER) {
            throw new \RuntimeException('Adding STOCK_COUNT to inventory_log.log_type did not take effect.');
        }
    }

    public function down()
    {
        if ($this->db->getPlatform() !== 'MySQLi') {
            return;
        }

        // Refuse first: STOCK_COUNT rows cannot be removed (inventory_log is add-only).
        $values = $this->logTypeValues();
        if ($values !== null && in_array('STOCK_COUNT', $values, true)
            && $this->db->table('inventory_log')->where('log_type', 'STOCK_COUNT')->countAllResults() > 0) {
            throw new \RuntimeException('inventory_log has STOCK_COUNT entries (add-only); this migration cannot be rolled back. Nothing was changed.');
        }

        // Only when it is exactly the list up() made (changed by someone else: left alone).
        if ($values === self::LOG_TYPES_AFTER) {
            $this->db->query($this->logTypeSql(self::LOG_TYPES_BEFORE));
        }
    }

    /** The values of inventory_log.log_type as they are in the database right now, in order. */
    private function logTypeValues(): ?array
    {
        $row = $this->db->query(
            'SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$this->db->prefixTable('inventory_log'), 'log_type']
        )->getRowArray();

        return $row ? \App\Libraries\DuplicateSaleVoid::enumValues((string) $row['COLUMN_TYPE']) : null;
    }

    private function logTypeSql(array $values): string
    {
        $list = implode(',', array_map(static fn (string $v): string => "'" . $v . "'", $values));

        return 'ALTER TABLE ' . $this->db->escapeIdentifiers($this->db->prefixTable('inventory_log')) . " MODIFY `log_type` ENUM({$list}) NOT NULL";
    }
}
