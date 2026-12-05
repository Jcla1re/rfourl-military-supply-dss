<?php

use CodeIgniter\Test\CIUnitTestCase;

/**
 * initials(): the letters in the round avatars (My Profile, the Owner's and Staff's sidebar, Manage Accounts).
 * company_initials(): the Supplier's company avatar (its My Profile and sidebar).
 *
 * @internal
 */
final class InitialsHelperTest extends CIUnitTestCase
{
    public function testFirstAndLastWord(): void
    {
        $this->assertSame('RO', initials('Real Owner'));
        $this->assertSame('JD', initials('juan dela cruz Diaz'), 'first and last word only, upper case');
        $this->assertSame('RO', initials('  Real   Owner  '), 'extra spaces');
        $this->assertSame('S1', initials('Staff Cashier 1'), 'a number as the last word counts');
    }

    public function testSingleLetterMiddleWordsAreSkipped(): void
    {
        $this->assertSame('RP', initials('Richelle D. Paras'));
        $this->assertSame('AC', initials('Ana D Cruz'));
    }

    public function testOneWordGivesOneLetter(): void
    {
        $this->assertSame('M', initials('Maria'));
        $this->assertSame('J', initials('J.'));
    }

    public function testMultibyteLetters(): void
    {
        $this->assertSame('ÑR', initials('Ñoño Reyes'));
        $this->assertSame('ÉÁ', initials('élan ávila'));
    }

    public function testMarksAroundAWordAreIgnored(): void
    {
        $this->assertSame('JO', initials("Jean-Paul O'Brien"));
        $this->assertSame('AB', initials('(Ana) "Bea"'));
    }

    public function testEmptyNames(): void
    {
        $this->assertSame('', initials(''));
        $this->assertSame('', initials(null));
        $this->assertSame('', initials(' . - '));
    }

    // ------------------------------------------------------------ company_initials()

    public function testCompanyInitialsAreTheFirstLetterOfTheFirstTwoWords(): void
    {
        $this->assertSame('MF', company_initials('Manila Field Uniforms Trading'));
        $this->assertSame('MC', company_initials('Marikina Combat Footwear Co.'));
        $this->assertSame('TG', company_initials('Tactical Gear Philippines Inc.'));
        $this->assertSame('PM', company_initials('Precision Metalcraft Supply'));
        $this->assertSame('MD', company_initials('Metro Duty Gear Accessories'));
        $this->assertSame('QE', company_initials('Quiapo Embroidery & Patches Co.'));
    }

    public function testCompanyInitialsSkipSymbolWordsAndMarks(): void
    {
        $this->assertSame('AB', company_initials('& Acme - Bros.'), 'words with no letter or digit are skipped');
        $this->assertSame('AB', company_initials('"Acme" (Bros) Trading'), 'marks around a word are ignored');
        $this->assertSame('DT', company_initials('  demo   trading  '), 'upper case, extra spaces');
    }

    public function testCompanyInitialsOneWordGivesItsFirstTwoLetters(): void
    {
        $this->assertSame('AC', company_initials('Acme'));
        $this->assertSame('AC', company_initials('Acme & .'));
        $this->assertSame('A', company_initials('A.'), 'a one-letter word gives one letter');
    }

    public function testCompanyInitialsMultibyte(): void
    {
        $this->assertSame('ÑE', company_initials('ñoño Enterprises'));
        $this->assertSame('ÉL', company_initials('Élan'));
    }

    public function testCompanyInitialsEmpty(): void
    {
        $this->assertSame('', company_initials(''));
        $this->assertSame('', company_initials(null));
        $this->assertSame('', company_initials(' & - . '));
    }

    public function testInitialsIsUnchangedForCompanyNames(): void
    {
        $this->assertSame('TI', initials('Tactical Gear Philippines Inc.'), 'people keep first + last word');
    }
}
