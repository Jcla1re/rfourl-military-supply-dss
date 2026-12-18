<?php

use App\Controllers\Admin\SettingsController;
use App\Libraries\StaffPhone;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The staff contact number rule (App\Libraries\StaffPhone) is an identical copy of the Owner's
 * private SettingsController::normalisePhone(): the same input must always give the same result.
 *
 * @internal
 */
final class StaffPhoneTest extends CIUnitTestCase
{
    private const INPUTS = [
        '', '   ', '09171234567', '0917 123 4567', '0917-123-4567', ' 0917 123 4567 ', '+63 917 123 4567',
        '+639171234567', '+63-917-123-4567', '9171234567', '0917 123 456', '0917 123 45678', '12345',
        'fsfsffsf', '0917.123.4567', '(0917) 123 4567', '+1 917 123 4567', '08171234567', '++639171234567',
        '0917 123 4567 ext', '63 917 123 4567', '+63 0917 123 4567',
    ];

    public function testTheSameResultAsTheOwnersRuleForEveryInput(): void
    {
        $owner = new ReflectionMethod(SettingsController::class, 'normalisePhone');
        $owner->setAccessible(true);

        foreach (self::INPUTS as $typed) {
            $this->assertSame($owner->invoke(null, $typed), StaffPhone::normalise($typed), "'{$typed}'");
        }
    }

    public function testAcceptedFormsAreSavedAsElevenDigits(): void
    {
        foreach (['0917 123 4567', '0917-123-4567', '+63 917 123 4567', '09171234567'] as $typed) {
            $this->assertSame('09171234567', StaffPhone::normalise($typed), $typed);
        }
        $this->assertNull(StaffPhone::normalise(''));
        foreach (['fsfsffsf', '12345', '0917 123 456'] as $typed) {
            $this->assertFalse(StaffPhone::normalise($typed), $typed);
        }
    }

    public function testTheMessageIsTheOwners(): void
    {
        $this->assertStringContainsString(
            "'" . StaffPhone::MESSAGE . "'",
            (string) file_get_contents(APPPATH . 'Controllers/Admin/SettingsController.php')
        );
    }

    public function testDisplayGroupsAnElevenDigitNumber(): void
    {
        $this->assertSame('0917 123 4567', StaffPhone::display('09171234567'));
        $this->assertSame('old value', StaffPhone::display('old value'));
        $this->assertSame('', StaffPhone::display(null));
    }
}
