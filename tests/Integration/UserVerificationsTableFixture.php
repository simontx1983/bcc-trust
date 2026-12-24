<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Database\TableRegistry;

/**
 * The identity verifications table (X and GitHub links) for suites whose
 * code reads it, from the plugin's own installer. Same ownership rule as
 * PeepSoBlocksTableFixture: created only when absent, and dropped only when
 * this fixture created it.
 */
trait UserVerificationsTableFixture
{
    private bool $userVerificationsWasOurs = false;

    private function ensureUserVerificationsTable(): void
    {
        global $wpdb;

        if ($this->userVerificationsTableExists()) {
            return;
        }
        require_once dirname(__DIR__, 2) . '/includes/database/schema-user-verifications.php';
        bcc_trust_create_user_verifications_table();
        self::assertTrue($this->userVerificationsTableExists(), 'create the verifications table: ' . $wpdb->last_error);
        $this->userVerificationsWasOurs = true;
    }

    private function seedVerification(int $userId, string $type): void
    {
        global $wpdb;

        self::assertNotFalse($wpdb->insert(TableRegistry::userVerifications(), [
            'user_id'           => $userId,
            'type'              => $type,
            'provider_id'       => $type . $userId,
            'provider_username' => $type . '_' . $userId,
            'status'            => 'active',
            'verified_at'       => '2026-01-02 03:04:05',
        ]), $wpdb->last_error);
    }

    private function removeUserVerifications(int $fromUser, int $toUser): void
    {
        global $wpdb;

        $table = TableRegistry::userVerifications();
        if ($this->userVerificationsWasOurs) {
            $wpdb->query("DROP TABLE IF EXISTS `{$table}`");
            $this->userVerificationsWasOurs = false;
            return;
        }
        if ($this->userVerificationsTableExists()) {
            $wpdb->query($wpdb->prepare("DELETE FROM `{$table}` WHERE user_id BETWEEN %d AND %d", $fromUser, $toUser));
        }
    }

    private function userVerificationsTableExists(): bool
    {
        global $wpdb;
        $table = TableRegistry::userVerifications();

        return (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table;
    }
}
