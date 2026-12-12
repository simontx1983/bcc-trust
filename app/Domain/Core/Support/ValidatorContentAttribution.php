<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

use BCC\Trust\Onchain\Repositories\ValidatorContentAttributionRepository;
use BCC\Trust\Onchain\Services\PageClaimRolePolicy;
use BCC\Trust\Onchain\Services\PagePowerContext;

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
     * Format an identity already admitted by the caller's canonical profile
     * policy. This helper never decides visibility or accepts private fields.
     *
     * @param array{id:int,handle:string,display_name:string,avatar_url:string} $summary
     * @return UserRef
     */
    public static function userRef(array $summary): array
    {
        return [
            'user_id' => $summary['id'],
            'handle' => $summary['handle'],
            'display_name' => $summary['display_name'],
            'avatar_url' => $summary['avatar_url'] !== '' ? $summary['avatar_url'] : null,
        ];
    }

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
    public static function bodyLinks(string $body, ?array $snapshot, ?PagePowerContext $current = null): array
    {
        if ($snapshot === null || $snapshot['role'] === null) {
            return [];
        }
        // A past grant never removes a present-day interstitial. The caller
        // supplies a fresh context; failure to obtain one stays restrictive.
        $unrestricted = $snapshot['links_unrestricted']
            && $snapshot['body_hash'] !== null
            && hash_equals($snapshot['body_hash'], hash('sha256', $body))
            && $current !== null
            && $current->actorId === $snapshot['actor_user_id']
            && $current->pageId === $snapshot['page_id']
            && $current->ownerUserId === $snapshot['owner_user_id']
            && $current->may(PageClaimRolePolicy::POWER_LINKS_UNRESTRICTED);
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
            $out[] = ['url' => $url, 'interstitial' => !$unrestricted];
            if (count($out) === 100) {
                break;
            }
        }
        return $out;
    }
}
