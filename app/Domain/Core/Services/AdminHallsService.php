<?php
/**
 * Admin Halls (F-597, topic Halls step 3a): the reads and writes behind the
 * admin dashboard's Halls tab. The REST layer (AdminHallsEndpoint) gates
 * every call to site administrators; this service holds the rules.
 *
 *   - list: every published Hall, chain and topic alike, with the fields an
 *     admin edits and which of them this Hall allows;
 *   - create: a topic Hall, through HallProvisioningService::provisionTopic()
 *     (chain Halls are still created in wp-admin ▸ Chains);
 *   - update: a topic Hall's name, description and topic label; a chain
 *     Hall's description only (its name and chain come from the chain
 *     registry). A Hall's address never changes.
 *   - archive / unarchive (step 3b): a published Hall becomes `private`
 *     (unpublished: its address, date, members and posts are kept) and
 *     back. Archive re-asks the admin's password, and a chain Hall can be
 *     archived only once its chain is retired.
 *
 * @package BCC\Trust\Core\Services
 */

namespace BCC\Trust\Core\Services;

use BCC\Core\Log\Logger;
use BCC\Core\PeepSo\PeepSoAddPostGuard;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Support\AdminPasswordCheck;
use BCC\Trust\Onchain\OnchainPlugin;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\HallRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Support\HallTopicRules;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type AdminHall array{
 *   id: int,
 *   slug: string,
 *   name: string,
 *   description: string,
 *   hall_kind: 'chain'|'topic'|null,
 *   topic: array{slug: string, label: string}|null,
 *   chain: string|null,
 *   member_count: int,
 *   editable: array{name: bool, description: bool, topic_label: bool},
 *   archived: bool,
 *   owner: array{state: 'ok'|'none'|'unknown', user: array{user_id: int, handle: string, display_name: string, avatar_url: string|null}|null},
 *   can_archive: array{allowed: bool, reason_code: 'already_archived'|'not_published'|'chain_active'|'chain_unknown'|'unavailable'|null},
 *   links: array{self: string}
 * }
 * @phpstan-type AdminError array{error: string, message: string, data?: array<string, int|string>}
 */
final class AdminHallsService
{
    /** Audit actions. Each fits VARCHAR(50). */
    public const AUDIT_UPDATED    = 'admin_hall_updated';
    public const AUDIT_ARCHIVED   = 'admin_hall_archived';
    public const AUDIT_UNARCHIVED = 'admin_hall_unarchived';

    /** The list's `status` filter. */
    public const STATUSES = ['active', 'archived'];

    /** The one status a live Hall has. */
    private const PUBLISHED = 'publish';

    /**
     * `active` (the default): every published Hall, filtered and paged as
     * GET /halls is (kind, chain, name, the page clamp) through
     * HallsService::hallRows(), so the page and its total agree. Only the
     * rows are shared: the public cards, chain content counts and
     * membership fields are never built here. Secret Halls are in it, which
     * GET /halls leaves out. `archived`: every archived
     * Hall, by name, with the same three filters.
     *
     * @param 'chain'|'topic'|null $kind
     * @param 'active'|'archived'  $status
     * @return array{items: list<AdminHall>, pagination: array{page: int, page_size: int, total: int, total_pages: int}}|AdminError
     */
    public function list(int $page, int $pageSize, ?string $kind, ?string $chain, string $query, string $status = 'active'): array
    {
        if ($status === 'archived') {
            return $this->listArchived($page, $pageSize, $kind, $chain, $query);
        }

        $unreadable = self::unavailable("The Halls couldn't be read just now.");
        $found      = Plugin::instance()->hallsService()->hallRows($page, $pageSize, $chain, $query, $kind, true);
        if ($found === null) {
            return $unreadable;
        }
        $ids   = array_map(static fn (object $row): int => (int) $row->id, $found['rows']);
        $items = $this->adminHalls($ids);
        if ($items === null) {
            return $unreadable;
        }

        return ['items' => $items, 'pagination' => $found['pagination']];
    }

