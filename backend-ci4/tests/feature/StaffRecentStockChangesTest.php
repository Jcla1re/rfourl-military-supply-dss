<?php

use App\Libraries\StockCard;
use CodeIgniter\I18n\Time;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\AuditFixture;
use Tests\Support\ReorderFixture;

/**
 * Staff > Log Transaction, "Recent stock changes": no sales or voids; a delivery's rows as one group
 * (PO label, summed +X); an approved count as one group; single rows with a signed change and
 * "N left after"; returns with their receipt; never a peso amount for staff; unreadable or empty
 * notes leave nothing raw and no stray separators; everyone's changes (the Owner's too); at most 10.
 * All data here is made up.
 *
 * @internal
 */
final class StaffRecentStockChangesTest extends CIUnitTestCase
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
        Time::setTestNow('2026-12-18 12:00:00');
        $this->setUpAudit();
        $this->addSize('T-1', 'Test Towel', null, 0, 3);
        $this->addSize('T-2', 'Test Cloth', 'M', 0, 3);
        $this->addSize('T-3', 'Test Buckle', null, 0, 3);
    }

    protected function tearDown(): void
    {
        $this->tearDownAudit();
        Time::setTestNow();
        parent::tearDown();
    }

    /** The list's rows as [title, amount, line 2, line 3], whitespace collapsed. */
    private function rows(?string $html = null): array
    {
        $x    = $this->xpath($html ?? $this->page());
        $text = static fn ($n) => trim((string) preg_replace('/\s+/u', ' ', $n->textContent));
        $rows = [];
        foreach ($x->query('//ul[@id="ltChanges"]/li') as $li) {
            $rows[] = array_map(static fn ($cls) => $text($x->query('.//*[contains(concat(" ", @class, " "), " ' . $cls . ' ")]', $li)->item(0)), ['what', 'amt', 'line2', 'line3']);
        }

        return $rows;
    }

    private function page(): string
    {
        $result = $this->asStaff()->get('staff/log-transaction');
        $result->assertStatus(200);

        return $this->body($result);
    }

    public function testSalesAndVoidedSalesAreNotListed(): void
    {
        $this->logMove('T-1', 'MANUAL_ADJUSTMENT', 10, '2026-12-01 09:00:00', 'Reason: Data Entry Error', null, $this->staffId);
        $this->sell('9001', '2026-12-02 10:00:00', [['T-1', 2, 100]]);
        $this->logMove('T-1', 'SALE_VOID', 2, '2026-12-02 11:00:00', 'Duplicate sale #9002 voided, duplicate of #9001');

        $page = $this->page();
        $rows = $this->rows($page);

        $this->assertCount(1, $rows);
        $this->assertSame('Manual Adjustment · Data entry error · 10 left after', $rows[0][2]);
        $this->assertStringNotContainsString('sales_id', $page);
        $this->assertStringNotContainsString('voided', $page);
    }

    public function testADeliveryIsOneGroupWithItsPoLabelAndTotal(): void
    {
        $this->db->table('stock_order')->insert(['so_id' => 'SO-T1', 'supplier_id' => 'SUP-001', 'status' => 'Delivered', 'po_number' => 'PO-TEST-0001', 'dr_number' => 'DR-TEST-0001']);
        $this->logMove('T-1', 'RESTOCK', 20, '2026-12-17 15:05:00', 'Received from stock order SO-T1', 'SO-T1', $this->ownerId);
        $this->logMove('T-2', 'RESTOCK', 20, '2026-12-17 15:05:00', 'Received from stock order SO-T1', 'SO-T1', $this->ownerId);
        $this->logMove('T-3', 'RESTOCK', 5, '2026-12-17 15:05:00', 'Received from stock order SO-T1', 'SO-T1', $this->ownerId);

        $this->assertSame([[
            'PO-TEST-0001',
            '+45',
            'Restock · Test Buckle ×5, Test Cloth (Size M) ×20, +1 more',
            'Dec 17, 3:05 PM · by Owner One',
        ]], $this->rows());
        $this->assertSame(1, substr_count(implode(' ', $this->rows()[0]), 'PO-TEST-0001'), 'The PO label is in the title only.');
    }

    public function testADeliveryLargerThanTheRowsReadIsStillWhole(): void
    {
        $this->db->table('stock_order')->insert(['so_id' => 'SO-T2', 'supplier_id' => 'SUP-001', 'status' => 'Delivered', 'po_number' => 'PO-TEST-0002']);
        for ($i = 1; $i <= 105; $i++) {
            $this->addSize('B-' . $i, 'Bulk Item ' . $i, null, 0, 3);
            $this->logMove('B-' . $i, 'RESTOCK', 2, '2026-12-10 08:00:00', 'Received from stock order SO-T2', 'SO-T2');
        }

        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertSame(['PO-TEST-0002', '+210'], array_slice($rows[0], 0, 2));
    }

    public function testAnApprovedCountIsOneGroup(): void
    {
        $this->db->table('stock_count')->insert(['count_id' => 7, 'scope' => 'chosen', 'status' => 'Applied', 'counted_by' => $this->staffId]);
        $this->logMove('T-1', 'MANUAL_ADJUSTMENT', 10, '2026-12-01 09:00:00', 'Opening balance (demo)');
        $this->logMove('T-2', 'MANUAL_ADJUSTMENT', 10, '2026-12-01 09:00:00', 'Opening balance (demo)');
        $this->logMove('T-3', 'MANUAL_ADJUSTMENT', 10, '2026-12-01 09:00:00', 'Opening balance (demo)');
        $this->logMove('T-1', 'STOCK_COUNT', -7, '2026-12-16 21:34:00', 'Count #7 · Missing, not found');
        $this->logMove('T-2', 'STOCK_COUNT', 2, '2026-12-16 21:34:00', 'Count #7 · Found on another shelf');
        $this->logMove('T-3', 'STOCK_COUNT', -1, '2026-12-16 21:34:00', 'Count #7');

        $rows = $this->rows();
        $this->assertSame([
            'Count #7',
            '3 items',
            'Stock Count · Approved · Test Buckle −1, Test Cloth (Size M) +2, +1 more',
            'Dec 16, 9:34 PM · by Owner One',
        ], $rows[0]);
        $this->assertCount(4, $rows, 'The count, then the three opening rows.');
        $this->assertSame(1, $this->xpath($this->page())->query('//li[1]//span[contains(@class,"amt") and contains(@class,"is-count")]')->length, 'Several items: grey "N items".');
    }

    public function testACountThatChangedOneItemShowsItsSignedChange(): void
    {
        $this->db->table('stock_count')->insert(['count_id' => 8, 'scope' => 'chosen', 'status' => 'Applied', 'counted_by' => $this->staffId]);
        $this->db->table('stock_count')->insert(['count_id' => 9, 'scope' => 'chosen', 'status' => 'Applied', 'counted_by' => $this->staffId]);
        $this->logMove('T-1', 'MANUAL_ADJUSTMENT', 10, '2026-12-01 09:00:00', 'Opening balance (demo)');
        $this->logMove('T-1', 'STOCK_COUNT', -7, '2026-12-16 21:34:00', 'Count #8 · Missing');
        $this->logMove('T-2', 'STOCK_COUNT', 2, '2026-12-17 21:34:00', 'Count #9');

        $page = $this->page();
        $this->assertSame([
            ['Count #9', '+2', 'Stock Count · Approved · Test Cloth (Size M) +2', 'Dec 17, 9:34 PM · by Owner One'],
            ['Count #8', "−7", "Stock Count · Approved · Test Towel −7", 'Dec 16, 9:34 PM · by Owner One'],
        ], array_slice($this->rows($page), 0, 2));
        $x = $this->xpath($page);
        $this->assertSame(1, $x->query('//li[1]//span[contains(@class,"amt") and contains(@class,"is-up")]')->length);
        $this->assertSame(1, $x->query('//li[2]//span[contains(@class,"amt") and contains(@class,"is-down")]')->length);
        $this->assertSame(1, $x->query('//li[2]//span[contains(@class,"dot") and contains(@class,"is-count")]')->length, 'The icon stays the count one.');
    }

    public function testTheListUsesTheRealMinusSign(): void
    {
        $this->db->table('stock_count')->insert(['count_id' => 4, 'scope' => 'chosen', 'status' => 'Applied', 'counted_by' => $this->staffId]);
        $this->logMove('T-1', 'MANUAL_ADJUSTMENT', 10, '2026-12-01 09:00:00', 'Opening balance (demo)');
        $this->logMove('T-2', 'MANUAL_ADJUSTMENT', 10, '2026-12-01 09:00:00', 'Opening balance (demo)');
        $this->logMove('T-1', 'STOCK_COUNT', -7, '2026-12-16 21:34:00', 'Count #4');
        $this->logMove('T-2', 'STOCK_COUNT', -2, '2026-12-16 21:34:00', 'Count #4');
        $this->logMove('T-1', 'DAMAGED_LOST', -1, '2026-12-17 09:00:00', 'Condition: Lost.', null, $this->staffId);
        $this->logMove('T-3', 'DAMAGED_LOST', -1, '2026-12-17 10:00:00', 'Condition: Lost.', null, $this->staffId); // bad data: below 0

        $rows = $this->rows();
        $this->assertSame(['−1', 'Damaged / Lost · Lost · −1 left after'], [$rows[0][1], $rows[0][2]]);
        $this->assertSame('−1', $rows[1][1]);
        $this->assertSame('Stock Count · Approved · Test Cloth (Size M) −2, Test Towel −7', $rows[2][2]);
        foreach ($rows as $r) {
            $this->assertDoesNotMatchRegularExpression('/-\d/', $r[1] . ' ' . $r[2], 'No hyphen before a number.');
        }
    }

    public function testSingleRowsShowTheSignedChangeAndTheStockLeft(): void
    {
        $this->logMove('T-2', 'MANUAL_ADJUSTMENT', 3, '2026-12-17 08:00:00', 'Reason: Physical Count Mismatch. Staff: Test Person', null, $this->staffId);
        $this->logMove('T-2', 'RETURN', 1, '2026-12-18 08:42:00', 'Condition: Passed Inspection. Reason: Wrong Size. Refund action: Exchange. Ref: 9001', null, $this->staffId);
        $this->logMove('T-2', 'DAMAGED_LOST', -1, '2026-12-18 09:10:00', null, null, $this->staffId);

        $this->assertSame([
            ['Test Cloth (Size M)', '−1', 'Damaged / Lost · 3 left after', 'Dec 18, 9:10 AM · by Ana Cruz'],
            ['Test Cloth (Size M)', '+1', 'Customer Return · Receipt #9001 · Passed inspection · 4 left after', 'Dec 18, 8:42 AM · by Ana Cruz'],
            ['Test Cloth (Size M)', '+3', 'Manual Adjustment · Physical count mismatch · 3 left after', 'Dec 17, 8:00 AM · by Ana Cruz'],
        ], $this->rows());
    }

    public function testFreeTextNotesAreNeverShownSoNoAmountIs(): void
    {
        $this->logMove('T-1', 'MANUAL_ADJUSTMENT', 20, '2026-12-01 09:00:00', 'Opening balance (demo)');
        $this->logMove('T-1', 'DAMAGED_LOST', -1, '2026-12-18 09:10:00', 'Condition: Damaged. Torn packaging qqx, cost 390. Est. loss: ₱1,390.50', null, $this->staffId);
        $this->logMove('T-1', 'DAMAGED_LOST', -1, '2026-12-18 09:11:00', 'Condition: Lost. Fell in water qqx (₱250), about 250 pesos. Est. loss: PHP 250', null, $this->staffId);
        $this->logMove('T-1', 'DAMAGED_LOST', -1, '2026-12-18 09:12:00', 'Condition: Expired. . Est. loss: ₱5', null, $this->staffId);
        // A condition that is not one of the form's choices is free text too.
        $this->logMove('T-1', 'DAMAGED_LOST', -1, '2026-12-18 09:13:00', 'Condition: Worth ₱80 qqx. Est. loss: ₱80', null, $this->staffId);
        $this->logMove('T-1', 'MANUAL_ADJUSTMENT', 1, '2026-12-18 09:14:00', 'Reason: Data Entry Error. Staff: qqx paid ₱20', null, $this->staffId);

        $page = $this->page();
        $rows = $this->rows($page);

        $this->assertSame([
            'Manual Adjustment · Data entry error · 17 left after',
            'Damaged / Lost · 16 left after',
            'Damaged / Lost · Expired · 17 left after',
            'Damaged / Lost · Lost · 18 left after',
            'Damaged / Lost · Damaged · 19 left after',
        ], array_column(array_slice($rows, 0, 5), 2));
        $this->assertStringNotContainsString('qqx', $page, 'No part of the typed notes is shown.');
        foreach (['₱', 'Est. loss', '390', '250', '80', 'PHP', 'pesos', 'Torn', 'water'] as $text) {
            $this->assertStringNotContainsString($text, implode(' ', array_column($rows, 2)), $text);
        }
    }

    public function testNotesWithNoReadableReferenceShowNothingRaw(): void
    {
        $this->logMove('T-1', 'RETURN', 1, '2026-12-15 10:00:00', 'old free text note zzq', null, $this->staffId);
        $this->logMove('T-1', 'MANUAL_ADJUSTMENT', 2, '2026-12-15 11:00:00', 'seeded row zzq');
        $this->logMove('T-1', 'STOCK_COUNT', -1, '2026-12-15 12:00:00', 'counted zzq');
        $this->logMove('T-2', 'RESTOCK', 4, '2026-12-15 13:00:00', 'legacy delivery zzq');
        $this->logMove('T-2', 'DAMAGED_LOST', -1, '2026-12-15 14:00:00', 'damaged zzq ₱99');

        $page = $this->page();
        $this->assertStringNotContainsString('zzq', $page);
        $this->assertStringNotContainsString('₱', implode(' ', array_column($this->rows($page), 2)));
        $this->assertSame([
            'Damaged / Lost · 3 left after',
            'Restock · 4 left after',
            'Stock Count · 2 left after',
            'Manual Adjustment · 3 left after',
            'Customer Return · 1 left after',
        ], array_column($this->rows($page), 2));
    }

    public function testEmptyNotesLeaveNoStraySeparator(): void
    {
        $this->logMove('T-1', 'MANUAL_ADJUSTMENT', 5, '2026-12-15 10:00:00', '', null, $this->staffId);
        $this->logMove('T-1', 'DAMAGED_LOST', -1, '2026-12-15 11:00:00', 'Condition: —.', null, $this->staffId);
        $this->logMove('T-1', 'RETURN', 1, '2026-12-15 12:00:00', 'Condition: —. Reason: —. Refund action: —', null, $this->staffId);

        $lines = array_column($this->rows(), 2);
        $this->assertSame(['Customer Return · 5 left after', 'Damaged / Lost · 4 left after', 'Manual Adjustment · 5 left after'], $lines);
        foreach ($lines as $l) {
            $this->assertStringNotContainsString('·  ·', $l);
            $this->assertStringNotContainsString('. .', $l);
            $this->assertStringNotContainsString('—', $l);
        }
    }

    public function testTheOwnersChangesAreListedForStaff(): void
    {
        $this->logMove('T-1', 'MANUAL_ADJUSTMENT', 4, '2026-12-14 17:20:00', 'Manual adjustment via Inventory screen (Restock)', null, $this->ownerId);
        $this->logMove('T-2', 'MANUAL_ADJUSTMENT', 6, '2026-12-14 17:25:00', 'Initial stock on item creation', null, $this->ownerId);

        $this->assertSame([
            ['Test Cloth (Size M)', '+6', 'Manual Adjustment · New item · 6 left after', 'Dec 14, 5:25 PM · by Owner One'],
            ['Test Towel', '+4', 'Manual Adjustment · Restock · 4 left after', 'Dec 14, 5:20 PM · by Owner One'],
        ], $this->rows());
    }

    public function testAtMostTenGroupsNewestFirst(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $this->logMove('T-1', 'MANUAL_ADJUSTMENT', $i, sprintf('2026-12-%02d 09:00:00', $i), 'Reason: Data Entry Error', null, $this->staffId);
        }
        // Same time: the later row (higher log_id) comes first.
        $this->logMove('T-2', 'MANUAL_ADJUSTMENT', 1, '2026-12-12 09:00:00', 'Reason: Data Entry Error', null, $this->staffId);

        $rows = $this->rows();
        $this->assertCount(10, $rows);
        $this->assertSame(['+1', '+12', '+11'], array_column(array_slice($rows, 0, 3), 1));
        $this->assertSame('Test Cloth (Size M)', $rows[0][0]);
    }

    public function testThePageLinksToTheStockCardAndKeepsTheEmptyState(): void
    {
        $page = $this->page();
        $x    = $this->xpath($page);

        $this->assertSame('Recent stock changes', trim($x->query('//h2[@id="ltRecentTitle"]')->item(0)->textContent));
        $this->assertSame(site_url('staff/auditing/stock-card'), $x->query('//a[@id="ltFullHistory"]')->item(0)->getAttribute('href'));
        $this->assertStringContainsString('No transactions yet. Pick a type above to log one.', $page);
        $this->assertSame(['Record a stock change', 'Checks'], array_map(static fn ($n) => trim($n->textContent), iterator_to_array($x->query('//h2[contains(@class,"lt-label")]'))));
        $this->assertSame(4, $x->query('//div[contains(@class,"lt-types--4")]/a[contains(@class,"lt-type-card")]')->length);
        $this->assertSame(3, $x->query('//div[contains(@class,"lt-types--3")]/a[contains(@class,"lt-type-card")]')->length);
        $this->assertSame(0, $x->query('//a[contains(@class,"lt-type-card")]//i[not(ancestor::*[@aria-hidden="true"])]')->length, 'Card icons are hidden from screen readers.');
        $this->assertSame(1, $x->query('//a[@href="' . site_url('staff/log-transaction/return') . '"]//i[contains(@class,"bi-arrow-return-left")]')->length);
    }

    public function testAlertsAreAnnounced(): void
    {
        $page = $this->body($this->withSession(['isLoggedIn' => true, 'role' => 'Staff', 'user_id' => $this->staffId, 'full_name' => 'Ana Cruz', 'last_activity' => time(), 'success' => 'Saved.', '__ci_vars' => ['success' => 'new']])->get('staff/log-transaction'));

        $this->assertStringContainsString('<div class="alert alert-success" role="status">Saved.</div>', $page);
    }

    /** The stock card reads the same for owner and staff after references()/describe() became public. */
    public function testTheStockCardIsUnchanged(): void
    {
        $this->logMove('T-1', 'MANUAL_ADJUSTMENT', 12, '2026-10-28 18:55:18', 'Opening balance (demo)');
        $this->sell('9101', '2026-11-10 01:59:00', [['T-1', 1, 900]]);
        $this->db->table('stock_order')->insert(['so_id' => 'SO-T3', 'supplier_id' => 'SUP-001', 'status' => 'Delivered', 'po_number' => 'PO-TEST-0003', 'dr_number' => 'DR-TEST-0003']);
        $this->logMove('T-1', 'RESTOCK', 6, '2026-11-14 15:20:00', 'Received from stock order SO-T3', 'SO-T3');
        $this->logMove('T-1', 'RETURN', 1, '2026-11-18 10:12:00', 'Condition: Good. Reason: Wrong size. Refund action: Refund Issued. Ref: 9101', null, $this->staffId);
        $this->logMove('T-1', 'DAMAGED_LOST', -1, '2026-11-20 09:00:00', 'Condition: Torn. Seam split. Est. loss: ₱390', null, $this->staffId);
        $this->db->table('stock_count')->insert(['count_id' => 3, 'scope' => 'chosen', 'status' => 'Applied', 'counted_by' => $this->ownerId]);
        $this->logMove('T-1', 'STOCK_COUNT', -1, '2026-11-29 18:40:00', 'Count #3 · Damaged, set aside');

        $expected = static fn (string $damagedNote) => [
            ['Sale', 'Receipt #9101', null, 1, 11, '—', 'Ana Cruz'],
            ['Delivery', 'PO-TEST-0003 · DR-TEST-0003', 6, null, 17, '—', 'Owner One'],
            ['Customer return', 'Receipt #9101', 1, null, 18, 'Wrong size · Refund issued', 'Ana Cruz'],
            ['Damaged/lost', '—', null, 1, 17, $damagedNote, 'Ana Cruz'],
            ['Stock count', 'Count #3', null, 1, 16, 'Applied · Damaged, set aside', 'Owner One'],
        ];
        $read = static fn (array $card) => array_map(static fn ($r) => [$r['label'], $r['reference'], $r['in'], $r['out'], $r['balance'], $r['note'], $r['by']], $card['rows']);

        $owner = StockCard::build('T-1', '2026-11-01', '2026-11-30');
        $staff = StockCard::build('T-1', '2026-11-01', '2026-11-30', true);
        $this->assertSame($expected('Condition: Torn. Seam split. Est. loss: ₱390'), $read($owner));
        $this->assertSame($expected('Condition: Torn. Seam split'), $read($staff));
        $this->assertSame([12, 7, 3, 16], [$owner['forward'], $owner['in'], $owner['out'], $owner['closing']]);
        $this->assertSame(array_diff_key($owner, ['rows' => 1]), array_diff_key($staff, ['rows' => 1]));
    }
}
