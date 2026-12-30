<?php
/**
 * Who holds a sign-in identity, and the one rule every writer follows.
 *
 * An identity is (provider, the provider's account id). It can sit in two
 * places: the member's sign-in link (user meta, written by sign-up and by the
 * email-link branch of a sign-in) and, for GitHub and X, a connection made
 * with the Connect button. A connection counts for sign-in only when it was
 * made by the guarded `complete` step, which also records a bound marker
 * (see OAuthIdentityRepository). Nothing else makes a connection a sign-in.
 *
 * The rule, in one place:
 *   - holders(): the members holding the identity across both places;
 *   - sign-in answers only when exactly one member holds it; two or more is
 *     refused and audited, and nothing is picked, merged, moved or deleted;
 *   - every writer (sign-up, the email-link branch, `complete`) takes the
 *     identity's lock and looks again inside it, so two requests for the
 *     same identity cannot both pass an empty check;
 *   - an account a member has disconnected is free for the next one, except
 *     while that former member is suspended or banned.
 *
 * @package BCC\Trust\Core\Services
 */

namespace BCC\Trust\Core\Services;

use BCC\Core\DB\AdvisoryLock;
use BCC\Core\Log\Logger;
use BCC\Core\Permissions\Permissions;
use BCC\Trust\Core\Exceptions\AccountAlreadyLinkedException;
use BCC\Trust\Core\Exceptions\OAuthLinkException;
use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Repositories\OAuthIdentityRepository;
use BCC\Trust\Core\Security\TransactionManager;

if (!defined('ABSPATH')) {
    exit;
}

final class OAuthIdentity
{
    /** User meta prefix of the sign-in link: the one prefix AuthSupport owns. */
    public const META_PREFIX = \BCC\Trust\Core\REST\Auth\AuthSupport::META_OAUTH_PREFIX;

    /** Seconds a writer waits for another writer of the same identity. */
    public const LOCK_WAIT = 5;

    /** More holders than this are never read: two already settle the question. */
    private const MAX_HOLDERS = 3;

    private OAuthIdentityRepository $repository;

    public function __construct(?OAuthIdentityRepository $repository = null)
    {
        $this->repository = $repository ?? new OAuthIdentityRepository();
    }

    /**
     * The connections type that carries a provider's identity, or null when
     * the provider has no Connect button. The one place `twitter` (the
     * sign-in name) becomes `x` (the connection name).
     */
    public static function connectionType(string $provider): ?string
    {
        return match ($provider) {
            'github'  => 'github',
            'twitter' => 'x',
            default   => null,
        };
    }

    /**
     * An id that can be a real provider account. Placeholders (`x_*`,
     * `user_*`) and anything else that is not a plain positive integer never
     * match a connection.
     */
    public static function isRealAccountId(string $providerId): bool
    {
        return preg_match('/^[1-9][0-9]*$/', $providerId) === 1;
    }

    /**
     * Every member that holds the identity, across both places. Ids ascending,
     * no repeats, at most MAX_HOLDERS.
     *
     * @return list<int>
     * @throws RepositoryException when a store cannot be read: the caller refuses
     */
    public function holders(string $provider, string $providerId): array
    {
        if ($provider === '' || $providerId === '') {
            return [];
        }

        $ids = [];
        foreach ($this->repository->signInLinkHolders(self::META_PREFIX . $provider, $providerId, self::MAX_HOLDERS) as $id) {
            $ids[$id] = true;
        }

        $type = self::connectionType($provider);
        if ($type !== null && self::isRealAccountId($providerId)) {
            foreach ($this->repository->boundConnectionHolders($type, $provider, $providerId) as $id) {
                $ids[$id] = true;
            }
        }

        unset($ids[0]);
        $out = array_keys($ids);
        sort($out);
        return array_slice($out, 0, self::MAX_HOLDERS);
    }

    /**
     * Every member a WRITER must consider before it gives the identity to
     * someone: the holders (sign-in rule) plus any member with an active
     * connection of it, marked or not. A connection made before the marker
     * existed does not sign its owner in, but it does mean the account is
     * theirs: a second member must not take the identity over it. The same
     * goes for a member who disconnected it and is suspended or banned.
     *
     * @return list<int>
     * @throws RepositoryException when a store cannot be read: the caller refuses
     */
    public function claimants(string $provider, string $providerId): array
    {
        $ids = $this->holders($provider, $providerId);

        $type = self::connectionType($provider);
        if ($type !== null && self::isRealAccountId($providerId)) {
            $ids = array_merge($ids, $this->repository->activeConnectionHolders($type, $providerId));
        }
        $former = $this->formerHolder($provider, $providerId);
        if ($former !== null && !self::givesUp($former)) {
            $ids[] = $former;
        }

        $ids = array_values(array_unique($ids));
        sort($ids);
        return array_slice($ids, 0, self::MAX_HOLDERS);
    }

