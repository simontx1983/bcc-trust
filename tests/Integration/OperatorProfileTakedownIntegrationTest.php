<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\OperatorProfileRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Taking an operator's profile off the public pages, against the real tables:
 * a staff take-down and a suspension each leave out everything the operator
 * wrote, nothing saved is changed, and only the matching undo brings it back.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(OperatorProfileRepository::class)]
final class OperatorProfileTakedownIntegrationTest extends TestCase
{
    private const OPERATOR  = 9301;
    private const OTHER     = 9302;
    private const PAGE_ONE  = 9401;
    private const PAGE_TWO  = 9402;
    private const PAGE_ELSE = 9403;

    private OperatorProfileRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
        $this->repo = new OperatorProfileRepository();
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
        parent::tearDown();
    }

    private function purge(): void
    {
        global $wpdb;
        foreach ([TableRegistry::operatorProfiles(), TableRegistry::operatorProfileOverrides()] as $table) {
            self::assertNotFalse($wpdb->query('TRUNCATE TABLE `' . $table . '`'), $table);
        }
        $wpdb->query($wpdb->prepare(
            'DELETE FROM `' . TableRegistry::userInfo() . '` WHERE user_id IN (%d, %d)',
            self::OPERATOR,
            self::OTHER
        ));
    }

    private function seed(): void
    {
        self::assertTrue($this->repo->updateProfile(self::OPERATOR, [
            'brand_name' => 'Shared Brand',
            'bio'        => 'Shared bio.',
            'x_url'      => 'https://x.com/shared',
        ]));
        self::assertTrue($this->repo->updatePageOverrides(self::OPERATOR, self::PAGE_TWO, ['bio' => 'Page two bio.']));
        self::assertTrue($this->repo->setLogoAttachment(self::OPERATOR, 4242));
        self::assertTrue($this->repo->updateProfile(self::OTHER, ['brand_name' => 'Another Operator']));
    }

    private function suspend(int $userId, int $flag): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'INSERT INTO `' . TableRegistry::userInfo() . "` (user_id, user_login, user_email, display_name, is_suspended)
             VALUES (%d, 'op', 'op@example.invalid', 'Op', %d)
             ON DUPLICATE KEY UPDATE is_suspended = VALUES(is_suspended)",
            $userId,
            $flag
        ));
        self::assertSame('', (string) $wpdb->last_error);
    }

    /** @return array<int, array<string, mixed>> */
    private function public(): array
    {
        $operator = ['state' => ClaimRepository::OPERATOR_RESOLVED, 'user_id' => self::OPERATOR];

        return $this->repo->findPublicForResolvedPages([
            self::PAGE_ONE  => $operator,
            self::PAGE_TWO  => $operator,
            self::PAGE_ELSE => ['state' => ClaimRepository::OPERATOR_RESOLVED, 'user_id' => self::OTHER],
        ]);
    }

    public function testAStaffTakeDownHidesEveryPageAndTheUndoRestoresIt(): void
    {
        $this->seed();
        $before = $this->public();
        self::assertSame([self::PAGE_ONE, self::PAGE_TWO, self::PAGE_ELSE], array_keys($before));
        $saved = $this->repo->findProfileForUser(self::OPERATOR);
        self::assertNull($saved['hidden_at']);

        self::assertTrue($this->repo->hide(self::OPERATOR));

        self::assertSame([self::PAGE_ELSE], array_keys($this->public()), 'another operator stays');
        $hidden = $this->repo->findProfileForUser(self::OPERATOR);
        self::assertNotNull($hidden['hidden_at']);
        self::assertSame($saved, array_merge($hidden, ['hidden_at' => null]), 'nothing saved changed');

        self::assertTrue($this->repo->unhide(self::OPERATOR));
        self::assertSame($before, $this->public());
    }

    public function testNothingTheOperatorSavesLiftsTheTakeDown(): void
    {
        $this->seed();
        self::assertTrue($this->repo->hide(self::OPERATOR));

        self::assertTrue($this->repo->updateProfile(self::OPERATOR, ['bio' => 'Fixed bio.']));
        self::assertTrue($this->repo->updatePageOverrides(self::OPERATOR, self::PAGE_ONE, ['brand_name' => 'Fixed name']));
        self::assertTrue($this->repo->setLogoAttachment(self::OPERATOR, 4343));
        self::assertTrue($this->repo->setLogoAttachment(self::OPERATOR, null));
        self::assertTrue($this->repo->deletePageOverrides(self::PAGE_TWO));

        self::assertSame([self::PAGE_ELSE], array_keys($this->public()));

        self::assertTrue($this->repo->unhide(self::OPERATOR));
        $after = $this->public();
        self::assertSame('Fixed bio.', $after[self::PAGE_TWO]['bio'], 'what is saved now is what shows');
        self::assertSame('Fixed name', $after[self::PAGE_ONE]['brand_name']);
    }

    public function testHidingTwiceKeepsTheFirstTime(): void
    {
        $this->seed();
        self::assertTrue($this->repo->hide(self::OPERATOR));
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'UPDATE `' . TableRegistry::operatorProfiles() . "` SET hidden_at = '2026-01-02 03:04:05' WHERE user_id = %d",
            self::OPERATOR
        ));

        self::assertTrue($this->repo->hide(self::OPERATOR));

        self::assertSame('2026-01-02 03:04:05', $this->repo->findProfileForUser(self::OPERATOR)['hidden_at']);
    }

    public function testAnOperatorWithPageOverridesOnlyCanBeHiddenAndRestored(): void
    {
        self::assertTrue($this->repo->updatePageOverrides(self::OPERATOR, self::PAGE_ONE, ['bio' => 'Page only.']));
        self::assertArrayHasKey(self::PAGE_ONE, $this->public());

        self::assertTrue($this->repo->hide(self::OPERATOR));
        self::assertSame([], $this->public());

        self::assertTrue($this->repo->unhide(self::OPERATOR));
        self::assertSame('Page only.', $this->public()[self::PAGE_ONE]['bio']);
        self::assertSame([self::PAGE_ONE], array_keys($this->public()), 'the empty row left behind shows nowhere');
    }

    public function testATableThatCannotBeProbedShowsNoProfile(): void
    {
        $this->seed();
        self::assertTrue($this->repo->hide(self::OPERATOR));
        $table = TableRegistry::operatorProfiles();
        (new \ReflectionProperty(TableRegistry::class, 'existsMemo'))->setValue(null, []);
        wp_cache_delete('exists_' . $table, (string) (new \ReflectionClassConstant(TableRegistry::class, 'EXISTS_CACHE_GROUP'))->getValue());
        $GLOBALS['wpdb']->failQueriesMatching = '/^SHOW TABLES LIKE .*operator_profiles\'/';

        self::assertSame([], $this->public());
    }

    public function testASuspendedOperatorIsLeftOutUntilTheSuspensionEnds(): void
    {
        $this->seed();
        $before = $this->public();

        $this->suspend(self::OPERATOR, 1);
        self::assertSame([self::PAGE_ELSE], array_keys($this->public()));
        self::assertTrue($this->repo->unhide(self::OPERATOR));
        self::assertSame([self::PAGE_ELSE], array_keys($this->public()), 'the staff undo does not lift a suspension');

        $this->suspend(self::OPERATOR, 0);
        self::assertSame($before, $this->public());
    }

    public function testAReadThatFailsShowsNoProfileAtAll(): void
    {
        $this->seed();

        $GLOBALS['wpdb']->failQueriesMatching = '/is_suspended = 1/';
        self::assertSame([], $this->public());

        $GLOBALS['wpdb']->failQueriesMatching = '/bcc_operator_profiles\b/';
        self::assertSame([], $this->public(), 'page overrides must not show when the take-down cannot be read');
    }

    /** The shared value would bring back what the operator took off that page. */
    public function testPageOverridesThatCannotBeReadShowNoProfile(): void
    {
        $this->seed();
        self::assertTrue($this->repo->updatePageOverrides(self::OPERATOR, self::PAGE_ONE, ['x_url' => '']));

        $GLOBALS['wpdb']->failQueriesMatching = '/FROM \S*operator_profile_overrides\b/';
        self::assertSame([], $this->public());
        self::assertSame(1, $GLOBALS['wpdb']->injectedFailures);
        $GLOBALS['wpdb']->clearFaultInjection();

        $table = TableRegistry::operatorProfileOverrides();
        (new \ReflectionProperty(TableRegistry::class, 'existsMemo'))->setValue(null, []);
        wp_cache_delete('exists_' . $table, (string) (new \ReflectionClassConstant(TableRegistry::class, 'EXISTS_CACHE_GROUP'))->getValue());
        $GLOBALS['wpdb']->failQueriesMatching = '/^SHOW TABLES LIKE .*operator_profile_overrides\'/';
        self::assertSame([], $this->public());
        $GLOBALS['wpdb']->clearFaultInjection();

        self::assertSame('', $this->public()[self::PAGE_ONE]['x_url']);
    }

    /** The operator's own form and staff: a failed read is not "nothing saved". */
    public function testTheOwnersReadsSayWhenTheyFail(): void
    {
        $this->seed();
        $reads = [
            'profile'   => fn (): ?array => $this->repo->findProfileForUser(self::OPERATOR),
            'overrides' => fn (): array => $this->repo->findOverridesForUser(self::OPERATOR, [self::PAGE_TWO]),
        ];
        $forgetTables = static function (): void {
            $group = (string) (new \ReflectionClassConstant(TableRegistry::class, 'EXISTS_CACHE_GROUP'))->getValue();
            (new \ReflectionProperty(TableRegistry::class, 'existsMemo'))->setValue(null, []);
            foreach ([TableRegistry::operatorProfiles(), TableRegistry::operatorProfileOverrides()] as $table) {
                wp_cache_delete('exists_' . $table, $group);
            }
        };

        foreach ($reads as $what => $read) {
            foreach (['/FROM \S*operator_profile/', '/^SHOW TABLES LIKE .*operator_profile/'] as $failing) {
                $forgetTables();
                $GLOBALS['wpdb']->failQueriesMatching = $failing;
                try {
                    $read();
                    self::fail("{$what}: {$failing} passed for an answer");
                } catch (RepositoryReadFailure) {
                    self::assertSame(1, $GLOBALS['wpdb']->injectedFailures, $what);
                }
                $GLOBALS['wpdb']->clearFaultInjection();
            }
            self::assertNotEmpty($read(), $what . ': there again');
        }
    }

    public function testABadUserIdChangesNothing(): void
    {
        self::assertFalse($this->repo->hide(0));
        self::assertFalse($this->repo->unhide(0));
    }
}
