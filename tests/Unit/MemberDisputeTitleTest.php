<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Repositories\PushSubscriptionRepository;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Core\Services\NotificationDispatcher;
use BCC\Trust\Core\Services\PageOwnerResolver;
use BCC\Trust\Core\Services\PushDispatcher;
use BCC\Trust\Core\Services\UserDisputesService;
use BCC\Trust\Disputes\Admin\DisputeListTable;
use BCC\Trust\Disputes\Controllers\DisputeController;
use BCC\Trust\Disputes\DTO\AdminDisputeRowDTO;
use BCC\Trust\Disputes\DTO\DisputeDetailDTO;
use BCC\Trust\Disputes\Repositories\DisputeAdminRepository;
use BCC\Trust\Disputes\Services\DisputeNotificationService;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** What a dispute about a review of a member is called: on the member's profile, in their own list, for staff, in a mail and in the bell. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MemberDisputeTitleTest extends TestCase
{
    private const MEMBER = 29;

    protected function setUp(): void
    {
        require_once CoreSibling::require('src/DTO/DTOAssert.php');
    }

    /** @return array<string, array{int, ?string, string, string}> page id, stored title, title shown, label shown */
    public static function profileRows(): array
    {
        return [
            'a review of this member'           => [MemberSelfPageService::ID_BASE + self::MEMBER, null, 'Review of this member', 'MEMBER'],
            'a page'                            => [77, 'Harbor Node', 'Harbor Node', 'PAGE'],
            'a page that is gone'               => [77, null, 'Page removed', 'PAGE'],
            'another member\'s review page: never "this member"' => [MemberSelfPageService::ID_BASE + 30, null, 'Page removed', 'PAGE'],
        ];
    }

    #[DataProvider('profileRows')]
    public function testTheProfileTabNamesWhatWasDisputed(int $pageId, ?string $stored, string $title, string $label): void
    {
        $row = (new \ReflectionMethod(UserDisputesService::class, 'shapeDispute'))->invoke(null, self::dispute($pageId, $stored), false, time());

        self::assertSame([$title, $label], [$row['subject'], $row['scope_label']]);
    }

    public function testTheMembersOwnListCallsItAReviewOfThem(): void
    {
        $format = new \ReflectionMethod(DisputeController::class, 'formatDispute');
        $list   = (new \ReflectionClass(DisputeController::class))->newInstanceWithoutConstructor();
        $title  = static fn (int $pageId, ?string $stored): string => $format->invoke($list, self::dispute($pageId, $stored), [], false)['page_title'];

        self::assertSame('A review of you', $title(MemberSelfPageService::selfPageId(self::MEMBER), null));
        self::assertSame('Harbor Node', $title(77, 'Harbor Node'));
        self::assertSame('', $title(77, null), 'a page without a title is not a review of a member');
    }

    public function testTheMailAboutANewDisputeSaysWhoOpenedIt(): void
    {
        // Only the status is read: the job brings what the words need.
        $this->databaseAnswers([(object) ['status' => 'reviewing']]);
        [$page, $member, $queuedBefore] = $this->mailsOf(
            'bcc_disputes_email_voter_opened',
            [[42, 31, 77], [43, 31, MemberSelfPageService::selfPageId(self::MEMBER)], [44, 31]]
        );

        self::assertStringStartsWith("Hello Name 31,\n\nA page owner disputed a downvote you gave. Members will now vote on it,", $page);
        self::assertStringStartsWith("Hello Name 31,\n\nA page owner disputed", $queuedBefore, 'a job from before this change');
        self::assertStringStartsWith("Hello Name 31,\n\nThe member you reviewed disputed a downvote you gave. Members will now vote on it,", $member);
    }

    public function testTheResultMailToTheWriterSaysWhoOpenedIt(): void
    {
        // Reads a decision, and finds none.
        $this->databaseAnswers([]);

        [$page, $member, $queuedBefore] = $this->mailsOf(
            'bcc_disputes_email_voter_result',
            [[42, 31, 'rejected', 77], [43, 31, 'rejected', MemberSelfPageService::selfPageId(self::MEMBER)], [44, 31, 'rejected']]
        );

        self::assertStringContainsString('A page owner disputed a downvote you gave. Your downvote stays.', $page);
        self::assertStringContainsString('A page owner disputed', $queuedBefore, 'a job from before this change');
        self::assertStringContainsString('The member you reviewed disputed a downvote you gave. Your downvote stays.', $member);
    }

    /** @param list<object> $rows the answer to every read */
    private function databaseAnswers(array $rows): void
    {
        require_once CoreSibling::require('src/DB/DB.php');
        $GLOBALS['wpdb'] = new class ($rows) {
            public string $prefix = 'wp_';
            public string $last_error = '';

            /** @param list<object> $last_result */
            public function __construct(public array $last_result)
            {
            }

            public function prepare(string $sql, mixed ...$args): string
            {
                return vsprintf($sql, $args);
            }

            public function query(string $sql): int
            {
                return count($this->last_result);
            }
        };
    }

    /**
     * Runs a mail job as WordPress does: with as many arguments as it was
     * registered for.
     *
     * @param list<list<int|string>> $jobs
     * @return list<string> the mails
     */
    private function mailsOf(string $hook, array $jobs): array
    {
        require_once dirname(__DIR__) . '/Stubs/dispute-reporter-email-stubs.php';
        $GLOBALS['__bcc_users'] = [31 => 'voter@example.test'];
        eval('namespace { function add_action(string $hook, callable $job, int $priority, int $args): void { $GLOBALS["__bcc_jobs"][$hook] = [$job, $args]; } }');
        DisputeNotificationService::registerAsyncHandlers();
        [$job, $accepted] = $GLOBALS['__bcc_jobs'][$hook];
        foreach ($jobs as $args) {
            $job(...array_slice($args, 0, $accepted));
        }

        return array_column($GLOBALS['__bcc_mail'], 'message');
    }

    public function testTheBellAboutAnOpenDisputeSaysWhatItIsAbout(): void
    {
        require_once dirname(__DIR__) . '/Stubs/mention-audience-stubs.php';
        if (!function_exists('get_users')) {
            eval('function get_users(array $args = []): array { return ["1"]; }');
        }
        $GLOBALS['__bcc_mna'] = ['meta' => [], 'unmentionable' => [], 'bells' => [], 'pushes' => [], 'logs' => []];
        $bare = static fn (string $class): object => (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $bell = new NotificationDispatcher(
            $bare(PageOwnerResolver::class),
            new PushDispatcher($bare(PushSubscriptionRepository::class)),
            $bare(CommentRepository::class),
            static fn (int $actId, int $viewerId): bool => true
        );

        $bell->onDivergenceStateTransitioned(self::MEMBER, 'disputed', 'validator_card', 77);
        $bell->onDivergenceStateTransitioned(self::MEMBER, 'disputed', 'user_profile', self::MEMBER);

        self::assertSame(
            [
                'There is an open dispute on your page. Members vote on it, and BCC staff confirm the result.',
                'There is an open dispute about a review of you. Members vote on it, and BCC staff confirm the result.',
            ],
            array_column($GLOBALS['__bcc_mna']['bells'], 'message')
        );
    }

    public function testTheStaffListNamesTheMembersWithOneRead(): void
    {
        $page = static fn (int $member): int => MemberSelfPageService::selfPageId($member);

        self::assertSame(
            [
                'Harbor Node <span class="description">(#77)</span>',
                'Review of @jordanlee <span class="description">(#' . $page(29) . ')</span>',
                'Review of @member-30 <span class="description">(#' . $page(30) . ')</span>',
                '(no title) <span class="description">(#' . $page(31) . ')</span>',
                '(no title) <span class="description">(#78)</span>',
            ],
            $this->staffList([[77, 'Harbor Node'], [$page(29), null], [$page(30), null], [$page(31), null], [78, null]], [29 => 'jordanlee', 30 => null])
        );
        self::assertSame(1, $GLOBALS['wpdb']->reads);
    }

    public function testAListWithPagesOnlyReadsNoMember(): void
    {
        $this->staffList([[77, 'Harbor Node'], [78, null]], [29 => 'jordanlee']);

        self::assertSame(0, $GLOBALS['wpdb']->reads);
    }

    private static function dispute(int $pageId, ?string $title): DisputeDetailDTO
    {
        return new DisputeDetailDTO(42, 101, $pageId, 31, self::MEMBER, 'reason', null, 'reviewing', '2026-12-01 00:00:00', null, $title, 'Reporter', 'Voter');
    }

    /**
     * @param list<array{int, ?string}>  $pages   page id, stored title
     * @param array<int, string|null>    $handles
     * @return list<string> the "Page" column
     */
    private function staffList(array $pages, array $handles): array
    {
        require_once dirname(__DIR__) . '/Stubs/member-dispute-title-stubs.php';
        defined('ARRAY_A') || define('ARRAY_A', 'ARRAY_A');
        $GLOBALS['wpdb']          = new \BccMemberTitleWpdb();
        $GLOBALS['wpdb']->handles = $handles;

        DisputeAdminRepository::$rows = [];
        foreach ($pages as $i => [$pageId, $title]) {
            DisputeAdminRepository::$rows[] = new AdminDisputeRowDTO(
                id: $i + 1, vote_id: 101, page_id: $pageId, reporter_id: self::MEMBER, voter_id: 31, reason: 'reason', status: 'reviewing',
                created_at: '2026-12-01 00:00:00', resolved_at: null, page_title: $title, reporter_name: 'Reporter', voter_name: 'Voter'
            );
        }
        $table = new DisputeListTable();
        $table->prepare_items();

        return array_map(static fn (AdminDisputeRowDTO $row): string => (string) $table->column_default($row, 'page_title'), $table->items);
    }
}
