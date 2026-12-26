<?php

namespace BCC\Trust\Disputes\Domain;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Dispute status — string-backed validator (not a PHP enum).
 *
 * Only these four values may appear in the bcc_disputes.status column.
 *
 * Since Rank Phase 6 (Wave 3) the dispute's vote runs on the generic
 * poll engine; poll outcomes map onto these terminal values in
 * DisputeVoteService (passed → accepted, failed → rejected,
 * inconclusive → timeout_no_quorum).
 */
final class DisputeStatus
{
    /** The community vote is open. */
    public const REVIEWING         = 'reviewing';
    /**
     * The community vote is closed and a staff member has to decide. No time
     * limit ends it, and nothing about the case has changed yet: the
     * downvote counts as before, nobody is penalised, nobody is told a
     * result. Only a stored staff decision (DisputeDecisionRepository) moves
     * a dispute on from here.
     */
    public const AWAITING_STAFF    = 'awaiting_staff';
    public const ACCEPTED          = 'accepted';
    public const REJECTED          = 'rejected';
    public const DISMISSED         = 'dismissed';
    /**
     * "No decision": the community vote had no clear result, and staff did
     * not decide the case either. Distinguished from REJECTED so that the
     * adjudicator is NOT invoked, nobody is penalised, and the dispute
     * counts for or against nobody. The downvote stays as it is.
     * (Disputes that ended before staff confirmed results carry it too: the
     * vote expired without quorum or majority.)
     */
    public const TIMEOUT_NO_QUORUM = 'timeout_no_quorum';

    /**
     * The statuses of an OPEN dispute, as a SQL list for `status IN (…)`.
     * Every query that asks "is there still a dispute here?" uses this, so a
     * dispute waiting for staff counts exactly like one being voted on.
     */
    public const OPEN_SQL = "'reviewing','awaiting_staff'";

    /** What a staff member can decide. The last one is "no decision". */
    public const STAFF_DECISIONS = [
        self::ACCEPTED,
        self::REJECTED,
        self::TIMEOUT_NO_QUORUM,
    ];

    /** @var list<string> */
    private const ALL = [
        self::REVIEWING,
        self::AWAITING_STAFF,
        self::ACCEPTED,
        self::REJECTED,
        self::DISMISSED,
        self::TIMEOUT_NO_QUORUM,
    ];

    /**
     * Fail-fast validator: returns the value when valid, throws LogicException otherwise.
     * No defaults, no fallbacks, no coercion — dispute state is a state machine.
     */
    public static function assert(string $value): string
    {
        if (!in_array($value, self::ALL, true)) {
            throw new \LogicException("Invalid dispute status: '{$value}'");
        }
        return $value;
    }

    /** Is the dispute still open (being voted on, or waiting for staff)? */
    public static function isOpen(string $status): bool
    {
        return $status === self::REVIEWING || $status === self::AWAITING_STAFF;
    }
}
