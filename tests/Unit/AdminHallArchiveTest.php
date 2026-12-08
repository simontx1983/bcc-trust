<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Services\AdminHallsService;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\HallRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Topic Halls 3b (F-597): AdminHallsService::archive() / unarchive(), and the
 * admin view's `archived` / `can_archive`.
 *
 *   - archive: a published Hall → `private`, after (in order) the Hall and
 *     status reads, a chain Hall's retired chain (read fail-closed), and the
 *     admin's current password; the write is read back before it is
 *     reported, and recorded with a checked audit row;
 *   - unarchive: `private` → `publish`, no password; only what archive did;
 *   - every refusal writes nothing.
 */
#[CoversClass(AdminHallsService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AdminHallArchiveTest extends TestCase
{
    private const TOPIC   = 601;
    private const CHAIN   = 602;
    private const NEITHER = 603;
    private const CHAIN_ID = 77;
    private const ADMIN   = 7;

    private function boot(string $chainActive = '0'): void
    {
        require_once __DIR__ . '/../Stubs/peepso-add-post-guard-real.php';
        require_once __DIR__ . '/../Stubs/hall-provision-stubs.php';
        require_once __DIR__ . '/../Stubs/validator-step-up-stubs.php';
        require_once __DIR__ . '/../Stubs/hall-archive-stubs.php';
        \HallTestState::reset();
        \StepUpWorld::reset();
        \HallArchiveWorld::reset();
        \BCC\Core\Log\Logger::reset();
        AuditLogger::reset();
        ChainRepository::reset();
        HallRepository::reset();

        foreach ([self::TOPIC => 'defi', self::CHAIN => 'kujira-hall', self::NEITHER => 'old-hall'] as $id => $slug) {
            HallRepository::$isHall[$id] = true;
            PeepSoGroupRepository::$groups[$id] = (object) [
                'id' => (string) $id, 'post_name' => $slug, 'post_title' => 'Hall ' . $id, 'post_content' => 'About.', 'member_count' => '4',
            ];
        }
        HallRepository::$kindFacts[self::TOPIC] = ['hall_kind' => 'topic', 'topic' => ['slug' => 'defi', 'label' => 'DeFi']];
        HallRepository::$kindFacts[self::CHAIN] = ['hall_kind' => 'chain', 'topic' => null];
        HallRepository::$chainIds[self::CHAIN]  = self::CHAIN_ID;
        ChainRepository::seed(self::CHAIN_ID, 'kujira', 'Kujira', $chainActive);
        ChainRepository::$slugsByGroup[self::CHAIN] = 'kujira';
    }

    /** @return array<string, mixed> */
    private static function archive(int $groupId, ?string $password = 'the-right-one'): array
    {
        $params = $password === null ? [] : ['current_password' => $password];

        return (new AdminHallsService())->archive($groupId, new \WP_REST_Request($params), self::ADMIN);
    }

    /** @return array<string, mixed> */
    private static function unarchive(int $groupId): array
    {
        return (new AdminHallsService())->unarchive($groupId, self::ADMIN);
    }

    private static function assertNothingWritten(): void
    {
        self::assertSame([], \HallArchiveWorld::$writes, 'no status write');
        self::assertSame([], AuditLogger::$rows, 'no audit row');
    }

    /** @param array<string, mixed> $result */
    private static function assertRefused(array $result, string $code, ?string $reason = null): void
    {
        self::assertSame($code, $result['error'] ?? null, 'refused as ' . $code);
        if ($reason !== null) {
            self::assertSame($reason, $result['data']['reason'] ?? null);
        }
        self::assertNothingWritten();
    }

    // ── archive ─────────────────────────────────────────────────────────

    /** ⭐ A published topic Hall is archived: written `private`, read back, recorded. */
    public function testAPublishedTopicHallIsArchived(): void
    {
        $this->boot();

        $result = self::archive(self::TOPIC);

        self::assertArrayNotHasKey('error', $result);
        self::assertSame([[self::TOPIC, 'private']], \HallArchiveWorld::$writes);
        self::assertTrue($result['hall']['archived']);
        self::assertSame(['allowed' => false, 'reason_code' => 'already_archived'], $result['hall']['can_archive']);
        self::assertFalse($result['audit_degraded']);

        $row = AuditLogger::$rows[0];
        self::assertSame([AdminHallsService::AUDIT_ARCHIVED, self::TOPIC, 'hall', self::ADMIN], [$row['action'], $row['targetId'], $row['targetType'], $row['userId']]);
        self::assertSame(['group_id' => self::TOPIC, 'hall_kind' => 'topic'], $row['meta']);
    }

    /** ⭐ A chain Hall is archived only once its chain is retired, read past the cache. */
    public function testAChainHallWhoseChainIsRetiredIsArchived(): void
    {
        $this->boot('0');

        $result = self::archive(self::CHAIN);

        self::assertArrayNotHasKey('error', $result);
        self::assertSame([[self::CHAIN, 'private']], \HallArchiveWorld::$writes);
        self::assertSame([self::CHAIN_ID], ChainRepository::$strictReads, 'the fail-closed by-id read decided');
        self::assertSame('chain', AuditLogger::$rows[0]['meta']['hall_kind']);
    }

    /** ⭐ An active chain's Hall is refused, before the password is asked (no attempt is spent). */
    public function testAnActiveChainsHallIsRefused(): void
    {
        $this->boot('1');
        \StepUpWorld::$credential = 'not-a-match';

        self::assertRefused(self::archive(self::CHAIN), 'bcc_conflict', 'chain_active');
    }

    public function testAChainHallWhoseChainIsNotInTheRegistryIsRefused(): void
    {
        $this->boot();
        ChainRepository::$chains = [];

        self::assertRefused(self::archive(self::CHAIN), 'bcc_conflict', 'chain_unknown');
    }

    /** A chain Hall with no chain tag that names a chain: refused, never treated as chainless. */
    public function testAChainHallWithNoChainIdIsRefused(): void
    {
        $this->boot();
        HallRepository::$chainIds = [];

        self::assertRefused(self::archive(self::CHAIN), 'bcc_conflict', 'chain_unknown');
    }

    /** ⭐ Fail closed: a chain that cannot be read is never "retired". */
    public function testAnUnreadableChainIsRefused(): void
    {
        $this->boot();
        ChainRepository::$strictThrows = true;

        self::assertRefused(self::archive(self::CHAIN), 'bcc_unavailable');
    }

    public function testUnreadableChainIdsAreRefused(): void
    {
        $this->boot();
        HallRepository::$chainIds = null;

        self::assertRefused(self::archive(self::CHAIN), 'bcc_unavailable');
    }

    /** A Hall with neither kind (from before topic Halls) has no chain to wait for. */
    public function testAHallOfNoKindIsArchived(): void
    {
        $this->boot();

        self::assertArrayNotHasKey('error', self::archive(self::NEITHER));
        self::assertSame([[self::NEITHER, 'private']], \HallArchiveWorld::$writes);
    }

    // ── the password ────────────────────────────────────────────────────

    /** @return array<string, array{?bool, ?string, string}> */
    public static function passwordRefusals(): array
    {
        return [
            'no password sent'                 => [true, null, 'password'],
            'an empty password'                => [true, '', 'password'],
            'a wrong password'                 => [true, 'wrong', 'mismatch'],
            'an account with no password'      => [false, 'the-right-one', 'password'],
            'an account whose password is unknown' => [null, 'the-right-one', 'password'],
        ];
    }

    /** ⭐ Every way the password fails is the same refusal, and nothing is written. */
    #[DataProvider('passwordRefusals')]
    public function testArchiveNeedsTheAdminsCurrentPassword(?bool $hasPassword, ?string $password, string $credential): void
    {
        $this->boot();
        \StepUpWorld::$hasPassword = $hasPassword;
        \StepUpWorld::$credential  = $credential;

        $result = self::archive(self::TOPIC, $password);

        self::assertRefused($result, 'bcc_step_up_failed', 'password');
    }

    /** The account's shared password limit (inside confirm(), 429) keeps the archive's own error shape. */
    public function testTooManyPasswordAttemptsAreRateLimited(): void
    {
        $this->boot();
        \StepUpWorld::$credential = 'limited';

        $result = self::archive(self::TOPIC);

        self::assertRefused($result, 'bcc_rate_limited');
        self::assertSame(321, $result['data']['retry_after'] ?? null);
    }

    public function testThePasswordIsReadFromTheBodyNeverTheQueryString(): void
    {
        $this->boot();
        $request = new \WP_REST_Request([]);
        $request->query = ['current_password' => 'the-right-one'];

        $result = (new AdminHallsService())->archive(self::TOPIC, $request, self::ADMIN);

        self::assertRefused($result, 'bcc_step_up_failed', 'password');
        self::assertSame([], \StepUpWorld::$confirms, 'nothing is confirmed from a query string');
    }

    // ── state ───────────────────────────────────────────────────────────

    /** An archived Hall again: 200, nothing written, no password asked (a retry is safe). */
    public function testArchivingAnArchivedHallChangesNothing(): void
    {
        $this->boot();
        HallRepository::$statuses[self::TOPIC] = 'private';

        $result = self::archive(self::TOPIC, null);

        self::assertArrayNotHasKey('error', $result);
        self::assertTrue($result['hall']['archived']);
        self::assertFalse($result['audit_degraded']);
        self::assertNothingWritten();
    }

    /** @return array<string, array{string}> */
    public static function unpublished(): array
    {
        return ['a draft' => ['draft'], 'in the trash' => ['trash'], 'pending' => ['pending']];
    }

    /** Only a published Hall is archived: archive never publishes or hides anything else. */
    #[DataProvider('unpublished')]
    public function testOnlyAPublishedHallIsArchived(string $status): void
    {
        $this->boot();
        HallRepository::$statuses[self::TOPIC] = $status;

        self::assertRefused(self::archive(self::TOPIC), 'bcc_conflict', 'not_published');
    }

    /** Separate processes serialize the data sets, so faults are named, not closures. */
    private static function fault(string $name): void
    {
        match ($name) {
            'not_a_hall'      => HallRepository::$isHall = [],
            'hall_untrusted'  => HallRepository::$isHall = null,
            'status_fails'    => HallRepository::$statusesThrow = true,
            'no_such_group'   => HallRepository::$statuses[self::TOPIC] = null,
            'kind_untrusted'  => HallRepository::$kindFacts = null,
            'archived_fails'  => HallRepository::$archivedThrows = true,
            'archived_too_many' => HallRepository::$archivedIds = null,
        };
    }

    /** @return array<string, array{string, string}> */
    public static function unreadable(): array
    {
        return [
            'not a Hall'                 => ['not_a_hall', 'bcc_not_found'],
            'the Hall read is untrusted' => ['hall_untrusted', 'bcc_unavailable'],
            'the status read fails'      => ['status_fails', 'bcc_unavailable'],
            'no such group'              => ['no_such_group', 'bcc_not_found'],
            'the kind read is untrusted' => ['kind_untrusted', 'bcc_unavailable'],
        ];
    }

    /** ⭐ Fail closed: a Hall that cannot be read is never archived or brought back. */
    #[DataProvider('unreadable')]
    public function testAnUnreadableHallIsNeverChanged(string $fault, string $code): void
    {
        $this->boot();
        self::fault($fault);

        self::assertRefused(self::archive(self::TOPIC), $code);
        self::assertRefused(self::unarchive(self::TOPIC), $code);
    }

    // ── the write ───────────────────────────────────────────────────────

    public function testARefusedWriteIsUnavailableAndUnrecorded(): void
    {
        $this->boot();
        \HallArchiveWorld::$writeRefused = true;

        $result = self::archive(self::TOPIC);

        self::assertSame('bcc_unavailable', $result['error'] ?? null);
        self::assertSame([], AuditLogger::$rows);
    }

    /** ⭐ A write the database does not show is not reported as done. */
    public function testAWriteThatDidNotLandIsNotReported(): void
    {
        $this->boot();
        \HallArchiveWorld::$writeNotApplied = true;

        $result = self::archive(self::TOPIC);

        self::assertSame('bcc_unavailable', $result['error'] ?? null);
        self::assertSame([], AuditLogger::$rows);
    }

    /** A correct archive whose audit row is lost is kept and reported, never undone or hidden. */
    public function testALostAuditRowIsReported(): void
    {
        $this->boot();
        AuditLogger::$failCheckedActions = [AdminHallsService::AUDIT_ARCHIVED];

        $result = self::archive(self::TOPIC);

        self::assertArrayNotHasKey('error', $result);
        self::assertTrue($result['audit_degraded']);
        self::assertSame('private', HallRepository::$statuses[self::TOPIC]);
    }

    // ── unarchive ───────────────────────────────────────────────────────

    /** ⭐ An archived Hall comes back: `publish`, recorded, no password. */
    public function testAnArchivedHallIsBroughtBack(): void
    {
        $this->boot();
        HallRepository::$statuses[self::CHAIN] = 'private';
        \StepUpWorld::$hasPassword = false;

        $result = self::unarchive(self::CHAIN);

        self::assertArrayNotHasKey('error', $result);
        self::assertSame([[self::CHAIN, 'publish']], \HallArchiveWorld::$writes);
        self::assertFalse($result['hall']['archived']);
        self::assertSame(AdminHallsService::AUDIT_UNARCHIVED, AuditLogger::$rows[0]['action']);
        self::assertSame([], ChainRepository::$strictReads, "a retired chain's Hall may come back");
    }

    public function testBringingBackAPublishedHallChangesNothing(): void
    {
        $this->boot();

        $result = self::unarchive(self::TOPIC);

        self::assertArrayNotHasKey('error', $result);
        self::assertNothingWritten();
    }

    /** Only what archive did is undone: a draft or trashed Hall is never published here. */
    #[DataProvider('unpublished')]
    public function testOnlyAnArchivedHallIsBroughtBack(string $status): void
    {
        $this->boot();
        HallRepository::$statuses[self::TOPIC] = $status;

        self::assertRefused(self::unarchive(self::TOPIC), 'bcc_conflict', 'not_archived');
    }

    // ── the admin view ──────────────────────────────────────────────────

    /** @return array<string, array{string, bool, ?string, ?bool, array{allowed: bool, reason_code: string|null}}> */
    public static function archiveOffers(): array
    {
        return [
            'a published topic Hall'          => ['publish', true, 'topic', null, ['allowed' => true, 'reason_code' => null]],
            'a published Hall of no kind'     => ['publish', true, null, null, ['allowed' => true, 'reason_code' => null]],
            'a retired chain\'s Hall'         => ['publish', true, 'chain', false, ['allowed' => true, 'reason_code' => null]],
            'an active chain\'s Hall'         => ['publish', true, 'chain', true, ['allowed' => false, 'reason_code' => 'chain_active']],
            'a chain Hall off the registry'   => ['publish', true, 'chain', null, ['allowed' => false, 'reason_code' => 'chain_unknown']],
            'an unknown kind'                 => ['publish', false, null, null, ['allowed' => false, 'reason_code' => 'unavailable']],
            'archived'                        => ['private', true, 'topic', null, ['allowed' => false, 'reason_code' => 'already_archived']],
            'a draft'                         => ['draft', true, 'topic', null, ['allowed' => false, 'reason_code' => 'not_published']],
        ];
    }

    /**
     * The UI's Archive button says why it is off, never just vanishes.
     *
     * @param array{allowed: bool, reason_code: string|null} $expected
     */
    #[DataProvider('archiveOffers')]
    public function testCanArchiveSaysWhyNot(string $status, bool $kindKnown, ?string $kind, ?bool $chainActive, array $expected): void
    {
        $this->boot();

        self::assertSame($expected, AdminHallsService::canArchive($status, $kindKnown, $kind, $chainActive));
    }

    /** The view reads each Hall's chain from the cached active set: active → chain_active. */
    public function testTheAdminViewOffersArchiveByTheChainsState(): void
    {
        $this->boot('1');

        $hall = (new AdminHallsService())->get(self::CHAIN)['hall'];

        self::assertFalse($hall['archived']);
        self::assertSame(['allowed' => false, 'reason_code' => 'chain_active'], $hall['can_archive']);
    }

    /** ⭐ `archived` is never a guess: a failed status read is unavailable, not "not archived" or "not found". */
    public function testAnUnreadableStatusIsUnavailableNotAGuess(): void
    {
        $this->boot();
        HallRepository::$statusesThrow = true;

        self::assertSame('bcc_unavailable', (new AdminHallsService())->get(self::TOPIC)['error'] ?? null);
    }

    // ── the archived list ───────────────────────────────────────────────

    public function testTheArchivedListFiltersAndPages(): void
    {
        $this->boot();
        HallRepository::$statuses     = [self::TOPIC => 'private', self::CHAIN => 'private', self::NEITHER => 'private'];
        HallRepository::$archivedIds  = [self::TOPIC, self::CHAIN, self::NEITHER];

        $service = new AdminHallsService();
        $all     = $service->list(1, 2, null, null, '', 'archived');
        self::assertSame([self::TOPIC, self::CHAIN], array_column($all['items'], 'id'));
        self::assertSame(['page' => 1, 'page_size' => 2, 'total' => 3, 'total_pages' => 2], $all['pagination']);
        self::assertSame([true, true], array_column($all['items'], 'archived'));

        self::assertSame([self::NEITHER], array_column($service->list(2, 2, null, null, '', 'archived')['items'], 'id'), 'page 2');
        self::assertSame([self::CHAIN], array_column($service->list(1, 20, 'chain', null, '', 'archived')['items'], 'id'), 'kind');
        self::assertSame([self::CHAIN], array_column($service->list(1, 20, null, 'kujira', '', 'archived')['items'], 'id'), 'chain');
        self::assertSame(0, $service->list(1, 20, 'topic', 'kujira', '', 'archived')['pagination']['total_pages'], 'no match: zero pages');
    }

    /** @return array<string, array{string}> */
    public static function unreadableArchivedList(): array
    {
        return [
            'the read fails'             => ['archived_fails'],
            'too many to list whole'     => ['archived_too_many'],
            'the kind read is untrusted' => ['kind_untrusted'],
        ];
    }

    /** ⭐ A short or unread archived list is refused, never shown as the whole one. */
    #[DataProvider('unreadableArchivedList')]
    public function testAnUnreadableArchivedListIsUnavailable(string $fault): void
    {
        $this->boot();
        HallRepository::$archivedIds = [self::TOPIC];
        self::fault($fault);

        self::assertSame('bcc_unavailable', (new AdminHallsService())->list(1, 20, 'topic', null, '', 'archived')['error'] ?? null);
    }
}
