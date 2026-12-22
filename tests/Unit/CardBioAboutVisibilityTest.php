<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\CardViewService;
use BCC\Trust\Core\Support\PlainTextFields;
use BCC\Trust\Core\Support\ProfileSectionVisibility;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * A member card's bio follows that member's About visibility (F-341).
 *
 * ## The rule
 *
 * One accessor answers for every surface: `ProfileSectionVisibility`.
 * The profile returns `bio` as a documented `null` when About is not
 * visible to the viewer; the card returns `''`, which is what the card
 * shape uses for "no bio" on every kind. Same question, same answer,
 * two field types.
 *
 * ## What each level of this file can and cannot show
 *
 * ⚠ These tests drive `resolveMemberBio()` directly, by reflection. That
 * is the house pattern for this class — see
 * `MemberOpenDisputePermissionTest`, whose docblock gives the reason:
 * `CardViewService` has an eleven-dependency constructor, so a full
 * `getMemberCardByUserId()` build is not reachable in a unit test.
 *
 * ⇒ So these assertions prove the GATE'S BEHAVIOUR — including that the
 * real `ProfileSectionVisibility`, `ProfileAccess` and `PrivacySettings`
 * are consulted, since the stubs keep all three real and shim only
 * `get_user_meta`. They do NOT prove the WIRING: that the one call site
 * passes `$viewerId` through is covered by review of the diff, exactly as
 * `buildCard()`'s media lines were. Saying so beats implying otherwise.
 *
 * ⭐ The permissive-default case below is the anti-vacuity control. A gate
 * that hid every bio would satisfy every other assertion here.
 */
