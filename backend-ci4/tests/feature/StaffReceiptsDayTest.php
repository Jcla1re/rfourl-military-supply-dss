<?php

use CodeIgniter\I18n\Time;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;
use Tests\Support\ReorderFixture;
use Tests\Support\VoidSalesFixture;

/**
 * Staff Point of Sale › Sales & Receipts follows the store's daily logbook: one day at a time, a total
 * row for that day, no week or month figures and no CSV export (least privilege). The Owner's page is
 * unchanged. "Today" is frozen at 2026-12-18 (Asia/Manila). Made-up receipts only.
 *
 * 2026-12-18 (today): #2001 (2 Brass Medals, 240.00), #2002 (1 Patrol Shirt, 250.00 by GCash).
 * 2026-12-15:         #1901 (1 Patrol Shirt, 250.00).
 * 2026-12-17:         no sales.
 * 2026-12-19 (future): #2101, never shown.
 *
 * @internal
 */
final class StaffReceiptsDayTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use ReorderFixture;
    use VoidSalesFixture;

    protected $migrate = false;
    protected $refresh = false;

    private const TODAY = '2026-12-18';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpVoidSales();
        Services::resetSingle('renderer');
        Time::setTestNow(self::TODAY . ' 10:00:00', 'Asia/Manila');

        $this->sale('2001', self::TODAY . ' 09:00:00', [['P-2', 2, 120.0]], ['user_id' => $this->staffId]);
        $this->sale('2002', self::TODAY . ' 09:30:00', [['P-1', 1, 250.0]], ['payment_method' => 'GCash', 'cash_amount' => 0, 'gcash_amount' => 250, 'gcash_reference_no' => 'REF-TEST-1']);
        $this->sale('1901', '2026-12-15 14:00:00', [['P-1', 1, 250.0]]);
        $this->sale('2101', '2026-12-19 08:00:00', [['P-2', 1, 120.0]]);
    }

    protected function tearDown(): void
    {
        Time::setTestNow();
        $this->tearDownVoidSales();
        parent::tearDown();
    }

    private function receipts(string $query = ''): string
    {
        return (string) $this->asStaff()->get('staff/sales?tab=receipts' . $query)->response()->getBody();
    }

    private function dom(string $html): DOMXPath
    {
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);

        return new DOMXPath($dom);
    }

    private static function text(DOMNode $n): string
    {
        return trim(preg_replace('/\s+/u', ' ', $n->textContent));
    }

    /** @return list<string> the receipt numbers listed, as "#2001" */
    private function listed(DOMXPath $x): array
    {
        return array_map(static fn ($n) => self::text($n), iterator_to_array($x->query('//table[contains(@class,"rec-table")]//tbody//span[contains(@class,"rec-receipt-no")]')));
    }

    private function httpStatus(string $url): int
    {
        try {
            return $this->asStaff()->get($url)->response()->getStatusCode();
        } catch (\CodeIgniter\Exceptions\PageNotFoundException) {
            return 404;
        }
    }

    // ---------------------------------------------------------------- no week / month, no CSV

    public function testTheStaffReceiptsPageHasNoWeekOrMonthFiguresAndNoCsvExport(): void
    {
        $html = $this->receipts();

        foreach (['This week', 'This Month', 'Total Sales Today', 'Export CSV', 'export-csv', 'rec-stat'] as $gone) {
            $this->assertStringNotContainsStringIgnoringCase($gone, $html, $gone);
        }
        $this->assertStringContainsString('Export PDF', $html, 'The day PDF stays.');
        $this->assertStringContainsString('Sales &amp; Receipts', $html);
        $this->assertStringContainsString('Transaction History', $html);
    }

    public function testTheStaffCsvUrlIsGoneAndTheOwnersStillWorks(): void
    {
        $this->assertSame(404, $this->httpStatus('staff/sales/export-csv'));
        $this->assertSame(404, $this->httpStatus('staff/sales/export-csv?month=2026-12'), 'No whole month either.');

        $owner = $this->asOwner()->get('admin/sales/export-csv?date=' . self::TODAY)->response();
        $this->assertSame(200, $owner->getStatusCode());
        $this->assertStringStartsWith('text/csv', $owner->getHeaderLine('Content-Type'));
        $this->assertStringContainsString('2001', $owner->getBody());
    }

    // ---------------------------------------------------------------- the total row

    public function testTheTotalRowCountsTheDaysSales(): void
    {
        $x = $this->dom($this->receipts('&date=' . self::TODAY));

        $this->assertSame(['#2002', '#2001'], $this->listed($x), "Today's receipts, newest first.");
        $cells = $x->query('//table[contains(@class,"rec-table")]/tfoot/tr[@id="dayTotal"]/td');
        $this->assertSame(3, $cells->length, 'Label, amount, empty Actions cell.');
        $this->assertSame('8', $cells->item(0)->getAttribute('colspan'), 'The label spans the columns before TOTAL (₱).');
        $this->assertSame('Total for Dec 18, 2026 · 2 receipts', self::text($cells->item(0)), 'No voided note: nothing voided.');
        $this->assertSame('490.00', self::text($cells->item(1)));
        $this->assertStringContainsString('num', $cells->item(1)->getAttribute('class'), 'Right-aligned under TOTAL (₱).');
        $this->assertSame('', self::text($cells->item(2)));
    }

    public function testOneReceiptIsSingularAndAPastDayShowsThatDay(): void
    {
        $x = $this->dom($this->receipts('&date=2026-12-15'));

        $this->assertSame(['#1901'], $this->listed($x), 'Only that day.');
        $this->assertSame('2026-12-15', $x->query('//input[@name="date"]')->item(0)->getAttribute('value'));
        $cells = $x->query('//tfoot/tr[@id="dayTotal"]/td');
        $this->assertSame('Total for Dec 15, 2026 · 1 receipt', self::text($cells->item(0)));
        $this->assertSame('250.00', self::text($cells->item(1)));
        $this->assertStringContainsString('export-pdf?date=2026-12-15', $this->receipts('&date=2026-12-15'), 'The PDF is of the same day.');
    }

    public function testAnEmptyDayHasNoTotalRow(): void
    {
        $x = $this->dom($this->receipts('&date=2026-12-17'));

        $this->assertSame([], $this->listed($x));
        $this->assertSame(0, $x->query('//tfoot')->length, 'No total row.');
        $empty = $x->query('//table[contains(@class,"rec-table")]//tbody/tr/td');
        $this->assertSame(1, $empty->length);
        $this->assertSame('No sales on this day.', self::text($empty->item(0)));
        $this->assertSame('10', $empty->item(0)->getAttribute('colspan'), 'Spans every column.');
    }

    // ---------------------------------------------------------------- dates

    /** @return array<string, array{0: string}> */
    public static function badDates(): array
    {
        return ['missing' => [''], 'words' => ['&date=abc'], 'impossible' => ['&date=2026-13-40'], 'Feb 30' => ['&date=2026-02-30'], 'future' => ['&date=2026-12-19'], 'far future' => ['&date=2030-01-01'], 'array' => ['&date[]=2026-12-15']];
    }

    /** @dataProvider badDates */
    public function testABadOrFutureDateFallsBackToToday(string $query): void
    {
        $x = $this->dom($this->receipts($query));

        $this->assertSame(['#2002', '#2001'], $this->listed($x), "Today's receipts; never the future sale #2101.");
        $input = $x->query('//input[@name="date"]')->item(0);
        $this->assertSame(self::TODAY, $input->getAttribute('value'));
        $this->assertSame(self::TODAY, $input->getAttribute('max'), 'The picker stops at today.');
        $this->assertSame('Total for Dec 18, 2026 · 2 receipts', self::text($x->query('//tfoot/tr[@id="dayTotal"]/td')->item(0)));

        $pdf = $this->asStaff()->get('staff/sales/export-pdf?' . ltrim($query, '&'))->response();
        $this->assertSame(200, $pdf->getStatusCode());
        $this->assertStringStartsWith('application/pdf', $pdf->getHeaderLine('Content-Type'));
        $this->assertStringContainsString('sales-' . self::TODAY . '.pdf', $pdf->getHeaderLine('Content-Disposition'), 'The PDF falls back to today too.');
    }

    public function testThePdfKeepsAValidPastDate(): void
    {
        $pdf = $this->asStaff()->get('staff/sales/export-pdf?date=2026-12-15')->response();
        $this->assertStringContainsString('sales-2026-12-15.pdf', $pdf->getHeaderLine('Content-Disposition'));
    }

    public function testTodayIsManilaNotUtc(): void
    {
        // 00:30 on Dec 19 in Manila is still Dec 18 in UTC: the page must already be on Dec 19.
        Time::setTestNow('2026-12-19 00:30:00', 'Asia/Manila');
        $x = $this->dom($this->receipts());

        $this->assertSame('2026-12-19', $x->query('//input[@name="date"]')->item(0)->getAttribute('value'));
        $this->assertSame(['#2101'], $this->listed($x));
    }

    // ---------------------------------------------------------------- peso sign, receipt number, View receipt

    public function testThePesoSignIsOnlyInTheHeaders(): void
    {
        $x       = $this->dom($this->receipts('&date=' . self::TODAY));
        $headers = array_map(static fn ($n) => mb_strtoupper(self::text($n)), iterator_to_array($x->query('//table[contains(@class,"rec-table")]/thead//th')));

        foreach (['PRICE (₱)', 'DISCOUNT (₱)', 'CASH (₱)', 'GCASH (₱)', 'TOTAL (₱)'] as $h) {
            $this->assertContains($h, $headers);
        }
        $this->assertSame('ACTIONS', end($headers), 'Visually hidden, still read out.');
        $this->assertSame(1, $x->query('//table[contains(@class,"rec-table")]/thead//th[last()]/span[contains(@class,"visually-hidden")]')->length);

        $cells = $x->query('//table[contains(@class,"rec-table")]/tbody//td | //table[contains(@class,"rec-table")]/tfoot//td');
        $this->assertGreaterThan(0, $cells->length);
        foreach ($cells as $td) {
            $this->assertStringNotContainsString('₱', $td->textContent);
        }
        $row = $x->query('//table[contains(@class,"rec-table")]/tbody/tr')->item(0); // #2002, GCash
        $this->assertSame(['—', '—', '250.00 Ref: REF-TEST-1', '250.00'], array_map(fn ($i) => self::text($x->query('td', $row)->item($i)), [5, 6, 7, 8]), 'Discount and Cash empty, plain numbers.');
    }

    public function testEachRowHasAViewReceiptButtonAndTheNumberIsNotALink(): void
    {
        $x    = $this->dom($this->receipts('&date=' . self::TODAY));
        $rows = $x->query('//table[contains(@class,"rec-table")]/tbody/tr');

        $this->assertSame(2, $rows->length);
        foreach ($rows as $row) {
            $no  = self::text($x->query('.//span[contains(@class,"rec-receipt-no")]', $row)->item(0));
            $btn = $x->query('.//button[contains(@class,"view-receipt-btn")]', $row);
            $this->assertSame(1, $btn->length, $no);
            $this->assertSame('View receipt', self::text($btn->item(0)));
            $this->assertSame('button', $btn->item(0)->getAttribute('type'));
            $this->assertSame('View receipt ' . $no, $btn->item(0)->getAttribute('aria-label'));
            $this->assertSame(ltrim($no, '#'), json_decode($btn->item(0)->getAttribute('data-receipt'), true)['receipt_no'], 'Opens this row\'s receipt.');
            $this->assertSame(0, $x->query('.//td[1]//a', $row)->length, 'The receipt number is plain text.');
        }
        $this->assertSame(0, $x->query('//*[contains(@class,"view-receipt-link")]')->length);
        $html = $this->receipts();
        $this->assertStringContainsString("document.querySelectorAll('.view-receipt-btn')", $html, 'The buttons open the existing popup.');
        $this->assertStringContainsString('id="historyReceiptModal"', $html);
    }

    // ---------------------------------------------------------------- the Owner's page is unchanged

    public function testTheOwnersReceiptsPageStillHasItsThreeCards(): void
    {
        $html = (string) $this->asOwner()->get('admin/sales?tab=receipts&date=' . self::TODAY)->response()->getBody();
        $x    = $this->dom($html);

        $labels = array_map(static fn ($n) => self::text($n), iterator_to_array($x->query('//div[contains(@class,"rec-stat")]//div[contains(@class,"small")]')));
        $this->assertSame(['Total Sales Today', 'This week', 'This Month'], $labels);
        $this->assertSame(2, $x->query('//a[contains(@class,"view-receipt-link")]')->length, 'The Owner keeps the receipt-number link.');
        $this->assertStringContainsString('admin/sales/export-csv', $html, 'And the CSV export.');
    }
}
