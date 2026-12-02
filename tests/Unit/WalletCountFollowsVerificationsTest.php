<?php
/**
 * F-612 — the identity strip's Wallets row follows the VERIFICATIONS switch.
 *
 * ⚠⚠ THE RULE THESE TESTS PIN. The verified-wallet count is one of the
 * VERIFICATIONS section's facts, so it answers to that section's switch
 * everywhere it is published: the `verifications` block and the identity
 * strip built from the same count. Both are built in ONE response and
 * must agree there — a payload applying the switch in one place and not
 * the other would contradict itself, and that difference would itself be
 * a signal, distinguishing a HIDDEN section from an empty one.
 *
 * ⭐ THE FIX HAS NO NEW CODE PATH, and that is the point. A gated viewer
 * is passed `0`, so `buildIdentityMeta()`'s pre-existing `> 0` branch
 * omits the row and that viewer sees exactly what a member with no
 * verified wallet shows. No "hidden" marker is emitted, because a marker
 * would announce that there is something to hide. Two of the tests below
 * therefore pin that omission branch: it is load-bearing now, and a
 * well-meaning change to `>= 0` would start printing "0 linked" to the
 * very viewers the switch is for.
 *
 * ── What each half of this file can and cannot see ───────────────────
 *
 * The BEHAVIOURAL tests reach `buildIdentityMeta()` through reflection
 * and prove what it emits for a given count. They cannot see WHICH count
 * `compose()` hands it — the decision this bug was.
 *
 * The WIRING tests read `compose()`'s source with comments stripped
 * ({@see GateOrder::code()}, so no docblock mention can satisfy them) and
 * pin the decision: the switch is resolved before the strip is built, the
 * gated expression is what reaches it, and the SAME resolved boolean —
 * not a second evaluation — serves the `verifications` block.
 *
 * ⚠ STATIC, and deliberately scoped. `compose()` cannot be constructed in
 * a unit harness: it needs UserViewService, CardViewService,
 * ShiftLogService and the attestation service, and `getUser()` behind the
 * first of those has a dozen collaborators of its own. So these tests
 * prove the wiring is present and ORDERED, not that the gate is reached
 * on every runtime path. Only an integration test through the REST stack
 * could, and none exists for this surface today. Claiming more would be
 * the false confidence this kind of file exists to remove.
 *
 * ⚠ ONE EVALUATION IS A CORRECTNESS PROPERTY, not a query saving.
 * `UserMetaRepository::valuesOrUnknown()` memoizes per (user, key), so a
 * repeat `hides()` is ordinarily free — but an UNTRUSTED read memoizes
 * nothing by design (F-610), so separate evaluations can answer
 * differently within one response. `testTheSwitchIsResolvedOnce...` pins
 * that, and it is the test to keep if any is ever dropped.
 *
 * ⚠ SCOPE, so this file does not read as a bigger claim than it is: that
 * test counts evaluations inside `compose()`, which is the only claim it
 * can make. The CARD's copy of the count answers to the same switch
 * through `UserViewService::getSummary()`'s own `hides()` call, so a
 * `GET /users/:handle` response evaluates the switch twice. Unifying the
 * two reads is a follow-up, not this file's subject.
 */

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\MemberProfileComposer;
use BCC\Trust\Tests\Support\GateOrder;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class WalletCountFollowsVerificationsTest extends TestCase
{
    private const COMPOSER = 'app/Domain/Core/Services/MemberProfileComposer.php';

    /** A member with every other identity row populated. */
    private const BASE = [
        'joined_at'    => '2026-03-04T10:00:00+00:00',
        'primary_hall' => ['name' => 'Gulf Coast Hall'],
        'rank_label'   => 'Journeyman',
    ];

    /**
     * `buildIdentityMeta()` for a given already-gated count.
     *
     * @return list<array{label: string, value: string}>
     */
    private function strip(int $walletCount): array
    {
        $m = new ReflectionMethod(MemberProfileComposer::class, 'buildIdentityMeta');
        $m->setAccessible(true);
        /** @var list<array{label: string, value: string}> $out */
        $out = $m->invoke(null, self::BASE, $walletCount);

        return $out;
    }

    /**
     * @param list<array{label: string, value: string}> $items
     * @return list<string>
     */
    private static function labels(array $items): array
    {
        return array_map(static fn (array $i): string => $i['label'], $items);
    }

    /** @param list<array{label: string, value: string}> $items */
    private static function valueOf(array $items, string $label): ?string
    {
        foreach ($items as $item) {
            if ($item['label'] === $label) {
                return $item['value'];
            }
        }

        return null;
    }

    // ──────────────────────────────────────────────────────────────────
    // Behaviour of the strip itself
    // ──────────────────────────────────────────────────────────────────

    /**
     * ⭐ The gated viewer's strip. A zero count omits the row ENTIRELY —
     * no row, no "0 linked", no placeholder.
     */
    public function testAGatedCountEmitsNoWalletsRowAtAll(): void
    {
        $items = $this->strip(0);

        self::assertNotContains('Wallets', self::labels($items));
        self::assertNull(self::valueOf($items, 'Wallets'));
    }

    /**
     * ⚠ THE CONTROL that stops the one above passing vacuously. Gating
     * the count must drop ONE row, not flatten the strip: a fix that
     * returned `[]` for a gated viewer would satisfy every assertion in
     * the previous test while blanking Joined, Home Hall and Rank for
     * every visitor to a member who hid one section.
     */
    public function testGatingDropsOnlyTheWalletsRowAndLeavesTheStripIntact(): void
    {
        $gated   = $this->strip(0);
        $ungated = $this->strip(3);

        self::assertSame(['Joined', 'Home Hall', 'Rank'], self::labels($gated));
        self::assertSame(['Joined', 'Home Hall', 'Wallets', 'Rank'], self::labels($ungated));

        // Every surviving row is byte-identical between the two, so the
        // gate changes exactly one thing.
        $without = array_values(array_filter(
            $ungated,
            static fn (array $i): bool => $i['label'] !== 'Wallets'
        ));
        self::assertSame($gated, $without);
    }

    /**
     * ⚠ ANTI-VACUITY. Without this, "always omit the Wallets row" passes
     * everything above — and the row exists precisely so a visitor can
     * see that a member has verified wallets.
     */
    public function testAnUngatedCountStillPublishesTheRow(): void
    {
        self::assertSame('3 linked', self::valueOf($this->strip(3), 'Wallets'));
        self::assertSame('1 linked', self::valueOf($this->strip(1), 'Wallets'));
    }

    /**
     * ⭐ THE PRIVACY PROPERTY. A viewer the section is hidden from must
     * receive what a member with no verified wallet sends, so the strip
     * cannot be used to distinguish "hidden" from "none" — the
     * distinction a `hidden: true` marker or a "0 linked" row would hand
     * over for free.
     *
     * This pins the `> 0` branch the fix leans on. Relax it to `>= 0` and
     * a gated viewer starts receiving a "0 linked" row — which announces
     * the section rather than omitting it.
     */
    public function testAHiddenSectionLeavesNoTraceInTheStrip(): void
    {
        $items = $this->strip(0);

        self::assertNotSame([], $items, 'the strip must still carry its other rows');

        foreach ($items as $item) {
            // No extra key a client could read as "there is something here".
            self::assertSame(['label', 'value'], array_keys($item));
            // And no wallet wording at all: not a row, not "0 linked".
            self::assertStringNotContainsStringIgnoringCase('wallet', $item['label']);
            self::assertStringNotContainsStringIgnoringCase('linked', $item['value']);
        }
    }

    // ──────────────────────────────────────────────────────────────────
    // The decision in compose(): which count the strip is handed
    // ──────────────────────────────────────────────────────────────────

    /**
     * ⭐ THE GATE, AND ITS ORDER. Presence alone is not protection: the
     * switch resolved AFTER the strip is built protects nothing.
     */
    public function testComposeResolvesTheSwitchBeforeBuildingTheStrip(): void
    {
        $body = GateOrder::body(GateOrder::code(self::COMPOSER), 'compose');

        GateOrder::assertOrder(
            $body,
            [
                '$hidesVerifications',
                'ProfileSectionVisibility::SECTION_VERIFICATIONS',
                'buildIdentityMeta(',
            ],
            'compose(): the VERIFICATIONS switch must be resolved before the identity strip is built'
        );
    }

    /**
     * ⚠ THE REAL EXPRESSION, not merely the token. A wiring test cannot
     * see a neutered gate: passing `$walletCount` while leaving
     * `$hidesVerifications` assigned above satisfies the order check and
     * ships the bug back. So the argument itself is pinned.
     */
    public function testTheStripIsHandedTheGatedCountAndNotTheRawOne(): void
    {
        $body = GateOrder::body(GateOrder::code(self::COMPOSER), 'compose');

        self::assertStringContainsString(
            '$hidesVerifications ? 0 : $walletCount',
            $body,
            'compose(): the identity strip must receive the GATED count'
        );
        self::assertStringNotContainsString(
            'buildIdentityMeta($base, $walletCount)',
            $body,
            'compose(): the raw count must not reach the identity strip'
        );
    }

    /**
     * ⚠⚠ ANTI-NEUTER, and it was earned: a mutant that left the gate
     * assigned but could never answer true SURVIVED every other test in
     * this file. An order check and a presence count both see
     * `$hidesVerifications = false || ProfileSectionVisibility::hidesOther(
     * ProfileSectionVisibility::SECTION_VERIFICATIONS, ...)` as correct.
     *
     * So the assignment is pinned whole: assigned DIRECTLY from
     * `hides()` with no operator folded in, the real method name, and the
     * owner before the viewer — swapping those two arguments gates the
     * wrong member's switch, which is a privacy bug a token walk reads as
     * a clean gate.
     */
    public function testTheSwitchIsTheRealGateResolvedForTheOwnerAndViewer(): void
    {
        $body = GateOrder::body(GateOrder::code(self::COMPOSER), 'compose');

        self::assertMatchesRegularExpression(
            '/\$hidesVerifications\s*=\s*ProfileSectionVisibility::hides\(\s*'
            . 'ProfileSectionVisibility::SECTION_VERIFICATIONS\s*,\s*'
            . '\$userId\s*,\s*\$viewerId\s*,?\s*\)\s*;/',
            $body,
            'compose(): the switch must be assigned directly from hides(SECTION_VERIFICATIONS, $userId, $viewerId)'
        );
    }

    /**
     * ⭐⭐ THE AGREEMENT PROPERTY, and the test to keep if any is dropped.
     *
     * The switch must be resolved once IN THIS METHOD and shared by its
     * two consumers. Resolved twice here, they can answer differently
     * inside a single response when the underlying read is untrusted —
     * `valuesOrUnknown()` memoizes nothing for an untrusted read (F-610),
     * so one call can fail while the next succeeds and the two blocks
     * disagree.
     *
     * ⚠ Scoped to `compose()` on purpose. The card's copy is gated by
     * `getSummary()`'s own call, which this count neither sees nor
     * should: a second surface reading the same switch for itself is a
     * separate question from these two blocks agreeing.
     *
     * Counted on the comment-stripped body, so the docblocks above the
     * two sites cannot satisfy it.
     */
    public function testTheSwitchIsResolvedOnceAndSharedByBothConsumers(): void
    {
        $body = GateOrder::body(GateOrder::code(self::COMPOSER), 'compose');

        self::assertSame(
            1,
            substr_count($body, 'ProfileSectionVisibility::SECTION_VERIFICATIONS'),
            'compose(): the VERIFICATIONS switch must be evaluated exactly once'
        );
        self::assertStringContainsString(
            "\$base['verifications'] = \$hidesVerifications",
            $body,
            'compose(): the verifications block must consume the shared boolean, not re-resolve the switch'
        );
    }
}
