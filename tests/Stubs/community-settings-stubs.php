<?php
/**
 * CommunitySettingsServiceTest and CommunitySettingsEndpointTest: bcc-core's group reads, its two
 * community doors, the suspension check, the audit log and the shared feed cache, on one in-memory
 * world. The service, the trust minimum and the cover repositories are real. The doors answer as
 * bcc-core's PeepSoGroupWriter does (its own tests prove the write). Load only in a separate process.
 */

declare(strict_types=1);

namespace {
    final class SettingsWorld
    {
        /** @var array<int, array{name: string, text: string, status: string, privacy: int|null, kind: \BCC\Trust\Core\ValueObjects\GroupType|null}> null privacy or kind = unreadable */
        public static array $groups = [];
        /** @var array<int, array<string, list<string>>> group => meta key => rows */
        public static array $meta = [];
        /** @var array<int, int> group => open requests to join */
        public static array $requests = [];
        /** @var list<int> */
        public static array $admins = [];
        /** @var list<int> */
        public static array $suspended = [];
        /** @var list<int> accounts whose suspension can't be read */
        public static array $unreadable = [];
        /** @var list<string> what fails: a method name, or "name#2" for the second call only */
        public static array $fails = [];
        /** @var array<string, int> */
        public static array $calls = [];
        /** @var list<array{string, int, mixed}> what reached a door */
        public static array $doors = [];
        /** @var array<string, mixed>|null the door's answer; null = it writes */
        public static ?array $answer = null;
        /** What somebody else did while the door waited for the lock, and right after it. */
        public static ?\Closure $waited = null;
        public static ?\Closure $after  = null;
        /** @var list<array{string, int|null, array<string, mixed>, string|null, int|null}> */
        public static array $audits = [];
        public static int $feedResets = 0;
        /** @var list<string> */
        public static array $errors = [];

        public static function fails(string $what): bool
        {
            $n = self::$calls[$what] = (self::$calls[$what] ?? 0) + 1;
            return in_array($what, self::$fails, true) || in_array($what . '#' . $n, self::$fails, true);
        }
    }

    class WP_Post
    {
        public string $post_type = 'peepso-group';

        public function __construct(public int $ID, public string $post_name, public string $post_title, public string $post_content)
        {
        }
    }

    function get_post(int $id): ?WP_Post
    {
        $g = SettingsWorld::$groups[$id] ?? null;
        return $g === null || SettingsWorld::fails('get_post') ? null : new WP_Post($id, 'g-' . $id, $g['name'], $g['text']);
    }

    function user_can(int $userId, string $capability): bool
    {
        return $capability === 'manage_options' && in_array($userId, SettingsWorld::$admins, true);
    }

    function current_user_can(string $capability): bool
    {
        return user_can(get_current_user_id(), $capability);
    }

    /** As WordPress: no tags, one line, trimmed. */
    function sanitize_text_field(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', strip_tags($text)));
    }

    /** As WordPress, near enough: no script tag, and a bare "&" becomes an entity. */
    function wp_kses_post(string $text): string
    {
        return (string) preg_replace(['~</?script[^>]*>~', '/&(?!\w+;)/'], ['', '&amp;'], $text);
    }

    function esc_url_raw(string $url): string
    {
        return $url;
    }

    function content_url(): string
    {
        return 'https://example.test/wp-content';
    }
}

namespace BCC\Core\Repositories {
    final class PeepSoGroupRepository
    {
        public const PENDING_REQUEST = 'pending_admin';
        public const PENDING_INVITE  = 'pending_user';

        /**
         * @param list<int> $groupIds
         * @return array<int, array{id: int, slug: string, title: string}>|null
         */
        public static function findPublishedIdentitiesOrUnknown(array $groupIds): ?array
        {
            if (\SettingsWorld::fails('findPublishedIdentitiesOrUnknown')) {
                return null;
            }
            $id = $groupIds[0];
            $g  = \SettingsWorld::$groups[$id] ?? null;
            return $g !== null && $g['status'] === 'publish' ? [$id => ['id' => $id, 'slug' => 'g-' . $id, 'title' => $g['name']]] : [];
        }

