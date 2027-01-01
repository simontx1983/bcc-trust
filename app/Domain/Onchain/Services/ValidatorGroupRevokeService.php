<?php
/**
 * Validator/delegator community membership REVOKE sweep.
 *
 * Exact sibling of {@see NftGroupRevokeService} with the delegation
 * verdict instead of the holdings verdict. There is NO membership-
 * provenance ledger — PeepSo's peepso_group_members is the only record —
 * so revoke is periodic RE-VERIFICATION: for every current member of
 * every delegator community, re-derive delegation eligibility against
 * the live LCD and remove the ones we are CERTAIN no longer qualify.
 *
 * The three-outcome verdict (DelegationEligibilityService) is
 * load-bearing:
 *   - ELIGIBLE   → keep.
 *   - INELIGIBLE → revoke (PeepSoGroupWriter::leave + audit). NO opt-out
 *                  is written — re-delegate = instant re-qualify.
 *   - UNKNOWN    → SKIP. An LCD outage must NEVER trigger a revoke; the
 *                  next sweep retries.
 *
 * Owner safety: operators OWN their delegator community and are never
 * revoked — the owner-role short-circuit here plus
 * PeepSoGroupWriter::leave's own owner refusal.
 *
 * Runs on the EXISTING `bcc_gated_group_revoke_sweep` twicedaily cron
 * (the bcc-trust.php handler calls both sweeps) with its OWN rotation
 * cursor option, so the NFT sweep's budget/rotation is untouched.
 *
 * Permanent-opt-out trap: PeepSoGroupWriter::leave fires
 * peepso_action_group_user_delete, whose listener writes a PERMANENT
 * opt-out for non-self removals. This sweep sets the SHARED
 * {@see NftGroupRevokeService::$systemRevokeInProgress} guard around its
 * leave() calls so the listener skips the permanent opt-out for OUR
 * automated revokes — while still writing it for genuine PeepSo-UI mod
 * evictions (the listener's delegator-kind arm).
 *
 * Bounded + rotated: at most SWEEP_BATCH_SIZE member re-verifications
 * and SWEEP_GROUP_BUDGET groups per tick; the per-wallet 5-minute delegation
 * cache inside the eligibility service means a group's members sharing a
 * validator cost one LCD call per member-wallet, not per (member, group) pair.
 *
 * A tick also ends by itself: no new member is started RUN_SECONDS after it
 * began, and the place is saved with every member, so a tick that is stopped
 * from outside goes on behind the member it was busy with. Who that was is
 * remembered: {@see $cutOff}.
 *
 * The walk is a keyset on group id, so every group is eventually reached
 * however many exist. The saved cursor means "resume at the first group with
 * an id at or above this, at this member offset"; the offset only applies if
 * that exact group still exists. A removed member is told by bell, and only a
 * removed member: see {@see notifyRemoved()}.
 *
 * @package BCC\Trust\Onchain\Services
 */

namespace BCC\Trust\Onchain\Services;

use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Onchain\Repositories\ValidatorGroupRepository;
use BCC\Trust\Onchain\ValueObjects\DelegationVerdict;
use BCC\Trust\Onchain\ValueObjects\ValidatorGatedGroupConfig;

if (!defined('ABSPATH')) {
    exit;
}

final class ValidatorGroupRevokeService
{
    /** Default per-tick cap on member re-verifications. Filterable. */
    public const SWEEP_BATCH_SIZE = 200;

    /**
     * Groups visited per tick. A group of nothing but its owner spends no member
     * budget, so this is what bounds a tick across many of them.
     */
    public const SWEEP_GROUP_BUDGET = 500;

    /**
     * No new member is started this many seconds after THIS sweep began. It
     * runs after the NFT sweep in the same cron request, which has its own
     * limit, so the time is counted from here and not from the request.
     *
     * A member already started is checked to the end, however long the chain
     * takes: cutting a check short would answer UNKNOWN, and UNKNOWN never
     * removes anyone.
     */
    public const RUN_SECONDS = 20;

