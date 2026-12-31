<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Services\MemberErasureSteps;
use BCC\Trust\Core\Services\UserLifecycleService;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Onchain\Repositories\OperatorProfileRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * An operator profile is deleted with its account: the shared row, the rows of
 * single pages and the logo, on a real database. A logo that something else
 * shows, or that isn't the member's own, stays.
 *
 * Doubled: WordPress's own functions, which work on the real rows.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(UserLifecycleService::class)]
#[CoversClass(OperatorProfileRepository::class)]
final class DeletedMemberOperatorProfileIntegrationTest extends TestCase
{
    private const ALICE = 988101;
    private const BOB   = 988102;
    private const PAGES = [988201, 988202, 988203];

    private OperatorProfileRepository $repository;
    /** @var list<int> */
    private array $postIds = [];

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/article-text-pictures-stubs.php';
        $GLOBALS['__bcc_deleted_attachments'] = [];
        $this->buildTables();
        $this->removeRows();
        $this->repository = new OperatorProfileRepository();
        Logger::reset();
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $this->removeRows();
    }

    public function testTheProfileThePageTextsAndTheLogoGoAndNobodyElses(): void
    {
        $alice = $this->logoOf(self::ALICE);
        $bob   = $this->logoOf(self::BOB);
        self::assertTrue($this->repository->updateProfile(self::ALICE, ['bio' => 'Hers', 'website_url' => 'https://a.example.test']));
        self::assertTrue($this->repository->updatePageOverrides(self::ALICE, self::PAGES[0], ['bio' => 'One page']));
        self::assertTrue($this->repository->updatePageOverrides(self::ALICE, self::PAGES[1], ['bio' => 'Another page']));
        self::assertTrue($this->repository->updatePageOverrides(self::BOB, self::PAGES[2], ['bio' => 'His']));

        self::deleteProfileOf(self::ALICE);

        self::assertSame([self::BOB], self::users(TableRegistry::operatorProfiles()));
        self::assertSame([self::BOB], self::users(TableRegistry::operatorProfileOverrides()));
        self::assertSame([$alice], $GLOBALS['__bcc_deleted_attachments']);
        self::assertNotSame($alice, $bob);
        self::assertSame([], self::warnings());
    }

    public function testAMemberWithPageTextsOnlyLosesThemToo(): void
    {
        self::assertTrue($this->repository->updatePageOverrides(self::ALICE, self::PAGES[0], ['bio' => 'One page']));

        self::deleteProfileOf(self::ALICE);

        self::assertSame([], self::users(TableRegistry::operatorProfileOverrides()));
        self::assertSame([], self::warnings());
    }

    public function testAMemberWithoutAProfileIsNothingToReport(): void
    {
        self::assertTrue(self::deleteProfileOf(self::ALICE));

        self::assertSame([], $GLOBALS['__bcc_deleted_attachments']);
        self::assertSame([], self::warnings());
    }

    public function testALogoThatAPageStillShowsStays(): void
    {
        $logo = $this->logoOf(self::ALICE);
        \set_post_thumbnail($this->post('peepso-page', self::BOB), $logo);

        self::deleteProfileOf(self::ALICE);

        self::assertSame([], self::users(TableRegistry::operatorProfiles()));
        self::assertSame([], $GLOBALS['__bcc_deleted_attachments']);
    }

    public function testSomebodyElsesPictureStays(): void
    {
        self::assertTrue($this->repository->setLogoAttachment(self::ALICE, $this->picture(self::BOB)));

        self::deleteProfileOf(self::ALICE);

        self::assertSame([], self::users(TableRegistry::operatorProfiles()));
        self::assertSame([], $GLOBALS['__bcc_deleted_attachments']);
    }

    /** @return iterable<string, array{string, int, int}> the statement that fails, then profiles and page texts left */
    public static function statements(): iterable
    {
        yield 'the read of the logo'        => ['/^SELECT logo_attachment_id/', 0, 0];
        yield 'the delete of the profile'   => ['/^DELETE FROM `?\w*operator_profiles\b/', 1, 0];
        yield 'the delete of the page text' => ['/^DELETE FROM `?\w*operator_profile_overrides\b/', 0, 1];
    }

    #[DataProvider('statements')]
    public function testAFailureIsLoggedAndDoesNotKeepTheRest(string $statement, int $profiles, int $overrides): void
    {
        global $wpdb;
        $this->logoOf(self::ALICE);
        self::assertTrue($this->repository->updatePageOverrides(self::ALICE, self::PAGES[0], ['bio' => 'One page']));
        $wpdb->failQueriesMatching = $statement;

        self::assertFalse(self::deleteProfileOf(self::ALICE), 'so the deletion tries it again');

        self::assertSame(1, $wpdb->injectedFailures);
        $wpdb->clearFaultInjection();
        self::assertCount($profiles, self::users(TableRegistry::operatorProfiles()));
        self::assertCount($overrides, self::users(TableRegistry::operatorProfileOverrides()));
        self::assertSame(["[bcc-trust] a deleted member's operator profile was not completely removed"], self::warnings());
        self::assertStringNotContainsString((string) self::ALICE, (string) json_encode(self::warnings()));
    }

    public function testAMissingTableIsReportedAndNeverThrown(): void
    {
        global $wpdb;
        $table = TableRegistry::operatorProfiles();
        self::assertTrue($this->repository->updatePageOverrides(self::ALICE, self::PAGES[0], ['bio' => 'One page']));
        self::assertNotFalse($wpdb->query("RENAME TABLE `{$table}` TO `{$table}_away`"), $wpdb->last_error);
        try {
            self::deleteProfileOf(self::ALICE);
        } finally {
            self::assertNotFalse($wpdb->query("RENAME TABLE `{$table}_away` TO `{$table}`"), $wpdb->last_error);
        }

        self::assertSame([], self::users(TableRegistry::operatorProfileOverrides()));
        self::assertCount(1, self::warnings());
    }

    public function testNumberZeroIsNobody(): void
    {
        $this->logoOf(self::ALICE);

        self::assertSame(['complete' => false, 'logo_attachment_id' => null], $this->repository->deleteForUser(0));

        self::assertSame([self::ALICE], self::users(TableRegistry::operatorProfiles()));
    }

    /** Wiring: after the claims, because only somebody with a claim can save a profile. */
    public function testTheAccountsDeletionRunsItAfterTheClaimsEnded(): void
    {
        $steps    = MemberErasureSteps::all();
        $claims   = array_search('wallets', $steps, true);
        $operator = array_search('operator', $steps, true);

        self::assertIsInt($claims);
        self::assertIsInt($operator);
        self::assertGreaterThan($claims, $operator);
        self::assertContains('operator', MemberErasureSteps::WHILE_IT_EXISTS, 'the logo is still theirs');
    }

    private static function deleteProfileOf(int $userId): bool
    {
        return (new \ReflectionClass(UserLifecycleService::class))->newInstanceWithoutConstructor()->deleteOperatorProfileOf($userId);
    }

    private function logoOf(int $userId): int
    {
        $logo = $this->picture($userId);
        self::assertTrue($this->repository->setLogoAttachment($userId, $logo));

        return $logo;
    }

    /** As the logo upload stores it: a `cover-` name, no parent post. */
    private function picture(int $author): int
    {
        $id   = $this->post('attachment', $author);
        $name = 'cover-' . substr(hash('sha256', (string) $id), 0, 16) . '.png';
        \update_post_meta($id, '_wp_attached_file', '2026/12/' . $name);

        return $id;
    }

    private function post(string $type, int $author): int
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->posts, [
            'post_type'    => $type,
            'post_status'  => $type === 'attachment' ? 'inherit' : 'publish',
            'post_author'  => $author,
            'post_title'   => 'A title',
            'post_content' => '',
            'post_excerpt' => '',
        ]), $wpdb->last_error);

        return $this->postIds[] = (int) $wpdb->insert_id;
    }

    /** @return list<int> */
    private static function users(string $table): array
    {
        global $wpdb;

        return array_values(array_map('intval', $wpdb->get_col(
            "SELECT user_id FROM {$table} WHERE user_id IN (" . self::ALICE . ',' . self::BOB . ') ORDER BY user_id'
        )));
    }

    /** @return list<string> */
    private static function warnings(): array
    {
        return array_values(array_column(
            array_filter(Logger::$lines, static fn (array $line): bool => $line['level'] === 'warning'),
            'message'
        ));
    }

    private function removeRows(): void
    {
        global $wpdb;
        $posts = implode(',', array_merge([0], $this->postIds));
        foreach ([
            'DELETE FROM ' . TableRegistry::operatorProfiles() . ' WHERE user_id IN (' . self::ALICE . ',' . self::BOB . ')',
            'DELETE FROM ' . TableRegistry::operatorProfileOverrides() . ' WHERE page_id IN (' . implode(',', self::PAGES) . ')',
            "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$posts})",
            "DELETE FROM {$wpdb->posts} WHERE ID IN ({$posts})",
        ] as $statement) {
            self::assertNotFalse($wpdb->query($statement), $wpdb->last_error);
        }
    }

    /** What the check for other uses of a picture reads, beyond the shared schema. */
    private function buildTables(): void
    {
        global $wpdb;
        $existing = $wpdb->get_col($wpdb->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            $wpdb->posts
        ));
        foreach ([
            'post_excerpt'  => 'TEXT NULL',
            'post_parent'   => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
            'post_date_gmt' => "DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'",
        ] as $column => $definition) {
            if (!in_array($column, $existing, true)) {
                self::assertNotFalse($wpdb->query("ALTER TABLE {$wpdb->posts} ADD COLUMN {$column} {$definition}"), $wpdb->last_error);
            }
        }
        if (!defined('DB_NAME')) {
            define('DB_NAME', (string) $wpdb->get_var('SELECT DATABASE()'));
        }
        $disputes = DisputeRepository::disputes_table();
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $disputes)) !== $disputes) {
            DisputeRepository::install();
        }
    }
}
