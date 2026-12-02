<?php

use App\Libraries\RealSales;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\ProjectionFixture;
use Tests\Support\ReorderFixture;

/**
 * Settings › DSS Parameters: "Official history ends" and "Real use starts" (B5, App\Libraries\RealSales). Both start
 * empty, are validated, and are saved by the existing DSS form. The clock is pinned in every test.
 *
 * @internal
 */
final class RealSalesSettingsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use ReorderFixture;
    use ProjectionFixture;

    protected $migrate = false;
    protected $refresh = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startProjectionFixture('2026-12-03 10:00:00');
    }

    protected function tearDown(): void
    {
        $this->stopProjectionFixture();
        parent::tearDown();
    }

    private function saveDss(array $dates): \CodeIgniter\Test\TestResponse
    {
        return $this->asOwner()->call("post", 'admin/settings/dss-parameters', $dates + [
            'ordering_cost' => '500', 'holding_cost_per_unit' => '60', 'service_level_target' => '95', 'z_score' => '1.645',
            'demand_lookback_days' => '730', 'minimum_order_qty' => '10',
        ]);
    }

    public function testBothStartEmpty(): void
    {
        $this->assertSame(['end' => null, 'start' => null], RealSales::settings());
        $this->assertNull(RealSales::note());
    }

    public function testTheValidationRules(): void
    {
        $today = '2026-12-03';
        $this->assertSame([], RealSales::validate('', '', $today));
        $this->assertSame([], RealSales::validate('2026-07-29', '', $today));
        $this->assertSame([], RealSales::validate('2026-07-29', '2026-12-03', $today), 'Today is not the future.');
        $this->assertSame(['Official history ends must be a date.'], RealSales::validate('2026-02-30', '', $today));
        $this->assertSame(["Real use starts can't be in the future."], RealSales::validate('2026-07-29', '2026-12-04', $today));
        $this->assertSame(["Official history ends can't be in the future."], RealSales::validate('2027-01-01', '', $today));
        $this->assertSame(["'Real use starts' must be after 'Official history ends'."], RealSales::validate('2026-07-29', '2026-07-29', $today));
        $this->assertSame(["'Real use starts' must be after 'Official history ends'."], RealSales::validate('2026-07-29', '2026-07-01', $today));
        $this->assertSame(["Set 'Official history ends' before 'Real use starts'."], RealSales::validate('', '2026-11-01', $today));
    }

    public function testTheFormSavesTheDates(): void
    {
        $this->saveDss(['sales_history_end' => '2026-07-29', 'real_use_start' => ''])->assertRedirectTo(site_url('admin/settings?tab=dss'));
        $this->assertSame(['end' => '2026-07-29', 'start' => null], RealSales::settings());
        $this->assertSame("Sales after Jul 29, 2026 aren't used until 'Real use starts' is set in Settings › DSS Parameters.", RealSales::note());

        $this->saveDss(['sales_history_end' => '2026-07-29', 'real_use_start' => '2026-12-01']);
        $this->assertSame(['end' => '2026-07-29', 'start' => '2026-12-01'], RealSales::settings());
        $this->assertNull(RealSales::note());

        $this->saveDss(['sales_history_end' => '', 'real_use_start' => '']);
        $this->assertSame(['end' => null, 'start' => null], RealSales::settings(), 'Empty clears both.');
    }

    public function testABadDateSavesNothing(): void
    {
        $this->saveDss(['sales_history_end' => '2026-07-29', 'real_use_start' => '']);
        $result = $this->saveDss(['sales_history_end' => '2026-07-29', 'real_use_start' => '2027-05-01']);

        $result->assertRedirectTo(site_url('admin/settings?tab=dss'));
        $this->assertStringContainsString("Real use starts can't be in the future.", (string) session()->getFlashdata('error'));
        $this->assertSame(['end' => '2026-07-29', 'start' => null], RealSales::settings(), 'Unchanged.');
    }

    public function testAnOlderFormWithoutTheDatesChangesNothing(): void
    {
        $this->saveDss(['sales_history_end' => '2026-07-29', 'real_use_start' => '']);
        $this->saveDss([]);

        $this->assertSame(['end' => '2026-07-29', 'start' => null], RealSales::settings());
    }

    public function testOnlyTheOwnerCanSaveThem(): void
    {
        $this->asStaff()->call("post", 'admin/settings/dss-parameters', ['sales_history_end' => '2026-07-29'])->assertRedirectTo(site_url('login'));
        $this->assertSame(['end' => null, 'start' => null], RealSales::settings());
    }

    public function testTheRuleForOneSale(): void
    {
        $none = ['end' => null, 'start' => null];
        $gap  = ['end' => '2026-07-29', 'start' => null];
        $live = ['end' => '2026-07-29', 'start' => '2026-12-01'];

        $this->assertTrue(RealSales::isReal(['sale_date' => '2026-11-14 10:00:00', 'voided_at' => null], $none), 'No settings: every sale.');
        $this->assertFalse(RealSales::isReal(['sale_date' => '2026-03-01 10:00:00', 'voided_at' => '2026-03-02'], $none), 'Voided never counts.');
        $this->assertTrue(RealSales::isReal(['sale_date' => '2026-07-29 23:59:59', 'voided_at' => null], $gap), 'The whole last day counts.');
        $this->assertFalse(RealSales::isReal(['sale_date' => '2026-07-30 00:00:00', 'voided_at' => null], $gap));
        $this->assertFalse(RealSales::isReal(['sale_date' => '2026-11-30 10:00:00', 'voided_at' => null], $live), 'Inside the gap.');
        $this->assertTrue(RealSales::isReal(['sale_date' => '2026-12-01 00:00:00', 'voided_at' => null], $live), 'Real use: counts again.');
    }

    public function testTheQueryRuleMatchesTheRowRule(): void
    {
        $dates = ['2026-07-29 23:59:59', '2026-07-30 00:00:00', '2026-11-30 10:00:00', '2026-12-01 00:00:00', '2026-12-02 10:00:00'];
        foreach ($dates as $d) {
            $this->sell($d, 'P-1', 1);
        }
        $this->sell('2026-12-02 11:00:00', 'P-1', 1, '2026-12-02 12:00:00');

        foreach ([['end' => null, 'start' => null], ['end' => '2026-07-29', 'start' => null], ['end' => '2026-07-29', 'start' => '2026-12-01']] as $s) {
            $rows     = $this->db->table('sales_transaction')->get()->getResultArray();
            $expected = array_values(array_map(static fn ($r) => (int) $r['sales_id'], array_filter($rows, static fn ($r) => RealSales::isReal($r, $s))));
            $actual   = array_map('intval', array_column(RealSales::apply($this->db->table('sales_transaction')->select('sales_id')->orderBy('sales_id'), null, $s)->get()->getResultArray(), 'sales_id'));
            $this->assertSame($expected, $actual, json_encode($s));
        }
    }
}
