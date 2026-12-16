<?php
/**
 * OAuth link exception
 *
 * Thrown by the GitHub / X link flow when a step cannot proceed. The
 * `reason` is a fixed code: it is what the callback puts in the redirect and
 * what `complete` maps to an error code. It never carries provider text.
 *
 * @package BCC\Trust\Core\Exceptions
 */

namespace BCC\Trust\Core\Exceptions;

if (!defined('ABSPATH')) {
    exit;
}

final class OAuthLinkException extends \RuntimeException
{
    /** The state did not match, or it expired or was already used. */
    public const INVALID_STATE = 'invalid_state';

    /** The provider gave no real account id (or username) to link. */
    public const NO_ACCOUNT = 'no_account';

    /** The ticket is malformed or does not match the parked result. */
    public const INVALID_TICKET = 'invalid_ticket';

    /** Nothing is parked for this member (never started, expired, or already used). */
    public const NO_PENDING = 'no_pending';

    /** The token cannot be stored (encryption key missing): fail closed. */
    public const UNAVAILABLE = 'unavailable';

    /** Any other failure; details stay in the server log. */
    public const ERROR = 'error';

    public string $reason;

    public function __construct(string $reason)
    {
        parent::__construct($reason);
        $this->reason = $reason;
    }
}
