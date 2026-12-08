<?php

namespace Tests\Feature;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * The sample purchase tables must have products' collation (utf8mb4_unicode_ci): the Suppliers tab joins their
 * item_id / supplier_id to products / suppliers, and MariaDB / MySQL refuse to compare a general_ci column with a
 * unicode_ci one (the B3 "Illegal mix of collations" crash). As AuditingCollationTest:
 *  - every run: the migration asks for utf8mb4_unicode_ci on both tables;
 *  - on MySQL / MariaDB (the 'default' connection, read-only: information_schema only): every text column has
 *    products.item_id's collation. Skipped (with the reason) when that database is not reachable, not MySQL, or
 *    not migrated yet.
 *
 * @internal
 */
final class SamplePurchasesCollationTest extends CIUnitTestCase
{
    private const FILE   = '2026-12-06-100000_CreateSamplePurchases.php';
    private const TABLES = ['sample_purchase_receipts', 'sample_purchase_lines', 'sample_sales', 'sample_sale_lines'];
    private const SALES_FILE   = '2026-12-08-100000_CreateSampleSales.php';
    private const SALES_TABLES = ['sample_sales', 'sample_sale_lines'];

    public function testTheMigrationCreatesBothTablesAsUnicodeCi(): void
    {
        $src = (string) file_get_contents(APPPATH . 'Database/Migrations/' . self::FILE);
        $this->assertStringContainsString("['ENGINE' => 'InnoDB', 'DEFAULT CHARSET' => 'utf8mb4', 'COLLATE' => 'utf8mb4_unicode_ci']", $src);
        foreach (['sample_purchase_receipts', 'sample_purchase_lines'] as $t) {
            $this->assertStringContainsString("createTable('{$t}', true, \$attributes)", $src);
        }
        $this->assertSame(2, substr_count($src, 'createTable('), 'No table created without the attributes.');
        $this->assertStringNotContainsString('addForeignKey', $src, 'No foreign keys: sample rows never block deleting a product or supplier.');
        $this->assertStringNotContainsString('addColumn', $src, 'It only ADDS tables.');
    }

    public function testTheSampleSalesMigrationCreatesBothTablesAsUnicodeCiAndOnlyAddsSampleTo(): void
    {
        $src = (string) file_get_contents(APPPATH . 'Database/Migrations/' . self::SALES_FILE);
        $this->assertStringContainsString("['ENGINE' => 'InnoDB', 'DEFAULT CHARSET' => 'utf8mb4', 'COLLATE' => 'utf8mb4_unicode_ci']", $src);
        foreach (self::SALES_TABLES as $t) {
            $this->assertStringContainsString("createTable('{$t}', true, \$attributes)", $src);
        }
        $this->assertSame(2, substr_count($src, 'createTable('), 'No table created without the attributes.');
        $this->assertStringNotContainsString('addForeignKey', $src, 'No foreign keys.');
        $this->assertSame(1, substr_count($src, 'addColumn('), 'One column added: sample_purchase_receipts.sample_to.');
        $this->assertStringContainsString("addColumn('sample_purchase_receipts', ['sample_to'", $src);
    }

    public function testOnMysqlEverySampleTextColumnHasTheCollationOfProducts(): void
    {
        try {
            $db = \Config\Database::connect(config('Database')->default, false);
            if ($db->getPlatform() !== 'MySQLi') {
                $this->markTestSkipped('The default connection is not MySQL / MariaDB.');
            }
            $db->initialize();
        } catch (\CodeIgniter\Database\Exceptions\DatabaseException $e) {
            $this->markTestSkipped('No MySQL / MariaDB database to check: ' . $e->getMessage());
        }
        $column = static fn (string $table, ?string $col = null) => $db->query(
            'SELECT COLUMN_NAME, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLLATION_NAME IS NOT NULL' . ($col !== null ? ' AND COLUMN_NAME = ?' : ''),
            $col !== null ? [$db->prefixTable($table), $col] : [$db->prefixTable($table)]
        )->getResultArray();

        $products = $column('products', 'item_id');
        if ($products === []) {
            $this->markTestSkipped('The database "' . $db->getDatabase() . '" has no products table: nothing to compare with.');
        }
        foreach (self::TABLES as $t) {
            if (! $db->tableExists($t)) {
                $this->markTestSkipped('The sample migrations have not run on "' . $db->getDatabase() . '". Run `php spark migrate` to check it.');
            }
        }
        foreach (self::TABLES as $t) {
            $cols = $column($t);
            $this->assertNotSame([], $cols, $t);
            foreach ($cols as $c) {
                $this->assertSame($products[0]['COLLATION_NAME'], $c['COLLATION_NAME'], "{$t}.{$c['COLUMN_NAME']} has products.item_id's collation");
            }
        }
        // The joins the tab relies on (read-only, no rows needed) must run.
        $db->query('SELECT l.line_id, p.item_name, s.company_name FROM ' . $db->prefixTable('sample_sale_lines') . ' l JOIN ' . $db->prefixTable('sample_sales')
            . ' x ON x.sale_id = l.sale_id LEFT JOIN ' . $db->prefixTable('products') . ' p ON p.item_id = l.item_id LEFT JOIN ' . $db->prefixTable('suppliers') . ' s ON s.supplier_id = l.supplier_id WHERE l.line_id = 0')->getResultArray();
        $db->query('SELECT l.line_id, p.item_name, s.company_name FROM ' . $db->prefixTable('sample_purchase_lines') . ' l JOIN ' . $db->prefixTable('sample_purchase_receipts')
            . ' r ON r.receipt_id = l.receipt_id LEFT JOIN ' . $db->prefixTable('products') . ' p ON p.item_id = l.item_id LEFT JOIN ' . $db->prefixTable('suppliers') . ' s ON s.supplier_id = r.supplier_id WHERE l.line_id = 0')->getResultArray();
        $db->close();
    }
}