    /**
     * The archived Halls, by name. There are few of them (each was a live
     * Hall an admin archived), so the bounded read takes them all and the
     * kind and chain filters run here; a list too long to read whole is
     * refused rather than shown short.
     *
     * @param 'chain'|'topic'|null $kind
     * @return array{items: list<AdminHall>, pagination: array{page: int, page_size: int, total: int, total_pages: int}}|AdminError
     */
    private function listArchived(int $page, int $pageSize, ?string $kind, ?string $chain, string $query): array
    {
        $unreadable = self::unavailable("The archived Halls couldn't be read just now.");
        try {
            $ids = HallRepository::archivedHallIds($query);
        } catch (RepositoryReadFailure) {
            return $unreadable;
        }
        if ($ids === null) {
            return $unreadable;
        }

        if ($kind !== null && $ids !== []) {
            $facts = HallRepository::kindFactsForHalls($ids);
            if ($facts === null) {
                return $unreadable;
            }
            $ids = array_values(array_filter($ids, static fn (int $id): bool => ($facts[$id]['hall_kind'] ?? null) === $kind));
        }
        if ($chain !== null && $ids !== []) {
            $slugs = ChainRepository::resolveSlugsForGroups($ids);
            $ids   = array_values(array_filter($ids, static fn (int $id): bool => ($slugs[$id] ?? null) === $chain));
        }

        $total = count($ids);
        $items = $this->adminHalls(array_slice($ids, ($page - 1) * $pageSize, $pageSize));
        if ($items === null) {
            return $unreadable;
        }

        return [
            'items'      => $items,
            'pagination' => [
                'page'        => $page,
                'page_size'   => $pageSize,
                'total'       => $total,
                'total_pages' => $total === 0 ? 0 : (int) ceil($total / $pageSize),
            ],
        ];
    }

    /**
     * Create a topic Hall. Each field is checked first, so an invalid one is
     * refused with its field and rule (provisionTopic() checks them again).
     * Otherwise the provisioning result is passed through for the REST layer
     * to map; on `created` (or `incomplete`, where the Hall exists but its
     * ownership awaits repair) it carries the new Hall.
     *
     * @return array{status: string, group_id: int, message: string, failure_code: string|null, owner_id: int, audit_degraded: bool, hall: AdminHall|null}|array{error: string, message: string, data: array<string, string>}
     */
    public function create(string $name, string $topicSlug, string $topicLabel, string $description): array
    {
        $fields = array_map('trim', ['name' => $name, 'topic_slug' => $topicSlug, 'topic_label' => $topicLabel, 'description' => $description]);
        $error  = HallTopicRules::firstError($fields);
        if ($error !== null) {
            return self::invalidValue($error);
        }

        $result = OnchainPlugin::instance()->hallProvisioningService()->provisionTopic($fields['name'], $fields['topic_slug'], $fields['topic_label'], $fields['description']);

        $hall = null;
        if (in_array($result['status'], ['created', 'incomplete'], true) && $result['group_id'] > 0) {
            $hall = $this->adminHalls([$result['group_id']])[0] ?? null;
        }

        return [...$result, 'hall' => $hall];
    }

    /**
     * One Hall, in any post status, for the admin edit page.
     *
     * @return array{hall: AdminHall}|array{error: string, message: string}
     */
    public function get(int $groupId): array
    {
        $isHall = HallRepository::isHallOrUnknown($groupId);
        if ($isHall === null) {
            return ['error' => 'bcc_unavailable', 'message' => "This Hall couldn't be read just now."];
        }
        $halls = $isHall ? $this->adminHalls([$groupId]) : [];
        if ($halls === null) {
            return ['error' => 'bcc_unavailable', 'message' => "This Hall couldn't be read just now."];
        }
        $hall = $halls[0] ?? null;
        if ($hall === null) {
            return ['error' => 'bcc_not_found', 'message' => 'Hall not found.'];
        }

        return ['hall' => $hall];
    }

