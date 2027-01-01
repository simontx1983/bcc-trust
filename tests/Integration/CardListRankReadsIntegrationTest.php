<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\ServiceLocator;
use BCC\Trust\Core\Application\TrustReadService;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Services\AttestationException;
use BCC\Trust\Core\Services\CardViewService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoUsersTableFixture.php';

/**
 * The buttons of a list of page cards, on a real database: the viewer's rank
 * is read once per rule however long the list is, and a read that failed is
 * neither "no rank yet" nor an answer for the next request.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(CardViewService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CardListRankReadsIntegrationTest extends TestCase
{
    use PeepSoUsersTableFixture;

    private const NEW_MEMBER = 938501;
    private const APPRENTICE = 938502;

    private const APPRENTICE_HINT = 'Become an Apprentice to do this — post or comment, then keep it up for a day.';
    private const NOT_CHECKED     = 'Your standing could not be checked right now. Please try again.';

    protected function setUp(): void
    {
        require_once __DIR__ . '/member-ban-integration-stubs.php';
        if (!function_exists('get_post')) {
            // A page's author is its owner, as the resolver below answers.
            eval('function get_post($post = null) { return (object) ["ID" => (int) $post, "post_author" => (int) $post + 1000]; }');
        }
        global $wpdb;
        $wpdb->clearFaultInjection();
        $this->ensurePeepSoUsersTable();
        $this->newRequest();
        $this->purge();
        foreach ([self::NEW_MEMBER, self::APPRENTICE] as $id) {
            self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_users', ['usr_id' => $id, 'usr_role' => 'member']), $wpdb->last_error);
        }
        $now = gmdate('Y-m-d H:i:s');
        self::assertNotFalse($wpdb->insert(TableRegistry::rankState(), [
            'user_id' => self::APPRENTICE, 'rank_slug' => 'apprentice', 'apprentice_awarded_at' => $now, 'updated_at' => $now,
        ]), $wpdb->last_error);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
        $this->dropPeepSoUsersTable();
    }

    private function purge(): void
    {
        global $wpdb;
        $ids = self::NEW_MEMBER . ', ' . self::APPRENTICE;
        $wpdb->query("DELETE FROM {$wpdb->prefix}peepso_users WHERE usr_id IN ({$ids})");
        $wpdb->query('DELETE FROM ' . TableRegistry::rankState() . " WHERE user_id IN ({$ids})");
    }

    /** Nothing remembered: fresh services and an empty object cache. */
    private function newRequest(): void
    {
        $GLOBALS['bcc_itest_admins']        = [];
        $GLOBALS['__bcc_test_object_cache'] = [];
        (new \ReflectionProperty(Plugin::class, 'instance'))->setValue(null, null);
        (new \ReflectionProperty(ServiceLocator::class, 'cache'))->setValue(null, [
            'bcc.resolve.trust_read_service'  => new TrustReadService(new VoteRepository()),
            'bcc.resolve.page_owner_resolver' => new class implements \BCC\Core\Contracts\PageOwnerResolverInterface {
                public function getPageOwner(int $pageId): int
                {
                    return $pageId + 1000;
                }

                public function getPageForOwner(int $userId): int
                {
                    return 0;
                }
            },
        ]);
    }

    /**
     * The permissions of $count page cards, each with its own owner.
     *
     * @return list<array<string, array{allowed: bool, unlock_hint: string|null, reason_code: string|null}>>
     */
    private function cards(int $viewer, int $count): array
    {
        $service = Plugin::instance()->cardViewService();
        $method  = new \ReflectionMethod(CardViewService::class, 'resolvePagePermissions');
        $out     = [];
        for ($i = 1; $i <= $count; $i++) {
            $page  = 700000 + $i;
            $out[] = $method->invoke(
                $service,
                $viewer,
                false,
                ['allowed' => true, 'unlock_hint' => null, 'reason_code' => null],
                $page + 1000,
                'validator_card',
                $page
            );
        }

        return $out;
    }

    private function queriesFor(int $viewer, int $count): int
    {
        global $wpdb;
        // A page's owner is looked up once per page and process, a cost of its own: done before the count.
        $this->cards($viewer, 50);
        $this->newRequest();
        $this->cards($viewer, 0);
        $wpdb->resetQueryCount();
        $this->cards($viewer, $count);

        return $wpdb->queryCount;
    }

    public function testALongerListAsksNoMoreOfTheDatabase(): void
    {
        foreach ([self::NEW_MEMBER, self::APPRENTICE] as $viewer) {
            $one   = $this->queriesFor($viewer, 1);
            $fifty = $this->queriesFor($viewer, 50);
            self::assertGreaterThan(0, $one, 'control: the reads are counted');
            self::assertSame($one, $fifty);
        }
    }

    public function testANewMemberReadsTheReasonAndAnApprenticeMayAct(): void
    {
        $new = $this->cards(self::NEW_MEMBER, 1)[0];
        self::assertSame([false, self::APPRENTICE_HINT], [$new['can_vouch']['allowed'], $new['can_vouch']['unlock_hint']]);
        self::assertSame([false, self::APPRENTICE_HINT], [$new['can_stand_behind']['allowed'], $new['can_stand_behind']['unlock_hint']]);
        self::assertSame('feature_locked', $new['can_review']['reason_code']);

        $ranked = $this->cards(self::APPRENTICE, 1)[0];
        foreach (['can_vouch', 'can_stand_behind', 'can_review'] as $key) {
            self::assertTrue($ranked[$key]['allowed'], $key);
        }
    }

    public function testAFailedRankReadIsNotNoRankAndIsNotKept(): void
    {
        global $wpdb;
        $wpdb->failQueriesMatching = '/FROM\s+\S*' . preg_quote(TableRegistry::rankState(), '/') . '/';

        $card = $this->cards(self::APPRENTICE, 1)[0];
        self::assertGreaterThan(0, $wpdb->injectedFailures, 'control: the fault fired');
        foreach (['can_vouch', 'can_stand_behind', 'can_review'] as $key) {
            self::assertSame([false, self::NOT_CHECKED], [$card[$key]['allowed'], $card[$key]['unlock_hint']], $key);
        }
        try {
            Plugin::instance()->attestationService()->checkCastEligibility(self::APPRENTICE, 'user_profile', self::NEW_MEMBER, 'vouch');
            self::fail('a cast must not pass on an unread rank');
        } catch (AttestationException $e) {
            self::assertSame([AttestationException::CODE_UNAVAILABLE, 503], [$e->errorCode, $e->status]);
        }

        // Same request, the database is back: another card is right again.
        $wpdb->clearFaultInjection();
        $next = $this->cards(self::APPRENTICE, 2)[1];
        foreach (['can_vouch', 'can_stand_behind', 'can_review'] as $key) {
            self::assertTrue($next[$key]['allowed'], $key);
        }
    }
}
