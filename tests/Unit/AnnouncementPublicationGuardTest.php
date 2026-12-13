<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Tests\Support\GateOrder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Reconciler arm C — the structural guarantees, asserted over source.
 *
 * Domain behavior is exercised by AnnouncementMemberWriteLifecycleTest with
 * explicit WordPress/driver doubles. This class proves static hook placement,
 * ordering and absences. Actual installed WordPress functions/hooks and final
 * human staging remain separate required evidence; no native boot is implied.
 */
#[Group('unit')]
final class AnnouncementPublicationGuardTest extends TestCase
{
    private const GUARD  = 'app/Domain/Core/Announcements/AnnouncementPublicationGuard.php';
    private const BOOT   = 'bcc-trust.php';
    private const PLUGIN = 'app/Domain/Core/Plugin.php';

    private static function src(string $rel): string
    {
        $path = dirname(__DIR__, 2) . '/' . $rel;
        $s    = file_get_contents($path);

        self::assertIsString($s, 'could not read ' . $rel);
        self::assertGreaterThan(500, strlen($s), $rel . ' is implausibly short — wrong path?');

        return $s;
    }

    private static function code(string $rel): string
    {
        $out = '';
        foreach (token_get_all(self::src($rel)) as $t) {
            if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $out .= is_array($t) ? $t[1] : $t;
        }

        return $out;
    }

    /**
     * ⚠⚠ REGISTERED AT BOOT, NOT IN THE REST ROUTE REGISTRATION.
     *
     * This case exists because the guard's first placement was inside
     * `Plugin::registerRoutes()`, which runs on `rest_api_init`. wp-cron is NOT
     * a REST request, so on the real scheduled path the guard would never have
     * hooked at all — `has_action()` returned false and the cron probe caught
     * it. A unit test cannot call `has_action()` without WordPress, so the
     * placement itself is pinned instead.
     */
    public function testTheGuardRegistersAtBootAndNotInTheRestRouteRegistration(): void
    {
        $boot = self::code(self::BOOT);
        self::assertStringContainsString(
            'AnnouncementPublicationGuard::register()',
            $boot,
            'the guard must register at plugin boot, where wp-cron can see it'
        );

        $plugin = self::code(self::PLUGIN);
        self::assertStringNotContainsString(
            'AnnouncementPublicationGuard::register()',
            $plugin,
            'registering in Plugin.php means REST-only, so cron would never fire the guard'
        );
    }

    /**
     * ⚠⚠ THE VETO MUST OUTRANK CORE. `check_and_publish_future_post()` is
     * hooked on `publish_future_post` at priority 10 and returns early unless
     * `post_status === 'future'`. Blocking at priority 1 therefore prevents
     * publication outright — there is no window in which the row is public.
     * At priority 10 or later the guard would only ever revert, which is
     * strictly weaker.
     */
    public function testTheVetoIsHookedBeforeCoresOwnPublisher(): void
    {
        $code = self::code(self::GUARD);

        self::assertMatchesRegularExpression(
            "/add_action\(\s*'publish_future_post'\s*,\s*\[self::class,\s*'vetoScheduledPublication'\]\s*,\s*1\s*,/",
            $code,
            'the veto must be registered at priority 1, ahead of core at 10'
        );
    }

    /** The backstop catches paths that are not the cron. */
    public function testABackstopCoversGenericTransitions(): void
    {
        $code = self::code(self::GUARD);

        self::assertStringContainsString("add_action('transition_post_status'", $code);
        self::assertStringContainsString('onTransition', $code);
    }

    /**
     * ⚠ The guard is registered OUTSIDE the feature switch, deliberately.
     * Gating it on the switch would mean turning the feature off between
     * scheduling and the due instant REMOVES the guard — so switching off
     * would open a publication path. Proved live in the cron probe (§10).
     */
    public function testTheGuardIsNotGatedOnTheFeatureSwitch(): void
    {
        $code = self::code(self::GUARD);

        self::assertStringNotContainsString('AnnouncementFeature', $code);
        self::assertStringNotContainsString('isEnabled', $code);
        self::assertStringNotContainsString('bcc_announcements_enabled', $code);
    }

    /**
     * ⚠⚠ MARKER FIRST, THEN STATUS. The publication marker is visibility
     * predicate 3: once it is gone the row cannot be public even if a
     * concurrent write puts the status back to `publish`. Reverting the status
     * first would leave a window in the opposite direction.
     */
    public function testTheMarkerIsStrippedBeforeTheStatusIsReverted(): void
    {
        $code  = self::code(self::GUARD);
        $start = strpos($code, 'function block(');
        self::assertIsInt($start, 'block() not found');
        $body = substr($code, $start, 1800);

        $marker = strpos($body, 'META_AUTHORIZED_AT');
        $status = strpos($body, 'forceStatus(');
        $blockA = strpos($body, 'META_BLOCKED_AT');

        self::assertIsInt($marker, 'block() must delete the publication marker');
        self::assertIsInt($status, 'block() must take the row out of a public status');
        self::assertIsInt($blockA, 'block() must stamp the blocked marker');

        self::assertLessThan($status, $marker, 'the marker must be removed BEFORE the status is reverted');
        self::assertLessThan($blockA, $status, 'the blocked marker is stamped last');
    }