    /**
     * Edit a Hall's name, description or topic label. Values are trimmed and
     * checked by the same rules a topic Hall's create applies, and nothing is
     * written unless every change passes.
     *
     * The edit is recorded with a checked audit row. As HallProvisioningService
     * does, a correct edit whose audit row could not be written is kept and
     * reported (`audit_degraded`), never silently undone.
     *
     * The name/description write (PeepSo) and the topic-label write (post
     * meta) are two writes, not one transaction: if the second fails after
     * the first, the answer is 503 with the first part kept. An edit is
     * idempotent, so resending the same body completes it.
     *
     * @param array{name?: string, description?: string, topic_label?: string} $changes
     * Every refusal carries `data.reason` (and `data.field` / `data.rule`
     * for a bad value), which admin UIs key their copy on.
     *
     * @return array{hall: AdminHall, audit_degraded: bool}|array{error: string, message: string, data?: array<string, string>}
     */
    public function update(int $groupId, array $changes, int $adminId): array
    {
        $changes = array_map('trim', $changes);
        if ($changes === []) {
            return ['error' => 'bcc_invalid_request', 'message' => 'Send a name, description or topic_label to change.', 'data' => ['reason' => 'nothing_to_change']];
        }

        $isHall = HallRepository::isHallOrUnknown($groupId);
        if ($isHall === false) {
            return ['error' => 'bcc_not_found', 'message' => 'Hall not found.'];
        }
        $facts = $isHall === null ? null : HallRepository::kindFactsForHalls([$groupId]);
        if ($facts === null) {
            return ['error' => 'bcc_unavailable', 'message' => "This Hall couldn't be read just now. Nothing was changed."];
        }
        $kind = $facts[$groupId]['hall_kind'] ?? null;

        $refused = self::refusedChange($kind, $changes);
        if ($refused !== null) {
            return ['error' => 'bcc_invalid_request', ...$refused];
        }
        if (!class_exists('\\PeepSoGroup')) {
            return ['error' => 'bcc_unavailable', 'message' => "Halls can't be edited just now. Nothing was changed."];
        }

        try {
            $post = array_intersect_key($changes, ['name' => true, 'description' => true]);
            if ($post !== []) {
                // A PeepSo model write: `update()` runs wp_update_post(), which
                // takes one level of backslashes off.
                PeepSoAddPostGuard::pinOnly(
                    [], // an edit drives no post through the request
                    static function () use ($groupId, $post): bool {
                        /** @phpstan-ignore-next-line — PeepSo classes are runtime-only. */
                        (new \PeepSoGroup($groupId))->update(wp_slash($post));
                        return true;
                    }
                );
            }
            if (isset($changes['topic_label'])) {
                HallRepository::writeTopicLabel($groupId, $changes['topic_label']);
            }
        } catch (\Throwable $e) {
            Logger::error('[bcc-trust] admin Hall edit failed', ['group_id' => $groupId, 'error' => $e->getMessage()]);
            clean_post_cache($groupId);
            return ['error' => 'bcc_unavailable', 'message' => "The Hall couldn't be updated just now. Try again."];
        }

        $fields = array_keys($changes);
        sort($fields);
        $auditId = AuditLogger::logChecked(
            self::AUDIT_UPDATED,
            $groupId,
            ['group_id' => $groupId, 'hall_kind' => $kind ?? 'none', 'fields' => implode('|', $fields)],
            'hall',
            $adminId
        );
        if ($auditId === null) {
            Logger::error('[bcc-trust] admin Hall edited but its checked audit could not be written', ['group_id' => $groupId]);
        }

        clean_post_cache($groupId);

        $hall = $this->adminHalls([$groupId])[0] ?? null;
        if ($hall === null) {
            return ['error' => 'bcc_unavailable', 'message' => "The Hall was updated but couldn't be read back. Reload to see it."];
        }

        return ['hall' => $hall, 'audit_degraded' => $auditId === null];
    }

