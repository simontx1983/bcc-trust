<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Services;

use BCC\Trust\Onchain\Repositories\FormerAddressRepository;
use BCC\Trust\Onchain\Repositories\SolanaVoteRepository;
use BCC\Trust\Onchain\Support\SolanaRowDecision;
use BCC\Trust\Onchain\Support\VoteCreditHistory;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Stands between the Solana validator list and the stored validators. Every
 * list passes {@see self::pass()} before anything is written, stamped or
 * given a page from it; {@see SolanaRowDecision} holds the rule.
 *
 * The caller holds the validator index lock.
 *
 * @phpstan-import-type SolanaState from SolanaRowDecision
 * @phpstan-import-type SolanaCase from SolanaVoteRepository
 */
final class SolanaVoteGate
{
    /** Set while the brake is on: when, and how many of how many. */
    public const BRAKE_OPTION = 'bcc_onchain_solana_vote_brake';

    /** How many listed accounts the last clean run could not read a history of. */
    public const UNREADABLE_OPTION = 'bcc_onchain_solana_vote_unreadable';

    /** New entries the last complete list had and nobody added: {@see self::heldBack()}. */
    public const HELD_BACK_OPTION = 'bcc_onchain_solana_vote_held_back';

    /** A history nobody could compare for this long is shown to staff. */
    public const UNCLEAR_DAYS = 10;

    /** Accounts asked of the two services in one run, and the seconds for all. */
    private const ASK_PER_RUN = 10;
    private const ASK_SECONDS = 45;

    /** Validators given their new identity address in one run, in the same seconds. */
    private const FOLLOW_PER_RUN = 5;

    private function __construct(
        private readonly SolanaRowDecision $decision,
        private readonly int $chainId,
        private readonly bool $clean,
        private readonly string $now
    ) {
    }

    /**
     * Judge a list, and store what it says about each validator's history.
     *
     * @param list<array<string, mixed>> $list   fetch_all_validators()
     * @param bool   $clean  a complete list against a verified baseline
     * @param bool   $addNew may validators nobody has stored yet be added
     * @param string $now    UTC, the run's own instant
     * @throws \RuntimeException when the stored rows could not be read or written
     */
    public static function pass(int $chainId, array $list, bool $clean, bool $addNew, string $now): self
    {
        $rows     = SolanaVoteRepository::rowsForChain($chainId);
        $former   = FormerAddressRepository::onceAt($chainId, self::unstored($list, $rows));
        $decision = new SolanaRowDecision(
            $list,
            $rows,
            $clean ? SolanaVoteRepository::protectedIds($chainId) : [],
            $clean,
            $addNew,
            $now,
            $former
        );
        SolanaVoteRepository::save($decision->states);
        if ($addNew && !$decision->brake) {
            self::storeHeldBack($decision->heldBack, $former, $now);
        }

        if ($clean) {
            self::reportBrake($decision->brake, count($list), $now);
            update_option(self::UNREADABLE_OPTION, $decision->unreadable, false);
        }

        return new self($decision, $chainId, $clean, $now);
    }

    /**
     * The listed identities no stored validator has now.
     *
     * @param list<array<string, mixed>>             $list
     * @param list<array{operator_address: string}&array<string, mixed>> $rows
     * @return list<string>
     */
    private static function unstored(array $list, array $rows): array
    {
        $listed = array_filter(array_column($list, 'operator_address'), static fn (mixed $address): bool => is_string($address) && $address !== '');

        return array_values(array_diff($listed, array_column($rows, 'operator_address')));
    }

    /**
     * @param list<array<string, mixed>>         $entries
     * @param array<string, array<int, string>> $former
     */
    private static function storeHeldBack(array $entries, array $former, string $now): void
    {
        $before = array_column(self::heldBack(get_option(self::HELD_BACK_OPTION, [])), null, 'seen_vote');
        $cases  = [];
        foreach ($entries as $entry) {
            $vote    = (string) ($entry['own_vote_account'] ?? '');
            $node    = (string) ($entry['operator_address'] ?? '');
            $cases[] = [
                'validator_id' => 0, 'moniker' => sanitize_text_field((string) ($entry['moniker'] ?? '')) ?: $node, 'operator_address' => '', 'vote_account' => null,
                'case_kind' => SolanaRowDecision::FORMER_ADDRESS, 'case_state' => SolanaRowDecision::HELD, 'seen_identity' => $node, 'seen_vote' => $vote,
                'since' => $before[$vote]['since'] ?? $now, 'former_of' => array_values($former[$node] ?? [''])[0],
            ];
            if (!isset($before[$vote])) {
                \BCC\Core\Log\Logger::warning('[Onchain] Solana: a new entry has the identity address another validator had before. It is not added; it is on the staff list.', ['vote_account' => $vote]);
            }
        }
        update_option(self::HELD_BACK_OPTION, $cases, false);
    }

    /**
     * The entries held back, as rows of the staff list.
     *
     * @param mixed $stored HELD_BACK_OPTION
     * @return list<SolanaCase>
     */
    public static function heldBack(mixed $stored): array
    {
        /** @var list<SolanaCase> written by storeHeldBack() only */
        return is_array($stored) ? array_values(array_filter($stored, 'is_array')) : [];
    }

    /** @return list<array<string, mixed>> what may be written, by stored address */
    public function validators(): array
    {
        return $this->decision->writes;
    }

    /** Was the list judged to be at fault? Then nobody is gone for not being let through. */
    public function braked(): bool
    {
        return $this->decision->brake;
    }

