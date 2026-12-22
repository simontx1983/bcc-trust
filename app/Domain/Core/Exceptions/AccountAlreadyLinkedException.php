<?php
/**
 * Thrown when a provider account is already linked to a different member.
 *
 * A RepositoryException so existing catch blocks still see it; a subclass so
 * the `complete` endpoint can answer 409 without matching message text.
 *
 * @package BCC\Trust\Core\Exceptions
 */

namespace BCC\Trust\Core\Exceptions;

if (!defined('ABSPATH')) {
    exit;
}

final class AccountAlreadyLinkedException extends RepositoryException {}
