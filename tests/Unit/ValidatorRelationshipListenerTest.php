<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\NotificationDispatcher;
use BCC\Trust\Core\Support\NotificationType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The WordPress end of the validator relationship bells: the registration
 * and the listener, exercised THROUGH the hook.
 *
 * ── WHY THIS FILE EXISTS ────────────────────────────────────────────────
 * ValidatorRelationshipBellsTest calls the dispatcher method directly, so it
 * cannot see either of the two things only WordPress does: slice the
 * arguments to the accepted-args count the registration asked for, and hand
 * them to the listener. With that count at SIX the actor kind never arrives:
 * every member unlink rings every administrator again and the re-verify
 * sweep bells the member twice — and every test in that file still passes,
 * because none of them goes through the hook. Raised in review of F-644.
 *
 * `do_action()` here slices the way `wp-includes/plugin.php` does, so the
 * count is under test rather than merely recorded.
 */
#[CoversClass(NotificationDispatcher::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorRelationshipListenerTest extends TestCase
{
    private const HOOK = 'bcc_validator_relationship_changed';

    private const STAFF  = 1;
    private const ADMIN2 = 2;
    private const MEMBER = 9;
    private const PAGE   = 501;
    private const LINK   = 77;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/validator-relationship-listener-stubs.php';
        require_once __DIR__ . '/../Stubs/mention-audience-stubs.php';
        if (!function_exists('get_users')) {
            eval('function get_users(array $args = []): array { return ($args["role"] ?? "") === "administrator" ? ["1", "2"] : []; }');
        }
        if (!function_exists('get_the_title')) {
            eval('function get_the_title(int $postId): string { return "Iqlusion"; }');
        }

        // Plugin::instance() builds the REAL collaborator graph, unlike
        // ValidatorRelationshipBellsTest's reflection-built dispatcher, and
        // TableRegistry reads `$wpdb->prefix` while it does. Nothing here
        // queries: a bell is recorded by the PeepSo stub, not by wpdb.
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
        };

        $GLOBALS['__bcc_vrl'] = ['hooks' => []];
        $GLOBALS['__bcc_mna'] = ['meta' => [], 'unmentionable' => [], 'bells' => [], 'pushes' => [], 'logs' => []];
        foreach ([self::STAFF, self::ADMIN2, self::MEMBER] as $id) {
            $GLOBALS['__bcc_mna']['meta'][$id] = ['bcc_handle' => 'member' . $id];
        }

        NotificationDispatcher::registerRelationshipListener();
    }

    /** @return array{callback: mixed, priority: int, accepted: int} */
    private static function registration(): array
    {
        $listeners = $GLOBALS['__bcc_vrl']['hooks'][self::HOOK] ?? [];
        self::assertCount(1, $listeners, 'exactly one registration from registerRelationshipListener()');

        return $listeners[0];
    }

    /** @return list<array{int, int, string, int}> [to, from, type, external_id] */
    private static function bells(): array
    {
        return array_values(array_map(
            static fn (array $b): array => [(int) $b['to'], (int) $b['from'], (string) $b['type'], (int) $b['external_id']],
            $GLOBALS['__bcc_mna']['bells']
        ));
    }

    /**
     * The registration asks for as many arguments as the listener declares.
     *
     * Asserted as an EQUALITY against reflection, not only against the
     * literal 8: a parameter added to the listener without bumping the
     * count would otherwise leave the new one permanently at its default,
     * which is the same silent failure in a new coat.
     */
    public function testTheRegistrationAsksForAsManyArgumentsAsTheListenerDeclares(): void
    {
        $registration = self::registration();
        $listener     = new \ReflectionMethod(NotificationDispatcher::class, 'onRelationshipChangedHook');

        self::assertSame([NotificationDispatcher::class, 'onRelationshipChangedHook'], $registration['callback']);
        self::assertSame(10, $registration['priority']);
        self::assertSame(8, $registration['accepted']);
        self::assertSame(
            $listener->getNumberOfParameters(),
            $registration['accepted'],
            'the accepted-args count and the listener signature must not drift apart'
        );
    }

    /**
     * Fired with seven arguments, the actor kind reaches the dispatcher: the
     * member hears their ownership ended and no administrator does.
     *
     * ⚠ This is the case that fails if the count goes back to six. The
     * seventh argument would be sliced off, the listener's default would
     * make it a staff end, and three bells would ring instead of one.
     */
    public function testFiringTheHookWithSevenArgumentsRingsTheMemberAlone(): void
    {
        do_action(self::HOOK, 'owner_revoked', self::PAGE, self::MEMBER, self::MEMBER, self::LINK, [], 'member');

        self::assertSame(
            [[self::MEMBER, self::MEMBER, NotificationType::VALIDATOR_OWNERSHIP_REMOVED, self::PAGE]],
            self::bells(),
            'the member alone, as a self-notification'
        );
    }

    /**
     * A system end rings nobody here — the sweep tells the member through
     * CLAIM_BADGE_REMOVED instead. Also a second reading of the seventh
     * argument, with an outcome a sliced call could not produce: six
     * arguments would ring three bells, not none.
     */
    public function testFiringTheHookWithASystemKindRingsNobody(): void
    {
        do_action(self::HOOK, 'owner_revoked', self::PAGE, self::MEMBER, null, self::LINK, [], 'system');

        self::assertSame([], self::bells());
    }

    /** F-648: the eighth argument, the reason, reaches the dispatcher through the registration. */
    public function testFiringTheHookWithAChainSideReasonRingsAdministrators(): void
    {
        foreach (['owner_key_changed', 'validator_row_gone', 'operator_address_mismatch'] as $reason) {
            $GLOBALS['__bcc_mna']['bells'] = [];

            do_action(self::HOOK, 'owner_revoked', self::PAGE, self::MEMBER, null, self::LINK, [], 'system', $reason);

            self::assertSame([self::STAFF, self::ADMIN2], array_column(self::bells(), 0), $reason);
        }
    }

    public function testAnUnrecognisedReasonRingsNobody(): void
    {
        self::assertNull(NotificationDispatcher::normaliseReason('not_a_reason'));

        do_action(self::HOOK, 'owner_revoked', self::PAGE, self::MEMBER, null, self::LINK, [], 'system', 'not_a_reason');

        self::assertSame([], self::bells());
    }

    /**
     * The staff paths pass six arguments and no kind at all, which must stay
     * exactly what it always was: every administrator, plus the member.
     *
     * This is the anti-vacuity control for the two cases above. Without it,
     * a listener that silenced everything would pass them both.
     */
    public function testFiringTheHookWithoutAnActorKindStillRingsAdministrators(): void
    {
        do_action(self::HOOK, 'owner_revoked', self::PAGE, self::MEMBER, self::STAFF, self::LINK, []);

        self::assertSame([
            [self::STAFF, self::STAFF, NotificationType::VALIDATOR_OWNER_REVOKED, self::PAGE],
            [self::ADMIN2, self::STAFF, NotificationType::VALIDATOR_OWNER_REVOKED, self::PAGE],
            [self::MEMBER, self::MEMBER, NotificationType::VALIDATOR_OWNERSHIP_REMOVED, self::PAGE],
        ], self::bells());
    }

    /**
     * The hook is public, so an unrecognised kind is treated as ABSENT —
     * the staff default — rather than silencing anyone. Asserted at the
     * normaliser and then through the hook, so the two cannot disagree.
     */
    public function testAnUnrecognisedActorKindIsTreatedAsAbsent(): void
    {
        self::assertNull(NotificationDispatcher::normaliseActorKind('admin'));
        self::assertNull(NotificationDispatcher::normaliseActorKind('MEMBER'), 'the match is case-sensitive');
        self::assertNull(NotificationDispatcher::normaliseActorKind(''));
        self::assertNull(NotificationDispatcher::normaliseActorKind(null));

        do_action(self::HOOK, 'owner_revoked', self::PAGE, self::MEMBER, self::STAFF, self::LINK, [], 'admin');

        self::assertCount(3, self::bells(), 'an unknown kind loses no notification: administrators and the member');
    }

    /**
     * The boot file still calls the registrar, at FILE SCOPE.
     *
     * ⚠ This closes the one hole moving the registration out of
     * bcc-trust.php opens: every case above calls
     * registerRelationshipListener() itself, so deleting the boot-file line
     * would silence the hook in production with the whole file still green.
     * A token walk is the only way to see a call in a file no test executes,
     * which is what BootFileScope exists for (F-581). File scope matters
     * too: inside a hook callback the listener would be registered later
     * than the service that fires it.
     */
    public function testTheBootFileRegistersTheListenerAtFileScope(): void
    {
        $calls = \BCC\Trust\Tests\Support\BootFileScope::calls(
            'bcc-trust.php',
            '\BCC\Trust\Core\Services\NotificationDispatcher',
            'registerRelationshipListener'
        );

        self::assertSame([true], $calls, 'exactly one call, at file scope');
    }

    /** The three documented kinds pass through unchanged. */
    public function testTheThreeDocumentedKindsSurviveNormalisation(): void
    {
        self::assertSame('member', NotificationDispatcher::normaliseActorKind('member'));
        self::assertSame('staff', NotificationDispatcher::normaliseActorKind('staff'));
        self::assertSame('system', NotificationDispatcher::normaliseActorKind('system'));
    }
}
