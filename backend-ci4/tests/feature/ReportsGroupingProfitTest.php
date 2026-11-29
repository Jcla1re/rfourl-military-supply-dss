<?php

use App\Libraries\AccountingReports;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;
use Tests\Support\ReorderFixture;

/**
 * Reports B2: Day / Week / Month grouping (Sales Journal, Purchases Journal, Period Summary breakdown),
 * gross profit (net sales - cost of items sold; actual vs estimated cost; no-cost lines never counted as
 * profit; voids left out), Inventory Value as of now, the date-range menu, and the money-in-tables rule
 * (₱ once in the column header, plain numbers in the cells). Runs on the in-memory 'tests' database.
 *
 * @internal
 */
final class ReportsGroupingProfitTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use ReorderFixture;

    protected $migrate = false;
    protected $refresh = false;

    private const TABLES = ['sales_transaction', 'sales_item', 'inventory_log', 'app_settings'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReorderFixture();
        Services::resetSingle('renderer');

        $forge = \Config\Database::forge();
        foreach (self::TABLES as $t) {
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
        $make('sales_transaction', ['sales_id' => ['type' => 'INTEGER', 'auto_increment' => true], 'receipt_no' => $str, 'or_number' => $str, 'user_id' => $int, 'sale_date' => $when, 'payment_method' => $str, 'cash_amount' => $real, 'gcash_amount' => $real, 'gcash_reference_no' => $str, 'subtotal' => $real, 'discount' => $real, 'total_amount' => $real] + \Tests\Support\SalesVoidColumns::FIELDS, 'sales_id');
        $make('sales_item', ['sales_item_id' => ['type' => 'INTEGER', 'auto_increment' => true], 'sales_id' => $int, 'item_id' => $str, 'quantity_sold' => $int, 'selling_price' => $real, 'unit_cost' => ['type' => 'REAL', 'null' => true], 'is_bulk' => ['type' => 'INTEGER', 'default' => 0]], 'sales_item_id');
        $make('app_settings', ['key' => $str, 'value' => $str], 'key');
        $make('inventory_log', ['log_id' => ['type' => 'INTEGER', 'auto_increment' => true], 'item_id' => $str, 'user_id' => $int, 'log_type' => $str, 'quantity_changed' => $int, 'stock_after_change' => $int, 'reference_so_id' => $str, 'notes' => $str, 'timestamp' => $when], 'log_id');

        $this->seed();
    }

    protected function tearDown(): void
    {
        $forge = \Config\Database::forge();
        foreach (self::TABLES as $t) {
            $forge->dropTable($t, true);
        }
        $this->tearDownReorderFixture();
        parent::tearDown();
    }

    /**
     * Products: A-1 Pants (cost 60 / price 100, 10 in stock), A-2 Shirt (30 / 50, 4), B-1 Boots (600 / 1000, 2,
     * Shoes), Z-0 Patch (cost 0 / 20, 5, Patches), O-1 Cap (out of stock), X-9 archived (7 pieces).
     *
     * November 2026 sales (Nov 1 is a Sunday, so the weeks are Nov 1 | 2-8 | 9-15 | 16-22 | 23-29 | 30):
     *  S1 Mon Nov 2 10:00   2 x A-1 @100, cost 60 recorded            net 200,  cost 120
     *  S2 Sun Nov 8 23:30   1 x B-1 @1000, no cost recorded           net 1000, cost 600 ESTIMATED (1000 x 600/1000)
     *  S3 Mon Nov 9 09:00   10 x A-2 @50, cost 30, 5% bulk discount   net 475,  cost 300
     *  S4 Tue Nov 10 11:00  2 x Z-0 @20, cost 0 + 1 x A-1 @100 (60)   net 140,  cost 60; 40 has no cost
     *  S5 Wed Nov 11        5 x A-1, voided duplicate of S1           left out of everything
     *  Outside: Oct 31 23:59 and Dec 1 00:00.
     * Period: net 1815; cost 480 actual + 600 estimated = 1080; no-cost sales 40; gross profit 1775 - 1080 = 695;
     * margin 695 / 1775 = 39.2%.
     */
    private function seed(): void
    {
        foreach ([
            ['A-1', 'Pants', 'Clothes', 60, 100, 10, 1], ['A-2', 'Shirt', 'Clothes', 30, 50, 4, 1], ['B-1', 'Boots', 'Shoes', 600, 1000, 2, 1],
            ['Z-0', 'Patch', 'Patches', 0, 20, 5, 1], ['O-1', 'Cap', 'Clothes', 40, 80, 0, 1], ['X-9', 'Old item', 'Clothes', 10, 20, 7, 0],
        ] as [$id, $name, $cat, $cost, $price, $stock, $active]) {
            $this->addSize($id, $name, null, $stock, 1, ['category' => $cat, 'unit_cost' => $cost, 'selling_price' => $price, 'is_active' => $active]);
        }

        $this->sale('S0', '2026-10-31 23:59:00', [['A-1', 1, 100, 60]]);
        $this->sale('S1', '2026-11-02 10:00:00', [['A-1', 2, 100, 60]]);
        $this->sale('S2', '2026-11-08 23:30:00', [['B-1', 1, 1000, null]]);
        $this->sale('S3', '2026-11-09 09:00:00', [['A-2', 10, 50, 30]], 25.0);
        $this->sale('S4', '2026-11-10 11:00:00', [['Z-0', 2, 20, 0], ['A-1', 1, 100, 60]]);
        $s1 = (int) $this->db->table('sales_transaction')->where('receipt_no', 'S1')->get()->getRow()->sales_id;
        $this->sale('S5', '2026-11-11 10:00:00', [['A-1', 5, 100, 60]], 0.0, ['voided_at' => '2026-11-12 08:00:00', 'duplicate_of_sales_id' => $s1]);
        $this->sale('S6', '2026-12-01 00:00:00', [['A-1', 1, 100, 60]]);

        // Purchases: one Delivered order in week Nov 2-8, two in Nov 16-22.
        foreach ([['SO-1', '2026-11-04 10:00:00', 500.0], ['SO-2', '2026-11-16 10:00:00', 200.0], ['SO-3', '2026-11-22 18:00:00', 100.0]] as [$id, $at, $cost]) {
            $this->db->table('stock_order')->insert(['so_id' => $id, 'supplier_id' => 'SUP-001', 'status' => 'Delivered', 'order_date' => '2026-11-01', 'po_number' => 'PO-' . $id, 'received_at' => $at, 'actual_delivery_date' => substr($at, 0, 10)]);
            $this->db->table('so_item')->insert(['so_id' => $id, 'item_id' => 'A-1', 'order_quantity' => 1, 'shipped_quantity' => 1, 'unit_price' => $cost]);
        }
    }

    /** @param list<array{0: string, 1: int, 2: float, 3: ?float}> $lines item, qty, price, unit cost (null = not recorded) */
    private function sale(string $no, string $when, array $lines, float $discount = 0.0, array $extra = []): void
    {
        $gross = array_sum(array_map(static fn ($l) => $l[1] * $l[2], $lines));
        $this->db->table('sales_transaction')->insert($extra + [
            'receipt_no' => $no, 'user_id' => $this->staffId, 'sale_date' => $when, 'payment_method' => 'Cash',
            'cash_amount' => $gross - $discount, 'gcash_amount' => 0, 'subtotal' => $gross, 'discount' => $discount, 'total_amount' => $gross - $discount,
        ]);
        $id = (int) $this->db->insertID();
        foreach ($lines as [$item, $qty, $price, $cost]) {
            $this->db->table('sales_item')->insert(['sales_id' => $id, 'item_id' => $item, 'quantity_sold' => $qty, 'selling_price' => $price, 'unit_cost' => $cost]);
        }
    }

    private function owner(string $url): string
    {
        return (string) $this->asOwner()->get($url)->response()->getBody();
    }

    private function html(string $html): \DOMXPath
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);

        return new \DOMXPath($dom);
    }

    /** @return list<list<string>> */
    private function csvRows(string $csv): array
    {
        $rows = [];
        foreach (explode("\n", trim(substr($csv, 3))) as $line) {
            $rows[] = str_getcsv($line, ',', '"', '\\');
        }

        return $rows;
    }

    /** The node's text, its text pieces (cells, paragraphs) joined by one space. */
    /**
     * Runs a check that reads today's real date (the app uses PHP's date(), so CodeIgniter's
     * Time::setTestNow() cannot freeze it). If midnight passes while it runs, it runs once more,
     * so the test and the page always agree on what "today" is.
     */
    private function onOneDay(callable $check): void
    {
        for ($try = 0; $try < 2; $try++) {
            $day = date('Y-m-d');
            $check();
            if (date('Y-m-d') === $day) {
                return;
            }
        }
    }

    /** The dates the page itself is showing (its From and To boxes). */
    private function pageDates(\DOMXPath $x): array
    {
        return [$x->query('//input[@id="rpFrom"]')->item(0)->getAttribute('value'), $x->query('//input[@id="rpTo"]')->item(0)->getAttribute('value')];
    }

    private function text(\DOMNode $n): string
    {
        $parts = [];
        foreach ((new \DOMXPath($n->ownerDocument ?? $n))->query('.//text()', $n) as $t) {
            $parts[] = $t->nodeValue;
        }

        return trim(preg_replace('/\s+/u', ' ', implode(' ', $parts)));
    }

    // ---------------------------------------------------------------- weeks, months, the group parameter

    public function testGroupDefaultsToDayAndRepairsBadInput(): void
    {
        $this->assertSame('day', AccountingReports::group(null));
        $this->assertSame('day', AccountingReports::group('fortnight'));
        $this->assertSame('week', AccountingReports::group('week'));
        $this->assertSame('month', AccountingReports::group('month'));

        $x = $this->html($this->owner('admin/reports?type=sales&from=2026-11-01&to=2026-11-30&group=nonsense'));
        $this->assertSame('day', $x->query('//form[@id="rpFilter"]//input[@name="group"]')->item(0)->getAttribute('value'));
        $this->assertSame('Day', $this->text($x->query('//a[contains(@class,"rp-seg-btn") and contains(@class,"active")]')->item(0)));
    }

    public function testWeeksRunMondayToSundayAndAreCutToTheRange(): void
    {
        $this->assertSame('2026-11-02', AccountingReports::bucketKey('2026-11-08', 'week'), 'Sunday belongs to the week that started on Monday.');
        $this->assertSame('2026-11-09', AccountingReports::bucketKey('2026-11-09', 'week'), 'Monday starts a new week.');
        $this->assertSame('2026-10-26', AccountingReports::bucketKey('2026-11-01', 'week'));

        $weeks = AccountingReports::buckets('2026-11-01', '2026-11-30', 'week');
        $this->assertSame(['2026-10-26', '2026-11-02', '2026-11-09', '2026-11-16', '2026-11-23', '2026-11-30'], array_keys($weeks));
        $this->assertSame(['start' => '2026-11-01', 'end' => '2026-11-01', 'label' => 'Nov 1'], array_intersect_key($weeks['2026-10-26'], array_flip(['start', 'end', 'label'])), 'The first week is cut to the range.');
        $this->assertSame(['2026-11-02', '2026-11-08', 'Nov 2 – 8'], [$weeks['2026-11-02']['start'], $weeks['2026-11-02']['end'], $weeks['2026-11-02']['label']]);
        $this->assertSame(['2026-11-30', '2026-11-30'], [$weeks['2026-11-30']['start'], $weeks['2026-11-30']['end']], 'The last week is cut to the range.');

        $this->assertSame(['Nov 25 – 29', 'Nov 30 – Dec 6', 'Dec 7 – 10'], array_column(AccountingReports::buckets('2026-11-25', '2026-12-10', 'week'), 'label'), 'Across months.');
        $this->assertSame(['Dec 28, 2026 – Jan 3, 2027', 'Jan 4 – 5, 2027'], array_column(AccountingReports::buckets('2026-12-28', '2027-01-05', 'week'), 'label'), 'Across years: with the year.');
    }

    public function testMonthsAreCalendarMonths(): void
    {
        $months = AccountingReports::buckets('2026-10-15', '2026-12-03', 'month');

        $this->assertSame(['October 2026', 'November 2026', 'December 2026'], array_column($months, 'label'));
        $this->assertSame([['2026-10-15', '2026-10-31'], ['2026-11-01', '2026-11-30'], ['2026-12-01', '2026-12-03']], array_map(static fn ($m) => [$m['start'], $m['end']], array_values($months)));
    }

    public function testASaleLateAtNightIsOnItsManilaDay(): void
    {
        $this->assertSame('Asia/Manila', date_default_timezone_get());
        $journal = AccountingReports::salesJournal('2026-11-08', '2026-11-08');

        $this->assertSame(['S2'], array_column($journal['rows'], 'receipt_no'), '23:30 on Nov 8 is Nov 8, not the next day.');
        $week = AccountingReports::salesJournal('2026-11-01', '2026-11-30', 'week');
        $this->assertSame('2026-11-02', $week['rows'][1]['group'], 'And in the week of Nov 2 - 8.');
    }

    public function testTheSalesJournalSubtotalsFollowTheGrouping(): void
    {
        $day = AccountingReports::salesJournal('2026-11-01', '2026-11-30');
        $this->assertSame(['2026-11-02', '2026-11-08', '2026-11-09', '2026-11-10', '2026-11-11'], array_column($day['groups'], 'key'));

        $week = AccountingReports::salesJournal('2026-11-01', '2026-11-30', 'week');
        $this->assertSame(['2026-11-02', '2026-11-09'], array_column($week['groups'], 'key'), 'Only weeks with receipts get a subtotal.');
        $this->assertSame([2, 1200.0], [$week['groups'][0]['count'], $week['groups'][0]['net']]);
        $this->assertSame([2, 615.0], [$week['groups'][1]['count'], $week['groups'][1]['net']], 'The voided S5 is listed but not counted.');

        $month = AccountingReports::salesJournal('2026-11-01', '2026-11-30', 'month');
        $this->assertSame([['November 2026', 4, 1815.0]], array_map(static fn ($g) => [$g['label'], $g['count'], $g['net']], $month['groups']));
        $this->assertSame(1815.0, $month['total']['net']);

        $x    = $this->html($this->owner('admin/reports?type=sales&from=2026-11-01&to=2026-11-30&group=week'));
        $subs = array_map(fn ($tr) => $this->text($tr), iterator_to_array($x->query('//table[@id="salesJournal"]//tr[contains(@class,"rp-sub")]')));
        $this->assertSame(['Subtotal · Week of Nov 2 – 8 (2 receipts) 1,200.00 0.00 1,200.00 1,200.00 0.00', 'Subtotal · Week of Nov 9 – 15 (2 receipts) 640.00 25.00 615.00 615.00 0.00'], $subs);
        $this->assertSame(5, $x->query('//table[@id="salesJournal"]//tr[contains(@class,"rp-row")]')->length, 'Every receipt is still listed.');

        $x = $this->html($this->owner('admin/reports?type=sales&from=2026-11-01&to=2026-11-30&group=month'));
        $this->assertStringStartsWith('Subtotal · November 2026 (4 receipts)', $this->text($x->query('//tr[contains(@class,"rp-sub")]')->item(0)));
        $this->assertStringContainsString('1,815.00', $this->text($x->query('//tr[@id="salesTotal"]')->item(0)));
    }

    public function testThePurchasesJournalHasSubtotalsPerGroup(): void
    {
        $week = AccountingReports::purchasesJournal('2026-11-01', '2026-11-30', 'week');
        $this->assertSame([['2026-11-02', 1, 500.0], ['2026-11-16', 2, 300.0]], array_map(static fn ($g) => [$g['key'], $g['count'], $g['amount']], $week['groups']));
        $this->assertSame(['count' => 3, 'amount' => 800.0], $week['total']);

        $x    = $this->html($this->owner('admin/reports?type=purchases&from=2026-11-01&to=2026-11-30&group=week'));
        $subs = array_map(fn ($tr) => $this->text($tr), iterator_to_array($x->query('//table[@id="purchasesJournal"]//tr[contains(@class,"rp-sub")]')));
        $this->assertSame(['Subtotal · Week of Nov 2 – 8 (1 order) 500.00', 'Subtotal · Week of Nov 16 – 22 (2 orders) 300.00'], $subs);
        $this->assertStringContainsString('800.00', $this->text($x->query('//tr[@id="purchasesTotal"]')->item(0)));
    }

    // ---------------------------------------------------------------- gross profit

    public function testGrossProfitIsNetSalesLessTheCostOfItemsSold(): void
    {
        $s = AccountingReports::summary('2026-11-01', '2026-11-30');

        $this->assertSame([1815.0, 25.0], [$s['net_sales'], $s['discounts']], 'Net sales already have the 5% bulk discount taken off.');
        $this->assertSame([480.0, 600.0, 1080.0], [$s['actual_cost'], $s['estimated_cost'], $s['cogs']]);
        $this->assertSame([1, 2, 40.0], [$s['no_cost_lines'], $s['no_cost_pieces'], $s['no_cost_sales']]);
        $this->assertSame(695.0, $s['gross_profit'], '1815 - 40 with no cost - 1080.');
        $this->assertSame(39.2, $s['margin']);
        $this->assertSame('39%', AccountingReports::marginText($s['margin']));
        $this->assertSame(4, $s['receipts'], 'The voided receipt is not counted.');
    }

    public function testADiscountLowersProfitButNotCost(): void
    {
        $s = AccountingReports::summary('2026-11-09', '2026-11-09');

        $this->assertSame([500.0, 25.0, 475.0, 300.0, 175.0], [$s['sales'], $s['discounts'], $s['net_sales'], $s['cogs'], $s['gross_profit']]);
    }

    public function testVoidedReceiptsAreLeftOut(): void
    {
        $s = AccountingReports::summary('2026-11-11', '2026-11-11');

        $this->assertSame([0, 0.0, 0.0, 0.0, null], [$s['receipts'], $s['net_sales'], $s['cogs'], $s['gross_profit'], $s['margin']]);
        $this->assertSame([], $s['breakdown'], 'A day with only a voided receipt has no sales.');
    }

    public function testOldSalesAreEstimatedWithTodaysMarginAndLabelled(): void
    {
        $all = AccountingReports::summary('2026-11-08', '2026-11-08');
        $this->assertSame([600.0, 0.0, 400.0, true], [$all['estimated_cost'], $all['actual_cost'], $all['gross_profit'], $all['all_estimated']], '1000 x 600 / 1000.');
        $this->assertSame("All cost in this period is estimated (1 item sold before costs were recorded; today's margin is used). Returns are not deducted.", AccountingReports::estimatedNote($all));

        $mixed = AccountingReports::summary('2026-11-01', '2026-11-30');
        $this->assertSame("₱600.00 of the cost is estimated (1 item sold before costs were recorded; today's margin is used). Returns are not deducted.", AccountingReports::estimatedNote($mixed));

        $this->assertNull(AccountingReports::estimatedNote(AccountingReports::summary('2026-11-09', '2026-11-09')), 'No estimate: no note.');

        // Estimated from the price the line was SOLD at, not today's price: today's price went up to 1250.
        $this->db->table('products')->where('item_id', 'B-1')->update(['selling_price' => 1250, 'unit_cost' => 750]);
        $this->assertSame(600.0, AccountingReports::summary('2026-11-08', '2026-11-08')['estimated_cost'], '1000 x 750 / 1250: same margin, the sold price.');
    }

    public function testZeroOrMissingCostIsCountedSeparatelyNeverAsProfit(): void
    {
        $s = AccountingReports::summary('2026-11-10', '2026-11-10');

        $this->assertSame([140.0, 60.0, 40.0], [$s['net_sales'], $s['cogs'], $s['no_cost_sales']]);
        $this->assertSame(40.0, $s['gross_profit'], '100 - 60 on the costed line; the 40 with no cost is not profit.');
        $this->assertSame(40.0, $s['margin'], 'Margin on costed sales only.');
        $this->assertStringStartsWith('₱40.00 of net sales (2 items) has no cost recorded', AccountingReports::noCostNote($s));

        $x    = $this->html($this->owner('admin/reports?type=summary&from=2026-11-10&to=2026-11-10'));
        $rows = [];
        foreach ($x->query('//div[@id="periodSummary"]//div[contains(@class,"rp-ps-row")]') as $row) {
            $rows[$this->text($x->query('.//span[@class="rp-ps-label"]', $row)->item(0))] = $this->text($x->query('.//span[@class="rp-ps-value"]', $row)->item(0));
        }
        $this->assertSame('₱40.00', $rows['Less: sales with no cost (not counted)']);
        $this->assertSame('₱40.00', $rows['Gross profit']);

        // A product with no cost and nothing to estimate from: also "no cost", not 100% profit.
        $this->db->table('products')->where('item_id', 'B-1')->update(['unit_cost' => 0]);
        $old = AccountingReports::summary('2026-11-08', '2026-11-08');
        $this->assertSame([0.0, 1000.0, 0.0, null], [$old['cogs'], $old['no_cost_sales'], $old['gross_profit'], $old['margin']]);
    }

    public function testTheBreakdownFollowsTheGrouping(): void
    {
        $day = AccountingReports::summary('2026-11-01', '2026-11-30', 'day')['breakdown'];
        $this->assertSame(['Nov 2, 2026', 'Nov 8, 2026', 'Nov 9, 2026', 'Nov 10, 2026'], array_column($day, 'label'), 'Only days with sales.');

        $week = AccountingReports::summary('2026-11-01', '2026-11-30', 'week')['breakdown'];
        $this->assertSame(['Nov 1', 'Nov 2 – 8', 'Nov 9 – 15', 'Nov 16 – 22', 'Nov 23 – 29', 'Nov 30'], array_column($week, 'label'), 'Every week, empty ones too.');
        $this->assertSame([2, 1200.0, 720.0, 480.0, 40.0], [$week[1]['receipts'], $week[1]['net_sales'], $week[1]['cogs'], $week[1]['gross_profit'], $week[1]['margin']]);
        $this->assertSame([2, 615.0, 360.0, 215.0], [$week[2]['receipts'], $week[2]['net_sales'], $week[2]['cogs'], $week[2]['gross_profit']]);
        $this->assertSame([0, 0.0, 0.0, 0.0, null], [$week[3]['receipts'], $week[3]['net_sales'], $week[3]['cogs'], $week[3]['gross_profit'], $week[3]['margin']]);
        $this->assertEqualsWithDelta(695.0, array_sum(array_column($week, 'gross_profit')), 0.001, 'The weeks add up to the period.');

        $month = AccountingReports::summary('2026-11-01', '2026-11-30', 'month')['breakdown'];
        $this->assertSame([['November 2026', 4, 1815.0, 1080.0, 695.0]], array_map(static fn ($b) => [$b['label'], $b['receipts'], $b['net_sales'], $b['cogs'], $b['gross_profit']], $month));

        $x = $this->html($this->owner('admin/reports?type=summary&from=2026-11-01&to=2026-11-30&group=week'));
        $this->assertSame('Breakdown by week · Nov 1, 2026 – Nov 30, 2026', $this->text($x->query('//div[@id="summaryBreakdownCard"]//p[contains(@class,"rp-period")]')->item(0)));
        $this->assertSame(AccountingReports::GROUP_CAPTIONS['week'], $this->text($x->query('//div[@id="summaryBreakdownCard"]//p[contains(@class,"rp-caption")]')->item(0)));
        $this->assertSame(['Week (Mon – Sun)', 'Receipts', 'Net sales (₱)', 'Cost of items sold (₱)', 'Gross profit (₱)', 'Margin'], array_map(fn ($th) => $this->text($th), iterator_to_array($x->query('//table[@id="summaryBreakdown"]/thead//th'))));
        $empty = $x->query('//table[@id="summaryBreakdown"]//tr[@data-group="2026-11-16"]')->item(0);
        $this->assertSame('Nov 16 – 22 0 0.00 0.00 0.00 —', $this->text($empty), 'An empty week: 0 and "—".');
        $this->assertSame('Total 4 1,815.00 1,080.00 695.00 39%', $this->text($x->query('//tr[@id="breakdownTotal"]')->item(0)));

        foreach (['day' => 'Only days with sales are listed.', 'month' => 'Calendar months.'] as $g => $caption) {
            $x = $this->html($this->owner('admin/reports?type=summary&from=2026-11-01&to=2026-11-30&group=' . $g));
            $this->assertSame($caption, $this->text($x->query('//p[contains(@class,"rp-caption")]')->item(0)));
            $this->assertSame(['day' => 'Day', 'month' => 'Month'][$g], $this->text($x->query('//table[@id="summaryBreakdown"]/thead//th')->item(0)));
        }
    }

    public function testTheSummaryCardsAreTwoEqualHeightBoxesWithTheMarginPillAndTheNote(): void
    {
        $html = $this->owner('admin/reports?type=summary&from=2026-11-01&to=2026-11-30');
        $x    = $this->html($html);

        $boxes = $x->query('//div[@id="periodSummary"]/section[contains(@class,"rp-ps-section")]');
        $this->assertSame(2, $boxes->length, 'Two boxes side by side.');
        $this->assertMatchesRegularExpression('/\.rp-ps-grid \{[^}]*grid-template-columns: 1fr 1fr;[^}]*align-items: stretch;/', $html, 'The grid stretches both boxes to the same height.');
        $this->assertMatchesRegularExpression('/\.rp-ps-note \{[^}]*margin: auto 0 0;/', $html, 'The note sits at the bottom of its box.');

        $this->assertSame('Sales and profit', $this->text($x->query('.//h2', $boxes->item(0))->item(0)));
        $this->assertSame(['Net sales received as', 'Purchases', 'Counts'], array_map(fn ($h) => $this->text($h), iterator_to_array($x->query('.//h2', $boxes->item(1)))));
        $labels = array_map(fn ($s) => $this->text($s), iterator_to_array($x->query('.//span[@class="rp-ps-label"]', $boxes->item(0))));
        $this->assertSame(['Gross sales', 'Less: discounts', 'Net sales', 'Less: cost of items sold', 'Less: sales with no cost (not counted)', 'Gross profit'], $labels);

        $profit = $x->query('.//div[contains(@class,"rp-ps-profit")]', $boxes->item(0))->item(0);
        $this->assertStringContainsString('rp-ps-total', $profit->getAttribute('class'));
        $this->assertSame('39% margin', $this->text($x->query('.//span[@id="rpMargin"]', $profit)->item(0)));
        $this->assertSame('₱695.00', $this->text($x->query('.//span[@class="rp-ps-value"]', $profit)->item(0)));
        $this->assertMatchesRegularExpression('/\.rp-pill \{[^}]*background: #EAF1E3; color: #2F5A27; font-size: 12px; font-weight: 600;/', $html);

        $notes = array_map(fn ($p) => $this->text($p), iterator_to_array($x->query('.//p[contains(@class,"rp-ps-note")]', $boxes->item(0))));
        $this->assertSame("₱600.00 of the cost is estimated (1 item sold before costs were recorded; today's margin is used). Returns are not deducted.", $notes[0]);
        $this->assertCount(2, $notes, 'And the no-cost note.');

        $none = $this->html($this->owner('admin/reports?type=summary&from=2026-11-09&to=2026-11-09'));
        $this->assertSame(0, $none->query('//p[contains(@class,"rp-ps-note")]')->length, 'Nothing estimated, nothing missing: no note.');
        $this->assertSame(0, $none->query('//span[@class="rp-ps-label" and normalize-space()="Less: sales with no cost (not counted)"]')->length);
    }

    public function testCheckoutRecordsTheCostAtTheTimeOfSale(): void
    {
        $this->db->table('products')->where('item_id', 'A-1')->update(['unit_cost' => 62.5]);

        $this->asOwner()->post('admin/sales/checkout', ['item_id' => ['A-1'], 'quantity' => ['2'], 'payment_method' => 'Cash', 'cash_received' => '500'] + \Tests\Support\PosPinFixture::field());

        $line = $this->db->table('sales_item')->orderBy('sales_item_id', 'DESC')->get()->getRowArray();
        $this->assertSame(['A-1', 2], [$line['item_id'], (int) $line['quantity_sold']]);
        $this->assertSame(62.5, (float) $line['unit_cost'], "The product's cost when it was sold.");

        // A later cost change does not touch what was recorded.
        $this->db->table('products')->where('item_id', 'A-1')->update(['unit_cost' => 90]);
        // The day the sale was saved on (read back, not today's clock, so midnight cannot split them).
        $day = substr((string) $this->db->table('sales_transaction')->select('sale_date')->where('sales_id', $line['sales_id'])->get()->getRow()->sale_date, 0, 10);
        $s   = AccountingReports::summary($day, $day);
        $this->assertSame([125.0, 0.0], [$s['actual_cost'], $s['estimated_cost']]);
    }

    // ---------------------------------------------------------------- Inventory Value

    public function testInventoryValueAtCostAndAtPriceByCategory(): void
    {
        $v = AccountingReports::inventoryValue();

        $this->assertSame([1920.0, 3300.0, 1380.0, 21], [$v['at_cost'], $v['at_price'], $v['difference'], $v['pieces']]);
        $this->assertSame([
            ['category' => 'Clothes', 'pieces' => 14, 'at_cost' => 720.0, 'at_price' => 1200.0],
            ['category' => 'Patches', 'pieces' => 5, 'at_cost' => 0.0, 'at_price' => 100.0],
            ['category' => 'Shoes', 'pieces' => 2, 'at_cost' => 1200.0, 'at_price' => 2000.0],
        ], $v['categories']);
        $this->assertSame([4, 1, 1, 7, 1], [$v['in_stock'], $v['out_of_stock'], $v['archived_items'], $v['archived_pieces'], $v['no_cost']], 'Archived items are left out but counted; out of stock is counted.');
        $this->assertSame(array_sum(array_column($v['categories'], 'at_cost')), $v['at_cost'], 'The categories add up to the total.');
        $this->assertSame('4 items in stock · 1 out of stock · 1 archived item (7 pieces) not counted · 1 item has no unit cost', AccountingReports::inventoryCounts($v));
    }

    public function testTheInventoryValueTab(): void
    {
        $x = $this->html($this->owner('admin/reports?type=inventory&from=2026-11-01&to=2026-11-30&group=week'));

        $this->assertSame(0, $x->query('//form[@id="rpFilter"] | //input[@type="date"]')->length, 'No date filters: it is "as of now".');
        $this->assertSame(0, $x->query('//*[contains(@class,"rp-group")]')->length, 'No Group by.');
        $this->assertStringStartsWith('As of now · ', $this->text($x->query('//div[@id="rpAsOf"]/span[contains(@class,"rp-asof")]')->item(0)));
        foreach (['pdf', 'csv'] as $kind) {
            $this->assertSame('type=inventory', parse_url($x->query('//div[@id="rpAsOf"]//div[contains(@class,"rp-exports")]/a[contains(@href,"reports/' . $kind . '")]')->item(0)->getAttribute('href'), PHP_URL_QUERY));
        }

        $this->assertSame('Value at cost ₱1,920.00', $this->text($x->query('//div[@id="invAtCost"]/p')->item(0)) . ' ' . $this->text($x->query('//div[@id="invAtCost"]/p')->item(1)));
        $this->assertStringContainsString('₱3,300.00', $this->text($x->query('//div[@id="invAtPrice"]')->item(0)));
        $diff = $x->query('//div[@id="invDifference"]')->item(0);
        $this->assertStringContainsString('rp-stat-good', $diff->getAttribute('class'));
        $this->assertSame("Difference ₱1,380.00 If everything sold at today's prices", $this->text($diff));
        $this->assertSame('4 items in stock · 1 out of stock · 1 archived item (7 pieces) not counted · 1 item has no unit cost', $this->text($x->query('//p[@id="inventoryCounts"]')->item(0)));

        $this->assertSame(['Category', 'Pieces in stock', 'Value at cost (₱)', 'Value at selling price (₱)'], array_map(fn ($th) => $this->text($th), iterator_to_array($x->query('//table[@id="inventoryByCategory"]/thead//th'))));
        $this->assertSame(['Clothes 14 720.00 1,200.00', 'Patches 5 0.00 100.00', 'Shoes 2 1,200.00 2,000.00'], array_map(fn ($tr) => $this->text($tr), iterator_to_array($x->query('//table[@id="inventoryByCategory"]//tr[contains(@class,"rp-row")]'))));
        $this->assertSame('Total 21 1,920.00 3,300.00', $this->text($x->query('//tr[@id="inventoryTotal"]')->item(0)));
    }

    public function testTheInventoryCsvAndPdf(): void
    {
        $before = date('Y-m-d');
        $res    = $this->asOwner()->get('admin/reports/csv?type=inventory');
        $after  = date('Y-m-d');
        $this->assertMatchesRegularExpression('/inventory-value-as-of-(\d{4}-\d{2}-\d{2})\.csv/', $res->response()->getHeaderLine('Content-Disposition'));
        preg_match('/as-of-(\d{4}-\d{2}-\d{2})/', $res->response()->getHeaderLine('Content-Disposition'), $m);
        $this->assertContains($m[1], [$before, $after], 'Named for the day it was made ("as of now").');
        $rows = $this->csvRows($res->response()->getBody());
        $this->assertSame('Inventory Value', $rows[0][0]);
        $this->assertSame(AccountingReports::csvColumns('inventory'), $rows[1]);
        $this->assertSame([['Clothes', '14', '720.00', '1200.00'], ['Patches', '5', '0.00', '100.00'], ['Shoes', '2', '1200.00', '2000.00'], ['Total', '21', '1920.00', '3300.00']], array_slice($rows, 2, 4));
        $this->assertContains(["Difference (if everything sold at today's prices)", '1380.00'], $rows);

        $pdf = $this->asOwner()->get('admin/reports/pdf?type=inventory');
        $pdf->assertStatus(200);
        $this->assertStringStartsWith('%PDF', $pdf->response()->getBody());

        $view = view('reports/pdf', ['type' => 'inventory', 'from' => '2026-11-01', 'to' => '2026-11-30', 'group' => 'day', 'generatedAt' => 'now', 'report' => AccountingReports::inventoryValue()]);
        foreach (['Inventory Value', 'Value at cost (₱)', '₱1,920.00', '₱3,300.00', '₱1,380.00', 'Clothes', '1,200.00', '1 archived item (7 pieces) not counted'] as $text) {
            $this->assertStringContainsString($text, $view);
        }
    }

    // ---------------------------------------------------------------- the date-range menu

    public function testTheDateRangePresetsUseMondayToSundayWeeks(): void
    {
        $sunday = AccountingReports::presets('2026-11-29');
        $this->assertSame(['2026-11-29', '2026-11-29'], [$sunday['today']['from'], $sunday['today']['to']]);
        $this->assertSame(['2026-11-23', '2026-11-29'], [$sunday['this_week']['from'], $sunday['this_week']['to']], 'Sunday: the week that started on Monday.');
        $this->assertSame(['2026-11-01', '2026-11-30'], [$sunday['this_month']['from'], $sunday['this_month']['to']]);
        $this->assertSame(['2026-10-01', '2026-10-31'], [$sunday['last_month']['from'], $sunday['last_month']['to']]);
        $this->assertSame(['2026-01-01', '2026-12-31'], [$sunday['this_year']['from'], $sunday['this_year']['to']]);

        $monday = AccountingReports::presets('2026-11-23');
        $this->assertSame(['2026-11-23', '2026-11-29'], [$monday['this_week']['from'], $monday['this_week']['to']]);
        $march = AccountingReports::presets('2026-03-31');
        $this->assertSame(['2026-02-01', '2026-02-28'], [$march['last_month']['from'], $march['last_month']['to']], 'Last month from the 31st.');
        $january = AccountingReports::presets('2027-01-01');
        $this->assertSame(['2026-12-01', '2026-12-31'], [$january['last_month']['from'], $january['last_month']['to']]);
        $this->assertSame(['2026-12-28', '2027-01-03'], [$january['this_week']['from'], $january['this_week']['to']], 'A week across the new year.');

        $this->assertSame(['Today', 'This week (Mon–Sun)', 'This month', 'Last month', 'This year'], array_column($sunday, 'menu'));
        $this->assertSame('This week', AccountingReports::presetLabel('2026-11-23', '2026-11-29', '2026-11-29'));
        $this->assertSame('Custom range', AccountingReports::presetLabel('2026-11-02', '2026-11-08', '2026-11-29'));
    }

    public function testTheMenuFillsTheDatesAndTheButtonNamesTheChoice(): void
    {
        $this->onOneDay(fn () => $this->checkTheMenu());

        // Typed dates in a past year can never match a preset.
        $typed = $this->html($this->owner('admin/reports?type=sales&from=2025-11-03&to=2025-11-05'));
        $this->assertSame('Custom range', $this->text($typed->query('//span[@id="rpRangeName"]')->item(0)));
        $this->assertSame(0, $typed->query('//ul[@id="rpRangeMenu"]//a[contains(@class,"active")]')->length);
    }

    private function checkTheMenu(): void
    {
        $x = $this->html($this->owner('admin/reports?type=summary&group=week'));
        // Every expected date comes from the day the page was made (its "Today" item), not a second read of the clock.
        $presets = AccountingReports::presets($x->query('//ul[@id="rpRangeMenu"]//a[@data-preset="today"]')->item(0)->getAttribute('data-from'));

        $this->assertSame('This month', $this->text($x->query('//span[@id="rpRangeName"]')->item(0)), 'The default range is this month.');
        $this->assertSame([$presets['this_month']['from'], $presets['this_month']['to']], $this->pageDates($x));
        $items = $x->query('//ul[@id="rpRangeMenu"]//a[contains(@class,"dropdown-item")]');
        $this->assertSame(['Today', 'This week', 'This month', 'Last month', 'This year'], array_map(fn ($a) => $this->text($a), iterator_to_array($items)));
        $menu = [];
        foreach ($x->query('//ul[@id="rpRangeMenu"]/li/*') as $el) {
            $menu[] = $el->nodeName === 'hr' ? '---' : $this->text($el);
        }
        $this->assertSame(['Today', 'This week', 'This month', 'Last month', 'This year', '---', 'Custom range…'], $menu, 'The presets, a divider, then Custom range….');
        foreach ($items as $a) {
            $p = $presets[$a->getAttribute('data-preset')];
            parse_str((string) parse_url($a->getAttribute('href'), PHP_URL_QUERY), $q);
            ksort($q);
            $this->assertSame(['from' => $p['from'], 'group' => 'week', 'to' => $p['to'], 'type' => 'summary'], $q, 'Choosing it applies its dates, keeping the tab and grouping.');
            $this->assertSame([$p['from'], $p['to']], [$a->getAttribute('data-from'), $a->getAttribute('data-to')]);
        }
        $this->assertStringContainsString('active', $x->query('//ul[@id="rpRangeMenu"]//a[@data-preset="this_month"]')->item(0)->getAttribute('class'));

        $week = $this->html($this->owner('admin/reports?type=sales&from=' . $presets['this_week']['from'] . '&to=' . $presets['this_week']['to']));
        $this->assertSame('This week', $this->text($week->query('//span[@id="rpRangeName"]')->item(0)));
    }

    public function testTheFilterRowOrderAndNoGroupByInIt(): void
    {
        $x = $this->html($this->owner('admin/reports?type=sales&from=2026-11-01&to=2026-11-30'));

        $children = [];
        foreach ($x->query('//form[@id="rpFilter"]/*[not(self::input)]') as $el) {
            $children[] = $el->getAttribute('id') ?: ($x->query('.//input', $el)->item(0)?->getAttribute('id') ?: trim($el->getAttribute('class') . ' ' . $this->text($el)));
        }
        $this->assertStringContainsString('rp-range', $children[0], 'One date-range button first.');
        $this->assertSame('rpCustom', $children[1], 'Then From, To and Show (for a custom range).');
        $this->assertStringContainsString('rp-exports', $children[2], 'Exports on the right.');
        $this->assertCount(3, $children);
        $custom = [];
        foreach ($x->query('//div[@id="rpCustom"]/*') as $el) {
            $custom[] = $x->query('.//input', $el)->item(0)?->getAttribute('id') ?? $this->text($el);
        }
        $this->assertSame(['rpFrom', 'rpTo', 'Show'], $custom);
        $this->assertSame(0, $x->query('//form[@id="rpFilter"]//*[contains(@class,"rp-group")]')->length, 'Group by is not in the filter row.');
        $this->assertSame(0, $x->query('//form[@id="rpFilter"]/a')->length, 'The "This month" button is replaced by the menu (where "This month" is an item).');
        $this->assertSame(1, $x->query('//div[contains(@class,"page-panel")]//div[contains(@class,"rp-card-head")]//div[contains(@class,"rp-group")]')->length, 'Group by is inside the card.');
    }

    public function testPresetsHideTheDateBoxesAndCustomRangeShowsThem(): void
    {
        $label = fn (\DOMXPath $x): string => $this->text($x->query('//button[@id="rpRange"]')->item(0));

        // Presets (today's real date): the expected label is built from the dates the page shows.
        $this->onOneDay(function () use ($label): void {
            foreach (['sales', 'purchases', 'summary'] as $type) {
                $x = $this->html($this->owner('admin/reports?type=' . $type));
                $this->assertNotNull($x->query('//div[@id="rpCustom"][@hidden]')->item(0), $type . ': a preset hides From, To and Show.');
                [$from, $to] = $this->pageDates($x);
                $this->assertSame('This month · ' . date('M j', strtotime($from)) . ' – ' . date('j', strtotime($to)), $label($x), $type);
                $this->assertNull($x->query('//button[@id="rpCustomItem"][contains(@class,"active")]')->item(0));
            }

            $today = date('Y-m-d');
            $x     = $this->html($this->owner('admin/reports?type=sales&from=' . $today . '&to=' . $today));
            $this->assertSame('Today · ' . date('M j', strtotime($today)), $label($x));
            $this->assertNotNull($x->query('//div[@id="rpCustom"][@hidden]')->item(0));

            // A custom range this year has no year in the label. Two days can never be a preset.
            $year = substr($today, 0, 4);
            $this->assertSame('Custom range · Jan 2 – 3', $label($this->html($this->owner('admin/reports?type=sales&from=' . $year . '-01-02&to=' . $year . '-01-03'))));
        });

        // Custom ranges in a past year: they can never match a preset, and always carry the year.
        $x = $this->html($this->owner('admin/reports?type=sales&from=2025-11-10&to=2025-11-14'));
        $this->assertNull($x->query('//div[@id="rpCustom"][@hidden]')->item(0), 'Typed dates that match no preset: the boxes stay visible.');
        $this->assertSame('Custom range · Nov 10 – 14, 2025', $label($x));
        $this->assertStringContainsString('active', $x->query('//button[@id="rpCustomItem"]')->item(0)->getAttribute('class'));
        $this->assertSame(['2025-11-10', '2025-11-14'], $this->pageDates($x));

        // Short dates: one day, across months, across years.
        $this->assertSame('Custom range · Nov 2, 2025', $label($this->html($this->owner('admin/reports?type=sales&from=2025-11-02&to=2025-11-02'))));
        $this->assertSame('Custom range · Nov 30 – Dec 6, 2025', $label($this->html($this->owner('admin/reports?type=sales&from=2025-11-30&to=2025-12-06'))));
        $this->assertSame('Custom range · Dec 28, 2025 – Jan 3, 2026', $label($this->html($this->owner('admin/reports?type=sales&from=2025-12-28&to=2026-01-03'))));

        // "Custom range…" is a button (no reload): the script shows the boxes and moves focus to From.
        $html = $this->owner('admin/reports?type=sales');
        $this->assertMatchesRegularExpression('#<button type="button" class="dropdown-item" data-preset="custom" id="rpCustomItem">Custom range…</button>#', $html);
        $this->assertStringContainsString("box.hidden = false;", $html);
        $this->assertStringContainsString("document.getElementById('rpFrom').focus()", $html);
        $this->assertStringContainsString('data-bs-toggle="dropdown"', $html, 'Bootstrap\'s dropdown gives Enter/Space, the arrow keys and Esc.');
        // The journal cards have the board's line under the title, beside Group by.
        $this->assertSame('Every receipt in order, with a subtotal per week.', $this->text($this->html($this->owner('admin/reports?type=sales&group=week'))->query('//div[contains(@class,"rp-card-head")]//p[contains(@class,"rp-caption")]')->item(0)));
        $this->assertSame('Every order received, by date, with a subtotal per month.', $this->text($this->html($this->owner('admin/reports?type=purchases&group=month'))->query('//div[contains(@class,"rp-card-head")]//p[contains(@class,"rp-caption")]')->item(0)));
        // Inventory Value is unchanged: no date controls at all.
        $this->assertSame(0, $this->html($this->owner('admin/reports?type=inventory'))->query('//button[@id="rpRange"] | //div[@id="rpCustom"]')->length);
    }

    public function testTheGroupSurvivesShowAndTheExports(): void
    {
        $x = $this->html($this->owner('admin/reports?type=purchases&from=2026-11-01&to=2026-11-30&group=month'));

        $this->assertSame('month', $x->query('//form[@id="rpFilter"]//input[@type="hidden" and @name="group"]')->item(0)->getAttribute('value'), 'Show keeps the grouping.');
        foreach (['pdf', 'csv'] as $kind) {
            parse_str((string) parse_url($x->query('//div[contains(@class,"rp-exports")]/a[contains(@href,"reports/' . $kind . '")]')->item(0)->getAttribute('href'), PHP_URL_QUERY), $q);
            $this->assertSame(['type' => 'purchases', 'from' => '2026-11-01', 'to' => '2026-11-30', 'group' => 'month'], $q);
        }
        foreach ($x->query('//a[contains(@class,"rp-seg-btn")]') as $a) {
            parse_str((string) parse_url($a->getAttribute('href'), PHP_URL_QUERY), $q);
            $this->assertSame(['group' => $a->getAttribute('data-group'), 'type' => 'purchases', 'from' => '2026-11-01', 'to' => '2026-11-30'], $q, 'Group by keeps the tab and the dates.');
        }
        $this->assertSame('Month', $this->text($x->query('//a[contains(@class,"rp-seg-btn") and @aria-current="true"]')->item(0)));

        $csv = $this->asOwner()->get('admin/reports/csv?type=sales&from=2026-11-01&to=2026-11-30&group=week');
        $this->assertStringContainsString('sales-2026-11-01-to-2026-11-30-by-week.csv', $csv->response()->getHeaderLine('Content-Disposition'));
        $rows = $this->csvRows($csv->response()->getBody());
        $this->assertSame([['Weekly subtotal', '2 receipts', '', '2026-11-02 to 2026-11-08'], ['Weekly subtotal', '2 receipts', '', '2026-11-09 to 2026-11-15']],
            array_map(static fn ($r) => array_slice($r, 0, 4), array_values(array_filter($rows, static fn ($r) => $r[0] === 'Weekly subtotal'))));

        $pdf = $this->asOwner()->get('admin/reports/pdf?type=summary&from=2026-11-01&to=2026-11-30&group=month');
        $this->assertStringContainsString('summary-2026-11-01-to-2026-11-30-by-month.pdf', $pdf->response()->getHeaderLine('Content-Disposition'));
    }

    public function testEveryTabAndGroupingExportsAsPdfAndCsv(): void
    {
        foreach (['sales', 'purchases', 'summary'] as $type) {
            foreach (array_keys(AccountingReports::GROUPS) as $group) {
                $q   = "type={$type}&from=2026-11-01&to=2026-11-30&group={$group}";
                $pdf = $this->asOwner()->get('admin/reports/pdf?' . $q);
                $pdf->assertStatus(200);
                $this->assertStringStartsWith('%PDF', $pdf->response()->getBody(), $q);
                $this->asOwner()->get('admin/reports/csv?' . $q)->assertStatus(200);
            }
        }
    }

    public function testThePeriodSummaryCsvAndPdfCarryProfitAndTheBreakdown(): void
    {
        $rows  = $this->csvRows($this->asOwner()->get('admin/reports/csv?type=summary&from=2026-11-01&to=2026-11-30&group=week')->response()->getBody());
        $lines = array_column(array_filter($rows, static fn ($r) => count($r) === 2), 1, 0);
        $this->assertSame(['1080.00', '40.00', '695.00', '39%'], [$lines['Less: cost of items sold'], $lines['Less: sales with no cost (not counted)'], $lines['Gross profit'], $lines['Margin']]);
        $this->assertContains(["₱600.00 of the cost is estimated (1 item sold before costs were recorded; today's margin is used). Returns are not deducted.", ''], $rows);
        $at = array_search(['Breakdown by week'], $rows, true);
        $this->assertSame(AccountingReports::breakdownColumns('week'), $rows[$at + 1]);
        $this->assertSame(['Nov 16 – 22', '2026-11-16', '2026-11-22', '0', '0.00', '0.00', '0.00', '—'], $rows[$at + 5]);
        $this->assertSame(['Total', '2026-11-01', '2026-11-30', '4', '1815.00', '1080.00', '695.00', '39%'], end($rows));

        $pdf = view('reports/pdf', ['type' => 'summary', 'from' => '2026-11-01', 'to' => '2026-11-30', 'group' => 'week', 'generatedAt' => 'now', 'report' => AccountingReports::summary('2026-11-01', '2026-11-30', 'week')]);
        foreach (['Sales and profit', 'Less: cost of items sold', '₱1,080.00', '₱695.00', '39% margin', "₱600.00 of the cost is estimated (1 item sold before costs were recorded; today&#039;s margin is used). Returns are not deducted.",
            'Breakdown by week', 'Week (Mon – Sun)', 'Net sales (₱)', 'Nov 16 – 22', 'By week'] as $text) {
            $this->assertStringContainsString($text, $pdf);
        }
    }

    // ---------------------------------------------------------------- ₱ once, in the header

    public function testThePesoSignIsInTableHeadersNeverInTableCells(): void
    {
        $pages = [
            'sales'     => ['salesJournal', ['Gross (₱)', 'Discount (₱)', 'Net (₱)', 'Cash (₱)', 'GCash (₱)']],
            'purchases' => ['purchasesJournal', ['Amount (₱)']],
            'summary'   => ['summaryBreakdown', ['Net sales (₱)', 'Cost of items sold (₱)', 'Gross profit (₱)']],
            'inventory' => ['inventoryByCategory', ['Value at cost (₱)', 'Value at selling price (₱)']],
        ];
        foreach ($pages as $type => [$table, $headers]) {
            $x   = $this->html($this->owner("admin/reports?type={$type}&from=2026-11-01&to=2026-11-30&group=week"));
            $ths = array_map(fn ($th) => $this->text($th), iterator_to_array($x->query("//table[@id=\"{$table}\"]/thead//th")));
            foreach ($headers as $h) {
                $this->assertContains($h, $ths, "{$type}: {$h}");
            }
            $cells = $x->query("//table[@id=\"{$table}\"]/tbody//td");
            $this->assertGreaterThan(0, $cells->length);
            foreach ($cells as $td) {
                $this->assertStringNotContainsString('₱', $td->textContent, "{$type}: no ₱ in a cell");
            }
            $nums = $x->query("//table[@id=\"{$table}\"]/tbody//td[contains(@class,\"num\")]");
            $this->assertGreaterThan(0, $nums->length, "{$type}: amounts are right-aligned .num cells");
        }

        $pdf = view('reports/pdf', ['type' => 'sales', 'from' => '2026-11-01', 'to' => '2026-11-30', 'group' => 'week', 'generatedAt' => 'now', 'report' => AccountingReports::salesJournal('2026-11-01', '2026-11-30', 'week')]);
        preg_match_all('/<td[^>]*>(.*?)<\/td>/s', $pdf, $m);
        $this->assertStringNotContainsString('₱', implode('', $m[1]), 'The PDF tables follow the same rule.');
        $this->assertStringContainsString('<th class="num">Gross (₱)</th>', $pdf);
    }

    public function testTheCardTitlesSpellTheDatesOut(): void
    {
        $x = $this->html($this->owner('admin/reports?type=sales&from=2026-11-01&to=2026-11-30'));

        $this->assertSame('Sales Journal · Nov 1, 2026 – Nov 30, 2026', $this->text($x->query('//div[contains(@class,"page-panel")]//p[contains(@class,"rp-period")]')->item(0)));
        $this->assertSame(['2026-11-01', '2026-11-30'], [$x->query('//input[@id="rpFrom"]')->item(0)->getAttribute('value'), $x->query('//input[@id="rpTo"]')->item(0)->getAttribute('value')], 'The native date boxes keep their value format.');
    }

    // ---------------------------------------------------------------- owner only

    public function testOnlyTheOwnerSeesInventoryValueAndProfit(): void
    {
        foreach (['admin/reports?type=inventory', 'admin/reports/pdf?type=inventory', 'admin/reports/csv?type=inventory', 'admin/reports?type=summary&group=week'] as $url) {
            $this->asOwner()->get($url)->assertStatus(200);
            $this->asStaff()->get($url)->assertRedirectTo(site_url('login'));
            $this->withSession([])->get($url)->assertRedirect();
        }
    }
}
