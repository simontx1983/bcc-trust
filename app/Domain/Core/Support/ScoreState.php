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
 * answered null for both, by F-101's deliberate choice; `getScore()` answers
 * the neutral default for both). Keying `unscored` on absence alone would
 * relabel **every card on the site** as having no signals the moment that
 * table or its query failed — a fabricated fact, published, and cached.
 *
 * ## ⭐ TWO WAYS TO BE SCORED, AND THE FIRST IS THE SAFETY NET
 *
 * **1. The score has moved off the neutral baseline.** Sufficient on its
 * own, and deliberately checked FIRST. The stored score is the whole
 * formula — `positive + negative + onchain + contribution +
 * penalty_adjustment + attestation_bonus` — so a value other than neutral
 * proves *something* moved it, including terms this class cannot see and
 * terms added later.
 *
 * ⚠ That matters because the counters below do NOT cover the formula.
 * `penalty_adjustment` is not even a column on the page projection, so an
 * administrator's `applyPenalty()` moves an entity's score with every
 * counter still at 0. On a member's row the gap is wider: the mapped shape
 * carries no attestation or penalty field at all, so a vouch, the −5 for a
 * rejected dispute and an admin penalty are *only* visible as a moved
 * score.
 *
 * ⚠ The score read here is PRE-CAP — it comes off the stored row, before
 * {@see \BCC\Trust\Core\Services\NewEntityReputationVelocityCap} clamps an
 * entity's card value to 50. Reading the capped number would hide a real
 * score for an entity's first 60 days, which is meaning (3) above wearing
 * meaning (1)'s clothes.
 *
 * **2. A counter has moved.** Kept as well as the score check, because a
 * signal can exist whose net effect on the score is zero — one upvote and
 * one downvote of equal weight, for instance — and "nobody has engaged" is
 * then still the wrong thing to say.
 *
 * ## Two inputs, ONE definition
 *
 * ⭐ An entity's signals live on its page read-model row; a member's live on
 * their self-page score row, which carries *different column names*. The
 * two classifiers therefore read different fields — and they sit in one
 * class, under this docblock, precisely so that "unscored" cannot come to
 * mean two different things on two card kinds. Add a signal to either row
 * and it belongs in the matching method here, not at a call site.
 *
 * ⚠⚠ THE FIELDS ARE READ BY STATIC NAME, NOT THROUGH A LOOP. An earlier
 * version walked a list of names with `$row->{$field}`, and dynamic
 * property access is invisible to PHPStan — which is why it did not notice
 * that the member classifier was reading `vote_count` and `total_score`,
 * names the member row does not have. `ReputationRepository::mapSelfPageRow()`
 * renames them to `total_votes_received` and `reputation_score`, so every
 * member without a contribution bonus read "unscored" however many votes
 * they had. The imported row types plus static access are what make a wrong
 * name a type error instead of a silent zero.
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

use BCC\Trust\Core\Services\TrustScoreService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * ⚠ THE TYPE IMPORTS BELONG ON THE CLASS DOCBLOCK, NOT THE FILE'S.
 * They were in the file-level docblock first, where PHPStan does not read
 * them: `ReputationRow` then resolved as a CLASS in this namespace and the
 * run failed with 13 `class.notFound` errors instead of checking anything.
 * The point of having them at all is that a wrong field name becomes a type
 * error — verified by reverting the member classifier to the old
 * `vote_count` and watching PHPStan name it.
 *
 * @phpstan-import-type ReputationRow from \BCC\Trust\Core\Repositories\ReputationRepository
 * @phpstan-import-type PageReadModelRow from \BCC\Trust\Core\Repositories\PageReadModelRepository
 */
final class ScoreState
{
    /** The read ran and nothing has moved this score yet. */
    public const UNSCORED = 'unscored';

    /** The read ran and something has. */
    public const SCORED = 'scored';

