<?php

use App\Libraries\OnceToken;
use App\Libraries\StockCount;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;
use Tests\Support\AuditFixture;
use Tests\Support\ReorderFixture;

/**
 * Auditing > Stock Count (B3): blind counting, drafts, submit locks the numbers forever, reasons,
 * owner approval as RELATIVE changes with STOCK_COUNT log rows, reject, one open count per item,
 * OnceToken on every POST, role checks, owner notification (email failure never blocks).
 *
 * @internal
 */
final class AuditingStockCountTest extends CIUnitTestCase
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
        // A Pants L (stock 14, cost 390), A Shirt M (9), BDU Pants 32 (6, cost 450), Army Bonnet (4, cost 150): Clothes.
        // Boots 42 (7713, a number found nowhere else on the page): Shoes.
        $this->addSize('0712', 'A Pants', 'L', 0, 3, ['unit_cost' => 390]);
        $this->addSize('0713', 'A Shirt', 'M', 0, 3, ['unit_cost' => 100]);
        $this->addSize('0714', 'BDU Pants', '32', 0, 3, ['unit_cost' => 450]);
        $this->addSize('0715', 'Army Bonnet', null, 0, 3, ['unit_cost' => 150]);
        $this->addSize('0800', 'Boots', '42', 0, 3, ['unit_cost' => 1200, 'category' => 'Shoes']);
        foreach (['0712' => 14, '0713' => 9, '0714' => 6, '0715' => 4, '0800' => 7713] as $id => $qty) {
            $this->logMove($id, 'MANUAL_ADJUSTMENT', $qty, '2026-10-28 18:55:18', 'Opening balance (demo)');
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownAudit();
        parent::tearDown();
    }

    private function send(string $role, string $url, array $data = []): \CodeIgniter\Test\TestResponse
    {
        $as = $role === 'owner' ? $this->asOwner() : $this->asStaff();

        return $as->post($url, $data + [OnceToken::FIELD => $this->onceKey()]);
    }

    /** Starts a count as staff (or owner) and returns its id. */
    private function start(string $role = 'staff', string $scope = 'category', string $category = 'Clothes'): int
    {
        $base = $role === 'owner' ? 'admin' : 'staff';
        $this->send($role, $base . '/auditing/count/start', ['scope' => $scope, 'category' => $category]);

        return (int) $this->db->table('stock_count')->selectMax('count_id', 'id')->get()->getRow()->id;
    }

    private function submit(int $id, array $counts, string $role = 'staff'): \CodeIgniter\Test\TestResponse
    {
        $base = $role === 'owner' ? 'admin' : 'staff';

        return $this->send($role, "{$base}/auditing/count/{$id}/save", ['do' => 'submit', 'count' => $counts]);
    }

    private function reasons(int $id, array $byItem, string $role = 'staff'): \CodeIgniter\Test\TestResponse
    {
        $base  = $role === 'owner' ? 'admin' : 'staff';
        $lines = array_column($this->db->table('stock_count_line')->where('count_id', $id)->get()->getResultArray(), 'line_id', 'item_id');
        $post  = [];
        foreach ($byItem as $item => $text) {
            $post[$lines[$item]] = $text;
        }

        return $this->send($role, "{$base}/auditing/count/{$id}/reasons", ['reason' => $post]);
    }

    private function countStatus(int $id): string
    {
        return (string) $this->db->table('stock_count')->where('count_id', $id)->get()->getRow()->status;
    }

    private function stockCountRows(): array
    {
        return $this->db->table('inventory_log')->where('log_type', 'STOCK_COUNT')->orderBy('log_id')->get()->getResultArray();
    }

    /** Board example: staff count Clothes A Pants 13 (14), A Shirt 9 (9), BDU 7 (6), Bonnet 2 (4); reasons sent. */
    private function staffCountWaiting(): int
    {
        $id = $this->start();
        $this->submit($id, ['0712' => '13', '0713' => '9', '0714' => '7', '0715' => '2']);
        $this->reasons($id, ['0712' => 'Damaged, set aside', '0714' => 'Found on the back shelf', '0715' => 'Missing, not found']);

        return $id;
    }

    // ------------------------------------------------------------------ the counting page

    public function testTheCountingPageIsBlindTheExpectedNumbersAreNeverSent(): void
    {
        $id   = $this->start('staff', 'all');
        $html = $this->body($this->asStaff()->get("staff/auditing/count/{$id}"));

        $this->assertStringContainsString('Blind count:', $html);
        $this->assertStringContainsString('Boots', $html, 'The item is listed...');
        $this->assertStringNotContainsString('7713', $html, '...but its stock (7713) is not in the page.');
        $this->assertStringNotContainsString('data-stock', $html);
        $x = $this->xpath($html);
        $this->assertSame(5, $x->query('//input[contains(@class,"au-count-input")]')->length, 'One empty box per item.');
        $this->assertSame(0, $x->query('//input[contains(@class,"au-count-input")][@value!=""]')->length);

        // The owner's own counting page is blind too.
        $own  = $this->start('owner', 'all');
        $html = $this->body($this->asOwner()->get("admin/auditing/count/{$own}"));
        $this->assertStringNotContainsString('7713', $html);
        $this->assertStringNotContainsString('Expected', $html);
    }

    public function testACategoryCountListsOnlyThatCategoryAndTheChipsChangeIt(): void
    {
        $id = $this->start();
        $x  = $this->xpath($this->body($this->asStaff()->get("staff/auditing/count/{$id}")));
        $this->assertSame(4, $x->query('//tr[contains(@class,"au-count-item")]')->length);
        $this->assertStringContainsString('Category: Clothes', $x->query('//div[contains(@class,"au-chips")]')->item(0)->textContent);

        // Typed A Pants 13, then switch to Shoes: the Clothes count is dropped (said in the toast).
        $this->send('staff', "staff/auditing/count/{$id}/save", ['do' => 'draft', 'count' => ['0712' => '13']]);
        $this->assertSame(1, $this->db->table('stock_count_line')->where('count_id', $id)->countAllResults());
        $this->send('staff', "staff/auditing/count/{$id}/save", ['do' => 'scope:category:Shoes', 'count' => ['0712' => '13']]);
        $this->assertSame('Shoes', $this->db->table('stock_count')->where('count_id', $id)->get()->getRow()->category);
        $this->assertSame(0, $this->db->table('stock_count_line')->where('count_id', $id)->countAllResults());
    }

    public function testAScopeChipThatWouldDropCountsAsksFirst(): void
    {
        $id = $this->start('staff', 'all');
        $this->send('staff', "staff/auditing/count/{$id}/save", ['do' => 'draft', 'count' => ['0712' => '13', '0800' => '7']]);
        $html = $this->body($this->asStaff()->get("staff/auditing/count/{$id}"));
        $x    = $this->xpath($html);

        // What the page needs to know which typed counts a chip would drop: each row's category...
        $this->assertSame('Clothes', $x->query('//tr[contains(@class,"au-count-item")][.//input[@name="count[0712]"]]')->item(0)->getAttribute('data-category'));
        $this->assertSame('Shoes', $x->query('//tr[contains(@class,"au-count-item")][.//input[@name="count[0800]"]]')->item(0)->getAttribute('data-category'));
        // ...and each category chip's target.
        $this->assertNotNull($x->query('//button[@name="do"][@value="scope:category:Shoes"]')->item(0));
        // The shared confirm dialog is used (form[data-confirm], set only for a chip that drops counts).
        $this->assertStringContainsString("'Counts for ' + n + ' ' + (n === 1 ? 'item' : 'items') + ' outside the new scope will be removed.', 'Change scope?'", $html);
        $this->assertNull($x->query('//form[@id="countForm"]')->item(0)->getAttribute('data-confirm') ?: null, 'No dialog until a chip asks for one.');
        $this->assertTrue($x->query('//form[@id="countForm"]')->item(0)->hasAttribute('data-submit-once'));

        // Confirmed: the server drops the counts outside the new scope (Shoes keeps Boots only).
        $this->send('staff', "staff/auditing/count/{$id}/save", ['do' => 'scope:category:Shoes', 'count' => ['0712' => '13', '0800' => '7']]);
        $this->assertSame(['0800'], array_column($this->db->table('stock_count_line')->where('count_id', $id)->get()->getResultArray(), 'item_id'));
        $this->assertStringContainsString('1 count outside it was removed', json_encode(session('toast'), JSON_UNESCAPED_UNICODE));
    }

    public function testSaveDraftKeepsTheNumbersOnTheServerAndBlankMeansNotCounted(): void
    {
        $id = $this->start();
        $this->send('staff', "staff/auditing/count/{$id}/save", ['do' => 'draft', 'count' => ['0712' => '13', '0713' => '', '0714' => '0']]);

        $lines = array_column($this->db->table('stock_count_line')->where('count_id', $id)->get()->getResultArray(), 'counted_qty', 'item_id');
        $this->assertSame(['0712' => 13, '0714' => 0], array_map('intval', $lines), 'Blank is not counted; 0 is a count.');
        $this->assertSame(StockCount::DRAFT, $this->countStatus($id));

        // The page shows them again (still without the expected numbers).
        $x = $this->xpath($this->body($this->asStaff()->get("staff/auditing/count/{$id}")));
        $this->assertSame('13', $x->query('//input[@name="count[0712]"]')->item(0)->getAttribute('value'));
        $this->assertSame('', $x->query('//input[@name="count[0713]"]')->item(0)->getAttribute('value'));

        // Clearing a box removes the line; bad numbers are refused and nothing is saved.
        $this->send('staff', "staff/auditing/count/{$id}/save", ['do' => 'draft', 'count' => ['0712' => '', '0714' => '0']]);
        $this->assertSame(1, $this->db->table('stock_count_line')->where('count_id', $id)->countAllResults());
        $this->send('staff', "staff/auditing/count/{$id}/save", ['do' => 'draft', 'count' => ['0714' => '-3']]);
        $this->assertSame(0, (int) $this->db->table('stock_count_line')->where('count_id', $id)->get()->getRow()->counted_qty);
    }

    // ------------------------------------------------------------------ submit

    public function testSubmitFixesTheCountsAndShowsTheDifferences(): void
    {
        $id  = $this->start();
        $res = $this->submit($id, ['0712' => '13', '0713' => '9', '0714' => '7', '0715' => '2', '0800' => '1']);
        $res->assertRedirectTo(site_url("staff/auditing/count/{$id}/review"));

        $this->assertSame(StockCount::REASONS, $this->countStatus($id));
        $lines = array_column(StockCount::lines($id), null, 'item_id');
        $this->assertCount(4, $lines, 'Boots is not in the Clothes scope: ignored.');
        $this->assertSame([14, 13, 390.0], [(int) $lines['0712']['expected_qty'], (int) $lines['0712']['counted_qty'], (float) $lines['0712']['unit_cost']]);
        $this->assertSame(1, (int) $lines['0712']['submitted']);

        $html = $this->body($this->asStaff()->get("staff/auditing/count/{$id}/review"));
        $x    = $this->xpath($html);
        $this->assertSame(['Item', 'Expected', 'Counted', 'Variance (pcs)', 'Reason'], array_map('trim', array_map(static fn ($n) => $n->textContent, iterator_to_array($x->query('//table[@id="countDiff"]//th')))),
            'Staff see quantities only (no ₱ at cost).');
        $this->assertSame(3, $x->query('//input[contains(@class,"au-reason-input")]')->length, 'A reason box for each line with a difference (A Shirt has none).');
        $this->assertStringContainsString('Send to owner', $html);

        // The owner sees the pesos: -1 x 390 + 1 x 450 - 2 x 150 = -240.
        $owner = $this->xpath($this->body($this->asOwner()->get("admin/auditing/count/{$id}/review")));
        $this->assertStringContainsString('Variance (₱)', $owner->query('//table[@id="countDiff"]//thead')->item(0)->textContent);
        $this->assertStringContainsString('-240.00', $owner->query('//tr[@id="countTotal"]')->item(0)->textContent);
        $this->assertStringContainsString('-2', $owner->query('//tr[@id="countTotal"]')->item(0)->textContent);
    }

    public function testSubmitThenResubmitIsRefusedAndTheCountsNeverChange(): void
    {
        $id = $this->start();
        $this->submit($id, ['0712' => '13']);
        $before = $this->db->table('stock_count_line')->where('count_id', $id)->get()->getResultArray();

        // The old counting form sent again (a new one-time key, as from a browser Back + resubmit).
        $res = $this->submit($id, ['0712' => '99']);
        $res->assertRedirectTo(site_url("staff/auditing/count/{$id}/review"));
        $res->assertSessionHas('toast');
        $this->assertStringContainsString(StockCount::ALREADY_SUBMITTED, json_encode(session('toast'), JSON_UNESCAPED_UNICODE));
        // A draft save of a submitted count is refused the same way.
        $this->send('staff', "staff/auditing/count/{$id}/save", ['do' => 'draft', 'count' => ['0712' => '50']]);
        $this->assertSame($before, $this->db->table('stock_count_line')->where('count_id', $id)->get()->getResultArray(), 'The submitted numbers are untouched.');

        // The service refuses as well, whatever the form.
        $this->assertSame(['error' => StockCount::ALREADY_SUBMITTED], StockCount::submit(StockCount::find($id), $this->staffId, 'Staff', ['0712' => '1'], null));
    }

    public function testTheDatabaseRefusesToChangeOrDeleteASubmittedLine(): void
    {
        $id = $this->start();
        $this->submit($id, ['0712' => '13']);
        $line = $this->db->table('stock_count_line')->where('count_id', $id)->get()->getRow();

        foreach ([['counted_qty' => 14], ['expected_qty' => 13], ['item_id' => '0713'], ['unit_cost' => 1]] as $change) {
            try {
                $this->db->table('stock_count_line')->where('line_id', $line->line_id)->update($change);
                $failed = $this->db->error()['code'] !== 0;
            } catch (\Throwable $e) {
                $failed = true;
            }
            $this->assertTrue($failed, 'Refused: ' . key($change));
        }
        try {
            $this->db->table('stock_count_line')->where('line_id', $line->line_id)->delete();
        } catch (\Throwable $e) {
        }
        $after = $this->db->table('stock_count_line')->where('line_id', $line->line_id)->get()->getRow();
        $this->assertSame([13, 14], [(int) $after->counted_qty, (int) $after->expected_qty], 'Still there, unchanged.');

        // The reason may still be added (the counts stay as they are).
        $this->db->table('stock_count_line')->where('line_id', $line->line_id)->update(['reason' => 'Damaged']);
        $this->assertSame('Damaged', $this->db->table('stock_count_line')->where('line_id', $line->line_id)->get()->getRow()->reason);
    }

    public function testGoingBackToTheCountingPageAfterSubmitGoesToTheDifferences(): void
    {
        $id = $this->start();
        $this->submit($id, ['0712' => '13']);

        $this->asStaff()->get("staff/auditing/count/{$id}")->assertRedirectTo(site_url("staff/auditing/count/{$id}/review"));
        $this->asOwner()->get("admin/auditing/count/{$id}")->assertRedirectTo(site_url("admin/auditing/count/{$id}/review"));

        // ...and a draft's differences page goes back to counting (the counter only).
        $draft = $this->start();
        $this->asStaff()->get("staff/auditing/count/{$draft}/review")->assertRedirectTo(site_url("staff/auditing/count/{$draft}"));
    }

    public function testTheSameSubmitFormSentTwiceIsSavedOnce(): void
    {
        $id  = $this->start();
        $key = $this->onceKey();
        $this->asStaff()->post("staff/auditing/count/{$id}/save", ['do' => 'submit', 'count' => ['0712' => '13'], OnceToken::FIELD => $key]);
        $again = $this->asStaff()->post("staff/auditing/count/{$id}/save", ['do' => 'submit', 'count' => ['0712' => '13'], OnceToken::FIELD => $key]);
        $again->assertRedirectTo(site_url("staff/auditing/count/{$id}/review"));
        $this->assertSame(1, $this->db->table('stock_count_line')->where('count_id', $id)->countAllResults());

        // Start a count: the same form twice opens the same draft.
        $k = $this->onceKey();
        $this->asStaff()->post('staff/auditing/count/start', ['scope' => 'all', OnceToken::FIELD => $k]);
        $this->asStaff()->post('staff/auditing/count/start', ['scope' => 'all', OnceToken::FIELD => $k]);
        $this->assertSame(2, $this->db->table('stock_count')->countAllResults(), 'Two counts in all (the first and this one), not three.');
    }

    // ------------------------------------------------------------------ one open count per item

    public function testAnItemCanBeInOnlyOneOpenCount(): void
    {
        $first = $this->start();
        $this->submit($first, ['0712' => '13']); // Reasons needed: A Pants is taken

        $second = $this->start('owner', 'all');
        $x = $this->xpath($this->body($this->asOwner()->get("admin/auditing/count/{$second}")));
        $this->assertStringContainsString("In count #{$first}", $x->query('//tr[contains(@class,"au-count-item")][contains(@data-name,"a pants")]')->item(0)->textContent);
        $this->assertSame(0, $x->query('//input[@name="count[0712]"]')->length, 'No box for it.');

        $res = $this->send('owner', "admin/auditing/count/{$second}/save", ['do' => 'draft', 'count' => ['0712' => '20', '0713' => '9']]);
        $this->assertStringContainsString("skipped: already in count #{$first}", json_encode(session('toast'), JSON_UNESCAPED_UNICODE));
        $this->assertSame(['0713'], array_column($this->db->table('stock_count_line')->where('count_id', $second)->get()->getResultArray(), 'item_id'));

        // Even straight in the database: the UNIQUE open_item_id refuses a second open line.
        try {
            $this->db->table('stock_count_line')->insert(['count_id' => $second, 'item_id' => '0712', 'counted_qty' => 1, 'submitted' => 0, 'open_item_id' => '0712']);
            $refused = $this->db->error()['code'] !== 0;
        } catch (\Throwable $e) {
            $refused = true;
        }
        $this->assertTrue($refused);

        // Once the first count is rejected, A Pants can be counted again.
        $this->reasons($first, ['0712' => 'Damaged']);
        $this->send('owner', "admin/auditing/count/{$first}/reject", ['note' => 'Recount, back shelf missed']);
        $this->send('owner', "admin/auditing/count/{$second}/save", ['do' => 'draft', 'count' => ['0712' => '20', '0713' => '9']]);
        $this->assertSame(2, $this->db->table('stock_count_line')->where('count_id', $second)->countAllResults());
    }

    // ------------------------------------------------------------------ reasons and approval

    public function testReasonsAreRequiredForEveryDifferenceThenTheOwnerIsNotified(): void
    {
        $id = $this->start();
        $this->submit($id, ['0712' => '13', '0713' => '9', '0715' => '2']);

        $this->reasons($id, ['0712' => 'Damaged, set aside', '0715' => '  ']);
        $this->assertSame(StockCount::REASONS, $this->countStatus($id), 'One reason missing: not sent.');
        $this->assertStringContainsString('1 missing', json_encode(session('toast'), JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, $this->db->table('notifications')->where('type', 'Stock count')->countAllResults());

        $this->reasons($id, ['0712' => 'Damaged, set aside', '0715' => 'Missing, not found']);
        $this->assertSame(StockCount::PENDING, $this->countStatus($id));
        $note = $this->db->table('notifications')->where('type', 'Stock count')->get()->getRowArray();
        $this->assertSame('Admin', $note['recipient_role']);
        $this->assertStringContainsString("Stock count #{$id} is waiting for your approval", $note['title']);
        $this->assertSame('/admin/auditing/count/' . $id, $note['link_url']);
        $this->assertSame([14, 9, 4], [$this->stockOf('0712'), $this->stockOf('0713'), $this->stockOf('0715')], 'Nothing changes before approval.');

        // Waiting for owner in the list, the reasons can no longer be changed.
        $this->reasons($id, ['0712' => 'Changed my mind', '0715' => 'x']);
        $this->assertSame('Damaged, set aside', $this->db->table('stock_count_line')->where('count_id', $id)->where('item_id', '0712')->get()->getRow()->reason);
        $this->assertStringContainsString('Waiting for owner', $this->body($this->asStaff()->get('staff/auditing/stock-count')));
    }

    public function testAnEmailFailureNeverBlocksSendingTheCount(): void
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

        $id = $this->staffCountWaiting();
        $this->assertSame(StockCount::PENDING, $this->countStatus($id), 'Saved and sent although the email failed.');
        $this->assertSame(1, $this->db->table('notifications')->where('type', 'Stock count')->countAllResults(), 'The in-app notification is there.');
    }

    public function testApprovingAppliesEachVarianceAsARelativeChangeKeepingSalesSinceTheCount(): void
    {
        $id = $this->staffCountWaiting();
        // After the count: Army Bonnet sold 1 (4 -> 3), A Pants sold 2 (14 -> 12).
        $this->sell('1776', date('Y-m-d H:i:s', time() + 5), [['0715', 1, 250], ['0712', 2, 900]]);

        $review = $this->xpath($this->body($this->asOwner()->get("admin/auditing/count/{$id}/review")));
        $since  = $review->query('//div[@id="movementsSince"]')->item(0)->textContent;
        $this->assertStringContainsString('2 stock movements since this count', $since);
        $this->assertStringContainsString('sales', $since);
        $this->assertStringContainsString('A Pants · Size L: stock 12 now → 11 after approval', $since);

        $this->send('owner', "admin/auditing/count/{$id}/approve")->assertRedirectTo(site_url("admin/auditing/count/{$id}/review"));

        $this->assertSame(StockCount::APPROVED, $this->countStatus($id));
        // Relative: 12 - 1 = 11 (not the counted 13, which would undo the sale); BDU 6 + 1 = 7; Bonnet 3 - 2 = 1; Shirt unchanged.
        $this->assertSame([11, 9, 7, 1], [$this->stockOf('0712'), $this->stockOf('0713'), $this->stockOf('0714'), $this->stockOf('0715')]);

        $rows = $this->stockCountRows();
        $this->assertCount(3, $rows, 'One STOCK_COUNT row per item with a difference.');
        $byItem = array_column($rows, null, 'item_id');
        $this->assertSame([-1, 11, "Count #{$id} · Damaged, set aside"], [(int) $byItem['0712']['quantity_changed'], (int) $byItem['0712']['stock_after_change'], $byItem['0712']['notes']]);
        $this->assertSame((int) $this->ownerId, (int) $byItem['0712']['user_id'], 'Written as the approver.');
        $this->assertSame(0, $this->db->table('stock_count_line')->where('count_id', $id)->where('open_item_id IS NOT NULL', null, false)->countAllResults(), 'The items are free again.');
    }

    public function testApprovingTwiceSubtractsOnce(): void
    {
        $id = $this->staffCountWaiting();
        $this->send('owner', "admin/auditing/count/{$id}/approve");
        $this->send('owner', "admin/auditing/count/{$id}/approve"); // a second click with another key
        $this->assertSame(['error' => 'This count was already reviewed.'], StockCount::approve($id, $this->ownerId, 'Admin', null));

        $this->assertCount(3, $this->stockCountRows());
        $this->assertSame([13, 7, 2], [$this->stockOf('0712'), $this->stockOf('0714'), $this->stockOf('0715')]);

        // The same approve form twice (same key): also once.
        $id2 = $this->start();
        $this->submit($id2, ['0713' => '8']);
        $this->reasons($id2, ['0713' => 'Lost']);
        $key = $this->onceKey();
        $this->asOwner()->post("admin/auditing/count/{$id2}/approve", [OnceToken::FIELD => $key]);
        $this->asOwner()->post("admin/auditing/count/{$id2}/approve", [OnceToken::FIELD => $key]);
        $this->assertSame(8, $this->stockOf('0713'));
    }

    public function testApprovalIsRefusedIfAnyItemWouldGoBelowZeroAndNothingChanges(): void
    {
        $id = $this->staffCountWaiting(); // Bonnet: -2
        $this->sell('1777', date('Y-m-d H:i:s', time() + 5), [['0715', 3, 250]]); // Bonnet 4 -> 1; 1 - 2 would be -1

        $before = [$this->stockOf('0712'), $this->stockOf('0714'), $this->stockOf('0715')];
        $this->send('owner', "admin/auditing/count/{$id}/approve");

        $this->assertSame(StockCount::PENDING, $this->countStatus($id));
        $this->assertSame($before, [$this->stockOf('0712'), $this->stockOf('0714'), $this->stockOf('0715')], 'All or nothing: no item changed.');
        $this->assertSame([], $this->stockCountRows());
        $this->assertStringContainsString('below 0', json_encode(session('toast'), JSON_UNESCAPED_UNICODE));
    }

    public function testStaffCannotApproveOrReject(): void
    {
        $id = $this->staffCountWaiting();

        // No staff route...
        try {
            $this->asStaff()->post("staff/auditing/count/{$id}/approve", [OnceToken::FIELD => $this->onceKey()]);
            $this->fail('Staff have no approve route.');
        } catch (\CodeIgniter\Exceptions\PageNotFoundException $e) {
            $this->assertStringContainsString('approve', $e->getMessage());
        }
        // ...the owner's routes refuse a staff session (role filter)...
        $this->asStaff()->post("admin/auditing/count/{$id}/approve", [OnceToken::FIELD => $this->onceKey()]);
        $this->asStaff()->post("admin/auditing/count/{$id}/reject", ['note' => 'x', OnceToken::FIELD => $this->onceKey()]);
        // ...and the service checks the role itself.
        $this->assertSame(['error' => 'Only the owner can approve a stock count.'], StockCount::approve($id, $this->staffId, 'Staff', null));
        $this->assertSame(['error' => 'Only the owner can reject a stock count.'], StockCount::reject($id, $this->staffId, 'Staff', 'x', null));

        $this->assertSame(StockCount::PENDING, $this->countStatus($id));
        $this->assertSame([14, 6, 4], [$this->stockOf('0712'), $this->stockOf('0714'), $this->stockOf('0715')]);
        $this->assertStringNotContainsString('Approve and update stock', $this->body($this->asStaff()->get("staff/auditing/count/{$id}/review")));
    }

    public function testRejectNeedsANoteAndLeavesStockAlone(): void
    {
        $id = $this->staffCountWaiting();
        $this->send('owner', "admin/auditing/count/{$id}/reject", ['note' => '   ']);
        $this->assertSame(StockCount::PENDING, $this->countStatus($id));

        $this->send('owner', "admin/auditing/count/{$id}/reject", ['note' => 'Recount, back shelf missed']);
        $this->assertSame(StockCount::REJECTED, $this->countStatus($id));
        $this->assertSame([14, 6, 4], [$this->stockOf('0712'), $this->stockOf('0714'), $this->stockOf('0715')]);
        $this->assertSame([], $this->stockCountRows());

        // Exactly once: approving a rejected count is refused.
        $this->send('owner', "admin/auditing/count/{$id}/approve");
        $this->assertSame(StockCount::REJECTED, $this->countStatus($id));
        $this->assertSame([], $this->stockCountRows());

        $list = $this->body($this->asOwner()->get('admin/auditing?tab=count'));
        $this->assertStringContainsString('"Recount, back shelf missed"', $list);
    }

    // ------------------------------------------------------------------ the Reject dialog (RejectCountV1)

    /** The dialog's request: a background POST as the owner. [status, decoded JSON]. */
    private function rejectJson(int $id, string $note, ?string $key = null): array
    {
        $res = $this->asOwner()->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->post("admin/auditing/count/{$id}/reject", ['note' => $note, OnceToken::FIELD => $key ?? $this->onceKey()]);
        $this->withHeaders([]);

        return [$res->response()->getStatusCode(), json_decode($this->body($res), true)];
    }

    public function testTheReviewPageHasRejectButtonAndTheDialogNoNoteBox(): void
    {
        $id = $this->staffCountWaiting();
        $x  = $this->xpath($this->body($this->asOwner()->get("admin/auditing/count/{$id}/review")));

        $btn = $x->query('//button[@id="rejectCount"]')->item(0);
        $this->assertSame('Reject…', trim($btn->textContent));
        $this->assertSame('button', $btn->getAttribute('type'), 'It opens the dialog, it does not post.');
        $this->assertStringContainsString('au-btn-danger', $btn->getAttribute('class'));
        $this->assertSame('Approve and update stock', trim($x->query('//button[@id="approveCount"]')->item(0)->textContent), 'Approve unchanged.');
        $this->assertSame('Approve and update stock?', $x->query('//form[@id="approveForm"]')->item(0)->getAttribute('data-confirm-title'));

        // No note box on the page: it is in the dialog only.
        $this->assertSame(0, $x->query('//div[@id="countReview"]//*[@name="note"]')->length);
        $dlg = '//div[@id="rejectModal"]';
        $this->assertSame("Reject count #{$id}?", trim($x->query("{$dlg}//*[@id='rejectModalTitle']")->item(0)->textContent));
        $this->assertSame("Stock won't change. Ana Cruz can count these items again.", trim($x->query("{$dlg}//p[contains(@class,'confirm-message')]")->item(0)->textContent));
        $this->assertSame('Why are you rejecting it?', trim($x->query("{$dlg}//label[@for='rejectNoteInput']")->item(0)->textContent));
        $note = $x->query("{$dlg}//textarea[@id='rejectNoteInput'][@name='note'][@required]")->item(0);
        $this->assertNotNull($note);
        // The example names the biggest peso difference (BDU Pants: +1 x 450), counted higher than expected.
        $this->assertMatchesRegularExpression('/^e\.g\. Recount the back shelf; BDU Pants.* looks too high$/', $note->getAttribute('placeholder'));
        $this->assertSame('Required. The staff will see this note.', trim($x->query("{$dlg}//*[@id='rejectNoteHint']")->item(0)->textContent));
        $this->assertTrue($x->query("{$dlg}//button[@id='rejectSubmit']")->item(0)->hasAttribute('disabled'), '"Reject count" disabled until there is a note.');
        $this->assertSame('Reject count', trim($x->query("{$dlg}//button[@id='rejectSubmit']")->item(0)->textContent));
        $this->assertSame('Cancel', trim($x->query("{$dlg}//button[@id='rejectCancel']")->item(0)->textContent));
        $form = $x->query("{$dlg}//form[@id='rejectForm']")->item(0);
        $this->assertFalse($form->hasAttribute('data-confirm'), 'No second confirm on top of the dialog (that was the stuck button).');
        $this->assertFalse($form->hasAttribute('data-submit-once'));
        $this->assertSame(1, $x->query("{$dlg}//input[@name='" . OnceToken::FIELD . "']")->length, 'Still a one-time key.');
    }

    public function testAnEmptyNoteIsRefusedTheDialogStaysUsableAndTheSameKeyThenRejects(): void
    {
        $id   = $this->staffCountWaiting();
        $key  = $this->onceKey();
        $keys = $this->db->table('form_submissions')->countAllResults();

        foreach (['', "  \n\t "] as $empty) {
            [$status, $json] = $this->rejectJson($id, $empty, $key);
            $this->assertSame(422, $status);
            $this->assertSame(['error' => 'Add a note saying why the count is rejected.'], $json);
        }
        $this->assertSame(StockCount::PENDING, $this->countStatus($id));
        $this->assertSame($keys, $this->db->table('form_submissions')->countAllResults(), 'The refusal did not use up the one-time key...');

        [$status, $json] = $this->rejectJson($id, '  Recount the back   shelf ', $key);   // ...so the same dialog sends again
        $this->assertSame(200, $status);
        $this->assertSame(['ok' => true, 'redirect' => site_url('admin/auditing?tab=count')], $json);
        $this->assertSame(StockCount::REJECTED, $this->countStatus($id));
        $this->assertSame('Recount the back shelf', $this->db->table('stock_count')->where('count_id', $id)->get()->getRow()->review_note);
        $toast = session('toast');
        $this->assertSame("Count #{$id} rejected.", $toast['title']);
        $this->assertSame('Ana Cruz will see your note.', $toast['message']);
        $this->assertSame([14, 6, 4], [$this->stockOf('0712'), $this->stockOf('0714'), $this->stockOf('0715')], 'Stock unchanged.');

        // The same key again (a double send): already done, nothing changes.
        [$status, $json] = $this->rejectJson($id, 'Something else', $key);
        $this->assertSame([200, true], [$status, $json['ok']]);
        $this->assertSame('Recount the back shelf', $this->db->table('stock_count')->where('count_id', $id)->get()->getRow()->review_note);
    }

    public function testRejectErrorsComeBackToTheDialogAsJson(): void
    {
        $id = $this->staffCountWaiting();
        $this->rejectJson($id, 'Recount');

        // Already reviewed (another tab, a second click with a new key): 409 with the reason.
        [$status, $json] = $this->rejectJson($id, 'Recount again');
        $this->assertSame([409, 'This count was already reviewed.'], [$status, $json['error']]);

        // Signed out (idle): 401 JSON from the filters, never the login page; nothing changes.
        $other = $this->start('staff', 'chosen');
        $this->submit($other, ['0800' => '1']);
        $res = $this->withSession(['isLoggedIn' => true, 'role' => 'Admin', 'user_id' => $this->ownerId, 'username' => 'owner1', 'full_name' => 'Owner One', 'last_activity' => time() - 86400])
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->post("admin/auditing/count/{$other}/reject", ['note' => 'x', OnceToken::FIELD => $this->onceKey()]);
        $this->withHeaders([]);
        $this->assertSame(401, $res->response()->getStatusCode());
        $this->assertTrue(json_decode($this->body($res), true)['signedOut']);
        $this->assertSame(StockCount::REASONS, $this->countStatus($other));

        // Staff can't reject (no such route for staff).
        $this->expectException(\CodeIgniter\Exceptions\PageNotFoundException::class);
        $this->asStaff()->post("staff/auditing/count/{$other}/reject", ['note' => 'x', OnceToken::FIELD => $this->onceKey()]);
    }

    public function testTheOwnersNoteIsShownToTheStaffAndInTheList(): void
    {
        $id = $this->staffCountWaiting();
        $this->rejectJson($id, 'Bath Towel looks too low; recount the back shelf');

        $staffList = $this->xpath($this->body($this->asStaff()->get('staff/auditing/stock-count')));
        $row       = $staffList->query("//tr[@data-count='{$id}']")->item(0);
        $this->assertStringContainsString('Rejected', $row->textContent);
        $this->assertStringContainsString('"Bath Towel looks too low; recount the back shelf"', $row->textContent);

        $review = $this->xpath($this->body($this->asStaff()->get("staff/auditing/count/{$id}/review")));
        $this->assertSame("Owner's note: \"Bath Towel looks too low; recount the back shelf\". Start a recount if needed.", trim($review->query('//*[@id="rejectNote"]')->item(0)->textContent));

        $ownerList = $this->body($this->asOwner()->get('admin/auditing?tab=count'));
        $this->assertStringContainsString('"Bath Towel looks too low; recount the back shelf"', $ownerList);
    }

    public function testWithoutJavaScriptTheRejectFormStillWorks(): void
    {
        $id = $this->staffCountWaiting();
        $this->send('owner', "admin/auditing/count/{$id}/reject", ['note' => ''])->assertRedirectTo(site_url("admin/auditing/count/{$id}/review"));
        $this->assertSame(StockCount::PENDING, $this->countStatus($id));
        $this->send('owner', "admin/auditing/count/{$id}/reject", ['note' => 'Recount'])->assertRedirectTo(site_url('admin/auditing?tab=count'));
        $this->assertSame(StockCount::REJECTED, $this->countStatus($id));
    }

    public function testTheOwnersOwnCountIsAppliedAtOnce(): void
    {
        $id = $this->start('owner', 'chosen');
        $this->submit($id, ['0712' => '13', '0713' => '9'], 'owner');
        $this->assertSame(StockCount::REASONS, $this->countStatus($id));
        $this->assertStringContainsString('Apply count', $this->body($this->asOwner()->get("admin/auditing/count/{$id}/review")));

        $this->reasons($id, ['0712' => 'Damaged, set aside'], 'owner');
        $this->assertSame(StockCount::APPLIED, $this->countStatus($id));
        $this->assertSame(13, $this->stockOf('0712'));
        $this->assertSame("Count #{$id} · Damaged, set aside", $this->stockCountRows()[0]['notes']);
        $this->assertSame(0, $this->db->table('notifications')->where('type', 'Stock count')->countAllResults(), 'No need to tell the owner about their own count.');

        // No differences at all: applied on submit, nothing written.
        $same = $this->start('owner', 'chosen');
        $this->submit($same, ['0713' => '9'], 'owner');
        $this->assertSame(StockCount::APPLIED, $this->countStatus($same));
        $this->assertCount(1, $this->stockCountRows());
    }

    public function testStaffSeeOnlyTheirOwnCounts(): void
    {
        $owners = $this->start('owner', 'all');
        $mine   = $this->start();

        $list = $this->body($this->asStaff()->get('staff/auditing/stock-count'));
        $this->assertStringContainsString('data-count="' . $mine . '"', $list);
        $this->assertStringNotContainsString('data-count="' . $owners . '"', $list);
        $this->asStaff()->get("staff/auditing/count/{$owners}/review")->assertRedirectTo(site_url('staff/auditing/stock-count'));

        $all = $this->body($this->asOwner()->get('admin/auditing?tab=count'));
        $this->assertStringContainsString('data-count="' . $mine . '"', $all);
        $this->assertStringContainsString('data-count="' . $owners . '"', $all);
    }

    // ------------------------------------------------------------------ the list (StockCountListV1)

    /** A count row straight in the table (the list only reads it): status, who counted. */
    private function countRow(string $status, int $by, string $role): int
    {
        $this->db->table('stock_count')->insert([
            'scope' => 'all', 'status' => $status, 'counted_by' => $by, 'counted_role' => $role,
            'started_at' => '2026-11-29 09:00:00', 'submitted_at' => $status === StockCount::DRAFT ? null : '2026-11-29 10:00:00',
            'review_note' => $status === StockCount::REJECTED ? 'Recount the back shelf' : null,
        ]);

        return (int) $this->db->insertID();
    }

    /** Each list row: [count id => [row's data-href, button text, button href, button classes, gray text]]. */
    private function listRows(string $html): array
    {
        $x    = $this->xpath($html);
        $rows = [];
        foreach ($x->query('//table[@id="countList"]//tr[@data-count]') as $tr) {
            $btn  = $x->query('.//td[contains(@class,"au-act")]//a', $tr)->item(0);
            $gray = $x->query('.//td[contains(@class,"au-act")]//span[contains(@class,"au-turn")]', $tr)->item(0);
            $this->assertSame(0, $x->query('.//td[1]//a', $tr)->length, 'The count number is not a link.');
            $this->assertSame(1, $x->query('.//td[1]/strong', $tr)->length, 'The count number is bold text.');
            $rows[(int) $tr->getAttribute('data-count')] = [
                $tr->hasAttribute('data-href') ? $tr->getAttribute('data-href') : null,
                $btn ? trim(str_replace('›', '', $btn->textContent)) : null,
                $btn?->getAttribute('href'),
                $btn ? $btn->getAttribute('class') : null,
                $gray ? trim($gray->textContent) : null,
            ];
        }

        return $rows;
    }

    /** Only the action button opens a count: no row target, no row click script, no row hover / pointer. */
    private function assertRowsAreNotClickable(string $html, array $rows): void
    {
        foreach ($rows as $id => [$rowHref]) {
            $this->assertNull($rowHref, "Row #{$id} has no target of its own.");
        }
        $this->assertStringNotContainsString('au-row-link', $html);
        $this->assertStringNotContainsString('data-href', $html);
        $this->assertDoesNotMatchRegularExpression('/au-table[^{]*tr[^{]*:hover/', $html, 'No row hover background.');
        $this->assertDoesNotMatchRegularExpression('/tr[^{]*\{[^}]*cursor:\s*pointer/', $html, 'No pointer cursor on rows.');
        $this->assertDoesNotMatchRegularExpression('/querySelectorAll\([^)]*countList[^)]*tr/', $html, 'No row click handler.');
    }

    public function testEveryCountRowEndsWithItsNextStepForStaff(): void
    {
        $draft    = $this->countRow(StockCount::DRAFT, $this->staffId, 'Staff');
        $reasons  = $this->countRow(StockCount::REASONS, $this->staffId, 'Staff');
        $pending  = $this->countRow(StockCount::PENDING, $this->staffId, 'Staff');
        $approved = $this->countRow(StockCount::APPROVED, $this->staffId, 'Staff');
        $rejected = $this->countRow(StockCount::REJECTED, $this->staffId, 'Staff');

        $html = $this->body($this->asStaff()->get('staff/auditing/stock-count'));
        $rows = $this->listRows($html);
        $url  = static fn (int $id, string $end = '/review'): string => site_url("staff/auditing/count/{$id}{$end}");

        $this->assertSame('Continue counting', $rows[$draft][1]);
        $this->assertSame($url($draft, ''), $rows[$draft][2], 'A draft goes back to counting.');
        $this->assertSame('Add reasons', $rows[$reasons][1]);
        $this->assertSame($url($reasons), $rows[$reasons][2]);
        foreach ([$draft, $reasons] as $id) {
            $this->assertStringContainsString('btn-success', $rows[$id][3], 'Green: it is the staff member\'s turn.');
        }
        foreach ([$pending, $approved, $rejected] as $id) {
            $this->assertSame('View', $rows[$id][1]);
            $this->assertSame($url($id), $rows[$id][2]);
            $this->assertStringContainsString('au-btn-light', $rows[$id][3], 'White, secondary.');
            $this->assertStringNotContainsString('btn-success', $rows[$id][3]);
        }
        $this->assertRowsAreNotClickable($html, $rows);
        $this->assertSame(7, $this->xpath($html)->query('//table[@id="countList"]//thead//th')->length, 'An action column at the end.');
    }

    public function testTheOwnerReviewsStaffCountsAndSeesWhoseTurnItIs(): void
    {
        $staffDraft   = $this->countRow(StockCount::DRAFT, $this->staffId, 'Staff');
        $staffReasons = $this->countRow(StockCount::REASONS, $this->staffId, 'Staff');
        $waiting      = $this->countRow(StockCount::PENDING, $this->staffId, 'Staff');
        $approved     = $this->countRow(StockCount::APPROVED, $this->staffId, 'Staff');
        $rejected     = $this->countRow(StockCount::REJECTED, $this->staffId, 'Staff');
        $ownDraft     = $this->countRow(StockCount::DRAFT, $this->ownerId, 'Admin');
        $ownReasons   = $this->countRow(StockCount::REASONS, $this->ownerId, 'Admin');
        $applied      = $this->countRow(StockCount::APPLIED, $this->ownerId, 'Admin');

        $html = $this->body($this->asOwner()->get('admin/auditing?tab=count'));
        $rows = $this->listRows($html);
        $url  = static fn (int $id, string $end = '/review'): string => site_url("admin/auditing/count/{$id}{$end}");
        $this->assertRowsAreNotClickable($html, $rows);

        $this->assertSame(['Review', $url($waiting)], [$rows[$waiting][1], $rows[$waiting][2]]);
        $this->assertStringContainsString('btn-success', $rows[$waiting][3]);

        $this->assertSame([null, 'Staff is counting'], [$rows[$staffDraft][1], $rows[$staffDraft][4]], 'Gray text, no button.');
        $this->assertSame([null, 'Staff adds reasons'], [$rows[$staffReasons][1], $rows[$staffReasons][4]]);

        foreach ([$approved, $rejected, $applied] as $id) {
            $this->assertSame(['View', $url($id)], [$rows[$id][1], $rows[$id][2]]);
            $this->assertStringContainsString('au-btn-light', $rows[$id][3]);
        }
        // The owner's own counts: her turn.
        $this->assertSame(['Continue counting', $url($ownDraft, '')], [$rows[$ownDraft][1], $rows[$ownDraft][2]]);
        $this->assertSame(['Add reasons', $url($ownReasons)], [$rows[$ownReasons][1], $rows[$ownReasons][2]]);
    }

    public function testTheDifferencesScreenHasOnlyThePagesBackButton(): void
    {
        $id = $this->staffCountWaiting();
        foreach (['staff', 'admin'] as $base) {
            $as = $base === 'admin' ? $this->asOwner() : $this->asStaff();
            $x  = $this->xpath($this->body($as->get("{$base}/auditing/count/{$id}/review")));
            $this->assertSame(0, $x->query('//div[@id="countReview"]//a[normalize-space()="Back"]')->length, "{$base}: no Back inside the card.");
            $back = $x->query('//a[contains(@class,"lt-back")]');
            $this->assertSame(1, $back->length, "{$base}: the page's ← Back.");
            $this->assertSame(site_url($base === 'admin' ? 'admin/auditing?tab=count' : 'staff/auditing/stock-count'), $back->item(0)->getAttribute('href'));
        }
    }

    public function testSendToOwnerIsDisabledUntilEveryDifferenceHasAReason(): void
    {
        $id = $this->start();
        $this->submit($id, ['0712' => '13', '0713' => '9', '0714' => '7', '0715' => '2']);   // 3 differences
        $page = fn (): \DOMXPath => $this->xpath($this->body($this->asStaff()->get("staff/auditing/count/{$id}/review")));

        $x = $page();
        $this->assertTrue($x->query('//button[@id="sendReasons"]')->item(0)->hasAttribute('disabled'));
        $left = $x->query('//*[@id="reasonsMissing"]')->item(0);
        $this->assertSame('3 of 3 reasons missing', trim($left->textContent));
        $this->assertFalse($left->hasAttribute('hidden'));
        $this->assertSame('3', $left->getAttribute('data-needed'));

        // A reason already there (e.g. typed before a refused send) counts.
        $this->db->table('stock_count_line')->where('count_id', $id)->where('item_id', '0712')->update(['reason' => 'Damaged, set aside']);
        $x = $page();
        $this->assertSame('2 of 3 reasons missing', trim($x->query('//*[@id="reasonsMissing"]')->item(0)->textContent));
        $this->assertTrue($x->query('//button[@id="sendReasons"]')->item(0)->hasAttribute('disabled'));

        // The server still refuses a missing reason (the button is only a help).
        $this->reasons($id, ['0712' => 'Damaged, set aside', '0714' => 'Found on the back shelf', '0715' => '']);
        $this->assertSame(StockCount::REASONS, $this->countStatus($id));

        $this->db->table('stock_count_line')->where('count_id', $id)->whereIn('item_id', ['0714', '0715'])->update(['reason' => 'Found']);
        $x = $page();
        $this->assertFalse($x->query('//button[@id="sendReasons"]')->item(0)->hasAttribute('disabled'), 'All reasons there: enabled.');
        $this->assertTrue($x->query('//*[@id="reasonsMissing"]')->item(0)->hasAttribute('hidden'));
    }

    // ------------------------------------------------------------------ auto-save of reasons

    private function lineOf(int $id, string $item): array
    {
        return $this->db->table('stock_count_line')->where('count_id', $id)->where('item_id', $item)->get()->getRowArray();
    }

    /** POST .../reason as $role (no one-time key unless $extra has one); [status, decoded JSON]. */
    private function autoSave(string $role, int $id, string $item, string $text, array $extra = []): array
    {
        $base = $role === 'owner' ? 'admin' : 'staff';
        $as   = $role === 'owner' ? $this->asOwner() : $this->asStaff();
        $res  = $as->post("{$base}/auditing/count/{$id}/reason", ['line_id' => $this->lineOf($id, $item)['line_id'], 'reason' => $text] + $extra);

        return [$res->response()->getStatusCode(), json_decode($this->body($res), true)];
    }

    public function testAutoSaveSavesOneReasonAndThePageRefillsIt(): void
    {
        $id = $this->start();
        $this->submit($id, ['0712' => '13', '0713' => '9', '0714' => '7', '0715' => '2']); // 3 differences

        [$status, $json] = $this->autoSave('staff', $id, '0712', "  Damaged,\n set   aside ");
        $this->assertSame(200, $status);
        $this->assertSame(['saved' => true, 'line_id' => (int) $this->lineOf($id, '0712')['line_id'], 'reason' => 'Damaged, set aside', 'missing' => 2, 'needed' => 3], $json);
        $this->assertSame('Damaged, set aside', $this->lineOf($id, '0712')['reason'], 'Stored cleaned, like Send does.');
        $this->assertSame(StockCount::REASONS, $this->countStatus($id), 'Auto-save never sends.');

        [, $json] = $this->autoSave('staff', $id, '0712', 'Damaged, set aside');
        $this->assertSame(2, $json['missing'], 'The same text again: no change.');

        // Reload: the saved reason is in its box, the count and Send are right.
        $x   = $this->xpath($this->body($this->asStaff()->get("staff/auditing/count/{$id}/review")));
        $box = $x->query('//input[@id="r-' . $this->lineOf($id, '0712')['line_id'] . '"]')->item(0);
        $this->assertSame('Damaged, set aside', $box->getAttribute('value'));
        $this->assertSame('Damaged, set aside', $box->getAttribute('data-saved'));
        $this->assertSame('off', $box->getAttribute('autocomplete'), 'The browser never refills an old text.');
        $this->assertSame('2 of 3 reasons missing', trim($x->query('//*[@id="reasonsMissing"]')->item(0)->textContent));
        $this->assertTrue($x->query('//button[@id="sendReasons"]')->item(0)->hasAttribute('disabled'));
        $form = $x->query('//form[@id="reasonsForm"]')->item(0);
        $this->assertSame(site_url("staff/auditing/count/{$id}/reason"), $form->getAttribute('data-autosave-url'));
        $this->assertSame(1, $x->query('//*[@id="signedOutNote"][@hidden]')->length, 'The signed-out note is there, hidden.');

        // Clearing a reason is saved too.
        [, $json] = $this->autoSave('staff', $id, '0712', '   ');
        $this->assertSame([true, '', 3], [$json['saved'], $json['reason'], $json['missing']]);
        $this->assertNull($this->lineOf($id, '0712')['reason']);

        // Every reason auto-saved: Send is enabled on reload, and Send goes through.
        foreach (['0712' => 'Damaged, set aside', '0714' => 'Found on the back shelf', '0715' => 'Missing, not found'] as $item => $text) {
            $this->autoSave('staff', $id, $item, $text);
        }
        $x = $this->xpath($this->body($this->asStaff()->get("staff/auditing/count/{$id}/review")));
        $this->assertFalse($x->query('//button[@id="sendReasons"]')->item(0)->hasAttribute('disabled'));
        $this->reasons($id, ['0712' => 'Damaged, set aside', '0714' => 'Found on the back shelf', '0715' => 'Missing, not found']);
        $this->assertSame(StockCount::PENDING, $this->countStatus($id));
    }

    public function testAutoSaveNeverUsesSendsOneTimeKey(): void
    {
        $id = $this->start();
        $this->submit($id, ['0712' => '13', '0715' => '2'], 'staff');
        $before = $this->db->table('form_submissions')->countAllResults();

        // Even with Send's key in the body (the page never sends it), auto-save does not take it.
        $key = $this->onceKey();
        $this->autoSave('staff', $id, '0712', 'Damaged', [OnceToken::FIELD => $key]);
        $this->autoSave('staff', $id, '0715', 'Missing', [OnceToken::FIELD => $key]);
        $this->assertSame($before, $this->db->table('form_submissions')->countAllResults(), 'No one-time key used.');

        $lines = array_column($this->db->table('stock_count_line')->where('count_id', $id)->get()->getResultArray(), 'line_id', 'item_id');
        $this->asStaff()->post("staff/auditing/count/{$id}/reasons", ['reason' => [$lines['0712'] => 'Damaged', $lines['0715'] => 'Missing'], OnceToken::FIELD => $key]);
        $this->assertSame(StockCount::PENDING, $this->countStatus($id), 'Send with that key works.');
    }

    public function testARefusedSendKeepsTheAutoSavedReasonsAndSendWritesWhatItSent(): void
    {
        $id = $this->start();
        $this->submit($id, ['0712' => '13', '0714' => '7', '0715' => '2']);
        $this->autoSave('staff', $id, '0712', 'Damaged');
        $this->autoSave('staff', $id, '0714', 'Found');

        $this->reasons($id, ['0712' => 'Damaged', '0714' => 'Found', '0715' => '']);
        $this->assertSame(StockCount::REASONS, $this->countStatus($id), 'One missing: refused...');
        $this->assertSame(['Damaged', 'Found'], [$this->lineOf($id, '0712')['reason'], $this->lineOf($id, '0714')['reason']], '...and nothing is lost.');

        // Send carries the boxes as they are (newer than the last auto-save): written while still
        // "Reasons needed", then the status changes (the trigger would refuse the other order).
        $this->reasons($id, ['0712' => 'Damaged, set aside', '0714' => 'Found', '0715' => 'Missing']);
        $this->assertSame(StockCount::PENDING, $this->countStatus($id));
        $this->assertSame('Damaged, set aside', $this->lineOf($id, '0712')['reason']);
    }

    public function testAutoSaveIsRefusedOnceTheCountLeavesReasonsNeeded(): void
    {
        // Pending: a late auto-save after Send.
        $pending = $this->staffCountWaiting();
        [$status, $json] = $this->autoSave('staff', $pending, '0712', 'Changed after sending');
        $this->assertSame(409, $status);
        $this->assertStringContainsString('already sent', $json['error']);
        $this->assertArrayNotHasKey('saved', $json);
        $this->assertSame('Damaged, set aside', $this->lineOf($pending, '0712')['reason']);

        // Approved.
        $this->send('owner', "admin/auditing/count/{$pending}/approve");
        $this->assertSame(StockCount::APPROVED, $this->countStatus($pending));
        $this->assertSame(409, $this->autoSave('staff', $pending, '0712', 'x')[0]);

        // Rejected (from Reasons needed).
        $rejected = $this->start('staff', 'chosen');
        $this->submit($rejected, ['0712' => '1']);
        $this->autoSave('staff', $rejected, '0712', 'Lost');
        $this->send('owner', "admin/auditing/count/{$rejected}/reject", ['note' => 'Recount the back shelf']);
        $this->assertSame(StockCount::REJECTED, $this->countStatus($rejected));
        $this->assertSame(409, $this->autoSave('staff', $rejected, '0712', 'Changed')[0]);
        $this->assertSame('Lost', $this->lineOf($rejected, '0712')['reason']);

        // Applied (the owner's own count).
        $applied = $this->start('owner', 'chosen');
        $this->submit($applied, ['0713' => '1'], 'owner');
        $this->reasons($applied, ['0713' => 'Sold, not rung up'], 'owner');
        $this->assertSame(StockCount::APPLIED, $this->countStatus($applied));
        $this->assertSame(409, $this->autoSave('owner', $applied, '0713', 'Changed')[0]);
        $this->assertSame('Sold, not rung up', $this->lineOf($applied, '0713')['reason']);
    }

    public function testOnlyTheCounterCanAutoSaveAndOnlyALineWithADifference(): void
    {
        $staffs = $this->start('staff', 'chosen');
        $this->submit($staffs, ['0712' => '13', '0713' => '9']);
        $owners = $this->start('owner', 'chosen');
        $this->submit($owners, ['0715' => '2'], 'owner');

        $this->assertSame(404, $this->autoSave('staff', $owners, '0715', 'x')[0], "Staff: someone else's count is not found.");
        [$status, $json] = $this->autoSave('owner', $staffs, '0712', 'x');
        $this->assertSame(403, $status, 'The owner cannot write a staff member\'s reasons.');
        $this->assertSame('Only the person who counted can add the reasons.', $json['error']);
        $this->assertNull($this->lineOf($staffs, '0712')['reason']);
        $this->assertNull($this->lineOf($owners, '0715')['reason']);

        $this->assertSame(422, $this->autoSave('staff', $staffs, '0713', 'x')[0], 'A Shirt has no difference.');
        $res = $this->asStaff()->post("staff/auditing/count/{$staffs}/reason", ['line_id' => $this->lineOf($owners, '0715')['line_id'], 'reason' => 'x']);
        $this->assertSame(422, $res->response()->getStatusCode(), "Another count's line.");
        $this->assertNull($this->lineOf($owners, '0715')['reason']);
    }

    public function testASignedOutAutoSaveGets401AndSavesNothing(): void
    {
        $id = $this->start();
        $this->submit($id, ['0712' => '13']);
        $line = $this->lineOf($id, '0712')['line_id'];

        // Idle sign-out reached (the page has not left yet).
        $res = $this->withSession(['isLoggedIn' => true, 'role' => 'Staff', 'user_id' => $this->staffId, 'username' => 'staff1', 'full_name' => 'Ana Cruz', 'last_activity' => time() - 86400])
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->post("staff/auditing/count/{$id}/reason", ['line_id' => $line, 'reason' => 'Damaged']);
        $this->assertSame(401, $res->response()->getStatusCode());
        $json = json_decode($this->body($res), true);
        $this->assertTrue($json['signedOut']);
        $this->assertArrayNotHasKey('saved', $json);

        // Not signed in at all.
        $res = $this->withSession([])->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->post("staff/auditing/count/{$id}/reason", ['line_id' => $line, 'reason' => 'Damaged']);
        $this->assertSame(401, $res->response()->getStatusCode());
        $this->assertNull($this->lineOf($id, '0712')['reason']);
    }

    public function testTheOwnersOwnCountAutoSavesThenApplies(): void
    {
        $id = $this->start('owner', 'chosen');
        $this->submit($id, ['0712' => '13', '0715' => '2'], 'owner');

        [$status, $json] = $this->autoSave('owner', $id, '0712', 'Damaged, set aside');
        $this->assertSame([200, 1], [$status, $json['missing']]);
        $x = $this->xpath($this->body($this->asOwner()->get("admin/auditing/count/{$id}/review")));
        $this->assertSame(site_url("admin/auditing/count/{$id}/reason"), $x->query('//form[@id="reasonsForm"]')->item(0)->getAttribute('data-autosave-url'));
        $this->assertSame('1 of 2 reasons missing', trim($x->query('//*[@id="reasonsMissing"]')->item(0)->textContent));
        $this->assertSame('Apply count', trim($x->query('//button[@id="sendReasons"]')->item(0)->textContent));

        $this->autoSave('owner', $id, '0715', 'Missing, not found');
        $this->reasons($id, ['0712' => 'Damaged, set aside', '0715' => 'Missing, not found'], 'owner');
        $this->assertSame(StockCount::APPLIED, $this->countStatus($id));
        $this->assertSame([13, 2], [$this->stockOf('0712'), $this->stockOf('0715')]);
        $this->assertSame(["Count #{$id} · Damaged, set aside", "Count #{$id} · Missing, not found"], array_column($this->stockCountRows(), 'notes'));
    }

    public function testCancellingADraftFreesTheItems(): void
    {
        $id = $this->start();
        $this->send('staff', "staff/auditing/count/{$id}/save", ['do' => 'draft', 'count' => ['0712' => '13']]);
        $this->send('staff', "staff/auditing/count/{$id}/cancel")->assertRedirectTo(site_url('staff/auditing/stock-count'));

        $this->assertSame(StockCount::CANCELLED, $this->countStatus($id));
        $this->assertSame([], StockCount::openItems());
        $this->asStaff()->get("staff/auditing/count/{$id}")->assertRedirectTo(site_url('staff/auditing/stock-count'));
    }
}
