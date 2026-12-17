<?php

use Tests\Support\DemoTestCase;

/**
 * Sidebar icons (Bootstrap Icons 1.11.3). Each item has an .icon-outline and an .icon-fill (shown when
 * active). Icons with no "-fill" version in that release use the same icon in both slots; the active
 * copy carries .icon-bold (admin-theme.css). The only inline SVG is the fast truck
 * (partials/icons/_truck_fast.php): Owner Orders and Supplier Deliveries.
 *
 * @internal
 */
final class SidebarIconsTest extends DemoTestCase
{
    /** The approved designs, exactly. The partial only adds class, style, aria-hidden and focusable. */
    private const TRUCK_OUTLINE = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16" width="1em" height="1em" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><path stroke-width="1.1" d="M4.5 3.5H11V10.4H4.5Z"/><path stroke-width="1.1" d="M11 6H13.3L15.2 8.6V10.4H11"/><path stroke-width=".55" d="M11.9 7H12.95L14.05 8.55H11.9Z"/><circle stroke-width="1.1" cx="6.5" cy="11.6" r=".95"/><circle stroke-width="1.1" cx="13.2" cy="11.6" r=".95"/><path stroke-width="1.1" d="M0.8 6H3.2M1.6 9H3.2"/></svg>';

    private const TRUCK_FILLED = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16" width="1em" height="1em"><path fill="currentColor" d="M4.5 3.5H11V10.4H4.5Z"/><path fill="currentColor" fill-rule="evenodd" d="M11 6H13.3L15.2 8.6V10.4H11ZM11.9 7H12.95L14.05 8.55H11.9Z"/><circle fill="currentColor" cx="6.5" cy="11.75" r="1.05"/><circle fill="currentColor" cx="13.2" cy="11.75" r="1.05"/><path fill="none" stroke="currentColor" stroke-width="1.3" stroke-linecap="round" d="M0.8 6H3.2M1.6 9H3.2"/></svg>';

    private const NO_FILL = ['bi-arrow-repeat-fill', 'bi-truck-fill', 'bi-shop-fill', 'bi-check2-circle-fill'];

    private function dom(string $html): DOMXPath
    {
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);