    /**
     * ⚠ The status write goes through the REPOSITORY. §1 permits raw $wpdb only
     * there, and the guard is a forbidden layer — a mistake arch-guardrails
     * already caught once in this slice.
     */
    public function testTheStatusWriteIsDelegatedToTheRepository(): void
    {
        $code = self::code(self::GUARD);

        self::assertStringNotContainsString('global $wpdb', $code);
        self::assertStringNotContainsString('$wpdb->', $code);
        self::assertStringContainsString('AnnouncementRepository', $code);
        self::assertStringContainsString('forceStatus(', $code);
    }

    /**
     * ⚠⚠ THE AUTHORIZING USER, NOT THE CURRENT USER. On the cron path there is
     * no current user at all; using `get_current_user_id()` would make the
     * answer depend on who happened to trigger wp-cron.
     */
    public function testAuthorityIsCheckedForTheAuthorizingUserNotTheCurrentUser(): void
    {
        $code = self::code(self::GUARD);

        self::assertStringNotContainsString(
            'get_current_user_id',
            $code,
            'the cron has no current user; the marker names the authorizing user'
        );
        self::assertStringContainsString('META_AUTHORIZED_USER_ID', $code);
        self::assertStringContainsString('post_author', $code, 'the actual saved author is the actor');
        self::assertStringContainsString('PagePowerAccess::read(', $code);
        self::assertStringContainsString('AnnouncementVisibility::authorScopeMatches(', $code);
    }

    /** Static placement, including nested callback bodies; not native dispatch. */
    private static function method(string $name): string
    {
        return GateOrder::body(self::code(self::GUARD), $name);
    }

    /**
     * F-96: the marker write and the published event only happen on the
     * AUTHORIZED branch. Each of these tokens is already asserted to exist;
     * this pins their order, so moving affirm() or the do_action above the
     * stillAuthorized() check (or below the block) fails.
     *
     * @return iterable<string, array{string, string, string, bool}>
     */
    public static function authorizedOnlyWork(): iterable
    {
        yield 'locked promotion writes the marker' => ['publishDueUnderLock', 'self::affirm(', 'AnnouncementVisibility::authorScopeMatches(', true];
        yield 'transition fires the published event' => ['onTransition', "do_action('bcc_announcement_published'", 'if (self::stillAuthorized(', false];
    }

    #[DataProvider('authorizedOnlyWork')]
    public function testTheWorkSitsBehindTheAuthorityCheck(string $method, string $work, string $gateNeedle, bool $earlyRefusal): void
    {
        $body = self::method($method);

        $gate  = strpos($body, $gateNeedle);
        $act   = strpos($body, $work);
        $block = strpos($body, 'self::block(');

        self::assertIsInt($gate, $method . ': the authority check');
        self::assertIsInt($act, $method . ': the work');
        self::assertIsInt($block, $method . ': the refusal');
        self::assertLessThan($act, $gate, $method . ': the authority check must come first');
        if ($earlyRefusal) {
            self::assertLessThan($act, $block, $method . ': a scope refusal occurs before any marker write');
            self::assertStringContainsString('return;', substr($body, $block, $act - $block));
        } else {
            self::assertLessThan($block, $act, $method . ': the work is the authorized branch, before the refusal');
        }
    }

    /** Fresh power and immutable scope supply the answer; neither is optional. */
    public function testStillAuthorizedAnswersFromTheDecision(): void
    {
        self::assertStringContainsString('self::authorizedContext($post) !== null', self::method('stillAuthorized'));
        $body = self::method('authorizedContext');
        GateOrder::assertOrder($body, ['PagePowerAccess::read(', '->may(PageClaimRolePolicy::POWER_PUBLISH_ANNOUNCEMENTS)', 'AnnouncementRepository::attributionsFor(', 'AnnouncementVisibility::authorScopeMatches('], 'current publication authority');
        self::assertStringNotContainsString('return true;', $body);
    }

    /** An unreadable authority answer is not permission. */
    public function testAnUnreadableAuthorityAnswerFailsClosed(): void
    {
        $code  = self::code(self::GUARD);
        $start = strpos($code, 'function stillAuthorized(');
        self::assertIsInt($start);
        $body = substr($code, $start, 900);

        self::assertMatchesRegularExpression(
            '/catch\s*\([^)]*\)\s*\{\s*return\s+false;/s',
            $body,
            'a thrown authority check must return false, never true'
        );
        // A row with no page, or no user, cannot be authorized.
        self::assertStringContainsString('return false;', $body);
    }