        public static function countPendingMembers(int $groupId, string $status): ?int
        {
            if ($status !== self::PENDING_REQUEST) {
                throw new \LogicException($status);
            }
            return \SettingsWorld::fails('countPendingMembers') ? null : (\SettingsWorld::$requests[$groupId] ?? 0);
        }
    }

    /** Past every cache, unlike the resolver below. */
    final class PeepSoGroupPrivacy
    {
        public const OPEN   = 0;
        public const CLOSED = 1;
        public const SECRET = 2;

        public static function privacyForGroup(int $groupId): ?int
        {
            return \SettingsWorld::fails('privacyForGroup') ? null : (\SettingsWorld::$groups[$groupId]['privacy'] ?? null);
        }
    }

    final class PostMetaRepository
    {
        public const BATCH_MAX = 100;

        /**
         * @param list<int>    $ids
         * @param list<string> $keys
         * @return array<int, array<string, list<string>>>|null
         */
        public static function valuesOrUnknown(array $ids, array $keys): ?array
        {
            if (\SettingsWorld::fails($keys[0])) {
                return null;
            }
            $out = [];
            foreach ($ids as $id) {
                $out[$id] = array_intersect_key(\SettingsWorld::$meta[$id] ?? [], array_flip($keys));
            }
            return $out;
        }
    }
}

namespace BCC\Core\PeepSo {
    final class PeepSoGroupWriter
    {
        public const OUTCOME_DONE               = 'done';
        public const OUTCOME_CONFLICT           = 'conflict';
        public const OUTCOME_REFUSED            = 'refused';
        public const OUTCOME_UNAVAILABLE        = 'unavailable';
        public const UNCHANGED                  = 'unchanged';
        public const UNCONFIRMED                = 'unconfirmed';
        public const REASON_BAD_VALUE           = 'bad_value';
        public const REASON_NO_GROUP            = 'no_such_group';
        public const REASON_NOT_ORDINARY        = 'not_ordinary';
        public const REASON_SECRET              = 'is_secret';
        public const REASON_PRIVACY_CANNOT_OPEN = 'privacy_cannot_open';

        /**
         * @param array<string, string|int> $changes
         * @return array<string, mixed>
         */
        public static function updatePlainGroup(int $groupId, array $changes): array
        {
            \SettingsWorld::$doors[] = ['edit', $groupId, $changes];
            $stop = self::stop($groupId);
            if ($stop !== null) {
                return $stop + ['changed' => [], 'privacy_from' => null];
            }
            $g    = &\SettingsWorld::$groups[$groupId];
            $from = $g['privacy'];
            if (($changes['privacy'] ?? $from) < $from) {
                return ['outcome' => self::OUTCOME_REFUSED, 'reason' => self::REASON_PRIVACY_CANNOT_OPEN, 'changed' => [], 'privacy_from' => null];
            }
            $changed = [];
            foreach (['name' => 'name', 'description' => 'text', 'privacy' => 'privacy'] as $field => $column) {
                if (isset($changes[$field]) && $changes[$field] !== $g[$column]) {
                    $g[$column] = $changes[$field];
                    $changed[]  = $field;
                }
            }
            unset($g);
            if (\SettingsWorld::$after !== null) {
                (\SettingsWorld::$after)();
            }
            return ['outcome' => $changed === [] ? self::UNCHANGED : self::OUTCOME_DONE, 'reason' => null, 'changed' => $changed, 'privacy_from' => $from];
        }

