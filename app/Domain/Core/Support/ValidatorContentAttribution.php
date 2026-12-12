<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

use BCC\Trust\Onchain\Repositories\ValidatorContentAttributionRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Pure wire projection of recorded authorship. A caller supplies only an
 * identity it has already admitted for THIS viewer, never a cached identity.
 *
 * @phpstan-import-type Attribution from ValidatorContentAttributionRepository
 * @phpstan-type UserRef array{user_id:int,handle:string,display_name:string,avatar_url:string|null}
 * @phpstan-type PostedBy array{user:UserRef|null,role:'administrator'|'representative',role_label:string}
 */
final class ValidatorContentAttribution
{
    /**
     * @param Attribution|null $snapshot
     * @param UserRef|null $visibleUser
     * @return PostedBy|null
     */
    public static function postedBy(?array $snapshot, ?array $visibleUser = null, bool $shared = false): ?array
    {
        if ($snapshot === null || $snapshot['role'] === null) {
            return null;
        }
        return [
            'user' => !$shared && ($visibleUser['user_id'] ?? null) === $snapshot['actor_user_id'] ? $visibleUser : null,
            'role' => $snapshot['role'],
            'role_label' => $snapshot['role'] === 'administrator' ? 'Administrator' : 'Representative',
        ];
    }

    /**
     * Only explicit HTTP(S) URLs become links in a team member's plain text.
     * A bounded tail remains plain text when a body contains many URLs.
     *
     * @param Attribution|null $snapshot
     * @return list<array{url:string,interstitial:bool}>
     */
    public static function bodyLinks(string $body, ?array $snapshot): array
    {
        if ($snapshot === null || $snapshot['role'] === null) {
            return [];
        }
        $count = preg_match_all('~https?://[^\s<>"\x00-\x20]+~iu', $body, $matches);
        if ($count === false || $count === 0) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach ($matches[0] as $candidate) {
            $url = rtrim($candidate, '.,;:!?)]}');
            if (strlen($url) > 2048 || filter_var($url, FILTER_VALIDATE_URL) === false || isset($seen[$url])) {
                continue;
            }
            $scheme = parse_url($url, PHP_URL_SCHEME);
            if (!is_string($scheme) || !in_array(strtolower($scheme), ['http', 'https'], true)) {
                continue;
            }
            $seen[$url] = true;
            $out[] = ['url' => $url, 'interstitial' => !$snapshot['links_unrestricted']];
            if (count($out) === 100) {
                break;
            }
        }
        return $out;
    }
}
