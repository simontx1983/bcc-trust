<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\Log\Logger;
use BCC\Core\Security\Throttle;
use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Repositories\RemovalRequestRepository;
use BCC\Trust\Core\Security\TurnstileVerifier;
use BCC\Trust\Core\Support\RemovalRequestSettings;
use BCC\Trust\Core\Support\TypedText;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Somebody asks for a picture to be removed. They need no account.
 *
 * Saving comes first, and nothing behind it can undo it: not the bot check,
 * not the mail. There is no limit on the number of requests. The bot check
 * only sorts them, and above CHECKS_PER_MINUTE a request is saved without one:
 * a check waits for another company's server.
 *
 * Refused is only what nobody could act on: no place named, a kind this form
 * doesn't know, a text longer than its field. A missing contact, name or
 * statement is no reason.
 *
 * When the bot check passed and the place is the address of one picture of
 * ours or of one post, the server takes it offline at once
 * ({@see PictureBlockService}). The answer does not say so.
 *
 * What was typed goes encrypted into the table and nowhere else.
 *
 * @phpstan-type Refused array{error: string, message: string}
 */
final class RemovalRequestService
{
    public const KINDS = ['intimate_picture', 'child_abuse'];

    /** For the whole site. */
    public const CHECKS_PER_MINUTE = 20;

    /** The form's text fields, and how many characters each takes. */
    private const LENGTHS = ['place' => 2000, 'words' => 2000, 'contact' => 320, 'name' => 200];

    /** No letter or digit that can be mistaken for another one. */
    private const NUMBER_SIGNS = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    public function __construct(
        private readonly RemovalRequestRepository $requests,
        private readonly RemovalRequestMailer $mailer,
        private readonly PictureBlockService $pictures
    ) {
    }

    /**
     * @param array<string, mixed> $input the request's fields, unchecked
     * @return array{number: string}|Refused
     */
    public function submit(#[\SensitiveParameter] array $input): array
    {
        if (!RemovalRequestSettings::isOpen()) {
            return ['error' => 'bcc_not_found', 'message' => 'Not found.'];
        }
        $kind = $input['kind'] ?? null;
        if (!is_string($kind) || !in_array($kind, self::KINDS, true)) {
            return self::invalid('Choose what the picture shows.');
        }
        $typed = [];
        foreach (self::LENGTHS as $field => $length) {
            $text = TypedText::clean($input[$field] ?? null);
            if ($text === null || mb_strlen($text, 'UTF-8') > $length) {
                return self::invalid(sprintf('%s can have up to %d characters.', ucfirst($field), $length));
            }
            $typed[$field] = $text;
        }
        if ($typed['place'] === '') {
            return self::invalid('Tell us where the picture is.');
        }

        try {
            $saved = $this->requests->add([
                'client_key'  => self::clientKey($input['client_key'] ?? null),
                'number'      => self::newNumber(),
                'kind'        => $kind,
                'details'     => ['place' => $typed['place'], 'words' => $typed['words'], 'contact' => $typed['contact'], 'name' => $typed['name']],
                'good_faith'  => ($input['good_faith'] ?? false) === true,
                'received_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (RepositoryException) {
            Logger::error('[bcc-trust] a removal request was not saved');

            return ['error' => 'bcc_unavailable', 'message' => 'Your request could not be saved. Please try again in a moment.'];
        }

        if ($saved['created']) {
            $verdict = self::botCheck($input['captcha_token'] ?? null);
            if ($verdict !== TurnstileVerifier::UNAVAILABLE) {
                $this->requests->setChecked($saved['id'], $verdict === TurnstileVerifier::PASS);
            }
            if ($verdict !== TurnstileVerifier::FAIL && is_email($typed['contact']) !== false) {
                $this->mailer->queue($saved['id']);
            }
            // Last: a post can have many files.
            if ($verdict === TurnstileVerifier::PASS) {
                $this->pictures->blockForRequest($saved['id'], $typed['place']);
            }
        }

        return ['number' => $saved['number']];
    }

    /**
     * Cloudflare is not told the address the request came from.
     *
     * @return TurnstileVerifier::PASS|TurnstileVerifier::FAIL|TurnstileVerifier::UNAVAILABLE
     */
    private static function botCheck(mixed $token): string
    {
        $token = is_string($token) ? trim($token) : '';
        if (
            !TurnstileVerifier::isConfigured()
            || ($token !== '' && !Throttle::allow('removal_check', self::CHECKS_PER_MINUTE, MINUTE_IN_SECONDS, 'removal_check:all', countDenied: false))
        ) {
            return TurnstileVerifier::UNAVAILABLE;
        }

        return TurnstileVerifier::verify($token, '', TurnstileVerifier::ACTION_REMOVAL_REQUEST);
    }

    /** The form's own id for this request. Without a usable one, the request is taken as a new one. */
    private static function clientKey(mixed $sent): string
    {
        return is_string($sent) && preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i', $sent) === 1
            ? strtolower($sent)
            : wp_generate_uuid4();
    }

    /** Like "7KQM-3XRT": random, so it says nothing about how many requests there are. */
    private static function newNumber(): string
    {
        $number = '';
        for ($i = 0; $i < 8; $i++) {
            $number .= ($i === 4 ? '-' : '') . self::NUMBER_SIGNS[random_int(0, strlen(self::NUMBER_SIGNS) - 1)];
        }

        return $number;
    }

    /** @return Refused */
    private static function invalid(string $message): array
    {
        return ['error' => 'bcc_invalid_request', 'message' => $message];
    }
}
