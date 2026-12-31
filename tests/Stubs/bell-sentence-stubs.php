<?php
/**
 * Stubs for BellKeepsItsSentenceTest: every page, group, collection and
 * announcement is called $GLOBALS['__bcc_title'], every person
 * $GLOBALS['__bcc_name'], and PeepSo's bell table is a list of messages.
 *
 * bcc-core's REAL PeepSoNotificationWriter runs over PeepSoNotifications below,
 * which does what PeepSo and WordPress's database layer do together: PeepSo cuts
 * the message after 200 BYTES, and wpdb::insert() refuses a row whose text is
 * not valid UTF-8. Subprocess-only.
 *
 *   $GLOBALS['__bcc_rung']    list<string>  messages stored
 *   $GLOBALS['__bcc_refused'] list<string>  messages refused by the insert
 *   $GLOBALS['__bcc_waitlist'] list<int>  members waiting for the collection (default: 11)
 *   $GLOBALS['__bcc_broken']   list<int>  members whose bell cannot be written
 *   $GLOBALS['__bcc_blocked']  list<int>  members who blocked the sender
 *   $GLOBALS['__bcc_told']     list<array{int, string, list<int>}>  each markNotified() call
 */

declare(strict_types=1);

namespace {
    require_once \BCC\Trust\Tests\Support\CoreSibling::require('src/PeepSo/PeepSoNotificationWriter.php');

    final class PeepSoNotifications
    {
        public static function get_instance(): self
        {
            return new self();
        }

        /** @return int|false */
        public function add_notification(int $from, int $to, string $msg, string $type, int $module, int $external = 0, int $act = 0)
        {
            if (in_array($to, $GLOBALS['__bcc_broken'] ?? [], true)
                || in_array($to, $GLOBALS['__bcc_blocked'] ?? [], true)
                || in_array($type . '_notification', $GLOBALS['__bcc_mna']['meta'][$to]['peepso_notifications'][0] ?? [], true)) {
                return false;
            }
            $cut = substr($msg, 0, 200);
            if (!mb_check_encoding($cut, 'UTF-8')) {
                $GLOBALS['__bcc_refused'][] = $cut;

                return false;
            }
            $GLOBALS['__bcc_rung'][] = $cut;
            $GLOBALS['wpdb'] = (object) ['insert_id' => count($GLOBALS['__bcc_rung'])];

            return 1;
        }
    }

    final class PeepSoBlockUsers
    {
        public function is_user_blocking(int $from, int $to, bool $strict): bool
        {
            return in_array($to, $GLOBALS['__bcc_blocked'] ?? [], true);
        }
    }

    final class WP_Post
    {
        public int $ID = 501;
        public string $post_author = '7';
        public string $post_title = '';
        public string $post_type = 'peepso-page';
    }

    function get_post(int $id): WP_Post
    {
        $post = new WP_Post();
        $post->post_title = $GLOBALS['__bcc_title'];

        return $post;
    }

    function get_post_field(string $field, int $id): string
    {
        return $field === 'post_author' ? '7' : 'slug';
    }

    function get_the_title(int $id): string
    {
        return $GLOBALS['__bcc_title'];
    }

    /** @return list<string> */
    function get_users(array $args = []): array
    {
        return ['1'];
    }

    function get_userdata(int $id): object
    {
        return (object) ['ID' => $id, 'display_name' => $GLOBALS['__bcc_name'] ?? 'Ana', 'user_login' => 'login'];
    }

    require_once __DIR__ . '/mention-audience-stubs.php';
}

namespace BCC\Core\Repositories {
    final class PeepSoGroupRepository
    {
        /**
         * @param list<int> $ids
         * @return array<int, object>
         */
        public static function findManyByIds(array $ids): array
        {
            return array_fill_keys($ids, (object) ['post_title' => $GLOBALS['__bcc_title']]);
        }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    final class CollectionSignalRepository
    {
        /** @return list<int> */
        public static function waitlistUserIdsPending(int $chainId, string $contract): array
        {
            return $GLOBALS['__bcc_waitlist'] ?? [11];
        }

        /** @param list<int> $userIds */
        public static function markNotified(int $chainId, string $contract, array $userIds): void
        {
            $GLOBALS['__bcc_told'][] = [$chainId, $contract, $userIds];
        }
    }

    final class CollectionRepository
    {
        /**
         * @param list<int> $ids
         * @return list<object>
         */
        public static function findManyByIds(array $ids): array
        {
            return [(object) ['collection_name' => $GLOBALS['__bcc_title']]];
        }
    }
}
