<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * SAMPLE purchase history (prepared by the researchers; the owner's real purchase records are confidential),
 * reconstructed from the official sales by `php spark sample-purchases load` (App\Libraries\SamplePurchases).
 *
 * Two NEW tables, kept apart from the real purchases (stock_order / so_item) on purpose: the only reader is
 * Sales & Demand Trends > Suppliers, which shows them labelled "Sample" and never adds them to a real total.
 * Stock, orders, documents, the scorecard, Reports, the Procurement Report and the DSS never read them.
 *
 * Every row carries the generator version and seed. No foreign keys to products / suppliers, so deleting a
 * product or a supplier (or dss:seed-dataset rebuilding products) is never blocked by sample rows.
 *
 * Charset utf8mb4 with collation utf8mb4_unicode_ci set EXPLICITLY, like products / suppliers: the app's
 * connection default (utf8mb4_general_ci) would make item_id / supplier_id joins fail with "Illegal mix of
 * collations" (the B3 crash). MySQL / MariaDB only; SQLite (the tests) has no such options.
 */
class CreateSamplePurchases extends Migration
{
    public function up()
    {
        $attributes = $this->db->getPlatform() === 'MySQLi' ? ['ENGINE' => 'InnoDB', 'DEFAULT CHARSET' => 'utf8mb4', 'COLLATE' => 'utf8mb4_unicode_ci'] : [];

        $this->forge->addField([
            'receipt_id'         => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'receipt_no'         => ['type' => 'VARCHAR', 'constraint' => 20],
            'supplier_id'        => ['type' => 'VARCHAR', 'constraint' => 10],
            'order_date'         => ['type' => 'DATE'],
            'arrival_date'       => ['type' => 'DATE'],
            'is_late'            => ['type' => 'TINYINT', 'constraint' => 1, 'null' => false, 'default' => 0],
            'payment_method'     => ['type' => 'VARCHAR', 'constraint' => 10],
            'generator_version'  => ['type' => 'INT', 'constraint' => 11],
            'seed'               => ['type' => 'INT', 'constraint' => 11],
            'source_end'         => ['type' => 'DATE'],
            'source_fingerprint' => ['type' => 'CHAR', 'constraint' => 64],
            'created_at'         => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('receipt_id', true);
        $this->forge->addUniqueKey('receipt_no', 'sample_purchase_receipts_no_uq');
        $this->forge->addKey('arrival_date');
        $this->forge->addKey('supplier_id');
        $this->forge->createTable('sample_purchase_receipts', true, $attributes);

        $this->forge->addField([
            'line_id'           => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'receipt_id'        => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'item_id'           => ['type' => 'VARCHAR', 'constraint' => 15],
            'kind'              => ['type' => 'VARCHAR', 'constraint' => 10], // opening | restock | safety | bulk
            'quantity'          => ['type' => 'INT', 'constraint' => 11],
            'unit_price'        => ['type' => 'DECIMAL', 'constraint' => '10,2'],
            'generator_version' => ['type' => 'INT', 'constraint' => 11],
            'seed'              => ['type' => 'INT', 'constraint' => 11],
        ]);
        $this->forge->addKey('line_id', true);
        $this->forge->addKey('receipt_id');
        $this->forge->addKey('item_id');
        $this->forge->createTable('sample_purchase_lines', true, $attributes);
    }

    public function down()
    {
        $this->forge->dropTable('sample_purchase_lines', true);
        $this->forge->dropTable('sample_purchase_receipts', true);
    }
}
