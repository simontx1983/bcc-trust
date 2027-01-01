<?php

namespace BCC\Trust\Onchain\Services;

use BCC\Core\DB\AdvisoryLock;
use BCC\Trust\Core\Repositories\PeepSoQueryRepository;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Brings a validator page's PeepSo ownership (the page owner role,
 * post_author, the owner-keyed score rows) in line with what the CLAIMS say,
 * after a relationship change committed.
 *
 * It runs ONLY from cron (a single event a minute after the change, and a
 * bounded 5-minute sweep that retries), never inline in a staff request: a
 * page write from a logged-in editor would fire the page save handlers as
 * that editor. Some page-access checks still use PeepSo ownership or
 * post_author, so existing claim-revoke paths also release inline.
 *
 * Rules (security's design check):
 *  - No parameters from the change: the page's desired owner is read FRESH
 *    from the claims, fail-closed. A failed read or an AMBIGUOUS page does
 *    nothing (a metric), never a demotion.
 *  - It reuses the existing writers. A promotion goes through
 *    PeepSoIntegration::onPageClaimed() (it only ever moves post_author FROM
 *    0, then ensures the PeepSo owner row and moves the score rows); a
 *    release goes through releaseClaimedPage() (it skips while any verified
 *    claim binds the page, skips a banned owner with an audit row, demotes
 *    the owner role, frees post_author, moves the score rows).
 *  - Just before releasing, the departing author is re-checked: if they
 *    still hold the page through any verified claim (or the read fails), the
 *    page is left alone.
 *  - A RELEASE (no verified owner left) is made only when the author has
 *    DEPARTED, by the same rule as a swap: their account is gone, or their
 *    own owner row on the page is now revoked. A living author the claims
 *    never named is left alone and reported, like any manual reassignment.
 *  - A SWAP (the author is not the desired owner) is made only when the
 *    author has DEPARTED: they hold no verified claim on the page (re-read)
 *    AND either they once owned it through a claim that is now revoked (a
 *    wallet proof superseded their staff approval) or their account is
 *    gone. It goes through PeepSoIntegration::swapClaimedPageOwner():
 *    demote, then a compare-and-set of post_author, banned pages skipped.
 *  - Any other author the claims do not name (a manual reassignment) is
 *    left alone and reported (page_owner_misaligned), never overwritten.
 *  - A page is done only when its score rows name its author too. While they
 *    can't be moved it stays queued: one try per run, logged and counted.
 *    Where somebody else is still the page's PeepSo owner, nothing is moved
 *    and the page is reported.
 *  - The page's delegator group follows the same claims, in the same run and
 *    whatever the page's own step answered ({@see DelegatorGroupOwnerAligner}).
 *    Until its owner is right too, the page stays queued.
 *  - One run per page at a time (a per-page advisory lock); a second run
 *    is a no-op. An aligned page appends an `owner_aligned` row.
 *
 * Pages still to align are kept in a bounded option, which the sweep
 * retries and the admin health view lists.
 *
 * @package BCC\Trust\Onchain\Services
 */
final class PageOwnershipAligner
{
    public const HOOK         = 'bcc_validator_page_owner_align';
    public const SWEEP_HOOK   = 'bcc_validator_page_owner_align_sweep';
    public const PENDING      = 'bcc_validator_pages_to_align';
    public const MAX_PENDING  = 200;
    public const SWEEP_BATCH  = 20;

    /** Validator pages the discovery pass looks at per sweep, and its cursor. */
    public const DISCOVERY_BATCH  = 20;
    public const DISCOVERY_CURSOR = 'bcc_validator_align_discovery_cursor';

    private const PENDING_LOCK      = 'bcc_validator_pages_to_align';
    private const PENDING_LOCK_WAIT = 5;

    public const OUTCOME_ALIGNED    = 'aligned';
    public const OUTCOME_NOOP       = 'noop';
    public const OUTCOME_LOCKED     = 'locked';
    public const OUTCOME_UNKNOWN    = 'unknown';
    public const OUTCOME_MISALIGNED = 'misaligned';

    /** Queue $pageId: a single align event a minute from now, and the retry list. */
    public static function schedule(int $pageId): void
    {
        if ($pageId <= 0) {
            return;
        }
        self::remember($pageId);
        $args = [$pageId];
        if (wp_next_scheduled(self::HOOK, $args) === false
            && wp_schedule_single_event(time() + 60, self::HOOK, $args) === false
        ) {
            \BCC\Core\Log\Logger::warning('[bcc-trust] page ownership align could not be scheduled; the sweep will retry', ['page_id' => $pageId]);
        }
    }

    /** Cron: align one page. */
    public static function align(int $pageId): string
    {
        if ($pageId <= 0) {
            return self::OUTCOME_NOOP;
        }
        $lock = 'bcc_page_owner_align:' . $pageId;
        if (!AdvisoryLock::acquire($lock, 0)) {
            return self::OUTCOME_LOCKED; // another run has it; the sweep retries
        }
        try {
            $outcome    = self::alignLocked($pageId);
            $handedOver = $outcome === self::OUTCOME_ALIGNED;
            if ($outcome === self::OUTCOME_ALIGNED || $outcome === self::OUTCOME_NOOP) {
                $settled = self::withScoreRows($pageId, $outcome);
                // Null: this run handed the page over, and the next one may
                // find everything right and have nothing to say about it.
                $handedOver = $settled === self::OUTCOME_ALIGNED || ($settled === null && $handedOver);
                $outcome    = $settled ?? self::OUTCOME_UNKNOWN;
            }
            $group = DelegatorGroupOwnerAligner::align($pageId); // counts its own failures
        } finally {
            AdvisoryLock::release($lock);
        }

        if ($outcome === self::OUTCOME_ALIGNED || $outcome === self::OUTCOME_NOOP) {
            if ($group === DelegatorGroupOwnerAligner::OUTCOME_ALIGNED || $group === DelegatorGroupOwnerAligner::OUTCOME_NOOP) {
                self::forget($pageId);
            } else {
                $outcome = $group; // the page is done, its group isn't
            }
            // The stored page row names the owner: refresh it now that the page has the right one.
            \BCC\Trust\Core\Services\PageReadModelSync::markDirty($pageId);
        } else {
            self::recordNotAligned($outcome);
        }
        ClaimRepository::deleteRowsOfFormerAuthors($pageId);
        if ($handedOver) {
            $author = self::author($pageId);
            RelationshipLogWriter::appendStandalone([
                'action'          => 'owner_aligned',
                'page_id'         => $pageId,
                'subject_user_id' => null,
                'actor_kind'      => 'system',
                'actor_user_id'   => null,
                'payload'         => ['author' => $author],
            ]);
            // The page takes its new owner's bonus, as after a wallet claim.
            // A released page was cleared in alignLocked().
            if ($author > 0) {
                BonusService::recomputeAndApply($pageId, $author);
            }
        }

        return $outcome;
    }

    /**
     * Cron: discover departed owners' pages, then retry a bounded batch of
     * pages still to align. A page the batch could not align goes to the
     * BACK of the list, so pages stuck for good (a banned owner, ambiguous
     * claims, an author the claims never named) cannot hold the front and
     * starve every page behind them: each sweep reaches the next batch.
     */
    public static function sweep(): void
    {
        ClaimRepository::deleteRowsOfFormerAuthors(); // before discovery: only a present author can depart
        self::discover();
        $notAligned = [];
        foreach (array_slice(self::pending(), 0, self::SWEEP_BATCH) as $pageId) {
            $outcome = self::align($pageId);
            if ($outcome !== self::OUTCOME_ALIGNED && $outcome !== self::OUTCOME_NOOP) {
                $notAligned[] = $pageId;
            }
        }
        self::moveToBack($notAligned);
    }

    /**
     * The discovery pass: queue validator pages still authored by an owner
     * who has DEPARTED (their account is gone, or their owner row on the
     * page is revoked) and who holds no verified claim bound to the page. So
     * a page never stays owned by a deleted user even when the deletion's
     * revoke could not run. A hand-reassigned or legacy page (a living author
     * who never owned it through a claim) is never queued. Bounded per run;
     * a cursor walks the pages and wraps. Pages whose delegator group has
     * another owner than the claims name are queued too.
     */
    public static function discover(): void
    {
        $after = (int) get_option(self::DISCOVERY_CURSOR, 0);
        $found = ClaimRepository::pagesOwnedByDepartedAuthors($after, self::DISCOVERY_BATCH);
        foreach ([...$found, ...DelegatorGroupOwnerAligner::discover()] as $pageId) {
            self::remember($pageId);
        }
        update_option(self::DISCOVERY_CURSOR, count($found) < self::DISCOVERY_BATCH ? 0 : (int) end($found), false);
    }

    /**
     * Pages still waiting to be aligned, in retry order (the next sweep
     * takes the front), for the health view.
     *
     * @return list<int>
     */
    public static function pending(): array
    {
        $stored = get_option(self::PENDING, []);

        return is_array($stored) ? array_values(array_filter(array_map('intval', $stored), static fn (int $id): bool => $id > 0)) : [];
    }

    private static function alignLocked(int $pageId): string
    {
        try {
            $desired = ClaimRepository::resolveVerifiedOperatorForPageStrict($pageId);
        } catch (RepositoryReadFailure) {
            return self::OUTCOME_UNKNOWN;
        }
        if ($desired['state'] === ClaimRepository::OPERATOR_AMBIGUOUS) {
            return self::OUTCOME_UNKNOWN;
        }
        $desiredId = $desired['state'] === ClaimRepository::OPERATOR_RESOLVED ? (int) $desired['user_id'] : 0;
        $author    = self::author($pageId);
        $peepso    = \BCC\Trust\Core\Plugin::instance()->peepSoIntegration();

        if ($desiredId > 0) {
            if ($author !== 0 && $author !== $desiredId) {
                return self::swapFromDepartedOwner($pageId, $author, $desiredId, $peepso);
            }
            // A page made after the claim has no owner row yet.
            if (!ValidatorRelationshipService::giveNewPageItsOwner($pageId)) {
                return self::OUTCOME_UNKNOWN;
            }
            $peepso->onPageClaimed($desiredId, $pageId); // moves post_author only from 0; ensures the owner row

            return self::author($pageId) === $desiredId ? ($author === 0 ? self::OUTCOME_ALIGNED : self::OUTCOME_NOOP) : self::OUTCOME_MISALIGNED;
        }

        if ($author === 0) {
            return ValidatorRelationshipService::endTeamOfUnownedPage($pageId) ? self::OUTCOME_NOOP : self::OUTCOME_UNKNOWN;
        }
        try {
            if (ClaimRepository::userHoldsPageThroughAnyClaim($author, $pageId)) {
                return self::OUTCOME_NOOP; // the author still holds the page through another claim
            }
            $departed = self::authorDeparted($author, $pageId);
        } catch (RepositoryReadFailure) {
            return self::OUTCOME_UNKNOWN;
        }
        // Nobody owns the page, so it has no team.
        if (!ValidatorRelationshipService::endTeamOfUnownedPage($pageId)) {
            return self::OUTCOME_UNKNOWN;
        }
        if (!$departed) {
            return self::OUTCOME_MISALIGNED; // never release an author the claims never named
        }
        $peepso->releaseClaimedPage($pageId, $author);
        if (self::author($pageId) !== 0) {
            return self::OUTCOME_MISALIGNED; // skipped (banned, still bound) or failed: reported
        }
        BonusService::clearForUnownedPage($pageId);

        return self::OUTCOME_ALIGNED;
    }

    /**
     * The page has the right author; its score rows must name the same one.
     * Rows that name somebody else are moved, and this run is then the one
     * that aligned the page.
     *
     * @param self::OUTCOME_ALIGNED|self::OUTCOME_NOOP $outcome
     * @return string|null null when it could not be read whom they name; a
     *         run that could not move them answers "unknown", and the one
     *         that does is the one that aligned the page
     */
    private static function withScoreRows(int $pageId, string $outcome): ?string
    {
        $scores = \BCC\Trust\Core\Plugin::instance()->scoreRepository();
        try {
            if (!$scores->namesAnotherThanTheAuthor($pageId)) {
                return $outcome;
            }
        } catch (\Throwable $e) {
            self::scoreRowsNotSettled($pageId, $e);

            return null;
        }
        try {
            $otherOwner = PeepSoQueryRepository::otherPageOwnerId($pageId, self::author($pageId));
            if ($otherOwner !== null && $otherOwner > 0) {
                return self::OUTCOME_MISALIGNED; // two owners are named: not ours to decide
            }
            if ($otherOwner === null) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'the page\'s PeepSo owner could not be read');
            }
            $scores->followTheAuthor($pageId);
        } catch (\Throwable $e) {
            self::scoreRowsNotSettled($pageId, $e);

            return self::OUTCOME_UNKNOWN;
        }
        if (self::author($pageId) === 0) {
            BonusService::clearForUnownedPage($pageId); // also what was written while the rows named the former owner
        }

        return self::OUTCOME_ALIGNED;
    }

    private static function scoreRowsNotSettled(int $pageId, \Throwable $e): void
    {
        \BCC\Core\Log\Logger::error('[bcc-trust] page ownership align: score rows not moved to the page\'s author; the sweep tries again', [
            'page_id' => $pageId,
            'error'   => $e->getMessage(),
        ]);
        self::remember($pageId); // discovery looks for authors, so it would not find a freed page again
    }

    /**
     * The page is the desired owner's by the claims but still authored by
     * someone else: swap only from an owner who has DEPARTED (see the class
     * rules); otherwise report it. Every read fail-closed.
     *
     * @param \BCC\Trust\Core\Integration\PeepSoIntegration $peepso
     */
    private static function swapFromDepartedOwner(int $pageId, int $author, int $desiredId, object $peepso): string
    {
        try {
            if (ClaimRepository::userHoldsPageThroughAnyClaim($author, $pageId)) {
                return self::OUTCOME_MISALIGNED; // the author still holds the page through a claim
            }
            $departed = self::authorDeparted($author, $pageId);
        } catch (RepositoryReadFailure) {
            return self::OUTCOME_UNKNOWN;
        }
        if (!$departed) {
            return self::OUTCOME_MISALIGNED; // never overwrite an author the claims do not name
        }
        $peepso->swapClaimedPageOwner($pageId, $author, $desiredId);

        return self::author($pageId) === $desiredId ? self::OUTCOME_ALIGNED : self::OUTCOME_MISALIGNED;
    }

    /**
     * Has the author DEPARTED the page: their account is gone, or their own
     * owner row on it is now revoked (their claim ended)? The one rule for a
     * release, a swap and the discovery read. Fail-closed.
     *
     * @throws RepositoryReadFailure
     */
    private static function authorDeparted(int $author, int $pageId): bool
    {
        return !ClaimRepository::accountExistsStrict($author) || ClaimRepository::userHadRevokedOwnerRowOnPage($author, $pageId);
    }

    /**
     * One metric per outcome that left the page unaligned. Each event is a
     * literal, so the trust↔core metric registration check can see it.
     */
    private static function recordNotAligned(string $outcome): void
    {
        switch ($outcome) {
            case self::OUTCOME_LOCKED:
                \BCC\Core\Observability\DegradationMetrics::record('validator_relationships', 'page_owner_locked');
                break;
            case self::OUTCOME_UNKNOWN:
                \BCC\Core\Observability\DegradationMetrics::record('validator_relationships', 'page_owner_unknown');
                break;
            default:
                \BCC\Core\Observability\DegradationMetrics::record('validator_relationships', 'page_owner_misaligned');
        }
    }

    /** The page's post_author, read past the object cache. */
    private static function author(int $pageId): int
    {
        clean_post_cache($pageId);

        return (int) get_post_field('post_author', $pageId);
    }

    private static function remember(int $pageId): void
    {
        self::withPendingLock(static function () use ($pageId): void {
            $pending = self::freshPending();
            if (in_array($pageId, $pending, true)) {
                return;
            }
            $pending[] = $pageId;
            if (count($pending) > self::MAX_PENDING) {
                \BCC\Core\Observability\DegradationMetrics::record('validator_relationships', 'align_backlog_full');
                $pending = array_slice($pending, -self::MAX_PENDING);
            }
            update_option(self::PENDING, $pending, false);
        });
    }

    private static function forget(int $pageId): void
    {
        self::withPendingLock(static function () use ($pageId): void {
            $pending = self::freshPending();
            $kept    = array_values(array_filter($pending, static fn (int $id): bool => $id !== $pageId));
            if ($kept !== $pending) {
                update_option(self::PENDING, $kept, false);
            }
        });
    }

    /**
     * Move $pageIds behind every other pending page, in the order given, in
     * one write. Only pages still listed move: a page another process forgot
     * (aligned) in the meantime is never put back.
     *
     * @param list<int> $pageIds
     */
    private static function moveToBack(array $pageIds): void
    {
        if ($pageIds === []) {
            return;
        }
        self::withPendingLock(static function () use ($pageIds): void {
            $pending = self::freshPending();
            $back    = array_values(array_filter($pageIds, static fn (int $id): bool => in_array($id, $pending, true)));
            if ($back === []) {
                return;
            }
            $rotated = array_merge(
                array_values(array_filter($pending, static fn (int $id): bool => !in_array($id, $back, true))),
                $back
            );
            if ($rotated !== $pending) {
                update_option(self::PENDING, $rotated, false);
            }
        });
    }

    /**
     * The pending list as it is in the database NOW, for a read-modify-write
     * under the pending lock. get_option() answers from the request's option
     * cache (and, with a persistent cache, its in-memory copy), which another
     * process's write since then does not refresh: drop this option's cached
     * value, any stale "does not exist" entry, and an autoloaded copy, so the
     * read below goes to the database.
     *
     * @return list<int>
     */
    private static function freshPending(): array
    {
        wp_cache_delete(self::PENDING, 'options');
        $notoptions = wp_cache_get('notoptions', 'options');
        if (is_array($notoptions) && isset($notoptions[self::PENDING])) {
            unset($notoptions[self::PENDING]);
            wp_cache_set('notoptions', $notoptions, 'options');
        }
        $alloptions = wp_cache_get('alloptions', 'options');
        if (is_array($alloptions) && array_key_exists(self::PENDING, $alloptions)) {
            wp_cache_delete('alloptions', 'options');
        }

        return self::pending();
    }

    /**
     * The pending list is read-modify-write on one option: serialize it, so
     * a concurrent schedule() and forget() can never drop a page. Without the
     * lock nothing is written (logged); the page's own single event still
     * runs, and the next schedule() or sweep retries.
     */
    private static function withPendingLock(callable $write): void
    {
        if (!AdvisoryLock::acquire(self::PENDING_LOCK, self::PENDING_LOCK_WAIT)) {
            \BCC\Core\Log\Logger::warning('[bcc-trust] page ownership align: pending list busy; not updated this time', []);
            return;
        }
        try {
            $write();
        } finally {
            AdvisoryLock::release(self::PENDING_LOCK);
        }
    }
}
