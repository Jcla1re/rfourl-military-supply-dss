<?php

use App\Libraries\DemandProjection;
use App\Libraries\OrderSuggestion;
use App\Libraries\ReorderBoard;
use App\Libraries\TrendReport;
use App\Models\ReorderAlertModel;
use CodeIgniter\I18n\Time;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\ProjectionFixture;
use Tests\Support\ReorderFixture;

/**
 * Order suggestions for the next 3 months (B5): the rules (order now, ordered but maybe not enough, the day-by-day
 * walk, no order needed, no suggestion yet), that "Order now" is exactly Reorder Alerts' Reorder Now (not ordered),
 * the three page layouts, the PDF section and the CSV. The clock is pinned in every test.
 *
 * @internal
 */
final class OrderSuggestionTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use ReorderFixture;
    use ProjectionFixture;

    protected $migrate = false;
    protected $refresh = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startProjectionFixture('2026-12-01 09:00:00');
    }

    protected function tearDown(): void
    {
        $this->stopProjectionFixture();
        parent::tearDown();
    }

    /** One size's inputs: 31 a month in Dec 2026 - Mar 2027 (1 a day in December) unless overridden. */
    private static function in(array $over = []): array
    {
        return $over + [
            'on_hand' => 40, 'rop' => 18, 'qty' => 30, 'lead' => 4, 'board_tab' => null, 'on_order' => 0, 'orders' => [],
            'monthly' => ['2026-12' => 31.0, '2027-01' => 31.0, '2027-02' => 28.0, '2027-03' => 31.0], 'avg_daily' => 1.0,
        ];
    }

    // ---------------------------------------------------------------- the window

    public function testTheWindowIsTodayToTheSameDayThreeMonthsLater(): void
    {
        $this->assertSame('2027-03-01', OrderSuggestion::windowEnd('2026-12-01'));
        $this->assertSame('2027-02-28', OrderSuggestion::windowEnd('2026-11-30'), 'Cut to the month end.');
        $this->assertSame('2027-01-15', OrderSuggestion::windowEnd('2026-10-15'));
    }

    // ---------------------------------------------------------------- the rules (pure)

    public function testReorderNowNotOrderedIsOrderNow(): void
    {
        $s = OrderSuggestion::forItem(self::in(['on_hand' => 5, 'board_tab' => 'order']), '2026-12-01');

        $this->assertSame([OrderSuggestion::ORDER_NOW, 'Order now', '2026-12-01', 30], [$s['status'], $s['label'], $s['date'], $s['qty']]);
        $this->assertSame('5 on hand is at or below the reorder point (18): order 30 now; delivery takes 4 days.', $s['why']);

        $d = OrderSuggestion::forItem(self::in(['on_hand' => 5, 'board_tab' => 'dismissed']), '2026-12-01');
        $this->assertSame(OrderSuggestion::ORDER_NOW, $d['status'], 'Dismissed on Reorder Alerts: still Reorder Now.');
        $this->assertSame('Order now · dismissed in Reorder Alerts', $d['label']);
        $this->assertSame('red', OrderSuggestion::badge($d, '2026-12-01'));
    }

    public function testTheWalkFindsTheOrderByDate(): void
    {
        // 23 on hand, half a piece a day in December: 23 - 0.5 x 10 = 18 on Dec 10.
        $s = OrderSuggestion::forItem(self::in(['on_hand' => 23, 'monthly' => ['2026-12' => 15.5, '2027-01' => 0.0, '2027-02' => 0.0, '2027-03' => 0.0]]), '2026-12-01');

        $this->assertSame([OrderSuggestion::ORDER_BY, 'Order by Dec 10', '2026-12-10', 30], [$s['status'], $s['label'], $s['date'], $s['qty']]);
        $this->assertSame('23 on hand falls to 18 (reorder point) by Dec 10; delivery takes 4 days.', $s['why']);
        $this->assertSame('projection', $s['basis']);
    }

    public function testAnOpenOrderCountsAndALateOneIsFlagged(): void
    {
        $orders = [['label' => 'PO-2026-0005', 'expected' => '2026-11-13']];
        $s      = OrderSuggestion::forItem(self::in(['on_hand' => 1, 'on_order' => 50, 'orders' => $orders, 'rop' => 25, 'board_tab' => 'ordered',
            'monthly' => ['2026-12' => 0.0, '2027-01' => 0.0, '2027-02' => 0.0, '2027-03' => 0.0]]), '2026-12-03');

        $this->assertSame([OrderSuggestion::NONE_NEEDED, 'No order needed'], [$s['status'], $s['label']]);
        $this->assertSame('1 on hand + 50 on order (PO-2026-0005, late since Nov 13) cover the projected 0 sold through Mar 3, 2027.', $s['why']);
        $this->assertSame('2026-11-13', $s['late_since']);

        $onTime = OrderSuggestion::forItem(self::in(['on_hand' => 1, 'on_order' => 50, 'orders' => [['label' => 'PO-1', 'expected' => '2026-12-05']], 'rop' => 25]), '2026-12-03');
        $this->assertNull($onTime['late_since']);
    }

    public function testOrderedButNotEnough(): void
    {
        $s = OrderSuggestion::forItem(self::in(['on_hand' => 2, 'on_order' => 5, 'orders' => [['label' => 'PO-9', 'expected' => null]], 'rop' => 10, 'board_tab' => 'ordered']), '2026-12-01');

        $this->assertSame([OrderSuggestion::ORDERED_SHORT, 'Ordered — may not be enough', null], [$s['status'], $s['label'], $s['date']]);
        $this->assertSame('2 on hand + 5 on order (PO-9) is still at or below the reorder point (10); the order may not be enough.', $s['why']);
        $this->assertSame('amber', OrderSuggestion::badge($s, '2026-12-01'));
    }

    public function testSeveralOrdersInThreeMonths(): void
    {
        // 2 a day, order 30 each time: 40 -> 18 on Dec 11, then every 15 days.
        $s = OrderSuggestion::forItem(self::in(['monthly' => ['2026-12' => 62.0, '2027-01' => 62.0, '2027-02' => 56.0, '2027-03' => 62.0]]), '2026-12-01');

        $this->assertSame(['2026-12-11', '2026-12-26', '2027-01-10'], array_slice(array_column($s['suggested'], 'date'), 0, 3));
        $this->assertGreaterThan(3, count($s['suggested']));
        $this->assertStringContainsString('Then order 30 again by Dec 26.', $s['why']);
    }

    public function testNoDssResultIsRunTheDss(): void
    {
        foreach ([['has_dss' => false], ['has_dss' => false, 'rop' => 0], ['qty' => null], ['qty' => 0]] as $over) {
            $s = OrderSuggestion::forItem(self::in($over), '2026-12-01');
            $this->assertSame([OrderSuggestion::NO_SUGGESTION, 'No suggestion yet — run the DSS'], [$s['status'], $s['label']], json_encode($over));
            $this->assertSame('grey', OrderSuggestion::badge($s, '2026-12-01'));
        }
        $this->assertSame('No DSS result for this item yet. Run the DSS (Settings › DSS Parameters).', OrderSuggestion::forItem(self::in(['has_dss' => false]), '2026-12-01')['why']);
    }

    public function testADssResultWithoutAReorderPointSaysNoSalesInTheWindow(): void
    {
        $s = OrderSuggestion::forItem(self::in(['rop' => 0, 'lookback' => 730]), '2026-12-01');

        $this->assertSame([OrderSuggestion::NO_ROP, 'No reorder point — no sales in the DSS window (last 730 days)'], [$s['status'], $s['label']]);
        $this->assertSame('The latest DSS run found no sales of this item in its window (last 730 days), so it has no reorder point.', $s['why']);
        $this->assertSame('grey', OrderSuggestion::badge($s, '2026-12-01'));
        $this->assertSame('No reorder point — no sales in the DSS window (last 90 days)', OrderSuggestion::forItem(self::in(['rop' => 0, 'lookback' => 90]), '2026-12-01')['label']);
    }

    public function testWithoutProjectionHistoryItUsesTheAverageDailyDemand(): void
    {
        $s = OrderSuggestion::forItem(self::in(['on_hand' => 23, 'monthly' => ['2026-12' => null, '2027-01' => null, '2027-02' => null, '2027-03' => null], 'avg_daily' => 0.5]), '2026-12-01');

        $this->assertSame(['2026-12-10', 'average'], [$s['date'], $s['basis']]);
        $this->assertStringEndsWith('Based on average daily demand (no monthly history yet).', $s['why']);

        $none = OrderSuggestion::forItem(self::in(['monthly' => ['2026-12' => null], 'avg_daily' => null]), '2026-12-01');
        $this->assertSame(OrderSuggestion::NO_SUGGESTION, $none['status']);
    }

    public function testTheWindowEndIsIncludedAndNothingAfterIt(): void
    {
        // 1 a day from 19 above the ROP: day 91 would cross (after Mar 1); Dec 1 - Mar 1 is 91 days with Dec 1 included.
        $flat = ['2026-12' => 31.0, '2027-01' => 31.0, '2027-02' => 28.0, '2027-03' => 31.0];
        $at   = OrderSuggestion::forItem(self::in(['on_hand' => 18 + 91, 'monthly' => $flat]), '2026-12-01');
        $this->assertSame('2027-03-01', $at['date'], 'Crossing on the last day of the window.');

        $after = OrderSuggestion::forItem(self::in(['on_hand' => 18 + 92, 'monthly' => $flat]), '2026-12-01');
        $this->assertSame(OrderSuggestion::NONE_NEEDED, $after['status']);
        $this->assertStringContainsString('cover', $after['why']);
        $this->assertStringEndsWith('through Mar 1, 2027.', $after['why']);
    }

    public function testTheLaterColumnCountsOrderByDates(): void
    {
        $row = static fn (string $name, string $status, ?string $date, ?string $tab = null): array => ['name' => $name, 'status' => $status, 'date' => $date, 'board_tab' => $tab];
        $sum = OrderSuggestion::supplierSummary([
            $row('A', OrderSuggestion::ORDER_NOW, '2026-12-01', 'order'), $row('B', OrderSuggestion::ORDER_NOW, '2026-12-01', 'dismissed'),
            $row('C', OrderSuggestion::ORDER_BY, '2027-01-03'), $row('D', OrderSuggestion::ORDER_BY, '2027-02-03'), $row('E', OrderSuggestion::NONE_NEEDED, null),
        ], '2026-12-01');

        $this->assertSame([1, 1, 2], [$sum['now'], $sum['dismissed'], $sum['later']]);
    }

    public function testBadgesAndTheSupplierSummary(): void
    {
        $today = '2026-12-01';
        $this->assertSame('amber', OrderSuggestion::badge(['status' => OrderSuggestion::ORDER_BY, 'date' => '2026-12-15'], $today));
        $this->assertSame('green', OrderSuggestion::badge(['status' => OrderSuggestion::ORDER_BY, 'date' => '2026-12-16'], $today));
        $this->assertSame('red', OrderSuggestion::badge(['status' => OrderSuggestion::ORDER_NOW, 'date' => $today], $today));

        $row = static fn (string $name, string $status, ?string $date): array => ['name' => $name, 'status' => $status, 'date' => $date];
        $sum = OrderSuggestion::supplierSummary([
            $row('A', OrderSuggestion::ORDER_BY, '2026-12-20'), $row('B', OrderSuggestion::ORDER_BY, '2027-01-03'),
            $row('C', OrderSuggestion::ORDER_BY, '2027-01-04'), $row('D', OrderSuggestion::NONE_NEEDED, null),
            $row('E', OrderSuggestion::ORDERED_SHORT, null),
        ], $today);
        $this->assertSame(['2026-12-20', 'Order by Dec 20', 'green', 3, 1, 1], [$sum['next'], $sum['label'], $sum['badge'], $sum['needing'], $sum['warnings'], $sum['no_order']]);
        $this->assertSame(['B'], array_column($sum['add_items'], 'name'), 'Due within 14 days after Dec 20 (Jan 3), not Jan 4.');
    }

    // ---------------------------------------------------------------- the database: the same as Reorder Alerts

    /** Sizes covering every Reorder Alerts case. */
    private function boardFixture(): void
    {
        $this->addSize('A', 'Alpha', 'S', 2, 5);                                              // Reorder Now, no alert yet
        $this->addSize('B', 'Bravo', 'M', 1, 4);
        $this->alertFor('B', 'Active', ['recommended_eoq' => 30]);                           // its alert's qty (30, not the run's 12)
        $this->addSize('C', 'Charlie', null, 0, 6);
        $this->alertFor('C', 'Dismissed', ['hidden_until_recovered' => 1]);                  // Dismissed tab
        $this->addSize('D', 'Delta', null, 2, 5);
        $this->openOrder('SO-0001', ['D'], '2026-11-20');                                     // Ordered tab, 2 + 12 > 5, late
        $this->addSize('E', 'Echo', null, 1, 20);
        $this->openOrder('SO-0002', ['E'], '2026-12-20', 'Shipped');                          // Ordered tab, 1 + 12 <= 20
        $this->addSize('F', 'Foxtrot', null, 50, 5);                                          // In stock
        $this->addSize('G', 'Golf', null, 0, 0);                                              // Out of stock, no ROP (DSS ran: no sales)
        $this->db->table('products')->insert(['item_id' => 'K', 'item_name' => 'Kilo', 'category' => 'Clothes', 'supplier_id' => 'SUP-001', 'current_stock' => 4, 'manual_rop_warning' => null, 'is_active' => 1]); // new: no DSS result
        $this->addSize('H', 'Hotel', null, 0, 5, ['is_active' => 0]);                         // archived
        $this->addSize('I', 'India', null, 3, 3, ['supplier_id' => 'SUP-002']);              // Reorder Now (at the ROP)
        $this->db->table('stock_order')->insert(['so_id' => 'SO-0003', 'supplier_id' => 'SUP-001', 'status' => 'Delivered', 'order_date' => '2026-11-01']);
        $this->db->table('so_item')->insert(['so_id' => 'SO-0003', 'item_id' => 'F', 'order_quantity' => 99, 'unit_price' => 1]); // delivered: not on order
        $this->db->table('pdss_computation')->update(['avg_daily_demand' => 0]); // what dss:run saves for no sales in its window
    }

    public function testOrderNowIsExactlyReorderAlertsReorderNowForEveryActiveItem(): void
    {
        $this->boardFixture();
        $orders = OrderSuggestion::build(['type' => 'all', 'id' => null]);
        $byId   = array_column($orders['rows'], null, 'item_id');

        $board    = (new ReorderAlertModel())->reorderNowBoard();
        $expected = array_column(array_filter($board, static fn ($s) => in_array($s['tab'], ['order', 'dismissed'], true)), 'item_id');
        $orderNow = array_keys(array_filter($byId, static fn ($r) => $r['status'] === OrderSuggestion::ORDER_NOW));
        sort($expected);
        sort($orderNow);
        $this->assertSame(['A', 'B', 'C', 'I'], $orderNow);
        $this->assertSame($expected, $orderNow, 'The same sizes as Reorder Alerts (To order + Dismissed).');
        $this->assertArrayNotHasKey('H', $byId, 'Archived sizes are left out.');

        // The same quantity as Reorder Alerts shows (after its own sync raised the missing alerts).
        $boardData = ReorderBoard::build([], null);
        $rows      = array_merge($boardData['tabs']['order'], $boardData['tabs']['dismissed']);
        $after     = array_column(OrderSuggestion::build(['type' => 'all', 'id' => null])['rows'], null, 'item_id');
        foreach ($rows as $r) {
            $this->assertSame((int) $r['recommended_eoq'], $after[$r['item_id']]['qty'], $r['item_id']);
        }
        $this->assertSame(30, $after['B']['qty']);
        $this->assertSame(12, $after['A']['qty']);

        // The rest.
        $this->assertSame(OrderSuggestion::ORDERED_SHORT, $byId['E']['status']);
        $this->assertSame(12, $byId['E']['on_order']);
        $this->assertNotSame(OrderSuggestion::ORDER_NOW, $byId['D']['status']);
        $this->assertSame('2026-11-20', $byId['D']['late_since']);
        $this->assertSame(0, $byId['F']['on_order'], 'A delivered order is not on order.');
        $this->assertSame(OrderSuggestion::NO_ROP, $byId['G']['status']);
        $this->assertSame('No reorder point — no sales in the DSS window (last 730 days)', $byId['G']['label'], 'N = dss_parameters.demand_lookback_days.');
        $this->assertSame(OrderSuggestion::NO_SUGGESTION, $byId['K']['status']);
        $this->assertSame(OrderSuggestion::DISMISSED_LABEL, $byId['C']['label']);
        $this->assertSame('Order now', $byId['A']['label']);
        $this->assertSame(7, $byId['A']['lead'], "Lead time: the main supplier's delivery time.");
    }

    public function testShippedQuantityCountsWhenTheSupplierSetIt(): void
    {
        $this->addSize('D', 'Delta', null, 2, 5);
        $this->openOrder('SO-0001', ['D'], '2026-12-20', 'Shipped');
        $this->db->table('so_item')->where('so_id', 'SO-0001')->update(['shipped_quantity' => 8]);

        $row = OrderSuggestion::build(['type' => 'item', 'id' => 'D'])['rows'][0];
        $this->assertSame(8, $row['on_order']);
        $this->assertSame('SO-0001', $row['orders'][0]['label']);
    }

    public function testTheLeadTimeIsTheMainSuppliers(): void
    {
        $this->db->table('suppliers')->where('supplier_id', 'SUP-002')->update(['lead_time_days' => 12]);
        $this->addSize('I', 'India', null, 3, 3, ['supplier_id' => 'SUP-002']);
        $this->addSize('J', 'Juliet', null, 3, 3, ['supplier_id' => null]);

        $rows = array_column(OrderSuggestion::build(['type' => 'all', 'id' => null])['rows'], null, 'item_id');
        $this->assertSame(12, $rows['I']['lead']);
        $this->assertSame(OrderSuggestion::DEFAULT_LEAD_TIME, $rows['J']['lead'], 'No main supplier: 7 days, like dss:run.');
        $this->assertSame('No main supplier', $rows['J']['supplier_name']);
    }

    public function testItUsesAFixedNumberOfQueries(): void
    {
        $this->boardFixture();
        $queries = 0;
        $listener = static function () use (&$queries) { $queries++; };
        \CodeIgniter\Events\Events::on('DBQuery', $listener);
        OrderSuggestion::build(['type' => 'all', 'id' => null]);
        $few = $queries;

        foreach (range(1, 30) as $i) {
            $this->addSize("Z{$i}", "Zulu {$i}", null, 1, 5);
        }
        $queries = 0;
        OrderSuggestion::build(['type' => 'all', 'id' => null]);
        \CodeIgniter\Events\Events::removeListener('DBQuery', $listener);

        $this->assertLessThanOrEqual($few + 2, $queries, '30 more sizes: no query per size.');
    }

    // ---------------------------------------------------------------- the page

    private function page(string $query): \DOMXPath
    {
        return $this->html((string) $this->asOwner()->get('admin/trend-analysis?' . $query)->response()->getBody());
    }

    public function testAllItemsShowsOneRowPerSupplier(): void
    {
        $this->boardFixture();
        $x    = $this->page('tab=projection');
        $rows = $x->query('//table[@id="projSupplierTable"]/tbody/tr');

        $this->assertSame(2, $rows->length);
        $this->assertSame('SUP-002', $rows->item(0)->getAttribute('data-supplier'), 'Order now first; ties by name (Quiapo, then Tactical).');
        $this->assertStringContainsString('Order now', $rows->item(0)->textContent);
        $this->assertStringContainsString('tab=projection&supplier=SUP-001', $x->query('//tr[@data-supplier="SUP-001"]//a')->item(0)->getAttribute('href'));
        $this->assertStringContainsString('Order suggestions — next 3 months · Dec 1, 2026 – Mar 1, 2027', $x->query('//*[@id="projSuppliersCard"]/h6')->item(0)->textContent);
        $this->assertStringContainsString('"Order now" = the same items as Reorder Alerts › Reorder Now.', $x->query('//*[@id="projSuppliersCard"]')->item(0)->textContent);
        $this->assertNotNull($x->query('//*[@id="projSuppliersCard"]//*[@id="projRest"]')->item(0), 'All items: the same three lines under the table.');

        // Two count columns and a footer row; the Order now total = Reorder Alerts' To order count.
        $heads = array_map(static fn ($th) => trim($th->textContent), iterator_to_array($x->query('//table[@id="projSupplierTable"]/thead//th')));
        $this->assertSame(['Supplier', 'Next order by', 'Order now', 'Later in the next 3 months', ''], $heads);
        $this->assertSame('2 · 1 dismissed', trim(preg_replace('/\s+/', ' ', $x->query('//tr[@data-supplier="SUP-001"]/td[@data-col="now"]')->item(0)->textContent)), 'A and B; C is dismissed.');
        $this->assertSame('1', trim($x->query('//tr[@data-supplier="SUP-002"]/td[@data-col="now"]')->item(0)->textContent));
        $toOrder = count(array_filter((new ReorderAlertModel())->reorderNowBoard(), static fn ($size) => $size['tab'] === 'order'));
        $this->assertSame(3, $toOrder);
        $this->assertSame((string) $toOrder, trim($x->query('//tr[@id="projSupplierTotals"]/th[@data-col="now"]')->item(0)->textContent));
        $this->assertSame('0', trim($x->query('//tr[@id="projSupplierTotals"]/th[@data-col="later"]')->item(0)->textContent));
        $this->assertSame('1 item: no reorder point — no sales in the DSS window (last 730 days).', trim($x->query('//*[@id="projSuppliersCard"]//*[@id="projNoRop"]')->item(0)->textContent));
        $this->assertSame('1 item: no suggestion yet — run the DSS.', trim($x->query('//*[@id="projSuppliersCard"]//*[@id="projNoSuggestion"]')->item(0)->textContent));
    }

    public function testASupplierShowsItsCardsItemsAndTheCreatePoLink(): void
    {
        $this->boardFixture();
        $x = $this->page('tab=projection&supplier=SUP-001');

        $this->assertSame(3, $x->query('//*[@id="projSupplierCards"]/div')->length);
        $items = array_map(static fn ($tr) => $tr->getAttribute('data-item'), iterator_to_array($x->query('//table[@id="projItemTable"]/tbody/tr')));
        $this->assertSame(['A', 'B', 'C'], array_slice($items, 0, 3), 'Order now first, by name.');
        $this->assertContains('E', $items, 'The "may not be enough" warning is listed.');
        $this->assertNotContains('F', $items, 'Nothing to order: only counted.');
        $this->assertSame('2 items: no order needed.', trim($x->query('//*[@id="projRest"]')->item(0)->textContent), 'D (on order, covered) and F.');
        $this->assertSame('1 item: no reorder point — no sales in the DSS window (last 730 days).', trim($x->query('//*[@id="projNoRop"]')->item(0)->textContent));
        $this->assertSame('1 item: no suggestion yet — run the DSS.', trim($x->query('//*[@id="projNoSuggestion"]')->item(0)->textContent));
        $this->assertStringContainsString('Order now · dismissed in Reorder Alerts', $x->query('//table[@id="projItemTable"]//tr[@data-item="C"]')->item(0)->textContent);
        $this->assertStringNotContainsString('dismissed', $x->query('//table[@id="projItemTable"]//tr[@data-item="A"]')->item(0)->textContent);
        $this->assertStringEndsWith('admin/procurement-report/po/SUP-001', $x->query('//a[@id="projCreatePo"]')->item(0)->getAttribute('href'));
        $this->assertSame("Open 'Create PO' for this supplier ›", trim($x->query('//a[@id="projCreatePo"]')->item(0)->textContent));
    }

    public function testAnItemShowsItsCardsAndWhatThisMeans(): void
    {
        $this->addSize('P-1', 'Pants', 'S', 23, 18);
        foreach ([2023, 2024, 2025] as $y) {
            foreach (range(1, 12) as $m) {
                $this->sell(sprintf('%d-%02d-%s 10:00:00', $y, $m, $m === 1 && $y === 2023 ? '01' : '15'), 'P-1', $m === 12 ? 15 : ($m === 7 ? 90 : 1));
            }
        }
        $this->sell('2025-12-31 18:00:00', 'P-1', 0);

        $x = $this->page('tab=projection&item=P-1');
        $this->assertSame(3, $x->query('//*[@id="projItemCards"]/div')->length);
        $why = trim($x->query('//*[@id="projItemWhy"]')->item(0)->textContent);
        $this->assertStringStartsWith('23 on hand falls to 18 (reorder point) by Dec 11; delivery takes 7 days.', $why, '15 in December: about 0.48 a day.');
        $means = $x->query('//*[@id="projMeans"]//li');
        $this->assertSame(3, $means->length);
        $this->assertStringStartsWith('Busiest month ahead: July 2027, about 90 sold', trim($means->item(0)->textContent));
        $this->assertStringContainsString('Delivery time', $x->query('//*[@id="projItemCards"]')->item(0)->textContent);
    }

    // ---------------------------------------------------------------- "today" is the app timezone's

    public function testTodayIsManilasDateOnThePageThePdfAndTheCsv(): void
    {
        $this->boardFixture();
        $phpZone = date_default_timezone_get();
        date_default_timezone_set('UTC');                  // PHP's own default says Dec 2…
        Time::setTestNow('2026-12-02 23:30:00', 'UTC');    // …23:30 UTC = Dec 3, 07:30 in Manila
        try {
            $this->assertSame('Asia/Manila', config('App')->appTimezone);
            $this->assertSame('2026-12-03', \App\Libraries\RealSales::today());

            $page = $this->page('tab=projection');
            $this->assertStringContainsString('Dec 3, 2026 – Mar 3, 2027', $page->query('//*[@id="projSuppliersCard"]/h6')->item(0)->textContent);

            $csv = $this->asOwner()->get('admin/trend-analysis/projection/csv');
            $this->assertStringContainsString('sales-demand-trends-projection-all-2026-12-03.csv', $csv->response()->getHeaderLine('Content-Disposition'));
            $this->assertStringContainsString(',"Order now",2026-12-03,', (string) $csv->response()->getBody(), 'Order now = Manila today.');

            // The PDF: what its view is given.
            $views = new class (config('View'), APPPATH . 'Views/', service('locator'), CI_DEBUG, service('logger')) extends \CodeIgniter\View\View {
                public array $captured = [];

                public function render(string $view, ?array $options = null, ?bool $saveData = null): string
                {
                    $this->captured[$view] = array_merge($this->captured[$view] ?? [], $this->getData());

                    return parent::render($view, $options, $saveData);
                }
            };
            \Config\Services::injectMock('renderer', $views);
            $this->asOwner()->get('admin/trend-analysis/pdf')->assertStatus(200);
            $pdf = $views->captured['admin/trend_analysis_pdf'];
            $this->assertSame('2026-12-03', $pdf['orders']['today']);
            $this->assertSame('2026-12-03', $pdf['projection']['today']);
            $this->assertSame('Order suggestions — next 3 months · Dec 3, 2026 – Mar 3, 2027', $pdf['report']['projection']['suggestions']['title']);
        } finally {
            \Config\Services::resetSingle('renderer');
            date_default_timezone_set($phpZone);
        }
    }

    public function testAnItemWithAlmostNoSalesSaysVeryFewInsteadOfABusiestMonth(): void
    {
        // Whole years 2023-2025 (another item sells every month), so every month averages 3 complete years.
        foreach ([2023, 2024, 2025] as $y) {
            foreach (range(1, 12) as $m) {
                $this->sell(sprintf('%d-%02d-%s 10:00:00', $y, $m, $m === 1 && $y === 2023 ? '01' : '15'), 'FILL', 1);
            }
        }
        $this->sell('2025-12-31 18:00:00', 'FILL', 0);
        $this->addSize('BUSY', 'Busy belt', null, 30, 5);
        $this->sell('2025-07-15 09:00:00', 'BUSY', 2);   // July: (2 + 0 + 0) / 3 = 0.67, rounds to 1
        $this->addSize('FEW', 'Few belt', null, 30, 5);
        $this->sell('2024-03-15 09:00:00', 'FEW', 1);    // March: (0 + 1 + 0) / 3 = 0.33, every month under 0.5

        $means = fn (string $item): string => trim($this->page('tab=projection&item=' . $item)->query('//li[@id="projBusiest"]')->item(0)->textContent);

        $this->assertSame('Busiest month ahead: July 2027, about 1 sold (past years 0–2).', $means('BUSY'));
        $p = DemandProjection::build(['type' => 'item', 'id' => 'FEW', 'label' => 'Few belt']);
        $this->assertEqualsWithDelta(0.33, $p['months'][2]['projection'], 0.01, 'March 2027.');
        $this->assertNull($p['busiest']);
        $this->assertTrue($p['veryFew']);
        $this->assertSame('Very few sales expected in the next 12 months (under 1 a month).', $means('FEW'));
    }

    // ---------------------------------------------------------------- exports

    public function testTheCsvHasOneRowPerSizeAndIsInjectionSafe(): void
    {
        $this->boardFixture();
        $this->db->table('products')->where('item_id', 'A')->update(['item_name' => '=HYPERLINK("x")', 'product_code' => '@A']);

        $result = $this->asOwner()->get('admin/trend-analysis/projection/csv?supplier=SUP-001');
        $result->assertStatus(200);
        $this->assertStringContainsString('attachment; filename="sales-demand-trends-projection-SUP-001-2026-12-01.csv"', $result->response()->getHeaderLine('Content-Disposition'));

        $lines = array_map('str_getcsv', array_filter(explode("\n", (string) $result->response()->getBody())));
        $this->assertSame(OrderSuggestion::CSV_HEADER, $lines[0]);
        $this->assertSame(['item code', 'item name', 'size', 'supplier', 'status', 'order_by', 'qty', 'on_hand', 'on_order', 'open_orders', 'reorder_point', 'why'], $lines[0]);
        $byCode = array_column(array_slice($lines, 1), null, 0);
        $this->assertArrayHasKey("'@A", $byCode, 'Text cells starting with = + - @ get a quote.');
        $this->assertSame("'=HYPERLINK(\"x\")", $byCode["'@A"][1]);
        $this->assertSame(['Order now', '2026-12-01', '12', '2'], [$byCode["'@A"][4], $byCode["'@A"][5], $byCode["'@A"][6], $byCode["'@A"][7]]);
        $this->assertCount(8, array_slice($lines, 1), 'SUP-001: A to G and K (H is archived, I is SUP-002).');

        $all = $this->asOwner()->get('admin/trend-analysis/projection/csv');
        $this->assertStringContainsString('sales-demand-trends-projection-all-2026-12-01.csv', $all->response()->getHeaderLine('Content-Disposition'));
        $item = $this->asOwner()->get('admin/trend-analysis/projection/csv?item=B');
        $this->assertStringContainsString('sales-demand-trends-projection-B-2026-12-01.csv', $item->response()->getHeaderLine('Content-Disposition'));
    }

    public function testThePdfSectionHasTheRollingTitleTheChartAndTheSuggestions(): void
    {
        $this->boardFixture();
        foreach ([2024, 2025] as $y) {
            foreach (range(1, 12) as $m) {
                $this->sell(sprintf('%d-%02d-%s 10:00:00', $y, $m, $m === 1 && $y === 2024 ? '01' : '15'), 'A', 3);
            }
        }
        $this->sell('2025-12-31 18:00:00', 'A', 0);
        $projection = DemandProjection::build(['type' => 'supplier', 'id' => 'SUP-001', 'label' => 'Tactical Gear Inc']);
        $orders     = OrderSuggestion::build(['type' => 'supplier', 'id' => 'SUP-001']);
        $section    = TrendReport::build($this->pdfData($projection, $orders))['projection'];

        $this->assertSame('Projected items sold per month · Tactical Gear Inc · Jan 2027 – Dec 2027 (next 12 months)', $section['title']);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $section['chart']);
        $svg = base64_decode(substr($section['chart'], strlen('data:image/svg+xml;base64,')));
        $this->assertStringContainsString('Same month last year', $svg);
        $this->assertSame('items', $section['suggestions']['kind']);
        $this->assertSame(['Alpha (S)', 'Bravo (M)', 'Charlie'], array_slice(array_column($section['suggestions']['rows'], 'item'), 0, 3));
        $this->assertSame(['month' => 'January 2027', 'proj' => '3', 'range' => '3 – 3', 'last_year' => '—', 'years' => '2024, 2025'], $section['rows'][0]);

        $html = view('admin/trend_analysis_pdf', $this->pdfData($projection, $orders) + ['report' => TrendReport::build($this->pdfData($projection, $orders))]);
        $this->assertStringContainsString('Order suggestions — next 3 months · Dec 1, 2026 – Mar 1, 2027', $html);
        $this->assertStringNotContainsString('Peak months', $html);
        $this->assertStringNotContainsString('Suggested stock', $html);

        $all = TrendReport::build($this->pdfData(DemandProjection::build(), OrderSuggestion::build(['type' => 'all', 'id' => null])))['projection'];
        $this->assertSame('suppliers', $all['suggestions']['kind']);
        $this->assertSame(['2 items: no order needed.', '1 items: no reorder point — no sales in the DSS window (last 730 days).', '1 items: no suggestion yet — run the DSS.'], $all['suggestions']['rest']);
    }

    public function testThePdfStillRendersEndToEnd(): void
    {
        $this->boardFixture();
        foreach (['', '?supplier=SUP-001', '?item=A'] as $q) {
            $result = $this->asOwner()->get('admin/trend-analysis/pdf' . $q);
            $result->assertStatus(200);
            $this->assertStringStartsWith('%PDF', $result->response()->getBody());
        }
    }

    private function pdfData(array $projection, array $orders): array
    {
        return [
            'selectedYear' => 2026, 'selectedItem' => null, 'itemLabel' => null, 'generatedAt' => 'Dec 1, 2026 9:00 AM',
            'lastSaleAt' => '2025-12-31 18:00:00', 'dssRunAt' => '2026-11-01 10:00:00',
            'annualLabels' => DemandProjection::MONTH_SHORT,
            'annualData' => array_fill(0, 12, 0), 'annualDataPrev' => array_fill(0, 12, 0), 'monthsSoFar' => 12,
            'unitsYtd' => 0, 'unitsPrev' => 0, 'changePct' => null, 'periodEnd' => '2026-12-01',
            'periodLabel' => 'Jan 1 – Dec 1, 2026', 'prevPeriodLabel' => 'Jan 1 – Dec 1, 2025',
            'bestMonth' => null, 'topItem' => null,
            'weeks12' => array_map(static fn ($i) => ['label' => "Week {$i}", 'short' => "W{$i}", 'units' => 0], range(1, 12)),
            'topSellers' => [], 'abcClassCounts' => ['A' => 0, 'B' => 0, 'C' => 0], 'abcClassTotals' => ['A' => 0.0, 'B' => 0.0, 'C' => 0.0], 'abcUnclassified' => 0,
            'abcByClass' => ['A' => [], 'B' => [], 'C' => []], 'variabilityAll' => [],
            'projection' => $projection, 'orders' => $orders,
        ];
    }
}