    /** Cut off this many times in a row at the same place, that place is passed over for one rotation. */
    private const CUT_OFF_LIMIT = 2;

    /** Places remembered at once; the oldest go first. */
    private const CUT_OFF_MAX = 20;

    /** Option storing the rotation cursor across ticks (own cursor —
     *  never shared with the NFT sweep's), who is being checked right now
     *  ('checking') and {@see $cutOff} ('cut_off'). */
    private const CURSOR_OPTION = 'bcc_validator_group_revoke_cursor';

    /** Member-read page size per group (PeepSoGroupRepository caps at 100). */
    private const MEMBER_PAGE_SIZE = 100;

    /**
     * One sweep at a time, as {@see NftGroupRevokeService::SWEEP_LOCK} (F-69).
     * Two overlapping ticks (a slow tick still running when the next cron
     * fires, or the cron beside a manual run) read the same members, both
     * revoke them, and both write the `validator_group_revoked` audit row and
     * the removal bell. Session-scoped MySQL advisory lock, non-blocking, so
     * the overlapping tick skips instead of queueing. Its OWN name: the NFT
     * sweep runs first on the same cron hook and must not block this one.
     */
    public const SWEEP_LOCK = 'bcc_validator_group_revoke_sweep';

    /** Seconds the chain is asked for in a check of one member. Out of time is "unknown". */
    private const RECHECK_SECONDS = 20;

    /** Seconds a tick waits for SWEEP_LOCK: a check of one member must not cost it its turn. */
    public const SWEEP_LOCK_WAIT = 30;

    /**
     * Where a tick was cut off, "group:user" => how many times in a row. Cut
     * off twice in a row at the same place, the check passes over that place
     * for one rotation, so the rest of the community is still checked.
     *
     * ⚠ It never removes anybody. A removal needs a check that came to its end
     * in the same tick.
     *
     * @var array<string, int>
     */
    private array $cutOff = [];

    public function __construct(
        private readonly DelegationEligibilityService $eligibility,
        /** @var (\Closure(int, int): void)|null Replaces the bell, for tests only. */
        private readonly ?\Closure $removalNotifier = null,
        /** @var (\Closure(): float)|null Seconds now, for tests only. */
        private readonly ?\Closure $clock = null,
    ) {}

    /**
     * Check ONE member now, after they removed a wallet on this community's
     * chain ({@see WalletRemovalCommunityCheck}). The regular check's rules
     * and its lock, so nobody is removed or told twice. The owner stays.
     *
     * {@see MissingWalletStop} is not asked: a missing wallet is the member's
     * own doing here, not a fault.
     *
     * @return 'revoked'|'busy'|'kept'|'unknown'|'not_member'|'owner'|'not_delegator_group'|'locked'
     */
    public function recheckMember(int $userId, int $groupId): string
    {
        if ($userId <= 0 || $groupId <= 0) {
            return 'not_member';
        }
        if (!\BCC\Core\DB\AdvisoryLock::acquire(self::SWEEP_LOCK, 0)) {
            return 'locked';
        }

        try {
            $config = ValidatorGroupRepository::getGateConfig($groupId);
            if ($config === null) {
                return 'not_delegator_group';
            }
            $status = (string) PeepSoGroupRepository::getMembershipStatus($userId, $groupId);
            if (!str_starts_with($status, 'member')) {
                return 'not_member';
            }
            if ($status === 'member_owner') {
                return 'owner';
            }

            $verdict = $this->verdictForMember($userId, $config, time() + self::RECHECK_SECONDS);
            if (!$verdict->isIneligible()) {
                return $verdict->isUnknown() ? 'unknown' : 'kept';
            }
            if ($this->revokeMember($userId, $groupId, $config, $verdict, 'wallet_removed')) {
                return 'revoked';
            }

            return str_starts_with((string) PeepSoGroupRepository::getMembershipStatus($userId, $groupId), 'member') ? 'busy' : 'not_member';
        } finally {
            \BCC\Core\DB\AdvisoryLock::release(self::SWEEP_LOCK);
        }
    }

