<?php

use App\Models\ProductModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\ReorderFixture;

/**
 * The dashboard banner's breakdown (ProductModel::reorderSummary()): every item that needs reordering is
 * either out of stock (a size that needs reordering and is not on order has nothing on hand) or at its
 * reorder point, so the two always add up to "needs". Items already on order are counted apart, and
 * the Reorder Alerts page's numbers (reorderCounts()) keep their old keys. Runs on the in-memory 'tests'
 * database.
 *
 * @internal
 */
final class ReorderSummaryBreakdownTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use ReorderFixture;

    protected $migrate = false;
    protected $refresh = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpReorderFixture();
    }

    protected function tearDown(): void
    {
        $this->tearDownReorderFixture();
        parent::tearDown();
    }

    public function testOutOfStockPlusAtReorderPointIsNeeds(): void
    {
        // A: one size at 0, one at its ROP → out of stock.
        $this->addSize('A-S', 'Cap', 'S', 0, 3);
        $this->addSize('A-M', 'Cap', 'M', 2, 3);
        // B: at its ROP → at reorder point.
        $this->addSize('B-1', 'Belt', null, 2, 3);
        // C: at its ROP but on order → on order, not in needs.
        $this->addSize('C-1', 'Boots', null, 1, 3);
        $this->openOrder('SO-0001', ['C-1'], '2026-12-20');
        // D: 0 on hand and no ROP → Out of Stock status, not a reorder item at all.
        $this->addSize('D-1', 'Badge', null, 0, 0);
        // E: the size at 0 is on order, the other still needs ordering → at reorder point.
        $this->addSize('E-S', 'Shirt', 'S', 0, 3);
        $this->addSize('E-M', 'Shirt', 'M', 2, 3);
        $this->openOrder('SO-0002', ['E-S'], '2026-12-20');
        // F: plenty → not counted.
        $this->addSize('F-1', 'Whistle', null, 20, 3);
        // G: a 0-stock no-ROP size beside a size at its ROP → the item counts, at reorder point.
        $this->addSize('G-S', 'Gloves', 'S', 0, 0);
        $this->addSize('G-M', 'Gloves', 'M', 1, 3);

        $summary = (new ProductModel())->reorderSummary();

        $this->assertSame(['needs' => 4, 'on_order' => 1, 'out_of_stock' => 1, 'at_reorder_point' => 3], $summary);
        $this->assertSame($summary['needs'], $summary['out_of_stock'] + $summary['at_reorder_point']);
    }

    public function testAnItemWithEveryReorderingSizeOnOrderIsOnlyOnOrder(): void
    {
        $this->addSize('A-S', 'Cap', 'S', 0, 3);
        $this->addSize('A-M', 'Cap', 'M', 2, 3);
        $this->openOrder('SO-0001', ['A-S', 'A-M'], '2026-12-20');

        $this->assertSame(['needs' => 0, 'on_order' => 1, 'out_of_stock' => 0, 'at_reorder_point' => 0], (new ProductModel())->reorderSummary());
    }

    public function testADeliveredOrderNoLongerCountsAsOnOrder(): void
    {
        $this->addSize('A-1', 'Cap', null, 0, 3);
        $this->openOrder('SO-0001', ['A-1'], '2026-12-20', 'Delivered');

        $this->assertSame(['needs' => 1, 'on_order' => 0, 'out_of_stock' => 1, 'at_reorder_point' => 0], (new ProductModel())->reorderSummary());
    }

    public function testTheReorderAlertsCountsKeepTheirKeys(): void
    {
        $this->addSize('A-S', 'Cap', 'S', 0, 3);
        $this->addSize('B-1', 'Belt', null, 2, 3);
        $this->addSize('C-1', 'Boots', null, 1, 3);
        $this->openOrder('SO-0001', ['C-1'], '2026-12-20');

        $this->assertSame(['items' => 3, 'sizes' => 3, 'at_zero' => 1, 'needs' => 2, 'on_order' => 1], (new ProductModel())->reorderCounts());
    }

    public function testArchivedItemsAreLeftOut(): void
    {
        $this->addSize('A-1', 'Cap', null, 0, 3, ['is_active' => 0]);

        $this->assertSame(['needs' => 0, 'on_order' => 0, 'out_of_stock' => 0, 'at_reorder_point' => 0], (new ProductModel())->reorderSummary());
    }
}
