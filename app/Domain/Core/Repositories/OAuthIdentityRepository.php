<?php
/**
 * Where a sign-in identity (a provider and its account id) can be held.
 *
 * Two stores, read here and nowhere else for this question:
 *   - user meta `_bcc_oauth_<provider>`: written by sign-up and by the
 *     email-link branch of a sign-in. User meta cannot be made unique, so the
 *     same value can sit on more than one member;
 *   - the connections rows (`bcc_trust_user_verifications`, type `github` /
 *     `x`) of the Connect button in settings, unique per (type, id).
 *
 * A connection row is a trust signal, not a credential. It counts for
 * sign-in only when its member also carries the bound marker
 * (`_bcc_link_bound_<provider>` = the id), which only the guarded
 * `complete` step writes (see OAuthIdentity::bindLink()). `refresh` and
 * `saveConnection` never write it.
 *
 * @package BCC\Trust\Core\Repositories
 */

namespace BCC\Trust\Core\Repositories;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Exceptions\RepositoryException;

if (!defined('ABSPATH')) {
    exit;
}

class OAuthIdentityRepository
{
    /**
     * User meta key prefix of the bound marker; value = the provider account id.
     * Deliberately NOT under AuthSupport::META_OAUTH_PREFIX: readers of that
     * prefix (the pending-signup reclaim, the wallet-signup email release)
     * take it to mean "signed up or linked by an OAuth sign-in".
     */
    public const BOUND_PREFIX = '_bcc_link_bound_';

    /**
     * Members whose ACTIVE connection row of $type for $providerId carries the
     * bound marker for that same id. At most one, because (type, provider_id)
     * is unique; a list so the caller can count across stores.
     *
     * @return list<int>
     * @throws RepositoryException on database failure
     */
    public function boundConnectionHolders(string $type, string $provider, string $providerId): array
    {
        global $wpdb;

        $verifications = TableRegistry::userVerifications();
        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT v.user_id
               FROM {$verifications} v
              INNER JOIN {$wpdb->usermeta} m
                      ON m.user_id = v.user_id
                     AND m.meta_key = %s
              WHERE v.type = %s
                AND v.provider_id = %s
                AND v.status = 'active'
                AND m.meta_value = %s
              LIMIT 2",
            self::BOUND_PREFIX . $provider,
            $type,
            $providerId,
            $providerId
        ));
        if ($wpdb->last_error !== '' || !is_array($rows)) {
            throw new RepositoryException('OAuthIdentityRepository::boundConnectionHolders failed');
        }

        return array_values(array_map('intval', $rows));
    }

    /**
     * Members with an ACTIVE connection row of $type for $providerId, marker
     * or not. Not a sign-in rule (see boundConnectionHolders): the question
     * "does any member already have this account connected?", which a writer
     * asks before it gives the identity to someone else.
     *
     * @return list<int>
     * @throws RepositoryException on database failure
     */
    public function activeConnectionHolders(string $type, string $providerId): array
    {
        global $wpdb;

        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT user_id FROM " . TableRegistry::userVerifications() . "
              WHERE type = %s AND provider_id = %s AND status = 'active'
              LIMIT 2",
            $type,
            $providerId
        ));
        if ($wpdb->last_error !== '' || !is_array($rows)) {
            throw new RepositoryException('OAuthIdentityRepository::activeConnectionHolders failed');
        }

        return array_values(array_map('intval', $rows));
    }

    /**
     * Another member than $exceptUserId who had $providerId connected and has
     * disconnected it. At most one, because (type, provider_id) is unique.
     *
     * @throws RepositoryException on database failure
     */
    public function disconnectedHolder(string $type, string $providerId, int $exceptUserId): ?int
    {
        global $wpdb;

        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT user_id FROM " . TableRegistry::userVerifications() . "
              WHERE type = %s AND provider_id = %s AND status = 'revoked' AND user_id != %d
              LIMIT 1",
            $type,
            $providerId,
            $exceptUserId
        ));
        if ($wpdb->last_error !== '' || !is_array($rows)) {
            throw new RepositoryException('OAuthIdentityRepository::disconnectedHolder failed');
        }

        return isset($rows[0]) ? (int) $rows[0] : null;
    }

    /**
     * Take $providerId off a row its member has disconnected, with whatever
     * the row still says about the account. A row that is active, or carries
     * another id by now, is left alone.
     *
     * @throws RepositoryException on database failure
     */
    public function releaseDisconnected(int $userId, string $type, string $providerId): void
    {
        global $wpdb;

        $result = $wpdb->query($wpdb->prepare(
            "UPDATE " . TableRegistry::userVerifications() . "
                SET provider_id = NULL, provider_username = NULL, provider_avatar = NULL, meta = NULL,
                    access_token = NULL, refresh_token = NULL, token_expires_at = NULL
              WHERE user_id = %d AND type = %s AND provider_id = %s AND status = 'revoked'",
            $userId,
            $type,
            $providerId
        ));
        if ($result === false) {
            throw new RepositoryException('OAuthIdentityRepository::releaseDisconnected failed');
        }
    }

    /**
     * Mark $userId's connection of $provider as made through the guarded
     * `complete` step, for $providerId. Replaces any earlier marker.
     *
     * @throws RepositoryException on database failure
     */
    public function setBound(int $userId, string $provider, string $providerId): void
    {
        global $wpdb;

        $this->clearBound($userId, $provider);
        $result = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->usermeta} (user_id, meta_key, meta_value) VALUES (%d, %s, %s)",
            $userId,
            self::BOUND_PREFIX . $provider,
            $providerId
        ));
        if ($result === false) {
            throw new RepositoryException('OAuthIdentityRepository::setBound failed');
        }
    }

    /**
     * Remove the marker (a disconnect, or a re-link that replaces it).
     *
     * @throws RepositoryException on database failure
     */
    public function clearBound(int $userId, string $provider): void
    {
        global $wpdb;

        $result = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s",
            $userId,
            self::BOUND_PREFIX . $provider
        ));
        if ($result === false) {
            throw new RepositoryException('OAuthIdentityRepository::clearBound failed');
        }
    }
}
