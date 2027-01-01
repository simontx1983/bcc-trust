<?php
/**
 * CommunitySettingsService — staff edit an ordinary, member-made community:
 * its name, description and privacy, and take its cover picture down.
 *
 * SITE ADMINISTRATORS ONLY (owner ruling, 2026-12-23): `manage_options` and not
 * suspended. Never GroupJoinRequestService::isGroupAdmin(), which also lets a
 * community's own managers in. CommunitySettingsEndpoint checks it, and every
 * method here checks it again.
 *
 * Which communities: exactly GroupType::User. Not "plain", which includes
 * system groups. A secret community, one that is not published, one whose
 * privacy or kind can't be read and one that does not exist all give the same
 * 404 (owner ruling, 2026-12-22), also to an administrator who is a member of
 * it or owns it.
 *
 * Privacy only becomes stricter (owner ruling, 2026-12-23): people wrote under
 * the old promise. bcc-core's doors hold that rule, and the ones about secret
 * and ordinary communities, under the community's owner lock; they are asked
 * here first for a clear answer.
 *
 * This class holds the rules; PeepSoGroupWriter::updatePlainGroup() and
 * removeGroupCover() do the write.
 *
 * @package BCC\Trust\Core\Services
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\Log\Logger;
use BCC\Core\PeepSo\PeepSoGroupWriter;
use BCC\Core\Permissions\Permissions;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\GroupCoverUrlRepository;
use BCC\Trust\Core\Repositories\TrustGateMinRepository;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Support\BearerAuth;
use BCC\Trust\Core\Support\CardUrlMap;
use BCC\Trust\Core\ValueObjects\GroupContext;
use BCC\Trust\Core\ValueObjects\GroupType;
use BCC\Trust\Core\ValueObjects\PeepSoPrivacy;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type Settings array{
 *   id: int,
 *   slug: string,
 *   name: string,
 *   description: string,
 *   privacy: string,
 *   privacy_options: list<array{value: string, allowed: bool, reason_code: string|null}>,
 *   cover_url: string|null,
 *   links: array{self: string}
 * }
 * @phpstan-type SettingsError array{error: string, message: string, data?: array<string, string|list<string>>}
 * @phpstan-type Edited array{
 *   group_id: int,
 *   changed: list<string>,
 *   settings: Settings|null,
 *   now_hidden: bool,
 *   open_requests_left: int|null,
 *   audit_degraded: bool
 * }
 * @phpstan-type CoverRemoved array{group_id: int, removed: bool, audit_degraded: bool}
 */
final class CommunitySettingsService
{
    /** Audit actions. Each fits VARCHAR(50). */
    public const AUDIT_EDITED        = 'admin_community_edited';
    public const AUDIT_COVER_REMOVED = 'admin_community_cover_removed';
    /**
     * The write ran, and bcc-core could not confirm it: part or all of it may
     * be stored. `changed` lists what was seen to be stored.
     */
    public const AUDIT_EDIT_UNCONFIRMED  = 'admin_community_edit_unconfirmed';
    public const AUDIT_COVER_UNCONFIRMED = 'admin_community_cover_unconfirmed';

    // ── The rules for a name and a description, shared with creation ────
    // (MyGroupsEndpoint::postCreate). Clean first, then textProblem().

    public static function cleanName(mixed $raw): string
    {
        return is_scalar($raw) ? trim(sanitize_text_field((string) $raw)) : '';
    }

    public static function cleanDescription(mixed $raw): string
    {
        return is_scalar($raw) ? trim(wp_kses_post((string) $raw)) : '';
    }

    /**
     * What is wrong with a cleaned name or description; null = nothing, or
     * not sent.
     *
     * @return array{field: 'name'|'description', rule: 'min_length'|'max_length', message: string}|null
     */
    public static function textProblem(?string $name, ?string $description): ?array
    {
        return match (true) {
            $name !== null && strlen($name) < 3
                => ['field' => 'name', 'rule' => 'min_length', 'message' => 'Community name must be at least 3 characters.'],
            $name !== null && mb_strlen($name) > 100
                => ['field' => 'name', 'rule' => 'max_length', 'message' => 'Community name must be 100 characters or fewer.'],
            $description !== null && mb_strlen($description) > 2000
                => ['field' => 'description', 'rule' => 'max_length', 'message' => 'Description must be 2000 characters or fewer.'],
            default => null,
        };
    }

    // ── Who, and which community ────────────────────────────────────────

    /** May this account use the staff tools for communities at all? An unreadable suspension is a no. */
    public static function isStaff(int $userId): bool
    {
        return BearerAuth::userIsAdmin($userId) && Permissions::is_not_suspended($userId, false);
    }

