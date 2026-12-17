<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Support\PlainTextFields;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The text a member typed leaves the API as typed.
 *
 * WordPress stores a display name and an About text entity-encoded ("&amp;"),
 * so the API used to hand the website a literal "&amp;" for a member who
 * typed "&". These cases use the stored forms WordPress really writes
 * (measured with wp_update_user() as a member without `unfiltered_html`):
 * `&` is stored `&amp;`, a lone `<` and `>` are stored `&lt;` `&gt;`, and
 * the quote characters come back as typed or as `&quot;` / `&#039;`.
 */
#[CoversClass(PlainTextFields::class)]
final class PlainTextFieldsTest extends TestCase
{
    /** @return array<string, array{string, string}> stored, as typed */
    public static function stored(): array
    {
        return [
            'an ampersand'                    => ['Tom &amp; Jerry', 'Tom & Jerry'],
            'an ampersand already stored'     => ['Fish &amp; Chips &amp; Peas', 'Fish & Chips & Peas'],
            'less-than and greater-than'      => ['a &lt; b &gt; c', 'a < b > c'],
            'double quotes'                   => ['say &quot;hi&quot;', 'say "hi"'],
            'a single quote, as typed'        => ["it's", "it's"],
            'a single quote, as an entity'    => ['it&#039;s', "it's"],
            'a single quote, short hex'       => ['it&#x27;s', "it's"],
            'all of them together'            => ['Tom &amp; Jerry&#039;s &quot;Lab&quot; &lt;3', 'Tom & Jerry\'s "Lab" <3'],
            'a bare ampersand is left alone'  => ['Tom & Jerry', 'Tom & Jerry'],
            'an ampersand before a word'      => ['R&D and AT&T', 'R&D and AT&T'],
            'a typed entity-looking text is read once' => ['&amp;amp;', '&amp;'],
            'an emoji stored as a number'     => ['hi &#x1f602;', 'hi 😂'],
            'text that is not entities'       => ['日本語 — café', '日本語 — café'],
            'nothing to decode'               => ['plain', 'plain'],
            'empty'                           => ['', ''],
        ];
    }

    #[DataProvider('stored')]
    public function testStoredTextComesBackAsTyped(string $stored, string $typed): void
    {
        self::assertSame($typed, PlainTextFields::decode($stored));
    }

    /**
     * Nothing becomes HTML on the way: an escaped tag becomes the CHARACTERS of a
     * tag, in a string. It is the website's job to draw a string as text, and it does.
     */
    public function testEscapedMarkupBecomesTextCharactersOnly(): void
    {
        $out = PlainTextFields::decode('&lt;script&gt;alert(1)&lt;/script&gt; &amp; &lt;img src=x onerror=alert(1)&gt;');

        self::assertSame('<script>alert(1)</script> & <img src=x onerror=alert(1)>', $out);
        self::assertSame(
            '"<script>alert(1)<\/script> & <img src=x onerror=alert(1)>"',
            json_encode($out),
            'still one JSON string'
        );
    }

    public function testOnlyTheListedKeysAreDecodedAtAnyDepth(): void
    {
        $in = [
            'data' => [
                'items' => [
                    [
                        'name'         => 'R &amp; D',
                        'handle'       => 'a&amp;b',
                        'bio'          => 'We do A &amp; B',
                        'body'         => ['text' => 'a &amp; b'],
                        'author'       => ['display_name' => 'Tom &amp; Jerry', 'bio' => ['not', 'a', 'string']],
                        'description'  => 'Fish &amp; &quot;Chips&quot;',
                        'html'         => '<p>a &amp; b</p>',
                        'excerpt'      => 'a &amp; b',
                        'mentions'     => [['display_name' => 'A &amp; B', 'handle' => 'ab']],
                        'count'        => 3,
                        'display_name' => null,
                    ],
                ],
            ],
            '_meta' => ['version' => 'v1'],
        ];

        $out = PlainTextFields::inResponse($in);

        $item = $out['data']['items'][0];
        self::assertSame('R & D', $item['name']);
        self::assertSame('We do A & B', $item['bio']);
        self::assertSame('Fish & "Chips"', $item['description']);
        self::assertSame('Tom & Jerry', $item['author']['display_name']);
        self::assertSame('A & B', $item['mentions'][0]['display_name']);

        // Everything else is as it was.
        self::assertSame('a&amp;b', $item['handle']);
        self::assertSame(['text' => 'a &amp; b'], $item['body']);
        self::assertSame('<p>a &amp; b</p>', $item['html']);
        self::assertSame('a &amp; b', $item['excerpt']);
        self::assertSame(['not', 'a', 'string'], $item['author']['bio']);
        self::assertSame(3, $item['count']);
        self::assertNull($item['display_name']);
        self::assertSame(['version' => 'v1'], $out['_meta']);
    }

    public function testAListIndexedByNumbersIsNeverMistakenForAKey(): void
    {
        self::assertSame(['a &amp; b', 'x'], PlainTextFields::inResponse(['a &amp; b', 'x']));
    }

    public function testTheKeyListIsExactlyTheOnesTheDesignNames(): void
    {
        self::assertSame(['display_name', 'name', 'bio', 'description'], PlainTextFields::KEYS);
    }
}
