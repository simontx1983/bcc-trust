<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Support\OperatorLinkRules;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which addresses and names an operator may put on their validator pages. */
#[CoversClass(OperatorLinkRules::class)]
final class OperatorLinkRulesTest extends TestCase
{
    /** @return list<array<string, string|bool>> the cases the website is tested with too */
    private static function cases(string $of): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__) . '/Fixtures/operator-link-cases.json'), true, 8, JSON_THROW_ON_ERROR)[$of];
    }

    /** @return iterable<string, array{string, string, string|null}> field, typed, kept */
    public static function addresses(): iterable
    {
        foreach (self::cases('addresses') as $case) {
            yield "{$case['field']}: {$case['why']}, {$case['url']}" => [$case['field'], $case['url'], $case['ok'] ? $case['url'] : null];
        }
        // What a browser would write out in another way first.
        yield 'spaces around it'              => ['website_url', "  https://anvil.example \n", 'https://anvil.example'];
        yield 'capitals'                      => ['discord_url', 'HTTPS://Discord.com/invite/anvil', 'https://Discord.com/invite/anvil'];
        yield 'nothing typed'                 => ['x_url', '   ', ''];
        yield 'letters in the path'           => ['links', 'https://anvil.example/über', 'https://anvil.example/%C3%BCber'];
        yield 'no scheme'                     => ['website_url', 'anvil.example', null];
        yield 'no host'                       => ['website_url', 'https:///path', null];
        yield 'a number address, one part'    => ['website_url', 'https://2130706433/', null];
        yield 'a number address, hex end'     => ['website_url', 'https://127.0.0.0x1/', null];
        yield 'a user name'                   => ['website_url', 'https://anvil.example@other.example/', null];
        yield 'letters in the host'           => ['website_url', 'https://bücher.example/', null];
        yield 'a space inside'                => ['website_url', 'https://anvil.example/a b', null];
        yield 'a line break inside'           => ['website_url', "https://anvil.example/a\nb", null];
        yield 'a backslash'                   => ['website_url', 'https://anvil.example\\@other.example/', null];
        yield 'a quote mark'                  => ['website_url', 'https://anvil.example/"onclick', null];
        yield 'an angle bracket'              => ['website_url', 'https://anvil.example/<b>', null];
        yield 'too long once written out'     => ['links', 'https://a.example/' . str_repeat('ü', 100), null];
        yield 'one dot as a part'             => ['youtube_url', 'https://www.youtube.com/c/./redirect', null];
        yield 'two dots at the end'           => ['youtube_url', 'https://www.youtube.com/c/..', null];
        yield 'two dots after the ?'          => ['x_url', 'https://x.com/anvil?a=/../b', 'https://x.com/anvil?a=/../b'];
        yield 'telegram: a line after it'     => ['telegram_url', "https://t.me/anvil\nx", null];
    }

    #[DataProvider('addresses')]
    public function testAnAddressIsKeptAsTypedOrRefused(string $field, string $typed, ?string $kept): void
    {
        self::assertSame($kept, OperatorLinkRules::address($field, $typed));
        if ($kept !== null) {
            self::assertSame($kept, OperatorLinkRules::address($field, $kept), 'saving what was read changes nothing');
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function names(): iterable
    {
        foreach (self::cases('names') as $case) {
            yield $case['why'] => [$case['name'], $case['ok']];
        }
    }

    #[DataProvider('names')]
    public function testANameIsOneLineWithSomethingToSee(string $name, bool $ok): void
    {
        $url = 'https://docs.example';
        self::assertSame(
            $ok ? ['links' => [['label' => trim($name), 'url' => $url]]] : ['refused' => 'links[0].label'],
            OperatorLinkRules::links([['label' => $name, 'url' => $url]])
        );
    }

    public function testAnAddressSavedEarlierIsJudgedByWhereItLeads(): void
    {
        self::assertTrue(OperatorLinkRules::belongs('x_url', 'http://twitter.com/anvil'), 'http was allowed then');
        self::assertTrue(OperatorLinkRules::belongs('website_url', 'http://anvil.example'));
        self::assertFalse(OperatorLinkRules::belongs('x_url', 'https://anvil.example'));
        self::assertFalse(OperatorLinkRules::belongs('x_url', 'https://x.com:8443/anvil'));
        self::assertFalse(OperatorLinkRules::belongs('discord_url', ''));
        self::assertFalse(OperatorLinkRules::belongs('telegram_url', 'http://t.me/proxy?server=a'));
        self::assertFalse(OperatorLinkRules::belongs('website_url', 'javascript:alert(1)'), 'no web address');
    }

    public function testAListOfLinksIsKeptInItsOrder(): void
    {
        $sent = [
            ['label' => ' Docs ', 'url' => 'https://docs.example/'],
            ['url' => 'https://status.example', 'label' => str_repeat('é', 30)],
            ['label' => '👩‍🚒 دليل', 'url' => 'https://guide.example'],
        ];
        $kept = [
            ['label' => 'Docs', 'url' => 'https://docs.example/'],
            ['label' => str_repeat('é', 30), 'url' => 'https://status.example'],
            ['label' => '👩‍🚒 دليل', 'url' => 'https://guide.example'],
        ];

        self::assertSame(['links' => $kept], OperatorLinkRules::links($sent));
        self::assertSame($kept, OperatorLinkRules::fromStored(OperatorLinkRules::toStore($kept)));
        self::assertSame(['links' => []], OperatorLinkRules::links([]));
        self::assertSame('', OperatorLinkRules::toStore([]));
        self::assertSame([], OperatorLinkRules::fromStored(''));
    }

    /** @return iterable<string, array{mixed, string}> what is sent, the place it names */
    public static function refusedLists(): iterable
    {
        $good  = ['label' => 'Docs', 'url' => 'https://docs.example'];
        $label = static fn (mixed $label): array => [$good, ['label' => $label] + $good];

        yield 'no list'             => ['https://docs.example', 'links'];
        yield 'null'                => [null, 'links'];
        yield 'named places'        => [['a' => $good], 'links'];
        yield 'six links'           => [array_fill(0, 6, $good), 'links'];
        yield 'not a link'          => [[$good, 'x'], 'links[1]'];
        yield 'something extra'     => [[$good + ['rel' => 'x']], 'links[0]'];
        yield 'no address'          => [[['label' => 'Docs']], 'links[0].url'];
        yield 'empty address'       => [[['label' => 'Docs', 'url' => ' ']], 'links[0].url'];
        yield 'http address'        => [[$good, $good, ['label' => 'Docs', 'url' => 'http://docs.example']], 'links[2].url'];
        yield 'no name'             => [[['url' => 'https://docs.example']], 'links[0].label'];
        yield 'empty name'          => [$label('  '), 'links[1].label'];
        yield 'name is a number'    => [$label(5), 'links[1].label'];
        yield 'broken characters'   => [$label("Do\xC3cs"), 'links[1].label'];
    }

    #[DataProvider('refusedLists')]
    public function testARefusedListNamesTheFirstMistake(mixed $sent, string $place): void
    {
        self::assertSame(['refused' => $place], OperatorLinkRules::links($sent));
    }

    public function testStoredTextThatIsNoListOfLinksShowsNothing(): void
    {
        self::assertSame([], OperatorLinkRules::fromStored('not json'));
        self::assertSame([], OperatorLinkRules::fromStored('"text"'));
        self::assertSame(
            [['label' => 'Docs', 'url' => 'https://docs.example']],
            OperatorLinkRules::fromStored('["x", {"label": "Docs"}, {"label": "Old", "url": "http://a.example"}, {"label": "Docs", "url": "https://docs.example", "x": 1}]')
        );
        $many = array_fill(0, 9, ['label' => 'Docs', 'url' => 'https://docs.example']);
        self::assertCount(OperatorLinkRules::MAX_LINKS, OperatorLinkRules::fromStored((string) json_encode($many)));
    }
}
