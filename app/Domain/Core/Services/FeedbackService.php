<?php
/**
 * A signed-in member's feedback: check, limit, save, and queue the mail.
 *
 * Saving comes first. Whatever happens to the mail, the member's message is
 * kept and they get the thank-you.
 *
 * What the member typed goes to the table and to the mail, nowhere else: no
 * log line and no answer repeats it.
 *
 * @package BCC\Trust\Core\Services
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\Log\Logger;
use BCC\Core\Security\Throttle;
use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\Repositories\FeedbackRepository;
use BCC\Trust\Core\Support\FeedbackContext;
use BCC\Trust\Core\Support\FeedbackKind;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

final class FeedbackService
{
    public const MESSAGE_MAX   = 2000;
    public const FOLLOW_UP_MAX = 500;

    /** Messages per member: this many in ten minutes, and this many in a day. */
    public const BURST_LIMIT  = 3;
    public const BURST_WINDOW = 600;
    public const DAILY_LIMIT  = 10;
    public const DAILY_WINDOW = 86400;

    public const REASON_TOO_FAST    = 'feedback_too_fast';
    public const REASON_DAILY_LIMIT = 'feedback_daily_limit';

    private const NOT_SAVED = 'Your message could not be saved. Please try again in a moment.';

    public function __construct(
        private readonly FeedbackRepository $feedback,
        private readonly FeedbackMailer $mailer
    ) {
    }

    /**
     * @param array<string, mixed> $input the request's fields, unchecked
     * @return array{received: true}|array{error: string, message: string, data?: array<string, string>}
     */
    public function submit(int $userId, #[\SensitiveParameter] array $input): array
    {
        if ($userId <= 0) {
            return ['error' => 'bcc_unauthorized', 'message' => 'Sign in required.'];
        }
        // Per-ACCOUNT limit on cheap self-scoped writes (F-134). It bounds
        // the repeats too, which the two limits below don't count.
        if (!Throttle::allow('me_write', AuthSupport::ME_WRITE_RATE_LIMIT, 60, 'me_write:' . $userId)) {
            return self::tooMany(self::REASON_TOO_FAST);
        }

        $kind = $input['kind'] ?? null;
        if (!is_string($kind) || !isset(FeedbackKind::LABELS[$kind])) {
            return self::invalid('Choose what kind of feedback this is.');
        }
        $key = $input['client_key'] ?? null;
        if (!is_string($key) || preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i', $key) !== 1) {
            return self::invalid('client_key must be a UUID.');
        }
        $message = self::text($input['message'] ?? null);
        if ($message === null || $message === '' || mb_strlen($message, 'UTF-8') > self::MESSAGE_MAX) {
            return self::invalid(sprintf('Your message must have 1 to %d characters.', self::MESSAGE_MAX));
        }
        $followUp = self::text($input['follow_up'] ?? '');
        if ($followUp === null || mb_strlen($followUp, 'UTF-8') > self::FOLLOW_UP_MAX) {
            return self::invalid(sprintf('The second answer can have up to %d characters.', self::FOLLOW_UP_MAX));
        }

        try {
            // The same message again, because its answer got lost: it is
            // here already, so it takes nothing from the limits.
            if ($this->feedback->has($userId, $key)) {
                return ['received' => true];
            }
            // A refused press doesn't count, so trying again never makes the wait longer.
            if (!Throttle::allow('feedback_burst', self::BURST_LIMIT, self::BURST_WINDOW, 'feedback_burst:' . $userId, countDenied: false)) {
                return self::tooMany(self::REASON_TOO_FAST);
            }
            if (!Throttle::allow('feedback_daily', self::DAILY_LIMIT, self::DAILY_WINDOW, 'feedback_daily:' . $userId, countDenied: false)) {
                return self::tooMany(self::REASON_DAILY_LIMIT);
            }

            $saved = $this->feedback->add([
                'user_id'             => $userId,
                'client_key'          => $key,
                'kind'                => $kind,
                'message'             => $message,
                'follow_up'           => $followUp === '' ? null : $followUp,
                'may_message'         => ($input['may_message'] ?? false) === true ? 1 : 0,
                'runs_validator_page' => self::runsValidatorPage($userId),
                'sent_at'             => gmdate('Y-m-d H:i:s'),
            ] + FeedbackContext::clean($input['context'] ?? null));
        } catch (RepositoryException | RepositoryReadFailure) {
            Logger::error('[bcc-trust] feedback was not saved', ['user_id' => $userId]);

            return ['error' => 'bcc_unavailable', 'message' => self::NOT_SAVED];
        }

        if ($saved['created']) {
            $this->mailer->queue($saved['id']);
        }

        return ['received' => true];
    }

    /**
     * Plain text as typed: one kind of line end, no control characters and no
     * marks that turn the reading direction around. Empty when nothing in it
     * can be seen, null when it is no text.
     */
    private static function text(#[\SensitiveParameter] mixed $typed): ?string
    {
        if ($typed === null) {
            return '';
        }
        if (!is_string($typed) || preg_match('//u', $typed) !== 1) {
            return null;
        }
        $text = str_replace(["\r\n", "\r"], "\n", $typed);
        $text = (string) preg_replace('/(?![\n\t])\p{Cc}|[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text);

        if (preg_match('/[^\s\p{Z}\p{Cf}]/u', $text) !== 1) {
            return '';
        }

        // The second half starts only where a run of blanks starts, so a long run is read once.
        return (string) preg_replace('/^[\s\p{Z}]++|(?<![\s\p{Z}])[\s\p{Z}]++\z/u', '', $text);
    }

    /** One read on the claims' member index. Null = could not be read; the message is saved all the same. */
    private static function runsValidatorPage(int $userId): ?int
    {
        try {
            return ClaimRepository::verifiedValidatorClaimExists($userId) ? 1 : 0;
        } catch (RepositoryReadFailure) {
            return null;
        }
    }

    /** @return array{error: string, message: string} */
    private static function invalid(string $message): array
    {
        return ['error' => 'bcc_invalid_request', 'message' => $message];
    }

    /** @return array{error: string, message: string, data: array<string, string>} */
    private static function tooMany(string $reason): array
    {
        return [
            'error'   => 'bcc_rate_limited',
            'message' => $reason === self::REASON_DAILY_LIMIT
                ? 'You have sent as many messages as we take in a day. Please try again tomorrow.'
                : 'That was a lot at once. Please try again in a few minutes.',
            'data'    => ['reason_code' => $reason],
        ];
    }
}