    /**
     * ⚠ The blocked reason is COARSE on purpose. `claim_absent`,
     * `claim_ambiguous` and `not_claimer` are the authority's private
     * vocabulary (§4.32.11); surfacing them through the blocked state would
     * turn it into a disclosure channel. Proved live: an ambiguous claim and a
     * revoked claim both record `authority_lost`.
     */
    #[DataProvider('privateReasons')]
    public function testTheBlockedReasonNeverCarriesAPrivateDenialReason(string $private): void
    {
        self::assertStringNotContainsString($private, self::code(self::GUARD));
    }

    /** @return iterable<string, array{string}> */
    public static function privateReasons(): iterable
    {
        yield 'claim_absent'    => ['claim_absent'];
        yield 'claim_ambiguous' => ['claim_ambiguous'];
        yield 'not_claimer'     => ['not_claimer'];
        yield 'auth_required'   => ['auth_required'];
    }

    /** The reason set is closed and operator-facing. */
    public function testTheReasonSetIsClosed(): void
    {
        $code = self::code(self::GUARD);

        self::assertStringContainsString("REASON_AUTHORITY_LOST = 'authority_lost'", $code);
        self::assertStringContainsString("REASON_UNVERIFIABLE   = 'authority_unverifiable'", $code);
    }

    /**
     * ⚠ No engagement, no scoring, no auto-hide — the same absences the write
     * layer holds. A reconciler is a tempting place to "record" something.
     */
    #[DataProvider('forbiddenSymbols')]
    public function testTheGuardPerformsNoEngagementOrScoringWrite(string $symbol): void
    {
        self::assertStringNotContainsString($symbol, self::code(self::GUARD));
    }

    /** @return iterable<string, array{string}> */
    public static function forbiddenSymbols(): iterable
    {
        yield 'activity writer' => ['ActivityStreamWriter'];
        yield 'peepso writer'   => ['PeepSoActivityWriter'];
        yield 'stokes'          => ['Stoke'];
        yield 'helpful marks'   => ['HelpfulMark'];
        yield 'rank events'     => ['RankEvent'];
        yield 'score events'    => ['ScoreEvent'];
        yield 'auto hide'       => ['AutoHide'];
        yield 'feed'            => ['Feed'];
    }

    /**
     * ⚠ Clearing a block is only reachable from the write layer, AFTER a fresh
     * operator check. The guard exposes `clearBlock()` but must not call it
     * itself — a self-clearing reconciler would undo its own refusal.
     */
    public function testTheGuardNeverClearsItsOwnBlock(): void
    {
        $code = self::code(self::GUARD);

        self::assertStringContainsString('function clearBlock(', $code, 'the recovery hook must exist');
        // Exactly one occurrence: the declaration. No internal call site.
        self::assertSame(
            1,
            substr_count($code, 'clearBlock('),
            'clearBlock() must be declared and never called from inside the guard'
        );
    }

    /**
     * ⚠⚠ THE MARKER IS WRITTEN AT PROMOTION. This is the safeguard for the
     * measured interval exposure: a not-yet-public row must carry no
     * publication marker, so predicate 3 refuses for the whole window between
     * core's status write and the backstop.
     */
    public function testTheGuardWritesTheMarkerAtPromotionWhenAuthorityHolds(): void
    {
        $code = self::code(self::GUARD);

        self::assertStringContainsString('function affirm(', $code);
        self::assertStringContainsString('META_AUTHORIZED_AT', $code);

        // Runtime domain controls exercise this production chain with explicit
        // dependency doubles; actual WP functions/hooks are separate evidence.
        GateOrder::assertOrder(self::method('vetoScheduledPublication'), ['PagePowerAccess::write(', 'self::publishDueUnderLock('], 'scheduled page lock');
        GateOrder::assertOrder(self::method('publishDueUnderLock'), ['AnnouncementVisibility::authorScopeMatches(', 'self::withDeferredPublicationEvent(', 'self::affirm(', 'check_and_publish_future_post('], 'locked native promotion');
    }

    /**
     * ⚠⚠ LEAVING `publish` RETIRES THE MARKER. A demoted row that kept its
     * marker was measured as a real exposure (interval probe cases B and F).
     *
     * ⚠ This is NOT a post-publication revocation policy: it fires only when
     * something has already taken the row out of `publish`, and never
     * un-publishes anything.
     */
    public function testLeavingPublishRetiresTheMarker(): void
    {
        $code  = self::code(self::GUARD);
        $start = strpos($code, 'function onTransition(');
        self::assertIsInt($start);
        $body = substr($code, $start, 1600);

        self::assertMatchesRegularExpression(
            "/\\\$old\s*===\s*'publish'\s*&&\s*\\\$new\s*!==\s*'publish'/",
            $body,
            'the leaving-publish branch must exist'
        );
        self::assertStringContainsString('delete_post_meta', $body);
    }
    /** The pending cron event is cleared, or core retries and re-blocks forever. */
    public function testBlockingClearsThePendingCronEvent(): void
    {
        $code = self::code(self::GUARD);

        self::assertStringContainsString("wp_clear_scheduled_hook('publish_future_post'", $code);
    }
}
