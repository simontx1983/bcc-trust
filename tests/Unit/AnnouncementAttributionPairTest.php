<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Repositories\PostMetaRepository;
use BCC\Trust\Core\Repositories\AnnouncementRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorContentAttributionRepository as Attribution;
use BCC\Trust\Onchain\Services\PagePowerContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Actual paired metadata producer, with the existing metadata/driver doubles. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AnnouncementAttributionPairTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/validator-content-attribution-stubs.php';
        PostMetaRepository::$rows = [];
        PostMetaRepository::$writes = [];
        PostMetaRepository::$unavailable = false;
        PostMetaRepository::$unavailableKeys = [];
        PostMetaRepository::$failWrites = false;
        $GLOBALS['wpdb'] = new \AttributionWpdb();
        $GLOBALS['wpdb']->bodies[710] = ['author' => 711, 'body' => 'Saved https://example.test/notice'];
    }

    public function testThePairedTeamReadPreservesActualSavedHashAndOriginalRole(): void
    {
        $this->storeTeam();
        PostMetaRepository::replaceWithOneRow(710, '_bcc_activity_module', 'page_announcement');
        $snapshot = AnnouncementRepository::attributionsFor([710])[710];
        self::assertSame(711, $snapshot['actor_user_id']);
        self::assertSame(712, $snapshot['page_id']);
        self::assertSame(713, $snapshot['owner_user_id']);
        self::assertSame('representative', $snapshot['role']);
        self::assertSame(hash('sha256', 'Saved https://example.test/notice'), $snapshot['body_hash']);
    }

    #[DataProvider('inconsistentPairs')]
    public function testPartialOrDisagreeingTeamMetadataCannotBecomeOwnerContent(string $snapshotKind, array $modules): void
    {
        if ($snapshotKind === 'team') {
            $this->storeTeam();
        } elseif ($snapshotKind === 'owner') {
            Attribution::store(710, new PagePowerContext(711, 712, 711, 'operator', true, []));
        } elseif ($snapshotKind === 'malformed') {
            PostMetaRepository::$rows[710][Attribution::META_KEY] = ['{malformed'];
        }
        PostMetaRepository::$rows[710]['_bcc_activity_module'] = $modules;
        $this->expectException(RepositoryReadFailure::class);
        AnnouncementRepository::attributionsFor([710]);
    }

    public static function inconsistentPairs(): array
    {
        return [
            'team snapshot without marker' => ['team', []],
            'team snapshot with legacy marker' => ['team', ['announcement']],
            'disagreeing marker rows' => ['team', ['page_announcement', 'announcement']],
            'team marker without snapshot' => ['absent', ['page_announcement']],
            'team marker with owner snapshot' => ['owner', ['page_announcement']],
            'malformed snapshot is not absence' => ['malformed', ['page_announcement']],
        ];
    }

    public function testAnUnreadablePairedReadIsNeverLegacyAbsence(): void
    {
        PostMetaRepository::$unavailable = true;
        $this->expectException(RepositoryReadFailure::class);
        AnnouncementRepository::attributionsFor([710]);
    }

    public function testAnUnreadableClassificationIsNotHiddenByAValidSnapshot(): void
    {
        $this->storeTeam();
        PostMetaRepository::replaceWithOneRow(710, '_bcc_activity_module', 'page_announcement');
        PostMetaRepository::$unavailableKeys = ['_bcc_activity_module'];
        $this->expectException(RepositoryReadFailure::class);
        AnnouncementRepository::attributionsFor([710]);
    }

    public function testConfirmedLegacyOwnerAbsenceAndExistingOwnerMarkerRemainDistinct(): void
    {
        PostMetaRepository::$rows[710]['_bcc_activity_module'] = ['announcement'];
        self::assertSame([710 => null, 720 => null], AnnouncementRepository::attributionsFor([710, 720]));
        Attribution::store(710, new PagePowerContext(711, 712, 711, 'operator', true, []));
        $snapshot = AnnouncementRepository::attributionsFor([710])[710];
        self::assertNull($snapshot['role']);
        self::assertSame(711, $snapshot['owner_user_id']);
        self::assertSame(['announcement'], PostMetaRepository::$rows[710]['_bcc_activity_module']);
    }

    private function storeTeam(): void
    {
        Attribution::store(710, new PagePowerContext(711, 712, 713, 'representative', true, []));
    }
}
