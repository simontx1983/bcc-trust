<?php
/**
 * WordPress functions and the display reads DisputeDecisionPanel needs to
 * render (DisputeDecisionPanelTest). Needs a separate process: it takes the
 * place of DisputeAdminRepository.
 *
 * @package BCC\Trust\Tests
 */

declare(strict_types=1);

namespace {
    function __(string $text, string $domain = 'default'): string { return $text; }
    function esc_html(string $text): string { return htmlspecialchars($text, ENT_QUOTES); }
    function esc_attr(string $text): string { return htmlspecialchars($text, ENT_QUOTES); }
    function esc_html__(string $text, string $domain = 'default'): string { return esc_html($text); }
    function number_format_i18n(float $number, int $decimals = 0): string { return number_format($number, $decimals); }
    function human_time_diff(int $from, int $to = 0): string { return '3 days'; }
    function wp_nonce_field(string $action): void {}
    function get_current_user_id(): int { return (int) $GLOBALS['bcc_test_staff_id']; }
    function get_userdata(int $userId): object { return (object) ['display_name' => 'Staff member']; }
}

namespace BCC\Trust\Disputes\Repositories {
    final class DisputeAdminRepository
    {
        public static function getAwaitingStaffAt(int $disputeId): ?string
        {
            return '2026-12-09 00:00:00';
        }

        /** @return list<array<string, mixed>> */
        public static function listOtherDisputesOnVote(int $voteId, int $disputeId): array
        {
            return [];
        }
    }
}
