<?php

namespace BCC\Trust\Disputes\DTO;

use BCC\Trust\Disputes\Domain\DisputeStatus;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A staff decision whose carrying out never finished: the dispute has its
 * result, but adjudication_status is still pending or failed.
 *
 * Consumed by DisputeScheduler's retry loop, which decides whether to
 * re-fire penalty hooks and increment reopen_count. Any corruption here
 * directly affects whether a user gets penalised or not — strict validation.
 *
 * Status is NARROWED to what staff can decide. The repository query filters on
 * these exact values, so an open or 'dismissed' status here would indicate DB
 * integrity failure and must fail-fast.
 */
final class OrphanedDisputeDTO
{
    public function __construct(
        public readonly int    $id,
        public readonly int    $vote_id,
        public readonly int    $page_id,
        public readonly int    $voter_id,
        public readonly int    $reporter_id,
        public readonly string $status,
        public readonly int    $reopen_count,
        /** The staff member who decided; the retry runs under their id. */
        public readonly int    $decided_by,
        public readonly bool   $apply_penalty,
    ) {
        $dto = 'OrphanedDisputeDTO';
        DTOAssert::positiveInt($id,          $dto, 'id');
        DTOAssert::positiveInt($vote_id,     $dto, 'vote_id');
        DTOAssert::positiveInt($page_id,     $dto, 'page_id');
        DTOAssert::positiveInt($voter_id,    $dto, 'voter_id');
        DTOAssert::positiveInt($reporter_id, $dto, 'reporter_id');
        DisputeStatus::assert($status);
        DTOAssert::enum($status, DisputeStatus::STAFF_DECISIONS, $dto, 'status');
        DTOAssert::positiveInt($decided_by, $dto, 'decided_by');
        DTOAssert::nonNegativeInt($reopen_count, $dto, 'reopen_count');
    }
}