    /**
     * Ask the two services about the histories this run could not settle, then
     * about new identity addresses. Only when both say the same is anything
     * decided.
     */
    public function settle(): void
    {
        $until = microtime(true) + self::ASK_SECONDS;
        try {
            foreach (array_slice($this->decision->ask, 0, self::ASK_PER_RUN, true) as $validatorId => $question) {
                if (microtime(true) >= $until) {
                    return;
                }
                $answer = SolanaVoteAuthorityFetcher::fetch($question['vote'], $question['identity']);
                $row    = SolanaVoteRepository::find($validatorId);
                if ($row === null || $row['vote_account'] !== $question['vote']) {
                    continue;
                }
                $next = $this->settled($row['state'], $question['vote'], $answer);
                if ($next['case_state'] !== SolanaRowDecision::WAITING) {
                    $next['checked_at'] = $this->now; // who was asked goes to the back
                }
                SolanaVoteRepository::save([$validatorId => $next]);
            }
            $this->followIdentities($until);
        } catch (\Throwable $e) {
            // The list itself is written; these are asked again next run.
            \BCC\Core\Log\Logger::warning('[Onchain] Solana: open vote-account questions could not be settled this run.', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Give validators their new identity address, where nothing is left for
     * staff to decide ({@see SolanaIdentityChange::byRun()}). Only what a clean
     * run without the brake has just seen.
     */
    private function followIdentities(float $until): void
    {
        if (!$this->clean || $this->decision->brake) {
            return;
        }
        foreach (SolanaVoteRepository::seenAgain($this->chainId, $this->now, self::FOLLOW_PER_RUN) as $validatorId) {
            if (microtime(true) >= $until) {
                return;
            }
            if (SolanaIdentityChange::byRun($validatorId, $this->now)) {
                ValidatorPageFacts::bumpGeneration();
                \BCC\Core\Log\Logger::info('[Onchain] Solana: a validator has its new identity address.', ['validator_id' => $validatorId]);
            }
        }
    }

    /**
     * @param SolanaState $state
     * @param array<string, mixed> $answer
     * @return SolanaState
     */
    private function settled(array $state, string $vote, array $answer): array
    {
        if ($answer['ok'] !== true) {
            return $state;
        }
        $verdict = self::together($answer['histories'], $state, $vote);

        if ($verdict === VoteCreditHistory::GOES_ON) {
            $finished = VoteCreditHistory::from($answer['histories'][0])->lastFinished($this->decision->newestEpoch);
            $next     = SolanaRowDecision::withHistory($state, $vote, $finished);

            return array_replace(
                $state['case_kind'] === SolanaRowDecision::HISTORY ? SolanaRowDecision::closed($next) : $next,
                ['unclear_since' => null]
            );
        }
        if ($verdict === VoteCreditHistory::SUSPICIOUS) {
            $isNew = $state['case_kind'] !== SolanaRowDecision::HISTORY;

            return array_replace($state, [
                'case_kind'     => SolanaRowDecision::HISTORY,
                'case_state'    => SolanaRowDecision::HELD,
                'seen_identity' => $answer['node'],
                'seen_vote'     => $vote,
                'case_since'    => $isNew ? $this->now : $state['case_since'],
            ]);
        }

        return $state;
    }

    /**
     * What both services say about the stored history: a verdict only when
     * each of them gives it for its own answer.
     *
     * @param list<list<array{0: int, 1: int, 2: int}>|null> $histories
     * @param SolanaState $state
     */
    public static function together(array $histories, array $state, string $vote): string
    {
        $verdicts = array_map(
            static fn (?array $history): string => SolanaRowDecision::compare(VoteCreditHistory::from($history), $state, $vote),
            $histories
        );

        return count($verdicts) === 2 && $verdicts[0] === $verdicts[1] ? $verdicts[0] : VoteCreditHistory::CANNOT_TELL;
    }

    /** UTC: a history not compared since before this is shown to staff. */
    public static function unclearBefore(): string
    {
        return gmdate('Y-m-d H:i:s', time() - self::UNCLEAR_DAYS * 86400);
    }

    private static function reportBrake(bool $on, int $listed, string $now): void
    {
        $before = get_option(self::BRAKE_OPTION, null);
        if (!$on) {
            if (is_array($before)) {
                delete_option(self::BRAKE_OPTION);
            }

            return;
        }
        \BCC\Core\Log\Logger::warning('[Onchain] Solana: more than one validator in ten does not fit its stored vote account. No case is opened; those validators keep what they have.', ['listed' => $listed]);
        update_option(self::BRAKE_OPTION, ['since' => is_array($before) ? ($before['since'] ?? $now) : $now], false);
    }

    /**
     * bcc_system_health contributor: numbers only.
     *
     * @param array<string, mixed> $health
     * @return array<string, mixed>
     */
    public static function contributeHealth(array $health): array
    {
        try {
            $brake  = get_option(self::BRAKE_OPTION, null);
            $counts = SolanaVoteRepository::counts(self::unclearBefore());
            $health['solana_vote_accounts'] = $counts + ['held_back' => count(self::heldBack(get_option(self::HELD_BACK_OPTION, []))), 'unreadable' => (int) get_option(self::UNREADABLE_OPTION, 0), 'brake_since' => is_array($brake) ? (string) ($brake['since'] ?? '') : null];
        } catch (\Throwable) {
            $health['solana_vote_accounts'] = ['error' => 'not readable'];
        }

        return $health;
    }
}
