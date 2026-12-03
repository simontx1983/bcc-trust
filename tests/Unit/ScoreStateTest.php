<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Support\ScoreState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Has anything ever moved this trust score?
 *
 * ⚠⚠ THE TESTS THAT EARN THEIR KEEP ARE THE "NOT READ" ONES.
 * `testTheNeutralDefaultsAreNotReadAsSignals` and its member twin are the
 * reason this class exists: `trust_score` and `reputation_tier` on the page
 * projection, and `total_score` on a member's row, all carry NON-ZERO
 * defaults. Read any of them and every row looks scored — which is the
 * `Trust 50` on every card that this was built to fix, now with a label
 * agreeing with it.
 *
 * ⚠⚠ AND THE MEMBER ROWS ARE BUILT BY THE PRODUCTION MAPPER, NOT BY HAND.
 * The first version of this file hand-built them with `vote_count` and
 * `total_score` — the SELECT's column names — while
 * `ReputationRepository::mapSelfPageRow()` renames those to
 * `total_votes_received` and `reputation_score`. The code read the same
 * wrong names, so **the test and the bug agreed** and 23 green tests proved
 * nothing: every member without a contribution bonus was reported
 * "unscored" however many votes they had. CI could not see it either.
 *
 * So `memberRow()` below goes through `mapSelfPageRow()` itself. A rename
 * there now fails these tests instead of being confirmed by them, which is
 * the only version of this fixture worth having.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(ScoreState::class)]
