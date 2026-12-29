<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Repositories\ScoreRepository;
use BCC\Trust\Core\Services\MemberSelfPageService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * A page's counts never go below zero, and taking something away works at
 * every count. Real SQL: the columns are UNSIGNED, and only the database
 * refuses what falls below zero on the way.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(ScoreRepository::class)]
final class PageCountsStopAtZeroIntegrationTest extends TestCase
{
    private const OWNER = 973101;

    private int $page;

    protected function setUp(): void
    {
        $this->page = MemberSelfPageService::ID_BASE + self::OWNER;
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
    }

    protected function tearDown(): void
    {
        $this->purge();
    }

    private function purge(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}bcc_trust_page_scores WHERE page_id = %d", $this->page));
    }

    /** @param array<string, int|float> $counts */
    private function seed(array $counts): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_trust_page_scores', $counts + ['page_id' => $this->page, 'category_id' => 0, 'page_owner_id' => self::OWNER]), $wpdb->last_error);
    }

    private function read(string $column): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare("SELECT {$column} FROM {$wpdb->prefix}bcc_trust_page_scores WHERE page_id = %d", $this->page));
    }

    /** @return iterable<string, array{int, int, bool, int, int}> reviews and reviewers before, is the reviewer gone too, both after */
    public static function reviews(): iterable
    {
        yield 'none'                             => [0, 0, true, 0, 0];
        yield 'none, the reviewer stays'         => [0, 0, false, 0, 0];
        yield 'one'                              => [1, 1, true, 0, 0];
        yield 'one, the reviewer stays'          => [1, 1, false, 0, 1];
        yield 'several'                          => [5, 3, true, 4, 2];
        yield 'several, the reviewer stays'      => [5, 3, false, 4, 3];
    }

    #[DataProvider('reviews')]
    public function testTakingAReviewAway(int $reviews, int $reviewers, bool $reviewerGone, int $reviewsAfter, int $reviewersAfter): void
    {
        $this->seed(['positive_score' => 0.5, 'vote_count' => $reviews, 'unique_voters' => $reviewers]);

        (new ScoreRepository())->reverseVoteDelta($this->page, 0, 1.0, true, $reviewerGone);

        self::assertSame([$reviewsAfter, $reviewersAfter, 0], [$this->read('vote_count'), $this->read('unique_voters'), $this->read('positive_score')]);
    }

    /** @return iterable<string, array{int, int}> */
    public static function endorsements(): iterable
    {
        yield 'none'    => [0, 0];
        yield 'one'     => [1, 0];
        yield 'several' => [4, 3];
    }

    #[DataProvider('endorsements')]
    public function testTakingAnEndorsementAway(int $before, int $after): void
    {
        $this->seed(['endorsement_count' => $before, 'last_calculated_at' => '2020-01-01 00:00:00']);

        (new ScoreRepository())->decrementEndorsementCount($this->page);

        // The year tells that the write ran: at none, a refused one leaves the same count.
        self::assertSame([$after, 1], [$this->read('endorsement_count'), $this->read('YEAR(last_calculated_at) > 2020')]);
    }
}
