<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\REST\ReviewRepliesEndpoint;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** The actual endpoint error builder, without claiming WordPress dispatch. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ReviewRepliesEndpointResultTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/envelope-meta-stubs.php';
    }

    public function testASavedReplyFailureRetainsItsCommittedResultThroughTheTransport(): void
    {
        $respond = new \ReflectionMethod(ReviewRepliesEndpoint::class, 'respond');
        $response = $respond->invoke(null, [
            'error' => 'bcc_unavailable', 'message' => 'The reply was saved. Refresh its current view.',
            'data' => ['reason' => 'result_unavailable', 'committed' => true, 'private_internal' => 'not forwarded'],
        ], 711, 201);
        self::assertSame(503, $response->get_status());
        self::assertSame(['reason' => 'result_unavailable', 'committed' => true], $response->get_data()['error']['data']);
        self::assertSame('no-store', $response->get_headers()['Cache-Control']);
    }

    public function testAPrecommitFailureDoesNotClaimTheReplyWasSaved(): void
    {
        $respond = new \ReflectionMethod(ReviewRepliesEndpoint::class, 'respond');
        foreach ([null, ['reason' => 'result_unavailable', 'committed' => false], ['reason' => 'another_reason', 'committed' => true]] as $details) {
            $response = $respond->invoke(null, ['error' => 'bcc_unavailable', 'message' => 'Unavailable.', 'data' => $details], 711, 201);
            self::assertArrayNotHasKey('data', $response->get_data()['error']);
        }
    }

    public function testASavedTeamReplyWhoseWireIdentityIsUnavailableRemainsATruthfulCommittedFailure(): void
    {
        require_once __DIR__ . '/../Stubs/review-reply-service-stubs.php';
        \ReplyWorld::reset();
        $respond = new \ReflectionMethod(ReviewRepliesEndpoint::class, 'respond');
        $response = $respond->invoke(null, ['reply' => [
            'id' => 731, 'body' => 'Saved team response', 'author_id' => 711,
            'posted_at' => '2026-01-01T00:00:00Z', 'edited_at' => null, 'feed_id' => 'feed_732',
            'permissions' => [], 'posted_by' => ['user' => null, 'role' => 'representative', 'role_label' => 'Representative'],
            'body_links' => [], 'page_id' => 733, 'page_identity' => null,
        ]], 711, 201);
        self::assertSame(503, $response->get_status());
        self::assertSame(['reason' => 'result_unavailable', 'committed' => true], $response->get_data()['error']['data']);
        self::assertSame('no-store', $response->get_headers()['Cache-Control']);
        self::assertSame(0, \ReplyWorld::$directIdentityReads, 'a confirmed unavailable identity cannot choose a fallback');
        self::assertSame(0, \ReplyWorld::$summaryReads);
    }

    public function testAnActualSavedTeamCreateKeepsAGenericPosterWhenTheOptionalPosterReadThrows(): void
    {
        $saved = self::savedTeamReply();
        \ReplyWorld::$posterReadFails = true;
        $respond = new \ReflectionMethod(ReviewRepliesEndpoint::class, 'respond');
        $response = $respond->invoke(null, $saved, 714, 201);
        self::assertSame(201, $response->get_status());
        $reply = $response->get_data()['data']['reply'];
        self::assertSame('page', $reply['author_kind']);
        self::assertSame(['user' => null, 'role' => 'representative', 'role_label' => 'Representative'], $reply['posted_by']);
        self::assertCount(1, \ReplyWorld::$published);
        self::assertSame([], \ReplyWorld::$deleted);
    }

    public function testAnActualSavedTeamEditReportsCommittedWhenTheRequiredStrictIdentityReadThrows(): void
    {
        self::savedTeamReply();
        require_once __DIR__ . '/../Stubs/peepso-add-post-guard-real.php';
        $saved = \BCC\Trust\Core\Plugin::instance()->reviewReplyService()->update(714, 711, 'Saved team edit');
        self::assertArrayHasKey('reply', $saved);
        \ReplyWorld::$directIdentityReadFails = true;
        $respond = new \ReflectionMethod(ReviewRepliesEndpoint::class, 'respond');
        $response = $respond->invoke(null, $saved, 714, 200);
        self::assertSame(503, $response->get_status());
        self::assertSame(['reason' => 'result_unavailable', 'committed' => true], $response->get_data()['error']['data']);
        self::assertCount(1, \ReplyWorld::$published);
        self::assertSame('Saved team edit', \ReplyWorld::$replies[711][0]['body']);
        self::assertSame([], \ReplyWorld::$deleted);
        self::assertSame(0, \ReplyWorld::$directIdentityReads);
    }

    public function testAnActualSavedTeamCreateReportsCommittedWhenPublicationFactsAreUnreadable(): void
    {
        $saved = self::savedTeamReply();
        \ReplyWorld::$scopeReadFails = true;
        $response = (new \ReflectionMethod(ReviewRepliesEndpoint::class, 'respond'))->invoke(null, $saved, 714, 201);
        self::assertSame(503, $response->get_status());
        self::assertSame(['reason' => 'result_unavailable', 'committed' => true], $response->get_data()['error']['data']);
        self::assertSame(0, \ReplyWorld::$identityBatchCalls, 'unknown publication never reaches branding');
        self::assertSame(0, \ReplyWorld::$directIdentityReads);
        self::assertCount(1, \ReplyWorld::$published);
    }

    public function testASavedTeamReplyUsesOnePublishedFactAndStrictIdentityBatchWithoutRequiringACurrentGrant(): void
    {
        $saved = self::savedTeamReply();
        unset(\ReplyWorld::$teamRoles[713][714]);
        \ReplyWorld::$teamSettings = null;
        \ReplyWorld::$powerBatchCalls = [];
        $response = (new \ReflectionMethod(ReviewRepliesEndpoint::class, 'respond'))->invoke(null, $saved, 714, 201);
        self::assertSame(201, $response->get_status());
        self::assertSame('page', $response->get_data()['data']['reply']['author_kind']);
        self::assertSame(['pages'], \ReplyWorld::$powerBatchCalls, 'identity never adds role/settings/authority reads');
        self::assertSame(1, \ReplyWorld::$identityBatchCalls);
        self::assertSame(0, \ReplyWorld::$directIdentityReads);
    }

    private static function savedTeamReply(): array
    {
        require_once __DIR__ . '/../Stubs/review-reply-service-stubs.php';
        \ReplyWorld::reset();
        \ReplyWorld::$reviews[711] = ['voter' => 712, 'page' => 713];
        \ReplyWorld::$validatorOperators[713] = 715;
        \ReplyWorld::$teamRoles[713][714] = 'representative';
        $saved = \BCC\Trust\Core\Plugin::instance()->reviewReplyService()->create(714, 711, 'Saved team response');
        self::assertArrayHasKey('reply', $saved);
        return $saved;
    }
}
