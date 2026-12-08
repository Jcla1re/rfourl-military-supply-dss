<?php

namespace Tests\Feature;

use DOMDocument;
use DOMXPath;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\View\View;
use Config\Services;
use Tests\Support\SupplierTrendFixture;

/**
 * Trend Analysis > Suppliers (B4) through the routes: the tab, its PDF and CSV, owner-only access, bad parameters,
 * escaping and CSV formula injection. "Today" is frozen at 2026-12-02 (Time::setTestNow) in every test.
 *
 * @internal
 */
final class SupplierTrendTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use SupplierTrendFixture;

    protected $migrate = false;
    protected $refresh = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSupplierTrend('2026-12-02 10:00:00');
        $this->stItem('A-1', 'SUP-001', 'Shirt');
        $this->stItem('B-1', 'SUP-002', 'Patch');
        $this->stItem('N-1', null, 'Loose');
        $this->stSale('2026-11-03', [['A-1', 2, 500.00], ['B-1', 1, 300.00], ['N-1', 1, 50.00]], 50.00);
        $this->stSale('2026-06-10', [['A-1', 1, 500.00]]);
        $this->stSale('2025-11-20', [['B-1', 2, 300.00]]);
        $this->stOrder('SO-1', 'SUP-001', 'Delivered', '2026-11-08', null, '2026-11-11', [['A-1', 10, 10, 231.00]]);
    }

    protected function tearDown(): void
    {
        Services::resetSingle('renderer');
        $this->tearDownSupplierTrend();
        parent::tearDown();
    }

    private function page(string $query = ''): string
    {
        $result = $this->asOwner()->get('admin/trend-analysis?tab=suppliers' . $query);
        $result->assertStatus(200);

        return (string) $result->response()->getBody();
    }

    /**
     * The Trends page's width comes from the window, never from its content (contain: inline-size). Without it a
     * full-width chart, or the wide Suppliers table, held the main panel wide after the sidebar was collapsed and
     * expanded again (Export CSV, the Top supplier card and the last month cut off). On every tab.
     */
    public function testTheTrendsPageWidthNeverComesFromItsContent(): void
    {
        foreach (['overview', 'products', 'abc', 'projection', 'daily', 'suppliers'] as $tab) {
            $result = $this->asOwner()->get('admin/trend-analysis?tab=' . $tab);
            $result->assertStatus(200);
            $html = (string) $result->response()->getBody();
            $this->assertMatchesRegularExpression('/\.page-wrap\.ta-page\s*\{[^}]*contain:\s*inline-size;[^}]*\}/', $html, $tab);
            $this->assertStringContainsString('<div class="page-wrap ta-page">', $html, $tab . ': the wrapper the rule is for');
        }
    }

    private function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument();
        @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);

        return new DOMXPath($doc);
    }

    public function testTheOwnerGetsTheTabThePdfAndTheCsv(): void
    {
        $html = $this->page();
        $x    = $this->xpath($html);
        $this->assertFalse($x->query('//section[@data-panel="suppliers"]')->item(0)->hasAttribute('hidden'));
        foreach (['Sales by supplier', 'Purchases received by supplier', 'Suppliers ranked by sales', 'Sales in this window', 'Purchases received', 'Top supplier',
            'No main supplier', 'No orders recorded before Nov 8, 2026', 'Jan 1 – Dec 2, 2026', 'Last 12 months', 'Procurement Report &rsaquo; Suppliers'] as $text) {
            $this->assertStringContainsString($text, $html, $text);
        }
        $this->assertStringContainsString("A sale&#039;s discount is shared across its items by amount.", $html);
        $this->assertStringContainsString('₱2,310.00', $html, 'Purchases received: 10 x 231.00.');
        $this->assertNotNull($x->query('//canvas[@id="tsSalesChart"]')->item(0));
        $this->assertNotNull($x->query('//canvas[@id="tsBuyChart"]')->item(0));
        $this->assertStringEndsWith('admin/trend-analysis/suppliers/pdf?group=m', $x->query('//nav[contains(@class,"ta-tabs")]//a[@id="tsExportPdf"]')->item(0)->getAttribute('href'));
        $this->assertStringEndsWith('admin/trend-analysis/suppliers/csv?group=m', $x->query('//nav[contains(@class,"ta-tabs")]//a[@id="tsExportCsv"]')->item(0)->getAttribute('href'));

        $pdf = $this->asOwner()->get('admin/trend-analysis/suppliers/pdf?group=w');
        $pdf->assertStatus(200);
        $this->assertSame('application/pdf', $pdf->response()->getHeaderLine('Content-Type'));
        $this->assertStringStartsWith('%PDF', (string) $pdf->response()->getBody());
        $this->assertStringContainsString('sales-demand-trends-suppliers-w-2026-09-14_2026-12-02.pdf', $pdf->response()->getHeaderLine('Content-Disposition'));

        $csv = $this->asOwner()->get('admin/trend-analysis/suppliers/csv?group=y');
        $csv->assertStatus(200);
        $this->assertStringStartsWith('text/csv', $csv->response()->getHeaderLine('Content-Type'));
        $this->assertStringContainsString('sales-demand-trends-suppliers-y-2025_2026.csv', $csv->response()->getHeaderLine('Content-Disposition'));
    }

    public function testTheYearlyWindowIsLabelledByYears(): void
    {
        $x = $this->xpath($this->page('&group=y'));
        $this->assertSame('2025 – 2026', trim($x->query('//*[@id="tsWindow"]')->item(0)->textContent));
        $this->assertStringContainsString('so far', $this->page('&group=y'), 'The current year is still "so far".');
        $this->assertStringContainsString('"soFar":1', $this->page('&group=y'));

        $views = new class (config('View'), APPPATH . 'Views/', service('locator'), CI_DEBUG, service('logger')) extends View {
            public array $html = [];

            public function render(string $view, ?array $options = null, ?bool $saveData = null): string
            {
                return $this->html[$view] = parent::render($view, $options, $saveData);
            }
        };
        Services::injectMock('renderer', $views);
        $pdf = $this->asOwner()->get('admin/trend-analysis/suppliers/pdf?group=y');
        $this->assertStringContainsString('Window</td><td>2025 – 2026</td>', $views->html['admin/trend_suppliers_pdf']);
        $this->assertStringContainsString('sales-demand-trends-suppliers-y-2025_2026.pdf', $pdf->response()->getHeaderLine('Content-Disposition'));
    }

    public function testTheSupplierIdIsMatchedExactlyAndEncodedInLinks(): void
    {
        $this->stSupplier('SUP-003', 'Archived Co', false, false);
        $this->stSupplier('SUP-004', 'Sample Co', true);
        $this->stSupplier('S&P 1', 'Odd Id Co');

        $selected = fn (string $q) => $this->xpath($this->page('&supplier=' . rawurlencode($q)))->query('//select[@name="supplier"]/option[@selected]')->item(0)->getAttribute('value');
        $this->assertSame('SUP-003', $selected('SUP-003'));
        $this->assertSame('SUP-003', $selected(' SUP-003 '), 'Trimmed first.');
        $this->assertSame('SUP-004', $selected('SUP-004'), 'A sample supplier is a valid id.');
        foreach (['SUP-999', '1', "' OR 1=1", '<script>', 'SUP-0030000', '', 'sup-003', 'all'] as $bad) {
            $this->assertSame('all', $selected($bad), "'{$bad}' falls back to all");
        }
        $this->asOwner()->get('admin/trend-analysis?tab=suppliers&supplier[]=SUP-003')->assertStatus(200);

        $x = $this->xpath($this->page('&supplier=' . rawurlencode('S&P 1') . '&group=w'));
        $this->assertStringContainsString('Odd Id Co', $x->query('//select[@name="supplier"]/option[@selected]')->item(0)->textContent);
        foreach (['tsExportPdf', 'tsExportCsv', 'tsPrev'] as $id) {
            $this->assertStringContainsString('supplier=S%26P+1', $x->query("//a[@id=\"{$id}\"]")->item(0)->getAttribute('href'), $id);
        }
        $this->assertStringContainsString('supplier=S%26P+1', $x->query('//a[@class="ts-latest"]')->item(0)->getAttribute('href'));
        $this->assertSame('S&P 1', $x->query('//select[@name="supplier"]/option[@selected]')->item(0)->getAttribute('value'), 'The select submits the id; the browser encodes it.');
    }

    public function testOneSupplierShowsSalesVsPurchasesReceived(): void
    {
        $html = $this->page('&supplier=SUP-001&group=m');
        $this->assertStringContainsString('Tactical Gear Inc &middot; sales vs purchases received', $html);
        $this->assertStringContainsString('Light bars = no orders recorded yet in that period (orders start Nov 8, 2026).', $html);
        $this->assertNotNull($this->xpath($html)->query('//canvas[@id="tsSingleChart"]')->item(0));
        $this->assertNull($this->xpath($html)->query('//canvas[@id="tsSalesChart"]')->item(0));
        $this->assertStringEndsWith('suppliers/csv?group=m&supplier=SUP-001', $this->xpath($html)->query('//a[@id="tsExportCsv"]')->item(0)->getAttribute('href'), 'The exports keep the supplier.');

        $pdf = $this->asOwner()->get('admin/trend-analysis/suppliers/pdf?supplier=SUP-001');
        $this->assertStringStartsWith('%PDF', (string) $pdf->response()->getBody());
    }

    public function testStaffAreBlockedAndGuestsGoToSignIn(): void
    {
        foreach (['admin/trend-analysis?tab=suppliers', 'admin/trend-analysis/suppliers/pdf', 'admin/trend-analysis/suppliers/csv'] as $url) {
            $this->asStaff()->get($url)->assertRedirectTo(site_url('login'));
            $guest = $this->withSession([])->get($url);
            $guest->assertRedirect();
            $this->assertStringNotContainsString('Suppliers ranked by sales', (string) $guest->response()->getBody());
        }
    }

    public function testBadParametersFallBackToTheDefaults(): void
    {
        foreach (['&group=zzz', '&end=2026-13-45', '&end=yesterday', '&supplier=999', '&supplier=%27%20OR%201%3D1', '&group[]=w', '&end=2099-01-01', '&end=1999-01-01'] as $q) {
            $html = $this->page($q);
            $this->assertStringContainsString('Suppliers ranked by sales', $html, $q);
        }
        $this->assertStringContainsString('Jan 1 – Dec 2, 2026', $this->page('&group=zzz&supplier=nope'));
        foreach (['pdf', 'csv'] as $type) {
            $this->asOwner()->get("admin/trend-analysis/suppliers/{$type}?group=zzz&end=bad&supplier=x")->assertStatus(200);
        }
    }

    public function testTheCsvHasItsColumnsAndDefusesFormulas(): void
    {
        $this->db->table('suppliers')->where('supplier_id', 'SUP-002')->update(['company_name' => '=HYPERLINK("http://x","y")']);
        $body = (string) $this->asOwner()->get('admin/trend-analysis/suppliers/csv?group=m')->response()->getBody();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);
        $lines = array_map('str_getcsv', array_filter(explode("\n", trim(substr($body, 3)))));
        $this->assertSame(['period_start', 'period_end', 'supplier', 'sample', 'archived', 'units_sold', 'sales', 'units_received', 'purchases_received', 'orders_received', 'sample_units_received', 'sample_purchases_received', 'sample_receipts_received', 'sample_units_sold', 'sample_sales'], $lines[0]);
        $this->assertStringContainsString("'=HYPERLINK", $body);
        $this->assertStringNotContainsString(',=HYPERLINK', $body);
        $this->assertStringNotContainsString('₱', $body);

        $nov = array_values(array_filter($lines, static fn ($l) => $l[0] === '2026-11-01' && $l[2] === 'Tactical Gear Inc'))[0];
        $this->assertSame(['2026-11-01', '2026-11-30', 'Tactical Gear Inc', 'no', 'no', '2', '962.96', '10', '2310.00', '1', '', '', '', '', ''], $nov, 'No sample loaded: the sample_* columns are empty.');
        $jun = array_values(array_filter($lines, static fn ($l) => $l[0] === '2026-06-01' && $l[2] === 'Tactical Gear Inc'))[0];
        $this->assertSame(['', '', '', '', '', '', '', ''], array_slice($jun, 7), 'Before orders start: no purchase figure, not 0 (and no sample loaded).');
        $this->assertCount(1 + 12 * 3, $lines, '12 months x (2 suppliers + No main supplier).');
    }

    public function testSupplierNamesAreEscapedOnThePageAndInThePdf(): void
    {
        $evil = '<script>alert("x")</script> Gear';
        $this->db->table('suppliers')->where('supplier_id', 'SUP-001')->update(['company_name' => $evil]);

        $html = $this->page();
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringContainsString('&lt;script&gt;alert', $html);
        $this->assertStringNotContainsString('<script>alert', $this->page('&supplier=SUP-001'));

        $views = new class (config('View'), APPPATH . 'Views/', service('locator'), CI_DEBUG, service('logger')) extends View {
            public array $html = [];

            public function render(string $view, ?array $options = null, ?bool $saveData = null): string
            {
                return $this->html[$view] = parent::render($view, $options, $saveData);
            }
        };
        Services::injectMock('renderer', $views);
        $this->asOwner()->get('admin/trend-analysis/suppliers/pdf');
        $pdfHtml = $views->html['admin/trend_suppliers_pdf'];
        $this->assertStringNotContainsString('<script>alert', $pdfHtml);
        $this->assertStringContainsString('&lt;script&gt;alert', $pdfHtml);
        $this->assertStringContainsString('Sales &amp; Demand Trends — Suppliers', $pdfHtml);
        $this->assertStringContainsString('vs Jan 1 – Dec 2, 2025 (same days)', $pdfHtml);
        $this->assertSame(1, substr_count($pdfHtml, 'Generated'), '"Generated" once, in the footer.');
        $this->assertStringContainsString('<p class="note">Generated ', $pdfHtml);
        $this->assertStringNotContainsString('<td class="k">Generated</td>', $pdfHtml);
    }

    public function testTheNavigationArrowsAndLatest(): void
    {
        $x = $this->xpath($this->page('&group=w'));
        $this->assertSame('span', $x->query('//*[@id="tsNext"]')->item(0)->nodeName, '› is off at the latest window.');
        $this->assertStringContainsString('end=2026-09-13', $x->query('//a[@id="tsPrev"]')->item(0)->getAttribute('href'));

        $x = $this->xpath($this->page('&group=w&end=2026-09-13'));
        $this->assertStringContainsString('Jun 22 – Sep 13, 2026', $x->query('//*[@id="tsWindow"]')->item(0)->textContent);
        $this->assertSame('a', $x->query('//*[@id="tsNext"]')->item(0)->nodeName);

        $x = $this->xpath($this->page('&group=y'));
        $this->assertSame('span', $x->query('//*[@id="tsPrev"]')->item(0)->nodeName);
        $this->assertSame('span', $x->query('//*[@id="tsNext"]')->item(0)->nodeName);
        $this->assertStringContainsString('Sales, all years', $x->query('//*[@id="tsCardSales"]')->item(0)->textContent);
        $this->assertStringContainsString('2026 so far:', $x->query('//*[@id="tsCardSales"]')->item(0)->textContent);
    }
}