    /**
     * Run one bounded, rotated revoke tick.
     *
     * The whole tick runs under SWEEP_LOCK. When another tick or a check of
     * one member still holds it after SWEEP_LOCK_WAIT seconds, this
     * one does nothing and reports `skipped_overlap: true`. When the lock
     * primitive itself is missing it also does nothing (fail closed: an
     * unserialized sweep is the bug) and logs an error.
     *
     * `skipped_cut_off` counts places passed over ({@see $cutOff}).
     *
     * `stopped_early` says the tick ended on its member budget or its time
     * with members left to check.
     *
     * @return array{checked: int, revoked: int, skipped_unknown: int, groups_touched: int, stopped_early: bool, skipped_overlap: bool, skipped_cut_off: int, held_no_wallet: int, wallet_counts_failed: int}
     */
    public function sweep(): array
    {
        if (!class_exists('\\BCC\\Core\\DB\\AdvisoryLock')) {
            \BCC\Core\Log\Logger::error('[bcc-trust] Delegator-community revoke sweep cannot be serialized: AdvisoryLock is unavailable', [
                'lock' => self::SWEEP_LOCK,
            ]);
            return self::emptyStats(true);
        }
        if (!\BCC\Core\DB\AdvisoryLock::acquire(self::SWEEP_LOCK, self::SWEEP_LOCK_WAIT)) {
            return self::emptyStats(true); // Another tick is running — never overlap.
        }

        try {
            $stop = new MissingWalletStop(MissingWalletStop::DELEGATORS);

            return array_replace($this->runSweep($stop), $stop->finish());
        } finally {
            \BCC\Core\DB\AdvisoryLock::release(self::SWEEP_LOCK);
        }
    }

    /**
     * @return array{checked: int, revoked: int, skipped_unknown: int, groups_touched: int, stopped_early: bool, skipped_overlap: bool, skipped_cut_off: int, held_no_wallet: int, wallet_counts_failed: int}
     */
    private static function emptyStats(bool $skippedOverlap): array
    {
        return ['checked' => 0, 'revoked' => 0, 'skipped_unknown' => 0, 'groups_touched' => 0, 'stopped_early' => false, 'skipped_overlap' => $skippedOverlap, 'skipped_cut_off' => 0, 'held_no_wallet' => 0, 'wallet_counts_failed' => 0];
    }

    /**
     * The tick itself; only ever called under SWEEP_LOCK by sweep().
     *
     * @return array{checked: int, revoked: int, skipped_unknown: int, groups_touched: int, stopped_early: bool, skipped_overlap: bool, skipped_cut_off: int, held_no_wallet: int, wallet_counts_failed: int}
     */
    private function runSweep(MissingWalletStop $stop): array
    {
        $batchCap = (int) apply_filters('bcc_validator_group_revoke_batch_size', self::SWEEP_BATCH_SIZE);
        if ($batchCap < 1) {
            $batchCap = self::SWEEP_BATCH_SIZE;
        }

        $stats  = self::emptyStats(false);
        $stopAt = $this->now() + self::RUN_SECONDS;

        $cursor       = $this->readCursor();
        $this->cutOff = $this->readCutOff();
        $startId = $cursor['group_id'];

        $processed = 0;
        $visited   = 0;
        $afterId   = max(0, $startId - 1);
        $wrapped   = false;

        while ($visited < self::SWEEP_GROUP_BUDGET) {
            $groupIds = ValidatorGroupRepository::listValidatorGroupIdsAfter($afterId, self::SWEEP_GROUP_BUDGET - $visited);

            if ($groupIds === []) {
                if ($wrapped) {
                    break; // No delegator communities at all.
                }
                // Past the last group: go round to the first.
                $wrapped = true;
                $afterId = 0;
                continue;
            }

            foreach ($groupIds as $groupId) {
                if ($wrapped && $groupId >= $startId) {
                    // Back where this tick started: the rotation is complete.
                    $this->writeCursor(['group_id' => $groupId, 'offset' => 0]);
                    return $stats;
                }

                if ($visited > 0 && $this->now() >= $stopAt) {
                    $this->writeCursor(['group_id' => $groupId, 'offset' => 0]);
                    $stats['stopped_early'] = true;
                    return $stats; // Out of time; this group is next.
                }

                $visited++;
                $afterId = $groupId;

                $config = ValidatorGroupRepository::getGateConfig($groupId);
                if ($config === null) {
                    continue; // No longer a delegator community — skip.
                }
                $stop->visit($groupId, $config->chainId);

                // The saved offset belongs to the saved group. If that group
                // is gone, this is the next one, and it starts from its top.
                $offset = (!$wrapped && $groupId === $startId) ? $cursor['offset'] : 0;

                if (!$this->sweepGroup($groupId, $config, $offset, $batchCap, $stopAt, $processed, $stop, $stats)) {
                    $stats['stopped_early'] = true;
                    return $stats; // Out of budget or time; sweepGroup saved the cursor.
                }
            }
        }

        // Spent the group budget, or found nothing to do: next tick carries on
        // past the last group visited.
        $this->writeCursor(['group_id' => $afterId + 1, 'offset' => 0]);

        return $stats;
    }