    /**
     * Archive a published Hall: it becomes `private`, so it leaves every
     * list, every door by its id answers 404 (GroupContextResolver), and its
     * posts leave every feed (bcc-core's deny list). Its address, date,
     * members, posts and meta are kept, so unarchive() brings all of it back.
     *
     * Checked in this order, each a refusal of its own:
     *   1. a Hall (404) that can be read (503);
     *   2. already archived: 200, nothing written (a retry is safe);
     *      not published (a draft, trash): 409 `not_published`;
     *   3. a chain Hall's chain is retired (`is_active = 0`), read
     *      fail-closed: 409 `chain_active` / `chain_unknown`, 503;
     *   4. the admin's current password (`current_password`), as the
     *      validator step-up checks it: 403 `bcc_step_up_failed` (an account
     *      with no password, none sent, or a wrong one), 429 past
     *      AdminPasswordCheck's limit;
     *   5. the write, read back before it is reported.
     *
     * @param \WP_REST_Request<array<string, mixed>> $request carries `current_password`
     * @return array{hall: AdminHall, audit_degraded: bool}|AdminError
     */
    public function archive(int $groupId, \WP_REST_Request $request, int $adminId): array
    {
        $current = $this->currentState($groupId);
        if (isset($current['error'])) {
            return $current;
        }
        if ($current['status'] === HallRepository::STATUS_ARCHIVED) {
            return $this->unchanged($groupId);
        }
        if ($current['status'] !== self::PUBLISHED) {
            return self::conflict('not_published', 'Only a published Hall can be archived.');
        }

        $refused = self::chainRefusal($groupId, $current['kind']) ?? AdminPasswordCheck::refusal($request, $adminId, 'hall_archive_password', 'Confirm with your current password to archive a Hall.');
        if ($refused !== null) {
            return $refused;
        }

        return $this->writeStatus($groupId, HallRepository::STATUS_ARCHIVED, self::AUDIT_ARCHIVED, $current['kind'], $adminId);
    }

    /**
     * Bring an archived Hall back: `private` → `publish`. Only what archive()
     * did is undone: a published Hall is a 200 with nothing written, and any
     * other status is 409 `not_archived`. A retired chain's Hall may come
     * back (a retired chain's Hall stays listed, as Kujira's does).
     *
     * @return array{hall: AdminHall, audit_degraded: bool}|AdminError
     */
    public function unarchive(int $groupId, int $adminId): array
    {
        $current = $this->currentState($groupId);
        if (isset($current['error'])) {
            return $current;
        }
        if ($current['status'] === self::PUBLISHED) {
            return $this->unchanged($groupId);
        }
        if ($current['status'] !== HallRepository::STATUS_ARCHIVED) {
            return self::conflict('not_archived', 'Only an archived Hall can be brought back.');
        }

        return $this->writeStatus($groupId, self::PUBLISHED, self::AUDIT_UNARCHIVED, $current['kind'], $adminId);
    }

    /**
     * A Hall's post status and kind, read fail-closed.
     *
     * @return array{status: string, kind: 'chain'|'topic'|null}|AdminError
     */
    private function currentState(int $groupId): array
    {
        $unreadable = self::unavailable("This Hall couldn't be read just now. Nothing was changed.");

        $isHall = HallRepository::isHallOrUnknown($groupId);
        if ($isHall === false) {
            return ['error' => 'bcc_not_found', 'message' => 'Hall not found.'];
        }
        if ($isHall === null) {
            return $unreadable;
        }
        try {
            $status = HallRepository::postStatuses([$groupId])[$groupId] ?? null;
        } catch (RepositoryReadFailure) {
            return $unreadable;
        }
        if ($status === null) {
            return ['error' => 'bcc_not_found', 'message' => 'Hall not found.'];
        }
        $facts = HallRepository::kindFactsForHalls([$groupId]);
        if ($facts === null) {
            return $unreadable;
        }

        return ['status' => $status, 'kind' => $facts[$groupId]['hall_kind'] ?? null];
    }

