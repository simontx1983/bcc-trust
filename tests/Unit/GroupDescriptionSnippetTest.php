<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\GroupsService;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A community card's description (GroupsService::truncateDescription), shared
 * by the group detail card and GET /halls' cards: never markup, never a
 * blank string, never longer than the card's snippet.
 */
#[CoversMethod(GroupsService::class, 'truncateDescription')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class GroupDescriptionSnippetTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/wp-strip-all-tags-stub.php';
    }

    /** @return array<string, array{string, string|null}> */
    public static function descriptions(): array
    {
        return [
            'tags are stripped'               => ['<p>Talk <strong>DeFi</strong> here</p>', 'Talk DeFi here'],
            'a script is removed whole'       => ['<script>alert(1)</script>Real words', 'Real words'],
            'whitespace collapses'            => ["One\n\n  two\tthree", 'One two three'],
            'plain text is kept'              => ['A Hall for DeFi', 'A Hall for DeFi'],
            'empty is null'                   => ['', null],
            'markup with no words is null'    => ['<p>  </p><br/>', null],
        ];
    }

    #[DataProvider('descriptions')]
    public function testACardDescriptionIsPlainText(string $raw, ?string $expected): void
    {
        self::assertSame($expected, GroupsService::truncateDescription($raw));
    }

    /** Over the limit: cut at 200 characters (multibyte-safe), then "…". */
    public function testALongDescriptionIsCutWithAnEllipsis(): void
    {
        $snippet = GroupsService::truncateDescription(str_repeat('é', 250));

        self::assertSame(str_repeat('é', 200) . '…', $snippet);
        self::assertSame('short', GroupsService::truncateDescription('short'), 'under the limit: unchanged');
    }
}
