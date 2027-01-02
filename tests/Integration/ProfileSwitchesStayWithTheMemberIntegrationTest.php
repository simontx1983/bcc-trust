<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\REST\UsersEndpoint;
use BCC\Trust\Core\Services\MemberProfileComposer;
use BCC\Trust\Core\Services\UserViewService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * `GET /bcc/v1/users/{handle}`: the `privacy` block (the member's own switch
 * settings) is in the member's own answer only. Everybody else gets what the
 * switches DO: the tab strip marks the same tabs private, without the block.
 *
 * The real route over real `wp_usermeta` rows, on
 * {@see WalletCountFollowsVerificationsIntegrationTest}'s harness.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(MemberProfileComposer::class)]
#[CoversClass(UserViewService::class)]
final class ProfileSwitchesStayWithTheMemberIntegrationTest extends TestCase
{
    private const OWNER    = 961401;
    private const STRANGER = 961402;
    private const ADMIN    = 961403;
    private const HANDLE   = 'switchowner';

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/profile-groups-integration-stubs.php';

        $GLOBALS['__bcc_pg'] = ['viewer' => 0, 'users' => [], 'meta' => []];
        foreach ([self::OWNER => self::HANDLE, self::STRANGER => 'switchstranger', self::ADMIN => 'switchadmin'] as $id => $handle) {
            $GLOBALS['__bcc_pg']['users'][$id] = ['login' => $handle, 'handle' => $handle, 'name' => $handle];
            $GLOBALS['__bcc_pg']['meta'][$id]  = ['bcc_handle' => $handle];
        }
        $GLOBALS['__bcc_test_caps'] = [];

        // Without it every non-owner read is refused before the payload is built
        // (see the sibling suite).
        $locatorCache = new \ReflectionProperty(\BCC\Core\ServiceLocator::class, 'cache');
        $resolved     = (array) $locatorCache->getValue();
        $resolved['bcc.resolve.trust_read_service'] = \BCC\Trust\Core\Plugin::instance()->trustReadService();
        $locatorCache->setValue(null, $resolved);

        $this->purge();
        global $wpdb;
        $wpdb->insert($wpdb->usermeta, [
            'user_id'    => self::OWNER,
            'meta_key'   => 'bcc_privacy_watching_hidden',
            'meta_value' => '1',
        ]);
        UserMetaRepository::forget(self::OWNER);
    }

    protected function tearDown(): void
    {
        $this->purge();
        parent::tearDown();
    }

    private function purge(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->usermeta} WHERE user_id BETWEEN %d AND %d",
            self::OWNER,
            self::ADMIN
        ));
    }

    /** @return iterable<string, array{int, bool}> viewer, is an admin */
    public static function otherReaders(): iterable
    {
        yield 'signed out'     => [0, false];
        yield 'another member' => [self::STRANGER, false];
        yield 'an admin'       => [self::ADMIN, true];
    }

    #[DataProvider('otherReaders')]
    public function testAnotherReaderGetsTheEffectOfTheSwitchesAndNotTheSettings(int $viewer, bool $admin): void
    {
        $profile = $this->profile($viewer, $admin);

        self::assertArrayNotHasKey('privacy', $profile);
        self::assertTrue(self::tabIsPrivate($profile, 'watching'), 'the switch that is on');
        self::assertFalse(self::tabIsPrivate($profile, 'disputes'), 'one that is off');
    }

    public function testTheMemberGetsTheirOwnSettings(): void
    {
        $profile = $this->profile(self::OWNER);

        self::assertTrue($profile['privacy']['watching_hidden'] ?? null);
        self::assertFalse($profile['privacy']['disputes_hidden'] ?? null);
        self::assertFalse(self::tabIsPrivate($profile, 'watching'), 'nothing is private from the member');
    }

    /** Off until an administrator saves the switch, for every reader. */
    public function testTheProfileAlwaysSaysWhetherItHasPostsFromOthers(): void
    {
        foreach ([0, self::STRANGER, self::OWNER] as $viewer) {
            self::assertFalse($this->profile($viewer)['shows_profile_posts'] ?? null, (string) $viewer);
        }
    }

    /** @return array<string, mixed> */
    private function profile(int $viewer, bool $admin = false): array
    {
        $GLOBALS['__bcc_pg']['viewer'] = $viewer;
        $GLOBALS['__bcc_test_caps']    = $admin ? ['manage_options'] : [];

        $response = (new UsersEndpoint())->getUser(new \WP_REST_Request(['handle' => self::HANDLE]));
        self::assertSame(200, $response->get_status(), (string) json_encode($response->get_data()));
        $data = $response->get_data();

        return $data['data'] ?? $data;
    }

    /** @param array<string, mixed> $profile */
    private static function tabIsPrivate(array $profile, string $key): bool
    {
        $hidden = array_column($profile['tabs'], 'hidden', 'key');
        self::assertArrayHasKey($key, $hidden);

        return $hidden[$key];
    }
}
