<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Core\Services\NotificationViewService;
use BCC\Trust\Core\Support\NotificationType;
use BCC\Trust\Core\Support\PushPayload;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Four bells open what they are about, not the front page: a review of the
 * member's own profile, a holders community that is live, a reliability
 * warning and a removed claim badge.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class NotificationOpensItsSubjectTest extends TestCase
{
    private const READER   = 9;
    private const REVIEWER = 7;
    private const GROUP    = 31;
    private const CLAIM    = 55;
    private const PAGE     = 640;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['notification-actor-handle', 'notification-join-request-link', 'notification-claim-link'] as $stubs) {
            require_once dirname(__DIR__) . "/Stubs/{$stubs}-stubs.php";
        }
        $GLOBALS['__bcc_nah'] = [
            'users' => [
                self::READER   => ['login' => 'u9', 'display' => 'Nine'],
                self::REVIEWER => ['login' => 'u7', 'display' => 'Seven'],
            ],
            'meta'  => [
                self::READER   => ['bcc_handle' => 'nine'],
                self::REVIEWER => ['bcc_handle' => 'seven'],
            ],
        ];
        $GLOBALS['__njr_groups'] = [self::GROUP => (object) ['post_name' => 'anvil-holders']];
        $GLOBALS['__ncl_claims'] = [self::CLAIM => ['entity_type' => 'validator', 'entity_id' => 12]];
        $GLOBALS['__ncl_pages']  = ['validator:12' => [self::PAGE]];
        $GLOBALS['__ncl_posts']  = [self::PAGE => ['name' => 'anvil-node', 'type' => 'validator']];
        $GLOBALS['__ncl_status'] = [];
        $GLOBALS['__ncl_fail']   = '';
    }

    private static function linkOf(string $type, int $externalId, int $fromUserId = self::READER): string
    {
        $row = (object) [
            'not_id'           => 1,
            'not_user_id'      => self::READER,
            'not_from_user_id' => $fromUserId,
            'not_external_id'  => $externalId,
            'not_act_id'       => 0,
            'not_type'         => $type,
            'not_message'      => 'A message.',
            'not_timestamp'    => '2026-12-29 10:00:00',
            'not_read'         => 0,
        ];
        $shaped = (new \ReflectionMethod(NotificationViewService::class, 'shapeRow'))->invoke(null, $row);
        self::assertIsArray($shaped);

        return $shaped['link'];
    }

    public function testAReviewOfTheReadersProfileOpensTheReadersReviews(): void
    {
        $profile = MemberSelfPageService::selfPageId(self::READER);

        self::assertSame('/u/nine/reviews', self::linkOf(NotificationType::REVIEW, $profile, self::REVIEWER), "the reader's handle, not the reviewer's");
    }

    public function testAReviewOfAProfileWhoseHandleIsUnknownKeepsTheFrontPage(): void
    {
        self::assertSame('/', self::linkOf(NotificationType::REVIEW, MemberSelfPageService::selfPageId(404), self::REVIEWER));
    }

    public function testAReviewOfAPageStillOpensThatPage(): void
    {
        self::assertSame('/v/anvil-node', self::linkOf(NotificationType::REVIEW, self::PAGE, self::REVIEWER));
    }

    /** One place builds the address for the bell and for the push. */
    public function testThePushForAReviewOpensWhatItsBellOpens(): void
    {
        $profile = MemberSelfPageService::selfPageId(self::READER);

        foreach ([[self::PAGE, '/v/anvil-node'], [$profile, '/u/nine/reviews'], [641, '/'], [0, '/']] as [$pageId, $link]) {
            foreach ([1, 3] as $count) {
                self::assertSame($link, PushPayload::forReview($count, ['actor_handle' => 'seven', 'page_id' => $pageId])['url']);
            }
            self::assertSame($link, self::linkOf(NotificationType::REVIEW, $pageId, self::REVIEWER));
        }
    }

    public function testALiveHoldersCommunityOpensThatCommunity(): void
    {
        self::assertSame('/communities/anvil-holders', self::linkOf(NotificationType::HOLDER_COMMUNITY_LIVE, self::GROUP));
        self::assertSame('/communities', self::linkOf(NotificationType::HOLDER_COMMUNITY_LIVE, 999), 'a community that is gone');
    }

    /** An old bell never leads to a page that was taken down since. */
    public function testWhatIsNoLongerPublishedIsNotLinked(): void
    {
        $GLOBALS['__ncl_status'] = [self::GROUP => 'draft', self::PAGE => 'trash'];

        self::assertSame('/communities', self::linkOf(NotificationType::HOLDER_COMMUNITY_LIVE, self::GROUP));
        self::assertSame('/', self::linkOf(NotificationType::CLAIM_BADGE_REMOVED, self::CLAIM));
    }

    public function testTheFirstPublishedPageOfAClaimIsLinked(): void
    {
        $GLOBALS['__ncl_pages']['validator:12'] = [641, self::PAGE];
        $GLOBALS['__ncl_posts'][641]            = ['name' => 'old-page', 'type' => 'validator'];
        $GLOBALS['__ncl_status'][641]           = 'trash';

        self::assertSame('/v/anvil-node', self::linkOf(NotificationType::CLAIM_BADGE_REMOVED, self::CLAIM));
    }

    public function testAReliabilityWarningOpensTheReliabilityPage(): void
    {
        self::assertSame('/me/reliability', self::linkOf(NotificationType::DIVERGENCE_STATE_WARNING, self::READER));
        self::assertSame('/me/reliability', self::linkOf(NotificationType::DIVERGENCE_STATE_WARNING, self::PAGE));
    }

    public function testARemovedBadgeOpensThePageItWasOn(): void
    {
        self::assertSame('/v/anvil-node', self::linkOf(NotificationType::CLAIM_BADGE_REMOVED, self::CLAIM));
    }

    public function testARemovedBadgeWithoutAPageKeepsTheFrontPage(): void
    {
        self::assertSame('/', self::linkOf(NotificationType::CLAIM_BADGE_REMOVED, 999), 'the claim is gone');
        $GLOBALS['__ncl_pages'] = [];
        self::assertSame('/', self::linkOf(NotificationType::CLAIM_BADGE_REMOVED, self::CLAIM), 'no page is bound');
    }

    public function testAClaimThatCannotBeReadCostsOnlyTheLink(): void
    {
        foreach (['claimEntityStrict', 'boundPagesFor'] as $read) {
            $GLOBALS['__ncl_fail'] = $read;
            self::assertSame('/', self::linkOf(NotificationType::CLAIM_BADGE_REMOVED, self::CLAIM), $read);
        }
    }
}
