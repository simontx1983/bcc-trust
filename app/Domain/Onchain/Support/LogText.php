<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Support;

use BCC\Trust\Core\Security\AuditMeta;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Makes a provider error text safe to write down.
 *
 * A log needs the service, the status and the reason, not the request. What a
 * failed request says about itself is written by cURL, WordPress or the
 * provider, so accounts, query strings and keys are replaced here by
 * {@see AuditMeta::REDACTED_MARKER}.
 *
 * ⚠ WHEN IN DOUBT, IT REMOVES. A long opaque token is treated as an address or
 * a key without asking which one. Contract and validator addresses are public,
 * but nothing in the text tells them apart from a member's wallet.
 *
 * ⚠ FOR FREE TEXT ONLY. A value with a key of its own belongs in the logger's
 * context array, where bcc-core redacts it by key.
 */
final class LogText
{
    private const REMOVED = AuditMeta::REDACTED_MARKER;

    /**
     * Applied in this order: a whole URL first, so that no later rule sees
     * half of one; the long tokens last, for whatever is still there.
     */
    private const RULES = [
        // Line breaks would let a provider's text start a log line of its own.
        '/[\x00-\x1F\x7F]+/' => ' ',

        // A URL keeps scheme, host and port. Some providers put the key in
        // the path, so everything behind the host goes, and a login before it.
        '~\b([a-z][a-z0-9+.\-]*://)(?:[^\s/?#]*@)?([^\s/?#@]+)[/?#]\S+~i' => '$1$2/' . self::REMOVED,
        '~\b([a-z][a-z0-9+.\-]*://)[^\s/?#]*@~i'                          => '$1',

        // A contract question carries its whole content, encoded, in the path.
        '~/smart/\S+~i' => '/smart/' . self::REMOVED,

        // The query string of a path without a host.
        '/\?\S+/' => '?' . self::REMOVED,

        // login:password@host without a scheme, and email addresses.
        '/\S+@\S+/' => self::REMOVED,

        // A key, token or password by name in JSON. The audit log's rules, which
        // run first, know every other way of writing one.
        '/"([\w\-]*(?:key|token|secret|password)[\w\-]*)"\s*:\s*"[^"]*"/i' => '"$1":"' . self::REMOVED . '"',

        // Account names that are words: alice.near.
        '/(?<![\w.\-])[a-z0-9_\-]+(?:\.[a-z0-9_\-]+)*\.(?:near|testnet|tg|eth|sol)(?!\.?[\w\-])/i' => self::REMOVED,

        // Addresses, transaction hashes and keys, also URL-encoded: 32
        // characters or more of any kind, or 20 or more with a digit among
        // them. RPC method names such as alchemy_getContractMetadata are
        // shorter and have no digit.
        '/(?<![\w+%\-])(?:[\w+%\-]{32,}|(?=[A-Za-z_+%\-]*\d)[\w+%\-]{20,})/' => self::REMOVED,
    ];

    public static function clean(string $text): string
    {
        // Passwords and tokens by name: the audit log's own rules.
        $clean = preg_replace(array_keys(self::RULES), array_values(self::RULES), AuditMeta::scrubCredentials($text));

        // null (here) or '' (from the audit rules) = the expression engine gave
        // up. The text was not checked then, so nothing of it is passed on.
        return $clean === null || ($clean === '' && $text !== '') ? self::REMOVED : $clean;
    }
}