final class ScoreStateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!defined('ABSPATH')) {
            define('ABSPATH', sys_get_temp_dir() . '/');
        }
    }

    // ── entity pages ────────────────────────────────────────────────────

    /** Every counter the projection carries that only a real signal moves. */
    public static function entitySignalProvider(): iterable
    {
        yield 'a vote'              => ['vote_count', 1];
        yield 'a unique voter'      => ['unique_voters', 1];
        yield 'an endorsement'      => ['endorsement_count', 1];
        yield 'positive score'      => ['positive_score', 2.5];
        yield 'negative score'      => ['negative_score', 2.5];
        yield 'an attestation bonus' => ['attestation_bonus', 0.5];
        yield 'an on-chain bonus'   => ['onchain_bonus', 0.25];
    }

    #[DataProvider('entitySignalProvider')]
    public function testAnyEntitySignalMakesItScored(string $field, float|int $value): void
    {
        self::assertSame(
            ScoreState::SCORED,
            ScoreState::forReadModel(self::readModel([$field => $value]))
        );
    }

    /**
     * ⚠ A NEGATIVE signal is still a signal. `negative_score` is stored
     * positive today, but a sign flip upstream must not read as "nothing
     * happened" — so the magnitude is what counts.
     */
    #[DataProvider('entitySignalProvider')]
    public function testANegativeEntitySignalIsStillASignal(string $field, float|int $value): void
    {
        self::assertSame(
            ScoreState::SCORED,
            ScoreState::forReadModel(self::readModel([$field => -$value]))
        );
    }

    public function testAProjectionWithNoSignalsIsUnscored(): void
    {
        self::assertSame(ScoreState::UNSCORED, ScoreState::forReadModel(self::readModel()));
    }

    /**
     * ⚠⚠ The headline. These three have non-zero defaults, so reading any of
     * them would make every row look scored — and `trust_score: 50` with
     * `score_state: scored` is worse than the bug this replaces, because it
     * would be confidently wrong.
     */
    public function testTheNeutralDefaultsAreNotReadAsSignals(): void
    {
        $row = self::readModel([
            'trust_score'     => 50.0,
            'reputation_tier' => 'neutral',
            'follower_count'  => 12,
        ]);

        self::assertSame(
            ScoreState::UNSCORED,
            ScoreState::forReadModel($row),
            'a neutral score, a tier and followers are not trust signals'
        );
    }

    /**
     * ⚠ A follow specifically: it moves no score, so a page nobody has
     * reviewed but several people watch is still unscored. Separated from
     * the test above so a future change that starts counting followers
     * fails with a message about followers.
     */
    public function testFollowersAloneDoNotMakeItScored(): void
    {
        self::assertSame(
            ScoreState::UNSCORED,
            ScoreState::forReadModel(self::readModel(['follower_count' => 500]))
        );
    }

    /** A row missing a column entirely reads as no signal, not as an error. */
    public function testAnIncompleteRowIsUnscoredRatherThanFatal(): void
    {
        self::assertSame(ScoreState::UNSCORED, ScoreState::forReadModel((object) []));
    }

    // ── members ─────────────────────────────────────────────────────────

    /**
     * ⭐ The guard that makes the rest of this section trustworthy: the
     * mapper really does rename the two fields, so a classifier reading the
     * SELECT's column names gets nothing. Asserted explicitly, because it
     * is the mistake that shipped.
     */
    public function testTheMapperRenamesTheFieldsTheColumnNamesUse(): void
    {
        $row = self::memberRow(vote_count: 3);

        self::assertObjectHasProperty('total_votes_received', $row);
        self::assertObjectHasProperty('reputation_score', $row);
        self::assertObjectNotHasProperty('vote_count', $row, 'the column name is NOT on the mapped row');
        self::assertObjectNotHasProperty('total_score', $row, 'nor is this one');
        self::assertSame(3, $row->total_votes_received);
    }

    /** @return iterable<string, array{array<string, float|int>}> */
    public static function memberSignalProvider(): iterable
    {
        yield 'a vote'                  => [['vote_count' => 1]];
        yield 'a contribution bonus'    => [['contribution_bonus' => 1.5]];
        // ⚠ The three terms the counters alone MISS. A member's mapped row
        // carries no attestation or penalty field at all, so each of these
        // is visible only as a score that has moved off neutral.
        yield 'a vouch (attestation)'   => [['total_score' => 53.0]];
        yield "a rejected dispute's -5" => [['total_score' => 45.0]];
        yield 'an admin penalty'        => [['total_score' => 38.5]];
    }

    /** @param array<string, float|int> $seed */
    #[DataProvider('memberSignalProvider')]
    public function testAnyMemberSignalMakesItScored(array $seed): void
    {
        self::assertSame(
            ScoreState::SCORED,
            ScoreState::forReputationRow(self::memberRow(...$seed))
        );
    }

    public function testAMemberRowWithNoSignalsIsUnscored(): void
    {
        self::assertSame(ScoreState::UNSCORED, ScoreState::forReputationRow(self::memberRow()));
    }

    /**
     * ⚠⚠ The member twin of the headline: the score defaults to the neutral
     * baseline, never zero, so reading it as a COUNTER would make every
     * member look scored. It is read only as a deviation from neutral.
     */
    public function testAMembersNeutralScoreIsNotASignal(): void
    {
        $row = self::memberRow(total_score: 50.0);

        self::assertSame(ScoreState::UNSCORED, ScoreState::forReputationRow($row));
    }

    /**
     * ⚠ And a score BELOW neutral is a signal just as much as one above —
     * the deviation is what counts, not its direction.
     */
    public function testAScoreBelowNeutralIsASignal(): void
    {
        self::assertSame(
            ScoreState::SCORED,
            ScoreState::forReputationRow(self::memberRow(total_score: 49.5))
        );
    }

    // ── entity: the terms the counters miss ─────────────────────────────

    /**
     * ⚠⚠ An admin override or penalty moves an entity's `trust_score` with
     * every counter still at 0 — `penalty_adjustment` is not even a column
     * on the page projection. Without the score check this read "unscored"
     * on a page an administrator had just acted on.
     */
    public function testAnEntityScoreMovedWithNoCountersIsStillScored(): void
    {
        self::assertSame(
            ScoreState::SCORED,
            ScoreState::forReadModel(self::readModel(['trust_score' => 61.0])),
            'an admin override moves the score and no counter'
        );
        self::assertSame(
            ScoreState::SCORED,
            ScoreState::forReadModel(self::readModel(['trust_score' => 42.0])),
            'and so does a penalty, downward'
        );
    }

    /**
     * ⚠ The pre-cap reading, stated as its own case. The new-entity velocity
     * cap clamps an entity's CARD value to 50 for 60 days; this class reads
     * the STORED row, so a capped entity with a real score still reads
     * scored. Reading the capped number would make meaning (3) look like
     * meaning (1).
     */
    public function testACappedEntityWithARealStoredScoreIsScored(): void
    {
        self::assertSame(
            ScoreState::SCORED,
            ScoreState::forReadModel(self::readModel(['trust_score' => 73.0]))
        );
    }

    /** ⚠ A numeric STRING score counts: DECIMAL columns arrive as strings. */
    public function testANumericStringScoreIsRead(): void
    {
        self::assertSame(
            ScoreState::SCORED,
            ScoreState::forReadModel(self::readModel(['trust_score' => '66.50']))
        );
        self::assertSame(
            ScoreState::UNSCORED,
            ScoreState::forReadModel(self::readModel(['trust_score' => '50.000000']))
        );
    }

    /**
     * A member row built by the PRODUCTION mapper, from the column names the
     * SELECT really uses. See the class docblock for why this is not a hand
     * -built object.
     */
    private static function memberRow(
        float $total_score = 50.0,
        int $vote_count = 0,
        float $contribution_bonus = 0.0,
        string $reputation_tier = 'neutral'
    ): object {
        $m = new ReflectionMethod(ReputationRepository::class, 'mapSelfPageRow');
        $m->setAccessible(true);

        /** @var object $row */
        $row = $m->invoke(
            (new \ReflectionClass(ReputationRepository::class))->newInstanceWithoutConstructor(),
            4242,
            (object) [
                'total_score'        => $total_score,
                'reputation_tier'    => $reputation_tier,
                'contribution_bonus' => $contribution_bonus,
                'vote_count'         => $vote_count,
                'last_calculated_at' => '2026-12-03 00:00:00',
            ]
        );

        return $row;
    }

    // ── the vocabulary ──────────────────────────────────────────────────

    /**
     * ⚠ NOT `untested`. That word is already taken by
     * `DivergenceStateClassifier::STATE_UNTESTED` ("≤ 2 active
     * attestations"), which ships on the same card — a card can be
     * `well_regarded` there and `unscored` here at once. The client prints
     * "Untested" from this value; two fields both reading `untested` with
     * different meanings is the trap this avoids.
     */
    public function testTheVocabularyDoesNotCollideWithTheDivergenceStates(): void
    {
        self::assertSame('unscored', ScoreState::UNSCORED);
        self::assertSame('scored', ScoreState::SCORED);
        self::assertNotSame('untested', ScoreState::UNSCORED);
    }

    /** @param array<string, mixed> $overrides */
    private static function readModel(array $overrides = []): object
    {
        return (object) ($overrides + [
            'vote_count'        => 0,
            'unique_voters'     => 0,
            'endorsement_count' => 0,
            'positive_score'    => 0.0,
            'negative_score'    => 0.0,
            'attestation_bonus' => 0.0,
            'onchain_bonus'     => 0.0,
        ]);
    }
}