    /**
     * Why a chain Hall cannot be archived yet, or null. Its chain must be
     * in the registry and retired; the chain is read past every cache and
     * fail-closed, so neither an outage nor a stale cached state lets an
     * active chain's Hall go.
     *
     * @param 'chain'|'topic'|null $kind
     * @return AdminError|null
     */
    private static function chainRefusal(int $groupId, ?string $kind): ?array
    {
        if ($kind !== 'chain') {
            return null;
        }

        $unreadable = self::unavailable("This Hall's chain couldn't be read just now. Nothing was changed.");
        $chainIds   = HallRepository::chainIdsForHalls([$groupId]);
        if ($chainIds === null) {
            return $unreadable;
        }
        try {
            $chain = ChainRepository::findByIdAnyStateStrict($chainIds[$groupId] ?? 0);
        } catch (RepositoryReadFailure) {
            return $unreadable;
        }

        if ($chain === null) {
            return self::conflict('chain_unknown', "This Hall's chain isn't in the chain registry, so it can't be archived.");
        }
        if ((int) $chain->is_active !== 0) {
            return self::conflict('chain_active', 'A chain Hall can be archived only once its chain is retired.');
        }

        return null;
    }

    /**
     * Move a Hall to `$to`, read it back, and record it. A WordPress post
     * write, pinned (it drives no post through the request). The write is
     * reported only once the database shows it; otherwise 503, and resending
     * completes it.
     *
     * @param 'chain'|'topic'|null $kind
     * @return array{hall: AdminHall, audit_degraded: bool}|AdminError
     */
    private function writeStatus(int $groupId, string $to, string $action, ?string $kind, int $adminId): array
    {
        $failed = self::unavailable("The Hall couldn't be changed just now. Try again.");

        try {
            $result = PeepSoAddPostGuard::pinOnly(
                [], // a status change drives no post through the request
                static function () use ($groupId, $to): int|\WP_Error {
                    return wp_update_post(['ID' => $groupId, 'post_status' => $to], true);
                }
            );
        } catch (\Throwable $e) {
            Logger::error('[bcc-trust] admin Hall status change failed', ['group_id' => $groupId, 'to' => $to, 'error' => $e->getMessage()]);
            clean_post_cache($groupId);
            return $failed;
        }
        clean_post_cache($groupId);
        if ($result instanceof \WP_Error) {
            Logger::error('[bcc-trust] admin Hall status change refused', ['group_id' => $groupId, 'to' => $to, 'code' => $result->get_error_code()]);
            return $failed;
        }

        try {
            $now = HallRepository::postStatuses([$groupId])[$groupId] ?? null;
        } catch (RepositoryReadFailure) {
            $now = null;
        }
        if ($now !== $to) {
            Logger::error('[bcc-trust] admin Hall status change not confirmed', ['group_id' => $groupId, 'to' => $to]);
            return $failed;
        }

        $auditId = AuditLogger::logChecked($action, $groupId, ['group_id' => $groupId, 'hall_kind' => $kind ?? 'none'], 'hall', $adminId);
        if ($auditId === null) {
            Logger::error('[bcc-trust] admin Hall status changed but its checked audit could not be written', ['group_id' => $groupId, 'to' => $to]);
        }

        $hall = $this->adminHalls([$groupId])[0] ?? null;
        if ($hall === null) {
            return self::unavailable("The Hall was changed but couldn't be read back. Reload to see it.");
        }

        return ['hall' => $hall, 'audit_degraded' => $auditId === null];
    }

