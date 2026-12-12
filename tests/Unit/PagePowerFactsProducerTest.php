<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Repositories\PagePowerReadRepository as Repository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Raw producer validation; actual SQL semantics belong to both CI DB jobs. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PagePowerFactsProducerTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/page-power-facts-producer-stubs.php';
        $GLOBALS['wpdb'] = new \PagePowerFactsWpdb();
    }

    /** @param array<string,mixed> $overrides */
    private static function row(int $id, array $overrides = []): object
    {
        return (object) array_replace(['ID' => (string) $id, 'post_id' => (string) $id,
            'post_author' => '711', 'post_type' => 'peepso-page', 'post_status' => 'publish'], $overrides);
    }

    public function testScopeRetainsDraftMissingAndNonPageFactsWithoutTreatingThemAsPublished(): void
    {
        $GLOBALS['wpdb']->answer = [self::row(710), self::row(720, ['post_status' => 'draft']),
            self::row(730, ['post_id' => null, 'post_author' => null, 'post_type' => null, 'post_status' => null]),
            self::row(740, ['post_type' => 'post'])];
        $facts = Repository::validatorPageFacts([710, 720, 730, 740]);
        self::assertTrue($facts[710]['published']);
        self::assertSame('draft', $facts[720]['post_status']);
        self::assertFalse($facts[720]['published']);
        self::assertFalse($facts[730]['post_exists']);
        self::assertSame(0, $facts[730]['author_id']);
        self::assertFalse($facts[730]['published']);
        self::assertSame('post', $facts[740]['post_type']);
        self::assertFalse($facts[740]['published']);
        self::assertSame(1, $GLOBALS['wpdb']->queries);
    }

    public function testAnExistingPostsNullAuthorIsNeverASynthesizedMissingAuthor(): void
    {
        $GLOBALS['wpdb']->answer = [self::row(710, ['post_author' => null])];
        $this->expectException(RepositoryReadFailure::class);
        Repository::validatorPageFacts([710]);
    }

    public function testAMissingPostMustHaveConfirmedNullPostColumns(): void
    {
        $GLOBALS['wpdb']->answer = [self::row(710, ['post_id' => null])];
        $this->expectException(RepositoryReadFailure::class);
        Repository::validatorPageFacts([710]);
    }

    public function testAnOmittedPostColumnIsNotAConfirmedAbsentPost(): void
    {
        $row = self::row(710);
        unset($row->post_id);
        $GLOBALS['wpdb']->answer = [$row];
        $this->expectException(RepositoryReadFailure::class);
        Repository::validatorPageFacts([710]);
    }

    public function testFailedOrMalformedProducerResultsDoNotUsePriorScopeFacts(): void
    {
        $GLOBALS['wpdb']->last_result = [self::row(710)];
        $GLOBALS['wpdb']->fails = true;
        try {
            Repository::validatorPageFacts([710]);
            self::fail('A failed read must refuse its old rows.');
        } catch (RepositoryReadFailure) {
            self::assertSame(1, $GLOBALS['wpdb']->queries);
        }
        $GLOBALS['wpdb']->fails = false;
        $GLOBALS['wpdb']->answer = null;
        $this->expectException(RepositoryReadFailure::class);
        Repository::validatorPageFacts([710]);
    }

    public function testForeignDuplicateAndOverflowRowsRefuseTheWholeProjection(): void
    {
        foreach ([[self::row(999)], [self::row(710), self::row(710)], [self::row(710), self::row(720), self::row(730)]] as $rows) {
            $GLOBALS['wpdb']->answer = $rows;
            try {
                Repository::validatorPageFacts([710, 720]);
                self::fail('Unresolved scope data cannot produce a partial answer.');
            } catch (RepositoryReadFailure) {
                self::assertTrue(true);
            }
        }
    }

    public function testTheKindWrapperKeepsAnUnpublishedBindingAndBoundsRefuseBeforeSql(): void
    {
        $GLOBALS['wpdb']->answer = [self::row(710, ['post_status' => 'draft'])];
        self::assertSame([710 => 711], Repository::validatorPageAuthors([710]));
        self::assertSame(1, $GLOBALS['wpdb']->queries);
        $GLOBALS['wpdb']->queries = 0;
        try {
            Repository::validatorPageFacts(range(1, 101));
            self::fail('The requested-id batch must not truncate.');
        } catch (RepositoryReadFailure) {
            self::assertSame(0, $GLOBALS['wpdb']->queries);
        }
    }
}
