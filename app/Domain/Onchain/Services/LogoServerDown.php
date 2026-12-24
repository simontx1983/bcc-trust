<?php

namespace BCC\Trust\Onchain\Services;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A logo server gave no answer (none in time, a server error, or "too many
 * requests"), so nothing is known about the logo. Not the same as an answer
 * without a usable picture.
 */
final class LogoServerDown extends \RuntimeException
{
    /**
     * The response, when there is one that says something about the logo.
     *
     * @param array<string, mixed>|\WP_Error $response
     * @return array<string, mixed>
     * @throws self
     */
    public static function unlessAnswered($response): array
    {
        if (is_wp_error($response)) {
            throw new self('no answer');
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code === 429 || $code >= 500) {
            throw new self('HTTP ' . $code);
        }

        return $response;
    }
}