#[Group('unit')]
#[CoversClass(CardViewService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CardBioAboutVisibilityTest extends TestCase
{
    private const OWNER   = 501;
    private const VIEWER  = 902;
    private const BIO     = 'Delegator turned operator. Ask me about sentry nodes.';

    /** The raw meta key F-341 stores the About switch under. */
    private const SHOW_ABOUT = 'bcc_show_about_on_profile';

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__) . '/Stubs/profile-section-visibility-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/card-bio-about-gate-stubs.php';

        $GLOBALS['__bcc_psv'] = ['is_admin' => false, 'admin_ids' => [], 'meta' => []];
        \BCC\Core\Repositories\UserMetaRepository::$unreadable = [];
        \BCC\Core\Repositories\UserMetaRepository::$rows       = [];
    }

    /**
     * ⭐ ANTI-VACUITY CONTROL: an untouched setting means SHOWN.
     *
     * `showFlag()` treats an absent row as `true`, which is the "member
     * never opened the setting" case — the overwhelming majority. If this
     * failed, the change would be hiding everyone's bio.
     */
    public function testAnUntouchedSettingStillShowsTheBio(): void
    {
        self::assertSame(self::BIO, $this->bioFor(self::VIEWER));
    }

    public function testExplicitlyShownStillShowsTheBio(): void
    {
        $this->givenAboutSetting('1');

        self::assertSame(self::BIO, $this->bioFor(self::VIEWER));
    }

    /** About hidden: a stranger gets no bio. */
    public function testAHiddenAboutSectionWithholdsTheBioFromOthers(): void
    {
        $this->givenAboutSetting('0');

        self::assertSame('', $this->bioFor(self::VIEWER));
    }

    /**
     * And the owner still sees their own, so the settings surface can show
     * "you've hidden this" without lying to itself — `hides()` returns
     * false for a self-view, and this pins that we inherit it rather than
     * re-deciding it here.
     */
    public function testTheOwnerStillSeesTheirOwnHiddenBio(): void
    {
        $this->givenAboutSetting('0');

        self::assertSame(self::BIO, $this->bioFor(self::OWNER));
    }

    /**
     * An admin keeps the §F-02 exemption the rest of profile privacy
     * uses — and it is THIS VIEWER's exemption, so the fixture says the
     * viewer holds `manage_options`.
     */
    public function testAnAdminViewerKeepsTheVisibilityExemption(): void
    {
        $this->givenAboutSetting('0');
        $GLOBALS['__bcc_psv']['is_admin']  = true;
        $GLOBALS['__bcc_psv']['admin_ids'] = [self::VIEWER];

        self::assertSame(self::BIO, $this->bioFor(self::VIEWER));
    }

    /**
     * ⭐ AND AN ADMIN REQUEST DOES NOT EXEMPT A DIFFERENT VIEWER.
     *
     * A card list is where the two identities come apart: it is composed
     * for one member while another is signed in, and a fan-out build has
     * no current user at all. The exemption is the viewer's.
     */
    public function testAnAdminRequestDoesNotExemptADifferentViewer(): void
    {
        $this->givenAboutSetting('0');
        $GLOBALS['__bcc_psv']['is_admin']  = true;
        $GLOBALS['__bcc_psv']['admin_ids'] = [];

        self::assertSame('', $this->bioFor(self::VIEWER));
    }

    /**
     * ⭐ A FLAG THAT COULD NOT BE READ WITHHOLDS THE BIO.
     *
     * Card lists reach the flag through a batched meta prime, where a
     * plain `get_user_meta()` cannot tell "no row" from "not read". The
     * flag is read through `UserMetaRepository::valuesOrUnknown()` so
     * the two are distinguishable, and an untrusted read withholds.
     *
     * Stored as SHOWN, so only the failed read can withhold it.
     */
    public function testAnUnreadableFlagWithholdsTheBioFromOthers(): void
    {
        $this->givenAboutSetting('1');
        \BCC\Core\Repositories\UserMetaRepository::$unreadable[self::OWNER] = true;

        self::assertSame('', $this->bioFor(self::VIEWER));
    }

    /**
     * ⚠ … and the owner still gets their own. A transient read failure
     * must not blank the owner's own card.
     */
    public function testAnUnreadableFlagStillShowsTheOwnerTheirOwnBio(): void
    {
        \BCC\Core\Repositories\UserMetaRepository::$unreadable[self::OWNER] = true;

        self::assertSame(self::BIO, $this->bioFor(self::OWNER));
    }

    /**
     * ⚠ A signed-out viewer is `0`, and must be treated as "someone else",
     * not as the owner. `hides()` only exempts a self-view when
     * `$viewerId > 0`, and this is the case that would break if that
     * guard were dropped.
     */
    public function testASignedOutViewerIsWithheldToo(): void
    {
        $this->givenAboutSetting('0');

        self::assertSame('', $this->bioFor(0));
    }

    /** With About shown, an empty bio is still "" — no placeholder. */
    public function testNoBioIsStillEmptyWhenAboutIsVisible(): void
    {
        self::assertSame('', $this->bioFor(self::VIEWER, ''));
    }

    /**
     * ⚠ And the gate does not depend on this test's own constant: it is
     * the SAME accessor the profile calls. If the two ever diverged, this
     * would still pass while the surfaces disagreed — so it asserts
     * against `ProfileSectionVisibility` itself, not a copy of its rule.
     */
    public function testTheGateAgreesWithTheAccessorTheProfileUses(): void
    {
        $this->givenAboutSetting('0');

        self::assertTrue(
            ProfileSectionVisibility::hides(
                ProfileSectionVisibility::SECTION_ABOUT,
                self::OWNER,
                self::VIEWER
            ),
            'premise: the accessor itself must consider About hidden here'
        );
        self::assertSame('', $this->bioFor(self::VIEWER));
    }

    /**
     * ⭐ The card's bio is decoded ONCE on its way out. The card cuts the stored text as typed
     * and the response envelope reads every `bio` one more time, so what the card hands over
     * is escaped again and the single envelope pass returns the typed text. Stored `&amp;lt;3`
     * is the typed `&lt;3`; reading it twice would show `<3`.
     *
     * @return array<string, array{string, string}> stored text, text a member sees
     */
    public static function storedBios(): array
    {
        return [
            'an ampersand'                  => ['Fish &amp; chips', 'Fish & chips'],
            'a typed entity'                => ['I typed &amp;lt;3 here', 'I typed &lt;3 here'],
            'a typed entity of an ampersand' => ['AT&amp;amp;T', 'AT&amp;T'],
            'quotes and a less-than'        => ['say &quot;hi&quot; &lt;ok&gt;', 'say "hi" <ok>'],
            'plain text with no entity'     => ['No entities at all', 'No entities at all'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('storedBios')]
    public function testTheCardBioIsDecodedOnceThroughTheEnvelope(string $stored, string $seen): void
    {
        $card = ['bio' => $this->bioFor(self::VIEWER, $stored)];

        self::assertSame($seen, PlainTextFields::inResponse($card)['bio']);
    }

    private function givenAboutSetting(string $value): void
    {
        $GLOBALS['__bcc_psv']['meta'][self::OWNER][self::SHOW_ABOUT] = $value;
    }

    private function bioFor(int $viewerId, ?string $bio = null): string
    {
        $user = new \WP_User(self::OWNER, $bio ?? self::BIO);

        $resolve = new ReflectionMethod(CardViewService::class, 'resolveMemberBio');

        return (string) $resolve->invoke(null, $user, $viewerId);
    }
}
