<?php

use App\Libraries\StockCard;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\AuditFixture;
use Tests\Support\ReorderFixture;

/**
 * Auditing > Stock Card (B3): brought-forward / opening balance, every movement type with its reference
 * (receipt, PO · DR, count no.), in / out / balance, the closing check against current stock, the
 * go-live note from the first log row, staff without pesos, PDF and CSV, and the shared date button.
 *
 * @internal
 */
final class AuditingStockCardTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use ReorderFixture;
    use AuditFixture;

    protected $migrate = false;
    protected $refresh = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAudit();
        $this->addSize('0712', 'A Pants', 'L', 0, 3, ['unit_cost' => 390]);
        $this->addSize('0999', 'Unmoved Cap', null, 5, 3);

        // The board's card: opening 12 (Oct 28), then November.
        $this->logMove('0712', 'MANUAL_ADJUSTMENT', 12, '2026-10-28 18:55:18', 'Opening balance (demo)');
        $this->sell('1733', '2026-11-10 01:59:00', [['0712', 1, 900]]);
        $this->db->table('stock_order')->insert(['so_id' => 'SO-7', 'supplier_id' => 'SUP-001', 'status' => 'Delivered', 'po_number' => 'PO-2026-0007', 'dr_number' => 'DR-2026-0002']);
        $this->logMove('0712', 'RESTOCK', 6, '2026-11-14 15:20:00', 'Received from stock order SO-7', 'SO-7');
        $this->sell('1757', '2026-11-15 16:08:00', [['0712', 2, 900]]);
        $this->logMove('0712', 'RETURN', 1, '2026-11-18 10:12:00', 'Condition: Good. Reason: Wrong size. Refund action: Refund Issued. Ref: 1757', null, $this->staffId);
        $this->logMove('0712', 'DAMAGED_LOST', -1, '2026-11-20 09:00:00', 'Condition: Torn. Seam split. Est. loss: ₱390', null, $this->staffId);
        $this->db->table('stock_count')->insert(['count_id' => 3, 'scope' => 'chosen', 'status' => 'Applied', 'counted_by' => $this->ownerId]);
        $this->logMove('0712', 'STOCK_COUNT', -1, '2026-11-29 18:40:00', 'Count #3 · Damaged, set aside');
    }

    protected function tearDown(): void
    {
        $this->tearDownAudit();
        parent::tearDown();
    }

    public function testTheCardShowsEveryMovementWithReferencesAndTheRunningBalance(): void
    {
        $card = StockCard::build('0712', '2026-11-01', '2026-11-30');

        $this->assertSame('Balance brought forward (Oct 31, 2026)', $card['forward_label']);
        $this->assertSame(12, $card['forward']);
        $rows = array_map(static fn ($r) => [$r['label'], $r['reference'], $r['in'], $r['out'], $r['balance'], $r['note']], $card['rows']);
        $this->assertSame([
            ['Sale', 'Receipt #1733', null, 1, 11, '—'],
            ['Delivery', 'PO-2026-0007 · DR-2026-0002', 6, null, 17, '—'],
            ['Sale', 'Receipt #1757', null, 2, 15, '—'],
            ['Customer return', 'Receipt #1757', 1, null, 16, 'Wrong size · Refund issued'],
            ['Damaged/lost', '—', null, 1, 15, 'Condition: Torn. Seam split. Est. loss: ₱390'],
            ['Stock count', 'Count #3', null, 1, 14, 'Applied · Damaged, set aside'],
        ], $rows);
        $this->assertSame([7, 5, 14, 14, true, false], [$card['in'], $card['out'], $card['closing'], $card['current_stock'], $card['matches'], $card['log_mismatch']]);
        $this->assertSame('Ana Cruz', $card['rows'][0]['by']);
    }

    public function testTheOpeningBalanceIsTheFirstRowWhenTheRangeStartsBeforeIt(): void
    {
        $card = StockCard::build('0712', '2026-10-01', '2026-10-31');
        $this->assertSame('Opening balance (Oct 28, 2026)', $card['forward_label']);
        $this->assertSame(12, $card['forward']);
        $this->assertSame([], $card['rows']);
        $this->assertNull($card['matches'], 'Stock moved after the range: nothing to compare.');
        $this->assertStringContainsString('Stock moved after this range (6 movements); current stock is 14.', StockCard::checkText($card));
    }

    public function testAMismatchWithCurrentStockIsWarnedAbout(): void
    {
        $this->db->table('products')->where('item_id', '0712')->update(['current_stock' => 20]); // changed without a log row
        $card = StockCard::build('0712', '2026-11-01', '2026-11-30');
        $this->assertTrue($card['log_mismatch']);
        $this->assertFalse($card['matches']);

        $x = $this->xpath($this->body($this->asOwner()->get('admin/auditing?tab=card&item=0712&from=2026-11-01&to=2026-11-30')));
        $this->assertStringContainsString('the log says 14 but current stock is 20', $x->query('//div[@id="cardMismatch"]')->item(0)->textContent);
        $this->assertStringNotContainsString('✓', $x->query('//td[@id="cardCheck"]')->item(0)->textContent);
    }

    public function testTheOwnerPageMatchesTheBoard(): void
    {
        $html = $this->body($this->asOwner()->get('admin/auditing?tab=card&item=0712&from=2026-11-01&to=2026-11-30'));
        $x    = $this->xpath($html);

        $this->assertSame(['Stock Card', 'Stock Count', 'Cash Count'], array_map(static fn ($n) => trim($n->textContent), iterator_to_array($x->query('//nav[contains(@class,"au-tabs")]/a'))));
        $this->assertStringContainsString('active', $x->query('//nav[contains(@class,"au-tabs")]/a')->item(0)->getAttribute('class'));
        $this->assertSame(['Date & time', 'Type', 'Reference', 'In', 'Out', 'Balance', 'By', 'Note'], array_map(static fn ($n) => trim($n->textContent), iterator_to_array($x->query('//table[@id="cardTable"]//th'))));
        $this->assertSame(6, $x->query('//tr[contains(@class,"au-move")]')->length);
        $this->assertStringContainsString('Balance brought forward (Oct 31, 2026)', $x->query('//tr[@id="cardForward"]')->item(0)->textContent);
        $total = preg_replace('/\s+/', ' ', $x->query('//tr[@id="cardTotal"]')->item(0)->textContent);
        $this->assertStringContainsString('Brought forward 12 · In 7 · Out 5', $total);
        $this->assertStringContainsString('Closing balance = current stock ✓', $total);
        // Go-live comes from the first inventory_log row, not a fixed date.
        $this->assertStringContainsString('Stock movements are recorded from go-live (Oct 28, 2026).', $x->query('//div[@id="goLiveNote"]')->item(0)->textContent);
        $this->assertStringContainsString('A Pants · Size L · #0712', $x->query('//input[@id="auItem"]')->item(0)->getAttribute('value'));
        $this->assertSame('active', trim(str_replace('nav-link', '', $x->query('//a[@data-tooltip="Auditing"]')->item(0)->getAttribute('class'))));
    }

    public function testTheGoLiveDateFollowsTheLog(): void
    {
        $this->db->table('inventory_log')->insert(['item_id' => '0999', 'log_type' => 'MANUAL_ADJUSTMENT', 'quantity_changed' => 5, 'stock_after_change' => 5, 'notes' => 'Opening balance (stock count)', 'timestamp' => '2026-09-01 08:00:00']);
        $this->assertSame('2026-09-01', StockCard::goLive());
        $this->assertStringContainsString('(Sep 1, 2026)', StockCard::goLiveNote(StockCard::goLive()));
    }

    public function testTheDateButtonIsTheSharedOneAndKeepsTheItem(): void
    {
        $x = $this->xpath($this->body($this->asOwner()->get('admin/auditing?tab=card&item=0712')));
        $this->assertSame('This month', trim($x->query('//span[@id="rpRangeName"]')->item(0)->textContent));
        $href = $x->query('//ul[@id="rpRangeMenu"]//a[@data-preset="last_month"]')->item(0)->getAttribute('href');
        $this->assertStringContainsString('tab=card', $href);
        $this->assertStringContainsString('item=0712', $href);
        $this->assertSame('0712', $x->query('//form[@id="rpFilter"]/input[@name="item"]')->item(0)->getAttribute('value'));
    }

    public function testStaffSeeTheCardWithoutPesos(): void
    {
        $html = $this->body($this->asStaff()->get('staff/auditing/stock-card?item=0712&from=2026-11-01&to=2026-11-30'));
        $this->assertStringContainsString('Condition: Torn. Seam split', $html);
        $this->assertStringNotContainsString('₱', strip_tags(preg_replace('#<(script|style)\b.*?</\1>#s', '', $html)), 'No peso amount anywhere on the staff card.');
        $this->assertStringContainsString('lt-back', $html, 'The Log Transaction Back button.');
        $this->assertStringNotContainsString('<nav class="au-tabs"', $html, 'Staff screens have no owner tabs.');
    }

    public function testPdfAndCsvExports(): void
    {
        $csv = $this->body($this->asOwner()->get('admin/auditing/card/csv?item=0712&from=2026-11-01&to=2026-11-30'));
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $rows = array_map(static fn ($l) => str_getcsv($l, ',', '"', '\\'), explode("\n", trim(substr($csv, 3))));
        $this->assertSame(['Date & time', 'Type', 'Reference', 'In', 'Out', 'Balance', 'By', 'Note'], $rows[1]);
        $this->assertSame(['Balance brought forward (Oct 31, 2026)', '', '', '', '', '12', '', ''], $rows[2]);
        $this->assertSame(['2026-11-14 15:20', 'Delivery', 'PO-2026-0007 · DR-2026-0002', '6', '', '17', 'Owner One', '—'], $rows[4]);
        $this->assertSame('Closing balance = current stock ✓', $rows[9][7]);

        $pdf = $this->asStaff()->get('staff/auditing/card/pdf?item=0712&from=2026-11-01&to=2026-11-30');
        $this->assertStringStartsWith('%PDF', $this->body($pdf));
        $this->assertStringContainsString('stock-card-0712-2026-11-01-to-2026-11-30.pdf', $pdf->response()->getHeaderLine('Content-Disposition'));

        // No item: back to the card with a message.
        $this->asOwner()->get('admin/auditing/card/csv')->assertRedirectTo(site_url('admin/auditing?tab=card'));
    }

    public function testAnItemWithNoMovementsAndAnUnknownItem(): void
    {
        $card = StockCard::build('0999', '2026-11-01', '2026-11-30');
        $this->assertSame([5, [], true], [$card['forward'], $card['rows'], $card['no_movements']]);
        $this->assertNull(StockCard::build('NOPE', '2026-11-01', '2026-11-30'));
        $this->assertStringContainsString('That item was not found', $this->body($this->asOwner()->get('admin/auditing?tab=card&item=NOPE')));
    }

    public function testStaffLogTransactionHasTheThreeNewOptions(): void
    {
        $x = $this->xpath($this->body($this->asStaff()->get('staff/log-transaction')));
        $cards = array_map(static fn ($n) => trim(preg_replace('/\s+/', ' ', $n->textContent)), iterator_to_array($x->query('//a[contains(@class,"lt-type-card")]')));
        $this->assertContains('Stock Count Count items on the shelf; the owner approves', $cards);
        $this->assertContains('End-of-Day Cash Count Count the drawer before closing', $cards);
        $this->assertContains('Stock Card See an item’s in-and-out history', $cards);
        $this->assertContains('Manual Adjustment Fix one item when you already know why', $cards);
        $this->assertSame(site_url('staff/auditing/stock-count'), $x->query('//a[@id="ltStockCount"]')->item(0)->getAttribute('href'));
        $this->assertSame(site_url('staff/auditing/cash-count'), $x->query('//a[@id="ltCashCount"]')->item(0)->getAttribute('href'));
        $this->assertSame(site_url('staff/auditing/stock-card'), $x->query('//a[@id="ltStockCard"]')->item(0)->getAttribute('href'));
        // No staff sidebar link.
        $this->assertSame(0, $x->query('//nav//a[contains(@href,"auditing")] | //aside//a[contains(@href,"auditing")]')->length);
    }
}