        /** @return array<string, mixed>|null what stops both doors under the lock */
        private static function stop(int $groupId): ?array
        {
            if (\SettingsWorld::$waited !== null) {
                (\SettingsWorld::$waited)();
            }
            if (\SettingsWorld::$answer !== null) {
                return \SettingsWorld::$answer + ['reason' => null];
            }
            return match (\SettingsWorld::$groups[$groupId]['privacy']) {
                2       => ['outcome' => self::OUTCOME_REFUSED, 'reason' => self::REASON_SECRET],
                null    => ['outcome' => self::OUTCOME_UNAVAILABLE, 'reason' => null],
                default => null,
            };
        }

        /** @return array<string, mixed> */
        public static function removeGroupCover(int $groupId): array
        {
            \SettingsWorld::$doors[] = ['cover', $groupId, null];
            $stop = self::stop($groupId);
            if ($stop !== null) {
                return $stop;
            }
            $had = isset(\SettingsWorld::$meta[$groupId]['group_cover_photo']);
            unset(\SettingsWorld::$meta[$groupId]['group_cover_photo']);
            return ['outcome' => $had ? self::OUTCOME_DONE : self::UNCHANGED, 'reason' => null];
        }
    }
}

namespace BCC\Core\Permissions {
    final class Permissions
    {
        public static function is_not_suspended(?int $userId = null, bool $allowAdminBypass = true): bool
        {
            return self::suspensionState($userId, $allowAdminBypass) === false;
        }

        public static function suspensionState(?int $userId = null, bool $allowAdminBypass = true): ?bool
        {
            if ($allowAdminBypass) {
                throw new \LogicException('an administrator who is suspended would pass');
            }
            return in_array($userId, \SettingsWorld::$unreadable, true) ? null : in_array($userId, \SettingsWorld::$suspended, true);
        }
    }
}

namespace BCC\Core\Log {
    final class Logger
    {
        /** @param array<string, mixed> $context */
        public static function error(string $message, array $context = []): void
        {
            \SettingsWorld::$errors[] = $message . ' ' . json_encode($context);
        }
    }
}

namespace BCC\Trust\Core\Security {
    final class AuditLogger
    {
        /** @param array<string, mixed> $meta */
        public static function logChecked(string $action, ?int $targetId = null, array $meta = [], ?string $targetType = null, ?int $userId = null): ?int
        {
            if (\SettingsWorld::fails('logChecked')) {
                return null;
            }
            \SettingsWorld::$audits[] = [$action, $targetId, $meta, $targetType, $userId];
            return count(\SettingsWorld::$audits);
        }
    }
}

namespace BCC\Trust\Core\Services {
    use BCC\Trust\Core\ValueObjects\GroupContext;
    use BCC\Trust\Core\ValueObjects\PeepSoPrivacy;

    /** As the real one: no context when it is not published or without a readable kind, secret when the privacy is unreadable, one answer per request. */
    final class GroupContextResolver
    {
        /** @var array<int, GroupContext|null> */
        private array $cache = [];

        public function forGroup(int $groupId): ?GroupContext
        {
            if (!array_key_exists($groupId, $this->cache)) {
                $g = \SettingsWorld::$groups[$groupId] ?? null;
                $this->cache[$groupId] = $g === null || $g['status'] !== 'publish' || $g['kind'] === null ? null
                    : new GroupContext($groupId, $g['kind'], $g['privacy'] === null ? PeepSoPrivacy::Secret : PeepSoPrivacy::cases()[$g['privacy']], false, null, null, null);
            }
            return $this->cache[$groupId];
        }
    }
}

namespace BCC\Trust\Core\Services\Feed {
    final class FeedRankingService
    {
        public function forgetHotFeed(): void
        {
            \SettingsWorld::$feedResets++;
        }
    }
}

namespace BCC\Trust\Core\Services\Capability {
    final class CapabilityResolver
    {
        public function can(int $userId, string $key): \BCC\Trust\Core\ValueObjects\CapabilityDecision
        {
            return \BCC\Trust\Core\ValueObjects\CapabilityDecision::allowed('community_custody');
        }
    }
}
