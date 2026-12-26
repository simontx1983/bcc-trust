<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\REST\UsersEndpoint;
use BCC\Trust\Core\Support\MemberDirectoryTypeCounts;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/UserVerificationsTableFixture.php';

/**
 * GET /members?type=… lists the owners who show the pages they run, for every
 * viewer, and its `total` and the chips count exactly them.
 *
 * The real route, owner read and switch run over real page, ownership and
 * user-meta rows. Doubled as in VerifiedFilterIntegrationTest: the session,
 * the user lookups and PeepSo's privacy search, whose `total` counts the
 * `include` set it is given, as the real one does.
 *
 * Each page carries its kind twice, as our stored `_bcc_page_type` and as a
 * PeepSo page category, so this holds whichever of the two bcc-core reads.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(UsersEndpoint::class)]
#[CoversClass(MemberDirectoryTypeCounts::class)]
final class TypeFilterIntegrationTest extends TestCase
{
    use UserVerificationsTableFixture;

    private const SHOWN     = 957401; // the switch is on; also owns a project page
    private const OFF       = 957402; // the switch is off
    private const NEVER_SET = 957403; // no stored switch: shown
    private const ADMIN     = 957404; // owns nothing
    private const PEOPLE    = [self::SHOWN, self::OFF, self::NEVER_SET, self::ADMIN];

    private const CAT_VALIDATORS = 957411;
    private const CAT_BUILDERS   = 957412;
    /** page id => [owner, stored kind, category] */
    private const PAGES = [
        957421 => [self::SHOWN, 'validator', self::CAT_VALIDATORS],
        957422 => [self::OFF, 'validator', self::CAT_VALIDATORS],
        957423 => [self::NEVER_SET, 'validator', self::CAT_VALIDATORS],
        957424 => [self::SHOWN, 'builder', self::CAT_BUILDERS],
    ];

    private const SWITCH_KEY = 'bcc_show_operator_on_profile';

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
            $GLOBALS['__bcc_pg']['users'][$id] = ['login' => 'tf_' . $id, 'handle' => 'tf' . $id, 'name' => 'TF ' . $id];
            $GLOBALS['__bcc_pg']['meta'][$id]  = ['bcc_handle' => 'tf' . $id];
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
        // PeepSo Pages' tables, only the columns the reads use, as in
        // OwnedPageCountsSecretIntegrationTest.
        foreach ([
            'peepso_page_members'    => 'pm_user_id BIGINT UNSIGNED NOT NULL, pm_page_id BIGINT UNSIGNED NOT NULL, pm_user_status VARCHAR(32) NOT NULL DEFAULT \'member\'',
            'peepso_page_categories' => 'pm_page_id BIGINT UNSIGNED NOT NULL, pm_cat_id BIGINT UNSIGNED NOT NULL',
        ] as $table => $columns) {
            self::assertNotFalse(
                $wpdb->query("CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}{$table}` (pm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, {$columns}, PRIMARY KEY (pm_id))"),
                $wpdb->last_error
            );
        }

        $this->purge();
        foreach ([self::CAT_VALIDATORS => 'vaildators', self::CAT_BUILDERS => 'builders'] as $id => $slug) {
            $this->insert($wpdb->posts, ['ID' => $id, 'post_type' => 'peepso-page-cat', 'post_status' => 'publish', 'post_name' => $slug, 'post_title' => $slug]);
        }
        foreach (self::PAGES as $id => [$owner, $kind, $category]) {
            $this->insert($wpdb->posts, ['ID' => $id, 'post_type' => 'peepso-page', 'post_status' => 'publish', 'post_name' => 'tf-' . $id, 'post_title' => 'TF ' . $id]);
            $this->insert($wpdb->postmeta, ['post_id' => $id, 'meta_key' => '_bcc_page_type', 'meta_value' => $kind]);
            $this->insert($wpdb->prefix . 'peepso_page_categories', ['pm_page_id' => $id, 'pm_cat_id' => $category]);
            $this->insert($wpdb->prefix . 'peepso_page_members', ['pm_user_id' => $owner, 'pm_page_id' => $id, 'pm_user_status' => 'member_owner']);
        }
        $this->setSwitch(self::SHOWN, '1');
        $this->setSwitch(self::OFF, '0');
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
        unset($GLOBALS['__bcc_pg'], $GLOBALS['__bcc_fv'], $GLOBALS['__bcc_test_caps']);
    }

    /** @return iterable<string, array{int}> */
    public static function viewers(): iterable
    {
        yield 'signed out'                     => [0];
        yield 'another member'                 => [self::SHOWN];
        yield 'the member who switched it off' => [self::OFF];
        yield 'an administrator'               => [self::ADMIN];
    }

    #[DataProvider('viewers')]
    public function testTheFilterItsTotalAndTheChipFollowTheSwitch(int $viewer): void
    {
        $this->viewAs($viewer);

        $data = $this->members('validator', 1);
        self::assertSame([self::SHOWN, self::NEVER_SET], self::ids($data));
        self::assertSame(2, $data['pagination']['total']);
        self::assertSame(2, $data['pagination']['total_pages'], 'one per page');
        self::assertSame(2, $data['type_counts']['validator']);

        // The rule is in the search itself, so its pages are full ones.
        $searches = $GLOBALS['__bcc_fv']['constructed'];
        $include  = end($searches)['args']['include'];
        sort($include);
        self::assertSame([self::SHOWN, self::NEVER_SET], $include);
    }

    #[DataProvider('viewers')]
    public function testAChipOfATypeNobodyIsListingCountsTheSameMembers(int $viewer): void
    {
        $this->viewAs($viewer);

        $data = $this->members('project');

        self::assertSame([self::SHOWN], self::ids($data));
        self::assertSame(['validator' => 2, 'project' => 1, 'nft' => 0, 'dao' => 0], $data['type_counts']);
    }

    public function testSwitchesThatCannotBeReadListNobodyAndTheCountsAreNotKept(): void
    {
        $GLOBALS['wpdb']->failQueriesMatching = self::META_READ;

        $data = $this->members('validator');

        self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures);
        self::assertSame([], $data['items']);
        self::assertSame(0, $data['pagination']['total']);
        self::assertSame(['validator' => 0, 'project' => 0, 'nft' => 0, 'dao' => 0], $data['type_counts']);

        $GLOBALS['wpdb']->clearFaultInjection();
        self::assertSame(2, $this->members('project')['type_counts']['validator'], 'right at the next read');
    }

    /** The list at once; a chip nobody is listing keeps its counts for CACHE_TTL. */
    public function testASwitchedOffMemberLeavesTheListAndItsChipAtTheNextRead(): void
    {
        self::assertSame(2, $this->members('validator')['pagination']['total']);

        $this->setSwitch(self::SHOWN, '0');

        $data = $this->members('validator');
        self::assertSame([self::NEVER_SET], self::ids($data));
        self::assertSame(1, $data['pagination']['total']);
        self::assertSame(1, $data['type_counts']['validator']);

        self::assertSame(2, $this->members('project')['type_counts']['validator'], 'the kept count');
        $GLOBALS['__bcc_test_object_cache'] = [];
        self::assertSame(1, $this->members('project')['type_counts']['validator'], 'and once it has run out');
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function viewAs(int $viewer): void
    {
        $GLOBALS['__bcc_pg']['viewer'] = $viewer;
        if ($viewer === self::ADMIN) {
            $GLOBALS['__bcc_test_caps']   = ['manage_options'];
            $GLOBALS['__bcc_fv']['admin'] = true;
        }
    }

    /** @return array<string, mixed> the 200's data */
    private function members(string $type, int $perPage = 20): array
    {
        $response = (new UsersEndpoint())->members(new \WP_REST_Request(['type' => $type, 'page' => 1, 'per_page' => $perPage]));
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

    /** As update_user_meta() leaves it: one row, and bcc-core's memo dropped. */
    private function setSwitch(int $userId, string $value): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s", $userId, self::SWITCH_KEY));
        $this->insert($wpdb->usermeta, ['user_id' => $userId, 'meta_key' => self::SWITCH_KEY, 'meta_value' => $value]);
        UserMetaRepository::forget($userId);
    }

    /** @param array<string, int|string> $row */
    private function insert(string $table, array $row): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($table, $row), $wpdb->last_error);
    }

    private function purge(): void
    {
        global $wpdb;
        $people = implode(',', self::PEOPLE);
        $posts  = implode(',', [...array_keys(self::PAGES), self::CAT_VALIDATORS, self::CAT_BUILDERS]);
        $wpdb->query("DELETE FROM {$wpdb->usermeta} WHERE user_id IN ({$people})");
        $wpdb->query("DELETE FROM {$wpdb->posts} WHERE ID IN ({$posts})");
        $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$posts})");
        $wpdb->query("DELETE FROM `{$wpdb->prefix}peepso_page_members` WHERE pm_page_id IN ({$posts})");
        $wpdb->query("DELETE FROM `{$wpdb->prefix}peepso_page_categories` WHERE pm_page_id IN ({$posts})");
    }
}