    /**
     * Nothing to do (already in the asked state): the Hall as it is.
     *
     * @return array{hall: AdminHall, audit_degraded: bool}|AdminError
     */
    private function unchanged(int $groupId): array
    {
        $hall = $this->adminHalls([$groupId])[0] ?? null;

        return $hall === null
            ? self::unavailable("This Hall couldn't be read just now.")
            : ['hall' => $hall, 'audit_degraded' => false];
    }

    /** @return AdminError */
    private static function conflict(string $reason, string $message): array
    {
        return ['error' => 'bcc_conflict', 'message' => $message, 'data' => ['reason' => $reason]];
    }

    /** @return AdminError */
    private static function unavailable(string $message): array
    {
        return ['error' => 'bcc_unavailable', 'message' => $message];
    }

    /**
     * Why these changes are refused for a Hall of this kind, or null: a
     * message, and `data` with a machine-readable `reason` (`unknown_field`,
     * `not_editable`, or `invalid_value` with the field and its rule).
     *
     * @param array<string, string> $changes
     * @return array{message: string, data: array<string, string>}|null
     */
    public static function refusedChange(?string $kind, array $changes): ?array
    {
        $unknown = array_values(array_diff(array_keys($changes), ['name', 'description', 'topic_label']));
        if ($unknown !== []) {
            return ['message' => 'Only name, description and topic_label can be changed.', 'data' => ['reason' => 'unknown_field', 'field' => (string) $unknown[0]]];
        }
        $editable = self::editable($kind);
        foreach (array_keys($changes) as $field) {
            if (!$editable[$field]) {
                return [
                    'message' => $kind === 'chain'
                        ? "A chain Hall's name comes from its chain; only its description can change here."
                        : "Only a topic Hall's name and topic label can change here.",
                    'data'    => ['reason' => 'not_editable', 'field' => $field],
                ];
            }
        }

        $error = HallTopicRules::firstError($changes);

        return $error === null ? null : self::invalidValue($error);
    }

    /**
     * A field that breaks one of the rules, as a refusal.
     *
     * @param array{field: string, rule: string, message: string} $error
     * @return array{error: string, message: string, data: array<string, string>}
     */
    private static function invalidValue(array $error): array
    {
        return [
            'error'   => 'bcc_invalid_request',
            'message' => $error['message'],
            'data'    => ['reason' => 'invalid_value', 'field' => $error['field'], 'rule' => $error['rule']],
        ];
    }

    /**
     * Which fields an admin may change on a Hall of this kind. A Hall's name
     * is editable only when it is known to be a topic Hall: a chain Hall's
     * name comes from its chain, and a Hall whose kind is unknown (or has
     * neither kind) fails closed to its description only.
     *
     * @return array{name: bool, description: bool, topic_label: bool}
     */
    public static function editable(?string $kind): array
    {
        return [
            'name'        => $kind === 'topic',
            'description' => true,
            'topic_label' => $kind === 'topic',
        ];
    }

