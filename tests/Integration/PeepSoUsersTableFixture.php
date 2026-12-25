<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

/** PeepSo's own member table, made for one test when no other suite left it, and dropped again. */
trait PeepSoUsersTableFixture
{
    private bool $peepSoUsersWasOurs = false;

    private function ensurePeepSoUsersTable(): void
    {
        global $wpdb;
        $users = $wpdb->prefix . 'peepso_users';
        if ((string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $users)) === $users) {
            return;
        }
        // PeepSo-owned, in the form the other PeepSo fixtures use (not a BCC declaration).
        self::assertNotFalse($wpdb->query(
            "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}peepso_users` (
                usr_id BIGINT UNSIGNED NOT NULL,
                usr_role VARCHAR(32) NOT NULL DEFAULT 'member',
                PRIMARY KEY (usr_id)
            )"
        ), $wpdb->last_error);
        $this->peepSoUsersWasOurs = true;
    }

    private function dropPeepSoUsersTable(): void
    {
        global $wpdb;
        if ($this->peepSoUsersWasOurs) {
            $wpdb->query("DROP TABLE IF EXISTS `{$wpdb->prefix}peepso_users`");
            $this->peepSoUsersWasOurs = false;
        }
    }
}
