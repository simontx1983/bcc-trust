<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Support\ScoreState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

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
 * The companion hazard, that `score === 50` is not the test, is covered by
 * the class's own docblock and by the card's behaviour, not here: this class
 * never sees the score.
 */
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

    /** @return iterable<string, array{string, float|int}> */
    public static function memberSignalProvider(): iterable
    {
        yield 'a vote'                => ['vote_count', 1];
        yield 'a contribution bonus'  => ['contribution_bonus', 1.5];
    }

    #[DataProvider('memberSignalProvider')]
    public function testAnyMemberSignalMakesItScored(string $field, float|int $value): void
    {
        self::assertSame(
            ScoreState::SCORED,
            ScoreState::forReputationRow((object) [$field => $value])
        );
    }

    public function testAMemberRowWithNoSignalsIsUnscored(): void
    {
        self::assertSame(
            ScoreState::UNSCORED,
            ScoreState::forReputationRow((object) ['vote_count' => 0, 'contribution_bonus' => 0.0])
        );
    }

    /**
     * ⚠⚠ The member twin of the headline: `total_score` defaults to the
     * neutral baseline, never zero, so reading it would make every member
     * look scored.
     */
    public function testAMembersNeutralTotalScoreIsNotASignal(): void
    {
        $row = (object) [
            'total_score'       => 50.0,
            'reputation_tier'   => 'neutral',
            'vote_count'        => 0,
            'contribution_bonus' => 0.0,
        ];

        self::assertSame(ScoreState::UNSCORED, ScoreState::forReputationRow($row));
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
