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
 * @phpstan-type Attribution array{actor_user_id:int,page_id:int,owner_user_id:int|null,role:'administrator'|'representative'|null,links_unrestricted:bool,body_hash:string|null}
 */
final class ValidatorContentAttributionRepository
{
    use GuardsReadFailures;

    public const META_KEY = '_bcc_validator_content_attribution';

    /** @throws \RuntimeException */
    public static function store(int $postId, PagePowerContext $context): void
    {
        if ($postId <= 0) {
            throw new \InvalidArgumentException('Content is required for an attribution snapshot.');
        }
        if ((self::forPosts([$postId])[$postId] ?? null) !== null) {
            throw new \RuntimeException('Content attribution is immutable.');
        }
        self::replace($postId, [
            'actor_user_id' => $context->actorId,
            'page_id' => $context->pageId,
            'owner_user_id' => $context->ownerUserId,
            'role' => $context->postedRole(),
            'links_unrestricted' => $context->may(PageClaimRolePolicy::POWER_LINKS_UNRESTRICTED),
            'body_hash' => hash('sha256', self::storedBody($postId, $context->actorId)),
        ]);
    }

    /**
     * An authorized body edit changes only its safety stamp. In particular,
     * a changed team role never rewrites the original public attribution.
     *
     * @throws \RuntimeException
     */
    public static function restampBody(int $postId, PagePowerContext $context): void
    {
        $snapshot = self::forPosts([$postId])[$postId] ?? null;
        if ($snapshot === null
            || $snapshot['actor_user_id'] !== $context->actorId
            || $snapshot['page_id'] !== $context->pageId
            || $snapshot['owner_user_id'] !== $context->ownerUserId
        ) {
            throw new \RuntimeException('The original content attribution is unavailable.');
        }
        $snapshot['body_hash'] = hash('sha256', self::storedBody($postId, $context->actorId));
        $snapshot['links_unrestricted'] = $context->may(PageClaimRolePolicy::POWER_LINKS_UNRESTRICTED);
        self::replace($postId, $snapshot);
    }

    /** @param Attribution $snapshot */
    private static function replace(int $postId, array $snapshot): void
    {
        $raw = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        if (!PostMetaRepository::replaceWithOneRow($postId, self::META_KEY, $raw)) {
            throw new \RuntimeException('The content attribution could not be stored.');
        }
    }

    /** Read back the actual bytes after WordPress sanitization and slashing. */
    private static function storedBody(int $postId, int $actorId): string
    {
        global $wpdb;
        $rows = self::runRead($wpdb->prepare(
            "SELECT ID, post_author, post_content FROM {$wpdb->posts} WHERE ID = %d LIMIT 1",
            $postId
        ), __FUNCTION__, true);
        if (count($rows) !== 1
            || (($rows[0]->ID ?? null) !== $postId && ($rows[0]->ID ?? null) !== (string) $postId)
            || (($rows[0]->post_author ?? null) !== $actorId && ($rows[0]->post_author ?? null) !== (string) $actorId)
            || !isset($rows[0]->post_content) || !is_string($rows[0]->post_content)
        ) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'The saved content is unavailable.');
        }
        return $rows[0]->post_content;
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
        foreach ($postIds as $postId) {
            if ($postId <= 0) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Content attribution is unavailable.');
            }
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
            || (isset($row['body_hash']) && (!is_string($row['body_hash']) || preg_match('/^[a-f0-9]{64}$/D', $row['body_hash']) !== 1))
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
            'body_hash' => $row['body_hash'] ?? null,
        ];
    }
}
