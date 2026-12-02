<?php

use App\Libraries\CashCount;
use App\Libraries\OnceToken;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;
use Tests\Support\AuditFixture;
use Tests\Support\ReorderFixture;

/**
 * Auditing > Cash Count (B3): expected = cash left at the previous count (first: opening float) + cash_amount
 * of the non-voided sales since (Cash + GCash: only the cash part); denominations; note when not exact;
 * "cash left" carries into the next count; saved counts are final (triggers); the owner is alerted only above
 * the threshold, and an email failure never blocks saving.
 *
 * @internal
 */
final class AuditingCashCountTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use ReorderFixture;
    use AuditFixture;

    protected $migrate = false;
    protected $refresh = false;

    private string $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAudit();
        $this->addSize('0712', 'A Pants', 'L', 0, 3);
        $this->logMove('0712', 'MANUAL_ADJUSTMENT', 500, '2026-10-28 18:55:18', 'Opening balance (demo)');
        $this->today = date('Y-m-d');
    }

    protected function tearDown(): void
    {
        $this->tearDownAudit();
        parent::tearDown();
    }

    private function at(string $time): string
    {
        return $this->today . ' ' . $time;
    }

    /** Today's sales: cash 900, Cash + GCash 1,000 (600 cash / 400 GCash), a GCash 250, a voided duplicate, and one from yesterday. */
    private function seedSales(): void
    {
        $this->sell('1770', $this->at('00:05:00'), [['0712', 1, 900]]);
        $this->sell('1771', $this->at('00:06:00'), [['0712', 1, 1000]], ['payment_method' => 'Split', 'cash_amount' => 600, 'gcash_amount' => 400, 'gcash_reference_no' => '1011234567890']);
        $this->sell('1772', $this->at('00:07:00'), [['0712', 1, 250]], ['payment_method' => 'GCash', 'cash_amount' => 0, 'gcash_amount' => 250, 'gcash_reference_no' => '1011234567911', 'user_id' => $this->ownerId]);
        $this->sell('1773', $this->at('00:07:01'), [['0712', 1, 900]], ['voided_at' => $this->at('00:30:00')]);
        $this->sell('1700', date('Y-m-d', strtotime('-1 day')) . ' 15:00:00', [['0712', 1, 5000]]);
    }

    private function save(array $post, ?string $now = null, int $userId = 0): array
    {
        $current = CashCount::current($now);

        return CashCount::save($userId ?: $this->staffId, $post + ['prev_id' => $current['prev'] ? $current['prev']['cash_count_id'] : 0, 'expected' => $current['expected']], $this->onceKey(), $now);
    }

    public function testExpectedIsTheFloatPlusCashFromNonVoidedSalesOnly(): void
    {
        $this->seedSales();
        $c = CashCount::current($this->at('01:00:00'));

        $this->assertTrue($c['first']);
        $this->assertSame([1000.0, 1500.0, 2, 2500.0], [$c['starting'], $c['cash_sales'], $c['receipts'], $c['expected']],
            'Float 1,000 + 900 cash + 600 (the cash part of Cash + GCash); the GCash sale, the voided duplicate and yesterday are left out.');
        $this->assertSame(650.0, $c['gcash_total']);
        $this->assertSame([['reference' => '1011234567890', 'amount' => 400.0, 'receipt_no' => '1771'], ['reference' => '1011234567911', 'amount' => 250.0, 'receipt_no' => '1772']], $c['gcash']);
        $this->assertSame([['name' => 'Ana Cruz', 'receipts' => 2, 'cash' => 1500.0]], $c['cashiers']);
    }

    public function testTheOpeningFloatIsASetting(): void
    {
        $this->asOwner()->post('admin/auditing/settings', ['opening_float' => '2,000', 'alert_threshold' => '100']);
        $this->assertSame([2000.0, 100.0], [CashCount::openingFloat(), CashCount::alertThreshold()]);
        $this->assertSame(2000.0, CashCount::current()['expected']);
        // Staff can't change it.
        try {
            $this->asStaff()->post('admin/auditing/settings', ['opening_float' => '1', 'alert_threshold' => '1']);
        } catch (\Throwable $e) {
        }
        $this->assertSame(2000.0, CashCount::openingFloat());
    }

    public function testCashLeftCarriesIntoTheNextCount(): void
    {
        $this->seedSales();
        // Count 1 at 01:00: 2 x 1000 + 1 x 500 = 2,500, exact. Keep 1,000 in the drawer.
        $r1 = $this->save(['qty_1000' => '2', 'qty_500' => '1', 'cash_left' => '1,000'], $this->at('01:00:00'));
        $this->assertArrayHasKey('id', $r1, json_encode($r1));
        $row = $this->db->table('cash_count')->where('cash_count_id', $r1['id'])->get()->getRowArray();
        $this->assertSame([2500.0, 2500.0, 0.0, 1000.0, 1500.0, 0], [(float) $row['expected_cash'], (float) $row['counted_cash'], (float) $row['difference'], (float) $row['cash_left'], (float) $row['cash_removed'], (int) $row['prev_count_id']]);

        // A sale after it; count 2 starts from the 1,000 left, not the float, and covers only the new sale.
        $this->sell('1774', $this->at('02:00:00'), [['0712', 1, 350]]);
        $c = CashCount::current($this->at('03:00:00'));
        $this->assertSame([false, 1000.0, 350.0, 1350.0, $this->at('01:00:00')], [$c['first'], $c['starting'], $c['cash_sales'], $c['expected'], $c['since']]);

        $r2 = $this->save(['qty_1000' => '1', 'qty_200' => '1', 'qty_100' => '1', 'qty_20' => '2', 'coins' => '5.50', 'cash_left' => '0', 'note' => '₱4.50 short, change error'], $this->at('03:00:00'));
        $row2 = $this->db->table('cash_count')->where('cash_count_id', $r2['id'])->get()->getRowArray();
        $this->assertSame([1345.5, -4.5, (int) $r1['id']], [(float) $row2['counted_cash'], (float) $row2['difference'], (int) $row2['prev_count_id']]);
        $this->assertSame('Short by ₱4.50', CashCount::differenceText(-4.5));
    }

    public function testANoteIsRequiredWhenTheCountIsNotExactAndCashLeftCannotExceedCounted(): void
    {
        $r = $this->save(['qty_500' => '1', 'cash_left' => '500']); // 500 vs 1,000
        $this->assertSame('note', $r['field']);
        $this->assertStringContainsString('short by ₱500.00', $r['error']);
        $this->assertSame(0, $this->db->table('cash_count')->countAllResults());

        $r = $this->save(['qty_1000' => '1', 'cash_left' => '1500']);
        $this->assertSame('cash_left', $r['field']);
        $r = $this->save(['qty_1000' => 'x']);
        $this->assertSame('qty_1000', $r['field']);
        $this->assertSame(0, $this->db->table('cash_count')->countAllResults());

        $r = $this->save(['qty_1000' => '1']); // cash left not typed
        $this->assertSame('cash_left', $r['field'], 'Cash left in drawer is required (it starts empty).');
        $this->assertStringContainsString('Enter the cash left in the drawer', $r['error']);
        $this->assertSame(0, $this->db->table('cash_count')->countAllResults());

        $this->assertArrayHasKey('id', $this->save(['qty_1000' => '1', 'cash_left' => '0']), '0 is an answer.');
    }

    public function testASaleWhileCountingOrAnotherCountSavedFirstIsRefused(): void
    {
        $shown = CashCount::current($this->at('12:00:00'));
        $this->sell('1775', $this->at('12:00:30'), [['0712', 1, 100]]);
        $r = CashCount::save($this->staffId, ['qty_1000' => '1', 'cash_left' => '1000', 'prev_id' => 0, 'expected' => $shown['expected']], $this->onceKey(), $this->at('12:01:00'));
        $this->assertStringContainsString('A sale was made while you were counting', $r['error']);

        $first = $this->save(['qty_1000' => '1', 'qty_100' => '1', 'cash_left' => '1000'], $this->at('12:01:00'));
        $this->assertArrayHasKey('id', $first);
        $r = CashCount::save($this->staffId, ['qty_1000' => '1', 'cash_left' => '1000', 'prev_id' => 0, 'expected' => 1000], $this->onceKey(), $this->at('12:02:00'));
        $this->assertSame(CashCount::MOVED_ON, $r['error'], 'The page was from before the other count.');
        $this->assertSame(1, $this->db->table('cash_count')->countAllResults());
    }

    public function testSavedCountsCannotBeEditedOrDeleted(): void
    {
        $id = $this->save(['qty_1000' => '1', 'cash_left' => '1000'])['id'];
        foreach (['update', 'delete'] as $what) {
            try {
                $q = $this->db->table('cash_count')->where('cash_count_id', $id);
                $what === 'update' ? $q->update(['counted_cash' => 9999, 'note' => 'edited']) : $q->delete();
            } catch (\Throwable $e) {
            }
        }
        $row = $this->db->table('cash_count')->where('cash_count_id', $id)->get()->getRowArray();
        $this->assertSame([1000.0, null], [(float) $row['counted_cash'], $row['note']], 'Still there, unchanged.');
    }

    public function testTheOwnerIsAlertedOnlyAboveTheThreshold(): void
    {
        $this->save(['qty_1000' => '1', 'cash_left' => '1000']);                                 // exact
        $this->save(['qty_1000' => '1', 'qty_20' => '2', 'cash_left' => '1000', 'note' => 'Extra 40']); // over 40 (≤ 50)
        $this->assertSame(0, $this->db->table('notifications')->where('type', 'Cash count')->countAllResults());

        $r = $this->save(['qty_500' => '1', 'qty_200' => '2', 'cash_left' => '900', 'note' => 'Paid delivery fee']); // 900 vs 1,000: short 100
        $this->assertTrue($r['alerted']);
        $n = $this->db->table('notifications')->where('type', 'Cash count')->get()->getRowArray();
        $this->assertSame(['Admin', 'Cash count short by ₱100.00'], [$n['recipient_role'], $n['title']]);
        $this->assertStringContainsString('Paid delivery fee', $n['message']);
    }

    public function testAnEmailFailureNeverBlocksSaving(): void
    {
        Services::injectMock('email', new class () {
            public function __call(string $name, array $args)
            {
                if ($name === 'send') {
                    throw new \RuntimeException('SMTP down');
                }

                return $this;
            }
        });
        $this->db->table('users')->where('user_id', $this->ownerId)->update(['email' => 'owner@example.test']);

        $r = $this->save(['qty_200' => '1', 'cash_left' => '200', 'note' => 'Short']);
        $this->assertArrayHasKey('id', $r);
        $this->assertSame(1, $this->db->table('cash_count')->countAllResults());
        $this->assertSame(1, $this->db->table('notifications')->where('type', 'Cash count')->countAllResults());
    }

    public function testThePageMatchesTheBoardAndSavesOnce(): void
    {
        // Independent of the real time (also just after midnight): a previous count 3 hours ago fixes the
        // period's start, and every sale is placed relative to now.
        $ago = static fn (int $s): string => date('Y-m-d H:i:s', time() - $s);
        $this->db->table('cash_count')->insert(['prev_count_id' => 0, 'count_date' => substr($ago(10800), 0, 10), 'counted_at' => $ago(10800), 'counted_by' => $this->ownerId, 'expected_cash' => 1000, 'counted_cash' => 1000, 'cash_left' => 1000]);
        $this->sell('1770', $ago(600), [['0712', 1, 900]]);
        $this->sell('1771', $ago(500), [['0712', 1, 1000]], ['payment_method' => 'Split', 'cash_amount' => 600, 'gcash_amount' => 400, 'gcash_reference_no' => '1011234567890']);
        $this->sell('1772', $ago(400), [['0712', 1, 250]], ['payment_method' => 'GCash', 'cash_amount' => 0, 'gcash_amount' => 250, 'gcash_reference_no' => '1011234567911']);
        $this->sell('1773', $ago(399), [['0712', 1, 900]], ['voided_at' => $ago(100)]);
        $this->sell('1700', $ago(20000), [['0712', 1, 5000]]); // before the previous count
        $this->logMove('0712', 'RETURN', 1, $ago(10), 'Condition: Good. Reason: Wrong size. Refund action: Refund Issued. Ref: 1770', null, $this->staffId);

        $html = $this->body($this->asStaff()->get('staff/auditing/cash-count'));
        $x    = $this->xpath($html);
        $this->assertStringContainsString('₱2,500.00', $x->query('//span[@id="cashExpected"]')->item(0)->textContent);
        $left = $x->query('//input[@id="cashLeft"]')->item(0);
        $this->assertSame('', $left->getAttribute('value'), 'Cash left in drawer starts empty.');
        $this->assertSame('e.g. 1,000 (usual change money)', $left->getAttribute('placeholder'));
        $this->assertTrue($left->hasAttribute('required'));
        $this->assertStringContainsString('Removed from drawer', $x->query('//span[@id="removedText"]')->item(0)->textContent);
        $this->assertTrue($x->query('//button[@id="saveCash"]')->item(0)->hasAttribute('disabled'), 'Save starts disabled.');
        $this->assertSame(2, $x->query('//ul[@id="gcashList"]/li')->length);
        $this->assertStringContainsString('#1770', $x->query('//div[@id="refundWarning"]')->item(0)->textContent);
        $this->assertSame(6, $x->query('//input[contains(@class,"au-qty")]')->length, '₱1000, 500, 200, 100, 50, 20.');
        $this->assertStringContainsString('lt-back', $html);
        $this->assertSame(0, $x->query('//div[@id="cashSettings"]')->length, 'The settings are the owner\'s.');

        $key  = $this->onceKey();
        $post = ['qty_1000' => '2', 'qty_500' => '1', 'cash_left' => '1000', 'prev_id' => '1', 'expected' => '2500.00', OnceToken::FIELD => $key];
        $this->asStaff()->post('staff/auditing/cash', $post)->assertRedirectTo(site_url('staff/auditing/cash-count'));
        $this->asStaff()->post('staff/auditing/cash', $post);
        $this->assertSame(2, $this->db->table('cash_count')->countAllResults(), 'The earlier count and this one: the same form twice is saved once.');

        $owner = $this->xpath($this->body($this->asOwner()->get('admin/auditing?tab=cash')));
        $this->assertNotNull($owner->query('//div[@id="cashSettings"]')->item(0));
        $this->assertStringContainsString('Exact', $owner->query('//div[@id="cashHistory"]')->item(0)->textContent);
    }

    public function testACountThatIsOverSaysOverByAndSavesAPositiveDifference(): void
    {
        // 1 x 1000 + 2 x 20 = 1,040 against the 1,000 float: over by 40. No note yet: refused, in those words.
        $r = $this->save(['qty_1000' => '1', 'qty_20' => '2', 'cash_left' => '1000']);
        $this->assertSame('note', $r['field']);
        $this->assertStringContainsString('over by ₱40.00', $r['error']);
        $this->assertSame(0, $this->db->table('cash_count')->countAllResults());

        $id  = $this->save(['qty_1000' => '1', 'qty_20' => '2', 'cash_left' => '1000', 'note' => 'Extra 40'])['id'];
        $row = $this->db->table('cash_count')->where('cash_count_id', $id)->get()->getRowArray();
        $this->assertSame([1000.0, 1040.0, 40.0, 40.0], [(float) $row['expected_cash'], (float) $row['counted_cash'], (float) $row['difference'], (float) $row['cash_removed']]);
        $this->assertSame('Over by ₱40.00', CashCount::differenceText(40.0));
        $this->assertSame('Over by ₱0.50', CashCount::differenceText(0.5));

        // On the page: the history shows +40.00, and the correction choice names it "Over by ₱40.00".
        $x = $this->xpath($this->body($this->asStaff()->get('staff/auditing/cash-count')));
        $this->assertSame('+40.00', trim($x->query('//div[@id="cashHistory"]//tbody/tr[1]/td[6]')->item(0)->textContent));
        $this->assertStringContainsString('Over by ₱40.00', $x->query('//select[@id="correctsId"]/option[@value="' . $id . '"]')->item(0)->textContent);
    }

    public function testACorrectionSavesTheLinkAndTheHistoryShowsWhichCountItCorrects(): void
    {
        // No earlier count: the choice isn't offered.
        $x = $this->xpath($this->body($this->asStaff()->get('staff/auditing/cash-count')));
        $this->assertSame(0, $x->query('//select[@id="correctsId"]')->length);

        $first = $this->save(['qty_500' => '1', 'cash_left' => '500', 'note' => 'Short 500?'])['id'];

        // Offered now: "No" first (the default), then the earlier count.
        $x       = $this->xpath($this->body($this->asStaff()->get('staff/auditing/cash-count')));
        $options = $x->query('//select[@id="correctsId"][@name="corrects_id"]/option');
        $this->assertSame(['', (string) $first], [$options->item(0)->getAttribute('value'), $options->item(1)->getAttribute('value')]);
        $this->assertSame('No', trim($options->item(0)->textContent));

        // The correction, sent through the form.
        $c = CashCount::current();
        $this->asStaff()->post('staff/auditing/cash', [
            'qty_500' => '1', 'cash_left' => '500', 'note' => 'Recount: the 500 was in the drawer', 'corrects_id' => (string) $first,
            'prev_id' => (string) $c['prev']['cash_count_id'], 'expected' => number_format($c['expected'], 2, '.', ''), OnceToken::FIELD => $this->onceKey(),
        ])->assertRedirectTo(site_url('staff/auditing/cash-count'));

        $second = (int) $this->db->table('cash_count')->selectMax('cash_count_id', 'id')->get()->getRow()->id;
        $this->assertNotSame((int) $first, $second);
        $this->assertSame((int) $first, (int) $this->db->table('cash_count')->where('cash_count_id', $second)->get()->getRow()->corrects_id);
        $this->assertNull($this->db->table('cash_count')->where('cash_count_id', $first)->get()->getRow()->corrects_id, 'The first count is untouched.');

        // Both histories: the correction's note ends with "(corrects #first)"; the first count's doesn't.
        foreach ([$this->asStaff()->get('staff/auditing/cash-count'), $this->asOwner()->get('admin/auditing?tab=cash')] as $page) {
            $x    = $this->xpath($this->body($page));
            $note = static fn (int $id): string => trim($x->query('//div[@id="cashHistory"]//tbody/tr[td[1][normalize-space()="#' . $id . '"]]/td[9]')->item(0)->textContent);
            $this->assertSame('Recount: the 500 was in the drawer (corrects #' . $first . ')', $note($second));
            $this->assertSame('Short 500?', $note((int) $first));
        }

        // A count that doesn't exist is not linked.
        $c  = CashCount::current();
        $id = CashCount::save($this->staffId, ['qty_500' => '1', 'cash_left' => '500', 'corrects_id' => '99999', 'prev_id' => $c['prev']['cash_count_id'], 'expected' => $c['expected']], $this->onceKey())['id'];
        $this->assertNull($this->db->table('cash_count')->where('cash_count_id', $id)->get()->getRow()->corrects_id);
    }

    public function testStaffSeeOnlyTheirOwnHistory(): void
    {
        $this->save(['qty_1000' => '1', 'cash_left' => '1000'], null, $this->ownerId);
        $this->assertSame([], CashCount::history($this->staffId));
        $this->assertCount(1, CashCount::history(null));
    }
}
