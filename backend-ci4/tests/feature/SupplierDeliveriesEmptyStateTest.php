<?php

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;
use Tests\Support\ReorderFixture;

/**
 * Supplier > Deliveries with nothing to prepare or ship: the shared .empty-state box with an icon
 * circle, "No deliveries to prepare", one line on where orders come from, and a "View New Orders"
 * link (Export PDF's outline button). With a delivery the empty state is not shown.
 * Runs on the in-memory 'tests' database; all data is made up.
 *
 * @internal
 */
final class SupplierDeliveriesEmptyStateTest extends CIUnitTestCase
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
        Services::resetSingle('renderer');
        $this->addSize('P-1', 'Test Pants', 'M', 4, 6);
    }

    protected function tearDown(): void
    {
        $this->tearDownReorderFixture();
        parent::tearDown();
    }

    private function deliveries(): string
    {
        $u = $this->db->table('users')->where('username', 'tgi')->get()->getRow();

        return (string) $this->withSession(['isLoggedIn' => true, 'role' => 'Supplier', 'user_id' => (int) $u->user_id, 'username' => 'tgi', 'full_name' => 'Tactical Gear', 'supplier_id' => 'SUP-001', 'last_activity' => time()])
            ->get('supplier/deliveries')->getBody();
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);

        return new DOMXPath($dom);
    }

    public function testTheEmptyPageSaysWhatComesHereAndLinksToNewOrders(): void
    {
        // An order still waiting on New Orders and a delivered one are not deliveries to prepare.
        $this->openOrder('SO-0001', ['P-1'], '2026-12-25');
        $this->openOrder('SO-0002', ['P-1'], '2026-12-01', 'Delivered');

        $html = $this->deliveries();
        $x    = $this->xpath($html);

        $box = $x->query('//div[@id="dvEmpty" and contains(@class,"empty-state")]');
        $this->assertSame(1, $box->length);
        $this->assertSame('No deliveries to prepare', trim($x->query('.//h2', $box->item(0))->item(0)->textContent));
        $this->assertSame('When you accept a new order, it appears here so you can prepare and ship it.', trim($x->query('.//p', $box->item(0))->item(0)->textContent));

        $icon = $x->query('.//span[contains(@class,"dv-empty-icon")]', $box->item(0))->item(0);
        $this->assertSame('true', $icon->getAttribute('aria-hidden'));
        $this->assertSame(1, $x->query('.//i[contains(@class,"bi-truck")]', $icon)->length);

        $link = $x->query('//a[@id="dvEmptyNewOrders"]')->item(0);
        $this->assertSame(site_url('supplier/new-orders'), $link->getAttribute('href'));
        $this->assertSame('View New Orders', trim($link->textContent));
        foreach (['btn', 'btn-outline-secondary', 'btn-sm'] as $class) {
            $this->assertContains($class, explode(' ', $link->getAttribute('class')), $class);
        }
        $this->assertSame('true', $x->query('.//i[contains(@class,"bi-chevron-right")]', $link)->item(0)->getAttribute('aria-hidden'));

        $this->assertStringNotContainsString('No shipments to send.', $html);
        $this->assertStringNotContainsString('SO-0001', $html);
    }

    public function testWithADeliveryTheEmptyStateIsNotShown(): void
    {
        $this->openOrder('SO-0003', ['P-1'], '2026-12-25', 'Preparing');

        $html = $this->deliveries();
        $x    = $this->xpath($html);

        $this->assertSame(1, $x->query('//div[contains(@class,"dv-card")]')->length);
        $this->assertStringContainsString('SO-0003', $html);
        $this->assertSame(0, $x->query('//*[@id="dvEmpty"] | //*[@id="dvEmptyNewOrders"] | //div[contains(@class,"empty-state")]')->length);
        $this->assertStringNotContainsString('No deliveries to prepare', $html);
    }
}
