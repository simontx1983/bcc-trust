<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Core\Services\NotificationPlaces;
use BCC\Trust\Core\Services\NotificationViewService;
use BCC\Trust\Core\Support\NotificationType;
use BCC\Trust\Core\ValueObjects\GroupType;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A bell links a page or a community, or names it freshly, only when its
 * reader can open it today. One answer for the whole list.
 */
#[CoversClass(NotificationPlaces::class)]
#[CoversClass(NotificationViewService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class NotificationPlacesTest extends TestCase
{
    private const READER = 9;
    private const SENDER = 7;
    private const GROUP  = 31;
    private const CLAIM  = 55;
    private const PAGE   = 640;
    private const NOTICE = 5002;

    /** Kinds that name no page or community in their link, and the comment (on a post, or on an announcement: below). Every other kind must ask NotificationPlaces. */
    private const ELSEWHERE = [
        NotificationType::REACTION,
        NotificationType::MENTION,
        NotificationType::COMMENT_RECEIVED,
        NotificationType::CARD_WATCHED,
        NotificationType::PROFILE_POST,
        NotificationType::RANK_UP,
        NotificationType::RANK_DEMOTED,
        NotificationType::RANK_RECOVERY_STARTED,
        NotificationType::RANK_RECOVERY_REMINDER,
        NotificationType::RANK_DECAY_WARNING,
        NotificationType::RANK_FINDING_ISSUED,
        NotificationType::RANK_APPEAL_OUTCOME,
        NotificationType::RANK_FINDING_REVERSED,
        NotificationType::WELCOME,
        NotificationType::ATTESTATION_VOUCH_RECEIVED,
        NotificationType::ATTESTATION_STAND_BEHIND_RECEIVED,
        NotificationType::ATTESTATION_REVOKED,
        NotificationType::ATTESTATION_REAFFIRMED,
        NotificationType::CONTENT_AUTO_HIDDEN,
        NotificationType::CONTENT_REPORT_FILED,
        NotificationType::DIVERGENCE_STATE_WARNING,
        NotificationType::ANNOUNCEMENT_HIDDEN,
        NotificationType::ANNOUNCEMENT_RESTORED,
        NotificationType::VALIDATOR_OWNER_LINKED,
        NotificationType::VALIDATOR_OWNER_REVOKED,
        NotificationType::VALIDATOR_OWNER_LINK_CANCELLED,
        NotificationType::VALIDATOR_TEAM_INVITED,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['notification-actor-handle', 'notification-join-request-link', 'notification-claim-link', 'secret-page-list'] as $stubs) {
            require_once dirname(__DIR__) . "/Stubs/{$stubs}-stubs.php";
        }
        bcc_spl_load_core();
        require_once CoreSibling::require('src/Repositories/PeepSoGroupPrivacy.php');
        $GLOBALS['wpdb']      = new \BccSecretPageListWpdb();
        $GLOBALS['__bcc_spl'] = [];
        $GLOBALS['__bcc_nah'] = [
            'users' => [self::READER => ['login' => 'u9', 'display' => 'Nine'], self::SENDER => ['login' => 'u7', 'display' => 'Seven Real']],
            'meta'  => [self::READER => ['bcc_handle' => 'nine'], self::SENDER => ['bcc_handle' => 'seven']],
        ];
        $GLOBALS['__njr_groups']   = [self::GROUP => (object) ['post_name' => 'anvil-holders']];
        $GLOBALS['__njr_statuses'] = [];
        $GLOBALS['__ncl_claims']   = [self::CLAIM => ['entity_type' => 'validator', 'entity_id' => 12]];
        $GLOBALS['__ncl_pages']    = ['validator:12' => [self::PAGE]];
        $GLOBALS['__ncl_posts']    = [self::PAGE => ['name' => 'anvil-node', 'type' => 'validator', 'title' => 'Name Of Today']];
        $GLOBALS['__ncl_kinds']    = [];
        $GLOBALS['__ncl_privacy']  = [];
        $GLOBALS['__ncl_status']   = [];
        $GLOBALS['__ncl_reads']    = [];
        $GLOBALS['__ncl_fail']     = '';
        PeepSoGroupRepository::$statusReads = [];
    }

    private function announcement(int $id): void
    {
        $GLOBALS['__bcc_nah']['options'] = ['bcc_announcements_enabled' => '1'];
        $GLOBALS['__ncl_posts'][$id]     = ['name' => '', 'type' => '', 'post_type' => 'bcc_announcement', 'parent' => self::PAGE];
    }

    private static function row(string $type, int $externalId, string $message = 'A message.'): object
    {
        return (object) [
            'not_id'           => 1,
            'not_user_id'      => self::READER,
            'not_from_user_id' => self::SENDER,
            'not_external_id'  => $externalId,
            'not_act_id'       => 0,
            'not_type'         => $type,
            'not_message'      => $message,
            'not_timestamp'    => '2026-12-30 10:00:00',
            'not_read'         => 0,
        ];
    }

    /** @return array<string, mixed> */
    private static function shape(object $row, ?NotificationPlaces $places = null): array
    {
        $shaped = (new \ReflectionMethod(NotificationViewService::class, 'shapeRow'))
            ->invoke(null, $row, [], [], [], $places ?? NotificationPlaces::forRows([$row], self::READER));
        self::assertIsArray($shaped);

        return $shaped;
    }

    private static function idFor(string $type): int
    {
        return match (true) {
            $type === NotificationType::CLAIM_BADGE_REMOVED               => self::CLAIM,
            in_array($type, NotificationPlaces::GROUP_KINDS, true)        => self::GROUP,
            default                                                       => self::PAGE,
        };
    }

    /** The kinds that show a place, without the one whose link is written by DelegatorGroupView. */
    private static function kindsWithAPlace(): array
    {
        return array_values(array_diff(NotificationType::ALL, self::ELSEWHERE, [NotificationType::DELEGATOR_GROUP_REMOVED]));
    }

    private static function makeSecret(): void
    {
        $GLOBALS['__bcc_spl']     = ['secret' => [self::PAGE => true]];
        $GLOBALS['__ncl_privacy'] = [self::GROUP => 2];
    }

    public function testEveryKindOfBellIsEitherAskedHereOrShowsNoPlace(): void
    {
        self::assertEqualsCanonicalizing(
            NotificationType::ALL,
            [...self::ELSEWHERE, ...NotificationPlaces::PAGE_KINDS, ...NotificationPlaces::GROUP_KINDS, NotificationType::CLAIM_BADGE_REMOVED],
            'A new kind of bell: if it links a page or community, list it in NotificationPlaces, else here.'
        );
    }

    public function testAnOpenPlaceIsLinkedByEveryKindThatHasOne(): void
    {
        $GLOBALS['__ncl_kinds'] = [self::GROUP => GroupType::Hall];
        foreach (self::kindsWithAPlace() as $type) {
            self::assertMatchesRegularExpression('#^/(v/anvil-node|communities/anvil-holders(/members\#requests)?)$#', self::shape(self::row($type, self::idFor($type)))['link'], $type);
        }
    }

    /** Whoever is outside learns neither the address nor the name of today. */
    public function testASecretPlaceIsNotShownToSomebodyOutside(): void
    {
        self::makeSecret();
        foreach (NotificationType::ALL as $type) {
            $wire = (string) json_encode(self::shape(self::row($type, self::idFor($type))), JSON_UNESCAPED_SLASHES);
            foreach (['anvil-node', 'anvil-holders', 'Name Of Today'] as $told) {
                self::assertStringNotContainsString($told, $wire, $type);
            }
        }
    }

    public function testASecretPlaceIsLinkedForSomebodyInside(): void
    {
        self::makeSecret();
        $GLOBALS['__ncl_kinds']           = [self::GROUP => GroupType::Hall];
        $GLOBALS['__bcc_spl']['statuses'] = [self::PAGE => [self::READER => ['member']]];
        foreach (['member', 'member_readonly', 'member_owner', 'pending_user'] as $status) {
            $GLOBALS['__njr_statuses'] = [self::READER . ':' . self::GROUP => $status];
            foreach (self::kindsWithAPlace() as $type) {
                self::assertStringContainsString('anvil-', self::shape(self::row($type, self::idFor($type)))['link'], "{$type}, {$status}");
            }
        }
    }

    public function testBannedAndRequestedMembersAreOutside(): void
    {
        self::makeSecret();
        foreach (['banned', 'pending_admin', 'block_invites'] as $status) {
            $GLOBALS['__njr_statuses'] = [self::READER . ':' . self::GROUP => $status];
            self::assertSame('/communities', self::shape(self::row(NotificationType::GROUP_JOIN_APPROVED, self::GROUP))['link'], $status);
        }
    }

    public function testAPlaceThatWasTakenDownIsLinkedForNobody(): void
    {
        $GLOBALS['__ncl_kinds']    = [self::GROUP => GroupType::Hall];
        $GLOBALS['__ncl_status']   = [self::PAGE => 'trash', self::GROUP => 'draft'];
        $GLOBALS['__njr_statuses'] = [self::READER . ':' . self::GROUP => 'member'];
        foreach (self::kindsWithAPlace() as $type) {
            self::assertStringNotContainsString('anvil-', self::shape(self::row($type, self::idFor($type)))['link'], $type);
        }
    }

    /** No link for the moment; the bell itself stays. */
    public function testAReadThatFailsCostsOnlyTheLink(): void
    {
        $GLOBALS['__bcc_spl']      = ['fail_batch' => true, 'fail_single' => true];
        $GLOBALS['__ncl_privacy']  = [self::GROUP => null];
        $GLOBALS['__njr_statuses'] = null;
        foreach (self::kindsWithAPlace() as $type) {
            $shaped = self::shape(self::row($type, self::idFor($type)));
            self::assertStringNotContainsString('anvil-', $shaped['link'], $type);
            self::assertNotSame('', $shaped['message'], $type);
        }
    }

    /** One place that can't be read takes nothing from the others in the list. */
    public function testPlacesAreAnsweredEachForItself(): void
    {
        $GLOBALS['__njr_groups'][32] = (object) ['post_name' => 'other'];
        $GLOBALS['__ncl_posts'][641] = ['name' => 'second', 'type' => 'validator', 'title' => 'Second'];
        self::makeSecret();

        $places = NotificationPlaces::forRows([
            self::row(NotificationType::REVIEW, self::PAGE),
            self::row(NotificationType::REVIEW, 641),
            self::row(NotificationType::GROUP_INVITED, self::GROUP),
            self::row(NotificationType::GROUP_INVITED, 32),
        ], self::READER);

        self::assertSame([0, 641, 0, 32], [$places->page(self::PAGE), $places->page(641), $places->group(self::GROUP), $places->group(32)]);
        self::assertSame(0, $places->page(32), 'a community is no page');
        self::assertSame(0, $places->group(641), 'a page is no community');
        self::assertSame(0, $places->hall(32), 'a community that is no Hall');
    }

    public function testTheFirstOpenPageOfAClaimIsLinked(): void
    {
        $GLOBALS['__ncl_pages']      = ['validator:12' => [self::PAGE, 641, 642]];
        $GLOBALS['__ncl_posts'][641] = ['name' => 'second', 'type' => 'validator'];
        $GLOBALS['__ncl_posts'][642] = ['name' => 'third', 'type' => 'validator'];
        self::makeSecret();

        self::assertSame('/v/second', self::shape(self::row(NotificationType::CLAIM_BADGE_REMOVED, self::CLAIM))['link']);
    }

    /** A comment under an announcement opens it on its page, so it asks for that page. */
    public function testAnAnnouncementIsLinkedOnlyWhileItsPageIsOpen(): void
    {
        $this->announcement(self::NOTICE);
        $row = self::row(NotificationType::COMMENT_RECEIVED, self::NOTICE);

        self::assertSame('/v/anvil-node/a/' . self::NOTICE, self::shape($row)['link']);
        self::makeSecret();
        self::assertSame('/', self::shape($row)['link'], 'outside');
        $GLOBALS['__bcc_spl']['statuses'] = [self::PAGE => [self::READER => ['member']]];
        self::assertSame('/v/anvil-node/a/' . self::NOTICE, self::shape($row)['link'], 'inside');
    }

    public function testTheAnnouncementsOfAListAreReadTogether(): void
    {
        $this->announcement(self::NOTICE);
        $this->announcement(5003);
        $onPost             = self::row(NotificationType::COMMENT_RECEIVED, 77);
        $onPost->not_act_id = 88;
        NotificationPlaces::forRows([
            self::row(NotificationType::COMMENT_RECEIVED, self::NOTICE),
            self::row(NotificationType::COMMENT_RECEIVED, 5003),
            self::row(NotificationType::COMMENT_RECEIVED, self::NOTICE),
            $onPost,
        ], self::READER);

        self::assertSame([['posts', [self::NOTICE, 5003]], ['posts', [self::PAGE]]], $GLOBALS['__ncl_reads'], 'the announcements, then their page');

        $GLOBALS['__ncl_reads'] = [];
        NotificationPlaces::forRows([$onPost], self::READER);
        self::assertSame([], $GLOBALS['__ncl_reads'], 'a comment on a post asks nothing');
    }

    public function testAReplyToAReviewNamesThePageOnlyWhenItIsOpen(): void
    {
        $row = self::row(NotificationType::REVIEW_REPLY, self::PAGE, 'Name Of Then replied to your review.');

        self::assertSame('Name Of Today replied to your review.', self::shape($row)['message']);
        self::makeSecret();
        self::assertSame('Your review got a reply.', self::shape($row)['message']);
    }

    public function testBellsAboutAMembersOwnProfileNeedNoAnswer(): void
    {
        $profile = MemberSelfPageService::selfPageId(self::READER);

        self::assertSame('/u/nine/reviews', self::shape(self::row(NotificationType::REVIEW, $profile))['link']);
        self::assertSame('/u/seven', self::shape(self::row(NotificationType::REVIEW_REPLY, MemberSelfPageService::selfPageId(self::SENDER)))['link']);
        self::assertSame([], $GLOBALS['__ncl_reads']);
    }

    /** However many bells: one read per kind of question, and none for a list without places. */
    public function testAFullListAsksOnce(): void
    {
        $rows = [];
        for ($i = 0; $i < 25; $i++) {
            $GLOBALS['__ncl_posts'][1000 + $i]  = ['name' => "page-{$i}", 'type' => 'validator'];
            $GLOBALS['__njr_groups'][2000 + $i] = (object) ['post_name' => "group-{$i}"];
            $GLOBALS['__ncl_privacy'][2000 + $i] = 2;
            $rows[] = self::row(NotificationType::REVIEW, 1000 + $i);
            $rows[] = self::row(NotificationType::GROUP_INVITED, 2000 + $i);
        }
        $places = NotificationPlaces::forRows([...$rows, ...$rows], self::READER);
        foreach ($rows as $row) {
            self::shape($row, $places);
        }

        self::assertSame([['posts', range(1000, 1024)], ['groups', range(2000, 2024)]], $GLOBALS['__ncl_reads']);
        self::assertCount(1, $GLOBALS['wpdb']->queries, 'one read finds the secret pages');
        self::assertSame([range(2000, 2024)], PeepSoGroupRepository::$statusReads, 'one read of the memberships');
    }

    public function testMembershipsAreReadOnlyForSecretCommunities(): void
    {
        NotificationPlaces::forRows([self::row(NotificationType::GROUP_INVITED, self::GROUP)], self::READER);
        self::assertSame([], PeepSoGroupRepository::$statusReads);

        $GLOBALS['__ncl_reads'] = [];
        NotificationPlaces::forRows([self::row(NotificationType::WELCOME, self::PAGE), self::row(NotificationType::REVIEW, 0)], self::READER);
        self::assertSame([], $GLOBALS['__ncl_reads']);
        self::assertSame([], $GLOBALS['wpdb']->queries);
    }

    public function testATeamInvitationNamesTheInviterAsTheReaderSeesThemToday(): void
    {
        $say = static fn (string $message): string => self::shape(self::row(NotificationType::VALIDATOR_TEAM_INVITED, self::PAGE, $message))['message'];
        $end = ' invited you to join the team of Anvil as a representative.';

        self::assertSame('Seven Real' . $end, $say('An Older Name' . $end));

        $GLOBALS['__bcc_nah']['meta'][self::SENDER]['bcc_privacy_real_name_hidden'] = '1';
        self::assertSame('@seven' . $end, $say('Seven Real' . $end));

        self::assertSame('BCC staff' . $end, $say('BCC staff' . $end));
        self::assertSame('Something else.', $say('Something else.'));

        unset($GLOBALS['__bcc_nah']['users'][self::SENDER]);
        self::assertSame('A member' . $end, $say('Seven Real' . $end));
    }

    public function testALongTeamInvitationStaysWithinTheColumn(): void
    {
        $GLOBALS['__bcc_nah']['users'][self::SENDER]['display'] = str_repeat('é', 120);
        $told = self::shape(self::row(NotificationType::VALIDATOR_TEAM_INVITED, self::PAGE, 'X invited you to join the team of ' . str_repeat('ü', 150)))['message'];

        self::assertSame(200, mb_strlen($told, 'UTF-8'));
        self::assertStringStartsWith(str_repeat('é', 80) . ' invited you', $told);
    }
}
