<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\Services\SuggestionService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * "Watched by N you watch" over real rows, through bcc-core's own query: a
 * followee who hides their watchlist is out of the number, the samples and
 * the candidates. The follow table is this suite's own (its own prefix),
 * with PeepSo's columns and indexes.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(SuggestionService::class)]
final class SuggestionsFollowTheWatchlistSwitchIntegrationTest extends TestCase
{
    private const VIEWER = 987100;
    /** The viewer's followees. HIDES hides their watchlist, the others don't. */
    private const SHOWS_A = 987101;
    private const SHOWS_B = 987102;
    private const HIDES   = 987103;
    private const EVERYONE_WATCHES = 987111;
    private const HIDES_ALONE_WATCHES = 987112;

    private string $priorPrefix = '';

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $wpdb->query(
            "CREATE TABLE IF NOT EXISTS `{$wpdb->usermeta}` (
                umeta_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                meta_key VARCHAR(255) NULL DEFAULT NULL,
                meta_value LONGTEXT NULL,
                KEY user_id (user_id)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
        );
        $this->forgetSwitches();

        $this->priorPrefix = $wpdb->prefix;
        $wpdb->prefix      = 'bcc_sws_';
        $table             = $wpdb->prefix . 'peepso_user_followers';
        $wpdb->query("DROP TABLE IF EXISTS `{$table}`");
        self::assertNotFalse($wpdb->query(
            "CREATE TABLE `{$table}` (
                uf_id INT(11) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                uf_passive_user_id BIGINT(20) UNSIGNED NOT NULL,
                uf_active_user_id BIGINT(20) UNSIGNED NOT NULL,
                uf_follow TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
                INDEX uf_active (uf_active_user_id),
                INDEX uf_passive (uf_passive_user_id),
                INDEX uf_follow (uf_follow)
            ) ENGINE=InnoDB"
        ), $wpdb->last_error);
        foreach ([
            [self::VIEWER, self::SHOWS_A], [self::VIEWER, self::SHOWS_B], [self::VIEWER, self::HIDES],
            [self::SHOWS_A, self::EVERYONE_WATCHES], [self::HIDES, self::EVERYONE_WATCHES],
            [self::SHOWS_B, self::EVERYONE_WATCHES], [self::HIDES, self::HIDES_ALONE_WATCHES],
        ] as [$who, $whom]) {
            self::assertNotFalse($wpdb->insert($table, [
                'uf_active_user_id' => $who, 'uf_passive_user_id' => $whom, 'uf_follow' => 1,
            ]), $wpdb->last_error);
        }
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $wpdb->query("DROP TABLE IF EXISTS `{$wpdb->prefix}peepso_user_followers`");
        $wpdb->prefix = $this->priorPrefix;
        $this->forgetSwitches();
    }

    public function testControlEveryoneCountsWhileNobodyHides(): void
    {
        self::assertSame([
            self::HIDES_ALONE_WATCHES => ['count' => 1, 'sample_ids' => [self::HIDES]],
            self::EVERYONE_WATCHES    => ['count' => 3, 'sample_ids' => [self::SHOWS_B, self::HIDES, self::SHOWS_A]],
        ], $this->candidates());
    }

    public function testAHiddenWatchlistCountsForNothing(): void
    {
        $this->hide(self::HIDES);

        self::assertSame(
            [self::EVERYONE_WATCHES => ['count' => 2, 'sample_ids' => [self::SHOWS_B, self::SHOWS_A]]],
            $this->candidates()
        );
    }

    public function testAnUnreadableSwitchLeavesNobody(): void
    {
        $GLOBALS['wpdb']->failQueriesMatching = '/FROM\s+`?\w*usermeta`?\s/';

        self::assertSame([], $this->candidates());
        self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures);
    }

    /** @return array<int, array{count: int, sample_ids: list<int>}> */
    private function candidates(): array
    {
        /** @var array<int, array{count: int, sample_ids: list<int>}> $out */
        $out = (new \ReflectionMethod(SuggestionService::class, 'secondDegreeCandidates'))
            ->invoke(null, self::VIEWER, [self::HIDES, self::SHOWS_B, self::SHOWS_A]);

        return $out;
    }

    private function hide(int $userId): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->usermeta, [
            'user_id' => $userId, 'meta_key' => 'bcc_privacy_watching_hidden', 'meta_value' => '1',
        ]), $wpdb->last_error);
        UserMetaRepository::forget($userId);
    }

    private function forgetSwitches(): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->usermeta} WHERE user_id BETWEEN %d AND %d",
            self::VIEWER,
            self::HIDES_ALONE_WATCHES
        ));
    }
}
