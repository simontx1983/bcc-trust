<?php
/**
 * F-270 / F-323 — which of a member's groups a given viewer may see on
 * that member's profile.
 *
 * This is the policy, so it is tested as a MATRIX rather than one case
 * per rule: the interesting failures are at the intersections (toggle OFF
 * plus a hall; toggle ON plus anonymous plus a holder group; secret plus
 * a signed-in non-member), and a per-rule test suite would pass while an
 * intersection leaked.
 *
 * ⭐ Two of these are CONTROLS rather than confirmations:
 * `testTheOwnerSeesEverything` and `testAnAdminSeesEverything`. Without
 * them, a filter that returned `[]` unconditionally would satisfy every
 * other assertion here — the classic vacuous-gate pass.
 *
 * ⚠ The policy decision itself is the REAL ProfileAccess and the REAL
 * GroupContext; only WordPress, PeepSo's membership table and the admin
 * capability are stubbed. See the stub header.
 */

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Support\ProfileGroupVisibility;
use BCC\Trust\Core\ValueObjects\GroupContext;
use BCC\Trust\Core\ValueObjects\GroupType;
use BCC\Trust\Core\ValueObjects\PeepSoPrivacy;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ProfileGroupVisibilityTest extends TestCase
{
    private const OWNER     = 11;
    private const VIEWER    = 22;
    private const ANON      = 0;

    private const G_HALL      = 100;
    private const G_PLAIN     = 200;
    private const G_NFT       = 300;
    private const G_VALIDATOR = 400;
    private const G_SECRET    = 500;

    protected function setUp(): void
    {
        parent::setUp();
        // ⛔ Never alongside profile-access-stubs.php or
        // feed-f02-wiring-stubs.php — all three declare Permissions.
        require_once __DIR__ . '/../Stubs/profile-group-visibility-stubs.php';
        $GLOBALS['__bcc_pgv'] = [
            'is_admin'         => false,
            'show_groups'      => [],
            'memberships'      => [],
            'membership_calls' => [],
            'hidden_halls'     => [],
        ];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_pgv']);
        parent::tearDown();
    }

    private static function ctx(int $id, GroupType $type, PeepSoPrivacy $privacy): GroupContext
    {
        return new GroupContext($id, $type, $privacy, false, null, null, null);
    }

    /**
     * One of each kind the policy distinguishes.
     *
     * @return array<int, GroupContext>
     */
    private static function allKinds(): array
    {
        return [
            self::G_HALL      => self::ctx(self::G_HALL, GroupType::Hall, PeepSoPrivacy::Open),
            self::G_PLAIN     => self::ctx(self::G_PLAIN, GroupType::User, PeepSoPrivacy::Closed),
            self::G_NFT       => self::ctx(self::G_NFT, GroupType::Nft, PeepSoPrivacy::Closed),
            self::G_VALIDATOR => self::ctx(self::G_VALIDATOR, GroupType::Validator, PeepSoPrivacy::Closed),
            self::G_SECRET    => self::ctx(self::G_SECRET, GroupType::User, PeepSoPrivacy::Secret),
        ];
    }

    /** @param array<int, GroupContext> $result */
    private static function ids(array $result): array
    {
        return array_values(array_map(static fn(GroupContext $c): int => $c->groupId, $result));
    }

    // ── controls: the gate is not vacuous ───────────────────────────

    /**
     * ⭐ CONTROL. The owner always sees their own groups — they chose the
     * setting and have to be able to see what it hides. Asserted with
     * the toggle explicitly OFF, which is the state that hides the most.
     */
    public function testTheOwnerSeesEverything(): void
    {
        $GLOBALS['__bcc_pgv']['show_groups'] = [self::OWNER => '0'];

        $out = ProfileGroupVisibility::filter(self::allKinds(), self::OWNER, self::OWNER);

        self::assertSame(
            [self::G_HALL, self::G_PLAIN, self::G_NFT, self::G_VALIDATOR, self::G_SECRET],
            self::ids($out)
        );
    }

    /**
     * ⭐ CONTROL. The F-02 admin exemption reaches this surface too.
     *
     * ⚠ THE ADMIN IS THE VIEWER, named by id. This used to set
     * `is_admin` -- the REQUEST's user -- and assert that VIEWER, who was
     * never said to be an admin, saw everything. It passed because the
     * exemption was read off the request's user, which is the fail-open
     * this test now cannot express. See
     * {@see testANonAdminViewerDoesNotInheritTheRequestUsersExemption()}.
     */
    public function testAnAdminSeesEverything(): void
    {
        $GLOBALS['__bcc_pgv']['admin_ids']   = [self::VIEWER];
        $GLOBALS['__bcc_pgv']['show_groups'] = [self::OWNER => '0'];

        $out = ProfileGroupVisibility::filter(self::allKinds(), self::OWNER, self::VIEWER);

        self::assertCount(5, $out);
    }

    /**
     * ⚠⚠ AN UNREADABLE TOGGLE HIDES. The flag was read with a bare
     * `get_user_meta()`, which answers '' for "no row" AND for "the read
     * did not happen" -- and for this one switch absent means ON. So an
     * unreadable row took the permissive branch and published the groups
     * of a member who had turned them off. It now reads through
     * `ProfileAccess::showsGroupsOnProfile()`, which can tell the two
     * apart, and an unreadable read lands on the toggle-OFF rule: halls
     * survive, nothing else does.
     */
    public function testAnUnreadableToggleIsTreatedAsOff(): void
    {
        \BCC\Core\Repositories\UserMetaRepository::$unreadable[self::OWNER] = true;

        $out = self::ids(ProfileGroupVisibility::filter(self::allKinds(), self::OWNER, self::VIEWER));

        // ⚠⚠ NOTHING survives, not just the Halls (F-610). An unreadable
        // read takes the per-Hall HIDE LIST with it, and an unreadable deny
        // list cannot show any Hall to be permitted -- so the toggle-OFF
        // rule keeps Halls and the hide-list rule then withholds them all.
        //
        // This tightens what F-270 pinned here. While the hide list still
        // read as [] on failure, "an unreadable toggle leaves Halls" was the
        // whole story; it was also the hole F-610 closes, because that []
        // published every Hall the member had chosen to hide.
        self::assertSame([], $out);
    }

    /**
     * ⭐ The two reads are INDEPENDENT, which is the only way to tell the
     * case above from a gate that simply drops everything on any failure.
     *
     * A readable toggle (absent, so ON) with an unreadable HIDE LIST keeps
     * every non-Hall group and withholds the Halls -- the deny list is the
     * only rule that cannot be evaluated.
     */
    public function testAnUnreadableHideListWithholdsOnlyTheHalls(): void
    {
        \BCC\Core\Repositories\UserMetaRepository::$unreadable = [];
        // Readable everywhere EXCEPT the hide-list key.
        \BCC\Core\Repositories\UserMetaRepository::$unreadableKeys = [
            \BCC\Trust\Core\Support\ProfileAccess::META_HIDDEN_HALL_IDS => true,
        ];

        $out = self::ids(ProfileGroupVisibility::filter(self::allKinds(), self::OWNER, self::VIEWER));

        self::assertNotContains(self::G_HALL, $out, 'the Halls cannot be vouched for');
        self::assertContains(self::G_PLAIN, $out, 'everything else is unaffected');
    }

    /**
     * ⚠⚠ THE HOME-HALL CHIP, when the hide list cannot be read.
     *
     * A fail-open mutant here survived the suite: PrimaryHallChipWiringTest
     * is a static wiring check, so nothing exercised the answer. One id,
     * one safe answer -- "we cannot tell whether this Hall is hidden"
     * withholds the chip.
     */
    public function testAnUnreadableHideListWithholdsTheHomeHallChip(): void
    {
        \BCC\Core\Repositories\UserMetaRepository::$unreadableKeys = [
            \BCC\Trust\Core\Support\ProfileAccess::META_HIDDEN_HALL_IDS => true,
        ];

        self::assertTrue(
            ProfileGroupVisibility::hidesPrimaryHall(self::OWNER, self::G_HALL, self::VIEWER)
        );
    }

    /**
     * ⭐ CONTROL: with the list READABLE and that Hall not in it, the chip
     * shows. Without this, a gate that always withheld would pass above.
     */
    public function testAReadableHideListWithoutThatHallShowsTheChip(): void
    {
        \BCC\Core\Repositories\UserMetaRepository::$unreadableKeys = [];

        self::assertFalse(
            ProfileGroupVisibility::hidesPrimaryHall(self::OWNER, self::G_HALL, self::VIEWER)
        );
    }

    /**
     * ⭐ CONTROL for the case above. With the read WORKING and nothing
     * stored, the kinds the other rules allow still survive -- so that
     * assertion is about the failed read, not about `filter()` dropping
     * groups whatever happens.
     */
    public function testAWorkingReadWithNothingStoredKeepsTheGroups(): void
    {
        \BCC\Core\Repositories\UserMetaRepository::$unreadable = [];

        $out = self::ids(ProfileGroupVisibility::filter(self::allKinds(), self::OWNER, self::VIEWER));

        self::assertContains(self::G_PLAIN, $out, 'absent means ON, so a plain group survives');
        self::assertContains(self::G_HALL, $out);
    }

    /**
     * ⚠⚠ The exemption belongs to the VIEWER BEING SERVED, never to
     * whoever happens to be signed in.
     *
     * An admin can trigger a render composed FOR someone else -- a card
     * list built for one member while another is signed in, or an
     * author block deliberately composed for viewer 0 -- and the
     * request user's exemption must not travel with it. It did: the
     * filter read `viewerIsExemptFromVisibility()`, which asks about the
     * request's user whoever the viewer is, so an admin's request
     * published a member's hidden groups to a viewer entitled to none of
     * them.
     */
    public function testANonAdminViewerDoesNotInheritTheRequestUsersExemption(): void
    {
        // The REQUEST's user is an admin, the VIEWER is not.
        $GLOBALS['__bcc_pgv']['is_admin']    = true;
        $GLOBALS['__bcc_pgv']['admin_ids']   = [];
        $GLOBALS['__bcc_pgv']['show_groups'] = [self::OWNER => '0'];

        $out = self::ids(ProfileGroupVisibility::filter(self::allKinds(), self::OWNER, self::VIEWER));

        // Toggle off: halls survive, nothing else does.
        self::assertSame([self::G_HALL], $out);
    }

    // ── the toggle ──────────────────────────────────────────────────

    /**
     * ⚠ THE DEFAULT, and the one permissive default in profile privacy.
     * An untouched account (no meta row at all) keeps listing its groups,
     * which is what "default ON, matching today's behaviour" means.
     *
     * A signed-in viewer therefore sees the hall, the plain group and
     * both on-chain groups; only the secret one is withheld, because the
     * viewer is not a member of it.
     */
    public function testAbsentMetaMeansTheToggleIsOn(): void
    {
        $out = ProfileGroupVisibility::filter(self::allKinds(), self::OWNER, self::VIEWER);

        self::assertSame(
            [self::G_HALL, self::G_PLAIN, self::G_NFT, self::G_VALIDATOR],
            self::ids($out)
        );
    }

    /**
     * Toggle OFF: halls survive and NOTHING else does, including an
     * ordinary group. Halls are auto-provisioned one-per-chain with open
     * membership, so they disclose nothing — and keeping them is what
     * preserves the home-Hall chip on the profile header.
     */
    public function testToggleOffLeavesOnlyHalls(): void
    {
        $GLOBALS['__bcc_pgv']['show_groups'] = [self::OWNER => '0'];

        $out = ProfileGroupVisibility::filter(self::allKinds(), self::OWNER, self::VIEWER);

        self::assertSame([self::G_HALL], self::ids($out));
    }

    /** Toggle OFF and anonymous: same answer, halls only. */
    public function testToggleOffLeavesOnlyHallsForAnonymousToo(): void
    {
        $GLOBALS['__bcc_pgv']['show_groups'] = [self::OWNER => '0'];

        $out = ProfileGroupVisibility::filter(self::allKinds(), self::OWNER, self::ANON);

        self::assertSame([self::G_HALL], self::ids($out));
    }

    /**
     * The toggle reads as a boolean, so an explicit '1' is ON — not just
     * "anything that isn't '0'". Guards against a truthiness slip that
     * would make the stored value meaningless.
     */
    public function testAnExplicitOneIsOn(): void
    {
        $GLOBALS['__bcc_pgv']['show_groups'] = [self::OWNER => '1'];

        self::assertCount(
            4,
            ProfileGroupVisibility::filter(self::allKinds(), self::OWNER, self::VIEWER)
        );
    }

    // ── on-chain positions are signed-in only ───────────────────────

    /**
     * ⚠⚠ THE HEADLINE OF F-270. Holder and delegator membership discloses
     * an on-chain FINANCIAL position — that this person holds a
     * qualifying NFT on a named chain, that they delegate to a named
     * validator — and the rows carry the chain slug. Anonymous readers
     * never see them, even with the toggle ON.
     *
     * Asserted with the toggle at its permissive default, which is the
     * state in which a missing condition would leak.
     */
    public function testAnonymousNeverSeesHolderOrDelegatorGroups(): void
    {
        $out = ProfileGroupVisibility::filter(self::allKinds(), self::OWNER, self::ANON);

        self::assertSame([self::G_HALL, self::G_PLAIN], self::ids($out));
    }

    /** The same groups ARE shown once the viewer is signed in. */
    public function testASignedInViewerSeesHolderAndDelegatorGroups(): void
    {
        $out = ProfileGroupVisibility::filter(self::allKinds(), self::OWNER, self::VIEWER);

        self::assertContains(self::G_NFT, self::ids($out));
        self::assertContains(self::G_VALIDATOR, self::ids($out));
    }

    // ── secret groups (F-323) ───────────────────────────────────────

    /**
     * ⚠⚠ THE F-323 FIX. A secret group is one PeepSo hides from the
     * directory and from non-members everywhere else. Before this, the
     * user view-model's `halls` field published it to any profile
     * reader.
     */
    public function testASignedInNonMemberNeverSeesASecretGroup(): void
    {
        $out = ProfileGroupVisibility::filter(self::allKinds(), self::OWNER, self::VIEWER);

        self::assertNotContains(self::G_SECRET, self::ids($out));
    }

    /** A fellow member of the secret group does see it. */
    public function testAFellowSecretMemberSeesIt(): void
    {
        $GLOBALS['__bcc_pgv']['memberships'] = [self::G_SECRET => true];

        $out = ProfileGroupVisibility::filter(self::allKinds(), self::OWNER, self::VIEWER);

        self::assertContains(self::G_SECRET, self::ids($out));
    }

    /**
     * Anonymous is never a member, so the membership query must not even
     * be attempted for them — and the secret group is still dropped.
     */
    public function testAnonymousIsNeverAskedAboutMembership(): void
    {
        $out = ProfileGroupVisibility::filter(self::allKinds(), self::OWNER, self::ANON);

        self::assertNotContains(self::G_SECRET, self::ids($out));
        self::assertSame([], $GLOBALS['__bcc_pgv']['membership_calls']);
    }

    /**
     * ⚠ FAIL-CLOSED. An empty membership map — whether the viewer really
     * is in none of them or the query failed — drops every secret group.
     * Hiding one the viewer could have seen is the harmless direction.
     */
    public function testAnEmptyMembershipAnswerDropsEverySecretGroup(): void
    {
        $contexts = [
            self::G_SECRET => self::ctx(self::G_SECRET, GroupType::User, PeepSoPrivacy::Secret),
            600            => self::ctx(600, GroupType::User, PeepSoPrivacy::Secret),
        ];

        self::assertSame(
            [],
            ProfileGroupVisibility::filter($contexts, self::OWNER, self::VIEWER)
        );
    }

    // ── the membership query itself ─────────────────────────────────

    /**
     * ⚠⚠ THE QUERY ASKS ABOUT THE VIEWER, NEVER THE OWNER. Passing the
     * owner's id would answer "is the owner in their own secret group",
     * which is always yes — so every secret group would be published to
     * everyone. The bug would be invisible to a result-only assertion
     * because the result would look generous rather than wrong.
     */
    public function testTheMembershipQueryAsksAboutTheViewer(): void
    {
        ProfileGroupVisibility::filter(self::allKinds(), self::OWNER, self::VIEWER);

        $calls = $GLOBALS['__bcc_pgv']['membership_calls'];
        self::assertCount(1, $calls, 'one batched read, not one per group');
        self::assertSame(self::VIEWER, $calls[0]['viewer']);
    }

    /**
     * The in-memory drops run BEFORE the query, so it is asked only
     * about secret groups that actually survived them. With the toggle
     * OFF nothing but halls survives, so there is no query at all.
     */
    public function testTheQueryOnlySeesSurvivingSecretGroups(): void
    {
        $GLOBALS['__bcc_pgv']['show_groups'] = [self::OWNER => '0'];

        ProfileGroupVisibility::filter(self::allKinds(), self::OWNER, self::VIEWER);

        self::assertSame(
            [],
            $GLOBALS['__bcc_pgv']['membership_calls'],
            'a secret group already dropped by the toggle must not be queried'
        );
    }

    /** Asked about exactly the secret ids, not every group on the profile. */
    public function testTheQueryIsScopedToSecretGroupIds(): void
    {
        ProfileGroupVisibility::filter(self::allKinds(), self::OWNER, self::VIEWER);

        self::assertSame(
            [self::G_SECRET],
            $GLOBALS['__bcc_pgv']['membership_calls'][0]['ids']
        );
    }

    // ── degenerate inputs ───────────────────────────────────────────

    /** An empty profile is an empty list, never an error. */
    public function testNoGroupsIsAnEmptyList(): void
    {
        self::assertSame([], ProfileGroupVisibility::filter([], self::OWNER, self::VIEWER));
    }

    /**
     * A zero owner id cannot be privacy-classified, so it resolves to
     * nothing rather than to everything.
     */
    public function testAZeroOwnerYieldsNothing(): void
    {
        self::assertSame([], ProfileGroupVisibility::filter(self::allKinds(), 0, self::VIEWER));
    }

    /** Keys are preserved, so callers can intersect by group id. */
    public function testKeysArePreserved(): void
    {
        $out = ProfileGroupVisibility::filter(self::allKinds(), self::OWNER, self::VIEWER);

        self::assertArrayHasKey(self::G_HALL, $out);
        self::assertSame(self::G_HALL, $out[self::G_HALL]->groupId);
    }

    // ── F-341 PR 3: hiding ONE Hall inside a shown Halls section ────────

    /** Hide a list of group ids for the wall owner. */
    private static function hideForOwner(mixed $value): void
    {
        $GLOBALS['__bcc_pgv']['hidden_halls'] = [self::OWNER => $value];
    }

    /**
     * ⭐ The feature: an individually hidden Hall is dropped for another
     * viewer while every other group is untouched.
     */
    public function testAHiddenHallIsDroppedForAnotherViewer(): void
    {
        self::hideForOwner([self::G_HALL]);

        $ids = self::ids(ProfileGroupVisibility::filter(self::allKinds(), self::OWNER, self::VIEWER));

        self::assertNotContains(self::G_HALL, $ids, 'the hidden Hall must not be published');
        self::assertContains(self::G_PLAIN, $ids, 'nothing else was hidden');
        self::assertContains(self::G_NFT, $ids);
    }

    /**
     * ⭐ CONTROL. The owner sees the Hall they hid — they chose the
     * setting and must be able to see what it is hiding. Without this, a
     * rule that dropped every Hall from everyone would pass the test
     * above.
     */
    public function testTheOwnerStillSeesAHallTheyHid(): void
    {
        self::hideForOwner([self::G_HALL]);

        $ids = self::ids(ProfileGroupVisibility::filter(self::allKinds(), self::OWNER, self::OWNER));

        self::assertContains(self::G_HALL, $ids);
    }

    /** ⭐ CONTROL. An admin keeps the §F-02 exemption here too. */
    public function testAnAdminStillSeesAHiddenHall(): void
    {
        $GLOBALS['__bcc_pgv']['admin_ids'] = [self::VIEWER];
        self::hideForOwner([self::G_HALL]);

        $ids = self::ids(ProfileGroupVisibility::filter(self::allKinds(), self::OWNER, self::VIEWER));

        self::assertContains(self::G_HALL, $ids);
    }

    /**
     * ⭐ CONTROL, and the one that protects every existing profile: an
     * untouched hide list changes nothing. Absent meta means NOTHING is
     * hidden, not "hide everything", so no account changes until its
     * owner opts out.
     */
    public function testAnUntouchedHideListChangesNothing(): void
    {
        // Keyed by GROUP id — the viewer is a member of the secret group,
        // so it survives rule 2 and the count is about the hide list alone.
        $GLOBALS['__bcc_pgv']['memberships'] = [self::G_SECRET => true];

        $ids = self::ids(ProfileGroupVisibility::filter(self::allKinds(), self::OWNER, self::VIEWER));

        self::assertContains(self::G_HALL, $ids);
        self::assertCount(5, $ids, 'every kind survives an untouched hide list');
    }

    /**
     * ⚠ THE INTERACTION THAT IS EASY TO GET BACKWARDS. Per-Hall hiding is
     * NOT dominated by the "show my groups" toggle. Toggle OFF leaves
     * Halls — and only Halls — visible, so with it off the hidden ones
     * are the only choice still doing any work. Both must apply.
     */
    public function testPerHallHidingAlsoAppliesWithTheGroupsToggleOff(): void
    {
        $GLOBALS['__bcc_pgv']['show_groups'] = [self::OWNER => '0'];
        self::hideForOwner([self::G_HALL]);

        $ids = self::ids(ProfileGroupVisibility::filter(self::allKinds(), self::OWNER, self::VIEWER));

        self::assertSame([], $ids, 'toggle off leaves only Halls, and that Hall is hidden');
    }

    /**
     * ⭐ SCOPE CONTROL. The list is `bcc_hidden_hall_ids` and is scoped to
     * Halls, so a NON-Hall group whose id happens to be in it is NOT
     * dropped. If this ever becomes "hide any group", that is a decision
     * to take deliberately — and the meta name has to change with it.
     */
    public function testOnlyHallsAreHiddenByTheHallList(): void
    {
        self::hideForOwner([self::G_PLAIN]);

        $ids = self::ids(ProfileGroupVisibility::filter(self::allKinds(), self::OWNER, self::VIEWER));

        self::assertContains(self::G_PLAIN, $ids, 'a non-Hall id in the Hall list hides nothing');
        self::assertContains(self::G_HALL, $ids);
    }

    /**
     * A corrupt row must not blank a profile. Non-array meta reads as
     * "nothing hidden" — the permissive direction — because the write
     * path is the only thing that may hide a Hall and it validates.
     */
    public function testAMalformedHideListMeansNothingIsHidden(): void
    {
        self::hideForOwner('not-an-array');

        $ids = self::ids(ProfileGroupVisibility::filter(self::allKinds(), self::OWNER, self::VIEWER));

        self::assertContains(self::G_HALL, $ids);
    }

    /**
     * Junk INSIDE the list is skipped rather than fatal, and a numeric
     * string still hides: WordPress round-trips a serialized list and the
     * values can come back as strings.
     */
    public function testJunkEntriesAreIgnoredAndNumericStringsStillHide(): void
    {
        $GLOBALS['__bcc_pgv']['memberships'] = [self::G_SECRET => true];
        // ⚠ The int form is deliberately ABSENT: the numeric STRING must be
        // the only thing that can hide this Hall, or dropping string
        // support would still pass (it did — a surviving mutation caught it).
        self::hideForOwner([0, -5, 'abc', null, (string) self::G_HALL]);

        $ids = self::ids(ProfileGroupVisibility::filter(self::allKinds(), self::OWNER, self::VIEWER));

        self::assertNotContains(self::G_HALL, $ids, 'a numeric-string id still hides');
        self::assertCount(4, $ids, 'and nothing else was dropped by the junk');
    }

    // ── F-401: the home-Hall CHIP, not the list ──────────────────────
    //
    // `primary_hall` is the same membership fact as one row of the list
    // above, published as a single field on the directory card, the
    // member card and the profile header. Rule 4 drops it from the
    // LIST; until F-401 the chip answered to nothing, so a member who
    // hid their home Hall still had it rendered in the most prominent
    // place it appears.

    /**
     * ⭐ THE FEATURE. The hidden Hall is the member's primary, and the
     * chip is withheld from another viewer.
     */
    public function testAHiddenPrimaryHallIsWithheldFromAnotherViewer(): void
    {
        self::hideForOwner([self::G_HALL]);

        self::assertTrue(
            ProfileGroupVisibility::hidesPrimaryHall(self::OWNER, self::G_HALL, self::VIEWER)
        );
    }

    /**
     * ⭐ CONTROL. The owner keeps their own chip. They chose the setting
     * and the settings screen must not lie to them about what it did.
     */
    public function testTheOwnerStillSeesTheirOwnHiddenChip(): void
    {
        self::hideForOwner([self::G_HALL]);

        self::assertFalse(
            ProfileGroupVisibility::hidesPrimaryHall(self::OWNER, self::G_HALL, self::OWNER)
        );
    }

    /** ⭐ CONTROL. The §F-02 admin exemption reaches the chip too. */
    public function testAnAdminStillSeesAHiddenChip(): void
    {
        $GLOBALS['__bcc_pgv']['admin_ids'] = [self::VIEWER];
        self::hideForOwner([self::G_HALL]);

        self::assertFalse(
            ProfileGroupVisibility::hidesPrimaryHall(self::OWNER, self::G_HALL, self::VIEWER)
        );
    }

    /**
     * ⭐ CONTROL, and the anti-vacuity one. An untouched account keeps
     * its chip: a rule that answered TRUE unconditionally would satisfy
     * the feature test above and blank the chip on every profile in the
     * system.
     */
    public function testAnUntouchedHideListLeavesTheChipAlone(): void
    {
        self::assertFalse(
            ProfileGroupVisibility::hidesPrimaryHall(self::OWNER, self::G_HALL, self::VIEWER)
        );
    }

    /**
     * An anonymous reader is refused it as well. The chip is rendered on
     * signed-out profile views, so a rule keyed on `$viewerId > 0` would
     * have left it visible to exactly the widest audience.
     */
    public function testAnAnonymousViewerIsAlsoRefusedTheChip(): void
    {
        self::hideForOwner([self::G_HALL]);

        self::assertTrue(
            ProfileGroupVisibility::hidesPrimaryHall(self::OWNER, self::G_HALL, self::ANON)
        );
    }

    /**
     * ⭐ The rule is keyed on the ID, not on "this member hid SOMETHING".
     * Hiding one Hall must not blank the chip of a member whose primary
     * is a different Hall — that is the difference between a deny list
     * and a kill switch.
     */
    public function testHidingOneHallDoesNotWithholdADifferentPrimary(): void
    {
        self::hideForOwner([self::G_HALL]);

        self::assertFalse(
            ProfileGroupVisibility::hidesPrimaryHall(self::OWNER, self::G_PLAIN, self::VIEWER)
        );
    }

    /**
     * A numeric STRING in the stored list still hides the chip —
     * WordPress round-trips a serialized list and the ints can come back
     * as strings. The int form is deliberately absent so string support
     * is the only thing that can make this pass.
     */
    public function testANumericStringStoredIdStillWithholdsTheChip(): void
    {
        self::hideForOwner([(string) self::G_HALL]);

        self::assertTrue(
            ProfileGroupVisibility::hidesPrimaryHall(self::OWNER, self::G_HALL, self::VIEWER)
        );
    }

    /**
     * ⚠ A corrupt stored row hides NOTHING rather than everything. Same
     * direction as {@see ProfileAccess::hiddenHallIds()}: a bad meta row
     * must not blank a member's profile.
     */
    public function testAMalformedHideListLeavesTheChipAlone(): void
    {
        self::hideForOwner('not-an-array');

        self::assertFalse(
            ProfileGroupVisibility::hidesPrimaryHall(self::OWNER, self::G_HALL, self::VIEWER)
        );
    }

    /**
     * Degenerate ids answer FALSE, so a member with no primary Hall (the
     * pointer absent, resolved to 0) is never reported as hiding one.
     */
    public function testDegenerateIdsAreNotTreatedAsHidden(): void
    {
        self::hideForOwner([self::G_HALL]);

        self::assertFalse(
            ProfileGroupVisibility::hidesPrimaryHall(self::OWNER, 0, self::VIEWER),
            'no primary Hall is not a hidden primary Hall'
        );
        self::assertFalse(
            ProfileGroupVisibility::hidesPrimaryHall(0, self::G_HALL, self::VIEWER),
            'no owner resolves to nothing hidden'
        );
    }
}