    /**
     * Float comparison tolerance for "is this score the neutral baseline".
     * Scores are stored as DECIMAL and arrive as floats or numeric strings,
     * so an exact `!==` would call a stored 50.000000 a signal.
     */
    private const EPSILON = 0.0001;

    /**
     * An ENTITY page's signals, from its read-model row.
     *
     * @phpstan-param PageReadModelRow $row
     * @return self::UNSCORED|self::SCORED
     */
    public static function forReadModel(object $row): string
    {
        // 1. The whole formula, including terms not projected as columns
        //    (penalty_adjustment is not one). PRE-CAP: this is the stored
        //    value, before the new-entity velocity cap clamps the card's.
        if (self::movedOffNeutral($row->trust_score ?? null)) {
            return self::SCORED;
        }

        // 2. The counters, for a signal whose net effect is zero.
        //
        // ⚠ `trust_score` and `reputation_tier` are deliberately absent
        // here — both have non-zero defaults, so reading either as a
        // counter would make every row look scored. The score is used
        // above only as a DEVIATION from neutral, which is a different
        // question.
        //
        // ⚠ `follower_count` is excluded too: a follow moves no score, so
        // a page nobody has reviewed but someone watched is still
        // unscored, which is what its card should say.
        return self::anyNonZero([
            $row->vote_count ?? null,
            $row->unique_voters ?? null,
            $row->endorsement_count ?? null,
            $row->positive_score ?? null,
            $row->negative_score ?? null,
            $row->attestation_bonus ?? null,
            $row->onchain_bonus ?? null,
        ]);
    }

    /**
     * A MEMBER's signals, from their self-page score row as
     * {@see \BCC\Trust\Core\Repositories\ReputationRepository::getByUserIdOrFail()}
     * answers it.
     *
     * ⚠⚠ THE MAPPED NAMES, NOT THE COLUMN NAMES. That method SELECTs
     * `total_score` and `vote_count` and then maps them to
     * `reputation_score` and `total_votes_received`. Reading the column
     * names here is the bug this comment exists to prevent; the imported
     * type makes it a PHPStan error.
     *
     * ⚠ This row carries NO attestation or penalty field, so a vouch, a
     * rejected dispute's −5 and an admin penalty are visible only through
     * the score check. That is the main reason that check is first.
     *
     * @phpstan-param ReputationRow $row
     * @return self::UNSCORED|self::SCORED
     */
    public static function forReputationRow(object $row): string
    {
        if (self::movedOffNeutral($row->reputation_score ?? null)) {
            return self::SCORED;
        }

        return self::anyNonZero([
            $row->total_votes_received ?? null,
            $row->contribution_bonus ?? null,
        ]);
    }

    /**
     * Has this score moved off the neutral baseline?
     *
     * ⚠ A non-numeric or missing score is NOT a signal. An unreadable field
     * must not be read as "something happened" — the caller's `null` state
     * is how "we could not tell" is expressed, and it is decided before
     * this class is reached.
     *
     * The baseline comes from {@see TrustScoreService::neutral()} rather
     * than a literal, so this cannot drift from the value the writers use;
     * that accessor resolves at any load order and falls back to 50.
     */
    private static function movedOffNeutral(mixed $score): bool
    {
        if (!is_numeric($score)) {
            return false;
        }

        return abs((float) $score - (float) TrustScoreService::neutral()) > self::EPSILON;
    }

    /**
     * Is any of these counters non-zero?
     *
     * ⚠ By MAGNITUDE. `negative_score` is stored positive today, but a sign
     * flip upstream must not come to read as "nothing happened".
     *
     * @param list<mixed> $values
     * @return self::UNSCORED|self::SCORED
     */
    private static function anyNonZero(array $values): string
    {
        foreach ($values as $value) {
            if (is_numeric($value) && abs((float) $value) > 0.0) {
                return self::SCORED;
            }
        }

        return self::UNSCORED;
    }
}
