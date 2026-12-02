<?php

namespace Tests\Support;

use App\Database\Migrations\CreateCashCount;
use App\Database\Migrations\CreateStockCount;
use App\Database\Migrations\FreezeStockCountReasons;
use App\Libraries\AuditTables;
use Config\Services;

/**
 * Auditing (B3) on the in-memory 'tests' database: ReorderFixture's tables plus the sales, inventory_log,
 * app_settings and form_submissions tables, and the Auditing tables made by the REAL migrations
 * (CreateStockCount, CreateCashCount, FreezeStockCountReasons), so their triggers are the ones production gets (SQLite form).
 * Use with ReorderFixture, DatabaseTestTrait and FeatureTestTrait; call setUpAudit() / tearDownAudit().
 * The table prefix is off (the libraries also run raw SQL).
 */
trait AuditFixture
{
    private string $auditPrefix = '';

    private static array $auditTables = ['sales_transaction', 'sales_item', 'inventory_log', 'app_settings', 'form_submissions'];

    protected function setUpAudit(): void
    {
        $this->auditPrefix = $this->db->DBPrefix;
        $this->db->setPrefix('');
        $this->setUpReorderFixture();
        Services::resetSingle('renderer');

        $forge = \Config\Database::forge();
        AuditTables::dropTables($this->db);
        foreach (self::$auditTables as $t) {
            $forge->dropTable($t, true);
        }
        $id   = ['type' => 'INTEGER', 'auto_increment' => true];
        $int  = ['type' => 'INTEGER', 'null' => true];
        $str  = ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true];
        $real = ['type' => 'REAL', 'default' => 0];
        $when = ['type' => 'DATETIME', 'null' => true];
        $make = static function (string $name, array $fields, string $key) use ($forge) {
            $forge->addField($fields);
            $forge->addKey($key, true);
            $forge->createTable($name);
        };
        $forge->addUniqueKey('receipt_no');
        $make('sales_transaction', ['sales_id' => $id, 'receipt_no' => $str, 'or_number' => $str, 'user_id' => $int, 'sale_date' => $when, 'payment_method' => $str, 'cash_amount' => $real, 'gcash_amount' => $real, 'gcash_reference_no' => $str, 'subtotal' => $real, 'discount' => $real, 'total_amount' => $real] + SalesVoidColumns::FIELDS, 'sales_id');
        $make('sales_item', ['sales_item_id' => $id, 'sales_id' => $int, 'item_id' => $str, 'quantity_sold' => $int, 'selling_price' => $real, 'unit_cost' => ['type' => 'REAL', 'null' => true], 'is_bulk' => ['type' => 'INTEGER', 'default' => 0]], 'sales_item_id');
        $make('inventory_log', ['log_id' => $id, 'item_id' => $str, 'user_id' => $int, 'log_type' => $str, 'quantity_changed' => $int, 'stock_after_change' => $int, 'reference_so_id' => $str, 'notes' => $str, 'timestamp' => $when], 'log_id');
        $make('app_settings', ['setting_key' => ['type' => 'VARCHAR', 'constraint' => 100], 'setting_value' => $str, 'updated_by' => $int, 'updated_at' => $when], 'setting_key');
        $forge->addUniqueKey('submission_key');
        $make('form_submissions', ['id' => $id, 'submission_key' => ['type' => 'CHAR', 'constraint' => 32], 'action' => $str, 'user_id' => $int, 'result_type' => $str, 'result_id' => $str, 'created_at' => $when], 'id');

        require_once APPPATH . 'Database/Migrations/2026-11-30-100000_CreateStockCount.php';
        require_once APPPATH . 'Database/Migrations/2026-11-30-100100_CreateCashCount.php';
        require_once APPPATH . 'Database/Migrations/2026-11-30-100200_AddStockCountToInventoryLogType.php';
        require_once APPPATH . 'Database/Migrations/2026-11-30-100300_FreezeStockCountReasons.php';
        (new CreateStockCount())->up();
        (new CreateCashCount())->up();
        (new FreezeStockCountReasons())->up();
        $this->db->resetDataCache();
    }

    protected function tearDownAudit(): void
    {
        $forge = \Config\Database::forge();
        AuditTables::dropTables($this->db);
        foreach (self::$auditTables as $t) {
            $forge->dropTable($t, true);
        }
        $this->tearDownReorderFixture();
        $this->db->setPrefix($this->auditPrefix);
    }

    /** One inventory_log row and the stock it leaves (the product's current_stock is set to match). */
    protected function logMove(string $itemId, string $type, int $qty, string $when, ?string $notes = null, ?string $soId = null, ?int $userId = null): int
    {
        $row   = $this->db->table('products')->where('item_id', $itemId)->get()->getRowArray();
        $last  = $this->db->table('inventory_log')->where('item_id', $itemId)->orderBy('log_id', 'DESC')->limit(1)->get()->getRowArray();
        $after = ($last ? (int) $last['stock_after_change'] : 0) + $qty;
        $this->db->table('inventory_log')->insert(['item_id' => $itemId, 'user_id' => $userId ?? $this->ownerId, 'log_type' => $type, 'quantity_changed' => $qty, 'stock_after_change' => $after, 'reference_so_id' => $soId, 'notes' => $notes, 'timestamp' => $when]);
        if ($row) {
            $this->db->table('products')->where('item_id', $itemId)->update(['current_stock' => $after]);
        }

        return (int) $this->db->insertID();
    }

    /** A sale as PosCheckout saves it: receipt, lines, stock taken out, one SALE log per line. */
    protected function sell(string $receiptNo, string $when, array $lines, array $header = []): int
    {
        $total = 0.0;
        foreach ($lines as [$item, $qty, $price]) {
            $total += $qty * $price;
        }
        $this->db->table('sales_transaction')->insert($header + [
            'receipt_no' => $receiptNo, 'user_id' => $this->staffId, 'sale_date' => $when, 'payment_method' => 'Cash',
            'cash_amount' => $total, 'gcash_amount' => 0, 'subtotal' => $total, 'discount' => 0, 'total_amount' => $total,
        ]);
        $salesId = (int) $this->db->insertID();
        foreach ($lines as [$item, $qty, $price]) {
            $this->db->table('sales_item')->insert(['sales_id' => $salesId, 'item_id' => $item, 'quantity_sold' => $qty, 'selling_price' => $price]);
            $this->logMove($item, 'SALE', -$qty, $when, 'Ref: sales_id=' . $salesId, null, $this->staffId);
        }

        return $salesId;
    }

    protected function stockOf(string $itemId): int
    {
        return (int) $this->db->table('products')->where('item_id', $itemId)->get()->getRow()->current_stock;
    }

    /** A fresh one-time form key, as OnceToken::field() puts in a form. */
    protected function onceKey(): string
    {
        return bin2hex(random_bytes(16));
    }

    protected function body($result): string
    {
        return (string) $result->response()->getBody();
    }

    protected function xpath(string $html): \DOMXPath
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);

        return new \DOMXPath($dom);
    }
}
