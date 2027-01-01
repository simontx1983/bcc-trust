<?php

namespace BCC\Trust\Disputes\Services;

use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The downvote a dispute is about, as it is right now.
 *
 * It can be gone by the time staff decide: its writer took it back or changed
 * it, or moderation removed it.
 * The staff page, the decision and the carrying out all ask here, so they
 * agree on what "the downvote is still there" means.
 *
 * @phpstan-import-type VoteRow from VoteRepository
 */
final class DisputedDownvote
{
    /** The mark of a downvote that is no longer there. */
    public const GONE = 'gone';

    /**
     * The downvote, locked until the caller's transaction ends, or null when
     * it was taken back, removed, or turned into an upvote.
     *
     * "Gone" is only answered when the row was really read: a failed read
     * throws, because nothing is removed and nobody is penalised for a
     * downvote that is gone.
     *
     * @phpstan-return VoteRow|null
     * @throws RepositoryReadFailure
     */
    public static function lock(VoteRepository $votes, int $voteId): ?object
    {
        // The strict read comes first: lockOneForUpdate() answers a failed
        // read with "no rows".
        if (!$votes->lockActiveForDispute($voteId)) {
            return null;
        }

        $rows = $votes->lockOneForUpdate($voteId);
        if ($rows === []) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'the locked downvote could not be read');
        }

        return (int) $rows[0]->vote_type > 0 ? null : $rows[0];
    }

    /**
     * A short mark of what staff were shown. The decision carries it back, and
     * another mark by then means: look again.
     *
     * @phpstan-param VoteRow|null $vote
     * @param bool $hidden Is its review hidden by staff?
     */
    public static function mark(?object $vote, bool $hidden): string
    {
        return $vote === null
            ? self::GONE
            : hash('sha256', $vote->id . '|' . $vote->vote_type . '|' . self::textHash($vote) . ($hidden ? '|hidden' : ''));
    }

    /** @phpstan-param VoteRow $vote */
    public static function textHash(object $vote): string
    {
        return hash('sha256', ($vote->reason ?? '') . "\x1F" . ($vote->explanation ?? ''));
    }
}
