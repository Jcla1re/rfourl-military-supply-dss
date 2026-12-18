<?php

use App\Controllers\Staff\AccountController;
use App\Libraries\AttemptStore;
use Tests\Support\DemoTestCase;

/**
 * The staff "My Account" page in the Owner's My Profile layout (app/Views/staff/account.php,
 * assets/css/staff-account.css): left card, "Personal information" and "Sign-in & security" that open
 * in place, one section at a time, and the section a refused save came from opened again.
 * The staff rules themselves are covered by StaffProfileTest, StaffAccountTest and the PIN tests.
 *
 * @internal
 */
final class StaffAccountPageTest extends DemoTestCase
{
    private const PENDING = 'pending_email_change';

    protected function setUp(): void
    {
        parent::setUp();
        AttemptStore::forget('staff_pw_change_' . $this->id['staff']);
    }

    protected function tearDown(): void
    {
        AttemptStore::forget('staff_pw_change_' . $this->id['staff']);
        parent::tearDown();
    }

    // ---------------------------------------------------------------- helpers

    private function page(array $session = [], string $who = 'staff'): string
    {
        $u = $this->user($this->id[$who]);

        return (string) $this->withSession($session + [
            'isLoggedIn' => true, 'role' => 'Staff', 'user_id' => (int) $u->user_id, 'username' => $u->username,
            'full_name' => $u->full_name, 'last_activity' => time(),
        ])->get('staff/account')->getBody();
    }

    /** The page as drawn right after a redirect that flashed these values. */
    private function pageAfter(array $flash, array $session = []): string
    {
        return $this->page($session + $flash + ['__ci_vars' => array_fill_keys(array_keys($flash), 'new')]);
    }

    private function pending(): array
    {
        return [self::PENDING => ['email' => 'new@real.test', 'hash' => password_hash(bin2hex(random_bytes(4)), PASSWORD_DEFAULT), 'expires' => time() + 600, 'tries' => 0]];
    }

    /** The one opening tag with this id. */
    private function tag(string $html, string $id): string
    {
        $this->assertSame(1, preg_match_all('#<[a-z]+[^>]*\sid="' . preg_quote($id, '#') . '"[^>]*>#', $html, $m), "one #{$id}");

        return $m[0][0];
    }

    private function isHidden(string $html, string $id): bool
    {
        return (bool) preg_match('#\shidden(\s|>|=)#', $this->tag($html, $id));
    }

    // ---------------------------------------------------------------- layout

    public function testTheLeftCardShowsTheAvatarStaffPillAndThePreviousSignIn(): void
    {
        $html = $this->page(['previous_login' => '2026-03-04 09:05:00']);

        $this->assertStringContainsString('<link href="/assets/css/staff-account.css" rel="stylesheet">', $html);
        $this->assertStringContainsString('<span class="sa-role-pill">Staff</span>', $html);
        $this->assertStringContainsString('<span class="sa-status is-active">Active</span>', $html);
        $this->assertStringContainsString('<dd id="saLastSignIn">Mar 4, 2026 9:05 AM</dd>', $html);
        $this->assertStringContainsString('<div class="sa-who-name">Real Cashier</div>', $html);

        // No earlier sign-in in the session: users.last_login.
        $this->db->table('users')->update(['last_login' => '2026-02-01 14:30:00'], ['user_id' => $this->id['staff']]);
        $this->assertStringContainsString('<dd id="saLastSignIn">Feb 1, 2026 2:30 PM</dd>', $this->page());
    }

    public function testTheLeftCardKeepsItsViewModeHeightWhileASectionIsOpen(): void
    {
        $html = $this->page();
        $this->assertStringContainsString("var oneColumn = window.matchMedia('(max-width: 1100px)');", $html);
        $this->assertStringContainsString("root.classList.add('is-measuring');", $html);
        $this->assertStringContainsString("who.classList.add('is-locked');", $html);
    }