    /** `can_edit` on the community page: whether the methods below would let this viewer in. */
    public static function canEdit(int $viewerId, GroupContext $context): bool
    {
        return $context->type === GroupType::User
            && $context->privacy !== PeepSoPrivacy::Secret
            && self::isStaff($viewerId);
    }

    // ── The three actions ───────────────────────────────────────────────

    /** @return Settings|SettingsError */
    public function settings(int $actorId, int $groupId): array
    {
        $context = $this->community($actorId, $groupId);
        if (!$context instanceof GroupContext) {
            return $context;
        }

        return $this->read($groupId, $context->privacy)
            ?? self::unavailable("This community couldn't be read just now.");
    }

    /**
     * Change what is sent, and only that. `$input` is the request's raw value
     * per field; null = not sent. The address never changes. For one field the
     * last edit wins: a form that also sends what the person did not touch
     * puts an old text back.
     *
     * A community that is secret afterwards, or whose privacy can't be read,
     * is hidden from staff: no settings, `now_hidden` true. That can also be a
     * colleague's change right after this one. After a change to secret, a
     * request to join that landed at that moment waits for the community's
     * owner, and is counted.
     *
     * @param array{name?: mixed, description?: mixed, privacy?: mixed} $input
     * @return Edited|SettingsError
     */
    public function edit(int $actorId, int $groupId, array $input): array
    {
        $context = $this->community($actorId, $groupId);
        if (!$context instanceof GroupContext) {
            return $context;
        }

        $name        = null;
        $description = null;
        foreach (['name', 'description'] as $field) {
            if (isset($input[$field]) && !is_string($input[$field])) {
                return self::invalid("The {$field} must be text.", $field, 'format');
            }
        }
        if (isset($input['name'])) {
            $name = self::cleanName($input['name']);
        }
        if (isset($input['description'])) {
            $description = self::cleanDescription($input['description']);
        }
        $problem = self::textProblem($name, $description);
        if ($problem !== null) {
            return self::invalid($problem['message'], $problem['field'], $problem['rule']);
        }

        $privacy = null;
        if (isset($input['privacy'])) {
            $privacy = is_string($input['privacy']) ? PeepSoPrivacy::tryFrom($input['privacy']) : null;
            if ($privacy === null) {
                return self::invalid('Privacy must be open, closed or secret.', 'privacy', 'enum');
            }
            $stop = self::privacyStop($groupId, $context->privacy, $privacy);
            if ($stop !== null) {
                return self::privacyRefusal($stop);
            }
        }

        $changes = [];
        if ($name !== null) {
            $changes['name'] = $name;
        }
        if ($description !== null) {
            $changes['description'] = $description;
        }
        if ($privacy !== null) {
            $changes['privacy'] = self::level($privacy);
        }
        if ($changes === []) {
            return ['error' => 'bcc_invalid_request', 'message' => 'Send a name, a description or a privacy.', 'data' => ['reason' => 'nothing_sent']];
        }

        ['outcome' => $outcome, 'reason' => $reason, 'changed' => $changed, 'privacy_from' => $from] = PeepSoGroupWriter::updatePlainGroup($groupId, $changes);
        if ($outcome === PeepSoGroupWriter::OUTCOME_REFUSED) {
            return self::refused($reason);
        }
        if ($outcome === PeepSoGroupWriter::OUTCOME_UNAVAILABLE) {
            return self::nothingWritten();
        }

        $meta = ['group_id' => $groupId, 'changed' => $changed];
        if ($privacy !== null) {
            $meta += ['privacy_from' => $from === null ? null : PeepSoPrivacy::fromStoredValue($from)->value, 'privacy_to' => $privacy->value];
        }
        if (!in_array($outcome, [PeepSoGroupWriter::OUTCOME_DONE, PeepSoGroupWriter::UNCHANGED], true)) {
            // Something may be stored, so the shared feed goes too.
            Plugin::instance()->feedRankingService()->forgetHotFeed();
            self::audit(self::AUDIT_EDIT_UNCONFIRMED, $groupId, $meta + ['requested' => array_keys($changes)], $actorId);

            return self::unconfirmed($changed);
        }

        $audited = true;
        if ($outcome === PeepSoGroupWriter::OUTCOME_DONE) {
            // The home feed that signed-out visitors share shows the name, and
            // posts that a stricter privacy takes off it.
            Plugin::instance()->feedRankingService()->forgetHotFeed();
            $audited = self::audit(self::AUDIT_EDITED, $groupId, $meta, $actorId);
        }
        // Not $context, nor what was sent: a colleague may have made the
        // community stricter before or after this edit had its turn.
        $now    = PeepSoPrivacy::fromGroupPostId($groupId);
        $hidden = $now === PeepSoPrivacy::Secret;

        return [
            'group_id'           => $groupId,
            'changed'            => $changed,
            'settings'           => $hidden ? null : $this->read($groupId, $now),
            'now_hidden'         => $hidden,
            'open_requests_left' => match (true) {
                !$hidden                           => 0,
                $privacy === PeepSoPrivacy::Secret => PeepSoGroupRepository::countPendingMembers($groupId, PeepSoGroupRepository::PENDING_REQUEST),
                default                            => null, // hidden by somebody else: not counted
            },
            'audit_degraded'     => !$audited,
        ];
    }

