<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Repositories\PeepSoQueryRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** The two reads behind PageOwnerResolver, on a real database. */
#[Group('integration')]
#[Group('mariadb')]
final class PageOwnerReadIntegrationTest extends TestCase
{
    private const PAGE  = 987101;
    private const TWICE = 987102;
    private const NONE  = 987103;

    private string $table = '';
    private bool $created = false;

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $this->table   = $wpdb->prefix . 'peepso_page_members';
        $this->created = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $this->table)) !== $this->table;
        if ($this->created) {
            self::assertNotFalse($wpdb->query(
                "CREATE TABLE `{$this->table}` (
                    pm_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    pm_user_id BIGINT UNSIGNED NOT NULL,
                    pm_page_id BIGINT UNSIGNED NOT NULL,
                    pm_user_status VARCHAR(20) NOT NULL
                )"
            ), $wpdb->last_error);
        }
        $this->clean();
        foreach ([[self::PAGE, 9, 'member_owner'], [self::PAGE, 4, 'member_owner'], [self::PAGE, 3, 'member'], [self::PAGE, 2, 'banned'],
            [self::TWICE, 7, 'member_owner'], [self::TWICE, 7, 'member_owner'], [self::NONE, 5, 'member_manager']] as [$page, $user, $status]) {
            self::assertNotFalse($wpdb->insert($this->table, ['pm_page_id' => $page, 'pm_user_id' => $user, 'pm_user_status' => $status]), $wpdb->last_error);
        }
        self::assertNotFalse($wpdb->insert($wpdb->posts, ['ID' => self::NONE, 'post_type' => 'peepso-page', 'post_author' => 5]), $wpdb->last_error);
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $this->clean();
        if ($this->created) {
            $wpdb->query("DROP TABLE `{$this->table}`");
        }
    }

    public function testOwnersAreTheDifferentPeopleWithAnOwnerRowOldestFirst(): void
    {
        self::assertSame(
            [self::PAGE => [9, 4], self::TWICE => [7]],
            PeepSoQueryRepository::ownersOrFail([self::PAGE, self::TWICE, self::NONE])
        );
        self::assertSame([self::NONE => 5], PeepSoQueryRepository::postAuthorsOrFail([self::NONE, 987199]));
    }

    public function testAReadThatFailedThrows(): void
    {
        global $wpdb;
        foreach ([
            '/FROM ' . $this->table . '/' => static fn (): array => PeepSoQueryRepository::ownersOrFail([self::PAGE]),
            '/FROM ' . $wpdb->posts . '/' => static fn (): array => PeepSoQueryRepository::postAuthorsOrFail([self::NONE]),
        ] as $fails => $read) {
            $wpdb->failQueriesMatching = $fails;
            try {
                $read();
                self::fail('it answered');
            } catch (RepositoryReadFailure) {
                $this->addToAssertionCount(1);
            } finally {
                $wpdb->clearFaultInjection();
            }
        }
    }

    private function clean(): void
    {
        global $wpdb;
        $wpdb->query("DELETE FROM `{$this->table}` WHERE pm_page_id BETWEEN 987100 AND 987199");
        $wpdb->query("DELETE FROM {$wpdb->posts} WHERE ID BETWEEN 987100 AND 987199");
    }
}
