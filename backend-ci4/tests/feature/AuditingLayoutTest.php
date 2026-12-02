<?php

use App\Libraries\OnceToken;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\AuditFixture;
use Tests\Support\ReorderFixture;

/**
 * Auditing (B3) pages never make the page itself taller than the window (as in B1): only .main-scroll
 * scrolls. Screen-reader-only labels (.visually-hidden: position absolute, no top/left) are placed
 * relative to the nearest positioned box; without one that is the whole page, at their row's place in a
 * long list (131 items: the green header and the sidebar slid away and a blank area appeared). Every
 * Auditing screen is wrapped in .au-page (position: relative), so they stay inside the content area.
 *
 * @internal
 */
final class AuditingLayoutTest extends CIUnitTestCase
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
        foreach (['0712' => 'A Pants', '0713' => 'A Shirt', '0714' => 'BDU Pants'] as $id => $name) {
            $this->addSize($id, $name, 'M', 0, 3, ['unit_cost' => 100]);
            $this->logMove($id, 'MANUAL_ADJUSTMENT', 10, '2026-10-28 18:55:18', 'Opening balance (demo)');
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownAudit();
        parent::tearDown();
    }

    private function send(string $role, string $url, array $data = []): void
    {
        ($role === 'owner' ? $this->asOwner() : $this->asStaff())->post($url, $data + [OnceToken::FIELD => $this->onceKey()]);
    }

    private function lastCount(): int
    {
        return (int) $this->db->table('stock_count')->selectMax('count_id', 'id')->get()->getRow()->id;
    }

    /** Every B3 screen, rendered: [label => html]. */
    private function screens(): array
    {
        // Staff: a count being typed, and one with differences (reason boxes).
        $this->send('staff', 'staff/auditing/count/start', ['scope' => 'chosen']);
        $typing = $this->lastCount();
        $this->send('staff', "staff/auditing/count/{$typing}/save", ['do' => 'draft', 'count' => ['0712' => '9']]);
        $this->send('owner', 'admin/auditing/count/start', ['scope' => 'chosen']);
        $own = $this->lastCount();
        $this->send('owner', "admin/auditing/count/{$own}/save", ['do' => 'submit', 'count' => ['0713' => '8']]); // owner's own: reason boxes
        $this->send('staff', 'staff/auditing/count/start', ['scope' => 'chosen']);
        $diff = $this->lastCount();
        $this->send('staff', "staff/auditing/count/{$diff}/save", ['do' => 'submit', 'count' => ['0714' => '7']]);

        $staff = fn (string $url): string => $this->body($this->asStaff()->get($url));
        $owner = fn (string $url): string => $this->body($this->asOwner()->get($url));

        return [
            'staff count entry'        => $staff("staff/auditing/count/{$typing}"),
            'staff differences'        => $staff("staff/auditing/count/{$diff}/review"),
            'staff count list'         => $staff('staff/auditing/stock-count'),
            'staff stock card'         => $staff('staff/auditing/stock-card?item=0712&from=2026-10-01&to=2026-12-31'),
            'staff cash count'         => $staff('staff/auditing/cash-count'),
            'owner count entry'        => $owner('admin/auditing/count/' . $this->ownerDraft()),
            'owner differences (own)'  => $owner("admin/auditing/count/{$own}/review"),
            'owner differences (staff)' => $owner("admin/auditing/count/{$diff}/review"),
            'owner Stock Count tab'    => $owner('admin/auditing?tab=count'),
            'owner Stock Card tab'     => $owner('admin/auditing?tab=card&item=0712&from=2026-10-01&to=2026-12-31'),
            'owner Cash Count tab'     => $owner('admin/auditing?tab=cash'),
        ];
    }

    private function ownerDraft(): int
    {
        $this->send('owner', 'admin/auditing/count/start', ['scope' => 'all']);

        return $this->lastCount();
    }

    public function testTheAuditingWrapperAnchorsScreenReaderOnlyElements(): void
    {
        $css = str_replace("\r\n", "\n", (string) file_get_contents(APPPATH . 'Views/auditing/_styles.php'));
        $this->assertStringContainsString('.au-page { position: relative; }', $css, 'The wrapper is the positioned box.');
        foreach (['admin/auditing.php', 'staff/auditing.php'] as $page) {
            $this->assertStringContainsString('<div class="page-wrap au-page">', (string) file_get_contents(APPPATH . 'Views/' . $page), $page);
        }
    }

    public function testEveryScreenReaderOnlyElementOnEveryAuditingScreenIsInsideTheWrapper(): void
    {
        $hidden = "contains(concat(' ', normalize-space(@class), ' '), ' visually-hidden ')";
        $seen   = 0;
        foreach ($this->screens() as $label => $html) {
            $x = $this->xpath($html);
            $this->assertSame(1, $x->query('//div[contains(@class,"main-scroll")]//div[contains(concat(" ", normalize-space(@class), " "), " au-page ")]')->length, "{$label}: wrapped in .au-page inside .main-scroll.");
            $loose = $x->query("//div[contains(@class,'main-scroll')]//*[{$hidden}][not(ancestor::*[contains(concat(' ', normalize-space(@class), ' '), ' au-page ')])]");
            $this->assertSame(0, $loose->length, "{$label}: a screen-reader-only element outside .au-page.");
            $seen += $x->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' au-page ')]//*[{$hidden}]")->length;
        }
        $this->assertGreaterThan(10, $seen, 'The check did look at the per-row labels.');
    }

    public function testNoAuditingViewPinsAnythingToTheWindow(): void
    {
        foreach (glob(APPPATH . 'Views/auditing/*.php') as $file) {
            $src = (string) file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression('/position:\s*fixed|100vh|100dvh/', $src, basename($file) . ': nothing sized or pinned to the window (only .main-scroll scrolls).');
        }
        // The one absolutely placed element (the search icon) is inside its own positioned box.
        $this->assertStringContainsString('.au-item-box { position: relative; }', (string) file_get_contents(APPPATH . 'Views/auditing/_styles.php'));
    }
}
