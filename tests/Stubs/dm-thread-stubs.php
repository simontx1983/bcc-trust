<?php

declare(strict_types=1);

/**
 * F-246 / F-300 DmThreadReadAndReplyTest: a driven DM world for
 * MessagesService's thread/inbox reads and the can_reply gate. Load only
 * in a separate process, BEFORE MessagesService is autoloaded, so these
 * declarations win over bcc-core and PeepSo.
 */

namespace {
    if (!defined('ABSPATH')) {
        define('ABSPATH', sys_get_temp_dir() . '/');
    }

    final class DmWorld
    {
        /** A DM read fails (the `...OrUnknown` reads answer null). */
        public static bool $readFails = false;
        /** @var list<int> unfiltered participants of the conversation */
        public static array $participants = [];
        /** @var array<int, true> users the VIEWER-FILTERED participant list drops (PeepSo hides a blocked pair) */
        public static array $hiddenFromViewer = [];
        /** @var array<int, bool> userId => chat_enabled */
        public static array $chatEnabled = [];
        /** @var array<int, true> users with chat_friends_only on */
        public static array $friendsOnly = [];
        /** H6: the chat settings cannot be read (PeepSoChatPrefs answers null) */
        public static bool $chatPrefsReadFails = false;
        /** @var array<int, true> suspended users */
        public static array $suspended = [];
        /** true / false / null (unreadable) for the viewer↔peer pair */
        public static ?bool $blocked = false;
        /** @var list<array{int, int}> */
        public static array $viewedCalls = [];
        /** @var list<?int> the viewerId argument of every getParticipantUserIds call */
        public static array $participantReads = [];

        /** @var array<int, list<int>> participants per conversation; $participants where one is not listed */
        public static array $participantsOf = [];
        /** @var list<array<string, mixed>> what the inbox read answers */
        public static array $inboxRows = [];
        /** @var list<array<string, mixed>> what the thread read answers */
        public static array $threadRows = [];
        /** @var list<int>|null conversations with a deleted member; null = the read failed */
        public static ?array $deletedPeerRoots = [];
        /** @var list<list<int>> every list that read was asked for */
        public static array $deletedPeerAsks = [];
        /** @var array<int, true> users whose account is gone */
        public static array $noAccount = [];
        /** The viewer's own blocks cannot be read. */
        public static bool $blockSetFails = false;

        public static function reset(): void
        {
            self::$participantsOf   = [];
            self::$inboxRows        = [];
            self::$threadRows       = [];
            self::$deletedPeerRoots = [];
            self::$deletedPeerAsks  = [];
            self::$noAccount        = [];
            self::$blockSetFails    = false;
            self::$readFails        = false;
            self::$participants     = [];
            self::$hiddenFromViewer = [];
            self::$chatEnabled      = [];
            self::$friendsOnly      = [];
            self::$chatPrefsReadFails = false;
            self::$suspended        = [];
            self::$blocked          = false;
            self::$viewedCalls      = [];
            self::$participantReads = [];
        }
    }

    // H6: MessagesService only checks that PeepSoChatModel EXISTS; its
    // methods throw (they write on read). The settings come from the
    // PeepSoChatPrefs stand-in below.
    require_once __DIR__ . '/peepso-chat-model-throws-stub.php';

    if (!function_exists('cache_users')) {
        /** @param list<int> $ids */
        function cache_users(array $ids): void {}
    }

    if (!function_exists('get_userdata')) {
        /** @return object|false */
        function get_userdata(int $userId)
        {
            return $userId > 0 && !isset(DmWorld::$noAccount[$userId]) ? (object) ['ID' => $userId] : false;
        }
    }
}

