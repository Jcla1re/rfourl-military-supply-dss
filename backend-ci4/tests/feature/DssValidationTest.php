<?php

use App\Libraries\DssFormulas;
use App\Libraries\DssValidation as V;
use CodeIgniter\Events\Events;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\ProjectionFixture;
use Tests\Support\ReorderFixture;

/**
 * DSS validation on the in-memory 'tests' database: the DSS inputs rebuilt as of the day before each holdout year
 * (checked against DssFormulas and by hand), official sales only, the bulk scenarios, the threshold, read-only, the
 * cached result, the CSV written to writable/exports (by `php spark dss:validate`), the single-run lock and the
 * validation screens being gone from the app.
 *
 * @internal
 */
final class DssValidationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use ReorderFixture;
    use ProjectionFixture;

    protected $migrate = false;
    protected $refresh = false;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startProjectionFixture('2026-12-05 10:00:00');
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dssval-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        V::useDirectory($this->dir);

        $this->db->table('dss_parameters')->update(['ordering_cost' => 500, 'holding_cost_per_unit' => 60.48, 'minimum_order_qty' => 20, 'owner_usual_order_qty' => 20]);
        // P-1: 3 pieces every 5th day (219 a year). P-2: 12 a year (under the threshold). P-3: 1 a day, plus a bulk line.
        $this->addSize('P-1', 'Pants', 'S', 10, 3, ['selling_price' => 80]);
        $this->addSize('P-2', 'Shirt', 'M', 10, 3, ['selling_price' => 80]);
        $this->addSize('P-3', '=Patch', null, 10, 3, ['supplier_id' => 'SUP-002', 'selling_price' => 80, 'unit_cost' => 50]);
        $this->realSales('2025-12-31');
        $this->seedSales();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
        V::useDirectory(null);
        $this->stopProjectionFixture();
        parent::tearDown();
    }

    /** One receipt a day from 2021-01-01 to 2025-12-31 (batch inserts: it is 1,826 days). */
    private function seedSales(): void
    {
        $tx    = [];
        $lines = [];
        $id    = 0;
        for ($d = new DateTimeImmutable('2021-01-01'); $d->format('Y-m-d') <= '2025-12-31'; $d = $d->modify('+1 day')) {
            $id++;
            $day  = $d->format('Y-m-d');
            $tx[] = ['sales_id' => $id, 'receipt_no' => (string) $id, 'user_id' => $this->staffId, 'sale_date' => $day . ' 10:00:00', 'payment_method' => 'Cash', 'cash_amount' => 1, 'subtotal' => 1, 'total_amount' => 1];
            $line = static fn (string $item, int $qty, int $bulk = 0) => ['sales_id' => $id, 'item_id' => $item, 'quantity_sold' => $qty, 'selling_price' => 1, 'is_bulk' => $bulk];
            $lines[] = $line('P-3', 1);
            if ((int) $d->format('z') % 5 === 0) {
                $lines[] = $line('P-1', 3);
            }
            if ($d->format('d') === '15') {
                $lines[] = $line('P-2', 1);
            }
            if ($d->format('d') === '10') {
                $lines[] = $line('P-3', 50, 1);
            }
        }
        foreach (array_chunk($tx, 200) as $chunk) {
            $this->db->table('sales_transaction')->insertBatch($chunk);
        }
        foreach (array_chunk($lines, 200) as $chunk) {
            $this->db->table('sales_item')->insertBatch($chunk);
        }
    }

    /** Classes by item, whatever the date (the K-Means service is not run in tests). */
    private static function cluster(): Closure
    {
        $classes = ['P-1' => ['class' => 'B', 'z' => 1.282], 'P-2' => ['class' => 'C', 'z' => 1.036], 'P-3' => ['class' => 'A', 'z' => 1.645]];

        return static fn (array $items): array => array_intersect_key($classes, array_column($items, 'item_id', 'item_id'));
    }

    private function compute(?callable $cluster = null): array
    {
        return V::compute($cluster ?? self::cluster(), null, ['runs' => 20, 'delayRepeats' => 5, 'now' => '2026-12-05 10:00:00']);
    }

    private static function item(array $result, string $scenario, string $year, string $id): ?array
    {
        foreach ($result['scenarios'][$scenario][$year]['items'] as $i) {
            if ($i['id'] === $id) {
                return $i;
            }
        }

        return null;
    }

    public function testTheHoldoutsAreTheLastThreeCompleteYears(): void
    {
        $this->assertSame([2023, 2024, 2025], V::holdoutYears('2026-07-29'));
        $this->assertSame([2023, 2024, 2025], V::holdoutYears('2025-12-31'));
        $this->assertSame([2022, 2023, 2024], V::holdoutYears('2025-12-30'));
        $this->assertSame([], V::holdoutYears(null));
    }

    public function testTheInputsAreRebuiltAsOfTheYearBeforeByHand(): void
    {
        $r = $this->compute();

        $this->assertSame(['2023', '2024', '2025'], array_map('strval', array_keys($r['scenarios']['all'])));
        $this->assertSame('2022-12-31', $r['scenarios']['all']['2023']['asOf']);
        $this->assertSame(['2020-12-31', '2022-12-31'], $r['scenarios']['all']['2023']['window'], '730 days back, inclusive.');

        // Without bulk lines P-3 sells exactly 1 a day: average 1, no spread, 7-day lead time (SUP-002's default).
        $p3 = self::item($r, 'nobulk', '2024', 'P-3');
        $this->assertSame([0, 7, 365, 78, 78], [$p3['ss'], $p3['rop'], DssFormulas::annualDemand(1.0), $p3['eoq'], $p3['qty']], 'EOQ = round(sqrt(2 x 365 x 500 / 60.48)) = 78.');
        $this->assertSame('A', $p3['class']);
    }

    public function testTheInputsAreTheOnesDssRunWouldComputeWithTheSameFormulas(): void
    {
        $r  = $this->compute();
        $p1 = self::item($r, 'all', '2024', 'P-1');

        // 2024: window 2022-12-31 .. 2023-12-31 plus nothing later = dates 2022-01-01+... recomputed by hand from the sales.
        $series = [];
        for ($d = new DateTimeImmutable('2022-01-01'); $d->format('Y-m-d') <= '2023-12-31'; $d = $d->modify('+1 day')) {
            $series[] = (int) $d->format('z') % 5 === 0 ? 3 : 0;
        }
        $series = array_slice($series, -731); // the 731 days of the window ending 2023-12-31
        $stats  = DssFormulas::demandStats($series);
        $ss     = DssFormulas::safetyStock(1.282, $stats['std'], 7);
        $rop    = DssFormulas::reorderPoint($stats['avg'], 7, $ss);
        $eoq    = DssFormulas::eoq(DssFormulas::annualDemand($stats['avg']), 500.0, 60.48);

        $this->assertSame([$ss, $rop, $eoq, DssFormulas::orderQty($eoq, 20, null)], [$p1['ss'], $p1['rop'], $p1['eoq'], $p1['qty']]);
    }

    public function testNothingAfterTheAsOfDateChangesTheInputs(): void
    {
        $before = self::item($this->compute(), 'all', '2023', 'P-1');
        $this->db->table('sales_transaction')->insert(['sales_id' => 99999, 'receipt_no' => 'x', 'user_id' => $this->staffId, 'sale_date' => '2023-06-01 09:00:00', 'payment_method' => 'Cash', 'cash_amount' => 1, 'subtotal' => 1, 'total_amount' => 1]);
        $this->db->table('sales_item')->insert(['sales_id' => 99999, 'item_id' => 'P-1', 'quantity_sold' => 5000, 'selling_price' => 1, 'is_bulk' => 0]);
        $after = self::item($this->compute(), 'all', '2023', 'P-1');

        foreach (['ss', 'rop', 'eoq', 'qty', 'yearly', 'class'] as $k) {
            $this->assertSame($before[$k], $after[$k], "2023 inputs use sales up to 2022-12-31 only ($k).");
        }
        $this->assertGreaterThan($before['v']['system']['demand'], $after['v']['system']['demand'], 'The 2023 demand that is replayed does include the sale.');
    }

    public function testTestSalesAndVoidedSalesAreLeftOut(): void
    {
        $before = $this->compute()['scenarios'];
        $this->db->table('sales_transaction')->insert(['sales_id' => 90001, 'receipt_no' => 'v', 'user_id' => $this->staffId, 'sale_date' => '2024-05-02 10:00:00', 'payment_method' => 'Cash', 'cash_amount' => 1, 'subtotal' => 1, 'total_amount' => 1, 'voided_at' => '2024-05-02 11:00:00']);
        $this->db->table('sales_transaction')->insert(['sales_id' => 90002, 'receipt_no' => 't', 'user_id' => $this->staffId, 'sale_date' => '2026-03-01 10:00:00', 'payment_method' => 'Cash', 'cash_amount' => 1, 'subtotal' => 1, 'total_amount' => 1]);
        $this->db->table('sales_item')->insertBatch([
            ['sales_id' => 90001, 'item_id' => 'P-1', 'quantity_sold' => 9000, 'selling_price' => 1, 'is_bulk' => 0],
            ['sales_id' => 90002, 'item_id' => 'P-1', 'quantity_sold' => 9000, 'selling_price' => 1, 'is_bulk' => 0],
        ]);

        $this->assertSame($before, $this->compute()['scenarios'], 'A voided sale and a sale after the history end change nothing.');
    }

    public function testTheBulkScenarioLeavesBulkLinesOutOfEverything(): void
    {
        $r   = $this->compute();
        $all = self::item($r, 'all', '2024', 'P-3');
        $nb  = self::item($r, 'nobulk', '2024', 'P-3');

        $this->assertGreaterThan($nb['rop'], $all['rop'], 'The 50-piece lines raise the reorder point.');
        $this->assertSame(366 + 12 * 50, $all['v']['system']['demand'], '2024: 366 daily pieces plus twelve 50-piece bulk lines.');
        $this->assertSame(366, $nb['v']['system']['demand']);
        $this->assertSame(0, $nb['v']['system']['lost'], 'Steady one-a-day demand never runs short.');
        $this->assertEqualsWithDelta($nb['v']['system']['ordering'] + $nb['v']['system']['holding'], $nb['v']['system']['total'], 1e-3, 'Total cost = ordering + holding (the shortage cost is shown separately).');
    }

    public function testItemsUnderTheThresholdAreLeftOut(): void
    {
        $r = $this->compute();

        $this->assertNull(self::item($r, 'all', '2024', 'P-2'), '12 a year is under 24.');
        $this->assertSame(2, $r['scenarios']['all']['2024']['qualifying']);
        $this->assertSame(['A' => 1, 'B' => 1, 'C' => 1], $r['scenarios']['all']['2024']['classCounts'], 'Classes cover every active item, whether or not it passes the threshold.');
    }

    public function testBothPoliciesStartWithTwentyPieces(): void
    {
        $r = $this->compute();
        $a = self::item($r, 'nobulk', '2023', 'P-3')['v'];

        $this->assertEquals($a['system_s']['demand'], $a['system']['demand'], 'The sensitivity start changes stock, not demand.');
        // Owner's rule at 1 a day: an order of 20 about every 20 days once the warm-up has run.
        $this->assertGreaterThan(10, $a['owner2']['orders']);
        $this->assertLessThanOrEqual($a['owner2']['orders'], $a['owner0']['orders'], 'A lower threshold never orders more often.');
    }

    public function testComputeOnlyReads(): void
    {
        $queries  = [];
        $listener = static function ($query) use (&$queries): void {
            $queries[] = ltrim((string) $query);
        };
        Events::on('DBQuery', $listener);
        $this->compute();
        Events::removeListener('DBQuery', $listener);

        $this->assertNotSame([], $queries);
        foreach ($queries as $sql) {
            $this->assertMatchesRegularExpression('/^(SELECT|SHOW|PRAGMA)/i', $sql);
        }
    }

    public function testWithoutAHistoryEndNothingIsValidated(): void
    {
        $this->realSales(null);

        $this->assertSame(['status' => 'no_history_end', 'message' => "Set 'Official history ends' in Settings to see the validation.", 'generated_at' => '2026-12-05 10:00:00'], $this->compute());
    }

    public function testAFailedRunKeepsTheOldResultAndSaysWhy(): void
    {
        $this->assertTrue(V::acquireLock());
        $this->assertTrue(V::run(null, self::cluster(), null, ['runs' => 5, 'delayRepeats' => 2])['ok']);
        $old = V::load();
        $this->assertNotNull($old);
        $csvFile = $this->dir . DIRECTORY_SEPARATOR . 'exports' . DIRECTORY_SEPARATOR . 'dss-validation-2026-12-05.csv';
        $csvOld  = file_get_contents($csvFile);

        V::acquireLock();
        $bad = V::run(null, static fn (array $items): ?array => null, null, ['runs' => 5, 'delayRepeats' => 2]);

        $this->assertFalse($bad['ok']);
        $this->assertStringContainsString('K-Means service could not classify', $bad['error']);
        $this->assertSame($old, V::load(), 'The earlier result is kept.');
        $this->assertSame($csvOld, file_get_contents($csvFile), 'The earlier CSV is kept.');
        $this->assertFalse(V::isRunning(), 'The lock is released.');
        $this->assertSame(1, $this->db->table('security_log')->where('event', 'dss_validation_failed')->countAllResults());
    }

    public function testTheResultIsCachedAndTheCsvIsWrittenOutsidePublic(): void
    {
        V::acquireLock();
        $run = V::run(null, self::cluster(), null, ['runs' => 5, 'delayRepeats' => 2]);
        $this->assertTrue($run['ok']);

        $cache = $this->dir . DIRECTORY_SEPARATOR . 'dss-validation.json';
        $csv   = $this->dir . DIRECTORY_SEPARATOR . 'exports' . DIRECTORY_SEPARATOR . 'dss-validation-2026-12-05.csv';
        $this->assertFileExists($cache);
        $this->assertSame([], glob($this->dir . DIRECTORY_SEPARATOR . '*.tmp') ?: [], 'The cache is written atomically.');
        $this->assertFileExists($csv);
        $this->assertSame($csv, $run['csv']);
        $this->assertStringNotContainsString(realpath(FCPATH), realpath($csv), 'Not under public/.');
        $this->assertSame(V::csv(V::load()), file_get_contents($csv), 'The file is exactly the export the old button gave.');
    }

    public function testTheCsvHoldsEveryTableAndAssumption(): void
    {
        $result = $this->compute();
        $csv    = V::csv($result);
        $rows   = array_map(static fn ($l) => str_getcsv($l, ',', '"', ''), explode("\n", trim(substr($csv, 3))));

        $this->assertSame($csv, V::csv(json_decode(json_encode($result), true)), 'The cache round trip does not change the export.');
        $this->assertContains(V::CSV_SUMMARY_HEADER, $rows);
        $this->assertContains(V::CSV_TEST_HEADER, $rows);
        $this->assertContains(V::CSV_MC_HEADER, $rows);
        $this->assertContains(V::CSV_ITEM_HEADER, $rows);
        $this->assertStringContainsString('Scenario: All sales', $csv);
        $this->assertStringContainsString('Scenario: Without bulk-flagged lines', $csv);
        $this->assertStringContainsString(V::LIVE_NOTE, $csv);
        $this->assertStringContainsString('Owner\'s rule: when stock on hand', $csv);
        $this->assertStringContainsString("'=Patch", $csv, 'An item name that looks like a formula is escaped.');
    }

    public function testTheOwnerHasNoValidationScreenRouteOrButton(): void
    {
        $this->assertSame([], array_filter(
            ['admin/procurement-report/validation/run'],
            static fn ($r) => service('routes')->getRoutes('post') !== [] && isset(service('routes')->getRoutes('post')[$r])
        ));
        $tabs = $this->asOwner()->get('admin/procurement-report?tab=validation');
        $html = (string) $tabs->response()->getBody();
        if ($tabs->response()->getStatusCode() === 200) {
            $this->assertStringNotContainsString('dvRunForm', $html);
            $this->assertStringNotContainsString('Run validation', $html);
            $this->assertStringNotContainsString('>Validation<', $html);
        }
        foreach (['csv', 'pdf'] as $kind) {
            $r = $this->asOwner()->get('admin/procurement-report/' . $kind . '?tab=validation');
            $this->assertStringNotContainsString('dss-validation', $r->response()->getHeaderLine('Content-Disposition'), 'No validation ' . $kind . ' from the app.');
        }
    }

    public function testValidatingNeverChangesWhatTheDssSaved(): void
    {
        $tables = ['products', 'pdss_computation', 'cluster_segments', 'dss_parameters', 'sales_item', 'sales_transaction', 'stock_order'];
        $snap   = fn () => array_map(fn ($t) => $this->db->table($t)->get()->getResultArray(), $tables);
        $before = $snap();

        V::acquireLock();
        V::run(null, self::cluster(), null, ['runs' => 5, 'delayRepeats' => 2]);

        $after = $snap();
        $this->assertSame($before, $after);
    }

    public function testOnlyOneRunAtATime(): void
    {
        $this->assertTrue(V::acquireLock());
        $this->assertTrue(V::isRunning());
        $this->assertFalse(V::acquireLock(), 'A second run is refused while the first holds the lock.');
        V::releaseLock();
        $this->assertFalse(V::isRunning());
        $this->assertTrue(V::acquireLock());
        V::releaseLock();
    }
}