        return new DOMXPath($dom);
    }

    private function truck(bool $filled, string $class = ''): string
    {
        // Without the debug toolbar's <!-- DEBUG-VIEW --> markers (test environment only).
        return trim(preg_replace('/<!--.*?-->/s', '', view('partials/icons/_truck_fast', ['filled' => $filled, 'class' => $class], ['saveData' => false])));
    }

    /** An element as the HTML parser sees it, so page and partial compare the same way. */
    private function html(DOMNode $node): string
    {
        return $node->ownerDocument->saveHTML($node);
    }

    private function parsed(string $svg): string
    {
        $x = $this->dom($svg);

        return $this->html($x->query('//svg')->item(0));
    }

    /** The sidebar link to $path. */
    private function link(DOMXPath $x, string $path): DOMElement
    {
        $link = $x->query('//div[contains(@class,"sidebar")]//a[contains(@class,"nav-link")][@href="' . site_url($path) . '"]')->item(0);
        $this->assertNotNull($link, "sidebar link to {$path}");

        return $link;
    }

    /** [outline, fill] slot elements of the link to $path. */
    private function slots(DOMXPath $x, string $path): array
    {
        $link = $this->link($x, $path);
        $out  = [];
        foreach (['icon-outline', 'icon-fill'] as $slot) {
            $els = $x->query('./span[@class="nav-icon"]/*[contains(concat(" ",@class," ")," ' . $slot . ' ")]', $link);
            $this->assertSame(1, $els->length, "{$path}: one .{$slot}");
            $out[] = $els->item(0);
        }

        return $out;
    }

    private function assertFont(DOMXPath $x, string $path, string $outline, string $fill): void
    {
        [$o, $f] = $this->slots($x, $path);
        $this->assertSame('i', $o->nodeName, $path);
        $this->assertSame('i', $f->nodeName, $path);
        $this->assertSame("bi {$outline} icon-outline", $o->getAttribute('class'), $path);
        $this->assertSame("bi {$fill} icon-fill", $f->getAttribute('class'), $path);
    }

    private function assertBold(DOMXPath $x, string $path, string $icon): void
    {
        [$o, $f] = $this->slots($x, $path);
        $this->assertSame("bi {$icon} icon-outline", $o->getAttribute('class'), $path);
        $this->assertSame("bi {$icon} icon-fill icon-bold", $f->getAttribute('class'), "{$path}: the active copy is bolder");
    }

    private function assertTruck(DOMXPath $x, string $path): void
    {
        [$o, $f] = $this->slots($x, $path);
        $this->assertSame('svg', $o->nodeName, $path);
        $this->assertSame($this->parsed($this->truck(false, 'icon-outline')), $this->html($o), "{$path}: the outline truck");
        $this->assertSame($this->parsed($this->truck(true, 'icon-fill')), $this->html($f), "{$path}: the filled truck");
    }

    /** Every inline SVG in the sidebar is the truck partial, and .icon-bold is only on $bold. */
    private function assertOnlyTheTruckAndBold(DOMXPath $x, array $trucks, array $bold): void
    {
        $allowed = [$this->parsed($this->truck(false, 'icon-outline')), $this->parsed($this->truck(true, 'icon-fill'))];
        $svgs    = $x->query('//div[contains(@class,"sidebar")]//svg');
        $this->assertSame(2 * count($trucks), $svgs->length, 'only the truck SVGs');
        foreach ($svgs as $svg) {
            $this->assertContains($this->html($svg), $allowed, 'an SVG that is not the truck partial');
        }

        $boldHrefs = [];
        foreach ($x->query('//div[contains(@class,"sidebar")]//*[contains(concat(" ",@class," ")," icon-bold ")]') as $el) {
            $this->assertStringContainsString('icon-fill', $el->getAttribute('class'), 'icon-bold only on the active copy');
            $boldHrefs[] = $x->query('ancestor::a[1]', $el)->item(0)->getAttribute('href');
        }
        $this->assertSame(array_map('site_url', $bold), $boldHrefs);
    }

    public function testThePartialIsExactlyTheApprovedDesign(): void
    {
        $strip = static fn (string $svg): string => preg_replace('/ (class|style|aria-hidden|focusable)="[^"]*"/', '', $svg);

        $this->assertSame(self::TRUCK_OUTLINE, $strip($this->truck(false)));
        $this->assertSame(self::TRUCK_FILLED, $strip($this->truck(true)));

        foreach ([false, true] as $filled) {
            $svg = $this->truck($filled, 'icon-outline');
            $this->assertStringStartsWith('<svg class="icon-outline" style="vertical-align:-.125em" aria-hidden="true" focusable="false" ', $svg);
            $this->assertStringContainsString(' width="1em" height="1em"', $svg);
        }
        $this->assertStringStartsWith('<svg style="vertical-align:-.125em"', $this->truck(false), 'no class attribute without a class');
        $this->assertStringStartsWith('<svg class="a&quot;b"', $this->truck(false, 'a"b'), 'the class is escaped');
    }

    public function testOwnerSidebar(): void
    {
        $x = $this->dom($this->actingAs('owner')->get('admin/help')->getBody());

        $this->assertBold($x, 'admin/reorder-alerts', 'bi-arrow-repeat');
        $this->assertTruck($x, 'admin/orders');
        $this->assertBold($x, 'admin/suppliers', 'bi-shop');
        $this->assertFont($x, 'admin/auditing', 'bi-clipboard-check', 'bi-clipboard-check-fill');
        $this->assertOnlyTheTruckAndBold($x, ['admin/orders'], ['admin/reorder-alerts', 'admin/suppliers']);
    }

    public function testStaffSidebar(): void
    {
        $x = $this->dom($this->actingAs('staff')->get('staff/help')->getBody());

        $this->assertBold($x, 'staff/reorder-alerts', 'bi-arrow-repeat');
        $this->assertOnlyTheTruckAndBold($x, [], ['staff/reorder-alerts']);
    }

    public function testSupplierSidebar(): void
    {
        $x = $this->dom($this->actingAs('supplier')->get('supplier/help')->getBody());

        $this->assertFont($x, 'supplier/new-orders', 'bi-inbox', 'bi-inbox-fill');
        $this->assertTruck($x, 'supplier/deliveries');
        $this->assertFont($x, 'supplier/completed', 'bi-check-circle', 'bi-check-circle-fill');
        $this->assertOnlyTheTruckAndBold($x, ['supplier/deliveries'], []);
    }

    public function testNoMissingFillClasses(): void
    {
        foreach ([['owner', 'admin/help'], ['staff', 'staff/help'], ['supplier', 'supplier/help']] as [$who, $page]) {
            $html = (string) $this->actingAs($who)->get($page)->getBody();
            foreach (self::NO_FILL as $missing) {
                $this->assertStringNotContainsString($missing, $html, "{$page}: {$missing} is not in Bootstrap Icons 1.11.3");
            }
        }
    }

    public function testTheBoldRuleIsScopedToTheActiveCopy(): void
    {
        $css = (string) file_get_contents(FCPATH . 'assets/css/admin-theme.css');

        $this->assertSame(1, substr_count($css, 'icon-bold'), 'one rule');
        $this->assertMatchesRegularExpression('/\.sidebar \.nav-link \.icon-fill\.icon-bold \{\s*-webkit-text-stroke: \.5px currentColor;\s*\}/', $css);
    }

    /** The body of the one rule whose selector is exactly $selector. */
    private function rule(string $css, string $selector): string
    {
        $found = preg_match_all('/^' . preg_quote($selector, '/') . ' \{([^}]*)\}/m', $css, $m);
        $this->assertSame(1, $found, "one {$selector} rule");

        return $m[1][0];
    }

    /** Hover and active change only colours: the 0.5rem inset is on every link, so nothing moves (all three layouts). */
    public function testHoverAndActiveDoNotMoveTheLink(): void
    {
        $css = str_replace("\r\n", "\n", (string) file_get_contents(FCPATH . 'assets/css/admin-theme.css'));

        $base = $this->rule($css, '.sidebar .nav-link');
        $this->assertMatchesRegularExpression('/^\s*margin: 0 0\.5rem;$/m', $base, 'the inset is always there');
        $this->assertMatchesRegularExpression('/^\s*padding: 0\.6rem 0\.5rem 0\.6rem 0\.75rem;$/m', $base, '1.25rem left in all, as the section labels');

        foreach (['.sidebar .nav-link:hover', '.sidebar .nav-link.active'] as $selector) {
            $body = $this->rule($css, $selector);
            $this->assertStringNotContainsString('margin', $body, "{$selector}: no margin");
            $this->assertStringNotContainsString('padding', $body, "{$selector}: no padding");
            $this->assertStringNotContainsString('transform', $body, "{$selector}: no transform");
        }

        // The lighter hover is solid, so the alert dot's disc (same variable) matches it.
        $this->assertMatchesRegularExpression('/--sidebar-hover-bg: #37432b;/', $css);
    }
}