    /** The lock name for one identity: hashed, so it fits the 64-character limit. */
    public static function lockKey(string $provider, string $providerId): string
    {
        return 'bcc_oauth_id_' . substr(hash('sha256', $provider . "\n" . $providerId), 0, 40);
    }

    /** @return bool true when this request now holds the identity's lock */
    public static function acquire(string $provider, string $providerId): bool
    {
        return AdvisoryLock::acquire(self::lockKey($provider, $providerId), self::LOCK_WAIT);
    }

    public static function release(string $provider, string $providerId): void
    {
        AdvisoryLock::release(self::lockKey($provider, $providerId));
    }

    /**
     * Sign-in met more than one member for one identity. The line carries a
     * hash of the identity; member ids go to the audit store only.
     *
     * @param list<int> $holders
     */
    public static function auditAmbiguous(string $provider, string $providerId, array $holders): void
    {
        Logger::audit('oauth_identity_ambiguous', [
            'provider'      => $provider,
            'identity_hash' => substr(hash('sha256', $provider . "\n" . $providerId), 0, 16),
            'user_ids'      => $holders,
        ]);
    }

    /**
     * Save a connection made by the guarded `complete` step, and mark it as
     * one that may sign its member in. Under the identity's lock, and refused
     * when another member already holds the identity in either place.
     *
     * An account another member has disconnected can be connected here: their
     * row gives up the id together with this save, or not at all. It stays
     * theirs while they are suspended or banned.
     *
     * Not for `refresh`, which re-saves an existing connection and must never
     * make one count for sign-in.
     *
     * @param callable():void $save writes the connection row and nothing else; throws when it cannot
     * @return bool true when this made the member's account newly reachable
     *         through the provider account (they did not hold it before), the
     *         moment to tell them; false for a repeat of one already held
     * @throws OAuthLinkException UNAVAILABLE when the lock cannot be taken, or it can't be told whether the account is free
     * @throws AccountAlreadyLinkedException when another member holds the identity
     */
    public function bindLink(int $userId, string $provider, string $providerId, callable $save): bool
    {
        if (!self::acquire($provider, $providerId)) {
            throw new OAuthLinkException(OAuthLinkException::UNAVAILABLE);
        }
        try {
            try {
                $holders = $this->holders($provider, $providerId);
                $former  = $this->formerHolder($provider, $providerId, $userId);
                $free    = array_diff($holders, [$userId]) === [] && ($former === null || self::givesUp($former));
            } catch (RepositoryException $e) {
                throw new OAuthLinkException(OAuthLinkException::UNAVAILABLE);
            }
            if (!$free) {
                throw new AccountAlreadyLinkedException('This account is already linked to another user.');
            }
            if ($former === null) {
                $save();
            } else {
                TransactionManager::run(function () use ($former, $provider, $providerId, $save): void {
                    $this->repository->releaseDisconnected($former, (string) self::connectionType($provider), $providerId);
                    $save();
                });
            }
            $this->repository->setBound($userId, $provider, $providerId);

            return $holders === [];
        } finally {
            self::release($provider, $providerId);
        }
    }

    /**
     * $userId has just been given the identity as a sign-in link: the row of
     * a member who disconnected it earlier gives up the id. Called under the
     * identity's lock, after claimants() found nobody else.
     *
     * A failure is logged and changes nothing for $userId: the link is theirs,
     * and a disconnected row signs nobody in. bindLink() takes the id off it
     * when they connect the account.
     */
    public function releaseFormer(int $userId, string $provider, string $providerId): void
    {
        try {
            $former = $this->formerHolder($provider, $providerId, $userId);
            if ($former !== null) {
                $this->repository->releaseDisconnected($former, (string) self::connectionType($provider), $providerId);
            }
        } catch (RepositoryException $e) {
            Logger::error('[bcc-trust] oauth former connection not released', ['provider' => $provider]);
        }
    }

    /**
     * The member who disconnected this account and whose row still carries
     * its id, other than $exceptUserId; null when there is none.
     *
     * @throws RepositoryException when it cannot be read
     */
    private function formerHolder(string $provider, string $providerId, int $exceptUserId = 0): ?int
    {
        $type = self::connectionType($provider);
        if ($type === null || !self::isRealAccountId($providerId)) {
            return null;
        }

        return $this->repository->disconnectedHolder($type, $providerId, $exceptUserId);
    }

    /**
     * May an account go from this former member to somebody else? Not while
     * they are suspended or banned, administrators included.
     *
     * @throws RepositoryException when it cannot be told
     */
    private static function givesUp(int $former): bool
    {
        $suspended = Permissions::suspensionState($former, false);
        if ($suspended === null) {
            throw new RepositoryException('OAuthIdentity: suspension of the former holder is unknown');
        }

        return !$suspended;
    }

    /** A disconnect: the connection no longer counts for sign-in. */
    public function unbindLink(int $userId, string $provider): void
    {
        $this->repository->clearBound($userId, $provider);
    }
}
