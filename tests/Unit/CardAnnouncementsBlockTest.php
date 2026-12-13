<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The Card must carry §4.32's `announcements` block, because its PRESENCE is
 * the frontend's only feature gate.
 *
 * ── ⚠⚠ WHY A CI-RUNNABLE TEST AND NOT JUST THE PROBE ──────────────────────
 * The behavioural evidence is `scripts/tests/announcement-card-block.php`
 * (30 assertions, real WordPress, 9/19 on an unfixed tree). But `scripts/tests/*`
 * is NOT CI-wired — it runs by hand. So without this file, deleting the caller
 * would leave CI entirely green while making the feature unreachable again,
 * which is exactly the state this change fixes.
 *
 * That is not hypothetical: the caller was missing for the whole of A2–A5 and
 * every route test passed throughout, because the gate is on a different
 * surface from the routes.
 */
#[Group('unit')]
final class CardAnnouncementsBlockTest extends TestCase
{
    private const CARD = 'app/Domain/Core/Services/CardViewService.php';

    private static function code(string $rel): string
    {
        $path = dirname(__DIR__, 2) . '/' . $rel;
        $src  = file_get_contents($path);
        self::assertIsString($src, 'could not read ' . $rel);

        $out = '';
        foreach (token_get_all($src) as $t) {
            if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $out .= is_array($t) ? $t[1] : $t;
        }
        return $out;
    }

    public function testTheCardEmitsTheAnnouncementsKey(): void
    {
        self::assertStringContainsString(
            "\$card['announcements']",
            self::code(self::CARD),
            'the frontend gates both announcement surfaces on this key; without it the feature is unreachable'
        );
    }

    public function testTheBlockComesFromTheOwnerScopeProducer(): void
    {
        // One producer for the page scope. A hand-built block here would be a
        // second source of truth for the same two capabilities.
        self::assertStringContainsString(
            'AnnouncementCapabilityResolver::forOwnerScope(',
            self::code(self::CARD)
        );
    }

    /**
     * The inserted region, isolated so an assertion cannot pass on unrelated
     * code elsewhere in a 900-line file.
     *
     * ⚠ Anchored on `forOwnerScope(`, which exists ONLY with the fix. An
     * earlier version of the two cases below asserted `!== null` and
     * `$kind === 'validator'` against the WHOLE file: `!== null` appears 41
     * times on an unfixed tree, so that case passed vacuously, and the other
     * was written in a DOUBLE-quoted string where `$kind` interpolated away to
     * nothing and raised an undefined-variable warning. Both passed on main.
     */
    private static function callSite(): string
    {
        $code = self::code(self::CARD);

        // ⚠ Sliced STRUCTURALLY — the validator branch, from its `if` to the
        // method's single `return $card;` — and NOT by a byte offset around
        // forOwnerScope(). The previous version took a fixed 700-character
        // window, so adding a comment inside the branch pushed
        // `$card['announcements']` out of view and failed a test whose
        // subject had not changed at all. A slicer whose verdict depends on
        // how much prose happens to sit nearby cannot police a contract.
        $from = strpos($code, "if (\$kind === 'validator') {");
        self::assertNotFalse($from, 'the validator branch is gone from the card builder');

        $to = strpos($code, 'return $card;', $from);
        self::assertNotFalse($to, 'the validator branch never reaches the return');

        $site = substr($code, $from, $to - $from);

        // Anti-vacuity: a slicer that silently returns nothing, or the whole
        // file, would make every assertion below meaningless in one
        // direction or the other.
        self::assertNotSame('', trim($site), 'the slice is empty');
        self::assertLessThan(strlen($code), strlen($site), 'the slice is the whole file');
        self::assertStringContainsString(
            'AnnouncementCapabilityResolver::forOwnerScope(',
            $site,
            'the owner-scope producer is never called in the validator branch'
        );

        return $site;
    }

    public function testTheKeyIsOmittedRatherThanEmittedAsNull(): void
    {
        // forOwnerScope() returns null when the switch is off, and its own
        // docblock is explicit: an emitted-but-denied block would make the
        // client mount the surface and fire requests that all 404. So the
        // assignment sits behind a non-null check at the call site.
        $site = self::callSite();

        self::assertStringContainsString('!== null', $site);
        self::assertStringContainsString("card['announcements']", $site);
        self::assertSame(
            0,
            substr_count(self::code(self::CARD), "'announcements' =>"),
            'the key must be added conditionally, never declared in the array literal'
        );
    }

    public function testAuthorityIsResolvedRatherThanAssumed(): void
    {
        // Structural wiring only: live paired authority is produced once
        // for a Card batch; a team context must never become an operator.
        $site = self::callSite();

        self::assertStringContainsString('PageCardPrefetcher::validatorToolFacts([$pageId], $viewerId)', $site);
        self::assertStringContainsString("\$prefetched['validator_tool_facts']", $site);
        self::assertStringContainsString('$pageContext->actorId !== $viewerId || $pageContext->pageId !== $pageId', $site);
        self::assertStringContainsString('$pageContext->role === PageClaimRolePolicy::ROLE_OPERATOR', $site);
        self::assertStringContainsString('&& $pageContext->ownerUserId === $viewerId', $site);
        self::assertStringContainsString("'operator_user_id' => \$isOperator ? \$viewerId : null", $site);
        self::assertStringNotContainsString('ValidatorPageOperatorAuthority::decide(', $site);
        self::assertStringNotContainsString('current_user_can(', $site);
    }

    public function testTheBlockIsAssignedOnlyAfterTheDecisionAndTheNullCheck(): void
    {
        // F-96: each token above is only asserted to be PRESENT. This pins
        // the order that makes it a gate: the authority decides, the
        // resolver turns that decision into a block, and the block reaches
        // the card only past the non-null check.
        $site = self::callSite();

        $decide  = strpos($site, '$operatorDecision =');
        $resolve = strpos($site, 'AnnouncementCapabilityResolver::forOwnerScope(');
        $check   = strpos($site, 'if ($announcements !== null)');
        $assign  = strpos($site, "\$card['announcements'] =");

        self::assertIsInt($decide);
        self::assertIsInt($resolve);
        self::assertIsInt($check);
        self::assertIsInt($assign);
        self::assertLessThan($resolve, $decide, 'the authority decides before the block is built');
        self::assertLessThan($check, $resolve, 'the block is built before it is checked');
        self::assertLessThan($assign, $check, 'and assigned only past the non-null check');
    }

    public function testTheBlockIsScopedToValidatorCards(): void
    {
        // decide() answers `not_a_validator_page` for any other kind, so an
        // unscoped call would do work to reach null on every builder and nft
        // card. The check also documents that announcements are validator-only.
        self::assertStringContainsString(
            "kind === 'validator'",
            self::callSite(),
            'the block must be scoped to validator cards at the call site'
        );
    }
}
