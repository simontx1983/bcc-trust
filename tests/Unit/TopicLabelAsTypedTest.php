<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Repositories\HallRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A topic Hall's label is stored as typed, backslashes included, both when
 * the Hall is created and when staff rename the topic. WordPress takes one
 * level of backslashes off post meta; the stand-in does the same.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TopicLabelAsTypedTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        eval(<<<'PHP'
            function wp_slash(string $value): string { return addslashes($value); }
            function update_post_meta(int $id, string $key, string $value): bool
            {
                $GLOBALS['__post_meta'][$id][$key] = stripslashes($value);
                return true;
            }
            PHP);
        $GLOBALS['__post_meta'] = [];
    }

    /** @return array<string, array{string}> */
    public static function labels(): array
    {
        return [
            'plain'         => ['Lending'],
            'quotes'        => ['Bob\'s "DeFi"'],
            'backslashes'   => ['a\\b and \\\\c'],
            'ends with one' => ['DeFi\\'],
        ];
    }

    #[DataProvider('labels')]
    public function testTheLabelIsStoredAsTyped(string $label): void
    {
        HallRepository::writeTopicHallMeta(5, 'defi', $label);
        HallRepository::writeTopicLabel(6, $label);

        self::assertSame(
            [
                5 => [
                    HallRepository::META_KIND        => HallRepository::KIND_HALL,
                    HallRepository::META_TOPIC       => 'defi',
                    HallRepository::META_TOPIC_LABEL => $label,
                ],
                6 => [HallRepository::META_TOPIC_LABEL => $label],
            ],
            $GLOBALS['__post_meta']
        );
    }
}
