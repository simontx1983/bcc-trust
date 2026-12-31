<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Admin;

use BCC\Trust\Core\Admin\AdminUiCompat as AdminUi;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Support\JwtToken;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Sessions / auth-events admin surface — Phase 3 #10.
 *
 * NextAuth uses stateless JWTs (no server-side session store), so a
 * literal "active session count" isn't a meaningful query. What IS
 * meaningful, and what this page exposes:
 *
 *   1. JWT lifetime configuration — TTL_SECONDS, REFRESH_GRACE_SECONDS
 *      and MAX_SESSION_SECONDS from BCC\Trust\Core\Support\JwtToken. Informational only.
 *   2. Recent auth events from the activity log (account_email_changed,
 *      account_password_changed, sessions_revoked_all, account_deleted,
 *      wallet_linked, wallet_unlinked) — the audit-trail of identity-
 *      bearing changes.
 *
 * Companion to Trust Engine → Activity (which is the broader filtered
 * activity view) and to the AccountSecurityMailer side-channel email
 * (which fires on these same actions).
 */
final class SessionsPage
{
    public const PAGE_SLUG = 'bcc-sessions';

    private const AUTH_EVENT_ACTIONS = [
        'account_email_changed',
        'account_password_changed',
        'account_deleted',
        'sessions_revoked_all',
        'sessions_revoke_failed', // F-508: a sign-out-everywhere whose revocation did not land
        'wallet_linked',
        'wallet_unlinked',
    ];

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'registerMenu']);
    }

    public static function registerMenu(): void
    {
        add_submenu_page(
            AdminMenus::SYSTEM,
            'Audit Log',
            'Audit Log',
            'manage_options',
            self::PAGE_SLUG,
            [self::class, 'render']
        );
    }

    public const TAB_SESSIONS = 'sessions';
    public const TAB_WALLETS  = 'wallets';

    public static function render(): void
    {
        $tab = isset($_GET['tab']) ? sanitize_key((string) wp_unslash($_GET['tab'])) : '';
        self::renderAuditLog($tab === self::TAB_WALLETS ? self::TAB_WALLETS : self::TAB_SESSIONS);
    }

    /**
     * "Audit Log" — Sessions and Wallets as two tabs of one page. The
     * Wallets tab is also what the old bcc-wallets slug renders
     * ({@see WalletAuditPage::render()}), so existing links keep working.
     */
    public static function renderAuditLog(string $tab): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sorry, you are not allowed to access this page.'));
        }

        echo '<div class="wrap bcc-admin-wrap bcc-trust-admin">';
        echo '<h1>BCC Audit Log</h1>';
        echo '<p class="bcc-page-lead">Review authentication and wallet activity.</p>';

        echo '<nav class="nav-tab-wrapper">';
        foreach ([self::TAB_SESSIONS => 'Sessions', self::TAB_WALLETS => 'Wallets'] as $key => $label) {
            printf(
                '<a href="%s" class="nav-tab%s"%s>%s</a>',
                esc_url(add_query_arg(['page' => self::PAGE_SLUG, 'tab' => $key], admin_url('admin.php'))),
                $key === $tab ? ' nav-tab-active' : '',
                $key === $tab ? ' aria-current="page"' : '',
                esc_html($label)
            );
        }
        echo '</nav>';

        if ($tab === self::TAB_WALLETS) {
            WalletAuditPage::renderBody();
        } else {
            self::renderBody();
        }

        echo '</div>';
    }

    private static function renderBody(): void
    {
        echo '<p style="color:var(--bcc-text-secondary);">NextAuth uses stateless JWTs — no server-side session store, so a literal "active session count" '
            . 'is not a meaningful query. What is meaningful: JWT lifetime configuration + recent identity-bearing audit events.</p>';

        self::renderJwtConfig();
        self::renderRecentAuthEvents();
        self::renderRejoinBlocks();
    }

    /**
     * H7: a moderator removal from a gated group records a rejoin block.
     * When it can't be recorded, NftGroupGateService::recordEvictionRejoinBlock
     * audits it and retries; these are its outcomes, with what each means.
     */
    public const REJOIN_BLOCK_ACTIONS = [
        'group_rejoin_block_failed',
        'group_rejoin_block_recorded',
        'group_rejoin_block_recorded_rejoined',
        'group_rejoin_block_recorded_unverified',
    ];

    /** @var array<string, array{0: string, 1: string}> action => [badge level, what it means] */
    private const REJOIN_BLOCK_MEANINGS = [
        'group_rejoin_block_failed'              => [AdminUi::BAD, 'Removed from the group, but the rejoin block was not recorded. BCC retries automatically; if this stays red, remove them again after they rejoin.'],
        'group_rejoin_block_recorded'            => [AdminUi::OK, 'The rejoin block was recorded on a retry.'],
        'group_rejoin_block_recorded_rejoined'   => [AdminUi::BAD, 'The block was recorded on a retry, but they were back in the group by then. Remove them again; the block now stops them rejoining.'],
        'group_rejoin_block_recorded_unverified' => [AdminUi::BAD, 'The block was recorded on a retry, but their membership could not be read. Check the group\'s members and remove them again if they are back.'],
    ];

    private static function renderRejoinBlocks(): void
    {
        $rows = Plugin::instance()->adminDashboardRepository()->getRecentActivityByActions(self::REJOIN_BLOCK_ACTIONS, 30);

        echo '<h2 style="margin-top:24px;">Group rejoin blocks (last 30)</h2>';
        printf(
            '<p style="color:var(--bcc-text-secondary);">Removing a member from a holder group or delegator community records a block so they cannot rejoin. '
            . 'When it cannot be recorded, BCC retries automatically (%d times, %d minutes apart).</p>',
            \BCC\Trust\Onchain\Services\NftGroupGateService::REJOIN_BLOCK_RETRY_ATTEMPTS,
            intdiv(\BCC\Trust\Onchain\Services\NftGroupGateService::REJOIN_BLOCK_RETRY_DELAY, 60)
        );

        if ($rows === []) {
            echo '<p>(none)</p>';
            return;
        }

        echo '<table class="widefat striped" style="max-width:1100px;">';
        echo '<thead><tr><th>When</th><th>Action</th><th>Member</th><th>Group</th><th>What it means</th></tr></thead><tbody>';

        foreach ($rows as $row) {
            $action   = (string) ($row->action    ?? '');
            $userId   = (int)    ($row->user_id   ?? 0);
            $userName = (string) ($row->user_name ?? '');
            $groupId  = (int)    ($row->target_id ?? 0);
            [$level, $meaning] = self::REJOIN_BLOCK_MEANINGS[$action] ?? [AdminUi::WARN, ''];

            echo '<tr>';
            echo '<td><code style="font-size:12px;">' . esc_html((string) ($row->created_at ?? '')) . '</code></td>';
            echo '<td>' . AdminUi::badge($action, $level) . '</td>';
            printf(
                '<td>%s <span style="color:var(--bcc-text-muted);">#%d</span></td>',
                esc_html($userName !== '' ? $userName : '(user removed)'),
                $userId
            );
            printf('<td>#%d</td>', $groupId);
            echo '<td>' . esc_html($meaning) . '</td>';
            echo '</tr>';
        }

        echo '</tbody></table>';
    }

    // ────────────────────────────────────────────────────────────
    // Section renderers
    // ────────────────────────────────────────────────────────────

    private static function renderJwtConfig(): void
    {
        $ttl     = JwtToken::TTL_SECONDS;
        $grace   = JwtToken::REFRESH_GRACE_SECONDS;
        $totalTtl = $ttl + $grace;

        echo '<h2 style="margin-top:24px;">JWT configuration</h2>';
        echo '<table class="widefat striped" style="max-width:560px;"><tbody>';

        printf(
            '<tr><th style="width:240px;">TTL_SECONDS</th><td><code>%d</code> &nbsp; <span style="color:var(--bcc-text-muted);">(%s)</span></td></tr>',
            $ttl,
            esc_html(self::humanDuration($ttl))
        );
        printf(
            '<tr><th>REFRESH_GRACE_SECONDS</th><td><code>%d</code> &nbsp; <span style="color:var(--bcc-text-muted);">(%s)</span></td></tr>',
            $grace,
            esc_html(self::humanDuration($grace))
        );
        printf(
            '<tr><th>One token, never renewed</th><td><code>%d</code> &nbsp; <span style="color:var(--bcc-text-muted);">(%s — TTL + grace)</span></td></tr>',
            $totalTtl,
            esc_html(self::humanDuration($totalTtl))
        );
        printf(
            '<tr><th>MAX_SESSION_SECONDS</th><td><code>%d</code> &nbsp; <span style="color:var(--bcc-text-muted);">(%s from the sign-in, renewals included)</span></td></tr>',
            JwtToken::MAX_SESSION_SECONDS,
            esc_html(self::humanDuration(JwtToken::MAX_SESSION_SECONDS))
        );

        echo '</tbody></table>';

        echo '<p style="color:var(--bcc-text-secondary);margin-top:8px;">'
            . 'V1 posture: 7-day TTL is by-design (see <code>AuthEndpoint::JWT_TTL_SECONDS</code> docblock). '
            . 'Tightening TTL requires building a refresh-token flow first.</p>';
    }

    private static function renderRecentAuthEvents(): void
    {
        $repo = Plugin::instance()->adminDashboardRepository();
        $rows = $repo->getRecentActivityByActions(self::AUTH_EVENT_ACTIONS, 30);

        echo '<h2 style="margin-top:24px;">Recent auth events (last 30)</h2>';
        echo '<p style="color:var(--bcc-text-secondary);">'
            . 'Identity-bearing actions captured by AuditLogger. Each of these triggers an account-security side-channel '
            . 'email (see AccountSecurityMailer); failures emit <code>account_security_mail.*</code> DegradationMetric '
            . 'events on the System → Health page.</p>';

        if ($rows === []) {
            echo '<p>(no auth events in the activity log)</p>';
            return;
        }

        echo '<table class="widefat striped" style="max-width:1100px;">';
        echo '<thead><tr>';
        echo '<th>When</th>';
        echo '<th>Action</th>';
        echo '<th>User</th>';
        echo '<th>IP</th>';
        echo '</tr></thead><tbody>';

        foreach ($rows as $row) {
            $action   = (string) ($row->action     ?? '');
            $userId   = (int)    ($row->user_id    ?? 0);
            $userName = (string) ($row->user_name  ?? '');
            $ip       = (string) ($row->ip_address ?? '');
            $when     = (string) ($row->created_at ?? '');

            $actionTone = match (true) {
                $action === 'account_deleted',
                $action === 'sessions_revoked_all',
                $action === 'sessions_revoke_failed'  => AdminUi::BAD,
                $action === 'account_password_changed',
                $action === 'account_email_changed'   => AdminUi::WARN,
                $action === 'wallet_unlinked'         => AdminUi::WARN,
                $action === 'wallet_linked'           => AdminUi::OK,
                default                                => AdminUi::INFO,
            };

            echo '<tr>';
            echo '<td><code style="font-size:12px;">' . esc_html($when) . '</code></td>';
            echo '<td>' . AdminUi::badge($action, $actionTone) . '</td>';
            printf(
                '<td>%s <span style="color:var(--bcc-text-muted);">#%d</span></td>',
                esc_html($userName !== '' ? $userName : '(user removed)'),
                $userId
            );
            echo '<td><code style="font-size:12px;">' . esc_html($ip) . '</code></td>';
            echo '</tr>';
        }

        echo '</tbody></table>';
    }

    private static function humanDuration(int $seconds): string
    {
        if ($seconds < 60)    { return $seconds . 's'; }
        if ($seconds < 3600)  { return round($seconds / 60, 1) . 'm'; }
        if ($seconds < 86400) { return round($seconds / 3600, 1) . 'h'; }
        return round($seconds / 86400, 1) . 'd';
    }
}
