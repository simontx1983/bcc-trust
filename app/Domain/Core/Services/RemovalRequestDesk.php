<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Repositories\BlockedFileRepository;
use BCC\Trust\Core\Repositories\RemovalRequestLogRepository;
use BCC\Trust\Core\Repositories\RemovalRequestRepository;
use BCC\Trust\Core\Support\TypedText;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * What the people who answer removal requests see and do.
 *
 * A step is written down before it happens. When that fails, it doesn't
 * happen, and opening a request is such a step.
 *
 * Whoever does anything with a request has it from then on.
 *
 * Two endings need both people, one asks and the other one agrees: a refusal,
 * and every ending of a request of which a picture was brought back. After
 * closing, only the other person can bring a picture back, and that opens the
 * request again, with every other one that needs the same block.
 *
 * It does not ask who is calling: the route in front of it does.
 *
 * @phpstan-import-type RemovalRow from RemovalRequestRepository
 * @phpstan-type Block array{block: string, files: int, closed: int, gone: int, others: int, by: int, at: string}
 * @phpstan-type Refused array{error: string, message: string}
 */
final class RemovalRequestDesk
{
    public const ACTIONS  = ['take', 'block', 'undo', 'same_elsewhere', 'close'];
    public const OUTCOMES = ['removed', 'not_found', 'refused'];

    /** From the request to its answer. */
    public const HOURS = 48;

    public const PER_PAGE = 50;

    private const MAX_TEXT = 2000;

    public function __construct(
        private readonly RemovalRequestRepository $requests,
        private readonly RemovalRequestLogRepository $log,
        private readonly BlockedFileRepository $files,
        private readonly PictureBlockService $pictures
    ) {
    }

    /**
     * Nothing that was typed is in here.
     *
     * @return array{items: list<array<string, mixed>>, has_more: bool}|Refused
     */
    public function page(bool $open, int $page): array
    {
        try {
            $rows   = $this->requests->page($open, self::PER_PAGE + 1, (max(1, $page) - 1) * self::PER_PAGE);
            $shown  = array_slice($rows, 0, self::PER_PAGE);
            $blocks = $this->files->blocksFor(array_map(static fn (object $row): int => (int) $row->id, $shown));
        } catch (RepositoryReadFailure) {
            return self::unavailable();
        }

        return [
            'items'    => array_map(static fn (object $row): array => self::view($row, $blocks[(int) $row->id] ?? []), $shown),
            'has_more' => count($rows) > self::PER_PAGE,
        ];
    }

    /** @return array<string, mixed>|Refused */
    public function open(int $id, int $userId): array
    {
        try {
            $row = $this->requests->find($id);
            if ($row === null) {
                return self::notFound();
            }
            $this->log->add($id, $userId, 'opened', '', gmdate('Y-m-d H:i:s'));

            return self::view($row, $this->blocksOf($id)) + [
                // Null when it can't be decrypted.
                'details' => $this->requests->detailsOf($id),
                'steps'   => array_map(static fn (array $step): array => [
                    'by'   => self::nameOf($step['user_id']),
                    'step' => $step['step'],
                    'note' => $step['note'],
                    'at'   => self::time($step['at']),
                ], $this->log->of($id)),
            ];
        } catch (RepositoryException | RepositoryReadFailure) {
            return self::unavailable();
        }
    }