    /**
     * Page through one group's active members. False when the member budget or
     * the time ran out inside it, having saved where to resume.
     *
     * ⚠ THE OFFSET ADVANCES PAST MEMBERS STILL PRESENT, NOT PAST THE PAGE.
     * listGroupMembers() is OFFSET-paged, and a removal moves every later row up
     * one, so adding the full page size skips as many members as were removed.
     * A member who stayed, who is the owner, or whose leave() was refused is
     * still in the list, so they count; only a real removal doesn't. That can't
     * spin: a removal spends budget and shortens the list, and anything else
     * moves the offset.
     *
     * ⚠ THE PLACE IS SAVED BEFORE A MEMBER'S CHECK, as if they stay, and put
     * back by one if they are removed. A check can outlast the process (many
     * wallets, a slow chain). Saved afterwards, the next tick would start with
     * the same member, end the same way, and never reach anyone behind them.
     * So a member whose check was cut off waits for the next rotation.
     *
     * @param array{checked: int, revoked: int, skipped_unknown: int, groups_touched: int, stopped_early: bool, skipped_overlap: bool, skipped_cut_off: int, held_no_wallet: int, wallet_counts_failed: int} $stats
     */
    private function sweepGroup(int $groupId, ValidatorGatedGroupConfig $config, int $offset, int $batchCap, float $stopAt, int &$processed, MissingWalletStop $stop, array &$stats): bool
    {
        $touchedThisGroup = false;

        while (true) {
            if ($processed >= $batchCap) {
                // Out of budget mid-group — resume here next tick.
                $this->writeCursor(['group_id' => $groupId, 'offset' => $offset]);
                if ($touchedThisGroup) {
                    $stats['groups_touched']++;
                }
                return false;
            }

            $remaining = $batchCap - $processed;
            $pageSize  = (int) min(self::MEMBER_PAGE_SIZE, $remaining);
            $members   = PeepSoGroupRepository::listGroupMembers($groupId, $offset, $pageSize);
            if ($members === []) {
                break; // End of this group's member list.
            }

            foreach ($members as $member) {
                $userId = (int) $member->user_id;
                if ($userId <= 0) {
                    $offset++;
                    continue;
                }

                // Owners (the operator) are never revoked.
                // PeepSoGroupWriter::leave also refuses them; the
                // short-circuit avoids a pointless LCD call.
                if ((string) $member->role === 'member_owner') {
                    $offset++;
                    continue;
                }

                $key = $groupId . ':' . $userId;
                if (($this->cutOff[$key] ?? 0) >= self::CUT_OFF_LIMIT) {
                    // One less, so the next rotation checks here again.
                    $this->cutOff[$key] = self::CUT_OFF_LIMIT - 1;
                    $stats['skipped_cut_off']++;
                    $offset++;
                    continue;
                }

                if ($processed > 0 && $this->now() >= $stopAt) {
                    // Out of time: resume at this member next tick.
                    $this->writeCursor(['group_id' => $groupId, 'offset' => $offset]);
                    if ($touchedThisGroup) {
                        $stats['groups_touched']++;
                    }
                    return false;
                }

                $offset++;
                $this->writeCursor(['group_id' => $groupId, 'offset' => $offset], $userId);

                $touchedThisGroup = true;
                $stats['checked']++;
                $processed++;

                $verdict = $this->verdictForMember($userId, $config);
                unset($this->cutOff[$key]); // It came to an end, whatever it says.

                if ($verdict->isUnknown()) {
                    // LCD couldn't verify — FAIL OPEN on revoke:
                    // skip, retry next tick. Never revoke on a hiccup.
                    $stats['skipped_unknown']++;
                    continue;
                }

                if ($verdict->noWallet && !$stop->mayRemove($userId, $groupId, $config->chainId)) {
                    // Too many at once, or not counted: kept ({@see MissingWalletStop}).
                    continue;
                }

                if ($verdict->isIneligible()) {
                    if ($this->revokeMember($userId, $groupId, $config, $verdict)) {
                        $stats['revoked']++;
                        // Everyone behind them moved up by one.
                        $offset--;
                        $this->writeCursor(['group_id' => $groupId, 'offset' => $offset]);
                    }
                    continue;
                }
                // ELIGIBLE → keep.
            }

            if (count($members) < $pageSize) {
                break; // Short page = end of group.
            }
        }

        if ($touchedThisGroup) {
            $stats['groups_touched']++;
        }

        return true;
    }

