<?php

namespace App\Database\Migrations;

use App\Libraries\AuditTables;
use CodeIgniter\Database\Migration;

/**
 * End-of-day cash counts (Auditing > Cash Count), for the whole store; several a day are allowed.
 *
 * Each count covers from the previous count (prev_count_id; 0 for the very first) until it was
 * saved. expected_cash = starting_cash (the previous count's cash_left, or the opening-float
 * setting for the first count) + cash_sales (sum of cash_amount of the non-voided sales in that
 * period). counted_cash is the drawer by denomination (qty_1000 ... qty_20 notes plus a coins
 * total); difference = counted - expected (negative = short). cash_left stays in the drawer for
 * the next count; cash_removed = counted - left.
 *
 * prev_count_id is UNIQUE: two counts saved at the same moment cannot both follow the same count.
 * Saved counts are final: the triggers cash_count_no_update / cash_count_no_delete refuse any
 * change; a correction is a new count (corrects_id, with a note).
 *
 * Charset utf8mb4 with collation utf8mb4_unicode_ci, like the core tables (products, users,
 * inventory_log...) and CreateReorderNotices / CreateSupplierPrices: the app's DBCollat
 * (utf8mb4_general_ci) would otherwise be used, and joining item_id to products.item_id then fails
 * with "Illegal mix of collations" (MariaDB / MySQL only; SQLite has no such options).
 *
 * New table only. down() drops it (the triggers go with it).
 */
class CreateCashCount extends Migration
{
    public function up()
    {
        $attributes = $this->db->getPlatform() === 'MySQLi' ? ['ENGINE' => 'InnoDB', 'DEFAULT CHARSET' => 'utf8mb4', 'COLLATE' => 'utf8mb4_unicode_ci'] : [];

        if (! $this->db->tableExists('cash_count')) {
            $money = ['type' => 'DECIMAL', 'constraint' => '12,2', 'default' => 0];
            $notes = ['type' => 'INT', 'constraint' => 11, 'default' => 0];
            $this->forge->addField([
                'cash_count_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
                'prev_count_id' => ['type' => 'INT', 'constraint' => 11, 'default' => 0],
                'count_date'    => ['type' => 'DATE'],
                'period_start'  => ['type' => 'DATETIME', 'null' => true],
                'counted_at'    => ['type' => 'DATETIME'],
                'counted_by'    => ['type' => 'INT', 'constraint' => 11, 'null' => true],
                'starting_cash' => $money,
                'cash_sales'    => $money,
                'cash_receipts' => $notes,
                'expected_cash' => $money,
                'qty_1000'      => $notes,
                'qty_500'       => $notes,
                'qty_200'       => $notes,
                'qty_100'       => $notes,
                'qty_50'        => $notes,
                'qty_20'        => $notes,
                'coins'         => $money,
                'counted_cash'  => $money,
                'difference'    => $money,
                'cash_left'     => $money,
                'cash_removed'  => $money,
                'gcash_total'   => $money,
                'note'          => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
                'corrects_id'   => ['type' => 'INT', 'constraint' => 11, 'null' => true],
            ]);
            $this->forge->addKey('cash_count_id', true);
            $this->forge->addUniqueKey('prev_count_id');
            $this->forge->addKey('count_date');
            $this->forge->createTable('cash_count', false, $attributes);
        }

        AuditTables::createTriggers($this->db, 'cash_count');
    }

    public function down()
    {
        $this->forge->dropTable('cash_count', true);
    }
}
