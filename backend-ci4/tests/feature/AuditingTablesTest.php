<?php

use App\Database\Migrations\AddStockCountToInventoryLogType;
use App\Database\Migrations\CreateCashCount;
use App\Database\Migrations\CreateStockCount;
use App\Libraries\AuditTables;
use App\Libraries\DuplicateSaleVoid;
use App\Libraries\StockCount;
use App\Models\InventoryLogModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\AuditFixture;
use Tests\Support\ReorderFixture;

/**
 * The Auditing tables (B3): the migrations and their triggers, the demo:reset path (drop the add-only
 * tables, then the migrations bring them back empty with their triggers), the seed commands' clear path,
 * and every reader of inventory_log.log_type with STOCK_COUNT in the log.
 *
 * @internal
 */
final class AuditingTablesTest extends CIUnitTestCase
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
        $this->addSize('0712', 'A Pants', 'L', 0, 3);
    }

    protected function tearDown(): void
    {
        $this->tearDownAudit();
        parent::tearDown();
    }

    private function fillAuditTables(): void
    {
        $this->db->table('stock_count')->insert(['scope' => 'all', 'status' => 'Pending', 'counted_by' => $this->staffId]);
        $this->db->table('stock_count_line')->insert(['count_id' => 1, 'item_id' => '0712', 'counted_qty' => 3, 'expected_qty' => 4, 'submitted' => 1, 'open_item_id' => '0712']);
        $this->db->table('cash_count')->insert(['prev_count_id' => 0, 'count_date' => '2026-11-30', 'counted_at' => '2026-11-30 18:00:00', 'counted_by' => $this->staffId, 'expected_cash' => 1000, 'counted_cash' => 1000]);
    }

    private function refused(callable $write): bool
    {
        try {
            $write();

            return $this->db->error()['code'] !== 0;
        } catch (\Throwable $e) {
            return true;
        }
    }

    public function testTheMigrationsMakeTheTablesAndTheFiveTriggers(): void
    {
        foreach (AuditTables::TABLES as $t) {
            $this->assertTrue($this->db->tableExists($t), $t);
        }
        $this->assertSame(5, AuditTables::triggerCount($this->db));

        // Running them again changes nothing (demo:reset after a snapshot that has them).
        (new CreateStockCount())->up();
        (new CreateCashCount())->up();
        $this->assertSame(5, AuditTables::triggerCount($this->db));

        // The log type migration is MySQL-only (an ENUM); on SQLite it does nothing, both ways.
        (new AddStockCountToInventoryLogType())->up();
        (new AddStockCountToInventoryLogType())->down();
        $this->assertTrue($this->db->tableExists('inventory_log'));

        // down() drops the tables (the triggers go with them).
        (new CreateCashCount())->down();
        (new CreateStockCount())->down();
        $this->db->resetDataCache();
        $this->assertFalse($this->db->tableExists('cash_count'));
        $this->assertSame(0, AuditTables::triggerCount($this->db));
    }

    public function testCashCountIsFinalAndSubmittedLinesAreLocked(): void
    {
        $this->fillAuditTables();
        $this->assertTrue($this->refused(fn () => $this->db->table('cash_count')->update(['counted_cash' => 1])));
        $this->assertTrue($this->refused(fn () => $this->db->table('cash_count')->where('cash_count_id', 1)->delete()));
        $this->assertTrue($this->refused(fn () => $this->db->table('stock_count_line')->update(['counted_qty' => 4])));
        $this->assertTrue($this->refused(fn () => $this->db->table('stock_count_line')->where('line_id', 1)->delete()));
        $this->assertFalse($this->refused(fn () => $this->db->table('stock_count_line')->update(['open_item_id' => null])), 'The open flag stays writable.');
        $this->assertTrue($this->refused(fn () => $this->db->table('stock_count_line')->update(['reason' => 'Lost'])), 'The count is Pending: its reasons are frozen.');

        // A draft line can still change or go.
        $this->db->table('stock_count_line')->insert(['count_id' => 1, 'item_id' => '0712', 'counted_qty' => 1, 'submitted' => 0]);
        $draft = (int) $this->db->insertID();
        $this->assertFalse($this->refused(fn () => $this->db->table('stock_count_line')->where('line_id', $draft)->update(['counted_qty' => 2])));
        $this->assertFalse($this->refused(fn () => $this->db->table('stock_count_line')->where('line_id', $draft)->delete()));
    }

    public function testAReasonCanOnlyChangeWhileItsCountNeedsReasons(): void
    {
        $this->assertSame('Reasons needed', StockCount::REASONS, 'The stored value the trigger compares with.');

        $this->fillAuditTables(); // count #1, line #1 (submitted)
        $setStatus = fn (string $s) => $this->db->table('stock_count')->where('count_id', 1)->update(['status' => $s]);
        $reason    = fn (?string $r) => $this->refused(fn () => $this->db->table('stock_count_line')->where('line_id', 1)->update(['reason' => $r]));

        $setStatus(StockCount::REASONS);
        $this->assertFalse($reason('Damaged'), 'Reasons needed: a reason can be written...');
        $this->assertFalse($reason('Damaged, set aside'), '...changed...');
        $this->assertFalse($reason(null), '...and cleared.');
        $this->assertFalse($reason('Damaged, set aside'));

        foreach ([StockCount::DRAFT, StockCount::PENDING, StockCount::APPROVED, StockCount::APPLIED, StockCount::REJECTED, StockCount::CANCELLED, 'reasons needed', 'Waiting for owner'] as $status) {
            $setStatus($status);
            $this->assertTrue($reason('Changed later'), "{$status}: refused.");
            $this->assertTrue($reason(null), "{$status}: clearing it is refused too.");
            $this->assertFalse($this->refused(fn () => $this->db->table('stock_count_line')->where('line_id', 1)->update(['open_item_id' => null])), "{$status}: the open flag stays writable.");
            $this->assertFalse($this->refused(fn () => $this->db->table('stock_count_line')->where('line_id', 1)->update(['reason' => 'Damaged, set aside'])), "{$status}: writing the same text is no change.");
        }
        $this->assertSame('Damaged, set aside', $this->db->table('stock_count_line')->where('line_id', 1)->get()->getRow()->reason);

        // A line whose count is missing: refused (COALESCE).
        $this->db->table('stock_count_line')->insert(['count_id' => 99, 'item_id' => '0712', 'counted_qty' => 1, 'submitted' => 0]);
        $orphan = (int) $this->db->insertID();
        $this->assertTrue($this->refused(fn () => $this->db->table('stock_count_line')->where('line_id', $orphan)->update(['reason' => 'x'])));

        // The migration: down() drops only the new trigger (the old rule is back), up() brings it back.
        require_once APPPATH . 'Database/Migrations/2026-11-30-100300_FreezeStockCountReasons.php';
        $setStatus(StockCount::PENDING);
        (new \App\Database\Migrations\FreezeStockCountReasons())->down();
        $this->assertSame(4, AuditTables::triggerCount($this->db));
        $this->assertFalse($reason('Old rule: writable'));
        $this->assertTrue($this->refused(fn () => $this->db->table('stock_count_line')->where('line_id', 1)->update(['counted_qty' => 9])), 'The other rules are untouched.');
        (new \App\Database\Migrations\FreezeStockCountReasons())->up();
        (new \App\Database\Migrations\FreezeStockCountReasons())->up();
        $this->assertSame(5, AuditTables::triggerCount($this->db), 'up() twice: still one of each.');
        $this->assertTrue($reason('Frozen again'));
    }

    public function testTheDemoResetPathStartsTheAuditTablesEmptyWithTheirTriggers(): void
    {
        $this->fillAuditTables();

        // demo:reset: the add-only tables are dropped before the snapshot is restored (DROP TABLE is not
        // refused by the triggers)...
        AuditTables::dropTables($this->db);
        $this->db->resetDataCache();
        foreach (AuditTables::TABLES as $t) {
            $this->assertFalse($this->db->tableExists($t));
        }
        // ...then a snapshot from before B3 has no such tables: `migrations->latest()` makes them.
        (new CreateStockCount())->up();
        (new CreateCashCount())->up();
        $this->db->resetDataCache();

        foreach (AuditTables::TABLES as $t) {
            $this->assertSame(0, $this->db->table($t)->countAllResults(), $t . ' is empty after the reset.');
        }
        $this->assertSame(5, AuditTables::triggerCount($this->db));
        $this->fillAuditTables();
        $this->assertTrue($this->refused(fn () => $this->db->table('cash_count')->delete()), 'And add-only again.');

        // The command itself drops them only after its demo guard (never on a non-demo database).
        $src = (string) file_get_contents(APPPATH . 'Commands/DemoReset.php');
        $this->assertLessThan(strpos($src, 'AuditTables::dropTables'), strpos($src, 'DemoDb::guard()'));
        $this->assertLessThan(strpos($src, "service('migrations')->latest()"), strpos($src, 'AuditTables::dropTables'));
    }

    public function testARefusedDemoResetLeavesTheAuditTablesAndTheirRows(): void
    {
        $this->fillAuditTables();
        $rows   = static fn ($db): array => array_map(static fn (string $t) => $db->table($t)->get()->getResultArray(), array_combine(AuditTables::TABLES, AuditTables::TABLES));
        $before = $rows($this->db);
        $saved  = [$_SERVER['DEMO_MODE'] ?? null, $_ENV['DEMO_MODE'] ?? null];
        $config = config('Database')->default;

        try {
            // The live database's name, even with demo mode on.
            $_SERVER['DEMO_MODE']                      = 'true';
            config('Database')->default['database'] = 'rfourl_dss';
            $this->assertStringContainsString('does not contain "demo"', $this->runDemoReset());

            // Demo mode off, even on a database whose name says "demo".
            unset($_SERVER['DEMO_MODE'], $_ENV['DEMO_MODE']);
            config('Database')->default['database'] = 'rfourl_demo';
            $this->assertStringContainsString('Demo mode is off', $this->runDemoReset());
        } finally {
            config('Database')->default = $config;
            unset($_SERVER['DEMO_MODE'], $_ENV['DEMO_MODE']);
            if ($saved[0] !== null) {
                $_SERVER['DEMO_MODE'] = $saved[0];
            }
            if ($saved[1] !== null) {
                $_ENV['DEMO_MODE'] = $saved[1];
            }
        }

        $this->db->resetDataCache();
        foreach (AuditTables::TABLES as $t) {
            $this->assertTrue($this->db->tableExists($t), $t . ' still exists.');
        }
        $this->assertSame($before, $rows($this->db), 'Every row is still there, unchanged.');
        $this->assertSame(5, AuditTables::triggerCount($this->db), 'And still protected.');
    }

    private function runDemoReset(): string
    {
        \CodeIgniter\Test\Filters\CITestStreamFilter::registration();
        \CodeIgniter\Test\Filters\CITestStreamFilter::addOutputFilter();
        \CodeIgniter\Test\Filters\CITestStreamFilter::addErrorFilter();
        \CodeIgniter\Test\Filters\CITestStreamFilter::$buffer = '';

        try {
            $result = (new \App\Commands\DemoReset(service('logger'), service('commands')))->run([]);
            $this->assertSame(EXIT_ERROR, $result);

            return \CodeIgniter\Test\Filters\CITestStreamFilter::$buffer;
        } finally {
            \CodeIgniter\Test\Filters\CITestStreamFilter::removeOutputFilter();
            \CodeIgniter\Test\Filters\CITestStreamFilter::removeErrorFilter();
        }
    }

    public function testTheSeedCommandsClearPathEmptiesTheTables(): void
    {
        $this->fillAuditTables();
        AuditTables::dropTriggers($this->db);
        $this->assertSame(0, AuditTables::triggerCount($this->db));
        $this->assertSame(['stock_count_line' => 1, 'stock_count' => 1, 'cash_count' => 1], AuditTables::clear($this->db));
        AuditTables::createTriggers($this->db);
        $this->assertSame(5, AuditTables::triggerCount($this->db));

        foreach (['SeedDataset', 'DssSeedDemoDataset'] as $cmd) {
            $src = (string) file_get_contents(APPPATH . 'Commands/' . $cmd . '.php');
            foreach (['AuditTables::dropTriggers', 'AuditTables::createTriggers', 'AuditTables::clear'] as $call) {
                $this->assertStringContainsString($call, $src, "{$cmd} calls {$call}");
            }
        }
    }

    // ------------------------------------------------------------------ readers of inventory_log.log_type

    public function testStockCountIsAKnownLogTypeWithALabel(): void
    {
        $this->assertSame('STOCK_COUNT', InventoryLogModel::LOG_TYPES[array_key_last(InventoryLogModel::LOG_TYPES)], 'Added at the end of the list.');
        $this->assertSame('Stock count', InventoryLogModel::LABELS['STOCK_COUNT']);
        $this->assertSame(['MANUAL_ADJUSTMENT', 'RESTOCK', 'SALE', 'RETURN', 'DAMAGED_LOST', 'SALE_VOID', 'STOCK_COUNT'],
            DuplicateSaleVoid::enumValues("enum('MANUAL_ADJUSTMENT','RESTOCK','SALE','RETURN','DAMAGED_LOST','SALE_VOID','STOCK_COUNT')"),
            'The void preflight still reads the list (it only needs SALE_VOID in it).');
    }

    public function testTheReadersTreatStockCountRowsRight(): void
    {
        $this->logMove('0712', 'MANUAL_ADJUSTMENT', 10, '2026-10-28 18:55:18', 'Opening balance (demo)');
        $this->logMove('0712', 'RETURN', 1, '2026-11-18 10:00:00', 'Condition: Good. Reason: Wrong size. Refund action: Refund Issued. Ref: 1757', null, $this->staffId);
        $this->logMove('0712', 'STOCK_COUNT', -2, '2026-11-29 18:40:00', 'Count #1 · Missing, not found');

        // Staff Log Transaction: the Manual Adjustment form's "recent" list shows its own type only...
        $form = $this->body($this->asStaff()->get('staff/log-transaction/adjustment'));
        $this->assertStringNotContainsString('Count #1', $form);
        // ...while the Recent stock changes list shows every movement, the count included (in plain words).
        $page = $this->body($this->asStaff()->get('staff/log-transaction'));
        $this->assertStringContainsString('<span class="type">Stock Count</span>', $page);
        $this->assertStringContainsString('Count #1', $page);
        $this->assertStringNotContainsString('STOCK_COUNT', $page);

        // The cash count's refund warning reads RETURN rows only.
        $this->assertCount(1, \App\Libraries\CashCount::refunds('2026-11-01 00:00:00', '2026-11-30 23:59:59'));

        // The stock card counts it as a movement out, with its count reference.
        $card = \App\Libraries\StockCard::build('0712', '2026-11-01', '2026-11-30');
        $this->assertSame([1, 2, 9], [$card['in'], $card['out'], $card['closing']]);
        $this->assertSame('Count #1', end($card['rows'])['reference']);

        // The duplicate-void check reads RETURN rows only (a count is not a return of the receipt).
        $returns = $this->db->table('inventory_log')->where('log_type', 'RETURN')->countAllResults();
        $this->assertSame(1, $returns);

        // The pending-count list counts it as a movement since the count.
        $this->db->table('stock_count')->insert(['scope' => 'all', 'status' => 'Pending', 'counted_by' => $this->staffId]);
        $this->assertSame(['total' => 2, 'types' => ['RETURN' => 1, 'STOCK_COUNT' => 1]],
            StockCount::movementsSince([['item_id' => '0712', 'submitted' => 1, 'last_log_id' => 1]]));
    }
}
