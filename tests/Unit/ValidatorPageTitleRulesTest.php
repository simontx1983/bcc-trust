<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Services {
    // Namespaced: a stub file declares the global one without a guard.
    if (!function_exists(__NAMESPACE__ . '\sanitize_text_field')) {
        function sanitize_text_field(string $text): string
        {
            return trim(strip_tags($text));
        }
    }
}

namespace BCC\Trust\Onchain\Tests\Unit {

use BCC\Trust\Onchain\Services\ValidatorPageTitleSync;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which stored title a validator's name asks for. */
#[CoversClass(ValidatorPageTitleSync::class)]
final class ValidatorPageTitleRulesTest extends TestCase
{
    private const ADDRESS = '7Np41oeYqPefeNQEHSv1UDhYrehxin3NStELsSKCT4K2';

    /** @return iterable<string, array{string, string, string|null}> */
    public static function titles(): iterable
    {
        yield 'address becomes the name' => [self::ADDRESS, 'Name', 'Name'];
        yield 'short address becomes the name' => ['7Np41o...T4K2', 'Name', 'Name'];
        yield 'longer short address becomes the name' => ['7Np41oeY...T4K2', 'Name', 'Name'];
        yield 'renamed' => ['Old', 'New', 'New'];
        yield 'only the letter case changed' => ['name', 'Name', 'Name'];
        yield 'already right' => ['Name', 'Name', null];
        yield 'no name' => ['Name', '', null];
        yield 'one address form for another' => [self::ADDRESS, '7Np41o...T4K2', null];
        yield 'the name was taken away' => ['Name', '7Np41o...T4K2', '7Np41o...T4K2'];
    }

    #[DataProvider('titles')]
    public function testWantedTitle(string $title, string $moniker, ?string $wanted): void
    {
        self::assertSame($wanted, ValidatorPageTitleSync::wantedTitle($title, $moniker, self::ADDRESS));
    }

    public function testOnlyThisValidatorsAddressCounts(): void
    {
        self::assertTrue(ValidatorPageTitleSync::isAddressForm(self::ADDRESS, self::ADDRESS));
        self::assertFalse(ValidatorPageTitleSync::isAddressForm('8Np41o...T4K2', self::ADDRESS));
        self::assertFalse(ValidatorPageTitleSync::isAddressForm('', ''));
        self::assertFalse(ValidatorPageTitleSync::isAddressForm('...', ''));
    }
}

}
