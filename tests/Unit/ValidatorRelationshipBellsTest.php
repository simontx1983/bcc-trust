<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Repositories\PushSubscriptionRepository;
use BCC\Trust\Core\Services\NotificationDispatcher;
use BCC\Trust\Core\Services\PageOwnerResolver;
use BCC\Trust\Core\Services\PushDispatcher;
use BCC\Trust\Core\Support\NotificationType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The bells for a committed validator relationship change: every
 * administrator gets the admin kind (from the acting staff member, linking
 * the page); the member gets their own kind as a self-notification; an
 * unrelated action rings nothing.
 */
#[CoversClass(NotificationDispatcher::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorRelationshipBellsTest extends TestCase
{
    private const STAFF  = 1;
    private const ADMIN2 = 2;
    private const MEMBER = 9;
    private const PAGE   = 501;

    protected function setUp(): void
    {
        parent::setUp();
        if (!function_exists('get_userdata')) {
            eval('function get_userdata(int $id) { return $id > 0 ? (object) ["ID" => $id, "display_name" => ($GLOBALS["__bcc_names"][$id] ?? "Staff " . $id)] : false; }');
        }
        require_once __DIR__ . '/../Stubs/mention-audience-stubs.php';
        if (!function_exists('get_users')) {
            eval('function get_users(array $args = []): array { return ($args["role"] ?? "") === "administrator" ? ["1", "2"] : []; }');
        }
        if (!function_exists('get_the_title')) {
            eval('function get_the_title(int $postId): string { return "Iqlusion"; }');
        }
        $GLOBALS['__bcc_mna'] = ['meta' => [], 'unmentionable' => [], 'bells' => [], 'pushes' => [], 'logs' => []];
        foreach ([self::STAFF, self::ADMIN2, self::MEMBER] as $id) {
            $GLOBALS['__bcc_mna']['meta'][$id] = ['bcc_handle' => 'member' . $id];
        }
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_names']);
        parent::tearDown();
    }

    private static function dispatcher(): NotificationDispatcher
    {
        $bare = static fn (string $class): object => (new \ReflectionClass($class))->newInstanceWithoutConstructor();

        return new NotificationDispatcher(
            $bare(PageOwnerResolver::class),
            new PushDispatcher($bare(PushSubscriptionRepository::class)),
            $bare(CommentRepository::class),
            static fn (int $actId, int $viewerId): bool => true
        );
    }

    /** @return list<array{int, int, string, int}> [to, from, type, external_id] */
    private static function bells(): array
    {
        return array_map(static fn (array $b): array => [$b['to'], $b['from'], $b['type'], $b['external_id']], $GLOBALS['__bcc_mna']['bells']);
    }

    public function testALinkRingsEveryAdminAndTheNewOwner(): void
    {
        self::dispatcher()->onValidatorRelationshipChanged('owner_linked', self::PAGE, self::MEMBER, self::STAFF, 77);

        self::assertSame([
            [self::STAFF, self::STAFF, NotificationType::VALIDATOR_OWNER_LINKED, self::PAGE],
            [self::ADMIN2, self::STAFF, NotificationType::VALIDATOR_OWNER_LINKED, self::PAGE],
            [self::MEMBER, self::MEMBER, NotificationType::VALIDATOR_OWNERSHIP_GRANTED, self::PAGE],
        ], self::bells());
    }

    /** The staff member's stored name is written as typed ("&amp;"); the bell is plain text and reads "&". */
    public function testTheStaffMembersStoredNameIsReadBackInTheAdminBell(): void
    {
        $GLOBALS['__bcc_names'] = [self::STAFF => 'Ana &amp; Bo'];

        self::dispatcher()->onValidatorRelationshipChanged('owner_linked', self::PAGE, self::MEMBER, self::STAFF, 77);

        self::assertSame('Ana & Bo linked an owner to Iqlusion.', $GLOBALS['__bcc_mna']['bells'][0]['message']);
    }

    public function testARevokeAndACancelTellTheMemberTheyAreNoLongerTheOwner(): void
    {
        self::dispatcher()->onValidatorRelationshipChanged('owner_revoked', self::PAGE, self::MEMBER, self::STAFF, 77);
        self::dispatcher()->onValidatorRelationshipChanged('owner_link_cancelled', self::PAGE, self::MEMBER, self::ADMIN2, 77);

        $types = array_column(self::bells(), 2);
        self::assertSame(2, count(array_keys($types, NotificationType::VALIDATOR_OWNER_REVOKED, true)));
        self::assertSame(2, count(array_keys($types, NotificationType::VALIDATOR_OWNER_LINK_CANCELLED, true)));
        self::assertSame(2, count(array_keys($types, NotificationType::VALIDATOR_OWNERSHIP_REMOVED, true)));
        foreach (self::bells() as [$to, $from, $type]) {
            if ($type === NotificationType::VALIDATOR_OWNERSHIP_REMOVED) {
                self::assertSame([self::MEMBER, self::MEMBER], [$to, $from], 'a self-notification: no staff member named as the sender');
            }
        }
    }

    /**
     * A member ending their own claim — a wallet unlink, or deleting their
     * own account. They hear it; no administrator does.
     */
    public function testAMemberEndRingsTheMemberAndNoAdministrator(): void
    {
        self::dispatcher()->onValidatorRelationshipChanged('owner_revoked', self::PAGE, self::MEMBER, self::MEMBER, 77, [], 'member');

        self::assertSame(
            [[self::MEMBER, self::MEMBER, NotificationType::VALIDATOR_OWNERSHIP_REMOVED, self::PAGE]],
            self::bells(),
            'the member alone, as a self-notification'
        );
    }

    /**
     * A system end with a chain-side reason — the weekly re-verify sweep.
     * Administrators hear one bell per end per admin; the member hears nothing
     * (they already got CLAIM_BADGE_REMOVED from the sweep). An admin who is
     * the subject skips the staff bell to avoid deduplication with the member
     * notification.
     */
    public function testASystemEndWithOwnerKeyChangedRingsEveryAdminExceptTheSubject(): void
    {
        self::dispatcher()->onValidatorRelationshipChanged('owner_revoked', self::PAGE, self::MEMBER, null, 77, [], 'system', 'owner_key_changed');

        $bells = self::bells();
        self::assertSame(2, count($bells), 'two administrators, the member gets nothing');
        self::assertSame([
            [self::STAFF, NotificationType::VALIDATOR_OWNER_REVOKED, self::PAGE],
            [self::ADMIN2, NotificationType::VALIDATOR_OWNER_REVOKED, self::PAGE],
        ], array_map(static fn (array $b): array => [$b[0], $b[2], $b[3]], $bells));
        $allBells = $GLOBALS['__bcc_mna']['bells'];
        self::assertSame('The chain re-check ended the verified owner of Iqlusion: a different wallet now holds its owner key.', $allBells[0]['message'] ?? null);
    }

    public function testASystemEndWithValidatorRowGoneRingsEveryAdminExceptTheSubject(): void
    {
        self::dispatcher()->onValidatorRelationshipChanged('owner_revoked', self::PAGE, self::MEMBER, null, 77, [], 'system', 'validator_row_gone');

        $bells = self::bells();
        self::assertSame(2, count($bells), 'two administrators, the member gets nothing');
        $allBells = $GLOBALS['__bcc_mna']['bells'];
        self::assertSame('The chain re-check ended the verified owner of Iqlusion: the validator is no longer in our records.', $allBells[0]['message'] ?? null);
    }

    public function testASystemEndWithOperatorAddressMismatchRingsEveryAdminExceptTheSubject(): void
    {
        self::dispatcher()->onValidatorRelationshipChanged('owner_revoked', self::PAGE, self::MEMBER, null, 77, [], 'system', 'operator_address_mismatch');

        $bells = self::bells();
        self::assertSame(2, count($bells), 'two administrators, the member gets nothing');
        $allBells = $GLOBALS['__bcc_mna']['bells'];
        self::assertSame("The chain re-check ended the verified owner of Iqlusion: the owner's wallet no longer matches the validator's address.", $allBells[0]['message'] ?? null);
    }

    /**
     * A system end with an out-of-scope reason — wallet_link_gone,
     * wallet_unlinked, account_deleted, or null. Nothing rings: the reason
     * is not chain-side, and the sweep already told the member through
     * CLAIM_BADGE_REMOVED.
     */
    public function testASystemEndWithWalletLinkGoneRingsNobody(): void
    {
        self::dispatcher()->onValidatorRelationshipChanged('owner_revoked', self::PAGE, self::MEMBER, null, 77, [], 'system', 'wallet_link_gone');

        self::assertSame([], self::bells());
    }

    public function testASystemEndWithWalletUnlinkedRingsNobody(): void
    {
        self::dispatcher()->onValidatorRelationshipChanged('owner_revoked', self::PAGE, self::MEMBER, null, 77, [], 'system', 'wallet_unlinked');

        self::assertSame([], self::bells());
    }

    public function testASystemEndWithNullReasonRingsNobody(): void
    {
        self::dispatcher()->onValidatorRelationshipChanged('owner_revoked', self::PAGE, self::MEMBER, null, 77, [], 'system', null);

        self::assertSame([], self::bells());
    }

    /**
     * When the subject is an administrator, they should not receive the
     * staff bell to avoid deduplication with the member notification they
     * already received from the sweep.
     */
    public function testASystemEndSkipsTheSubjectAdministrator(): void
    {
        self::dispatcher()->onValidatorRelationshipChanged('owner_revoked', self::PAGE, self::STAFF, null, 77, [], 'system', 'owner_key_changed');

        $bells = self::bells();
        self::assertSame(1, count($bells), 'only ADMIN2, not STAFF (the subject)');
        self::assertSame(self::ADMIN2, $bells[0][0]);
    }

    /**
     * The staff paths pass no actor kind at all, so an explicit 'staff'
     * must mean the same thing. Pinned as an equality rather than a
     * restated expectation: if either side ever changes, this fails.
     */
    public function testAnExplicitStaffEndIsTheSameAsTheStaffPathsDefault(): void
    {
        self::dispatcher()->onValidatorRelationshipChanged('owner_revoked', self::PAGE, self::MEMBER, self::STAFF, 77, [], 'staff');
        $explicit = self::bells();

        $GLOBALS['__bcc_mna']['bells'] = [];
        self::dispatcher()->onValidatorRelationshipChanged('owner_revoked', self::PAGE, self::MEMBER, self::STAFF, 77);

        self::assertSame($explicit, self::bells(), "'staff' and the default must not diverge");
        self::assertCount(3, $explicit, 'two administrators and the member');
    }

    /** A wallet proof replaced a staff-approved owner: no member is named as the actor. */
    public function testASupersedeTellsAdminsAndThePreviousOwnerWithoutNamingTheClaimer(): void
    {
        $newOwner = 4242;
        self::dispatcher()->onValidatorRelationshipChanged('owner_superseded', self::PAGE, self::MEMBER, $newOwner, 77);

        $bells = self::bells();
        self::assertSame(
            [[self::STAFF, NotificationType::VALIDATOR_OWNER_REVOKED], [self::ADMIN2, NotificationType::VALIDATOR_OWNER_REVOKED], [self::MEMBER, NotificationType::VALIDATOR_OWNERSHIP_REMOVED]],
            array_map(static fn (array $b): array => [$b[0], $b[2]], $bells)
        );
        foreach ($bells as [$to, $from]) {
            self::assertNotSame($newOwner, $from, 'the claimer is never the sender');
            self::assertNotSame($newOwner, $to, 'and gets no bell from this');
        }
    }

    /** Rev 3.13 §3: the owner key replacing a node-key owner rings like a supersede, and says so. */
    public function testAnOwnerKeySupersedeTellsAdminsAndTheReplacedOwnerWithoutNamingTheClaimer(): void
    {
        $newOwner = 4242;
        self::dispatcher()->onValidatorRelationshipChanged('owner_superseded_by_owner_key', self::PAGE, self::MEMBER, $newOwner, 77);

        $bells = $GLOBALS['__bcc_mna']['bells'];
        self::assertSame(
            [[self::STAFF, NotificationType::VALIDATOR_OWNER_REVOKED], [self::ADMIN2, NotificationType::VALIDATOR_OWNER_REVOKED], [self::MEMBER, NotificationType::VALIDATOR_OWNERSHIP_REMOVED]],
            array_map(static fn (array $b): array => [$b['to'], $b['type']], $bells)
        );
        self::assertStringStartsWith("The validator's owner key replaced the node-key owner of ", (string) $bells[0]['message']);
        self::assertStringStartsWith('You are no longer the verified owner of ', (string) $bells[2]['message']);
        foreach ($bells as $bell) {
            self::assertNotSame($newOwner, $bell['from'], 'the claimer is never the sender');
            self::assertNotSame($newOwner, $bell['to'], 'and gets no bell from this');
        }
    }

    /** The slugs the frontend (FE #400) types: a one-character drift would hide its toggles. */
    public function testTheBellSlugsAreExactlyTheOnesTheFrontendTypes(): void
    {
        self::assertSame(
            ['bcc_validator_owner_linked', 'bcc_validator_owner_revoked', 'bcc_validator_owner_link_cancelled', 'bcc_validator_ownership_granted', 'bcc_validator_ownership_removed'],
            [NotificationType::VALIDATOR_OWNER_LINKED, NotificationType::VALIDATOR_OWNER_REVOKED, NotificationType::VALIDATOR_OWNER_LINK_CANCELLED, NotificationType::VALIDATOR_OWNERSHIP_GRANTED, NotificationType::VALIDATOR_OWNERSHIP_REMOVED]
        );
    }

    public function testAnUnrelatedActionRingsNothing(): void
    {
        self::dispatcher()->onValidatorRelationshipChanged('owner_aligned', self::PAGE, self::MEMBER, null, 0);
        self::dispatcher()->onValidatorRelationshipChanged('owner_linked', 0, self::MEMBER, self::STAFF, 77);

        self::assertSame([], self::bells());
    }
}
