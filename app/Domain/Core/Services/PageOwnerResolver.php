<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\Contracts\PageOwnerResolverInterface;
use BCC\Trust\Core\Repositories\PeepSoQueryRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Who owns a page: PeepSo's owner rows or, when there are none, the author of
 * the page's post.
 *
 * Which method to ask:
 *  - being the owner FORBIDS something: ownersOrFail(). Everyone in the list
 *    counts.
 *  - being the owner ALLOWS something: isOwner(). Null is "could not be
 *    read": answer "try again later".
 *  - only to show something: getPageOwner(). When the owner can't be read it
 *    falls back to the page's author.
 *
 * Only what was really read is remembered, for the request.
 */
final class PageOwnerResolver implements PageOwnerResolverInterface
{
    /** @var array<int, list<int>> page id => its owners */
    private static array $ownerCache = [];

    /** @var array<int, true> pages whose second owner is in the log already */
    private static array $reported = [];

    /**
     * Read the owners of these pages in one go. If that fails, nothing is
     * remembered and each later question asks again.
     *
     * @param int[] $pageIds
     */
    public function primeOwnerCache(array $pageIds): void
    {
        try {
            self::load(array_values(array_map('intval', $pageIds)));
        } catch (RepositoryReadFailure) {
            // The read has logged it.
        }
    }

    /**
     * Everyone who owns the page; [] when nobody does.
     *
     * @return list<int>
     * @throws RepositoryReadFailure when it could not be read
     */
    public function ownersOrFail(int $pageId): array
    {
        self::load([$pageId]);

        return self::$ownerCache[$pageId] ?? [];
    }

    /**
     * Is this member the page's owner? Null when it could not be read.
     *
     * With owner rows of more than one person nobody is: a row can be left
     * over from an earlier owner.
     */
    public function isOwner(int $pageId, int $userId): ?bool
    {
        if ($pageId <= 0 || $userId <= 0) {
            return false;
        }
        try {
            $owners = $this->ownersOrFail($pageId);
        } catch (RepositoryReadFailure) {
            return null;
        }
        if (count($owners) > 1 && !isset(self::$reported[$pageId])) {
            self::$reported[$pageId] = true;
            \BCC\Core\Log\Logger::error('[bcc-trust] a page has more than one owner; what only its owner may do is refused', ['page_id' => $pageId]);
        }

        return $owners === [$userId];
    }

    /**
     * Is this the member's own page, for what nobody may do for their own
     * page? Every owner counts, and the author too. Null when not read.
     */
    public function isOwnPage(int $pageId, int $userId): ?bool
    {
        if ($pageId <= 0 || $userId <= 0) {
            return false;
        }
        $post = MemberSelfPageService::isSelfPage($pageId) ? null : get_post($pageId);
        if ($post instanceof \WP_Post && (int) $post->post_author === $userId) {
            return true;
        }
        try {
            return in_array($userId, $this->ownersOrFail($pageId), true);
        } catch (RepositoryReadFailure) {
            return null;
        }
    }

    /** To show, never to decide: see the class note. 0 when nobody owns it. */
    public function getPageOwner(int $pageId): int
    {
        try {
            return $this->ownersOrFail($pageId)[0] ?? 0;
        } catch (RepositoryReadFailure) {
            $post = get_post($pageId);

            return $post instanceof \WP_Post ? (int) $post->post_author : 0;
        }
    }

    /**
     * @param list<int> $pageIds
     * @throws RepositoryReadFailure
     */
    private static function load(array $pageIds): void
    {
        $missing = [];
        foreach ($pageIds as $id) {
            if (isset(self::$ownerCache[$id])) {
                continue;
            }
            if (MemberSelfPageService::isSelfPage($id)) {
                // No row anywhere: the member's id is in the page id.
                self::$ownerCache[$id] = array_values(array_filter([MemberSelfPageService::ownerOfSelfPage($id)]));
            } else {
                $missing[$id] = $id;
            }
        }
        if ($missing === []) {
            return;
        }

        $owners   = PeepSoQueryRepository::ownersOrFail(array_values($missing));
        $noRow    = array_values(array_diff($missing, array_keys($owners)));
        $notFound = [];
        if ($noRow !== []) {
            _prime_post_caches($noRow, false, false);
        }
        foreach ($noRow as $id) {
            $post = get_post($id);
            if ($post instanceof \WP_Post) {
                $owners[$id] = array_values(array_filter([(int) $post->post_author]));
            } else {
                $notFound[] = $id;
            }
        }
        if ($notFound !== []) {
            $authors = PeepSoQueryRepository::postAuthorsOrFail($notFound);
            foreach ($notFound as $id) {
                $owners[$id] = array_values(array_filter([$authors[$id] ?? 0]));
            }
        }

        self::$ownerCache = $owners + self::$ownerCache;
    }

    public function getPageForOwner(int $userId): int
    {
        // Check scores table first (authoritative).
        $scoreRepo = \BCC\Trust\Core\Plugin::instance()->scoreRepository();
        $pageId    = $scoreRepo->getPageIdForOwner($userId);
        if ($pageId) {
            return $pageId;
        }

        // Fallback: WordPress API. The oldest page, like the scores read
        // (get_posts defaults to the NEWEST).
        $posts = get_posts([
            'author'         => $userId,
            'post_type'      => 'peepso-page',
            'post_status'    => 'publish',
            'posts_per_page' => 1,
            'orderby'        => 'ID',
            'order'          => 'ASC',
            'fields'         => 'ids',
        ]);

        return !empty($posts) ? (int) $posts[0] : 0;
    }
}