    public function testPersonalInformationViewAndItsEditForm(): void
    {
        $html = $this->page();

        $this->assertStringContainsString('<span class="sa-empty">Not added yet</span>', $html, 'No contact number yet.');
        $this->assertFalse($this->isHidden($html, 'saPersonalView'));
        $this->assertTrue($this->isHidden($html, 'saPersonalForm'), 'Closed until Edit.');
        $this->assertStringContainsString('aria-expanded="false" aria-controls="saPersonalForm"', $this->tag($html, 'saEditBtn'));

        // The staff limit (100) on the counter, and no hard maxlength on the name.
        $this->assertStringContainsString('<small class="sa-count" id="acctNameCount">12 / 100</small>', $html);
        $this->assertStringNotContainsString('maxlength', $this->tag($html, 'acctName'));
        $this->assertStringContainsString('Example: 0917 123 4567', $html);
        $this->assertStringContainsString('A new address gets a 6-digit code to confirm it.', $html);

        // The current password: hidden until the email differs from the saved one.
        $this->assertTrue($this->isHidden($html, 'acctProfilePwField'));
        $this->assertStringContainsString('name="current_password"', $this->tag($html, 'acctProfilePw'));
        $this->assertStringContainsString('pwField.hidden = !newEmail;', $html);
        $this->assertStringContainsString('<button type="submit" class="btn btn-success sa-save" id="acctProfileSave" disabled>Save changes</button>', $html);
    }

    public function testAPendingEmailShowsTheCodeBoxAndDisablesEveryOtherButton(): void
    {
        $html = $this->page($this->pending());

        $this->assertStringContainsString('<span class="sa-pill-wait">Waiting for code</span>', $html);
        $this->assertStringContainsString('We sent a 6-digit code to <strong>new@real.test</strong>. It expires in 10 minutes.', $html);
        $this->assertStringContainsString('action="' . site_url('staff/account/email/confirm') . '"', $html);
        $this->assertStringContainsString('action="' . site_url('staff/account/email/cancel') . '"', $html);
        $this->assertStringContainsString('form="cancelEmailForm" formnovalidate>Cancel change</button>', $html);
        foreach (['saEditBtn', 'saPwBtn', 'saPinBtn'] as $id) {
            $this->assertStringContainsString('disabled title="Confirm or cancel the email change first"', $this->tag($html, $id), $id);
        }

        $this->assertStringNotContainsString('id="saCodeBox"', $this->page(), 'No code box without a pending change.');
    }

    public function testTheCodeBoxTakesDigitsOnly(): void
    {
        $html = $this->page($this->pending());
        $code = $this->tag($html, 'acctCode');

        foreach (['name="code"', 'type="text"', 'inputmode="numeric"', 'pattern="\d{6}"', 'maxlength="6"', 'autocomplete="one-time-code"'] as $attr) {
            $this->assertStringContainsString($attr, $code);
        }
        $this->assertStringContainsString("var digits = code.value.replace(/\\D/g, '').slice(0, 6);", $html, 'Typing and pasting keep digits only.');
        $this->assertStringContainsString('<span id="acctCodeCount">0</span> of 6 digits', $html);
        $this->assertStringContainsString('id="acctCodeSave" disabled>Confirm email</button>', $html);
    }

    public function testSignInRowsOpenOneAtATimeWithAriaExpanded(): void
    {
        $html = $this->page();

        $this->assertStringContainsString('Changing your password or checkout PIN needs your current password. The owner is notified when you change your password.', $html);
        foreach (['saPwBtn' => 'saPwPanel', 'saPinBtn' => 'saPinPanel'] as $btn => $panel) {
            $this->assertStringContainsString('aria-expanded="false" aria-controls="' . $panel . '"', $this->tag($html, $btn));
            $this->assertTrue($this->isHidden($html, $panel), $panel);
        }
        $this->assertStringContainsString('var locked = !!open && open !== s;', $html);
        $this->assertStringContainsString("toggle.setAttribute('aria-expanded', opening ? 'true' : 'false');", $html);
    }

    public function testTheKeptIdsAndRoutesAreStillThere(): void
    {
        $html = $this->page();

        $this->assertStringContainsString('action="' . site_url('staff/account/password') . '"', $html);
        $this->assertStringContainsString('name="new_password"', $this->tag($html, 'acctNew'));
        $this->assertStringContainsString('name="confirm_password"', $this->tag($html, 'acctConfirm'));
        $this->assertStringContainsString("Can't be your current password or one of your last 3. The owner is notified.", html_entity_decode($html, ENT_QUOTES));
        $this->assertStringContainsString('action="' . site_url('staff/account/pin') . '"', $this->tag($html, 'acctPinSetup'));
        $this->tag($html, 'acctPinSave');
        $this->assertStringContainsString('action="' . site_url('staff/account/profile') . '"', $this->tag($html, 'saPersonalForm'));

        $after = $this->pageAfter(['error' => 'refused', 'password_suggestion' => 'Mango-Tiger47!', AccountController::FORM_KEY => 'password']);
        $this->assertStringContainsString('data-value="Mango-Tiger47!"', $this->tag($after, 'useSuggestion'));
    }