    /**
     * The admin view of each Hall, in the order given, in any post status.
     * Seven bounded reads for the whole list, three of them for the owners;
     * a Hall that no longer exists is left out. An untrusted kind read leaves `hall_kind` / `topic` null, and
     * then only the description is editable; an owner that could not be read
     * is `unknown`, never `none`. Null when the status read cannot be
     * verified (`archived` is never a guess), or when the names could not be
     * read: a Hall is left out only when it is gone.
     *
     * @param list<int> $groupIds
     * @return list<AdminHall>|null
     */
    private function adminHalls(array $groupIds): ?array
    {
        if ($groupIds === []) {
            return [];
        }

        try {
            $statuses = HallRepository::postStatuses($groupIds);
        } catch (RepositoryReadFailure) {
            return null;
        }
        $rows = PeepSoGroupRepository::findManyByIdsOrUnknown($groupIds);
        if ($rows === null) {
            return null;
        }
        $facts  = HallRepository::kindFactsForHalls($groupIds);
        $chains = ChainRepository::resolveSlugsForGroups($groupIds);
        $active = array_flip(array_map(static fn (object $c): string => (string) $c->slug, ChainRepository::getActive()));

        $owners = self::owners($groupIds);

        $out = [];
        foreach ($groupIds as $id) {
            $row    = $rows[$id] ?? null;
            $status = $statuses[$id] ?? null;
            if ($row === null || $status === null) {
                continue;
            }
            $kind  = $facts === null ? null : ($facts[$id]['hall_kind'] ?? null);
            $chain = $chains[$id] ?? null;
            $out[] = [
                'id'           => $id,
                'slug'         => (string) $row->post_name,
                'name'         => (string) $row->post_title,
                'description'  => (string) $row->post_content,
                'hall_kind'    => $kind,
                'topic'        => $facts === null ? null : ($facts[$id]['topic'] ?? null),
                'chain'        => $chain,
                'member_count' => (int) $row->member_count,
                'editable'     => self::editable($kind),
                'archived'     => $status === HallRepository::STATUS_ARCHIVED,
                'owner'        => $owners[$id] ?? ['state' => 'unknown', 'user' => null],
                'can_archive'  => self::canArchive($status, $facts !== null, $kind, $chain === null ? null : isset($active[$chain])),
                'links'        => ['self' => '/communities/' . $row->post_name],
            ];
        }

        return $out;
    }

    /**
     * Who owns each Hall, by PeepSo's owner pointer: `ok` with the member,
     * `none` when that account does not exist (staff can appoint an owner:
     * {@see CommunityOwnerAppointmentService}). A Hall missing from the
     * answer could not be read.
     *
     * @param list<int> $groupIds
     * @return array<int, array{state: 'ok'|'none', user: array{user_id: int, handle: string, display_name: string, avatar_url: string|null}|null}>
     */
    private static function owners(array $groupIds): array
    {
        $out = [];
        foreach (array_chunk($groupIds, PeepSoGroupRepository::OWNERS_BATCH_MAX) as $chunk) {
            $owners = PeepSoGroupRepository::ownersOrUnknown($chunk) ?? [];
            try {
                $users = AdminValidatorReadService::users(array_values(array_filter(array_column($owners, 'owner_id'))));
            } catch (RepositoryReadFailure) {
                $users = [];
            }
            foreach ($owners as $id => $owner) {
                if ($owner['owner_id'] === null) {
                    $out[$id] = ['state' => 'none', 'user' => null];
                } elseif (isset($users[$owner['owner_id']])) {
                    $out[$id] = ['state' => 'ok', 'user' => $users[$owner['owner_id']]];
                }
            }
        }

        return $out;
    }

    /**
     * Whether the admin UI should offer Archive, and why not: a disabled
     * button says its reason rather than vanishing. ADVISORY: the chain's
     * state here comes from the cached active-chain list, and archive()
     * re-reads it fail-closed before it writes.
     *
     * @param 'chain'|'topic'|null $kind
     * @param bool|null $chainActive null when the Hall's chain isn't in the registry
     * @return array{allowed: bool, reason_code: 'already_archived'|'not_published'|'chain_active'|'chain_unknown'|'unavailable'|null}
     */
    public static function canArchive(string $status, bool $kindKnown, ?string $kind, ?bool $chainActive): array
    {
        $reason = match (true) {
            $status === HallRepository::STATUS_ARCHIVED => 'already_archived',
            $status !== self::PUBLISHED                 => 'not_published',
            !$kindKnown                                 => 'unavailable',
            $kind === 'chain' && $chainActive === null  => 'chain_unknown',
            $kind === 'chain' && $chainActive           => 'chain_active',
            default                                     => null,
        };

        return ['allowed' => $reason === null, 'reason_code' => $reason];
    }
}
