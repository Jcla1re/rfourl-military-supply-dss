<?php

use App\Libraries\AuditTables;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The Auditing tables must have the same collation as products (utf8mb4_unicode_ci): StockCount::lines()
 * joins stock_count_line.item_id to products.item_id, and MariaDB / MySQL refuse to compare a general_ci
 * column with a unicode_ci one ("Illegal mix of collations"). SQLite has no collations, so:
 *  - every run: the migrations ask for utf8mb4_unicode_ci on every B3 table;
 *  - on MySQL / MariaDB (the 'default' connection from .env, read-only: information_schema only): every B3
 *    text column has products.item_id's collation. Skipped (with the reason) when that database is not
 *    reachable, not MySQL, has no products table, or the B3 migrations have not run on it yet.
 *    AUDIT_COLLATION_DB=<name> (environment) checks another database on the same server instead.
 *
 * @internal
 */
final class AuditingCollationTest extends CIUnitTestCase
{
    private const MIGRATIONS = [
        '2026-11-30-100000_CreateStockCount.php' => ['stock_count', 'stock_count_line'],
        '2026-11-30-100100_CreateCashCount.php'  => ['cash_count'],
    ];

    public function testTheMigrationsCreateEveryAuditTableAsUnicodeCi(): void
    {
        $tables = [];
        foreach (self::MIGRATIONS as $file => $names) {
            $src = (string) file_get_contents(APPPATH . 'Database/Migrations/' . $file);
            $this->assertStringContainsString("['ENGINE' => 'InnoDB', 'DEFAULT CHARSET' => 'utf8mb4', 'COLLATE' => 'utf8mb4_unicode_ci']", $src, $file);
            foreach ($names as $t) {
                $this->assertStringContainsString("createTable('{$t}', false, \$attributes)", $src, "{$t} is created with the attributes");
                $tables[] = $t;
            }
            $this->assertSame(count($names), substr_count($src, 'createTable('), "{$file}: no table created without them");
        }
        sort($tables);
        $all = AuditTables::TABLES;
        sort($all);
        $this->assertSame($all, $tables, 'Every Auditing table is covered.');
    }

    public function testOnMysqlEveryAuditTextColumnHasTheCollationOfProducts(): void
    {
        try {
            // AUDIT_COLLATION_DB=<name> checks another database on the same server (a copy, the demo).
            $config = config('Database')->default;
            if (($other = getenv('AUDIT_COLLATION_DB')) !== false && $other !== '') {
                $config['database'] = $other;
            }
            $db = \Config\Database::connect($config, false);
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
        // Not migrated yet (e.g. main pulled, `php spark migrate` not run): nothing to check, not a failure.
        $missing = array_values(array_filter(AuditTables::TABLES, static fn (string $t): bool => ! $db->tableExists($t)));
        if ($missing !== []) {
            $this->markTestSkipped('The Auditing (B3) migrations have not run on "' . $db->getDatabase() . '" (missing: ' . implode(', ', $missing) . '). Run `php spark migrate` to check them.');
        }
        $expected = $products[0]['COLLATION_NAME'];

        foreach (AuditTables::TABLES as $t) {
            $cols = $column($t);
            $this->assertNotSame([], $cols, $t);
            foreach ($cols as $c) {
                $this->assertSame($expected, $c['COLLATION_NAME'], "{$t}.{$c['COLUMN_NAME']} has products.item_id's collation");
            }
        }

        // The query that crashed before (read-only, no rows needed): it must now run.
        $db->query('SELECT l.line_id, p.item_name FROM ' . $db->prefixTable('stock_count_line') . ' l LEFT JOIN ' . $db->prefixTable('products') . ' p ON p.item_id = l.item_id WHERE l.count_id = 0')->getResultArray();
        $db->close();
    }
}
