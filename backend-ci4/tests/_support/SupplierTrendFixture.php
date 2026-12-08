<?php

namespace Tests\Support;

use CodeIgniter\I18n\Time;

/**
 * Trend Analysis > Suppliers (B4) tests: the Reorder fixture's tables (users, suppliers SUP-001 / SUP-002, products,
 * stock_order, so_item, ...) plus sales_transaction / sales_item / inventory_log / app_settings, on the in-memory
 * 'tests' database, with "today" frozen at 2026-12-02 10:00 (Time::setTestNow). Fixed dates only, so the tests never
 * depend on the real date. Use inside a test class that has DatabaseTestTrait and FeatureTestTrait.
 */
trait SupplierTrendFixture
{
    use ReorderFixture;

    private string $stOriginalPrefix = '';
    private int $stReceipt = 1000;

    protected function setUpSupplierTrend(string $now = '2026-12-02 10:00:00'): void
    {
        Time::setTestNow($now);
        // Trend Analysis runs raw SQL ("FROM sales_transaction") with no table prefix.
        $this->stOriginalPrefix = $this->db->DBPrefix;
        $this->db->setPrefix('');
        $this->setUpReorderFixture();
        \Config\Services::resetSingle('renderer');

        $forge = \Config\Database::forge();
        foreach (['sales_transaction', 'sales_item', 'inventory_log', 'app_settings'] as $t) {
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
        $make('inventory_log', ['log_id' => ['type' => 'INTEGER', 'auto_increment' => true], 'item_id' => $str, 'user_id' => $int, 'log_type' => $str, 'quantity_changed' => $int, 'stock_after_change' => $int, 'reference_so_id' => $str, 'notes' => $str, 'timestamp' => $when], 'log_id');
        // The real columns (AppSettingModel): RealSales::settings() reads 'Official history ends' from here.
        $make('app_settings', ['setting_key' => ['type' => 'VARCHAR', 'constraint' => 100], 'setting_value' => ['type' => 'TEXT', 'null' => true], 'updated_by' => $int, 'updated_at' => $when], 'setting_key');
        // MySQL's DATE_FORMAT / YEAR / MONTH, which the rest of Trend Analysis uses, for SQLite.
        $this->db->connID->createFunction('DATE_FORMAT', static fn ($date, $format) => $format === '%Y-%m' ? substr((string) $date, 0, 7) : (string) $date);
        $this->db->connID->createFunction('YEAR', static fn ($date) => $date === null ? null : (int) substr((string) $date, 0, 4));
        $this->db->connID->createFunction('MONTH', static fn ($date) => $date === null ? null : (int) substr((string) $date, 5, 2));
    }

    /**
     * The sample tables, made by the REAL migrations (CreateSamplePurchases, then CreateSampleSales: the sample sales
     * and sample_purchase_receipts.sample_to). Dropped by tearDownSupplierTrend().
     */
    protected function stSampleTables(): void
    {
        require_once APPPATH . 'Database/Migrations/2026-12-06-100000_CreateSamplePurchases.php';
        require_once APPPATH . 'Database/Migrations/2026-12-08-100000_CreateSampleSales.php';
        (new \App\Database\Migrations\CreateSamplePurchases())->up();
        (new \App\Database\Migrations\CreateSampleSales())->up();
    }

    protected function stSetting(string $key, ?string $value): void
    {
        $this->db->table('app_settings')->where('setting_key', $key)->delete();
        $this->db->table('app_settings')->insert(['setting_key' => $key, 'setting_value' => $value]);
    }

    protected function tearDownSupplierTrend(): void
    {
        $forge = \Config\Database::forge();
        foreach (['sales_transaction', 'sales_item', 'inventory_log', 'app_settings', 'sample_purchase_lines', 'sample_purchase_receipts', 'sample_sale_lines', 'sample_sales'] as $t) {
            $forge->dropTable($t, true);
        }
        $this->tearDownReorderFixture();
        $this->db->setPrefix($this->stOriginalPrefix);
        Time::setTestNow();
    }

    protected function stSupplier(string $id, string $name, bool $sample = false, bool $active = true): void
    {
        $this->db->table('suppliers')->insert(['supplier_id' => $id, 'company_name' => $name, 'is_sample' => $sample ? 1 : 0, 'is_active' => $active ? 1 : 0]);
    }

    protected function stItem(string $id, ?string $supplierId, string $name = 'Item'): void
    {
        $this->db->table('products')->insert(['item_id' => $id, 'item_name' => $name . ' ' . $id, 'category' => 'Clothes', 'supplier_id' => $supplierId, 'unit_cost' => 10, 'selling_price' => 100, 'current_stock' => 5, 'is_active' => 1]);
    }

    /**
     * A sale. $lines: [item_id, qty, price]. The total is the lines' amount minus $discount, unless $total is given.
     */
    protected function stSale(string $when, array $lines, float $discount = 0.0, ?float $total = null, bool $voided = false, bool $bulk = false): int
    {
        $gross = array_sum(array_map(static fn ($l) => $l[1] * $l[2], $lines));
        $total ??= round($gross - $discount, 2);
        $this->db->table('sales_transaction')->insert([
            'receipt_no' => (string) ++$this->stReceipt, 'user_id' => $this->staffId, 'sale_date' => strlen($when) === 10 ? $when . ' 10:00:00' : $when,
            'payment_method' => 'Cash', 'cash_amount' => $total, 'subtotal' => $gross, 'discount' => $discount, 'total_amount' => $total,
            'voided_at' => $voided ? '2026-11-30 12:00:00' : null,
        ]);
        $id = (int) $this->db->insertID();
        foreach ($lines as [$item, $qty, $price]) {
            $this->db->table('sales_item')->insert(['sales_id' => $id, 'item_id' => $item, 'quantity_sold' => $qty, 'selling_price' => $price, 'is_bulk' => $bulk ? 1 : 0]);
        }

        return $id;
    }

    /** A stock order. $lines: [item_id, ordered, shipped|null, unit price]. */
    protected function stOrder(string $soId, string $supplierId, string $status, string $orderDate, ?string $receivedAt, ?string $deliveredOn, array $lines): void
    {
        $this->db->table('stock_order')->insert(['so_id' => $soId, 'supplier_id' => $supplierId, 'status' => $status, 'order_date' => $orderDate, 'received_at' => $receivedAt, 'actual_delivery_date' => $deliveredOn]);
        foreach ($lines as [$item, $ordered, $shipped, $price]) {
            $this->db->table('so_item')->insert(['so_id' => $soId, 'item_id' => $item, 'order_quantity' => $ordered, 'shipped_quantity' => $shipped, 'unit_price' => $price]);
        }
    }
}
