<?php

namespace Tests\Support;

use Config\Services;

/**
 * The Projection tab (B5) on the in-memory 'tests' database: ReorderFixture's tables (products, suppliers,
 * pdss_computation, stock orders, alerts, users) plus sales_transaction, sales_item and app_settings, and a clock
 * pinned with Time::setTestNow() (every test sets it).
 *
 * Use with DatabaseTestTrait, FeatureTestTrait and ReorderFixture.
 */
trait ProjectionFixture
{
    private string $projOriginalPrefix = '';

    private static array $projTables = ['sales_transaction', 'sales_item', 'app_settings'];

    protected function startProjectionFixture(string $now): void
    {
        \CodeIgniter\I18n\Time::setTestNow($now, 'Asia/Manila');
        // Trend Analysis runs raw SQL ("FROM sales_item") with no table prefix.
        $this->projOriginalPrefix = $this->db->DBPrefix;
        $this->db->setPrefix('');
        $this->setUpReorderFixture();
        Services::resetSingle('renderer');
        $this->db->connID->createFunction('YEAR', static fn ($d) => $d === null ? null : (int) substr((string) $d, 0, 4), 1);
        $this->db->connID->createFunction('MONTH', static fn ($d) => $d === null ? null : (int) substr((string) $d, 5, 2), 1);

        $forge = \Config\Database::forge();
        foreach (self::$projTables as $t) {
            $forge->dropTable($t, true);
        }
        $str  = ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true];
        $real = ['type' => 'REAL', 'default' => 0];
        $int  = ['type' => 'INTEGER', 'null' => true];
        $when = ['type' => 'DATETIME', 'null' => true];
        $make = static function (string $name, array $fields, string $key) use ($forge) {
            $forge->addField($fields);
            $forge->addKey($key, true);
            $forge->createTable($name);
        };
        $make('sales_transaction', ['sales_id' => ['type' => 'INTEGER', 'auto_increment' => true], 'receipt_no' => $str, 'or_number' => $str, 'user_id' => $int, 'sale_date' => $when, 'payment_method' => $str, 'cash_amount' => $real, 'gcash_amount' => $real, 'gcash_reference_no' => $str, 'subtotal' => $real, 'discount' => $real, 'total_amount' => $real] + SalesVoidColumns::FIELDS, 'sales_id');
        $make('sales_item', ['sales_item_id' => ['type' => 'INTEGER', 'auto_increment' => true], 'sales_id' => $int, 'item_id' => $str, 'quantity_sold' => $int, 'selling_price' => $real, 'unit_cost' => ['type' => 'REAL', 'null' => true], 'is_bulk' => ['type' => 'INTEGER', 'default' => 0]], 'sales_item_id');
        $make('app_settings', ['setting_key' => ['type' => 'VARCHAR', 'constraint' => 100], 'setting_value' => ['type' => 'TEXT', 'null' => true], 'updated_by' => $int, 'updated_at' => $when], 'setting_key');
    }

    protected function stopProjectionFixture(): void
    {
        $forge = \Config\Database::forge();
        foreach (self::$projTables as $t) {
            $forge->dropTable($t, true);
        }
        $this->tearDownReorderFixture();
        $this->db->setPrefix($this->projOriginalPrefix);
        \CodeIgniter\I18n\Time::setTestNow();
    }

    /** One sale of one line. Returns the sales_id. */
    protected function sell(string $when, string $item, int $qty, ?string $voidedAt = null): int
    {
        $this->db->table('sales_transaction')->insert(['receipt_no' => (string) random_int(1000, 99999999), 'user_id' => $this->staffId, 'sale_date' => $when, 'payment_method' => 'Cash', 'cash_amount' => 1, 'subtotal' => 1, 'total_amount' => 1, 'voided_at' => $voidedAt]);
        $id = (int) $this->db->insertID();
        $this->db->table('sales_item')->insert(['sales_id' => $id, 'item_id' => $item, 'quantity_sold' => $qty, 'selling_price' => 1]);

        return $id;
    }

    /** The two real-sales settings ('' / null = empty). */
    protected function realSales(?string $end, ?string $start = null): void
    {
        $this->db->table('app_settings')->where('setting_key', 'sales_history_end')->delete();
        $this->db->table('app_settings')->where('setting_key', 'real_use_start')->delete();
        $this->db->table('app_settings')->insertBatch([
            ['setting_key' => 'sales_history_end', 'setting_value' => $end],
            ['setting_key' => 'real_use_start', 'setting_value' => $start],
        ]);
    }

    /**
     * Whole years 2023-2025 (first sale Jan 1 2023, last Dec 31 2025). P-1 sells 10m, 20m, 30m in month m of those
     * years (average 20m), P-2 5 a month, P-3 (SUP-002) 7 a month.
     */
    protected function seedThreeYears(): void
    {
        foreach ([2023 => 10, 2024 => 20, 2025 => 30] as $y => $factor) {
            foreach (range(1, 12) as $m) {
                $day = $m === 1 && $y === 2023 ? '01' : '15';
                $this->sell(sprintf('%d-%02d-%s 10:00:00', $y, $m, $day), 'P-1', $factor * $m);
                $this->sell(sprintf('%d-%02d-%s 11:00:00', $y, $m, $day), 'P-2', 5);
                $this->sell(sprintf('%d-%02d-%s 12:00:00', $y, $m, $day), 'P-3', 7);
            }
        }
        $this->sell('2025-12-31 18:00:00', 'P-2', 0); // the last day: December 2025 is complete
    }

    protected function html(string $html): \DOMXPath
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);

        return new \DOMXPath($dom);
    }
}