    /**
     * @param array{address?: mixed, block?: mixed, outcome?: mixed, reason?: mixed} $input unchecked
     * @return array<string, mixed>|Refused the request as it is now, and what came of it
     */
    public function act(int $id, int $userId, string $action, #[\SensitiveParameter] array $input): array
    {
        try {
            $row = $this->requests->find($id);
            if ($row === null) {
                return self::notFound();
            }
            // A picture can come back later too, when somebody objects.
            if ($row->closed_at !== null && $action !== 'undo') {
                return self::conflict('This request is closed.');
            }
            $result = match ($action) {
                'take'           => $this->take($row, $userId),
                'block'          => $this->block($id, $userId, $input['address'] ?? null),
                'undo'           => $this->undo($row, $userId, $input['block'] ?? null),
                'same_elsewhere' => $this->sameElsewhere($id, $userId, $input['block'] ?? null),
                'close'          => $this->close($row, $userId, $input['outcome'] ?? null, $input['reason'] ?? null),
                default          => self::invalid('Choose what to do.'),
            };
            if (isset($result['error'])) {
                return $result;
            }

            return ['result' => $result, 'request' => self::view($this->requests->find($id) ?? $row, $this->blocksOf($id))];
        } catch (RepositoryException | RepositoryReadFailure) {
            return self::unavailable();
        }
    }

    /**
     * @param RemovalRow $row
     * @return array<string, mixed>
     * @throws RepositoryException
     */
    private function take(object $row, int $userId): array
    {
        $this->step((int) $row->id, $userId, 'took');
        if ($row->kind === RemovalRequestWatch::TEST) {
            $this->requests->close((int) $row->id, RemovalRequestWatch::TEST, $userId, gmdate('Y-m-d H:i:s'));
        }

        return ['status' => 'taken'];
    }

    /**
     * Without an address of its own: the place the request names.
     *
     * @return array<string, mixed>
     * @throws RepositoryException|RepositoryReadFailure
     */
    private function block(int $id, int $userId, #[\SensitiveParameter] mixed $address): array
    {
        $typed = TypedText::clean($address);
        if ($typed === null) {
            return self::invalid('Give the address of one picture or one post.');
        }
        $place = $typed === '' ? ($this->requests->detailsOf($id)['place'] ?? '') : $typed;
        if ($place === '' || mb_strlen($place, 'UTF-8') > self::MAX_TEXT) {
            return self::invalid('Give the address of one picture or one post.');
        }
        $this->step($id, $userId, 'asked_to_block', $place);

        return $this->came($id, $userId, $this->pictures->block($place, $id, $userId));
    }

    /**
     * @param RemovalRow $row
     * @return array<string, mixed>
     * @throws RepositoryException|RepositoryReadFailure
     */
    private function undo(object $row, int $userId, mixed $block): array
    {
        $id = (int) $row->id;
        if ($row->closed_at !== null && (int) $row->closed_by === $userId) {
            return self::conflict('You closed this request. The other person can bring the picture back.');
        }
        $ours = $this->ownBlock($id, $block);
        if ($ours === null) {
            return self::notFound();
        }
        $this->step($id, $userId, 'asked_to_bring_back', $ours);
        $this->reopen($id, $userId, $ours);
        $result = $this->pictures->undo($ours, $userId);
        // Somebody can have closed one while the files moved.
        $this->reopen($id, $userId, $ours);

        return $this->came($id, $userId, $result);
    }

    /**
     * Opens every closed request that needs this block. Whoever brings the
     * picture back has this one, the others ring.
     *
     * @throws RepositoryException
     */
    private function reopen(int $id, int $userId, string $block): void
    {
        $at = gmdate('Y-m-d H:i:s');
        $this->log->addToClosedWith($block, $userId, 'opened_again', $at);
        $this->requests->reopenAllWith($block);
        $this->requests->take($id, $userId, $at);
    }

    /**
     * @return array<string, mixed>
     * @throws RepositoryException|RepositoryReadFailure
     */
    private function sameElsewhere(int $id, int $userId, mixed $block): array
    {
        $ours = $this->ownBlock($id, $block);
        if ($ours === null) {
            return self::notFound();
        }
        $this->step($id, $userId, 'searched', $ours);

        return $this->pictures->sameElsewhere($ours);
    }

    /**
     * @param RemovalRow $row
     * @return array<string, mixed>
     * @throws RepositoryException|RepositoryReadFailure
     */
    private function close(object $row, int $userId, mixed $outcome, #[\SensitiveParameter] mixed $reason): array
    {
        $id = (int) $row->id;
        if (!is_string($outcome) || !in_array($outcome, self::OUTCOMES, true)) {
            return self::invalid('Choose how it ended.');
        }
        $why = TypedText::clean($reason);
        if ($why === null || mb_strlen($why, 'UTF-8') > self::MAX_TEXT) {
            return self::invalid(sprintf('The reason can have up to %d characters.', self::MAX_TEXT));
        }
        $blocks  = $this->blocksOf($id);
        $offline = array_sum(array_column($blocks, 'closed'));
        $gone    = array_sum(array_column($blocks, 'gone'));
        $back    = array_sum(array_column($blocks, 'files')) - $offline - $gone;
        if ($outcome === 'not_found' && $blocks !== []) {
            return self::conflict('A picture was found. Close it as removed, or as refused.');
        }
        if ($outcome === 'removed' && $blocks !== [] && $offline + $gone === 0) {
            return self::conflict('The picture is online again. Close it as refused.');
        }
        if (($offline === 0 || $back > 0) && $why === '') {
            return self::invalid('Say why.');
        }
        if ($outcome === 'refused' && $offline > 0) {
            return self::conflict('Bring the pictures back first.');
        }
        if ($outcome === 'refused' || $back > 0) {
            $asked = (int) $row->asked_by;
            if ($asked === $userId && $row->asked_for === $outcome) {
                return self::conflict('The other person must agree.');
            }
            if ($asked === 0 || $asked === $userId || $row->asked_for !== $outcome) {
                $this->step($id, $userId, 'asked_to_close', $outcome . ': ' . $why);

                return $this->requests->askToClose($id, $outcome, $userId, $asked) ? ['status' => 'waits_for_second'] : $this->tooLate($id, $userId, 'Somebody else was faster. Please look again.');
            }
        }
        $this->step($id, $userId, $outcome, $why);

        return $this->requests->close($id, $outcome, $userId, gmdate('Y-m-d H:i:s')) ? ['status' => 'closed'] : $this->tooLate($id, $userId, 'This request is closed.');
    }

    /** @throws RepositoryException */
    private function step(int $id, int $userId, string $step, #[\SensitiveParameter] string $note = ''): void
    {
        $at = gmdate('Y-m-d H:i:s');
        $this->log->add($id, $userId, $step, $note, $at);
        $this->requests->take($id, $userId, $at);
    }

    /**
     * Writes down what came of a step.
     *
     * @param array<string, mixed> $result with its `status`
     * @return array<string, mixed>
     * @throws RepositoryException
     */
    private function came(int $id, int $userId, array $result): array
    {
        $this->log->add($id, $userId, 'result', (string) $result['status'], gmdate('Y-m-d H:i:s'));

        return $result;
    }

    /**
     * Somebody else closed it, or asked first, after the step was written down.
     *
     * @return Refused
     * @throws RepositoryException
     */
    private function tooLate(int $id, int $userId, string $message): array
    {
        $this->came($id, $userId, ['status' => 'too_late']);

        return self::conflict($message);
    }

    /** @throws RepositoryReadFailure */
    private function ownBlock(int $id, mixed $block): ?string
    {
        foreach ($this->blocksOf($id) as $ours) {
            if ($ours['block'] === $block) {
                return $ours['block'];
            }
        }

        return null;
    }

    /**
     * @return list<Block>
     * @throws RepositoryReadFailure
     */
    private function blocksOf(int $id): array
    {
        return $this->files->blocksFor([$id])[$id] ?? [];
    }

    /**
     * @param RemovalRow $row
     * @param list<Block> $blocks
     * @return array<string, mixed>
     */
    private static function view(object $row, array $blocks): array
    {
        $due = (int) strtotime($row->received_at . ' UTC') + self::HOURS * HOUR_IN_SECONDS;

        return [
            'id'          => (int) $row->id,
            'number'      => $row->number,
            'kind'        => $row->kind,
            'good_faith'  => $row->good_faith === '1',
            'bot_check'   => match ($row->checked) {
                '1'     => 'passed',
                '0'     => 'failed',
                default => 'none',
            },
            'received_at' => self::time($row->received_at),
            'due_at'      => gmdate('Y-m-d\TH:i:s\Z', $due),
            'hours_left'  => $row->closed_at === null ? (int) floor(($due - time()) / HOUR_IN_SECONDS) : null,
            'taken_by'    => self::nameOf((int) $row->taken_by),
            // One person asks to close it, the other one must agree.
            'asked_by'    => self::nameOf((int) $row->asked_by),
            'asked_for'   => $row->asked_for === '' ? null : $row->asked_for,
            'outcome'     => $row->outcome === '' ? null : $row->outcome,
            'closed_by'   => self::nameOf((int) $row->closed_by),
            'closed_at'   => $row->closed_at === null ? null : self::time($row->closed_at),
            'blocks'      => array_map(static fn (array $block): array => [
                'block'  => $block['block'],
                'files'  => $block['files'],
                'closed' => $block['closed'],
                // Deleted or replaced meanwhile: can't come back.
                'gone'   => $block['gone'],
                // More requests that name a picture of this block.
                'others' => $block['others'],
                // Null = the server did it by itself.
                'by'     => self::nameOf($block['by']),
                'at'     => self::time($block['at']),
            ], $blocks),
        ];
    }

    private static function nameOf(int $userId): ?string
    {
        if ($userId === 0) {
            return null;
        }
        $user = get_userdata($userId);

        return $user === false ? '#' . $userId : $user->display_name;
    }

    private static function time(string $utc): string
    {
        return str_replace(' ', 'T', $utc) . 'Z';
    }

    /** @return Refused */
    private static function invalid(string $message): array
    {
        return ['error' => 'bcc_invalid_request', 'message' => $message];
    }

    /** @return Refused */
    private static function conflict(string $message): array
    {
        return ['error' => 'bcc_conflict', 'message' => $message];
    }

    /** @return Refused */
    private static function notFound(): array
    {
        return ['error' => 'bcc_not_found', 'message' => 'Not found.'];
    }

    /** @return Refused */
    private static function unavailable(): array
    {
        return ['error' => 'bcc_unavailable', 'message' => 'That didn’t work. Please open the request again to see what was done.'];
    }
}
