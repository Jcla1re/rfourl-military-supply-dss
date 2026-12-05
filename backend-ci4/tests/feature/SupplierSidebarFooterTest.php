<?php

use Tests\Support\DemoTestCase;

/**
 * Supplier sidebar footer and collapsed account menu: the company (suppliers.company_name, else the
 * login's full_name without " (Portal Account)"), its company_initials() avatar as on My Profile, the
 * name on one line with the full name in its title; the person icon when there is no name at all.
 *
 * @internal
 */
final class SupplierSidebarFooterTest extends DemoTestCase
{
    private function dom(string $html): DOMXPath
    {
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);

        return new DOMXPath($dom);
    }

    /** supplier/help as the normal supplier (SUP-002), with session overrides. */
    private function page(array $session = []): DOMXPath
    {
        $u = $this->user($this->id['supplier']);

        return $this->dom((string) $this->withSession($session + [
            'isLoggedIn' => true, 'role' => 'Supplier', 'user_id' => (int) $u->user_id, 'username' => $u->username,
            'full_name' => $u->full_name, 'supplier_id' => $u->supplier_id, 'last_activity' => time(),
        ])->get('supplier/help')->getBody());
    }

    /** [expanded footer link, collapsed account menu button] */
    private function footer(DOMXPath $x): array
    {
        $link   = $x->query('//div[contains(@class,"user-footer")]/a[contains(@class,"user-footer-link")]')->item(0);
        $button = $x->query('//button[@id="accountMenuBtn"]')->item(0);
        $this->assertNotNull($link);
        $this->assertNotNull($button);
        $this->assertSame(site_url('supplier/profile'), $link->getAttribute('href'));

        return [$link, $button];
    }

    private function assertCompany(DOMXPath $x, string $name, string $initials): void
    {
        [$link, $button] = $this->footer($x);

        // Expanded footer.
        $this->assertSame($initials, trim($x->query('./span[@class="user-avatar"][@aria-hidden="true"]', $link)->item(0)->textContent));
        $this->assertSame(0, $x->query('.//i[contains(@class,"bi-person-circle")]', $link)->length, 'no person icon');
        $nameEl = $x->query('./div[@class="user-text"]/div[@class="user-name"]', $link)->item(0);
        $this->assertNotNull($nameEl, '.user-name');
        $this->assertSame($name, trim($nameEl->textContent));
        $this->assertSame($name, $nameEl->getAttribute('title'));
        $this->assertFalse($nameEl->hasAttribute('style'), 'no inline style');

        // Collapsed account menu.
        $this->assertSame($initials, trim($x->query('./span[@class="user-avatar"][@aria-hidden="true"]', $button)->item(0)->textContent));
        $this->assertSame(0, $x->query('.//i', $button)->length);
        $this->assertSame($name, trim($x->query('//div[@id="accountMenuName"]')->item(0)->textContent));

        $footer = $x->query('//div[contains(@class,"user-footer")]')->item(0)->textContent;
        $this->assertStringNotContainsString('Portal Account', $footer);
    }

    public function testTheCompanyNameAndInitialsComeFromTheSupplier(): void
    {
        $this->db->table('suppliers')->where('supplier_id', 'SUP-002')->update(['company_name' => 'Tactical Gear Philippines Inc.']);

        $this->assertCompany($this->page(['full_name' => 'Tactical Gear Philippines Inc. (Portal Account)']), 'Tactical Gear Philippines Inc.', 'TG');
    }

    public function testTheCompanyNameWinsOverAStaleLoginName(): void
    {
        $this->db->table('suppliers')->where('supplier_id', 'SUP-002')->update(['company_name' => 'Precision Metalcraft Supply']);

        $this->assertCompany($this->page(['full_name' => 'Old Name (Portal Account)']), 'Precision Metalcraft Supply', 'PM');
    }

    public function testWithoutASupplierRowTheLoginNameIsUsedWithoutPortalAccount(): void
    {
        $this->assertCompany(
            $this->page(['supplier_id' => 'SUP-999', 'full_name' => 'Quiapo Embroidery & Patches Co. (Portal Account)']),
            'Quiapo Embroidery & Patches Co.',
            'QE'
        );
    }

    // ------------------------------------------------------------ the My Profile item (Account section)

    /** The sidebar's My Profile link, its section label and the Help link. */
    private function profileItem(DOMXPath $x): DOMElement
    {
        $items = $x->query('//div[contains(@class,"sidebar-scroll")]/a[contains(@class,"nav-link")][@href="' . site_url('supplier/profile') . '"]');
        $this->assertSame(1, $items->length, 'one My Profile item in the sidebar');
        $item = $items->item(0);
        $this->assertSame('My Profile', trim($x->query('./span[@class="nav-label"]', $item)->item(0)->textContent));
        $this->assertSame('My Profile', $item->getAttribute('data-tooltip'));
        $this->assertSame(['bi bi-person icon-outline', 'bi bi-person-fill icon-fill'], array_map(
            static fn (DOMElement $i) => $i->getAttribute('class'),
            iterator_to_array($x->query('./span[@class="nav-icon"]/i', $item))
        ));

        // ACCOUNT section after UPDATES: label, My Profile, then Help (as in the staff layout).
        $label = $x->query('preceding-sibling::div[contains(@class,"nav-section-label")][1]', $item)->item(0);
        $this->assertSame('ACCOUNT', trim($label->textContent));
        $this->assertSame('UPDATES', trim($x->query('preceding-sibling::div[contains(@class,"nav-section-label")][1]', $label)->item(0)->textContent));
        $next = $x->query('following-sibling::a[1]', $item)->item(0);
        $this->assertSame(site_url('supplier/help'), $next->getAttribute('href'), 'Help is right below My Profile');
        $this->assertSame(0, $x->query('following-sibling::div[contains(@class,"nav-section-label")]', $item)->length, 'Account is the last section');

        return $item;
    }

    private function hasClass(DOMElement $el, string $class): bool
    {
        return in_array($class, preg_split('/\s+/', trim($el->getAttribute('class'))), true);
    }

    public function testTheMyProfileItemIsInTheAccountSectionAboveHelp(): void
    {
        $x    = $this->page();
        $item = $this->profileItem($x);

        $this->assertFalse($this->hasClass($item, 'active'), 'not active on Help');
        $help = $x->query('//div[contains(@class,"sidebar-scroll")]/a[@href="' . site_url('supplier/help') . '"]')->item(0);
        $this->assertTrue($this->hasClass($help, 'active'), 'Help is active on Help');
        $this->assertTrue($this->hasClass($help, 'nav-help'));
    }

    public function testTheMyProfileItemIsActiveOnTheProfilePage(): void
    {
        // The profile page reads the supplier's orders; none here.
        $forge = \Config\Database::forge();
        $forge->dropTable('stock_order', true);
        $forge->addField([
            'so_id'       => ['type' => 'INTEGER', 'auto_increment' => true],
            'supplier_id' => ['type' => 'VARCHAR', 'constraint' => 10],
            'status'      => ['type' => 'VARCHAR', 'constraint' => 20],
            'order_date'  => ['type' => 'DATETIME', 'null' => true],
            'deleted_at'  => ['type' => 'DATETIME', 'null' => true],
        ]);
        $forge->addKey('so_id', true);
        $forge->createTable('stock_order');

        try {
            $u    = $this->user($this->id['supplier']);
            $html = (string) $this->withSession([
                'isLoggedIn' => true, 'role' => 'Supplier', 'user_id' => (int) $u->user_id, 'username' => $u->username,
                'full_name' => $u->full_name, 'supplier_id' => $u->supplier_id, 'last_activity' => time(),
            ])->get('supplier/profile')->getBody();
        } finally {
            $forge->dropTable('stock_order', true);
        }

        $x    = $this->dom($html);
        $item = $this->profileItem($x);
        $this->assertTrue($this->hasClass($item, 'active'), 'active on My Profile');
        $this->assertSame(1, $x->query('//div[contains(@class,"sidebar-scroll")]/a[contains(concat(" ",@class," ")," active ")] | //nav[contains(@class,"sidebar-nav")]/a[contains(concat(" ",@class," ")," active ")]')->length, 'the only active sidebar item');
    }

    public function testNothingInTheSupplierSidebarLinksToOwnerOrStaffPages(): void
    {
        $x = $this->page();

        $this->assertGreaterThan(0, $x->query('//div[contains(@class,"sidebar")]//a[@href]')->length);
        foreach (['/admin/', '/staff/'] as $other) {
            $this->assertSame(0, $x->query('//div[contains(@class,"sidebar")]//a[contains(@href,"' . $other . '")]')->length, "no sidebar link to {$other}");
            $this->assertSame(0, $x->query('//div[@id="accountMenu"]//a[contains(@href,"' . $other . '")]')->length, "no account menu link to {$other}");
        }
    }

    public function testThePersonIconWithoutAnyName(): void
    {
        $x = $this->page(['supplier_id' => 'SUP-999', 'full_name' => '(Portal Account)']);
        [$link, $button] = $this->footer($x);

        $this->assertSame(0, $x->query('.//span[@class="user-avatar"]', $link)->length);
        $this->assertSame(1, $x->query('./i[@class="bi bi-person-circle fs-4"]', $link)->length, 'the expanded footer');
        $this->assertSame(0, $x->query('.//span[@class="user-avatar"]', $button)->length);
        $this->assertSame(1, $x->query('./i[@class="bi bi-person-circle"][@aria-hidden="true"]', $button)->length, 'the collapsed account menu button');
        $this->assertStringNotContainsString('Portal Account', $x->query('//div[contains(@class,"user-footer")]')->item(0)->textContent);
    }
}
