<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Repositories;

use BCC\Core\Repositories\PostMetaRepository;
use BCC\Trust\Onchain\Services\PageClaimRolePolicy;
use BCC\Trust\Onchain\Services\PagePowerContext;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Write-time validator authorship, stored before content becomes readable.
 * Absence means a legacy owner item; malformed or unreadable is not absence.
 *
 * @phpstan-type Attribution array{actor_user_id:int,page_id:int,owner_user_id:int|null,role:'administrator'|'representative'|null,links_unrestricted:bool}
 */
final class ValidatorContentAttributionRepository
{
    public const META_KEY = '_bcc_validator_content_attribution';

    /** @throws \RuntimeException */
    public static function store(int $postId, PagePowerContext $context): void
    {
        if ($postId <= 0) {
            throw new \InvalidArgumentException('Content is required for an attribution snapshot.');
        }
        $raw = json_encode([
            'actor_user_id' => $context->actorId,
            'page_id' => $context->pageId,
            'owner_user_id' => $context->ownerUserId,
            'role' => $context->postedRole(),
            'links_unrestricted' => $context->may(PageClaimRolePolicy::POWER_LINKS_UNRESTRICTED),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        if (!PostMetaRepository::replaceWithOneRow($postId, self::META_KEY, $raw)) {
            throw new \RuntimeException('The content attribution could not be stored.');
        }
    }

    /**
     * @param list<int> $postIds
     * @return array<int,Attribution|null>
     * @throws RepositoryReadFailure
     */
    public static function forPosts(array $postIds): array
    {
        if ($postIds === []) {
            return [];
        }
        $read = PostMetaRepository::valuesOrUnknown($postIds, [self::META_KEY]);
        if ($read === null) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Content attribution is unavailable.');
        }
        $out = [];
        foreach ($postIds as $id) {
            $snapshot = null;
            foreach ($read[$id][self::META_KEY] ?? [] as $raw) {
                $item = self::decode($raw);
                if ($item === null || ($snapshot !== null && $item !== $snapshot)) {
                    throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Content attribution is unavailable.');
                }
                $snapshot = $item;
            }
            $out[$id] = $snapshot;
        }
        return $out;
    }

    /** @return Attribution|null */
    private static function decode(string $raw): ?array
    {
        $row = json_decode($raw, true);
        if (!is_array($row)
            || !is_int($row['actor_user_id'] ?? null) || $row['actor_user_id'] <= 0
            || !is_int($row['page_id'] ?? null) || $row['page_id'] <= 0
            || !array_key_exists('owner_user_id', $row)
            || ($row['owner_user_id'] !== null && (!is_int($row['owner_user_id']) || $row['owner_user_id'] <= 0))
            || !array_key_exists('role', $row)
            || !is_bool($row['links_unrestricted'] ?? null)
        ) {
            return null;
        }
        $role = $row['role'];
        if ($role !== null && $role !== PageClaimRolePolicy::ROLE_ADMINISTRATOR && $role !== PageClaimRolePolicy::ROLE_REPRESENTATIVE) {
            return null;
        }
        if ($role === null && $row['owner_user_id'] !== $row['actor_user_id']) {
            return null;
        }
        return [
            'actor_user_id' => $row['actor_user_id'],
            'page_id' => $row['page_id'],
            'owner_user_id' => $row['owner_user_id'],
            'role' => $role,
            'links_unrestricted' => $row['links_unrestricted'],
        ];
    }
}
