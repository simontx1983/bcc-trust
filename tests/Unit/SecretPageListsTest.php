<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Support\PageAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * SECRET pages in lists shown to ONE viewer, over the REAL bcc-core rule
 * (PeepSoPagePrivacy), the real PageAccess and PageDiscoveryRepository, and
 * a `$wpdb` that answers the privacy reads
 * (tests/Stubs/secret-page-list-stubs.php).
 *
 * PageAccess::visibleAmong() gives the single-page verdict for every page in
 * a list, with ONE batched read; only secret pages pay a member check.
 *
 * The watchers list, the watchlist and feed page labels are covered where
 * their worlds already live: CardWatchersProfileGateTest,
 * PageWatchIntegrationTest and FeedPageContextHydrationTest.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SecretPageListsTest extends TestCase
{
    private const VIEWER = 5;
    private const OWNER  = 70;
    private const OPEN   = 10;
    private const SECRET = 20;
    private const OTHER  = 30;

    private \BccSecretPageListWpdb $db;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/profile-access-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/secret-page-list-stubs.php';
        \bcc_spl_load_core();

        $GLOBALS['__bcc_profile_access'] = ['viewer_id' => self::VIEWER, 'is_admin' => false];
        $GLOBALS['__bcc_spl'] = [
            'secret' => [self::SECRET => true],
            'posts'  => [
                self::OPEN   => \bcc_spl_post(self::OPEN, self::OWNER),
                self::SECRET => \bcc_spl_post(self::SECRET, self::OWNER),
                self::OTHER  => \bcc_spl_post(self::OTHER, self::OWNER),
            ],
        ];

        $this->db         = new \BccSecretPageListWpdb();
        $GLOBALS['wpdb']  = $this->db;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb'], $GLOBALS['__bcc_spl'], $GLOBALS['__bcc_profile_access']);
    }

    // ── PageAccess::visibleAmong ────────────────────────────────────────

    public function testWithNoSecretPageEveryPageIsKeptForOneRead(): void
    {
        $GLOBALS['__bcc_spl']['secret'] = [];

        $out = PageAccess::visibleAmong([self::OTHER, self::OPEN, self::OTHER, 0, self::SECRET], self::VIEWER);

        self::assertSame([self::OTHER, self::OPEN, self::SECRET], $out, 'input order, each id once, no non-positive id');
        self::assertCount(1, $this->db->ofKind('batch'));
        self::assertSame([], $this->db->ofKind('single'), 'no page pays a single-page read');
        self::assertSame([], $this->db->ofKind('member'));
    }

    public function testTheBatchedReadCarriesTheSharedRuleOverTheWholeList(): void
    {
        PageAccess::visibleAmong([self::OPEN, self::SECRET, self::OTHER], self::VIEWER);

        $batch = $this->db->ofKind('batch')[0] ?? '';
        self::assertSame([self::OPEN, self::SECRET, self::OTHER], \BccSecretPageListWpdb::inList($batch));
        self::assertStringContainsString(
            'NOT (' . \BCC\Core\Repositories\PeepSoPagePrivacy::notSecretSql('p.ID') . ')',
            $batch,
            "bcc-core's rule, negated: the secret ones"
        );
        self::assertStringContainsString('LIMIT 3', $batch);
    }

    /** @return iterable<string, array{0: list<string>, 1: bool}> */
    public static function membership(): iterable
    {
        yield 'no row (a stranger)'         => [[], false];
        yield 'member'                      => [['member'], true];
        yield 'owner row'                   => [['member_owner'], true];
        yield 'invited'                     => [['pending_user'], true];
        yield 'asked to join'               => [['pending_admin'], false];
        yield 'banned'                      => [['banned'], false];
        yield 'banned and member, any order' => [['member', 'banned'], false];
    }

    /** @param list<string> $statuses */
    #[DataProvider('membership')]
    public function testASecretPageIsKeptOnlyForThoseThePageAdmits(array $statuses, bool $kept): void
    {
        $GLOBALS['__bcc_spl']['statuses'][self::SECRET][self::VIEWER] = $statuses;

        $out = PageAccess::visibleAmong([self::OPEN, self::SECRET, self::OTHER], self::VIEWER);

        self::assertSame($kept ? [self::OPEN, self::SECRET, self::OTHER] : [self::OPEN, self::OTHER], $out);
        self::assertCount(1, $this->db->ofKind('member'), 'only the secret page pays a member check');

        $onePageAtATime = array_values(array_filter(
            [self::OPEN, self::SECRET, self::OTHER],
            static fn (int $id): bool => PageAccess::viewerMaySeeId($id, self::VIEWER)
        ));
        self::assertSame($onePageAtATime, $out, 'the same verdict as viewerMaySeeId(), page by page');
    }

    public function testTheAuthorOfASecretPageKeepsItWithoutAMemberRead(): void
    {
        $GLOBALS['__bcc_spl']['posts'][self::SECRET] = \bcc_spl_post(self::SECRET, self::VIEWER);

        self::assertSame([self::SECRET], PageAccess::visibleAmong([self::SECRET], self::VIEWER));
        self::assertSame([], $this->db->ofKind('member'));
    }

    public function testAnAnonymousViewerNeverKeepsASecretPage(): void
    {
        // An authorless page: 0 must never match an anonymous viewer's 0.
        $GLOBALS['__bcc_spl']['posts'][self::SECRET] = \bcc_spl_post(self::SECRET, 0);

        self::assertSame([self::OPEN], PageAccess::visibleAmong([self::OPEN, self::SECRET], 0));
        self::assertSame([], $this->db->ofKind('member'));
    }

    public function testAdminsKeepEveryPageWithoutARead(): void
    {
        $GLOBALS['__bcc_profile_access']['is_admin'] = true;

        self::assertSame([self::OPEN, self::SECRET], PageAccess::visibleAmong([self::OPEN, self::SECRET], self::VIEWER));
        self::assertSame([], $this->db->queries);
    }

    public function testAnEmptyListReadsNothing(): void
    {
        self::assertSame([], PageAccess::visibleAmong([], self::VIEWER));
        self::assertSame([], $this->db->queries);
    }

    public function testAFailedBatchedReadSendsEveryPageToTheSingleCheck(): void
    {
        $GLOBALS['__bcc_spl']['fail_batch'] = true;

        $out = PageAccess::visibleAmong([self::OPEN, self::SECRET], self::VIEWER);

        self::assertSame([self::OPEN], $out, 'unknown is treated as secret, then each page is decided on its own');
        self::assertCount(2, $this->db->ofKind('single'));
    }

    public function testWhenEveryReadFailsNoPageIsKept(): void
    {
        $GLOBALS['__bcc_spl']['fail_batch']  = true;
        $GLOBALS['__bcc_spl']['fail_single'] = true;

        self::assertSame([], PageAccess::visibleAmong([self::OPEN, self::SECRET], self::VIEWER));
    }

    // ── PageAccess::hiddenAmong (F-528) ─────────────────────────────────

    /** @param list<string> $statuses */
    #[DataProvider('membership')]
    public function testHiddenAmongIsExactlyWhatVisibleAmongLeavesOut(array $statuses, bool $kept): void
    {
        $GLOBALS['__bcc_spl']['statuses'][self::SECRET][self::VIEWER] = $statuses;

        $hidden = PageAccess::hiddenAmong([self::SECRET, self::OPEN, self::SECRET, 0, self::OTHER], self::VIEWER);

        self::assertSame($kept ? [] : [self::SECRET], $hidden, 'each hidden id once, no non-positive id');
    }

    public function testHiddenAmongKeepsInputOrderAndHidesEveryUnreadablePage(): void
    {
        $GLOBALS['__bcc_spl']['fail_batch']  = true;
        $GLOBALS['__bcc_spl']['fail_single'] = true;

        self::assertSame([self::OTHER, self::OPEN], PageAccess::hiddenAmong([self::OTHER, self::OPEN], self::VIEWER));
    }

    public function testAnAdminHasNothingHiddenWithoutARead(): void
    {
        $GLOBALS['__bcc_profile_access']['is_admin'] = true;

        self::assertSame([], PageAccess::hiddenAmong([self::OPEN, self::SECRET], self::VIEWER));
        self::assertSame([], $this->db->queries);
    }
}
