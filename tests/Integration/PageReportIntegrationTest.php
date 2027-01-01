<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Support\UrgentReportReasons;
use BCC\Trust\Disputes\Admin\ReportListTable;
use BCC\Trust\Disputes\Controllers\DisputeController;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Disputes\Repositories\UserReportRepository;
use BCC\Trust\Disputes\Services\DisputeNotificationService;
use BCC\Trust\Disputes\Services\ReportedPage;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\OperatorProfileRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Reporting the operator of a validator page by the page's id, on real
 * tables: the real route, services, repositories and SQL. Doubled are only
 * the session, users and mail.
 *
 * ⚠⚠ No answer may say who runs the page: every reason why nobody can be
 * reported there gives the same one, and a report from the page and one from
 * the same member's profile never count together.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(DisputeController::class)]
#[CoversClass(DisputeNotificationService::class)]
#[CoversClass(ReportedPage::class)]
#[CoversClass(UserReportRepository::class)]
final class PageReportIntegrationTest extends TestCase
{
    private const VIEWER   = 963001;
    private const OPERATOR = 963002;
    private const OTHER    = 963003;

    private const PAGE     = 963101;
    private const PAGE_TWO = 963102; // the same operator's

    private const NOT_REPORTABLE = "This page can't be reported right now.";

    private int $chainId = 0;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/attestor-visibility-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/page-report-stubs.php';
        $wpdb = $GLOBALS['wpdb'];
        if (!defined('DB_NAME')) {
            define('DB_NAME', (string) $wpdb->get_var('SELECT DATABASE()'));
        }
        if (!defined('BCC_DISPUTES_MIN_DETAIL_LENGTH')) {
            define('BCC_DISPUTES_MIN_DETAIL_LENGTH', 10);
        }
        $GLOBALS['bcc_scheduled'] = [];
        $GLOBALS['__bcc_sent']    = [];
        $GLOBALS['__bcc_pg']      = ['viewer' => self::VIEWER, 'users' => [], 'meta' => [], 'profile_acc' => []];
        foreach ([self::VIEWER, self::OPERATOR, self::OTHER] as $id) {
            $GLOBALS['__bcc_pg']['users'][$id] = ['login' => "u{$id}", 'handle' => "h{$id}", 'name' => "Name {$id}"];
        }
        $GLOBALS['__bcc_test_caps']         = [];
        $GLOBALS['__bcc_test_object_cache'] = [];
        $wpdb->clearFaultInjection();

