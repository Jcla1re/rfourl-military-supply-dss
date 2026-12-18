<?php

namespace App\Libraries;

/**
 * The staff contact number (Staff "My Account"): the same rule and normalisation as the Owner's
 * My Profile (Admin\SettingsController::normalisePhone(), which is private, so this is an identical
 * copy; tests/unit/StaffPhoneTest.php checks both give the same result for the same input).
 */
class StaffPhone
{
    /** The Owner's message for a number that doesn't fit. */
    public const MESSAGE = 'Use an 11-digit mobile number like 0917 123 4567.';

    /**
     * "0917 123 4567", "0917-123-4567" or "+63 917 123 4567" -> "09171234567". Null when blank;
     * false when it is not an 11-digit mobile number starting with 09 (after removing spaces and hyphens).
     */
    public static function normalise($typed): string|false|null
    {
        $typed = trim((string) $typed);
        if ($typed === '') {
            return null;
        }
        if (! preg_match('/^[0-9 +\-]+$/', $typed)) {
            return false;
        }

        $digits = str_replace([' ', '-'], '', $typed);
        if (str_starts_with($digits, '+63')) {
            $digits = '0' . substr($digits, 3);
        }

        return preg_match('/^09\d{9}$/', $digits) ? $digits : false;
    }

    /** "09171234567" shown as "0917 123 4567" (as on the Owner's page); any other saved value as it is. */
    public static function display(?string $phone): string
    {
        $phone  = (string) $phone;
        $digits = preg_replace('/\D+/', '', $phone);

        return preg_match('/^09\d{9}$/', $digits) ? substr($digits, 0, 4) . ' ' . substr($digits, 4, 3) . ' ' . substr($digits, 7) : $phone;
    }
}
