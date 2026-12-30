<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Integration\PeepSoIntegration;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * What a claim does with the watches of the page, on both ways in: the claim
 * itself, and `bcc_page_claim_followers_drain`, which a resubmitted claim
 * fires for a page its operator already owns. Which rows go is proved on real
 * tables in PageWatchIntegrationTest.
 */
#[Group('unit')]
#[RunTestsInSeparateProcesses]
final class PageClaimWatchesTest extends TestCase
{
    private const PAGE = 7;
    private const USER = 500;

    protected function setUp(): void
    {
        if (!defined('ABSPATH')) {
            define('ABSPATH', '/tmp/wp/');
        }
        require_once __DIR__ . '/../Stubs/page-follow-drain-stubs.php';
        $GLOBALS['__bcc_drain'] = [
            'ended'        => [],
            'queued'       => [],
            'errors'       => [],
            'warnings'     => [],
            'author_reads' => 0,
            'page_members' => [],
            'post_author'  => [self::PAGE => self::USER],
        ];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_drain']);
    }

    private function retry(int $userId, int $pageId): void
    {
        (new ReflectionClass(PeepSoIntegration::class))->newInstanceWithoutConstructor()->onClaimFollowersDrain($userId, $pageId);
    }

    public function testAResubmittedClaimEndsTheOwnersWatchesOnceMoreAndCountsThePageAgain(): void
    {
        $GLOBALS['__bcc_drain']['delete_matches'] = 2;

        $this->retry(self::USER, self::PAGE);

        self::assertSame([[self::PAGE, self::USER]], $GLOBALS['__bcc_drain']['ended']);
        self::assertSame([self::PAGE], $GLOBALS['__bcc_drain']['queued']);
        self::assertSame([], $GLOBALS['__bcc_drain']['errors']);
    }

    public function testWithNothingToEndThePageIsNotCountedAgain(): void
    {
        $this->retry(self::USER, self::PAGE);

        self::assertSame([], $GLOBALS['__bcc_drain']['queued']);
        self::assertSame([], $GLOBALS['__bcc_drain']['errors']);
    }

    public function testAFailedDeleteIsLoggedAndSettlesNothing(): void
    {
        $GLOBALS['__bcc_drain']['fail_delete'] = true;

        $this->retry(self::USER, self::PAGE);

        self::assertCount(1, $GLOBALS['__bcc_drain']['errors']);
        self::assertSame(['page_id' => self::PAGE, 'owner_id' => self::USER], $GLOBALS['__bcc_drain']['errors'][0]['ctx']);
        self::assertSame([], $GLOBALS['__bcc_drain']['queued']);
    }

    public function testAClaimerWhoIsNotTheAuthorEndsNothing(): void
    {
        $GLOBALS['__bcc_drain']['post_author'][self::PAGE] = 999;

        $this->retry(self::USER, self::PAGE);

        self::assertSame([], $GLOBALS['__bcc_drain']['ended']);
        self::assertCount(1, $GLOBALS['__bcc_drain']['warnings'], 'the mismatch is reported');
        self::assertSame(999, $GLOBALS['__bcc_drain']['warnings'][0]['ctx']['current_author']);
    }

    public function testAnUnownedPageIsTheClaimsBusinessNotTheRetrys(): void
    {
        $GLOBALS['__bcc_drain']['post_author'][self::PAGE] = 0;

        $this->retry(self::USER, self::PAGE);

        self::assertSame([], $GLOBALS['__bcc_drain']['ended']);
    }

    public function testNonPositiveIdentifiersAskNothing(): void
    {
        $this->retry(0, self::PAGE);
        $this->retry(self::USER, 0);

        self::assertSame(0, $GLOBALS['__bcc_drain']['author_reads']);
        self::assertSame([], $GLOBALS['__bcc_drain']['ended']);
    }
}
