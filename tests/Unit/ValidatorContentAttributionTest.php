<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Repositories\PostMetaRepository;
use BCC\Trust\Core\Support\ValidatorContentAttribution as View;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorContentAttributionRepository as Repo;
use BCC\Trust\Onchain\Services\PagePowerContext;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorContentAttributionTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/validator-content-attribution-stubs.php';
        require_once __DIR__ . '/../../app/Domain/Onchain/Services/PagePowerContext.php';
        require_once __DIR__ . '/../../app/Domain/Onchain/Repositories/ValidatorContentAttributionRepository.php';
        require_once __DIR__ . '/../../app/Domain/Core/Support/ValidatorContentAttribution.php';
        PostMetaRepository::$rows = [];
        PostMetaRepository::$writes = [];
        PostMetaRepository::$unavailable = false;
    }

    public function testTheSnapshotKeepsTheWriteTimeRoleActualActorAndResolvedOwner(): void
    {
        Repo::store(710, new PagePowerContext(711, 712, 713, 'representative', true, []));
        self::assertSame([
            710 => ['actor_user_id' => 711, 'page_id' => 712, 'owner_user_id' => 713, 'role' => 'representative', 'links_unrestricted' => false],
        ], Repo::forPosts([710]));
        self::assertCount(1, PostMetaRepository::$writes);
    }

    public function testTheOwnerAndAConfirmedLegacyAbsenceHaveNoTeamByline(): void
    {
        Repo::store(710, new PagePowerContext(711, 712, 711, 'operator', true, []));
        $rows = Repo::forPosts([710, 720]);
        self::assertNull(View::postedBy($rows[710]));
        self::assertNull($rows[720]);
        self::assertNull(View::postedBy($rows[720]));
    }

    public function testAHiddenTeamAuthorRetainsTheirRecordedRole(): void
    {
        Repo::store(710, new PagePowerContext(711, 712, 713, 'administrator', true, []));
        $snapshot = Repo::forPosts([710])[710];
        self::assertSame(['user' => null, 'role' => 'administrator', 'role_label' => 'Administrator'], View::postedBy($snapshot));
    }

    public function testPerViewerIdentityIsNeverCopiedIntoASharedResponse(): void
    {
        Repo::store(710, new PagePowerContext(711, 712, 713, 'representative', true, []));
        $snapshot = Repo::forPosts([710])[710];
        $user = ['user_id' => 711, 'handle' => 'team-test', 'display_name' => 'Team test', 'avatar_url' => null];
        self::assertSame($user, View::postedBy($snapshot, $user)['user']);
        self::assertNull(View::postedBy($snapshot, $user, true)['user']);
        $user['user_id'] = 714;
        self::assertNull(View::postedBy($snapshot, $user)['user']);
    }

    public function testOnlyHttpLinksInTeamPlainTextGetTheRecordedLinkPolicy(): void
    {
        Repo::store(710, new PagePowerContext(711, 712, 713, 'representative', true, []));
        $snapshot = Repo::forPosts([710])[710];
        $body = 'Read https://example.test/info, https://example.test/info and javascript:alert(1) ftp://example.test/file';
        self::assertSame([['url' => 'https://example.test/info', 'interstitial' => true]], View::bodyLinks($body, $snapshot));
        self::assertSame([], View::bodyLinks($body, null));
        Repo::store(710, new PagePowerContext(711, 712, 713, 'representative', true, ['representative' => ['links_unrestricted' => true]]));
        self::assertSame([['url' => 'https://example.test/info', 'interstitial' => false]], View::bodyLinks($body, Repo::forPosts([710])[710]));
    }

    public function testAnUnreadableAttributionIsNeverAnOwnerItem(): void
    {
        PostMetaRepository::$unavailable = true;
        $this->expectException(RepositoryReadFailure::class);
        Repo::forPosts([710]);
    }

    public function testMalformedAndDisagreeingAttributionRowsAreUnavailable(): void
    {
        foreach (['{}', '{broken', '{"actor_user_id":711,"page_id":712,"owner_user_id":713,"role":null,"links_unrestricted":false}'] as $raw) {
            PostMetaRepository::$rows[710][Repo::META_KEY] = [$raw];
            try {
                Repo::forPosts([710]);
                self::fail('A malformed attribution must be unavailable.');
            } catch (RepositoryReadFailure) {
                self::assertTrue(true);
            }
        }
        Repo::store(710, new PagePowerContext(711, 712, 713, 'representative', true, []));
        $first = PostMetaRepository::$rows[710][Repo::META_KEY][0];
        Repo::store(710, new PagePowerContext(711, 712, 713, 'administrator', true, []));
        PostMetaRepository::$rows[710][Repo::META_KEY][] = $first;
        $this->expectException(RepositoryReadFailure::class);
        Repo::forPosts([710]);
    }

    public function testAFailedSnapshotWriteRefusesPublication(): void
    {
        PostMetaRepository::$unavailable = true;
        $this->expectException(\RuntimeException::class);
        Repo::store(710, new PagePowerContext(711, 712, 713, 'representative', true, []));
    }
}