    /**
     * Re-derive a member's delegation verdict. Isolated so a single
     * member's failure can't escape the loop; an unexpected throw is
     * treated as UNKNOWN (skip), never a revoke.
     */
    private function verdictForMember(int $userId, ValidatorGatedGroupConfig $config, ?int $deadlineAt = null): DelegationVerdict
    {
        try {
            return $this->eligibility->verdictFor($userId, $config, $deadlineAt);
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::warning('[bcc-trust] validator revoke-sweep eligibility check failed', [
                'user_id'  => $userId,
                'group_id' => $config->groupId,
                'error'    => $e->getMessage(),
            ]);
            return DelegationVerdict::unknown($config->minStake, null);
        }
    }

    /**
     * Revoke one ineligible member. Sets the SHARED system-revoke guard
     * around the leave() so the peepso_action_group_user_delete listener
     * skips the permanent opt-out — this is a re-verification revoke,
     * NOT a mod eviction; the user re-qualifies instantly on
     * re-delegation (NO opt-out of any kind is written).
     *
     * Returns true only on a real removal (owner-refusal /
     * PeepSo-absence returns false → no audit row). Somebody who was gone
     * already answers false too, and the walk then passes over one member
     * until the next rotation: it counts them as still listed.
     */
    private function revokeMember(int $userId, int $groupId, ValidatorGatedGroupConfig $config, DelegationVerdict $verdict, string $via = 'revoke_sweep'): bool
    {
        // ⚠ leave() answers true when there was nobody to remove, so it can't
        // tell us this sweep removed anyone. Someone who left or was banned
        // between the member read and now, or whom an overlapping tick already
        // removed, is not removed here: no audit row, no notice.
        if (!str_starts_with((string) PeepSoGroupRepository::getMembershipStatus($userId, $groupId), 'member')) {
            return false;
        }

        NftGroupRevokeService::$systemRevokeInProgress = true;
        try {
            $left = \BCC\Core\PeepSo\PeepSoGroupWriter::leave($userId, $groupId);
        } finally {
            // Always clear — even on a throw — so the guard can't stay
            // stuck on and suppress a later genuine mod-eviction opt-out.
            NftGroupRevokeService::$systemRevokeInProgress = false;
        }

        if (!$left) {
            return false;
        }

        // Audit first (accountability), then the bell in notifyRemoved().
        AuditLogger::log(
            'validator_group_revoked',
            $groupId,
            [
                'reason'           => $verdict->noWallet ? 'no_wallet_on_chain' : 'reverification_ineligible',
                'min_stake'        => $config->minStake,
                'best_known_stake' => $verdict->bestKnownStake,
                'via'              => $via,
            ],
            'group',
            $userId
        );

        $this->notifyRemoved($userId, $groupId);

        return true;
    }

