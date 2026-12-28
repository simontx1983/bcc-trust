<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\REST\UsersEndpoint;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/UserVerificationsTableFixture.php';

/**
 * GET /members?verified=… lists the members who show their Verifications
 * section, and its `total` counts exactly them, for every viewer.
 *
 * The real route, repositories and switch run over real verification, wallet
 * and user-meta rows. Doubled: the session and user lookups
 * (profile-groups-integration-stubs.php) and PeepSo's privacy search
 * (filter-visible-stubs.php), whose `total` counts the `include` set it is
 * given, as the real one does.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(UsersEndpoint::class)]
final class VerifiedFilterIntegrationTest extends TestCase
{
    use UserVerificationsTableFixture;

    private const SHOWN     = 957301; // the switch is on
    private const OFF       = 957302; // the switch is off
    private const NEVER_SET = 957303; // no stored switch: shown
    private const ADMIN     = 957304; // verified nowhere
    private const PEOPLE    = [self::SHOWN, self::OFF, self::NEVER_SET, self::ADMIN];

    private const SWITCH_KEY = 'bcc_show_verifications_on_profile';

    /** bcc-core's batched user-meta read, and no other statement. */
    private const META_READ = '/SELECT user_id, meta_key, meta_value\s+FROM/i';

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/profile-groups-integration-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/member-lists-integration-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/filter-visible-stubs.php';
        require_once dirname(__DIR__, 2) . '/includes/database/schema-trust-attestations.php';

        if (!function_exists('do_action')) {
            eval('function do_action(string $hook, ...$args): void {}');
        }

        global $wpdb;
        $GLOBALS['__bcc_pg'] = ['viewer' => 0, 'users' => [], 'meta' => []];
        foreach (self::PEOPLE as $id) {
            $GLOBALS['__bcc_pg']['users'][$id] = ['login' => 'vf_' . $id, 'handle' => 'vf' . $id, 'name' => 'VF ' . $id];
            $GLOBALS['__bcc_pg']['meta'][$id]  = ['bcc_handle' => 'vf' . $id];
        }
        $GLOBALS['__bcc_fv']                = ['visible' => array_fill_keys(self::PEOPLE, true), 'admin' => false, 'constructed' => []];
        $GLOBALS['__bcc_test_caps']         = [];
        $GLOBALS['__bcc_test_object_cache'] = [];
        $wpdb->clearFaultInjection();

        // The REAL TrustReadService answers bcc-core's suspension check, as in
        // GroupRosterCardsIntegrationTest.
        $locatorCache = new \ReflectionProperty(\BCC\Core\ServiceLocator::class, 'cache');
        $resolved     = (array) $locatorCache->getValue();
        $resolved['bcc.resolve.trust_read_service'] = Plugin::instance()->trustReadService();
        $locatorCache->setValue(null, $resolved);

        bcc_trust_create_trust_attestations_table();
        $this->ensureUserVerificationsTable();
        $this->purge();
        foreach ([self::SHOWN, self::OFF, self::NEVER_SET] as $id) {
            foreach (['x', 'github'] as $type) {
                $this->seedVerification($id, $type);
            }
            self::assertNotFalse($wpdb->insert(WalletRepository::table(), [
                'user_id'        => $id,
                'post_id'        => $id + 1000,
                'wallet_address' => 'cosmos1vf' . $id . 'testwalletaddress00000000',
                'chain_id'       => 1,
                'verified_at'    => '2026-01-02 03:04:05',
            ]), $wpdb->last_error);
        }
        foreach ([self::SHOWN => '1', self::OFF => '0'] as $id => $value) {
            self::assertNotFalse($wpdb->insert($wpdb->usermeta, ['user_id' => $id, 'meta_key' => self::SWITCH_KEY, 'meta_value' => $value]), $wpdb->last_error);
        }
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
        $this->removeUserVerifications(self::SHOWN, self::ADMIN);
        unset($GLOBALS['__bcc_pg'], $GLOBALS['__bcc_fv'], $GLOBALS['__bcc_test_caps']);
    }

    /** @return iterable<string, array{string, int}> */
    public static function filtersAndViewers(): iterable
    {
        foreach (['x', 'github', 'wallet', 'x,github,wallet'] as $verified) {
            yield "{$verified}, signed out"                       => [$verified, 0];
            yield "{$verified}, another member"                   => [$verified, self::SHOWN];
            yield "{$verified}, the member who switched it off"   => [$verified, self::OFF];
            yield "{$verified}, an administrator"                 => [$verified, self::ADMIN];
        }
    }

    #[DataProvider('filtersAndViewers')]
    public function testTheFilterAndItsTotalFollowTheSwitch(string $verified, int $viewer): void
    {
        $GLOBALS['__bcc_pg']['viewer'] = $viewer;
        if ($viewer === self::ADMIN) {
            $GLOBALS['__bcc_test_caps']   = ['manage_options'];
            $GLOBALS['__bcc_fv']['admin'] = true;
        }

        $data = $this->members($verified);

        self::assertSame([self::SHOWN, self::NEVER_SET], self::ids($data));
        self::assertSame(2, $data['pagination']['total']);
        self::assertSame(1, $data['pagination']['total_pages']);
    }

    public function testASwitchThatCannotBeReadGivesAnEmptyListAndATotalOfZero(): void
    {
        $GLOBALS['wpdb']->failQueriesMatching = self::META_READ;

        $data = $this->members('x');

        self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures);
        self::assertSame([], $data['items']);
        self::assertSame(0, $data['pagination']['total']);
    }

    /** The same viewer reads the directory again after a member closed or opened their profile. */
    public function testAMemberWhoChangesTheirVisibilityIsListedAndCountedSoAtTheNextRead(): void
    {
        $GLOBALS['__bcc_pg']['viewer'] = self::ADMIN;
        $read = function (): array {
            $data = $this->members('x');

            return [self::ids($data), $data['pagination']['total']];
        };

        self::assertSame([[self::SHOWN, self::NEVER_SET], 2], $read());

        unset($GLOBALS['__bcc_fv']['visible'][self::SHOWN]);
        self::assertSame([[self::NEVER_SET], 1], $read());

        $GLOBALS['__bcc_fv']['visible'][self::SHOWN] = true;
        self::assertSame([[self::SHOWN, self::NEVER_SET], 2], $read());
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** @return array<string, mixed> the 200's data */
    private function members(string $verified): array
    {
        $response = (new UsersEndpoint())->members(new \WP_REST_Request(['verified' => $verified, 'page' => 1, 'per_page' => 20]));
        self::assertSame(200, $response->get_status(), (string) json_encode($response->get_data()));
        $data = $response->get_data()['data'] ?? null;
        self::assertIsArray($data);

        return $data;
    }

    /** @param array<string, mixed> $data @return list<int> */
    private static function ids(array $data): array
    {
        $ids = array_map(static fn (array $card): int => (int) $card['id'], $data['items']);
        sort($ids);

        return $ids;
    }

    private function purge(): void
    {
        global $wpdb;
        foreach ([WalletRepository::table(), $wpdb->usermeta] as $table) {
            $wpdb->query($wpdb->prepare("DELETE FROM `{$table}` WHERE user_id BETWEEN %d AND %d", self::SHOWN, self::ADMIN));
        }
    }
}