    /**
     * Take the cover picture down; the file is deleted for good.
     *
     * ⚠ When the cover was set, PeepSo also published a photo post with its
     * own copy of the picture. That post stays: the dialog must say that it
     * has to be deleted as well.
     *
     * @return CoverRemoved|SettingsError
     */
    public function removeCover(int $actorId, int $groupId): array
    {
        $context = $this->community($actorId, $groupId);
        if (!$context instanceof GroupContext) {
            return $context;
        }

        ['outcome' => $outcome, 'reason' => $reason] = PeepSoGroupWriter::removeGroupCover($groupId);
        if ($outcome === PeepSoGroupWriter::UNCHANGED) {
            return ['group_id' => $groupId, 'removed' => false, 'audit_degraded' => false];
        }
        if ($outcome === PeepSoGroupWriter::OUTCOME_REFUSED) {
            return self::refused($reason);
        }
        if ($outcome === PeepSoGroupWriter::OUTCOME_UNAVAILABLE) {
            return self::nothingWritten();
        }
        if ($outcome !== PeepSoGroupWriter::OUTCOME_DONE) {
            self::audit(self::AUDIT_COVER_UNCONFIRMED, $groupId, ['group_id' => $groupId], $actorId);

            return self::unconfirmed([]);
        }

        return ['group_id' => $groupId, 'removed' => true, 'audit_degraded' => !self::audit(self::AUDIT_COVER_REMOVED, $groupId, ['group_id' => $groupId], $actorId)];
    }

    // ── internals ───────────────────────────────────────────────────────

    /**
     * The community these tools may touch, for this account, or the refusal.
     *
     * @return GroupContext|SettingsError
     */
    private function community(int $actorId, int $groupId): GroupContext|array
    {
        $suspended = BearerAuth::userIsAdmin($actorId) ? Permissions::suspensionState($actorId, false) : true;
        if ($suspended === null) {
            return self::unavailable("We could not confirm your account status. Please try again in a moment.");
        }
        if ($suspended) {
            return ['error' => 'bcc_forbidden', 'message' => 'Admin access required.'];
        }
        $published = $groupId > 0 ? PeepSoGroupRepository::findPublishedIdentitiesOrUnknown([$groupId]) : [];
        if ($published === null) {
            return self::unavailable("This community couldn't be read just now.");
        }
        $context = $published === [] ? null : Plugin::instance()->groupContextResolver()->forGroup($groupId);
        if ($context === null || $context->privacy === PeepSoPrivacy::Secret) {
            return self::notFound();
        }

        return $context->type === GroupType::User ? $context : self::notOrdinary();
    }

    /**
     * The form's values. The description is the full text, unlike the 200
     * characters on the community page: saving those would cut it.
     *
     * @return Settings|null null = it could not be read
     */
    private function read(int $groupId, PeepSoPrivacy $privacy): ?array
    {
        $post = get_post($groupId);
        if (!$post instanceof \WP_Post) {
            return null;
        }

        $options = [];
        foreach (PeepSoPrivacy::cases() as $option) {
            if (self::level($option) > self::level($privacy)) {
                $stop      = self::privacyStop($groupId, $privacy, $option);
                $options[] = ['value' => $option->value, 'allowed' => $stop === null, 'reason_code' => $stop];
            }
        }

        return [
            'id'              => $groupId,
            'slug'            => $post->post_name,
            'name'            => $post->post_title,
            'description'     => $post->post_content,
            'privacy'         => $privacy->value,
            'privacy_options' => $options,
            'cover_url'       => GroupCoverUrlRepository::forGroups([$groupId])[$groupId] ?? null,
            'links'           => ['self' => CardUrlMap::groupUrl(GroupType::User->value, $post->post_name)],
        ];
    }

