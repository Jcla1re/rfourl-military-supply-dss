<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * SAMPLE sales (prepared by the researchers) for the days after "Official history ends" up to the sample end date
 * (Nov 30, 2026 by default), made by `php spark sample-purchases load` together with the sample purchase history
 * (App\Libraries\SampleSales, App\Libraries\SamplePurchases).
 *
 * Two NEW tables, kept apart from the real sales (sales_transaction / sales_item) on purpose: the only reader is
 * Sales & Demand Trends > Suppliers, which shows them labelled "Sample" and never adds them to a real total. Stock,
 * Reports, the Journals, the Procurement Report, the DSS, the projection and the validations never read them. Each
 * line keeps the supplier and the selling price it was made with. Every row carries the generator version and seed,
 * the official end it continues, the sample end date and the fingerprint of the official sales it was built from.
 *
 * sample_purchase_receipts gets sample_to (the sample end date of its load), so a load of sales + purchases can be
 * checked as one. No foreign keys (as CreateSamplePurchases). Charset utf8mb4 / utf8mb4_unicode_ci set EXPLICITLY,
 * like products / suppliers, so item_id / supplier_id joins never fail with "Illegal mix of collations".
 */
class CreateSampleSales extends Migration
{
    public function up()
    {
        $attributes = $this->db->getPlatform() === 'MySQLi' ? ['ENGINE' => 'InnoDB', 'DEFAULT CHARSET' => 'utf8mb4', 'COLLATE' => 'utf8mb4_unicode_ci'] : [];

        // The sample end date of a load, on the purchase receipts too. The connection caches table and field names, so
        // the cache is reset before the check (a table dropped and made again in the same process) and after the change
        // (code in the same process then sees the new column).
        $this->db->resetDataCache();
        if ($this->db->tableExists('sample_purchase_receipts') && ! $this->db->fieldExists('sample_to', 'sample_purchase_receipts')) {
            $this->forge->addColumn('sample_purchase_receipts', ['sample_to' => ['type' => 'DATE', 'null' => true, 'after' => 'source_end']]);
            $this->db->resetDataCache();
        }

        $this->forge->addField([
            'sale_id'            => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'receipt_no'         => ['type' => 'VARCHAR', 'constraint' => 20],
            'sale_date'          => ['type' => 'DATETIME'],
            'total_amount'       => ['type' => 'DECIMAL', 'constraint' => '12,2'],
            'generator_version'  => ['type' => 'INT', 'constraint' => 11],
            'seed'               => ['type' => 'INT', 'constraint' => 11],
            'source_end'         => ['type' => 'DATE'],
            'sample_to'          => ['type' => 'DATE'],
            'source_fingerprint' => ['type' => 'CHAR', 'constraint' => 64],
            'created_at'         => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('sale_id', true);
        $this->forge->addUniqueKey('receipt_no', 'sample_sales_no_uq');
        $this->forge->addKey('sale_date');
        $this->forge->createTable('sample_sales', true, $attributes);

        $this->forge->addField([
            'line_id'           => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'sale_id'           => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'item_id'           => ['type' => 'VARCHAR', 'constraint' => 15],
            'supplier_id'       => ['type' => 'VARCHAR', 'constraint' => 10],
            'quantity'          => ['type' => 'INT', 'constraint' => 11],
            'selling_price'     => ['type' => 'DECIMAL', 'constraint' => '10,2'],
            'generator_version' => ['type' => 'INT', 'constraint' => 11],
            'seed'              => ['type' => 'INT', 'constraint' => 11],
        ]);
        $this->forge->addKey('line_id', true);
        $this->forge->addKey('sale_id');
        $this->forge->addKey('item_id');
        $this->forge->addKey('supplier_id');
        $this->forge->createTable('sample_sale_lines', true, $attributes);
    }

    public function down()
    {
        if ($this->db->tableExists('sample_purchase_receipts') && $this->db->fieldExists('sample_to', 'sample_purchase_receipts')) {
            $this->forge->dropColumn('sample_purchase_receipts', 'sample_to');
        }
        $this->forge->dropTable('sample_sale_lines', true);
        $this->forge->dropTable('sample_sales', true);
    }
}