namespace BCC\Trust\Core\Support {
    /**
     * H6: the DmWorld stand-in for the trusted chat-settings reader. Skipped
     * when a test loaded the REAL reader first (ChatPrefsReadFailClosedTest
     * drives it over a $wpdb double instead).
     */
    if (!class_exists(__NAMESPACE__ . '\PeepSoChatPrefs', false)) {
        final class PeepSoChatPrefs
        {
            /** @return array{chat_enabled: bool, chat_friends_only: bool}|null */
            public static function forUser(int $userId): ?array
            {
                return \DmWorld::$chatPrefsReadFails ? null : self::one($userId);
            }

            /**
             * @param list<int> $userIds
             * @return array<int, array{chat_enabled: bool, chat_friends_only: bool}>|null
             */
            public static function forUsers(array $userIds): ?array
            {
                if (\DmWorld::$chatPrefsReadFails) {
                    return null;
                }
                $out = [];
                foreach ($userIds as $id) {
                    $out[$id] = self::one($id);
                }
                return $out;
            }

            /** @return array{chat_enabled: bool, chat_friends_only: bool} */
            private static function one(int $userId): array
            {
                return [
                    'chat_enabled'      => \DmWorld::$chatEnabled[$userId] ?? true,
                    'chat_friends_only' => isset(\DmWorld::$friendsOnly[$userId]),
                ];
            }
        }
    }
}

namespace BCC\Core\Permissions {
    if (!class_exists(__NAMESPACE__ . '\\Permissions', false)) {
        final class Permissions
        {
            public static function is_not_suspended(int $userId, bool $default = false): bool
            {
                return !isset(\DmWorld::$suspended[$userId]);
            }
        }
    }
}

namespace BCC\Core\Repositories {
    if (!class_exists(__NAMESPACE__ . '\\PeepSoBlockRepository', false)) {
        final class PeepSoBlockRepository
        {
            public static function isMutuallyBlockedOrUnknown(int $userA, int $userB): ?bool
            {
                return \DmWorld::$blocked;
            }

            /** @return array<int, true>|null */
            public static function getMutuallyBlockedSetOrUnknown(int $userId, array $otherIds): ?array
            {
                return \DmWorld::$blocked === null ? null : [];
            }

            /** @return array<int, true>|null */
            public static function getBlockedSetOrUnknown(int $blockerId, array $candidateIds): ?array
            {
                return \DmWorld::$blockSetFails ? null : [];
            }
        }
    }

    if (!class_exists(__NAMESPACE__ . '\\PeepSoMessageRepository', false)) {
        final class PeepSoMessageRepository
        {
            public static function findRootConversationId(int $msgId): int
            {
                return $msgId;
            }

            public static function userIsParticipant(int $userId, int $rootMsgId): bool
            {
                return true;
            }

            /** @return list<int> */
            public static function getParticipantUserIds(int $rootMsgId, ?int $viewerId = null): array
            {
                \DmWorld::$participantReads[] = $viewerId;
                $all = \DmWorld::$participantsOf[$rootMsgId] ?? \DmWorld::$participants;
                if ($viewerId === null) {
                    return $all;
                }
                return array_values(array_filter(
                    $all,
                    static fn (int $u): bool => !isset(\DmWorld::$hiddenFromViewer[$u])
                ));
            }

            /** @return list<array<string, mixed>>|null */
            public static function findConversationsForUserOrUnknown(int $userId, int $limit, int $offset): ?array
            {
                return \DmWorld::$readFails ? null : \DmWorld::$inboxRows;
            }

            /** @return list<array<string, mixed>>|null */
            public static function findMessagesInConversationOrUnknown(int $rootMsgId, int $userId, int $limit, int $offset): ?array
            {
                return \DmWorld::$readFails ? null : \DmWorld::$threadRows;
            }

            /**
             * @param list<int> $rootIds
             * @return list<int>|null
             */
            public static function conversationsWithDeletedPeerOrUnknown(array $rootIds): ?array
            {
                \DmWorld::$deletedPeerAsks[] = $rootIds;
                return \DmWorld::$deletedPeerRoots === null
                    ? null
                    : array_values(array_intersect($rootIds, \DmWorld::$deletedPeerRoots));
            }

            /**
             * @param list<int> $rootIds
             * @return array<int, int>
             */
            public static function getUnreadCountsByConversation(int $userId, array $rootIds): array
            {
                return [];
            }

            public static function countConversationsForUser(int $userId): int
            {
                return 0;
            }

            /** The send path's rate-limit probe: never throttled here. */
            public static function countRecentByAuthor(int $authorId, int $windowSeconds): int
            {
                return 0;
            }

            public static function markConversationAsViewed(int $userId, int $rootMsgId): void
            {
                \DmWorld::$viewedCalls[] = [$userId, $rootMsgId];
            }
        }
    }
}