    /**
     * Why the privacy can't become $to; null = it can. Staying the same is
     * always possible. An unreadable answer refuses.
     *
     *   - a trust minimum only guards the open join, so it has to stay open;
     *   - nobody can ask to join a secret community, and staff can't reach
     *     it: open requests are answered first.
     *
     * @return 'privacy_cannot_open'|'trust_minimum'|'open_requests'|'unavailable'|null
     */
    private static function privacyStop(int $groupId, PeepSoPrivacy $from, PeepSoPrivacy $to): ?string
    {
        if ($from === $to) {
            return null;
        }
        if (self::level($to) < self::level($from)) {
            return 'privacy_cannot_open';
        }
        $minimum = TrustGateMinRepository::forGroup($groupId);
        if ($minimum !== 0) {
            return $minimum === null ? 'unavailable' : 'trust_minimum';
        }
        if ($to !== PeepSoPrivacy::Secret) {
            return null;
        }

        return match (PeepSoGroupRepository::countPendingMembers($groupId, PeepSoGroupRepository::PENDING_REQUEST)) {
            0       => null,
            null    => 'unavailable',
            default => 'open_requests',
        };
    }

    /** PeepSo's number for a privacy; higher is stricter. */
    private static function level(PeepSoPrivacy $privacy): int
    {
        return match ($privacy) {
            PeepSoPrivacy::Open   => 0,
            PeepSoPrivacy::Closed => 1,
            PeepSoPrivacy::Secret => 2,
        };
    }

    /**
     * Who, which community, what, and the old and new privacy. Never a text.
     * The old privacy is the one bcc-core read under the community's lock.
     *
     * @param array<string, mixed> $meta
     * @return bool false = the audit row could not be written; the change stands and says so
     */
    private static function audit(string $action, int $groupId, array $meta, int $actorId): bool
    {
        if (AuditLogger::logChecked($action, $groupId, $meta, 'group', $actorId) !== null) {
            return true;
        }
        Logger::error('[bcc-trust] a community was changed by staff, but the audit row could not be written', ['action' => $action] + $meta);

        return false;
    }

    /**
     * @param 'privacy_cannot_open'|'trust_minimum'|'open_requests'|'unavailable' $stop
     * @return SettingsError
     */
    private static function privacyRefusal(string $stop): array
    {
        if ($stop === 'unavailable') {
            return self::unavailable("We couldn't check whether the privacy can change. Nothing was changed.");
        }

        return ['error' => 'bcc_conflict', 'message' => match ($stop) {
            'privacy_cannot_open' => 'A community can only become more private, because members wrote their posts under the old setting.',
            'trust_minimum'       => 'This community has a trust minimum, so it has to stay open.',
            'open_requests'       => 'People are waiting for an answer to their request to join. Answer them first.',
        }, 'data' => ['reason' => $stop, 'field' => 'privacy']];
    }

    /**
     * The door refused, though the checks here had passed: a colleague deleted
     * the community or made it stricter at that moment, or what WordPress
     * would store is empty. Secret by now = a missing one, as in community().
     *
     * @return SettingsError
     */
    private static function refused(?string $reason): array
    {
        return match ($reason) {
            PeepSoGroupWriter::REASON_NO_GROUP,
            PeepSoGroupWriter::REASON_SECRET              => self::notFound(),
            PeepSoGroupWriter::REASON_NOT_ORDINARY        => self::notOrdinary(),
            PeepSoGroupWriter::REASON_PRIVACY_CANNOT_OPEN => self::privacyRefusal('privacy_cannot_open'),
            default                                       => self::invalid("That name can't be used.", 'name', 'format'),
        };
    }

    /**
     * The community was busy, a read before the write failed, or the write
     * itself failed and everything reads as before.
     *
     * @return SettingsError
     */
    private static function nothingWritten(): array
    {
        return self::unavailable("This community couldn't be changed just now. Nothing was saved; try again.");
    }

    /**
     * @param list<string> $changed what was seen to be stored all the same
     * @return SettingsError
     */
    private static function unconfirmed(array $changed): array
    {
        return ['error' => 'bcc_unavailable', 'message' => "We couldn't confirm the change. Reload to see what was saved, then try again.", 'data' => ['reason' => 'unconfirmed', 'changed' => $changed]];
    }

    /** @return SettingsError */
    private static function notFound(): array
    {
        return ['error' => 'bcc_not_found', 'message' => 'Community not found.'];
    }

    /** @return SettingsError */
    private static function notOrdinary(): array
    {
        return ['error' => 'bcc_invalid_request', 'message' => "This kind of community can't be edited here.", 'data' => ['reason' => 'kind_not_supported']];
    }

    /** @return SettingsError */
    private static function unavailable(string $message): array
    {
        return ['error' => 'bcc_unavailable', 'message' => $message];
    }

    /** @return SettingsError */
    private static function invalid(string $message, string $field, string $rule): array
    {
        return ['error' => 'bcc_invalid_request', 'message' => $message, 'data' => ['reason' => 'invalid_value', 'field' => $field, 'rule' => $rule]];
    }
}
