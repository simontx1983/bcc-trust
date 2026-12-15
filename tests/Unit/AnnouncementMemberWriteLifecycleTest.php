<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Repositories\PostMetaRepository;
use BCC\Trust\Core\Announcements\AnnouncementPublicationGuard as Guard;
use BCC\Trust\Core\Announcements\AnnouncementVisibility as Vis;
use BCC\Trust\Core\Repositories\AnnouncementRepository;
use BCC\Trust\Core\Services\AnnouncementWriteService;
use BCC\Trust\Core\Support\ValidatorContentAttribution;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorContentAttributionRepository as Attribution;
use BCC\Trust\Onchain\Services\PagePowerAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Actual writer/page-power/guard/repository with explicit WP and DB doubles.
 * These controls do not prove native WordPress functions or hook dispatch.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AnnouncementMemberWriteLifecycleTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/announcement-lifecycle-world.php';
        require_once __DIR__ . '/../Stubs/announcement-lifecycle-wp-doubles.php';
        require_once __DIR__ . '/../Stubs/peepso-add-post-guard-real.php';
        \AnnouncementLifecycleWorld::reset();
        $GLOBALS['wpdb'] = new \AnnouncementLifecycleDb();
    }

    public function testTeamCreateStoresBothProofsBeforeReadableStateAndEmitsAfterFinalCallbacks(): void
    {
        \AnnouncementLifecycleWorld::$afterNative = static function (int $id): void {
            if (\AnnouncementLifecycleWorld::$posts[$id]['post_status'] === 'auto-draft') {
                self::assertNull((new AnnouncementRepository())->findForActor(610, PagePowerAccess::requirePower(610, 602, 'publish_announcements'), $id));
                self::assertNull(\AnnouncementLifecycleWorld::meta($id, Attribution::META_KEY));
            } else {
                self::assertSame('page_announcement', \AnnouncementLifecycleWorld::meta($id, '_bcc_activity_module'));
                self::assertSame('administrator', AnnouncementRepository::attributionsFor([$id])[$id]['role']);
                self::assertSame([], self::publishedEvents());
            }
        };
        $result = $this->create('publish', ['body' => "<b>Line</b>\nhttps://example.test/body"]);
        self::assertTrue($result['ok'], json_encode($result));
        $id = $result['id'];
        self::assertSame("Line\nhttps://example.test/body", \AnnouncementLifecycleWorld::$posts[$id]['post_content']);
        self::assertSame(602, \AnnouncementLifecycleWorld::$posts[$id]['post_author']);
        self::assertSame(601, AnnouncementRepository::attributionsFor([$id])[$id]['owner_user_id']);
        self::assertSame([['bcc_announcement_published', [602, $id]]], self::publishedEvents());
        $calls = \PagePowerWorld::$calls;
        foreach (['native:insert:auto-draft', 'acquire:bcc_claim:page:610:operator', 'release:bcc_claim:page:610:operator', 'event:bcc_announcement_published'] as $call) {
            self::assertIsInt(array_search($call, $calls, true), $call);
        }
        self::assertLessThan(array_search('native:insert:auto-draft', $calls, true), array_search('acquire:bcc_claim:page:610:operator', $calls, true));
        self::assertLessThan(array_search('release:bcc_claim:page:610:operator', $calls, true), array_search('event:bcc_announcement_published', $calls, true));
    }

    public function testAnAttributionWriteFailureLeavesOnlyHiddenPreparation(): void
    {
        PostMetaRepository::$failWrites = true;
        $result = $this->create('publish');
        self::assertFalse($result['ok']);
        self::assertSame(503, $result['status']);
        self::assertSame('auto-draft', \AnnouncementLifecycleWorld::$posts[800]['post_status']);
        self::assertSame([], self::publishedEvents());
        self::assertNotContains('native:update:publish', \PagePowerWorld::$calls);
    }

    public function testAnUnreadableFinalResultCannotAffirmOrEmit(): void
    {
        \AnnouncementLifecycleWorld::$afterNative = static function (int $id): void {
            if (\AnnouncementLifecycleWorld::$posts[$id]['post_status'] === 'publish') { \AnnouncementLifecycleWorld::$unreadable = true; }
        };
        self::assertCommitted($this->create('publish'));
        self::assertNull(\AnnouncementLifecycleWorld::meta(800, Vis::META_AUTHORIZED_AT));
        self::assertSame([], self::publishedEvents());
    }

    #[DataProvider('privateModes')]
    public function testDraftAndScheduleStayMarkerFree(string $mode, string $state): void
    {
        $result = $this->create($mode);
        self::assertTrue($result['ok'], json_encode($result));
        self::assertSame($state, $result['state']);
        self::assertNull(\AnnouncementLifecycleWorld::meta($result['id'], Vis::META_AUTHORIZED_AT));
        self::assertSame([], self::publishedEvents());
        self::assertSame('page_announcement', \AnnouncementLifecycleWorld::meta($result['id'], '_bcc_activity_module'));
    }

    public static function privateModes(): array { return [['draft', 'draft'], ['schedule', 'future']]; }

    public function testAFailedFinalTransitionIsASavedResultFailureWithoutAnEvent(): void
    {
        \AnnouncementLifecycleWorld::$afterNative = static function (): void { \AnnouncementLifecycleWorld::$failNativeWrite = true; };
        self::assertCommitted($this->create('publish'));
        self::assertSame('auto-draft', \AnnouncementLifecycleWorld::$posts[800]['post_status']);
        self::assertSame([], self::publishedEvents());
    }

    public function testStatusSensitiveBodyChangeCannotInheritTheEarlierLinkStamp(): void
    {
        \PagePowerWorld::$settings['administrator']['links_unrestricted'] = true;
        \AnnouncementLifecycleWorld::$onNativeData = static function (array $data): array {
            if (($data['post_status'] ?? '') === 'publish') { $data['post_content'] = 'Changed https://example.test/changed'; }
            return $data;
        };
        $result = $this->create('publish');
        self::assertTrue($result['ok'], json_encode($result));
        $snapshot = AnnouncementRepository::attributionsFor([$result['id']])[$result['id']];
        self::assertSame(hash('sha256', 'Saved https://example.test/body'), $snapshot['body_hash']);
        self::assertTrue(ValidatorContentAttribution::bodyLinks(\AnnouncementLifecycleWorld::$posts[$result['id']]['post_content'], $snapshot, $result['context'])[0]['interstitial']);
        self::assertCount(1, self::publishedEvents());
    }

    #[DataProvider('changedBindings')]
    public function testConfirmedPublishedEditBindingChangesRetireTheMarker(string $field, int $value): void
    {
        $created = $this->create('publish');
        self::assertTrue($created['ok'], json_encode($created));
        \AnnouncementLifecycleWorld::$events = [];
        \AnnouncementLifecycleWorld::$afterNative = static function (int $id) use ($field, $value): void {
            if (\AnnouncementLifecycleWorld::$posts[$id]['post_status'] === 'publish') { \AnnouncementLifecycleWorld::$posts[$id][$field] = $value; }
        };
        $result = (new AnnouncementWriteService())->editForMember(610, $created['id'], 602, ['body' => 'Saved edit']);
        self::assertCommitted($result);
        self::assertNull(\AnnouncementLifecycleWorld::meta($created['id'], Vis::META_AUTHORIZED_AT));
        self::assertSame('draft', \AnnouncementLifecycleWorld::$posts[$created['id']]['post_status']);
        self::assertSame($value, \AnnouncementLifecycleWorld::$posts[$created['id']][$field]);
        self::assertSame([], self::publishedEvents());
    }

    public static function changedBindings(): array { return [['post_author', 603], ['post_parent', 611]]; }

    public function testDuePromotionUsesCurrentGrantAndEmitsOnceAcrossTheFollowingCoreCallback(): void
    {
        $created = $this->create('schedule');
        self::assertTrue($created['ok'], json_encode($created));
        \AnnouncementLifecycleWorld::$posts[$created['id']]['post_date_gmt'] = gmdate('Y-m-d H:i:s', time() - 120);
        \PagePowerWorld::$calls = [];
        Guard::vetoScheduledPublication($created['id']);
        \check_and_publish_future_post($created['id']);
        self::assertSame('publish', \AnnouncementLifecycleWorld::$posts[$created['id']]['post_status']);
        self::assertCount(1, self::publishedEvents());
        self::assertSame(1, count(array_keys(\PagePowerWorld::$calls, 'acquire:bcc_claim:page:610:operator', true)));
        self::assertSame(1, count(array_keys(\PagePowerWorld::$calls, 'release:bcc_claim:page:610:operator', true)));
    }

    #[DataProvider('lostPublicationScopes')]
    public function testScheduledRowsCannotUseARevokedGrantOrANewOwnerScope(string $change): void
    {
        $created = $this->create('schedule');
        self::assertTrue($created['ok'], json_encode($created));
        \AnnouncementLifecycleWorld::$posts[$created['id']]['post_date_gmt'] = gmdate('Y-m-d H:i:s', time() - 120);
        if ($change === 'power') { \PagePowerWorld::$settings['administrator']['publish_announcements'] = false; }
        else { \PagePowerWorld::$owner = 603; }
        Guard::vetoScheduledPublication($created['id']);
        \check_and_publish_future_post($created['id']);
        self::assertSame('draft', \AnnouncementLifecycleWorld::$posts[$created['id']]['post_status']);
        self::assertNull(\AnnouncementLifecycleWorld::meta($created['id'], Vis::META_AUTHORIZED_AT));
        self::assertSame([], self::publishedEvents());
    }

    public static function lostPublicationScopes(): array { return [['power'], ['owner']]; }

    public function testConfirmedOwnerAbsenceDoesNotDenyAnOtherwiseAuthorizedTeam(): void
    {
        \PagePowerWorld::$owner = null;
        $result = $this->create('publish');
        self::assertTrue($result['ok'], json_encode($result));
        self::assertNull(AnnouncementRepository::attributionsFor([$result['id']])[$result['id']]['owner_user_id']);
        self::assertCount(1, self::publishedEvents());
    }

    public function testAnUnavailablePrewriteLookupIs503AndWritesNothing(): void
    {
        $created = $this->create('publish');
        self::assertTrue($created['ok'], json_encode($created));
        $before = \AnnouncementLifecycleWorld::$posts;
        \AnnouncementLifecycleWorld::$events = [];
        \AnnouncementLifecycleWorld::$unreadable = true;
        \PagePowerWorld::$calls = [];
        $result = (new AnnouncementWriteService())->editForMember(610, $created['id'], 602, ['body' => 'Requested edit']);
        self::assertFalse($result['ok']);
        self::assertSame(503, $result['status']);
        self::assertArrayNotHasKey('data', $result);
        self::assertSame($before, \AnnouncementLifecycleWorld::$posts);
        self::assertSame([], self::publishedEvents());
        self::assertNotContains('native:update:publish', \PagePowerWorld::$calls);
    }

    public function testUnknownChangedPostTypeDoesNotTriggerAnArbitraryStatusRepair(): void
    {
        $created = $this->create('publish');
        self::assertTrue($created['ok'], json_encode($created));
        \AnnouncementLifecycleWorld::$events = [];
        \AnnouncementLifecycleWorld::$afterNative = static function (int $id): void { \AnnouncementLifecycleWorld::$posts[$id]['post_type'] = 'post'; };
        self::assertCommitted((new AnnouncementWriteService())->editForMember(610, $created['id'], 602, ['body' => 'Requested edit']));
        self::assertSame('post', \AnnouncementLifecycleWorld::$posts[$created['id']]['post_type']);
        self::assertSame('publish', \AnnouncementLifecycleWorld::$posts[$created['id']]['post_status']);
        self::assertSame([], self::publishedEvents());
    }

    public function testGenuineOwnerCompatibilityStillForwardsAuthoredFieldsAndDiscussionChoice(): void
    {
        \PagePowerWorld::$role = 'operator';
        \PagePowerWorld::$owner = 602;
        $decision = \BCC\Trust\Onchain\Services\ValidatorPageOperatorAuthority::decide(610, 602);
        self::assertSame('operator', $decision['decision']);
        $writer = new AnnouncementWriteService();
        $created = $writer->create(610, $decision, 602, 'draft', ['title' => 'Owner notice', 'summary' => 'Owner summary',
            'body' => '<b>Owner body</b>', 'comments_enabled' => true]);
        self::assertTrue($created['ok'], json_encode($created));
        self::assertSame('<b>Owner body</b>', \AnnouncementLifecycleWorld::$posts[$created['id']]['post_content']);
        $edited = $writer->edit(610, $created['id'], $decision, ['summary' => 'Corrected summary', 'comments_enabled' => false]);
        self::assertTrue($edited['ok'], json_encode($edited));
        self::assertSame('Corrected summary', \AnnouncementLifecycleWorld::$posts[$created['id']]['post_excerpt']);
        self::assertSame('0', \AnnouncementLifecycleWorld::meta($created['id'], Vis::META_COMMENTS_ENABLED));
        self::assertNull(\AnnouncementLifecycleWorld::meta($created['id'], '_bcc_activity_module'));
        self::assertNull(\AnnouncementLifecycleWorld::meta($created['id'], Attribution::META_KEY));
    }

    public function testExplicitPublicationOfAScheduledRowDefersItsTransitionEvent(): void
    {
        $created = $this->create('schedule');
        self::assertTrue($created['ok'], json_encode($created));
        \AnnouncementLifecycleWorld::$afterNative = static function (int $id): void {
            if (\AnnouncementLifecycleWorld::$posts[$id]['post_status'] === 'publish') { self::assertSame([], self::publishedEvents()); }
        };
        $result = (new AnnouncementWriteService())->publishForMember(610, $created['id'], 602);
        self::assertTrue($result['ok'], json_encode($result));
        self::assertSame('publish', $result['state']);
        self::assertCount(1, self::publishedEvents());
    }

    public function testModeledOverdueEditPromotionDoesNotRestampALaterLinkGrant(): void
    {
        $created = $this->create('schedule');
        self::assertTrue($created['ok'], json_encode($created));
        \AnnouncementLifecycleWorld::$posts[$created['id']]['post_date_gmt'] = gmdate('Y-m-d H:i:s', time() - 120);
        \PagePowerWorld::$settings['administrator']['links_unrestricted'] = true;
        // This explicitly models the native normalization for domain tests.
        // Only the installed-source fixture can prove WordPress performs it.
        \AnnouncementLifecycleWorld::$onNativeData = static function (array $data, bool $update): array {
            if ($update && isset($data['post_title'])) { $data['post_status'] = 'publish'; }
            return $data;
        };
        \AnnouncementLifecycleWorld::$afterNative = static function (): void { self::assertSame([], self::publishedEvents()); };
        $result = (new AnnouncementWriteService())->editForMember(610, $created['id'], 602, ['title' => 'Corrected notice']);
        self::assertTrue($result['ok'], json_encode($result));
        self::assertSame('publish', $result['state']);
        $snapshot = AnnouncementRepository::attributionsFor([$created['id']])[$created['id']];
        self::assertFalse($snapshot['links_unrestricted']);
        self::assertTrue(ValidatorContentAttribution::bodyLinks(\AnnouncementLifecycleWorld::$posts[$created['id']]['post_content'], $snapshot, $result['context'])[0]['interstitial']);
        self::assertCount(1, self::publishedEvents());
    }

    public function testOnlyAnAuthorizedBodyEditRestampsBytesAndKeepsTheOriginalRole(): void
    {
        $created = $this->create('publish');
        self::assertTrue($created['ok'], json_encode($created));
        \AnnouncementLifecycleWorld::$events = [];
        \PagePowerWorld::$role = 'representative';
        \PagePowerWorld::$settings['representative'] = ['publish_announcements' => true, 'links_unrestricted' => true];
        $body = "Saved 'body' https://example.test/edited";
        $result = (new AnnouncementWriteService())->editForMember(610, $created['id'], 602, ['body' => $body]);
        self::assertTrue($result['ok'], json_encode($result));
        $snapshot = AnnouncementRepository::attributionsFor([$created['id']])[$created['id']];
        self::assertSame('administrator', $snapshot['role']);
        self::assertSame(hash('sha256', $body), $snapshot['body_hash']);
        self::assertFalse(ValidatorContentAttribution::bodyLinks($body, $snapshot, $result['context'])[0]['interstitial']);
        self::assertSame([], self::publishedEvents());
    }

    public function testNestedDeliveryDeferralClearsAfterAnException(): void
    {
        $created = $this->create('draft');
        self::assertTrue($created['ok'], json_encode($created));
        $id = $created['id'];
        \AnnouncementLifecycleWorld::$posts[$id]['post_status'] = 'publish';
        \update_post_meta($id, Vis::META_AUTHORIZED_AT, gmdate('Y-m-d H:i:s'));
        \update_post_meta($id, Vis::META_AUTHORIZED_USER_ID, '602');
        // Exercise the actual transition callback, not a fake dispatcher or
        // private flag inspection. Native function order is separate evidence.
        try {
            Guard::withDeferredPublicationEvent($id, static function () use ($id): void {
                Guard::onTransition('publish', 'future', \get_post($id));
                Guard::withDeferredPublicationEvent($id, static function () use ($id): void {
                    Guard::onTransition('publish', 'future', \get_post($id));
                });
                self::assertSame([], self::publishedEvents());
                throw new \RuntimeException('controlled callback failure');
            });
            self::fail('The controlled exception must propagate.');
        } catch (\RuntimeException $error) {
            self::assertSame('controlled callback failure', $error->getMessage());
        }
        self::assertSame([], self::publishedEvents());
        Guard::onTransition('publish', 'future', \get_post($id));
        self::assertCount(1, self::publishedEvents());
    }

    public function testDeliveryDeferralNeverSuppliesAuthorization(): void
    {
        $created = $this->create('draft');
        self::assertTrue($created['ok'], json_encode($created));
        $id = $created['id'];
        \AnnouncementLifecycleWorld::$posts[$id]['post_status'] = 'publish';
        \update_post_meta($id, Vis::META_AUTHORIZED_AT, gmdate('Y-m-d H:i:s'));
        \update_post_meta($id, Vis::META_AUTHORIZED_USER_ID, '602');
        \PagePowerWorld::$settings['administrator']['publish_announcements'] = false;
        Guard::withDeferredPublicationEvent($id, static function () use ($id): void {
            Guard::onTransition('publish', 'draft', \get_post($id));
        });
        self::assertSame('draft', \AnnouncementLifecycleWorld::$posts[$id]['post_status']);
        self::assertNull(\AnnouncementLifecycleWorld::meta($id, Vis::META_AUTHORIZED_AT));
        self::assertSame([], self::publishedEvents());
    }

    public function testAPartialSnapshotAfterSavingCannotBecomeLegacyOwnerContent(): void
    {
        $created = $this->create('publish');
        self::assertTrue($created['ok'], json_encode($created));
        \AnnouncementLifecycleWorld::$events = [];
        \AnnouncementLifecycleWorld::$afterNative = static function (int $id): void {
            unset(PostMetaRepository::$rows[$id][Attribution::META_KEY]);
        };
        self::assertCommitted((new AnnouncementWriteService())->editForMember(610, $created['id'], 602, ['body' => 'Saved edit']));
        self::assertSame('page_announcement', \AnnouncementLifecycleWorld::meta($created['id'], '_bcc_activity_module'));
        self::assertSame([], self::publishedEvents());
        $this->expectException(RepositoryReadFailure::class);
        AnnouncementRepository::attributionsFor([$created['id']]);
    }

    #[DataProvider('publishedEditEntrypoints')]
    public function testPublishedRescheduleIsAConflictAndWritesNothing(bool $legacy): void
    {
        $writer = new AnnouncementWriteService();
        $decision = null;
        if ($legacy) {
            \PagePowerWorld::$role = 'operator';
            \PagePowerWorld::$owner = 602;
            $decision = \BCC\Trust\Onchain\Services\ValidatorPageOperatorAuthority::decide(610, 602);
            self::assertSame('operator', $decision['decision']);
            $created = $writer->create(610, $decision, 602, 'publish', ['title' => 'Owner notice', 'summary' => 'Owner summary', 'body' => 'Owner body']);
        } else {
            $created = $this->create('publish');
        }
        self::assertTrue($created['ok'], json_encode($created));
        $beforePosts = \AnnouncementLifecycleWorld::$posts;
        $beforeMeta = PostMetaRepository::$rows;
        \AnnouncementLifecycleWorld::$events = [];
        \PagePowerWorld::$calls = [];
        $input = ['publish_at' => gmdate('Y-m-d H:i:s', time() + 3600)];
        $result = $legacy ? $writer->edit(610, $created['id'], $decision, $input)
            : $writer->editForMember(610, $created['id'], 602, $input);
        self::assertFalse($result['ok']);
        self::assertSame('bcc_conflict', $result['code']);
        self::assertSame(409, $result['status']);
        self::assertSame('Only a scheduled announcement can be re-scheduled.', $result['message']);
        self::assertSame($beforePosts, \AnnouncementLifecycleWorld::$posts);
        self::assertSame($beforeMeta, PostMetaRepository::$rows);
        self::assertSame([], \AnnouncementLifecycleWorld::$events);
        self::assertSame([], array_values(array_filter(\PagePowerWorld::$calls, static fn (string $call): bool => str_starts_with($call, 'native:'))));
    }

    public static function publishedEditEntrypoints(): array { return [[false], [true]]; }

    public function testDueProducerRunsInsideTheRealRequestGuardAndRestoresInput(): void
    {
        $created = $this->create('schedule');
        self::assertTrue($created['ok'], json_encode($created));
        $id = $created['id'];
        \AnnouncementLifecycleWorld::$posts[$id]['post_date_gmt'] = gmdate('Y-m-d H:i:s', time() - 120);
        $_GET = $_POST = $_REQUEST = ['fixture_input' => 'retained-after-call'];
        Guard::vetoScheduledPublication($id);
        self::assertCount(1, \AnnouncementLifecycleWorld::$requestsDuringPublication);
        $during = \AnnouncementLifecycleWorld::$requestsDuringPublication[0];
        self::assertSame([], $during['get']);
        self::assertSame([], $during['request']);
        self::assertArrayNotHasKey('fixture_input', $during['post']);
        self::assertSame(['fixture_input' => 'retained-after-call'], $_GET);
        self::assertSame($_GET, $_POST);
        self::assertSame($_GET, $_REQUEST);
        self::assertSame('publish', \AnnouncementLifecycleWorld::$posts[$id]['post_status']);
    }

    private function create(string $mode, array $input = []): array
    {
        $input += ['title' => 'Fixture notice', 'summary' => 'Fixture summary', 'body' => 'Saved https://example.test/body'];
        if ($mode === 'schedule') { $input['publish_at'] = gmdate('Y-m-d H:i:s', time() + 3600); }
        return (new AnnouncementWriteService())->createForMember(610, 602, $mode, $input);
    }

    private static function publishedEvents(): array
    {
        return array_values(array_filter(\AnnouncementLifecycleWorld::$events, static fn (array $event): bool => $event[0] === 'bcc_announcement_published'));
    }

    private static function assertCommitted(array $result): void
    {
        self::assertFalse($result['ok']);
        self::assertSame(503, $result['status']);
        self::assertSame(['reason' => 'result_unavailable', 'committed' => true], $result['data']);
    }
}
