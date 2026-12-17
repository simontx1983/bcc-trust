<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\REST\MyProfileFieldsEndpoint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The edit box of the profile fields shows what the member typed: a text or textarea answer
 * is read back from its stored form, and no other kind of field is touched.
 *
 * `plainTextValue()` is private; the house pattern for this class is reflection. These tests
 * prove the rule on the value. That the one call site passes the field's value and type
 * through is covered by review of the diff.
 */
#[CoversClass(MyProfileFieldsEndpoint::class)]
final class MyProfileFieldsPlainTextValueTest extends TestCase
{
    /** @return array<string, array{mixed, string, mixed}> */
    public static function values(): array
    {
        return [
            'a text answer is read back'          => ['Fish &amp; chips', 'text', 'Fish & chips'],
            'a textarea answer is read back'      => ['Line &lt;one&gt;', 'textarea', 'Line <one>'],
            'a typed entity stays the typed text' => ['I typed &amp;lt;3', 'text', 'I typed &lt;3'],
            'a url is never rewritten'            => ['https://example.org/?a=1&amp;b=2', 'url', 'https://example.org/?a=1&amp;b=2'],
            'a date is never rewritten'           => ['2026-12-17 &amp;', 'date', '2026-12-17 &amp;'],
            'a choice is never rewritten'         => ['a &amp; b', 'select', 'a &amp; b'],
            'a number is left as it is'           => [12, 'text', 12],
            'a list is left as it is'             => [['a &amp; b'], 'textarea', ['a &amp; b']],
            'null is left as it is'               => [null, 'text', null],
        ];
    }

    /**
     * @param mixed $value
     * @param mixed $expected
     */
    #[DataProvider('values')]
    public function testOnlyATextOrTextareaStringIsReadBack($value, string $type, $expected): void
    {
        $call = new ReflectionMethod(MyProfileFieldsEndpoint::class, 'plainTextValue');

        self::assertSame($expected, $call->invoke(null, $value, $type));
    }
}
