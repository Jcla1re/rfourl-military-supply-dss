<?php

namespace App\Database\Migrations;

use App\Libraries\AuditTables;
use CodeIgniter\Database\Migration;

/**
 * Stock counts (Auditing > Stock Count): someone counts the shelf, the system compares it with
 * what it expected, and the owner approves the differences.
 *
 *  stock_count       one count: what it covers (all items / one category / chosen items), who
 *                    counted, its status and the owner's review.
 *                    Status: Draft -> Reasons needed -> Pending -> Approved | Rejected
 *                            (the owner's own count: ... -> Applied; a draft can be Cancelled).
 *  stock_count_line  one counted item. expected_qty, unit_cost and last_log_id are taken when the
 *                    count is submitted (the counter never sees the expected number: blind count).
 *                    open_item_id = item_id while the count is open (Draft / Reasons needed /
 *                    Pending), NULL once it is closed: its UNIQUE key means an item can be in only
 *                    one open count at a time, even when two people save at the same moment.
 *
 * Once a line is submitted its numbers are fixed: the trigger stock_count_line_locked refuses any
 * change to item_id, count_id, expected_qty, counted_qty, unit_cost, last_log_id or submitted, and
 * stock_count_line_no_delete refuses deleting it (a draft line can still be changed or removed).
 * open_item_id stays writable (cleared when the count closes). The reason can change only while the
 * count is 'Reasons needed' (trigger stock_count_line_reason_frozen, added by FreezeStockCountReasons;
 * AuditTables creates it here too, so a fresh install has it from the start).
 *
 * Charset utf8mb4 with collation utf8mb4_unicode_ci, like the core tables (products, users,
 * inventory_log...) and CreateReorderNotices / CreateSupplierPrices: the app's DBCollat
 * (utf8mb4_general_ci) would otherwise be used, and joining item_id to products.item_id then fails
 * with "Illegal mix of collations" (MariaDB / MySQL only; SQLite has no such options).
 *
 * New tables only. down() drops them (the triggers go with them).
 */
class CreateStockCount extends Migration
{
    public function up()
    {
        $attributes = $this->db->getPlatform() === 'MySQLi' ? ['ENGINE' => 'InnoDB', 'DEFAULT CHARSET' => 'utf8mb4', 'COLLATE' => 'utf8mb4_unicode_ci'] : [];

        if (! $this->db->tableExists('stock_count')) {
            $this->forge->addField([
                'count_id'     => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'scope'        => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'all'],
                'category'     => ['type' => 'VARCHAR', 'constraint' => 50, 'null' => true],
                'status'       => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'Draft'],
                'counted_by'   => ['type' => 'INT', 'constraint' => 11, 'null' => true],
                'counted_role' => ['type' => 'VARCHAR', 'constraint' => 10, 'null' => true],
                'started_at'   => ['type' => 'DATETIME', 'null' => true],
                'updated_at'   => ['type' => 'DATETIME', 'null' => true],
                'submitted_at' => ['type' => 'DATETIME', 'null' => true],
                'sent_at'      => ['type' => 'DATETIME', 'null' => true],
                'reviewed_by'  => ['type' => 'INT', 'constraint' => 11, 'null' => true],
                'reviewed_at'  => ['type' => 'DATETIME', 'null' => true],
                'review_note'  => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            ]);
            $this->forge->addKey('count_id', true);
            $this->forge->addKey('status');
            $this->forge->createTable('stock_count', false, $attributes);
        }

        if (! $this->db->tableExists('stock_count_line')) {
            $this->forge->addField([
                'line_id'      => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'count_id'     => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'item_id'      => ['type' => 'VARCHAR', 'constraint' => 15],
                'counted_qty'  => ['type' => 'INT', 'constraint' => 11, 'null' => true],
                'expected_qty' => ['type' => 'INT', 'constraint' => 11, 'null' => true],
                'unit_cost'    => ['type' => 'DECIMAL', 'constraint' => '10,2', 'null' => true],
                'last_log_id'  => ['type' => 'INT', 'constraint' => 11, 'null' => true],
                'reason'       => ['type' => 'VARCHAR', 'constraint' => 200, 'null' => true],
                'submitted'    => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
                'open_item_id' => ['type' => 'VARCHAR', 'constraint' => 15, 'null' => true],
            ]);
            $this->forge->addKey('line_id', true);
            $this->forge->addKey('count_id');
            $this->forge->addKey('item_id');
            $this->forge->addUniqueKey('open_item_id');
            $this->forge->createTable('stock_count_line', false, $attributes);
        }

        AuditTables::createTriggers($this->db, 'stock_count_line');
    }

    public function down()
    {
        $this->forge->dropTable('stock_count_line', true);
        $this->forge->dropTable('stock_count', true);
    }
}
