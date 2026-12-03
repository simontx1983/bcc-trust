<?php
/**
 * ScoreState — has anything ever moved this trust score?
 *
 * ## What this closes
 *
 * Every card showed `Trust 50`. On the validator directory that was *every
 * card on the page*, which makes the score — the product — look made up.
 * The number was not wrong so much as unqualified: 50 is the neutral
 * baseline, and a card could not say whether it was showing a score or a
 * placeholder.
 *
 * ⚠⚠ `score === 50` IS NOT THE TEST, and must never become it. Fifty means
 * at least three different things:
 *
 *   1. nothing has been projected for this page yet — and
 *      `ValidatorPageMinter` seeds no score row on purpose, so this is the
 *      normal state of every indexer-minted validator page, which is
 *      exactly the case the directory photographed;
 *   2. a real score that genuinely computed to the neutral baseline;
 *   3. a real score CLAMPED to 50 by
 *      {@see \BCC\Trust\Core\Services\NewEntityReputationVelocityCap}
 *      for an entity's first 60 days.
 *
 * So the question is whether any SIGNAL exists, never what the number is.
 *
 * ## The three answers, and why the third is not optional
 *
 *   - `unscored`  the read ran, and nothing has moved this score yet.
 *   - `scored`    the read ran, and something has.
 *   - `null`      the read did not run. **Not `unscored`.**
 *
 * ⚠⚠ The third exists because the two reads behind this both collapse a
 * failed read into "absent" ({@see \BCC\Trust\Core\Repositories\PageReadModelRepository}
 * answers null for both, by F-101's deliberate choice; `getScore()` answers
 * the neutral default for both). Keying `unscored` on absence alone would
 * relabel **every card on the site** as having no signals the moment that
 * table or its query failed — a fabricated fact, published, and cached.
 * Both callers therefore use the tri-state accessors that tell the two
 * apart, and a reader that cannot tell says nothing rather than guessing.
 *
 * ## Two inputs, ONE definition
 *
 * ⭐ An entity's signals live on its page read-model row; a member's live on
 * their self-page score row, which carries different columns. The two
 * classifiers below therefore read different fields — and they sit in one
 * class, under this docblock, precisely so that "unscored" cannot come to
 * mean two different things on two card kinds. Add a signal to either row
 * and it belongs in the matching method here, not at a call site.
 *
 * ## Not the word
 *
 * ⚠ The value is `unscored`, NOT `untested`. `untested` is already taken:
 * {@see \BCC\Trust\Core\Services\DivergenceStateClassifier::STATE_UNTESTED}
 * is one of the five §J.8 divergence states and means "≤ 2 active
 * attestations". A card can legitimately be `well_regarded` by that
 * classifier and `unscored` by this one, and two fields both reading
 * `untested` with different meanings is a trap for whoever reads it next.
 * The frontend prints "Untested" from this state — the server sends the
 * fact, the client owns the word, and it already has that label map.
 *
 * @package BCC\Trust\Core\Support
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

if (!defined('ABSPATH')) {
    exit;
}

final class ScoreState
{
    /** The read ran and nothing has moved this score yet. */
    public const UNSCORED = 'unscored';

    /** The read ran and something has. */
    public const SCORED = 'scored';

    /**
     * An ENTITY page's signals, from its read-model row.
     *
     * Every counter the projection carries that only a real signal can
     * move. ⚠ `trust_score` and `reputation_tier` are deliberately NOT
     * among them: both have non-zero defaults, so reading either would make
     * every row look scored.
     *
     * ⚠ `follower_count` is also excluded, deliberately. A follow is not a
     * trust signal — it moves no score — so a page nobody has reviewed but
     * someone watched is still `unscored`, which is what its card should
     * say.
     *
     * @param object $row a `PageReadModelRow`
     * @return self::UNSCORED|self::SCORED
     */
    public static function forReadModel(object $row): string
    {
        $signals = [
            'vote_count',
            'unique_voters',
            'endorsement_count',
            'positive_score',
            'negative_score',
            'attestation_bonus',
            'onchain_bonus',
        ];

        foreach ($signals as $field) {
            if (abs((float) ($row->{$field} ?? 0)) > 0.0) {
                return self::SCORED;
            }
        }

        return self::UNSCORED;
    }

    /**
     * A MEMBER's signals, from their self-page score row.
     *
     * That row carries far fewer columns than the entity projection
     * ({@see \BCC\Trust\Core\Repositories\ReputationRepository::getByUserIdOrFail()}
     * selects `total_score, reputation_tier, contribution_bonus,
     * vote_count`), so this reads the two that a signal moves.
     *
     * ⚠ `total_score` is NOT read, for the same reason `trust_score` is not
     * read above: its default is the neutral baseline, not zero.
     *
     * @param object $row a `ReputationRow`
     * @return self::UNSCORED|self::SCORED
     */
    public static function forReputationRow(object $row): string
    {
        foreach (['vote_count', 'contribution_bonus'] as $field) {
            if (abs((float) ($row->{$field} ?? 0)) > 0.0) {
                return self::SCORED;
            }
        }

        return self::UNSCORED;
    }
}