    /**
     * The bell, and only after a real removal: this runs on one line of one path,
     * so an UNKNOWN verdict, a refused leave() and any leave outside this sweep
     * can't reach it. The removal has already happened and is audited, so nothing
     * going wrong here may undo it or stop the rest of the sweep.
     */
    private function notifyRemoved(int $userId, int $groupId): void
    {
        try {
            if ($this->removalNotifier !== null) {
                ($this->removalNotifier)($userId, $groupId);
                return;
            }
            Plugin::instance()->notificationDispatcher()->onDelegatorGroupMemberRemoved($userId, $groupId);
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::warning('[bcc-trust] delegator-group removal notice failed', [
                'user_id'  => $userId,
                'group_id' => $groupId,
                'error'    => $e->getMessage(),
            ]);
        }
    }

    private function now(): float
    {
        return $this->clock !== null ? ($this->clock)() : microtime(true);
    }

    /**
     * @return array{group_id: int, offset: int}
     */
    private function readCursor(): array
    {
        $raw = get_option(self::CURSOR_OPTION, []);
        if (!is_array($raw)) {
            return ['group_id' => 0, 'offset' => 0];
        }
        return [
            'group_id' => isset($raw['group_id']) ? (int) $raw['group_id'] : 0,
            'offset'   => isset($raw['offset']) ? max(0, (int) $raw['offset']) : 0,
        ];
    }

    /**
     * The remembered places, and the one where the last tick was cut off, if
     * it was: 'checking' is written with their place, and every
     * later write, the one at the end of a tick included, leaves it out.
     *
     * Whoever left, or whose community is no longer a delegator community, is
     * dropped here. A read that fails drops them too; that only forgets.
     *
     * @return array<string, int>
     */
    private function readCutOff(): array
    {
        $raw = get_option(self::CURSOR_OPTION, []);
        if (!is_array($raw)) {
            return [];
        }

        $found = is_array($raw['cut_off'] ?? null) ? $raw['cut_off'] : [];
        if ((int) ($raw['checking'] ?? 0) > 0) {
            $key = (int) ($raw['group_id'] ?? 0) . ':' . (int) $raw['checking'];
            $n   = (int) ($found[$key] ?? 0) + 1;
            unset($found[$key]);
            $found[$key] = $n; // the newest, so last
        }

        $kept = [];
        foreach (array_slice($found, -self::CUT_OFF_MAX, null, true) as $key => $n) {
            [$groupId, $userId] = array_map('intval', explode(':', (string) $key, 2)) + [0, 0];
            if ((int) $n > 0
                && str_starts_with((string) PeepSoGroupRepository::getMembershipStatus($userId, $groupId), 'member')
                && ValidatorGroupRepository::getGateConfig($groupId) !== null
            ) {
                $kept[$groupId . ':' . $userId] = min((int) $n, self::CUT_OFF_LIMIT);
            }
        }

        return $kept;
    }

    /**
     * @param array{group_id: int, offset: int} $cursor
     * @param int $checking the member whose check starts now, 0 for nobody
     */
    private function writeCursor(array $cursor, int $checking = 0): void
    {
        $value = [
            'group_id' => (int) $cursor['group_id'],
            'offset'   => max(0, (int) $cursor['offset']),
        ];
        if ($checking > 0) {
            $value['checking'] = $checking;
        }
        if ($this->cutOff !== []) {
            $value['cut_off'] = $this->cutOff;
        }
        update_option(self::CURSOR_OPTION, $value, false);
    }
}