        DisputeRepository::install();
        $columns = $wpdb->get_col("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$wpdb->posts}'");
        if (!in_array('post_author', $columns, true)) {
            self::assertNotFalse($wpdb->query("ALTER TABLE {$wpdb->posts} ADD COLUMN post_author BIGINT UNSIGNED NOT NULL DEFAULT 0"), $wpdb->last_error);
        }
        self::assertNotFalse($wpdb->query(
            "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}peepso_page_members` (
                pm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, pm_user_id BIGINT UNSIGNED NOT NULL,
                pm_page_id BIGINT UNSIGNED NOT NULL, pm_user_status VARCHAR(32) NOT NULL DEFAULT 'member', PRIMARY KEY (pm_id)
            )"
        ), $wpdb->last_error);
        $this->purge();

        $this->chainId = (int) $wpdb->get_var('SELECT id FROM `' . ChainRepository::table() . "` WHERE chain_type = 'cosmos' ORDER BY id ASC LIMIT 1");
        self::assertGreaterThan(0, $this->chainId, 'the bootstrap must seed a Cosmos chain');

        $this->page(self::PAGE);
        $this->page(self::PAGE_TWO);
        $this->operates(self::OPERATOR, self::PAGE);
        $this->operates(self::OPERATOR, self::PAGE_TWO);
        $this->profile(['bio' => 'Words of the operator.']);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
        unset($GLOBALS['__bcc_pg'], $GLOBALS['__bcc_test_caps'], $GLOBALS['__bcc_sent'], $GLOBALS['__bcc_test_options']['admin_email']);
    }

    // ── a report from the page ───────────────────────────────────────────

    public function testAReportFromThePageIsAboutItsOperatorAndTheAnswerDoesNotSayWho(): void
    {
        $answer = $this->report(['page_id' => self::PAGE]);

        self::assertSame(200, $answer->get_status(), (string) json_encode($answer->get_data()));
        self::assertSame([[self::OPERATOR, self::VIEWER, self::PAGE, 'spam', 'open']], $this->stored());
        self::assertStringNotContainsString((string) self::OPERATOR, (string) json_encode($answer->get_data()));
    }

    /** @return array<string, array{array<string, string>}> */
    public static function anythingInTheBox(): array
    {
        return [
            'words'    => [['bio' => 'Words']],
            'website'  => [['website_url' => 'https://op.example.test/']],
            'x'        => [['x_url' => 'https://x.com/op']],
            'discord'  => [['discord_url' => 'https://discord.gg/op']],
            'telegram' => [['telegram_url' => 'https://t.me/anvil']],
            'youtube'  => [['youtube_url' => 'https://www.youtube.com/@op']],
            'own link' => [['links' => '[{"label":"Docs","url":"https://op.example.test/docs"}]']],
        ];
    }

    /** @param array<string, string> $fields */
    #[DataProvider('anythingInTheBox')]
    public function testOneThingInTheBoxIsEnough(array $fields): void
    {
        $this->profile($fields);

        self::assertSame(self::OPERATOR, ReportedPage::operatorShownTo(self::PAGE, self::VIEWER));
    }

    public function testEachPlaceCountsForItself(): void
    {
        foreach ([['page_id' => self::PAGE], ['reported_user_id' => self::OPERATOR], ['page_id' => self::PAGE_TWO]] as $target) {
            self::assertSame(200, $this->report($target)->get_status(), (string) json_encode($target));
        }
        self::assertSame([self::PAGE, 0, self::PAGE_TWO], array_column($this->stored(), 2));

        $this->refused(['page_id' => self::PAGE], 'already_reported', 409, 'You have already submitted an active report against this page.');
        $this->refused(['reported_user_id' => self::OPERATOR], 'already_reported', 409, 'You have already submitted an active report against this user.');
        self::assertCount(3, $this->stored());
        self::assertNull(UserReportRepository::createReport(self::OPERATOR, self::VIEWER, 'spam', '', self::PAGE), 'nor past the route');
    }

    public function testTenOpenReportsFillOnlyTheirOwnPlace(): void
    {
        $this->openReports(10, self::PAGE);
        $this->refused(['page_id' => self::PAGE], 'target_report_limit', 429, 'This page already has reports pending review.');
        self::assertNull(UserReportRepository::createReport(self::OPERATOR, self::VIEWER, 'spam', '', self::PAGE), 'nor past the route');
        self::assertSame(200, $this->report(['reported_user_id' => self::OPERATOR])->get_status());

        $this->openReports(9, 0);
        $this->refused(['reported_user_id' => self::OPERATOR], 'already_reported', 409);
        $GLOBALS['__bcc_pg']['viewer'] = self::OTHER;
        $this->refused(['reported_user_id' => self::OPERATOR], 'target_report_limit', 429, 'This user already has reports pending review.');
        self::assertSame(200, $this->report(['page_id' => self::PAGE_TWO])->get_status());
    }

    public function testTheLimitsPerReporterGoOverEveryPlace(): void
    {
        self::assertSame(200, $this->report(['page_id' => self::PAGE])->get_status());
        self::assertSame('rate_limited', $this->code($this->report(['page_id' => self::PAGE_TWO], forget: false)));

        foreach ([963911, 963912] as $page) {
            $this->insert(UserReportRepository::user_reports_table(), ['reported_id' => 963910, 'reporter_id' => self::VIEWER, 'page_id' => $page, 'reason_key' => 'spam', 'created_at' => gmdate('Y-m-d H:i:s')]);
        }
        foreach ([963913, 963914] as $member) {
            $this->insert(UserReportRepository::user_reports_table(), ['reported_id' => $member, 'reporter_id' => self::VIEWER, 'reason_key' => 'spam', 'created_at' => gmdate('Y-m-d H:i:s')]);
        }
        $this->refused(['page_id' => self::PAGE_TWO], 'report_limit_reached', 429);
    }

    /** The guard that reads this names the reporter to the member. */
    public function testAReportFromAPageIsNoReasonToRefuseTheOperatorsReview(): void
    {
        $since = gmdate('Y-m-d H:i:s', time() - 86400);
        $this->report(['page_id' => self::PAGE]);
        self::assertFalse(UserReportRepository::existsRecentReportBetween(self::VIEWER, self::OPERATOR, $since));

        $this->report(['reported_user_id' => self::OPERATOR]);
        self::assertTrue(UserReportRepository::existsRecentReportBetween(self::VIEWER, self::OPERATOR, $since));
    }

    public function testTheLogNamesTheReportAndNobody(): void
    {
        \BCC\Core\Log\Logger::reset();
        $this->report(['page_id' => self::PAGE]);

        $audit = array_values(array_filter(\BCC\Core\Log\Logger::$lines, static fn (array $line): bool => $line['level'] === 'audit'));
        self::assertSame([['level' => 'audit', 'message' => 'user_reported', 'context' => ['report_id' => 1]]], $audit);
    }

    // ── nobody to report there ───────────────────────────────────────────

    /** @return array<string, array{string}> */
    public static function nobodyToReport(): array
    {
        $cases = [
            'no such page', 'a draft', 'a secret page', 'not a validator page', 'nobody claimed it', 'two operators', 'their own page',
            'hidden by staff', 'suspended', 'the page belongs to somebody else', 'only a name and a logo', 'only an address the card leaves out', 'nothing written',
            'account gone', 'pages unreadable', 'privacy unreadable', 'claims unreadable', 'profile unreadable',
        ];

        return array_combine($cases, array_map(static fn (string $case): array => [$case], $cases));
    }

    #[DataProvider('nobodyToReport')]
    public function testEveryReasonWhyNobodyCanBeReportedGivesTheSameAnswer(string $case): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $page = self::PAGE;
        match ($case) {
            'no such page'         => $page = 963199,
            'a draft'              => $wpdb->update($wpdb->posts, ['post_status' => 'draft'], ['ID' => $page]),
            'a secret page'        => $this->insert($wpdb->postmeta, ['post_id' => $page, 'meta_key' => 'peepso_page_privacy', 'meta_value' => '2']),
            'not a validator page' => $wpdb->update($wpdb->postmeta, ['meta_value' => 'nft'], ['post_id' => $page, 'meta_key' => '_bcc_page_type']),
            'nobody claimed it'    => $wpdb->query('DELETE FROM `' . $wpdb->prefix . 'bcc_onchain_claims`'),
            'two operators'        => $this->operates(self::OTHER, $page),
            'their own page'       => $GLOBALS['__bcc_pg']['viewer'] = self::OPERATOR,
            'hidden by staff'      => self::assertTrue((new OperatorProfileRepository())->hide(self::OPERATOR)),
            'suspended'            => $this->insert(TableRegistry::userInfo(), ['user_id' => self::OPERATOR, 'user_login' => 'op', 'user_email' => 'op@example.invalid', 'display_name' => 'Op', 'is_suspended' => 1]),
            'the page belongs to somebody else' => $wpdb->update($wpdb->posts, ['post_author' => self::OTHER], ['ID' => $page]),
            'only a name and a logo' => [$this->profile(['brand_name' => 'Brand']), (new OperatorProfileRepository())->setLogoAttachment(self::OPERATOR, 4242)],
            'only an address the card leaves out' => $this->profile(['x_url' => 'https://elsewhere.example.test/op']),
            'nothing written'      => $this->profile([]),
            'account gone'         => $GLOBALS['__bcc_pg']['users'] = [],
            'pages unreadable'     => $wpdb->failQueriesMatching = '/AS page_type/',
            'privacy unreadable'   => $wpdb->failQueriesMatching = '/peepso_page_privacy/',
            'claims unreadable'    => $wpdb->failQueriesMatching = '/bcc_onchain_claims/',
            'profile unreadable'   => $wpdb->failQueriesMatching = '/FROM \S*operator_profiles\b/',
        };
        $fault = $wpdb->failQueriesMatching !== null;

        $this->refused(['page_id' => $page], 'page_not_reportable', 409, self::NOT_REPORTABLE);

        self::assertSame($fault, $wpdb->injectedFailures > 0);
        $wpdb->clearFaultInjection();
        self::assertSame([], $this->stored());
        self::assertSame([], $GLOBALS['bcc_scheduled']);
    }

    public function testAPageTheViewerBelongsToCanBeReported(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $this->insert($wpdb->postmeta, ['post_id' => self::PAGE, 'meta_key' => 'peepso_page_privacy', 'meta_value' => '2']);
        $this->insert($wpdb->prefix . 'peepso_page_members', ['pm_user_id' => self::VIEWER, 'pm_page_id' => self::PAGE, 'pm_user_status' => 'member']);

        self::assertSame(200, $this->report(['page_id' => self::PAGE])->get_status());
    }

    public function testExactlyOneTargetIsNamed(): void
    {
        $this->refused([], 'invalid_target', 400);
        $this->refused(['page_id' => self::PAGE, 'reported_user_id' => self::OPERATOR], 'invalid_target', 400);
        self::assertSame([], $this->stored());
    }

    // ── what staff see ───────────────────────────────────────────────────

    public function testStaffReadWhichPageAReportCameFrom(): void
    {
        $this->report(['page_id' => self::PAGE]);
        $this->report(['reported_user_id' => self::OPERATOR]);
        $this->insert(UserReportRepository::user_reports_table(), ['reported_id' => self::OPERATOR, 'reporter_id' => self::OTHER, 'page_id' => 963199, 'reason_key' => 'spam', 'created_at' => '2026-01-01 00:00:00']);

        $table = new ReportListTable();
        $table->prepare_items();
        $cells = array_map(static fn ($row): string => (string) $table->column_default($row, 'reported_name'), $table->items);

        self::assertCount(3, $cells); // newest first
        self::assertStringNotContainsString('From the validator page', $cells[1]);
        self::assertStringContainsString('From the validator page <a href="https://site.example.test/v/page-963101">Moniker &lt;b&gt;</a>', $cells[2]);
        self::assertStringContainsString('From the validator page #963199<', $cells[0], 'a page that is gone keeps its number');
    }

    public function testAPageWithoutAValidatorRowIsNamedByItsTitleAndAFailedReadByItsNumber(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->query('DELETE FROM `' . $wpdb->prefix . 'bcc_onchain_validators`');
        self::assertSame('Page 963101', ReportedPage::forStaff([self::PAGE])[self::PAGE]['name']);

        $wpdb->failQueriesMatching = '/AS page_type/';
        self::assertSame([self::PAGE => ['name' => '#963101', 'url' => null]], ReportedPage::forStaff([self::PAGE]));
    }

    public function testTheListReadsItsPagesInAFixedNumberOfReads(): void
    {
        $reads = static function (array $pages): int {
            $GLOBALS['__bcc_test_object_cache'] = [];
            $GLOBALS['wpdb']->resetQueryCount();
            ReportedPage::forStaff($pages);
            return $GLOBALS['wpdb']->queryCount;
        };

        self::assertSame(0, $reads([]));
        self::assertSame($reads([self::PAGE]), $reads([self::PAGE, self::PAGE_TWO]));
    }

    public function testTheMailsSayNeitherWhoNorWhatWasWritten(): void
    {
        $GLOBALS['__bcc_test_options']['admin_email'] = 'staff@example.test';
        $this->report(['page_id' => self::PAGE, 'reason_detail' => 'What I saw there.']);
        $this->report(['reported_user_id' => self::OPERATOR, 'reason_detail' => 'What I saw there.']);

        $jobs = $GLOBALS['bcc_scheduled'];
        self::assertSame(
            ['bcc_disputes_email_reported_user', 'bcc_disputes_email_admin_report', 'bcc_disputes_email_reported_user', 'bcc_disputes_email_admin_report'],
            array_column($jobs, 'hook')
        );
        self::assertSame([1], $jobs[1]['args'], "only the report's number waits in the queue");
        DisputeNotificationService::emailReportedUser($jobs[0]['args'][0], get_userdata(self::OPERATOR));
        DisputeNotificationService::emailAdminReport(1);
        DisputeNotificationService::emailReportedUser($jobs[2]['args'][0], get_userdata(self::OPERATOR));
        DisputeNotificationService::emailAdminReport(2);
        DisputeNotificationService::emailAdminReport(2);

        $text = "A member has reported another member.\n\nReason: Spam or unsolicited content\nReported from: %s\n\n"
            . "Read the report and decide:\nhttps://example.test/wp-admin/admin.php?page=bcc-reports&report_status=open\n";
        [$member, $staff, $again, $profile] = $GLOBALS['__bcc_sent'];
        self::assertCount(4, $GLOBALS['__bcc_sent'], 'the second try for the same report sends nothing');
        self::assertSame(['to' => 'staff@example.test', 'subject' => '[BCC] Report #1 about a member', 'body' => sprintf($text, 'a validator page')], $staff);
        self::assertSame(['to' => 'staff@example.test', 'subject' => '[BCC] Report #2 about a member', 'body' => sprintf($text, 'a profile')], $profile);
        self::assertSame($again, $member, 'the reported member is not told where it came from');
    }

    /** Staff decide first: for these reasons only they get a mail, from a page and from a profile. */
    public function testTheReportedMemberGetsNoMailForAReasonStaffMustSeeFirst(): void
    {
        $GLOBALS['__bcc_test_options']['admin_email'] = 'staff@example.test';
        foreach (UrgentReportReasons::STAFF_FIRST as $i => $reason) {
            $GLOBALS['bcc_scheduled'] = [];
            $GLOBALS['wpdb']->query('DELETE FROM `' . UserReportRepository::user_reports_table() . '`');
            $answer = $this->report($i === 0 ? ['page_id' => self::PAGE] : ['reported_user_id' => self::OPERATOR], true, $reason);

            self::assertSame(200, $answer->get_status(), $reason);
            self::assertSame(['bcc_disputes_email_admin_report'], array_column($GLOBALS['bcc_scheduled'], 'hook'), $reason);
            self::assertSame($reason, $this->stored()[0][3]);
            DisputeNotificationService::emailAdminReport($GLOBALS['bcc_scheduled'][0]['args'][0]);
        }
        self::assertSame(
            ['Reason: May be under 18', 'Reason: Intimate picture', 'Reason: Child abuse material'],
            array_map(static fn (array $mail): string => explode("\n", $mail['body'])[2], $GLOBALS['__bcc_sent'])
        );
        self::assertMatchesRegularExpression('/^\[BCC\] Urgent: report #\d+ about a member$/', $GLOBALS['__bcc_sent'][0]['subject']);
    }

    /** For a reason staff must see first neither the reporter's own open report nor ten others stand in the way; for the rest they do. */
    public function testAReasonStaffMustSeeFirstGetsPastOpenReports(): void
    {
        $this->openReports(10, self::PAGE);
        $page = ['page_id' => self::PAGE];
        $this->refused($page, 'target_report_limit', 429);
        $GLOBALS['bcc_scheduled'] = [];

        self::assertSame(200, $this->report($page, true, 'intimate_picture')->get_status(), 'past the ten');
        $this->refused($page, 'already_reported', 409);
        self::assertSame(['already_reported', 409], [$this->code($again = $this->report($page, true, 'intimate_picture')), $again->get_status()], 'the same reason twice is one report');
        self::assertSame(200, $this->report($page, true, 'child_abuse')->get_status(), 'another of the three');
        self::assertNull(UserReportRepository::createReport(self::OPERATOR, self::VIEWER, 'child_abuse', '', self::PAGE), 'nor past the route');

        self::assertSame(200, $this->report(['reported_user_id' => self::OPERATOR])->get_status());
        self::assertSame(200, $this->report(['reported_user_id' => self::OPERATOR], true, 'under_18')->get_status(), 'past the own report for spam');

        $mine = array_values(array_filter($this->stored(), static fn (array $row): bool => $row[1] === self::VIEWER));
        self::assertSame(['intimate_picture', 'child_abuse', 'spam', 'under_18'], array_column($mine, 3));
        self::assertCount(4, array_keys(array_column($GLOBALS['bcc_scheduled'], 'hook'), 'bcc_disputes_email_admin_report', true), 'one mail to staff for each');
    }

    /** The limits per reporter hold for every reason. */
    public function testTheLimitsPerReporterHoldForTheseReasonsToo(): void
    {
        self::assertSame(200, $this->report(['page_id' => self::PAGE], true, 'under_18')->get_status());
        self::assertSame('rate_limited', $this->code($this->report(['page_id' => self::PAGE], false, 'child_abuse')));
        foreach ([963911, 963912, 963913, 963914] as $page) {
            $this->insert(UserReportRepository::user_reports_table(), ['reported_id' => 963910, 'reporter_id' => self::VIEWER, 'page_id' => $page, 'reason_key' => 'spam', 'created_at' => gmdate('Y-m-d H:i:s')]);
        }
        self::assertSame('report_limit_reached', $this->code($this->report(['page_id' => self::PAGE], true, 'child_abuse')));
        self::assertNull(UserReportRepository::createReport(self::OPERATOR, self::VIEWER, 'child_abuse', '', self::PAGE), 'nor past the route');
    }

    public function testNoMailAboutAReportThatIsGone(): void
    {
        DisputeNotificationService::emailAdminReport(77);

        self::assertSame([], $GLOBALS['__bcc_sent']);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** @param array<string, int> $target */
    private function report(array $target, bool $forget = true, string $reason = 'spam'): \WP_REST_Response
    {
        if ($forget) {
            $this->forgetThrottle();
        }

        return (new DisputeController())->report_user(new \WP_REST_Request($target + ['reason_key' => $reason]));
    }

    /** @param array<string, int> $target */
    private function refused(array $target, string $code, int $status, ?string $message = null): void
    {
        $answer = $this->report($target);
        $json   = (string) json_encode($answer->get_data());
        self::assertSame([$code, $status], [$this->code($answer), $answer->get_status()], $json);
        if ($message !== null) {
            self::assertSame($message, $answer->get_data()['error']['message'] ?? null, $json);
        }
    }

    private function code(\WP_REST_Response $answer): ?string
    {
        return $answer->get_data()['error']['code'] ?? null;
    }

    /** @return list<array{int, int, int, string, string}> */
    private function stored(): array
    {
        return array_map(
            static fn (object $r): array => [(int) $r->reported_id, (int) $r->reporter_id, (int) $r->page_id, $r->reason_key, $r->status],
            $GLOBALS['wpdb']->get_results('SELECT reported_id, reporter_id, page_id, reason_key, status FROM `' . UserReportRepository::user_reports_table() . '` ORDER BY id')
        );
    }

    private function openReports(int $count, int $page): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->insert(UserReportRepository::user_reports_table(), ['reported_id' => self::OPERATOR, 'reporter_id' => 963800 + $i, 'page_id' => $page, 'reason_key' => 'spam', 'created_at' => '2026-01-01 00:00:00']);
        }
    }

    private function page(int $id): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $this->insert($wpdb->posts, ['ID' => $id, 'post_author' => 0, 'post_title' => "Page {$id}", 'post_name' => "page-{$id}", 'post_type' => 'peepso-page', 'post_status' => 'publish']);
        $this->insert($wpdb->postmeta, ['post_id' => $id, 'meta_key' => '_bcc_page_type', 'meta_value' => 'validator']);
    }

    private function operates(int $user, int $page): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $this->insert($wpdb->prefix . 'bcc_wallet_links', [
            'user_id' => $user, 'post_id' => $page, 'wallet_address' => "cosmos1report{$user}p{$page}", 'chain_id' => $this->chainId, 'wallet_type' => 'validator', 'verified_at' => '2026-01-01 00:00:00',
        ]);
        $this->insert($wpdb->prefix . 'bcc_onchain_validators', [
            'wallet_link_id' => (int) $wpdb->insert_id, 'operator_address' => "cosmosvaloper1report{$user}p{$page}", 'chain_id' => $this->chainId, 'moniker' => 'Moniker <b>', 'expires_at' => '2030-01-01 00:00:00',
        ]);
        $this->insert($wpdb->prefix . 'bcc_onchain_claims', [
            'user_id' => $user, 'entity_type' => 'validator', 'entity_id' => (int) $wpdb->insert_id, 'wallet_address' => "cosmos1report{$user}", 'chain_id' => $this->chainId,
            'claim_role' => 'operator', 'status' => 'verified', 'verified_at' => '2026-01-01 00:00:00', 'created_at' => '2026-01-01 00:00:00',
        ]);
    }

    /** @param array<string, string> $fields all the operator has written */
    private function profile(array $fields): void
    {
        $GLOBALS['wpdb']->query('DELETE FROM `' . TableRegistry::operatorProfiles() . '`');
        self::assertTrue((new OperatorProfileRepository())->updateProfile(self::OPERATOR, $fields + array_fill_keys(['brand_name', 'bio', 'website_url', 'x_url', 'discord_url', 'telegram_url', 'youtube_url', 'links'], '')));
    }

    /** @param array<string, float|int|string|null> $row */
    private function insert(string $table, array $row): void
    {
        self::assertNotFalse($GLOBALS['wpdb']->insert($table, $row), $table . ': ' . $GLOBALS['wpdb']->last_error);
    }

    private function forgetThrottle(): void
    {
        $GLOBALS['wpdb']->query("DELETE FROM `{$GLOBALS['wpdb']->options}` WHERE option_name LIKE '\\\\_transient\\\\_%bcc\\\\_rl\\\\_%'");
    }

    private function purge(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        foreach (['bcc_onchain_claims', 'bcc_onchain_validators', 'bcc_wallet_links'] as $table) {
            $wpdb->query("TRUNCATE TABLE `{$wpdb->prefix}{$table}`");
        }
        foreach ([TableRegistry::operatorProfiles(), TableRegistry::operatorProfileOverrides(), UserReportRepository::user_reports_table()] as $table) {
            $wpdb->query("TRUNCATE TABLE `{$table}`");
        }
        foreach ([
            [$wpdb->posts, 'ID BETWEEN 963100 AND 963199'],
            [$wpdb->postmeta, 'post_id BETWEEN 963100 AND 963199'],
            [$wpdb->prefix . 'peepso_page_members', 'pm_page_id BETWEEN 963100 AND 963199'],
            [TableRegistry::userInfo(), 'user_id BETWEEN 963001 AND 963003'],
        ] as [$table, $where]) {
            $wpdb->query("DELETE FROM `{$table}` WHERE {$where}");
        }
        $this->forgetThrottle();
        self::assertSame('', $wpdb->last_error);
    }
}
