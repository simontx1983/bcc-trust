<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Repositories\PostMetaRepository;
use BCC\Trust\Core\Announcements\AnnouncementVisibility as Vis;
use BCC\Trust\Core\Repositories\AnnouncementRepository as Repo;
use BCC\Trust\Core\Services\AnnouncementWriteService as Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Real member writer/policy/repositories; explicit WP and persistence doubles. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AnnouncementMemberMetadataWriteTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/announcement-lifecycle-world.php';
        require_once __DIR__ . '/../Stubs/announcement-lifecycle-wp-doubles.php';
        require_once __DIR__ . '/../Stubs/peepso-add-post-guard-real.php';
        \AnnouncementLifecycleWorld::reset();
        $GLOBALS['wpdb'] = new \AnnouncementLifecycleDb();
    }

    #[DataProvider('actions')]
    public function testPossibleMetadataWriteFailureIsCommitted(string $action): void
    {
        $id = $this->published();
        $this->seedPinFor($action, $id);
        \AnnouncementLifecycleWorld::$onMetadataWrite = static fn (string $_operation, int $_id, string $key, mixed $_value, \Closure $write): bool =>
            in_array($key, [Vis::META_ARCHIVED_AT, Repo::META_PINNED_AT], true) ? false : $write();
        self::assertCommitted($this->action($action, $id));
    }

    #[DataProvider('actions')]
    public function testMetadataCallbackRevocationIsRechecked(string $action): void
    {
        $id = $this->published();
        $this->seedPinFor($action, $id);
        \AnnouncementLifecycleWorld::$onMetadataWrite = static function (string $_operation, int $_id, string $_key, mixed $_value, \Closure $write): bool {
            $result = $write();
            \PagePowerWorld::$settings['administrator']['publish_announcements'] = false;
            return $result;
        };
        self::assertCommitted($this->action($action, $id));
    }

    #[DataProvider('bindingChanges')]
    public function testMetadataCallbackCannotChangeTheSavedTargetBinding(string $action, string $field): void
    {
        $id = $this->published();
        $this->seedPinFor($action, $id);
        \AnnouncementLifecycleWorld::$onMetadataWrite = static function (string $_operation, int $target, string $_key, mixed $_value, \Closure $write) use ($field): bool {
            $result = $write();
            \AnnouncementLifecycleWorld::$posts[$target][$field] = 999;
            return $result;
        };
        self::assertCommitted($this->action($action, $id));
    }

    public static function bindingChanges(): array
    {
        return [['archive', 'post_author'], ['archive', 'post_parent'], ['pin', 'post_author'], ['pin', 'post_parent'], ['unpin', 'post_author'], ['unpin', 'post_parent']];
    }

    #[DataProvider('actions')]
    public function testExceptionAfterAStoredMetadataChangeKeepsCommittedTruth(string $action): void
    {
        $id = $this->published();
        $this->seedPinFor($action, $id);
        \AnnouncementLifecycleWorld::$onMetadataWrite = static function (string $_operation, int $_target, string $_key, mixed $_value, \Closure $write): bool {
            $write();
            throw new \RuntimeException('Injected failure after persistence.');
        };
        self::assertCommitted($this->action($action, $id));
    }

    public function testPinReleaseFailureAfterTheWriteKeepsCommittedTruth(): void
    {
        $id = $this->published();
        \AnnouncementLifecycleWorld::$failPinRelease = true;
        self::assertCommitted($this->action('pin', $id));
        self::assertSame(['2026-01-01 00:00:00'], PostMetaRepository::$rows[$id][Repo::META_PINNED_AT]);
    }

    public function testArchiveDeliveryCallbackCannotInvalidateSuccess(): void
    {
        $id = $this->published();
        \AnnouncementLifecycleWorld::$onEvent = static function (string $hook): void {
            if ($hook === 'bcc_announcement_archived') { \PagePowerWorld::$settings['administrator']['publish_announcements'] = false; }
        };
        self::assertCommitted($this->action('archive', $id), false);
        self::assertCount(1, \AnnouncementLifecycleWorld::$events);
    }

    public function testCurrentOwnerCanStillArchiveAnotherAuthorsPublishedNotice(): void
    {
        $id = $this->published();
        \PagePowerWorld::$role = 'operator';
        (new \ReflectionProperty(\BCC\Trust\Core\Security\AuditLogger::class, 'tableExists'))->setValue(null, true);
        $result = (new Writer())->archiveForMember(610, $id, 601, '2026-01-01 00:00:00');
        self::assertTrue($result['ok'], json_encode($result));
        self::assertSame('archived', $result['state']);
        self::assertSame(601, $result['context']->actorId);
        self::assertCount(1, \AnnouncementLifecycleWorld::$auditRows);
        self::assertSame(601, \AnnouncementLifecycleWorld::$auditRows[0]['user_id']);
    }

    public function testPinFailureAfterClearingAnotherPinIsCommitted(): void
    {
        $id = $this->published();
        $this->otherPin();
        \AnnouncementLifecycleWorld::$onMetadataWrite = static fn (string $operation, int $target, string $key, mixed $_value, \Closure $write): bool =>
            $operation === 'update' && $target === $id && $key === Repo::META_PINNED_AT ? false : $write();
        self::assertCommitted($this->action('pin', $id));
        self::assertArrayNotHasKey(Repo::META_PINNED_AT, PostMetaRepository::$rows[900]);
    }

    public function testIgnoredPeerUnpinCannotConfirmASingleton(): void
    {
        $id = $this->published();
        $this->otherPin();
        \AnnouncementLifecycleWorld::$onMetadataWrite = static fn (string $operation, int $target, string $_key, mixed $_value, \Closure $write): bool =>
            $operation === 'delete' && $target === 900 ? false : $write();
        self::assertCommitted($this->action('pin', $id));
        self::assertArrayHasKey(Repo::META_PINNED_AT, PostMetaRepository::$rows[900]);
    }

    public function testUnreadableInventoryBeforeAnyWriteHasNoCommittedClaim(): void
    {
        $id = $this->published();
        \AnnouncementLifecycleWorld::$pinInventoryUnreadable = true;
        $before = PostMetaRepository::$rows;
        $result = $this->action('pin', $id);
        self::assertFalse($result['ok']);
        self::assertSame(503, $result['status']);
        self::assertArrayNotHasKey('data', $result);
        self::assertSame($before, PostMetaRepository::$rows);
    }

    public function testUnreadableInventoryAfterTheWriteIsCommitted(): void
    {
        $id = $this->published();
        \AnnouncementLifecycleWorld::$onMetadataWrite = static function (string $_operation, int $_target, string $_key, mixed $_value, \Closure $write): bool {
            $result = $write();
            \AnnouncementLifecycleWorld::$pinInventoryUnreadable = true;
            return $result;
        };
        self::assertCommitted($this->action('pin', $id));
    }

    #[DataProvider('actions')]
    public function testUnknownSavedMetadataIsCommitted(string $action): void
    {
        $id = $this->published();
        $this->seedPinFor($action, $id);
        \AnnouncementLifecycleWorld::$onMetadataWrite = static function (string $_operation, int $_target, string $key, mixed $_value, \Closure $write): bool {
            $result = $write();
            PostMetaRepository::$unavailableKeys = [$key];
            return $result;
        };
        self::assertCommitted($this->action($action, $id));
    }

    #[DataProvider('actions')]
    public function testNormalMetadataActionConfirmsStateUnderBothLocks(string $action): void
    {
        $id = $this->published();
        $this->seedPinFor($action, $id);
        $result = $this->action($action, $id);
        self::assertTrue($result['ok'], json_encode($result));
        self::assertSame(['archive' => 'archived', 'pin' => 'pinned', 'unpin' => 'unpinned'][$action], $result['state']);
        self::assertSame($action === 'pin' ? ['2026-01-01 00:00:00'] : [], PostMetaRepository::$rows[$id][Repo::META_PINNED_AT] ?? []);
        self::assertContains('acquire:bcc_ann_pin_610', \PagePowerWorld::$calls);
        self::assertContains('release:bcc_ann_pin_610', \PagePowerWorld::$calls);
        self::assertSame(602, $result['context']->actorId);
    }

    #[DataProvider('preferenceFailures')]
    public function testExplicitPreferenceMustBeSaved(string $mode, string $failure): void
    {
        $id = $mode === 'edit' ? $this->published(['comments_enabled' => true]) : null;
        \AnnouncementLifecycleWorld::$onMetadataWrite = static function (string $_operation, int $_target, string $key, mixed $_value, \Closure $write) use ($failure): bool {
            if ($key !== Vis::META_COMMENTS_ENABLED) { return $write(); }
            if ($failure === 'false') { return false; }
            if ($failure === 'ignored') { return true; }
            throw new \RuntimeException('Injected metadata write failure.');
        };
        $writer = new Writer();
        $result = $mode === 'edit' ? $writer->editForMember(610, $id, 602, ['comments_enabled' => false])
            : $writer->createForMember(610, 602, 'publish', self::input() + ['comments_enabled' => false]);
        self::assertCommitted($result);
    }

    public static function preferenceFailures(): array
    {
        return [['create', 'false'], ['create', 'ignored'], ['create', 'throw'], ['edit', 'false'], ['edit', 'ignored'], ['edit', 'throw']];
    }

    public function testConfirmedIdempotentExplicitPreferenceCanSucceed(): void
    {
        $id = $this->published(['comments_enabled' => false]);
        \AnnouncementLifecycleWorld::$onMetadataWrite = static fn (string $_operation, int $_target, string $key, mixed $_value, \Closure $write): bool =>
            $key === Vis::META_COMMENTS_ENABLED ? false : $write();
        $result = (new Writer())->editForMember(610, $id, 602, ['comments_enabled' => false]);
        self::assertTrue($result['ok'], json_encode($result));
        self::assertSame(['0'], PostMetaRepository::$rows[$id][Vis::META_COMMENTS_ENABLED]);
    }

    public function testUnreadablePreferenceBeforeTheEditWritesNothing(): void
    {
        $id = $this->published();
        PostMetaRepository::$unavailableKeys = [Vis::META_COMMENTS_ENABLED];
        $before = PostMetaRepository::$rows;
        $result = (new Writer())->editForMember(610, $id, 602, ['comments_enabled' => false]);
        self::assertFalse($result['ok']);
        self::assertSame(503, $result['status']);
        self::assertArrayNotHasKey('data', $result);
        self::assertSame($before, PostMetaRepository::$rows);
        self::assertSame([], array_values(array_filter(\PagePowerWorld::$calls,
            static fn (string $call): bool => str_starts_with($call, 'meta:') || str_starts_with($call, 'native:'))));
    }

    public function testUnreadablePreferenceAfterItsWriteKeepsCommittedTruth(): void
    {
        $id = $this->published(['comments_enabled' => true]);
        \AnnouncementLifecycleWorld::$onMetadataWrite = static function (string $_operation, int $_target, string $key, mixed $_value, \Closure $write): bool {
            $result = $write();
            if ($key === Vis::META_COMMENTS_ENABLED) { PostMetaRepository::$unavailableKeys = [$key]; }
            return $result;
        };
        self::assertCommitted((new Writer())->editForMember(610, $id, 602, ['comments_enabled' => false]));
        self::assertSame(['0'], PostMetaRepository::$rows[$id][Vis::META_COMMENTS_ENABLED]);
    }

    #[DataProvider('duplicatePreferences')]
    public function testOnlyCoherentStoredPreferenceDuplicatesConfirmIntent(array $values, bool $allowed): void
    {
        $id = $this->published(['comments_enabled' => false]);
        PostMetaRepository::$rows[$id][Vis::META_COMMENTS_ENABLED] = $values;
        \AnnouncementLifecycleWorld::$onMetadataWrite = static fn (string $_operation, int $_target, string $key, mixed $_value, \Closure $write): bool =>
            $key === Vis::META_COMMENTS_ENABLED ? false : $write();
        $result = (new Writer())->editForMember(610, $id, 602, ['comments_enabled' => false]);
        if ($allowed) { self::assertTrue($result['ok'], json_encode($result)); }
        else { self::assertCommitted($result); }
    }

    public static function duplicatePreferences(): array { return [[['0', '0'], true], [['0', '1'], false]]; }

    public function testLateNativeCallbackCannotChangeExplicitPreference(): void
    {
        $id = $this->published(['comments_enabled' => true]);
        \AnnouncementLifecycleWorld::$afterNative = static function (int $target): void {
            PostMetaRepository::$rows[$target][Vis::META_COMMENTS_ENABLED] = ['1'];
        };
        self::assertCommitted((new Writer())->editForMember(610, $id, 602, ['comments_enabled' => false]));
    }

    public function testAuthorizationMetadataCallbackCannotRetainAnEarlierGrant(): void
    {
        $id = $this->published();
        \AnnouncementLifecycleWorld::$onMetadataWrite = static function (string $_operation, int $_target, string $key, mixed $_value, \Closure $write): bool {
            $result = $write();
            if ($key === Vis::META_AUTHORIZED_USER_ID) { \PagePowerWorld::$settings['administrator']['publish_announcements'] = false; }
            return $result;
        };
        self::assertCommitted((new Writer())->editForMember(610, $id, 602, ['title' => 'Updated']));
    }

    public function testDeliveryCallbackCanChangePreferenceAfterItsFirstProof(): void
    {
        \AnnouncementLifecycleWorld::$onEvent = static function (string $hook, array $arguments): void {
            if ($hook === 'bcc_announcement_published') {
                PostMetaRepository::$rows[$arguments[1]][Vis::META_COMMENTS_ENABLED] = ['1'];
            }
        };
        $result = (new Writer())->createForMember(610, 602, 'publish', self::input() + ['comments_enabled' => false]);
        self::assertCommitted($result, false);
        self::assertCount(1, \AnnouncementLifecycleWorld::$events);
    }

    public static function actions(): array { return [['archive'], ['pin'], ['unpin']]; }

    private function published(array $extra = []): int
    {
        $result = (new Writer())->createForMember(610, 602, 'publish', $extra + self::input());
        self::assertTrue($result['ok'], json_encode($result));
        \AnnouncementLifecycleWorld::$events = [];
        \PagePowerWorld::$calls = [];
        return $result['id'];
    }

    private static function input(): array { return ['title' => 'Notice', 'summary' => 'Summary', 'body' => 'Body']; }

    private function seedPinFor(string $action, int $id): void
    {
        if ($action !== 'pin') { PostMetaRepository::$rows[$id][Repo::META_PINNED_AT] = ['2025-01-01 00:00:00']; }
    }

    private function otherPin(): void
    {
        \AnnouncementLifecycleWorld::$posts[900] = \AnnouncementLifecycleWorld::post(['ID' => 900, 'post_status' => 'publish']);
        PostMetaRepository::$rows[900][Repo::META_PINNED_AT] = ['2025-01-01 00:00:00'];
    }

    private function action(string $action, int $id): array
    {
        $writer = new Writer();
        return $action === 'archive' ? $writer->archiveForMember(610, $id, 602, '2026-01-01 00:00:00')
            : $writer->pinForMember(610, $id, 602, $action === 'pin', '2026-01-01 00:00:00');
    }

    private static function assertCommitted(array $result, bool $noEvent = true): void
    {
        self::assertFalse($result['ok']);
        self::assertSame(503, $result['status']);
        self::assertSame(['reason' => 'result_unavailable', 'committed' => true], $result['data'] ?? null);
        if ($noEvent) { self::assertSame([], \AnnouncementLifecycleWorld::$events); }
    }
}