    public function testEverySaveAndOpenButtonKeepsTheDemoLock(): void
    {
        $this->demoOn();
        $html = $this->page($this->pending(), 'demo_staff');

        foreach (['saEditBtn', 'saPwBtn', 'saPinBtn', 'acctProfileSave', 'acctPwSave', 'acctPinSave', 'acctCodeSave'] as $id) {
            $this->assertStringContainsString('disabled title="Disabled in the demo version" data-demo-locked="1"', $this->tag($html, $id), $id);
        }
    }

    // ---------------------------------------------------------------- after a refused save

    public function testEachFormSaysWhichFormFailed(): void
    {
        $this->actingAs('staff')->post('staff/account/password', ['current_password' => 'wrong', 'new_password' => 'NewPass1234', 'confirm_password' => 'NewPass1234']);
        $this->assertSame('Current password is incorrect.', $this->flash('error'));
        $this->assertSame('password', $this->flash(AccountController::FORM_KEY));

        $this->actingAs('staff')->post('staff/account/profile', ['full_name' => '', 'email' => 'cashier@real.test', 'phone' => '']);
        $this->assertSame('profile', $this->flash(AccountController::FORM_KEY));

        $this->actingAs('staff')->post('staff/account/email/confirm', ['code' => '123456']);
        $this->assertStringContainsString('expired', (string) $this->flash('error'));
        $this->assertSame('email_code', $this->flash(AccountController::FORM_KEY));
    }

    public function testAfterAServerErrorThatSectionIsOpenWithTheMessageAtItsTop(): void
    {
        $key = AccountController::FORM_KEY;

        $html = $this->pageAfter(['error' => 'Current password is incorrect.', $key => 'password']);
        $this->assertFalse($this->isHidden($html, 'saPwPanel'));
        $this->assertStringContainsString('aria-expanded="true"', $this->tag($html, 'saPwBtn'));
        $this->assertMatchesRegularExpression('#<div class="sa-alert" id="saPwAlert" role="alert">.*?<span>Current password is incorrect\.</span>#s', $html);
        $this->assertTrue($this->isHidden($html, 'saPersonalForm'));
        $this->assertStringNotContainsString('alert-danger', $html, 'Not at the top of the page.');

        $html = $this->pageAfter(['error' => 'Enter your full name.', $key => 'profile']);
        $this->assertFalse($this->isHidden($html, 'saPersonalForm'));
        $this->assertTrue($this->isHidden($html, 'saPersonalView'));
        $this->assertStringContainsString('<span>Enter your full name.</span>', $html);
        $this->assertTrue($this->isHidden($html, 'saPwPanel'));

        $html = $this->pageAfter(['error' => 'Incorrect code, please try again.', $key => 'email_code'], $this->pending());
        $this->assertStringContainsString('id="acctCodeAlert"', $html);
        $this->assertStringContainsString('aria-invalid="true"', $this->tag($html, 'acctCode'));

        // The code ran out: no code box any more, so the message shows at the top of Personal information.
        $html = $this->pageAfter(['error' => 'That code has expired. Enter your new email again to get a new one.', $key => 'email_code']);
        $this->assertStringContainsString('id="saPersonalAlert"', $html);

        $html = $this->pageAfter(['pin_error' => "The two PINs don't match.", 'pin_error_field' => 'new_pin_confirm']);
        $this->assertFalse($this->isHidden($html, 'saPinPanel'));
        $this->assertStringContainsString('id="acctPinAlert"', $html);
        $this->assertStringContainsString('aria-invalid="true"', $this->tag($html, 'acctPin2'));
        $this->assertStringNotContainsString('aria-invalid', $this->tag($html, 'acctPin'));

        // Password, PIN and code boxes are always drawn empty.
        foreach (['acctNew', 'acctConfirm', 'acctCurrent', 'acctPin', 'acctPin2', 'acctPinPassword', 'acctProfilePw'] as $id) {
            $this->assertStringNotContainsString('value=', $this->tag($html, $id), $id);
        }
    }

    public function testAnErrorFromNoKnownFormStillShowsAtTheTop(): void
    {
        $html = $this->pageAfter(['error' => 'Something else went wrong.']);
        $this->assertStringContainsString('<div class="alert alert-danger">Something else went wrong.</div>', $html);
        foreach (['saPersonalForm', 'saPwPanel', 'saPinPanel'] as $id) {
            $this->assertTrue($this->isHidden($html, $id), $id);
        }
    }
}
