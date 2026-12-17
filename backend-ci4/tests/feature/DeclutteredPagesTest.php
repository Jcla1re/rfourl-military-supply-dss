<?php

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;
use Tests\Support\ReorderFixture;

/**
 * The decluttered Owner and Staff pages (view-only changes): the Owner dashboard keeps the banner, four
 * stat cards and the "Sales, last 7 days" chart; Items by Category and Top Sellers moved to Trend Analysis > Products;
 * Trend Analysis has ?tab= tabs; Inventory shows six columns with the rest in an expandable row; the
 * Procurement Report is tested in ProcurementReportTest; the Staff dashboard has the Owner's reorder
 * banner (View Reorder Alerts), three linked cards and two panels (Today's Sales, Items to Reorder) of
 * three rows and a "View all" link. Runs on the in-memory 'tests' database.
 *
 * @internal
 */
final class DeclutteredPagesTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use ReorderFixture;

    protected $migrate = false;
    protected $refresh = false;

    private string $originalPrefix = '';

    protected function setUp(): void
    {
        parent::setUp();
        // The dashboards and Trend Analysis run raw SQL ("FROM sales_transaction") with no table prefix.
        $this->originalPrefix = $this->db->DBPrefix;
        $this->db->setPrefix('');
        $this->setUpReorderFixture();
        Services::resetSingle('renderer');

        $forge = \Config\Database::forge();
        foreach (['sales_transaction', 'sales_item', 'inventory_log', 'app_settings'] as $t) {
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
        $make('inventory_log', ['log_id' => ['type' => 'INTEGER', 'auto_increment' => true], 'item_id' => $str, 'user_id' => $int, 'log_type' => $str, 'quantity_changed' => $int, 'stock_after_change' => $int, 'reference_so_id' => $str, 'notes' => $str, 'timestamp' => $when], 'log_id');
        $make('app_settings', ['key' => $str, 'value' => $str], 'key');
        // MySQL's DATE_FORMAT / YEAR, which the dashboards and Trend Analysis use, for SQLite.
        $this->db->connID->createFunction('DATE_FORMAT', static fn ($date, $format) => $format === '%Y-%m' ? substr((string) $date, 0, 7) : (string) $date);
        $this->db->connID->createFunction('YEAR', static fn ($date) => (int) substr((string) $date, 0, 4));
        $this->db->connID->createFunction('MONTH', static fn ($date) => (int) substr((string) $date, 5, 2));

        $this->addSize('P-S', 'Pants', 'S', 1, 3, ['selling_price' => 350, 'product_code' => '0111', 'supplier_id' => 'SUP-001']);
        $this->addSize('P-M', 'Pants', 'M', 9, 3, ['selling_price' => 350, 'product_code' => '0111']);
        $this->addSize('W-1', 'Whistle', null, 20, 3, ['category' => 'Accessories', 'selling_price' => 90]);
        $this->alertFor('P-S');
    }

    protected function tearDown(): void
    {
        $forge = \Config\Database::forge();
        foreach (['sales_transaction', 'sales_item', 'inventory_log', 'app_settings'] as $t) {
            $forge->dropTable($t, true);
        }
        $this->tearDownReorderFixture();
        $this->db->setPrefix($this->originalPrefix);
        parent::tearDown();
    }

    private function html(string $html): \DOMXPath
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);

        return new \DOMXPath($dom);
    }

    private function owner(string $url): string
    {
        return (string) $this->asOwner()->get($url)->response()->getBody();
    }

    private function staff(string $url): string
    {
        return (string) $this->asStaff()->get($url)->response()->getBody();
    }

    /** A completed sale of one Whistle, $minutesAgo minutes ago. */
    private function sale(int $n, int $minutesAgo = 5): void
    {
        $this->db->table('sales_transaction')->insert(['receipt_no' => (string) (1000 + $n), 'user_id' => $this->staffId, 'sale_date' => date('Y-m-d H:i:s', strtotime("-{$minutesAgo} minutes")), 'payment_method' => 'Cash', 'cash_amount' => 90, 'subtotal' => 90, 'total_amount' => 90]);
        $this->db->table('sales_item')->insert(['sales_id' => (int) $this->db->insertID(), 'item_id' => 'W-1', 'quantity_sold' => 1, 'selling_price' => 90]);
    }

    // ---------------------------------------------------------------- Owner dashboard

    /**
     * The dashboard view with the controller's data. (The controller's weekly-recalculation check uses MySQL's
     * NOW() - INTERVAL, which the SQLite test database can't run, so the view is rendered with its data directly.)
     */
    private function dashboard(array $override = []): string
    {
        $_SESSION = ['isLoggedIn' => true, 'role' => 'Admin', 'user_id' => $this->ownerId, 'username' => 'owner1', 'full_name' => 'Owner One', 'last_activity' => time()];

        return view('admin/dashboard', $override + [
            'title' => 'Dashboard', 'pageTitle' => 'Dashboard', 'active' => 'dashboard', 'totalStock' => 30,
            'reorderSummary' => ['needs' => 1, 'on_order' => 0, 'out_of_stock' => 0, 'at_reorder_point' => 1], 'salesToday' => 180, 'salesYesterday' => 90,
            'monthTotal' => 900, 'monthPill' => \App\Libraries\DashboardStats::vsLastMonth(900, 600, 'Nov 1–13'), 'monthRange' => 'Dec 1–13 vs Nov 1–13', 'monthFrom' => '2026-12-01', 'monthTo' => '2026-12-13',
            'weekLabels' => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun · today'], 'weekData' => [0, 0, 0, 0, 0, 90, 90], 'lastWeekData' => [0, 0, 0, 0, 0, 0, 0],
            'weekDates' => [], 'lastWeekDates' => [], 'weekDays' => [], 'weekRange' => 'Dec 7–13', 'lastWeekRange' => 'Nov 30 – Dec 6',
            'seasonLabels' => ['Clothes'], 'seasonData' => [2], 'topProducts' => [['item_name' => 'Whistle', 'units_sold' => 4]],
        ]);
    }

    public function testTheOwnerDashboardKeepsTheBannerFourStatCardsAndTheSalesChart(): void
    {
        $html = $this->dashboard();
        $x    = $this->html($html);

        $this->assertStringContainsString('1 item needs reordering', $html, 'The alert banner.');
        $this->assertSame(4, $x->query('//*[contains(concat(" ",@class," ")," dash-stat ")]')->length, 'Four stat cards.');
        $this->assertSame(['Total Stock on Hand', 'Sales Today', 'Sales Yesterday', 'This Month'], array_map(static fn ($n) => trim($n->textContent), iterator_to_array($x->query('//*[contains(@class,"dash-stat")]//*[contains(@class,"label")]'))));
        $this->assertStringContainsString('Sales, last 7 days', $html);
        $this->assertStringNotContainsString('Weekly Sales Trend', $html);
        $this->assertNotNull($x->query('//canvas[@id="weeklySalesChart"]')->item(0));
        $this->assertSame(1, $x->query('//canvas')->length, 'Only the weekly chart is left on the page.');
        // Every card number counts up (count-up.js reads data-count).
        $this->assertSame(4, $x->query('//*[contains(@class,"dash-stat")]//*[@data-count]')->length);
        $this->assertSame('Dec 1–13 vs Nov 1–13', $x->query('//*[contains(@class,"dash-stat")][@title]')->item(0)->getAttribute('title'), 'This Month names the compared dates.');
        $this->assertStringContainsString('▲ 50%', $html, 'This Month: 900 vs 600.');
        $this->assertStringContainsString('vs ₱600 · Nov 1–13', $html);
    }

    public function testEveryStatCardIsALinkWithAChevron(): void
    {
        $x     = $this->html($this->dashboard());
        $cards = $x->query('//*[contains(concat(" ",@class," ")," dash-stat ")]');
        $this->assertSame(4, $cards->length);

        $expected = [
            'Total Stock on Hand' => '/admin/inventory',
            'Sales Today'         => '/admin/sales?tab=receipts',
            'Sales Yesterday'     => '/admin/sales?tab=receipts&date=' . date('Y-m-d', strtotime('-1 day')),
            // Reports › Sales Journal for exactly the card's dates (same rules as the card: see VoidedSalesReadsTest).
            'This Month'          => '/admin/reports?type=sales&from=2026-12-01&to=2026-12-13',
        ];
        foreach ($cards as $card) {
            $label = trim($x->query('.//*[contains(@class,"label")]', $card)->item(0)->textContent);
            $this->assertArrayHasKey($label, $expected);
            $this->assertSame('a', $card->nodeName, "{$label} is a real link.");
            $this->assertStringEndsWith($expected[$label], $card->getAttribute('href'), $label);
            $this->assertFalse($card->hasAttribute('aria-label'), "{$label}: the label and number inside are what is read.");

            $chev = $x->query('.//*[contains(concat(" ",@class," ")," chev ")]', $card);
            $this->assertSame(1, $chev->length, "{$label} has one chevron.");
            $this->assertSame('›', trim($chev->item(0)->textContent));
            $this->assertSame('true', $chev->item(0)->getAttribute('aria-hidden'), 'The chevron is decoration.');
        }
        foreach ($cards as $card) {
            $this->assertStringNotContainsString('trend-analysis', $card->getAttribute('href'), 'No card links to Sales & Demand Trends (it hides test sales).');
        }

        // Hover / focus styles.
        preg_match('#<style>(.*?)</style>#s', (string) file_get_contents(APPPATH . 'Views/admin/dashboard.php'), $style);
        $css = preg_replace('/\s+/', ' ', $style[1]);
        $this->assertMatchesRegularExpression('/a\.dash-stat \.chev \{[^}]*font-size: 18px;[^}]*color: #8A8D7E;[^}]*transition: color \.15s ease, transform \.15s ease;/', $css);
        $this->assertMatchesRegularExpression('/a\.dash-stat:hover \{ box-shadow: inset 0 0 0 1px #B5AF9E, 0 4px 14px rgba\(44, 58, 30, \.08\); cursor: pointer; \}/', $css);
        $this->assertStringContainsString('a.dash-stat:hover .chev { color: #1F2617; transform: translateX(2px); }', $css);
        $this->assertStringContainsString('a.dash-stat, a.dash-stat:hover, a.dash-stat:focus { color: inherit; text-decoration: none; }', $css);
        $this->assertMatchesRegularExpression('/a\.dash-stat:focus-visible:not\(#focus-boost\) \{[^}]*rgba\(74, 103, 65, \.18\)/', $css, 'The page\'s green focus ring.');
    }

    public function testTheStatCardsHaveNoIcons(): void
    {
        $x = $this->html($this->dashboard());

        // Like the Sales & Demand Trends summary cards: label, number, optional pill; no icon or tinted square.
        $this->assertSame(0, $x->query('//*[contains(concat(" ",@class," ")," dash-stat ")]//i')->length);
        $this->assertSame(0, $x->query('//*[contains(concat(" ",@class," ")," dash-stat ")]//*[contains(concat(" ",@class," ")," icon ")]')->length);
        $source = (string) file_get_contents(APPPATH . 'Views/admin/dashboard.php');
        $this->assertStringNotContainsString('.dash-stat .icon', $source, 'The CSS only those icons used is gone.');
        $this->assertStringNotContainsString('.dash-stat .head', $source);
        // The label is the card's first row.
        foreach ($x->query('//*[contains(concat(" ",@class," ")," dash-stat ")]') as $card) {
            $first = $x->query('./*', $card)->item(0);
            $this->assertSame('label', $first->getAttribute('class'));
        }
    }

    public function testSalesTodayIsANumberOnly(): void
    {
        $x = $this->html($this->dashboard());

        // A day still in progress against a whole yesterday is not a fair comparison: no pill, no "vs yesterday".
        foreach (['Sales Today', 'Sales Yesterday'] as $label) {
            $card = $x->query('//*[contains(concat(" ",@class," ")," dash-stat ")][.//*[contains(@class,"label")][normalize-space()="' . $label . '"]]')->item(0);
            $this->assertNotNull($card, $label);
            $this->assertSame(0, $x->query('.//*[contains(@class,"dash-pill")]', $card)->length, $label);
            $this->assertStringNotContainsString('vs yesterday', $card->textContent, $label);
        }
        $this->assertStringNotContainsString('vs yesterday', (string) file_get_contents(APPPATH . 'Views/admin/dashboard.php'));
    }

    /** The This Month card's pill (on the amount's row) and the line under that row ('' when there is none). */
    private function monthFoot(float $thisMonth, float $lastMonth): array
    {
        $x    = $this->html($this->dashboard(['monthTotal' => $thisMonth, 'monthPill' => \App\Libraries\DashboardStats::vsLastMonth($thisMonth, $lastMonth, 'Nov 1–13')]));
        $card = $x->query('//*[contains(@class,"dash-stat")][@title]')->item(0);
        $this->assertSame(1, $x->query('.//*[contains(@class,"dash-pill")]', $card)->length, 'One pill.');
        $pill = $x->query('./*[@class="value-row"]/*[contains(@class,"dash-pill")]', $card)->item(0);
        $this->assertNotNull($pill, 'The pill is on the amount\'s row.');
        $foot = $x->query('./*[@class="foot"]', $card);

        return [
            'pill' => trim($pill->textContent),
            'tone' => trim(str_replace('dash-pill', '', $pill->getAttribute('class'))),
            'note' => $foot->length === 0 ? '' : trim($foot->item(0)->textContent),
        ];
    }

    public function testThisMonthsPillSitsRightOfTheAmountWithTheComparisonUnderneath(): void
    {
        $x    = $this->html($this->dashboard());
        $card = $x->query('//*[contains(@class,"dash-stat")][@title]')->item(0);
        $classes = static fn ($nodes) => array_map(static fn ($n) => $n->getAttribute('class'), iterator_to_array($nodes));

        $this->assertSame(['label', 'value-row', 'foot', 'chev'], $classes($x->query('./*', $card)));
        $this->assertSame(['value', 'dash-pill up'], $classes($x->query('./*[@class="value-row"]/*', $card)), 'The amount, then its pill, on one row.');
        $this->assertSame('vs ₱600 · Nov 1–13', trim($x->query('./*[@class="foot"]', $card)->item(0)->textContent), 'Only the comparison text is on the line below.');
        $this->assertSame(1, $x->query('//*[@class="value-row"]')->length, 'The other three cards are unchanged.');

        // No comparison text: no empty line.
        foreach ([[0, 530], [530, 530]] as [$now, $before]) {
            $x = $this->html($this->dashboard(['monthTotal' => $now, 'monthPill' => \App\Libraries\DashboardStats::vsLastMonth($now, $before, 'Nov 1–13')]));
            $this->assertSame(0, $x->query('//*[contains(@class,"dash-stat")]//*[contains(@class,"foot")]')->length);
        }

        preg_match('#<style>(.*?)</style>#s', (string) file_get_contents(APPPATH . 'Views/admin/dashboard.php'), $style);
        $css = preg_replace('/\s+/', ' ', $style[1]);
        $this->assertStringContainsString('.dash-stat .value-row { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px; }', $css);
        $this->assertMatchesRegularExpression('/\.dash-pill \{[^}]*font-size: 12px;[^}]*font-weight: 500;[^}]*white-space: nowrap;[^}]*flex-shrink: 0;/', $css);
    }

    public function testTheChartCanvasIsNamedForScreenReaders(): void
    {
        $canvas = $this->html($this->dashboard())->query('//canvas[@id="weeklySalesChart"]')->item(0);

        $this->assertSame('img', $canvas->getAttribute('role'));
        $this->assertSame('Line chart of sales for the last 7 days compared with the previous 7 days', $canvas->getAttribute('aria-label'));
    }

    public function testThisMonthCardRules(): void
    {
        $this->assertSame(['pill' => 'No sales yet this month', 'tone' => 'same', 'note' => ''], $this->monthFoot(0, 530), 'Never ▼100%.');
        $this->assertSame(['pill' => '—', 'tone' => 'same', 'note' => 'vs ₱0 · Nov 1–13'], $this->monthFoot(400, 0));
        $this->assertSame(['pill' => 'Same as last month', 'tone' => 'same', 'note' => ''], $this->monthFoot(530, 530));
        $this->assertSame(['pill' => '▲ 50%', 'tone' => 'up', 'note' => 'vs ₱600 · Nov 1–13'], $this->monthFoot(900, 600));
        $this->assertSame(['pill' => '▼ 25%', 'tone' => 'down', 'note' => 'vs ₱800 · Nov 1–13'], $this->monthFoot(600, 800));
    }

    public function testTheChartHasItsOwnLegendWithTwoToggleButtons(): void
    {
        $html = $this->dashboard();
        $x    = $this->html($html);

        $buttons = $x->query('//*[@id="weeklySalesLegend"]//button');
        $this->assertSame(2, $buttons->length);
        // Each line is named by its dates, not "last" / "previous" (easily misread); the aria-label keeps the meaning.
        $this->assertSame(['Dec 7–13', 'Nov 30 – Dec 6'], array_map(static fn ($b) => trim($b->textContent), iterator_to_array($buttons)));
        $this->assertSame(['Last 7 days, Dec 7–13', 'Previous 7 days, Nov 30 – Dec 6'], array_map(static fn ($b) => $b->getAttribute('aria-label'), iterator_to_array($buttons)));
        foreach ($buttons as $i => $b) {
            $this->assertSame('button', $b->getAttribute('type'));
            $this->assertSame('true', $b->getAttribute('aria-pressed'));
            $this->assertSame((string) $i, $b->getAttribute('data-dataset'));
        }
        $this->assertSame(1, $x->query('//*[@id="weeklySalesLegend"]//*[contains(@class,"swatch") and contains(@class,"dashed")]')->length, 'Previous 7 days has a dashed sample.');
        $this->assertStringContainsString('legend: { display: false }', $html, 'The Chart.js legend is off.');
        $this->assertStringContainsString('setDatasetVisibility', $html);
        $this->assertSame(1, $x->query('//*[@id="weeklySalesLegend"]/button[1]/*[contains(@class,"swatch") and contains(@class,"solid")]')->length, 'The current week has the solid sample.');
        $this->assertSame('Sales, last 7 days', trim($x->query('//*[contains(@class,"chart-head")]/h2')->item(0)->textContent), 'Title and legend share one row.');
    }

    public function testTheTooltipShowsTheWeekdayAndEachLinesOwnDate(): void
    {
        $html = $this->dashboard(['weekDays' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday']]);

        $this->assertStringContainsString('const weekDays = ["Monday","Tuesday","Wednesday","Thursday","Friday","Saturday","Sunday"];', $html);
        $this->assertStringContainsString('title: items => items.length ? (weekDays[items[0].dataIndex] ?? items[0].label)', $html, 'Title: the full weekday.');
        $this->assertStringContainsString('const date = (ctx.datasetIndex === 1 ? lastWeekDates : weekDates)[ctx.dataIndex];', $html, 'Each row its own date.');
        $this->assertStringContainsString('`${date}  ${peso(ctx.parsed.y)}`', $html, '"Mon, Dec 14  ₱3,100".');
        $this->assertStringNotContainsString('${ctx.dataset.label} (${lastWeekDates', $html, 'The old "Previous 7 days (Wed, Dec 2): ₱X" label is gone.');
        $this->assertStringContainsString("borderColor: '#9C998F', backgroundColor: '#fff', borderWidth: 2, borderDash: [2, 2]", $html, 'Dashed grey sample.');
        $this->assertStringContainsString("borderColor: '#3d5230', backgroundColor: '#3d5230', borderWidth: 2", $html, 'Solid green sample.');

        // The controller passes the same windows' dates (DashboardStats::rollingWeekDates).
        $controller = (string) file_get_contents(APPPATH . 'Controllers/Admin/DashboardController.php');
        foreach (["'weekDays'       => \$weekDates['weekdays']", "'weekRange'      => \$weekDates['current_range']", "'lastWeekRange'  => \$weekDates['previous_range']"] as $line) {
            $this->assertStringContainsString(stripslashes($line), $controller);
        }
    }

    public function testTheBannerBreaksTheItemsDownAndDropsOnOrderFromTheTitle(): void
    {
        $html = $this->dashboard(['reorderSummary' => ['needs' => 77, 'on_order' => 1, 'out_of_stock' => 30, 'at_reorder_point' => 47]]);
        $sub  = trim($this->html($html)->query('//*[contains(@class,"dash-alert")]//*[contains(@class,"sub")]')->item(0)->textContent);

        $this->assertStringContainsString('77 items need reordering', $html);
        $this->assertStringNotContainsString('on order</div>', $html, 'On order moved to the breakdown line.');
        $this->assertSame('30 out of stock · 47 at reorder point · 1 already ordered', $sub);
        $this->assertStringNotContainsString('Immediate restocking recommended', $html);

        // A zero part is left out.
        $sub = trim($this->html($this->dashboard(['reorderSummary' => ['needs' => 2, 'on_order' => 0, 'out_of_stock' => 0, 'at_reorder_point' => 2]]))
            ->query('//*[contains(@class,"dash-alert")]//*[contains(@class,"sub")]')->item(0)->textContent);
        $this->assertSame('2 at reorder point', trim($sub));

        // Nothing at all: no banner.
        $none = $this->html($this->dashboard(['reorderSummary' => ['needs' => 0, 'on_order' => 0, 'out_of_stock' => 0, 'at_reorder_point' => 0]]));
        $this->assertSame(0, $none->query('//*[contains(concat(" ",@class," ")," dash-alert ")]')->length);
    }

    /** The banner element for a reorder summary. */
    private function banner(int $needs, int $onOrder, int $out, int $atRop): ?\DOMElement
    {
        $x = $this->html($this->dashboard(['reorderSummary' => ['needs' => $needs, 'on_order' => $onOrder, 'out_of_stock' => $out, 'at_reorder_point' => $atRop]]));

        return $x->query('//*[contains(concat(" ",@class," ")," dash-alert ")]')->item(0);
    }

    private function bannerText(\DOMElement $banner, string $class): string
    {
        return trim((new \DOMXPath($banner->ownerDocument))->query('.//*[contains(@class,"' . $class . '")]', $banner)->item(0)->textContent);
    }

    public function testOnlyOnOrderItemsGiveACalmBanner(): void
    {
        $one = $this->banner(0, 1, 0, 0);
        $this->assertSame('No items need reordering', $this->bannerText($one, 'title'));
        $this->assertSame('1 item below its reorder point is already on order.', $this->bannerText($one, 'sub'));
        $this->assertStringContainsString('dash-alert--calm', $one->getAttribute('class'));
        $this->assertStringNotContainsString('dash-alert--urgent', $one->getAttribute('class'), 'No pulse ring.');
        $this->assertStringContainsString('Review Alerts', $one->textContent);

        $many = $this->banner(0, 3, 0, 0);
        $this->assertSame('3 items below their reorder point are already on order.', $this->bannerText($many, 'sub'));
        $this->assertStringNotContainsString('dash-alert--urgent', $many->getAttribute('class'));
    }

    public function testTheBannerRingPulsesOnlyWhenSomethingIsOutOfStock(): void
    {
        $this->assertStringContainsString('dash-alert--urgent', $this->banner(5, 0, 2, 3)->getAttribute('class'));
        $this->assertStringContainsString('dash-alert--urgent', $this->banner(1, 1, 1, 0)->getAttribute('class'));

        $static = $this->banner(4, 1, 0, 4);
        $this->assertStringNotContainsString('dash-alert--urgent', $static->getAttribute('class'), 'Needs reordering, nothing out of stock: red, still.');
        $this->assertStringNotContainsString('dash-alert--calm', $static->getAttribute('class'));

        // The ring is the card's only motion, slow, and off for reduced motion.
        $source = (string) file_get_contents(APPPATH . 'Views/admin/dashboard.php');
        $this->assertMatchesRegularExpression('/\.dash-alert--urgent\s*\{\s*animation:\s*dashAlertRing 2\.2s ease infinite;/', $source);
        $this->assertStringNotContainsString('dashAlertBreathe', $source, 'The old glow is gone.');
        $this->assertMatchesRegularExpression('/prefers-reduced-motion: reduce\)\s*\{\s*\.dash-alert--urgent\s*\{\s*animation:\s*none;/', $source);
        preg_match('#<style>(.*?)</style>#s', $source, $style);
        $this->assertSame(2, substr_count($style[1], 'animation:'), 'Only the banner card animates (plus its reduced-motion "none"); the icon is still.');

        // It moves out 6px while fading and comes back; only the shadow changes (nothing shifts, the border keeps its colour).
        $css = preg_replace('/\s+/', ' ', $style[1]);
        $this->assertSame(1, preg_match('/@keyframes dashAlertRing \{ 0%, 100% \{ ([^}]*) \} 50% \{ ([^}]*) \} \}/', $css, $frames));
        $this->assertSame('box-shadow: 0 0 0 0 rgba(192, 57, 43, .25);', $frames[1]);
        $this->assertSame('box-shadow: 0 0 0 6px rgba(192, 57, 43, 0);', $frames[2]);
    }

    public function testTheBannerIconIsASolidSquareWithAWhiteIcon(): void
    {
        foreach (['bi-exclamation-triangle' => [[5, 0, 2, 3], [4, 1, 0, 4]], 'bi-truck' => [[0, 1, 0, 0]]] as $glyph => $summaries) {
            foreach ($summaries as $summary) {
                $banner = $this->banner(...$summary);
                $icon   = (new \DOMXPath($banner->ownerDocument))->query('.//*[@class="icon"]', $banner)->item(0);
                $this->assertSame('true', $icon->getAttribute('aria-hidden'), 'Decoration.');
                $this->assertSame('bi ' . $glyph, $icon->getElementsByTagName('i')->item(0)->getAttribute('class'));
            }
        }

        preg_match('#<style>(.*?)</style>#s', (string) file_get_contents(APPPATH . 'Views/admin/dashboard.php'), $style);
        $css = preg_replace('/\s+/', ' ', $style[1]);
        $this->assertSame(1, preg_match('/\.dash-alert \.icon \{([^}]*)\}/', $css, $red));
        $this->assertStringContainsString('width: 44px; height: 44px; border-radius: 12px;', $red[1], 'Same square as before.');
        $this->assertStringContainsString('background: #C0392B; color: #FFFFFF;', $red[1]);
        $this->assertStringNotContainsString('border:', $red[1], 'No border.');
        // Calm: only the square's colour changes; the white icon is the shared rule above.
        $this->assertStringContainsString('.dash-alert--calm .icon { background: #6B6F60; }', $css);
    }

    /** The Review Alerts link inside a banner. */
    private function reviewButton(\DOMElement $banner): \DOMElement
    {
        return (new \DOMXPath($banner->ownerDocument))->query('.//a[normalize-space()="Review Alerts"]', $banner)->item(0);
    }

    public function testRedBannersUseTheSolidRedButtonAndTheCalmBannerAnOutline(): void
    {
        foreach (['out of stock' => [5, 0, 2, 3], 'at reorder point' => [4, 1, 0, 4]] as $state => $summary) {
            $class = $this->reviewButton($this->banner(...$summary))->getAttribute('class');
            $this->assertMatchesRegularExpression('/\bdash-alert-btn\b/', $class, $state);
            $this->assertStringNotContainsString('dash-alert-btn--outline', $class, $state);
            $this->assertStringNotContainsString('btn-maroon', $class, $state);
        }

        $calm = $this->reviewButton($this->banner(0, 1, 0, 0));
        $this->assertStringContainsString('dash-alert-btn--outline', $calm->getAttribute('class'));
        $this->assertSame('Review Alerts', trim($calm->textContent), 'Same label, no arrow icon.');
        $this->assertSame(0, $calm->getElementsByTagName('i')->length);

        // The colours behind those classes.
        preg_match('#<style>(.*?)</style>#s', (string) file_get_contents(APPPATH . 'Views/admin/dashboard.php'), $style);
        $css = preg_replace('/\s+/', ' ', $style[1]);
        $this->assertMatchesRegularExpression('/\.dash-alert-btn \{[^}]*--bs-btn-bg: #C0392B;[^}]*--bs-btn-color: #fff;[^}]*--bs-btn-hover-bg: #A93226;/', $css);
        $this->assertMatchesRegularExpression('/\.dash-alert-btn--outline \{[^}]*--bs-btn-bg: #fff;[^}]*--bs-btn-color: #1F2617;[^}]*--bs-btn-border-color: #B5AF9E;[^}]*--bs-btn-hover-bg: #F5F3EE;[^}]*--bs-btn-hover-border-color: #8A8D7E;/', $css);
        $this->assertMatchesRegularExpression('/--bs-btn-border-width: 1\.5px;/', $css);
        $this->assertStringContainsString('.dash-alert .dash-alert-btn:focus-visible', $css, 'A visible keyboard focus style.');
    }

    public function testBannerBorderAndTextSizes(): void
    {
        preg_match('#<style>(.*?)</style>#s', (string) file_get_contents(APPPATH . 'Views/admin/dashboard.php'), $style);
        $css = preg_replace('/\s+/', ' ', $style[1]);

        $this->assertMatchesRegularExpression('/\.dash-alert \{[^}]*border: 2px solid #E9A59B;/', $css, '2px border in every state (the calm one only recolours it).');
        $this->assertMatchesRegularExpression('/\.dash-alert--calm \{[^}]*border-color: #E2DFD6;/', $css);
        $this->assertMatchesRegularExpression('/\.dash-alert--calm \.icon \{[^}]*background: #6B6F60;/', $css);
        $this->assertMatchesRegularExpression('/\.dash-alert \.title \{[^}]*font-weight: 600;[^}]*font-size: 16px;/', $css);
        $this->assertMatchesRegularExpression('/\.dash-alert \.sub \{[^}]*font-weight: 400;[^}]*font-size: 14px;/', $css);
        // The card pill and the line under it.
        $this->assertMatchesRegularExpression('/\.dash-pill \{[^}]*font-size: 12px;[^}]*font-weight: 500;/', $css);
        $this->assertMatchesRegularExpression('/\.dash-stat \.foot \{[^}]*font-size: 14px;[^}]*font-weight: 400;/', $css);
    }

    public function testTheBannerDoesNotAnimateOnEitherDashboard(): void
    {
        foreach (['admin/dashboard.php', 'staff/dashboard.php'] as $view) {
            $source = (string) file_get_contents(APPPATH . 'Views/' . $view);
            $this->assertStringNotContainsString('dashAlertPulse', $source, $view);
            $this->assertStringNotContainsString('dashAlertGlow', $source, $view);
        }
    }

    public function testTheStockCardHasNoMadeUpWeeklyChange(): void
    {
        $html = $this->dashboard();
        $card = $this->html($html)->query('//*[contains(@class,"dash-stat")]')->item(0);

        $this->assertStringContainsString('units', $card->textContent);
        $this->assertStringNotContainsString('%', $card->textContent);
        $this->assertStringNotContainsString('this week', $html);
        $this->assertStringNotContainsString('stockTrendPct', (string) file_get_contents(APPPATH . 'Controllers/Admin/DashboardController.php'));
        $this->assertStringNotContainsString('stockTrendPct', (string) file_get_contents(APPPATH . 'Views/admin/dashboard.php'));
    }

    public function testTheEmptyBoxSitsOnThePlotAreaAndTheLastLabelLeavesNoStrip(): void
    {
        $source = (string) file_get_contents(APPPATH . 'Views/admin/dashboard.php');
        preg_match('#<style>(.*?)</style>#s', $source, $style);
        $css = preg_replace('/\s+/', ' ', $style[1]);

        // CSS: placed by left/top (set from chart.chartArea), not stretched over the whole canvas; clicks pass through.
        $this->assertMatchesRegularExpression('/\.sales-chart-empty \{[^}]*position: absolute; left: 50%; top: 50%;[^}]*transform: translate\(-50%, -50%\);[^}]*pointer-events: none;/', $css);
        $this->assertDoesNotMatchRegularExpression('/\.sales-chart-empty \{[^}]*inset: 0/', $css);

        // The plugin only moves the box: it reads chartArea and never redraws the chart (no update loop).
        $this->assertSame(1, preg_match('/const centerEmptyBox = \{.*?\n\};/s', $source, $plugin));
        $this->assertStringContainsString('afterLayout(chart)', $plugin[0]);
        $this->assertStringContainsString('chart.chartArea', $plugin[0]);
        $this->assertStringContainsString('box.style.left', $plugin[0]);
        $this->assertStringContainsString('box.style.top', $plugin[0]);
        $this->assertDoesNotMatchRegularExpression('/\.(update|render|draw|resize)\(/', $plugin[0]);
        $this->assertStringContainsString('plugins: [revealPlugin, centerEmptyBox]', $source);

        // The last x label ends at its point, so Chart.js doesn't reserve half of it as an empty strip.
        $this->assertMatchesRegularExpression("/ticks: \{\s*align: 'inner',/", $source);
        $this->assertStringContainsString('layout: { padding: { right: 8 } }', $source);
    }

    public function testThePageWidthComesFromTheWindowAndTheChartHasAFixedHeight(): void
    {
        $html   = $this->dashboard();
        $x      = $this->html($html);
        $source = (string) file_get_contents(APPPATH . 'Views/admin/dashboard.php');
        preg_match('#<style>(.*?)</style>#s', $source, $style);
        $css = preg_replace('/\s+/', ' ', $style[1]);

        // Same fix as Sales & Demand Trends (.ta-page): the canvas can't hold the main panel wide after the sidebar opens.
        $wrap = $x->query('//*[contains(concat(" ",@class," ")," page-wrap ")]')->item(0);
        $this->assertNotNull($wrap);
        $this->assertSame('page-wrap dash-page', $wrap->getAttribute('class'), 'The page\'s own block wrapper, as on Trends.');
        $this->assertStringContainsString('.page-wrap.dash-page { contain: inline-size; }', $css);

        // The chart box: fills the card's width, a fixed height (desktop 310px, 240px on phones), Chart.js fills it.
        $this->assertMatchesRegularExpression('/\.sales-chart-wrap \{ position: relative; width: 100%; min-width: 0; height: 310px; \}/', $css);
        $this->assertMatchesRegularExpression('/@media \(max-width: 575\.98px\) \{ \.sales-chart-wrap \{ height: 240px; \} \}/', $css);
        $this->assertStringContainsString('maintainAspectRatio: false', $source);
        $canvas = $x->query('//canvas[@id="weeklySalesChart"]')->item(0);
        $this->assertFalse($canvas->hasAttribute('height'), 'No fixed aspect ratio from a height attribute.');
        $this->assertSame('sales-chart-wrap', $canvas->parentNode->getAttribute('class'));

        // About 12px more room between the title row and the chart (12px → 24px).
        $this->assertMatchesRegularExpression('/\.chart-head \{[^}]*margin-bottom: 24px;/', $css);
        // No resize observer of our own: Chart.js's own resize is enough once the page can shrink.
        $this->assertStringNotContainsString('ResizeObserver', $source);
    }

    public function testAnEmptyWeekShowsTheBoxWithThePreviousWeek(): void
    {
        $empty = ['weekData' => [0, 0, 0, 0, 0, 0, 0]];

        $html = $this->dashboard($empty + ['lastWeekData' => [0, 0, 1200, 0, 0, 0, 300]]);
        $this->assertStringContainsString('No sales in the last 7 days', $html);
        $this->assertStringContainsString('Nov 30 – Dec 6: ₱1,500', $html, 'The previous week named by its dates.');
        $this->assertStringNotContainsString('Previous 7 days: ₱', $html);

        $html = $this->dashboard($empty);
        $this->assertStringContainsString('None in the previous 7 days either.', $html);

        $this->assertStringNotContainsString('No sales in the last 7 days', $this->dashboard(), 'A week with sales has no box.');

        // Line 1 14px medium (not semibold); line 2 13px regular, muted grey.
        preg_match('#<style>(.*?)</style>#s', (string) file_get_contents(APPPATH . 'Views/admin/dashboard.php'), $style);
        $css = preg_replace('/\s+/', ' ', $style[1]);
        $this->assertMatchesRegularExpression('/\.sales-chart-empty \.box strong \{[^}]*font-size: 14px;[^}]*font-weight: 500;/', $css);
        $this->assertMatchesRegularExpression('/\.sales-chart-empty \.box \{[^}]*font-size: 13px;[^}]*font-weight: 400;[^}]*color: #5C6152;/', $css);
    }

    public function testItemsByCategoryAndTopSellersAreNoLongerOnTheOwnerDashboard(): void
    {
        $html = $this->dashboard(); // given the data the cards used to show, it still does not draw them

        foreach (['Items by Category', 'Top Sellers', 'seasonChart', 'top-product', 'Whistle'] as $gone) {
            $this->assertStringNotContainsString($gone, $html, "{$gone} moved to Sales & Demand Trends > Products");
        }
    }

    // ---------------------------------------------------------------- Trend Analysis tabs

    /** @return array<string, array> data-panel => ['hidden' => bool, 'text' => string] */
    private function panels(string $html): array
    {
        $x   = $this->html($html);
        $out = [];
        foreach ($x->query('//section[contains(@class,"ta-panel")]') as $section) {
            $out[$section->getAttribute('data-panel')] = ['hidden' => $section->hasAttribute('hidden'), 'text' => preg_replace('/\s+/', ' ', $section->textContent)];
        }

        return $out;
    }

    public function testTrendAnalysisHasSixTabsAndOpensOnOverview(): void
    {
        $html = $this->owner('admin/trend-analysis');
        $x    = $this->html($html);

        $tabs = [];
        foreach ($x->query('//nav[contains(@class,"ta-tabs")]/a') as $a) {
            $tabs[trim($a->textContent)] = $a->getAttribute('href');
        }
        $this->assertSame(['Overview', 'Products', 'ABC classification', 'Daily demand', 'Projection', 'Suppliers'], array_keys($tabs));
        foreach (['overview', 'products', 'abc', 'daily', 'projection', 'suppliers'] as $key) {
            $this->assertStringContainsString('tab=' . $key, implode(' ', $tabs));
        }
        $panels = $this->panels($html);
        $this->assertSame(['overview', 'products', 'abc', 'projection', 'daily', 'suppliers'], array_keys($panels));
        $this->assertEquals(['overview' => false, 'products' => true, 'abc' => true, 'daily' => true, 'projection' => true, 'suppliers' => true], array_map(static fn ($p) => $p['hidden'], $panels));
        $this->assertStringContainsString('Items sold in', $panels['overview']['text'], 'The four cards.');
        $this->assertSame(4, $x->query('//section[@data-panel="overview"]//*[contains(@class,"ta-card")]')->length);
        $this->assertNotNull($x->query('//section[@data-panel="overview"]//canvas[@id="trendChart"]')->item(0), 'The monthly chart.');
        $this->assertSame('overview', $x->query('//nav[contains(@class,"ta-tabs")]/a[contains(@class,"active")]')->item(0)->getAttribute('href') ? 'overview' : '');
    }

    public function testTheTabIsInTheUrlAndSelectsThePanel(): void
    {
        foreach (['products', 'abc', 'daily', 'projection'] as $tab) {
            $html   = $this->owner('admin/trend-analysis?tab=' . $tab);
            $panels = $this->panels($html);

            foreach ($panels as $name => $panel) {
                $this->assertSame($name !== $tab, $panel['hidden'], "{$tab}: panel {$name}");
            }
            $x = $this->html($html);
            $this->assertStringContainsString('tab=' . $tab, $x->query('//nav[contains(@class,"ta-tabs")]/a[contains(@class,"active")]')->item(0)->getAttribute('href'));
            $filters = $tab === 'projection' ? 'projFilters' : 'taFilters'; // Projection has its own item / supplier filters (B5)
            $this->assertSame($tab, $x->query('//form[@id="' . $filters . '"]/input[@name="tab"]')->item(0)->getAttribute('value'), 'Changing the year or item keeps the tab.');
        }
        $this->assertFalse($this->panels($this->owner('admin/trend-analysis?tab=nonsense'))['overview']['hidden'], 'An unknown tab opens Overview.');
    }

    public function testTheSuppliersTabHidesTheYearItemAndExportPdfOfTheHeader(): void
    {
        \CodeIgniter\I18n\Time::setTestNow('2026-12-02 10:00:00');
        try {
            $x = $this->html($this->owner('admin/trend-analysis?tab=suppliers'));
            $this->assertFalse($this->panels($this->owner('admin/trend-analysis?tab=suppliers'))['suppliers']['hidden']);
            $this->assertSame(0, $x->query('//form[@id="taFilters"]')->length, 'No header Year / Item / Export PDF on Suppliers.');
            $this->assertSame(0, $x->query('//select[@name="year"]')->length);
            $this->assertSame(0, $x->query('//input[@id="taItemSearch"]')->length);
            $this->assertSame(0, $x->query('//a[contains(@href,"trend-analysis/pdf")]')->length);
            $this->assertNotNull($x->query('//nav[contains(@class,"ta-tabs")]//a[@id="tsExportPdf"]')->item(0), 'Its own exports sit in the tab row.');
            $this->assertNotNull($x->query('//nav[contains(@class,"ta-tabs")]//a[@id="tsExportCsv"]')->item(0));

            // Projection (B5) hides them too and has its own filters and exports (DemandProjectionTest).
            $x = $this->html($this->owner('admin/trend-analysis?tab=projection'));
            $this->assertSame(0, $x->query('//form[@id="taFilters"]')->length, 'No header Year / Item / Export PDF on Projection.');
            $this->assertNotNull($x->query('//nav[contains(@class,"ta-tabs")]//a[@id="projExportPdf"]')->item(0));
            $this->assertNotNull($x->query('//nav[contains(@class,"ta-tabs")]//a[@id="projExportCsv"]')->item(0));

            foreach (['overview', 'products', 'abc', 'daily'] as $tab) {
                $x = $this->html($this->owner('admin/trend-analysis?tab=' . $tab));
                $this->assertSame(1, $x->query('//form[@id="taFilters"]//select[@name="year"]')->length, "{$tab}: Year");
                $this->assertSame(1, $x->query('//form[@id="taFilters"]//input[@id="taItemSearch"]')->length, "{$tab}: Item");
                $this->assertSame(1, $x->query('//form[@id="taFilters"]//a[contains(@href,"trend-analysis/pdf")]')->length, "{$tab}: Export PDF");
                $this->assertSame(0, $x->query('//a[@id="tsExportCsv"]')->length, "{$tab}: no Suppliers export");
            }
        } finally {
            \CodeIgniter\I18n\Time::setTestNow();
        }
    }

    /** The user-visible name is "Sales & Demand Trends" (the URL stays /admin/trend-analysis), with a one-line description on every tab. */
    public function testThePageIsNamedSalesAndDemandTrendsWithASubtitleOnEveryTab(): void
    {
        $subtitle = 'Sales and demand over time, ABC classes, a 12-month projection, and sales and purchases by supplier.';
        \CodeIgniter\I18n\Time::setTestNow('2026-12-02 10:00:00');
        try {
            foreach (['overview', 'products', 'abc', 'daily', 'projection', 'suppliers'] as $tab) {
                $html = $this->owner('admin/trend-analysis?tab=' . $tab);
                $x    = $this->html($html);

                $this->assertStringContainsString('<title>Sales &amp; Demand Trends | RfourL</title>', $html, "{$tab}: <title>");
                $this->assertSame('Sales & Demand Trends', trim($x->query('//div[contains(@class,"topbar")]/h1')->item(0)->textContent), "{$tab}: <h1>");
                $this->assertStringContainsString('<span class="nav-label">Sales &amp; Demand Trends</span>', $html, "{$tab}: sidebar label");
                $this->assertStringContainsString('data-tooltip="Sales &amp; Demand Trends"', $html, "{$tab}: collapsed-sidebar tooltip");
                $this->assertStringNotContainsString('&amp;amp;', $html, "{$tab}: the & is escaped once, not twice");
                $this->assertStringNotContainsString('Trend Analysis', $html, "{$tab}: the old name is gone");

                // The subtitle is the first thing in the page body, right above the tab row.
                $intro = $x->query('//div[contains(@class,"ta-page")]/p[contains(@class,"ta-intro")]');
                $this->assertSame(1, $intro->length, "{$tab}: one subtitle");
                $this->assertSame($subtitle, trim($intro->item(0)->textContent), "{$tab}: subtitle text");
                $this->assertSame('ta-tabs', $x->query('//p[contains(@class,"ta-intro")]/following-sibling::*[1]')->item(0)->getAttribute('class'), "{$tab}: right above the tabs");
            }
        } finally {
            \CodeIgniter\I18n\Time::setTestNow();
        }
    }

    public function testTheTabLinksKeepTheYearAndItem(): void
    {
        $html = $this->owner('admin/trend-analysis?tab=abc&year=' . date('Y') . '&item=P-S');
        $x    = $this->html($html);

        $href = $x->query('//nav[contains(@class,"ta-tabs")]/a')->item(1)->getAttribute('href');
        $this->assertStringContainsString('tab=products', $href);
        $this->assertStringContainsString('year=' . date('Y'), $href);
        $this->assertStringContainsString('item=P-S', $href);
    }

    public function testTheProductsTabHasProductPerformanceItemsByCategoryAndTopSellers(): void
    {
        $this->sale(1);
        $this->sale(2);
        $panel = $this->panels($this->owner('admin/trend-analysis?tab=products'))['products'];

        $this->assertFalse($panel['hidden']);
        foreach (['Product performance', 'Items by category', 'Top sellers (all time)', 'Whistle'] as $text) {
            $this->assertStringContainsString($text, $panel['text']);
        }
        $html = $this->owner('admin/trend-analysis?tab=products');
        $this->assertNotNull($this->html($html)->query('//section[@data-panel="products"]//canvas[@id="seasonChart"]')->item(0));
        // Items per category: Pants (2 sizes) counts once, plus the Whistle.
        $this->assertStringContainsString('"Clothes","Shoes"', $html, 'Category chart labels are the Inventory categories.');
    }

    public function testTheAbcAndDailyDemandCardsLiveInTheirOwnTabs(): void
    {
        $panels = $this->panels($this->owner('admin/trend-analysis'));

        $this->assertStringContainsString('ABC classification', $panels['abc']['text']);
        $this->assertStringNotContainsString('Daily demand', $panels['abc']['text']);
        $this->assertStringContainsString('Daily demand', $panels['daily']['text']);
        $this->assertStringNotContainsString('ABC classification (K-Means)', $panels['daily']['text']);
        $this->assertStringNotContainsString('Product performance', $panels['overview']['text'], 'Product performance moved to the Products tab.');
    }

    // ---------------------------------------------------------------- Inventory

    /** @return list<string> the header cells' text */
    private function headers(\DOMXPath $x): array
    {
        return array_map(static fn ($th) => trim(preg_replace('/\s+/', ' ', explode('Info', $th->textContent)[0])), iterator_to_array($x->query('//table[contains(@class,"inv-table")]/thead//th')));
    }

    public function testOwnerInventoryShowsSixColumnsAndAChevron(): void
    {
        $html = $this->owner('admin/inventory');
        $x    = $this->html($html);

        $headers = $this->headers($x);
        $this->assertCount(7, $headers, 'Chevron + six columns.');
        $this->assertSame('Details', $headers[0]);
        $this->assertSame('Item', $headers[1]);
        $this->assertSame('Size', $headers[2]);
        $this->assertSame('On Hand', $headers[3]);
        $this->assertStringStartsWith('Reorder', $headers[4]);
        $this->assertStringStartsWith('Status', $headers[5]);
        $this->assertSame('Actions', $headers[6]);
        foreach (['Item ID', 'Category', 'Order Qty', 'Stock Level', 'Last Updated'] as $moved) {
            $this->assertNotContains($moved, $headers);
        }

        $row = $x->query('//tr[contains(@class,"inv-row")]')->item(0);
        $this->assertSame(7, $x->query('./td', $row)->length);
        $this->assertSame('false', $x->query('.//button[contains(@class,"inv-expand")]', $row)->item(0)->getAttribute('aria-expanded'));
        $this->assertNotNull($x->query('.//button[contains(@class,"open-order-modal")]', $row)->item(0), 'Order is still on the row.');
        $this->assertNotNull($x->query('.//button[contains(@class,"edit-row")]', $row)->item(0), 'Edit is still on the row.');
    }

    /**
     * Each row's Edit button shows the pen (partials/_pen_icon.php), the same 18px SVG as before
     * Phase B, on the full page and in the live-search fragment (AJAX). Regression: the page's
     * 'size' (the size filter, often '') leaked into the partial and drew the pen at 0 x 0.
     */
    public function testOwnerInventoryEditButtonsShowThePen(): void
    {
        $pages = [
            'full page'          => $this->owner('admin/inventory'),
            'full page, size'    => $this->owner('admin/inventory?size=M'),
            'live-search (AJAX)' => (string) $this->asOwner()->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->get('admin/inventory?search=')->response()->getBody(),
        ];
        $this->assertStringNotContainsString('<html', $pages['live-search (AJAX)'], 'the fragment, not the page');

        foreach ($pages as $label => $html) {
            $x       = $this->html($html);
            $buttons = $x->query('//button[contains(@class,"edit-row")]');
            $this->assertGreaterThan(0, $buttons->length, $label);
            foreach ($buttons as $button) {
                $svg = $x->query('./*[local-name()="svg"]', $button)->item(0);
                $this->assertNotNull($svg, "{$label}: the pen is in the button");
                foreach (['width' => '18', 'height' => '18', 'viewbox' => '0 0 24 24', 'fill' => 'none', 'stroke' => 'currentColor', 'stroke-width' => '1.8', 'aria-hidden' => 'true', 'focusable' => 'false'] as $attr => $value) {
                    $this->assertSame($value, $svg->getAttribute($attr), "{$label}: {$attr}");
                }
                $this->assertSame(['M12 20h9', 'M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z'], array_map(static fn ($p) => $p->getAttribute('d'), iterator_to_array($x->query('./*[local-name()="path"]', $svg))), $label);
            }
        }
    }

    public function testOwnerInventoryDetailRowHoldsTheMovedColumns(): void
    {
        $x      = $this->html($this->owner('admin/inventory'));
        $row    = $x->query('//tr[contains(@class,"inv-row")]')->item(0);
        $detail = $x->query('//tr[contains(@class,"inv-detail")]')->item(0);

        $this->assertTrue($detail->hasAttribute('hidden'), 'Closed until the chevron is used.');
        $this->assertSame($x->query('.//button[contains(@class,"inv-expand")]', $row)->item(0)->getAttribute('aria-controls'), $detail->getAttribute('id'));
        $labels = array_map(static fn ($dt) => trim(preg_replace('/\s+/', ' ', explode('Info', $dt->textContent)[0])), iterator_to_array($x->query('.//dt', $detail)));
        $this->assertSame(['Item ID', 'Category', 'Order Qty', 'Stock level', 'Last updated'], array_map(static fn ($l) => $l, $labels));
        $this->assertNotNull($x->query('.//*[contains(@class,"inv-bar-cell")]//*[contains(@class,"stock-bar")]', $detail)->item(0), 'The stock-level bar.');
        $this->assertSame('P-S', trim($x->query('.//*[contains(@class,"inv-item-id")]', $detail)->item(0)->textContent));
        $this->assertStringContainsString('Clothes', $detail->textContent);
        $this->assertNull($x->query('.//td[contains(@class,"inv-item-id")]', $row)->item(0), 'Item ID is not in the visible row.');
        $this->assertStringNotContainsString('Clothes', $row->textContent);
    }

    public function testStaffInventoryShowsTheSameSixColumnsAndADetailRow(): void
    {
        $x = $this->html($this->staff('staff/inventory'));

        $headers = $this->headers($x);
        $this->assertCount(7, $headers);
        $this->assertSame(['Details', 'Item', 'Size', 'On Hand'], array_slice($headers, 0, 4));
        $this->assertSame('Actions', $headers[6]);
        $row    = $x->query('//tr[contains(@class,"inv-row")]')->item(0);
        $detail = $x->query('//tr[contains(@class,"inv-detail")]')->item(0);
        $this->assertSame(7, $x->query('./td', $row)->length);
        $this->assertTrue($detail->hasAttribute('hidden'));
        $labels = array_map(static fn ($dt) => trim($dt->textContent), iterator_to_array($x->query('.//dt', $detail)));
        $this->assertSame(['Item ID', 'Category', 'Stock level', 'Last updated'], $labels);
        $this->assertNotNull($x->query('.//*[contains(@class,"notify-form")]', $row)->item(0), 'Notify Owner stays on the row.');
    }

    public function testInventoryShowsTenRowsPerPageByDefault(): void
    {
        for ($i = 1; $i <= 14; $i++) {
            $this->addSize('I-' . $i, 'Item ' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), null, 50, 3);
        }

        foreach (['admin' => $this->owner('admin/inventory'), 'staff' => $this->staff('staff/inventory')] as $role => $html) {
            $this->assertSame(10, $this->html($html)->query('//tr[contains(@class,"inv-row")]')->length, "{$role}: 10 rows per page");
        }
    }

    // ---------------------------------------------------------------- Staff dashboard

    /** The staff dashboard view with the controller's data, for states the fixture can't easily reach. */
    private function staffDashboard(array $override = []): string
    {
        $_SESSION = ['isLoggedIn' => true, 'role' => 'Staff', 'user_id' => $this->staffId, 'username' => 'staff1', 'full_name' => 'Ana Cruz', 'last_activity' => time()];

        return view('staff/dashboard', $override + [
            'title' => 'Dashboard', 'active' => 'dashboard', 'totalStock' => 30, 'salesToday' => 0, 'receiptsToday' => 0,
            'unitsSoldToday' => 0, 'todaysSales' => [], 'reorderItems' => [],
            'reorderSummary' => ['needs' => 1, 'on_order' => 0, 'out_of_stock' => 0, 'at_reorder_point' => 1], 'success' => null,
        ]);
    }

    private function staffBanner(int $needs, int $onOrder, int $out, int $atRop): ?\DOMElement
    {
        $x = $this->html($this->staffDashboard(['reorderSummary' => ['needs' => $needs, 'on_order' => $onOrder, 'out_of_stock' => $out, 'at_reorder_point' => $atRop]]));

        return $x->query('//*[contains(concat(" ",@class," ")," dash-alert ")]')->item(0);
    }

    /** The banner's View Reorder Alerts link. */
    private function staffBannerButton(\DOMElement $banner): \DOMElement
    {
        return (new \DOMXPath($banner->ownerDocument))->query('.//a[contains(@class,"dash-alert-btn")]', $banner)->item(0);
    }

    /** The text of each stat card, whitespace collapsed. */
    private function staffCards(string $html): array
    {
        $cards = [];
        foreach ($this->html($html)->query('//*[contains(concat(" ",@class," ")," dash-stat ")]') as $card) {
            $cards[] = ['tag' => $card->nodeName, 'href' => $card->getAttribute('href'), 'text' => trim(preg_replace('/\s+/', ' ', $card->textContent))];
        }

        return $cards;
    }

    public function testStaffBannerNeedsReorderingIsRedWithTheBreakdown(): void
    {
        $one = $this->staffBanner(1, 0, 0, 1);
        $this->assertSame('1 item needs reordering', $this->bannerText($one, 'title'));
        $this->assertSame('1 at reorder point', $this->bannerText($one, 'sub'));

        $many = $this->staffBanner(77, 1, 30, 47);
        $this->assertSame('77 items need reordering', $this->bannerText($many, 'title'));
        $this->assertSame('30 out of stock · 47 at reorder point · 1 already ordered', $this->bannerText($many, 'sub'));
        $this->assertStringNotContainsString('dash-alert--calm', $many->getAttribute('class'));

        $button = $this->staffBannerButton($many);
        $this->assertSame('View Reorder Alerts', trim($button->textContent));
        $this->assertStringEndsWith('staff/reorder-alerts', $button->getAttribute('href'));
        $this->assertStringNotContainsString('dash-alert-btn--outline', $button->getAttribute('class'), 'Solid red button.');
        $this->assertStringContainsString('bi-exclamation-triangle', $many->ownerDocument->saveHTML($many));
    }

    public function testStaffBannerRingsOnlyWhenSomethingIsOutOfStock(): void
    {
        $this->assertStringContainsString('dash-alert--urgent', $this->staffBanner(5, 0, 2, 3)->getAttribute('class'));
        $this->assertStringContainsString('dash-alert--urgent', $this->staffBanner(1, 1, 1, 0)->getAttribute('class'));
        $this->assertStringNotContainsString('dash-alert--urgent', $this->staffBanner(2, 0, 0, 2)->getAttribute('class'), 'At reorder point only: red, still.');
        $this->assertStringNotContainsString('dash-alert--urgent', $this->staffBanner(0, 3, 0, 0)->getAttribute('class'), 'Calm: no ring.');
    }

    public function testStaffBannerIsCalmWhenEverythingIsOnOrderAndHiddenWhenNothingIs(): void
    {
        $one = $this->staffBanner(0, 1, 0, 0);
        $this->assertSame('No items need reordering', $this->bannerText($one, 'title'));
        $this->assertSame('1 item below its reorder point is already on order.', $this->bannerText($one, 'sub'));
        $this->assertStringContainsString('dash-alert--calm', $one->getAttribute('class'));
        $this->assertStringContainsString('bi-truck', $one->ownerDocument->saveHTML($one));
        $this->assertStringContainsString('dash-alert-btn--outline', $this->staffBannerButton($one)->getAttribute('class'));
        $this->assertStringEndsWith('staff/reorder-alerts', $this->staffBannerButton($one)->getAttribute('href'));

        $this->assertSame('3 items below their reorder point are already on order.', $this->bannerText($this->staffBanner(0, 3, 0, 0), 'sub'));
        $this->assertNull($this->staffBanner(0, 0, 0, 0), 'Nothing to reorder: no banner.');
    }

    public function testStaffBannerLooksLikeTheOwnersBanner(): void
    {
        $this->assertSame(1, preg_match('/<style>(.*?)<\/style>/s', (string) file_get_contents(APPPATH . 'Views/staff/dashboard.php'), $style));
        $css = preg_replace('/\s+/', ' ', $style[1]);

        $this->assertMatchesRegularExpression('/\.dash-alert \{[^}]*background: #FDF3F1;[^}]*border: 2px solid #E9A59B;/', $css);
        $this->assertMatchesRegularExpression('/\.dash-alert--calm \{[^}]*border-color: #E2DFD6;/', $css);
        $this->assertMatchesRegularExpression('/\.dash-alert \.icon \{[^}]*background: #C0392B;/', $css);
        $this->assertMatchesRegularExpression('/\.dash-alert--calm \.icon \{[^}]*background: #6B6F60;/', $css);
        $this->assertMatchesRegularExpression('/\.dash-alert \.title \{[^}]*font-weight: 600;[^}]*font-size: 16px;/', $css);
        $this->assertMatchesRegularExpression('/\.dash-alert \.sub \{[^}]*font-size: 14px;/', $css);
        $this->assertMatchesRegularExpression('/\.dash-alert-btn \{[^}]*--bs-btn-bg: #C0392B;[^}]*--bs-btn-hover-bg: #A93226;/', $css);
        $this->assertMatchesRegularExpression('/\.dash-alert-btn--outline \{[^}]*--bs-btn-bg: #fff;[^}]*--bs-btn-color: #1F2617;[^}]*--bs-btn-border-color: #B5AF9E;/', $css);
        $this->assertMatchesRegularExpression('/\.dash-alert-btn \{[^}]*--bs-btn-border-width: 1\.5px;/', $css);
        $this->assertStringContainsString('.dash-alert .dash-alert-btn:focus-visible', $css, 'A visible keyboard focus style.');
        $this->assertMatchesRegularExpression('/\.dash-alert--urgent\s*\{\s*animation:\s*dashAlertRing 2\.2s ease infinite;/', $css);
        $this->assertMatchesRegularExpression('/prefers-reduced-motion: reduce\)\s*\{\s*\.dash-alert--urgent\s*\{\s*animation:\s*none;/', $css);
    }

    public function testStaffDashboardHasNoThirdLineNotifyFormOrQuickSearch(): void
    {
        $html = $this->staff('staff/dashboard');
        $x    = $this->html($html);

        // The fixture's one size at its reorder point (Pants S): the banner, from reorderSummary().
        $banner = $x->query('//*[contains(concat(" ",@class," ")," dash-alert ")]')->item(0);
        $this->assertNotNull($banner);
        $this->assertSame('1 item needs reordering', $this->bannerText($banner, 'title'));
        $this->assertSame(2, $x->query('.//*[contains(@class,"title") or contains(@class,"sub")]', $banner)->length, 'Title and one breakdown line only.');

        $this->assertStringNotContainsString('Reorder At number', $html);
        $this->assertStringNotContainsString('staff/dashboard/notify', $html);
        $this->assertStringNotContainsString('Notify Owner', $html);
        $this->assertStringNotContainsString('Owner notified', $html);
        $this->assertStringNotContainsString('Quick Search', $html);
        $this->assertSame(0, $x->query('//input[@type="search"]')->length);
        $this->assertSame(1, $x->query('//a[contains(@class,"notification-button")]')->length, 'The bell stays.');

        $source = (string) file_get_contents(APPPATH . 'Config/Routes.php');
        $this->assertStringNotContainsString("'dashboard/notify'", $source, 'The dashboard notify route is gone.');
        $this->assertStringContainsString("'inventory/notify/(:segment)'", $source);
        $this->assertStringContainsString("'reorder-alerts/notify/(:segment)'", $source);
        $this->assertFalse(method_exists(\App\Controllers\Staff\DashboardController::class, 'notifyAdmin'));
    }

    public function testStaffDashboardHasThreeLinkedCards(): void
    {
        $this->sale(1, 30);
        $this->sale(2, 20);
        $this->sale(3, 10);
        $this->db->table('sales_item')->insert(['sales_id' => 3, 'item_id' => 'P-M', 'quantity_sold' => 2, 'selling_price' => 350]);

        $cards = $this->staffCards($this->staff('staff/dashboard'));

        $this->assertCount(3, $cards);
        $this->assertSame(['a', 'a', 'a'], array_column($cards, 'tag'), 'Every card is a real link.');
        $this->assertStringEndsWith('staff/inventory', $cards[0]['href']);
        $this->assertStringEndsWith('staff/sales?tab=receipts', $cards[1]['href']);
        $this->assertStringEndsWith('staff/sales?tab=receipts', $cards[2]['href']);

        $this->assertSame('Total Stock on Hand 30units ›', $cards[0]['text'], '1 + 9 + 20 on hand.');
        $this->assertSame('Sales Today ₱270 3 receipts ›', $cards[1]['text']);
        $this->assertSame('Items Sold Today 5units ›', $cards[2]['text'], 'Three whistles and two pants.');

        $html = $this->staff('staff/dashboard');
        foreach (['Sales Yesterday', 'Transaction Today', 'more than yesterday', 'vs yesterday'] as $gone) {
            $this->assertStringNotContainsString($gone, $html);
        }
        $this->assertSame(0, $this->html($html)->query('//*[contains(concat(" ",@class," ")," dash-stat ")]//i')->length, 'No icons on the cards.');
    }

    public function testStaffSalesTodayCardSaysHowManyReceipts(): void
    {
        $this->assertSame('Sales Today ₱0 No receipts yet ›', $this->staffCards($this->staff('staff/dashboard'))[1]['text']);
        $this->assertSame('Sales Today ₱90 1 receipt ›', $this->staffCards($this->staffDashboard(['salesToday' => 90, 'receiptsToday' => 1]))[1]['text']);
        $this->assertSame('Sales Today ₱1,234 1,200 receipts ›', $this->staffCards($this->staffDashboard(['salesToday' => 1234, 'receiptsToday' => 1200]))[1]['text']);
        $this->assertSame('Items Sold Today 1unit ›', $this->staffCards($this->staffDashboard(['unitsSoldToday' => 1]))[2]['text']);
    }

    public function testStaffTodaysSalesShowsThreeOfTodayNewestFirstAndViewAll(): void
    {
        foreach ([1, 2, 3, 4, 5] as $n) {
            $this->sale($n, $n * 10); // #1001 newest ... #1005 oldest
        }
        // Yesterday's sale is newer in id but not today's: left out.
        $this->db->table('sales_transaction')->insert(['receipt_no' => '0999', 'user_id' => $this->staffId, 'sale_date' => date('Y-m-d 12:00:00', strtotime('-1 day')), 'payment_method' => 'Cash', 'cash_amount' => 90, 'subtotal' => 90, 'total_amount' => 90]);

        $x    = $this->html($this->staff('staff/dashboard'));
        $rows = $x->query('//*[contains(@class,"sale-row")]');

        $this->assertSame(3, $rows->length, 'Three of the five.');
        $metas = [];
        foreach ($rows as $row) {
            $metas[] = trim($x->query('.//*[contains(@class,"meta")]', $row)->item(0)->textContent);
        }
        $this->assertSame([
            '#1001 · ' . date('g:i A', strtotime('-10 minutes')),
            '#1002 · ' . date('g:i A', strtotime('-20 minutes')),
            '#1003 · ' . date('g:i A', strtotime('-30 minutes')),
        ], $metas);
        $this->assertSame('Whistle ×1', trim($x->query('.//*[contains(@class,"name")]', $rows->item(0))->item(0)->textContent));
        $this->assertSame('₱90', trim($x->query('.//*[contains(@class,"amt")]', $rows->item(0))->item(0)->textContent));

        $html = $this->staff('staff/dashboard');
        $this->assertStringNotContainsString('#0999', $html);
        $this->assertStringNotContainsString('Walk-in Customer', $html);
        $this->assertStringNotContainsString('Recent Transactions', $html);

        $link = $x->query('//h2[normalize-space()="Today\'s Sales"]/following-sibling::a[contains(@class,"dash-link")]')->item(0);
        $this->assertNotNull($link, 'A "View all" link next to the heading.');
        $this->assertSame('View all›', trim($link->textContent));
        $this->assertStringEndsWith('staff/sales?tab=receipts', $link->getAttribute('href'));
    }

    public function testStaffTodaysSalesNamesTwoItemsThenSaysHowManyMore(): void
    {
        $this->db->table('sales_transaction')->insert(['receipt_no' => '1007', 'user_id' => $this->staffId, 'sale_date' => date('Y-m-d H:i:s', strtotime('-1 minute')), 'payment_method' => 'Cash', 'cash_amount' => 880, 'subtotal' => 880, 'total_amount' => 880]);
        $id = (int) $this->db->insertID();
        foreach ([['P-S', 1, 350], ['W-1', 2, 90], ['P-M', 1, 350]] as [$item, $qty, $price]) {
            $this->db->table('sales_item')->insert(['sales_id' => $id, 'item_id' => $item, 'quantity_sold' => $qty, 'selling_price' => $price]);
        }

        $x    = $this->html($this->staff('staff/dashboard'));
        $name = $x->query('//*[contains(@class,"sale-row")]//*[contains(@class,"name")]')->item(0);

        $this->assertSame('Pants ×1, Whistle ×2, +1 more', trim($name->textContent));
        $this->assertSame('Pants ×1, Whistle ×2, Pants ×1', $name->getAttribute('title'), 'The full list on hover.');

        $this->assertSame(1, preg_match('/<style>(.*?)<\/style>/s', (string) file_get_contents(APPPATH . 'Views/staff/dashboard.php'), $style));
        $this->assertMatchesRegularExpression('/\.dash-row \.name \{[^}]*white-space: nowrap;[^}]*overflow: hidden;[^}]*text-overflow: ellipsis;/', preg_replace('/\s+/', ' ', $style[1]), 'One line, ellipsis.');
    }

    public function testStaffTodaysSalesEmptyStateLinksToPointOfSale(): void
    {
        $this->sale(1, 60 * 24 + 5); // yesterday: not today's

        $x = $this->html($this->staff('staff/dashboard'));

        $this->assertSame(0, $x->query('//*[contains(@class,"sale-row")]')->length);
        $empty = $x->query('//*[@id="todaysSalesTitle"]/ancestor::section//*[contains(@class,"panel-empty")]')->item(0);
        $this->assertNotNull($empty);
        $this->assertStringContainsString('No sales today yet.', $empty->textContent);
        $link = $x->query('.//a', $empty)->item(0);
        $this->assertSame('Open Point of Sale›', trim($link->textContent));
        $this->assertStringContainsString('dash-link', $link->getAttribute('class'), 'Styled like View all, not default blue.');
        $this->assertStringEndsWith('staff/sales', $link->getAttribute('href'));
        $this->assertSame(0, $x->query('//h2[normalize-space()="Today\'s Sales"]/following-sibling::a')->length, 'No View all with nothing to view.');
    }

    public function testStaffItemsToReorderListsTheMostUrgentOpenSizes(): void
    {
        $this->addSize('Z-0', 'Boots', '9', 0, 4);
        $this->addSize('N-1', 'Lanyard', null, 2, 3);
        $this->addSize('E-1', 'Belt', 'L', 3, 4);             // fourth most urgent: cut
        $this->addSize('O-1', 'Cap', 'M', 0, 3);
        $this->openOrder('SO-1', ['O-1'], date('Y-m-d', strtotime('+3 days')));   // on order: left out
        $this->addSize('D-1', 'Gloves', 'S', 0, 3);
        $this->alertFor('D-1', 'Dismissed', ['hidden_until_recovered' => 1]);    // dismissed: left out

        $x    = $this->html($this->staff('staff/dashboard'));
        $rows = $x->query('//*[contains(@class,"reorder-row")]');

        $this->assertSame(3, $rows->length);
        $seen = [];
        foreach ($rows as $row) {
            $seen[] = [
                trim($x->query('.//*[contains(@class,"name")]', $row)->item(0)->textContent),
                trim($x->query('.//*[contains(@class,"meta")]', $row)->item(0)->textContent),
                trim($x->query('.//*[contains(@class,"status-pill")]', $row)->item(0)->textContent),
                trim($x->query('.//*[contains(@class,"status-pill")]', $row)->item(0)->getAttribute('class')),
            ];
        }
        $this->assertSame([
            ['Boots · Size 9', '0 left · reorder at 4', 'Out of stock', 'status-pill red'],
            ['Pants · Size S', '1 left · reorder at 3', 'At reorder point', 'status-pill amber'],
            ['Lanyard', '2 left · reorder at 3', 'At reorder point', 'status-pill amber'],
        ], $seen);

        $html = $this->staff('staff/dashboard');
        $this->assertStringNotContainsString('Low Stock Items', $html);
        $this->assertStringNotContainsString('Critical', $html);

        $link = $x->query('//h2[normalize-space()="Items to Reorder"]/following-sibling::a[contains(@class,"dash-link")]')->item(0);
        $this->assertNotNull($link);
        $this->assertSame('View all›', trim($link->textContent));
        $this->assertStringEndsWith('staff/reorder-alerts', $link->getAttribute('href'));
    }

    public function testStaffDashboardShowsThreeReorderRowsAndViewAll(): void
    {
        foreach (['L-1', 'L-2', 'L-3', 'L-4', 'L-5'] as $id) {
            $this->addSize($id, 'Low ' . $id, null, 0, 5);
        }
        $x = $this->html($this->staff('staff/dashboard'));

        $this->assertSame(3, $x->query('//*[contains(@class,"reorder-row")]')->length);
        $link = $x->query('//h2[normalize-space()="Items to Reorder"]/following-sibling::a[contains(@class,"dash-link")]')->item(0);
        $this->assertNotNull($link);
        $this->assertStringContainsString('staff/reorder-alerts', $link->getAttribute('href'));
    }

    public function testStaffDashboardHasTwoPanelsAndNoQuickActions(): void
    {
        $html = $this->staff('staff/dashboard');
        $x    = $this->html($html);

        $titles = [];
        foreach ($x->query('//*[contains(@class,"panel-box")]//h2') as $h) {
            $titles[] = trim($h->textContent);
        }
        $this->assertSame(["Today's Sales", 'Items to Reorder'], $titles);
        $this->assertSame(2, $x->query('//*[contains(@class,"col-lg-6")]/*[contains(@class,"panel-box")]')->length, 'Side by side on wide screens, stacked below lg.');

        // The old Items Sold Today panel and Quick Actions are gone (the sidebar has the same links).
        foreach (['Quick Actions', 'Log New Transaction', 'Check Inventory', 'qa-btn', 'sold-track', 'Open POS'] as $gone) {
            $this->assertStringNotContainsString($gone, $html);
        }
    }

    public function testStaffDashboardLinkAndTypeStyles(): void
    {
        $this->assertSame(1, preg_match('/<style>(.*?)<\/style>/s', (string) file_get_contents(APPPATH . 'Views/staff/dashboard.php'), $style));
        $css = preg_replace('/\s+/', ' ', $style[1]);

        // Stat cards: the Owner's.
        $this->assertMatchesRegularExpression('/\.dash-stat \{[^}]*padding: 18px;/', $css);
        $this->assertMatchesRegularExpression('/\.dash-stat \.label \{[^}]*color: #5C6152; font-size: 16px; font-weight: 500;/', $css);
        $this->assertMatchesRegularExpression('/\.dash-stat \.value \{[^}]*font-size: 32px; font-weight: 600;/', $css);
        $this->assertMatchesRegularExpression('/a\.dash-stat:hover \{[^}]*inset 0 0 0 1px #B5AF9E/', $css);
        $this->assertStringContainsString('a.dash-stat:focus-visible', $css);

        // View all / Open Point of Sale.
        $this->assertMatchesRegularExpression('/\.dash-link \{[^}]*min-height: 36px;[^}]*border-radius: 8px;[^}]*background: transparent;[^}]*color: #3B5434; font-size: 14px; font-weight: 500;/', $css);
        $this->assertMatchesRegularExpression('/\.dash-link \.arr \{[^}]*font-size: 16px;[^}]*transition: transform \.15s ease;/', $css);
        $this->assertMatchesRegularExpression('/\.dash-link:hover \{ background: #EEF4EA; \}/', $css);
        $this->assertMatchesRegularExpression('/\.dash-link:hover \.arr \{ transform: translateX\(2px\); \}/', $css);
        $this->assertStringContainsString('.dash-link:focus-visible', $css);

        // Type: panel titles, row names, secondary text, pills.
        $this->assertMatchesRegularExpression('/\.panel-head h2 \{[^}]*font-size: 18px; font-weight: 600;/', $css);
        $this->assertMatchesRegularExpression('/\.dash-row \.name \{[^}]*font-size: 14px; font-weight: 500; color: #1F2617;/', $css);
        $this->assertMatchesRegularExpression('/\.dash-row \.amt \{[^}]*font-size: 14px; font-weight: 600;/', $css);
        $this->assertMatchesRegularExpression('/\.dash-row \.meta \{[^}]*font-size: 13px; font-weight: 400; color: #5C6152;/', $css);
        $this->assertMatchesRegularExpression('/\.dash-row \.status-pill \{[^}]*font-size: 12px; font-weight: 500;/', $css);
    }
}
