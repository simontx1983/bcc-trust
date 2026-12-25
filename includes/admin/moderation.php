<?php
/**
 * Trust Engine Moderation — Entry Point
 *
 * Registers the admin menu, routes requests to the correct view,
 * and defines shared colour-helper functions used across all mod views.
 *
 * Sub-files loaded here:
 *   moderation-list.php      – user list view
 *   moderation-user.php      – single-user detail view
 *   moderation-ip.php        – IP investigation view
 *   moderation-device.php    – device fingerprint investigation view
 *
 * @package BCC\Trust\Core
 * @version 3.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/moderation-list.php';
require_once __DIR__ . '/moderation-user.php';
require_once __DIR__ . '/moderation-ip.php';
require_once __DIR__ . '/moderation-device.php';
require_once __DIR__ . '/moderation-pages.php';

// ──────────────────────────────────────────────
// ADMIN-POST HOOKS (ring & bulk actions)
// ──────────────────────────────────────────────

/**
 * Resolve a submitted ring action to the accounts it may act on.
 *
 * ── ⚠⚠ MEMBERSHIP IS RESOLVED SERVER-SIDE, NOT SUBMITTED ───────────────
 * This used to read the ids straight out of $_POST['user_ids'], which the
 * tab posted as a hidden field. Two things were wrong with that:
 *
 *  1. ⚠⚠ THE RING WAS SILENTLY TRUNCATED TO ITS FIRST MEMBER. The form
 *     posted a COMMA-SEPARATED STRING ("11,12,13") and the handler cast it
 *     with `(array)`, producing `['11,12,13']`; absint() of that whole
 *     string is 11. So "Suspend ALL 3 members" suspended exactly ONE, and
 *     invalidate-votes touched one member's votes. Silently — the redirect
 *     reported `suspended_1` and nothing rendered that parameter.
 *
 *  2. The set of accounts to act on arrived from the browser. The capability
 *     check means only an administrator can reach this, so it was never a
 *     privilege escalation — an admin can already suspend anyone. But it
 *     meant the reason recorded against the suspension (`vote_ring`) and the
 *     audit row (`ring_users`) were claims nothing verified.
 *
 * ── WHY THIS IS A SEPARATE FUNCTION ─────────────────────────────────────
 * The hook below redirects and exits, which no test can follow. Everything
 * that DECIDES anything lives here and RETURNS its decision, so the refusal
 * path — including its Logger call — is reachable from a test. The closure
 * keeps the exit.
 *
 * ⚠ The @param is not decoration: with includes/admin/moderation.php newly
 * inside PHPStan's paths, level 8 demanded the iterable value type and
 * reported its absence here. The expansion earned its place on the very
 * function it was added to protect.
 *
 * @param array<string, mixed> $post typically $_POST
 * @return array{ring: array<string, mixed>|null, user_ids: list<int>, action: string, refusal: string}
 */
function bcc_trust_resolve_ring_action( array $post ): array {
    $action      = sanitize_text_field( $post['ring_action'] ?? '' );
    $fingerprint = sanitize_text_field( $post['ring_fingerprint'] ?? '' );
    $ring        = \BCC\Trust\Core\Support\RingIdentity::findByFingerprint( $fingerprint );

    if ( $ring === null ) {
        // No ring list, no matching ring, or a page older than the list.
        // Nothing is acted on, and the operator is told which it was.
        \BCC\Core\Log\Logger::warning( '[bcc-trust] ring action refused: no matching ring', [
            'action'      => $action,
            'fingerprint' => $fingerprint,
        ] );
        return [ 'ring' => null, 'user_ids' => [], 'action' => $action, 'refusal' => 'ring_not_found' ];
    }

    $userIds = \BCC\Trust\Core\Support\RingIdentity::members( $ring );

    if ( $userIds === [] ) {
        // A ring with no usable members must never become actionable input.
        \BCC\Core\Log\Logger::warning( '[bcc-trust] ring action refused: ring has no members', [
            'action'      => $action,
            'fingerprint' => $fingerprint,
        ] );
        return [ 'ring' => $ring, 'user_ids' => [], 'action' => $action, 'refusal' => 'no_users' ];
    }

    return [ 'ring' => $ring, 'user_ids' => $userIds, 'action' => $action, 'refusal' => '' ];
}

/**
 * Vote-ring actions: invalidate a ring's votes, or suspend every member.
 *
 * ⚠ POST ONLY. admin-post.php dispatches on $_REQUEST, so this fired for a
 * GET as happily as a POST. A nonce in a URL is a normal WordPress pattern
 * for a link, but these two actions suspend accounts and soft-delete votes;
 * a destructive action should not be reachable by anything that can be
 * prefetched, bookmarked, or logged in a referrer.
 */
add_action( 'admin_post_bcc_trust_ring_action', function () {
    if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Unauthorized', 403 ); }
    if ( strtoupper( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' ) {
        wp_die( 'This action requires a POST request.', 405 );
    }
    check_admin_referer( 'bcc_trust_ring_action' );

    $resolved = bcc_trust_resolve_ring_action( $_POST );

    if ( $resolved['refusal'] !== '' ) {
        wp_safe_redirect( add_query_arg(
            [ 'tab' => 'rings', 'ring_msg' => $resolved['refusal'] ],
            admin_url( 'admin.php?page=bcc-trust-dashboard' )
        ) );
        exit;
    }

    \BCC\Trust\Core\Plugin::instance()->moderationService()
        ->handleRingAction(
            $resolved['user_ids'],
            $resolved['action'],
            sanitize_textarea_field( wp_unslash( (string) ( $_POST['reason'] ?? '' ) ) )
        );
} );

/**
 * Bulk moderation actions (suspend, unsuspend, reset fraud score, …).
 *
 * ⚠ POST ONLY. wp-admin/admin-post.php dispatches on $_REQUEST, so this
 * fired for a GET as happily as a POST — and this action can SUSPEND
 * ACCOUNTS. A destructive action must not be reachable by anything that can
 * be prefetched by a browser, bookmarked, shared, or recorded in a referrer
 * header.
 *
 * ⚠ THE VALID PATH IS UNCHANGED, DELIBERATELY. The only submitter is the
 * bulk-apply handler in includes/admin/moderation-list.php, which already
 * builds a form with method="POST" and posts each id as `user_ids[]` — an
 * ARRAY, which is what `(array) $_POST['user_ids']` needs to parse every id
 * rather than just the first. That array shape is load-bearing and is left
 * exactly as it is; the comment there records that an earlier version posted
 * a comma-joined string and silently no-op'd.
 *
 * Traced before changing anything: one submitter, no other form, no other
 * PHP caller, nothing in assets/. So requiring POST removes a reachable
 * destructive path without removing any working one.
 */
add_action( 'admin_post_bcc_trust_bulk_action', function () {
    if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Unauthorized', 403 ); }
    if ( strtoupper( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' ) {
        wp_die( 'This action requires a POST request.', 405 );
    }
    check_admin_referer( 'bcc_trust_bulk_action' );
    $userIds = array_filter( array_map( 'absint', (array) ( $_POST['user_ids'] ?? [] ) ) );
    $action  = sanitize_text_field( $_POST['bulk_action'] ?? '' );
    \BCC\Trust\Core\Plugin::instance()->moderationService()->handleBulkAction( $userIds, $action );
} );

// ──────────────────────────────────────────────
// MENU REGISTRATION
// ──────────────────────────────────────────────

/**
 * F-312 (M7): "Sync All Users" (GET, nonce-protected) runs here on
 * admin_init, before WordPress prints the admin header, so its redirect
 * actually happens and the list shows "Synced N users".
 */
function bcc_trust_handle_user_sync(): void {
    if ( ( $_GET['page'] ?? '' ) !== 'bcc-trust-moderation' || ( $_GET['sync'] ?? '' ) !== '1' ) {
        return;
    }
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( __( 'Unauthorized.', 'bcc-trust-engine' ) );
    }
    if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'bcc_sync_users' ) ) {
        wp_die( __( 'Security check failed.', 'bcc-trust-engine' ) );
    }
    $synced = \BCC\Trust\Core\Plugin::instance()->userSyncService()->sync();
    wp_safe_redirect( admin_url( 'admin.php?page=bcc-trust-moderation&synced=' . intval( $synced ) ) );
    exit;
}
add_action( 'admin_init', 'bcc_trust_handle_user_sync' );

add_action( 'admin_menu', function () {
    add_submenu_page(
        \BCC\Trust\Core\Admin\AdminMenus::MODERATION,
        'Moderation',
        'Moderation',
        'manage_options',
        'bcc-trust-moderation',
        'bcc_trust_render_moderation'
    );
} );

// ──────────────────────────────────────────────
// MAIN ROUTER
// ──────────────────────────────────────────────

function bcc_trust_render_moderation(): void {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( __( 'Sorry, you are not allowed to access this page.' ) );
    }

    // Handle POST actions (nonce verified before dispatch)
    $mod = \BCC\Trust\Core\Plugin::instance()->moderationService();

    $post_actions = [
        'hide_operator_profile' => static function () use ( $mod ) {
            $mod->setOperatorProfileHidden( absint( $_POST['user_id'] ?? 0 ), true );
        },
        'show_operator_profile' => static function () use ( $mod ) {
            $mod->setOperatorProfileHidden( absint( $_POST['user_id'] ?? 0 ), false );
        },
        'suspend_user'       => static function () use ( $mod ) {
            $userId = absint( $_POST['user_id'] ?? 0 );
            // F-315 (L1): WordPress slashes $_POST, so "don't" was stored as
            // "don\'t" in the suspension history and the audit. Unslash first,
            // as the ring path already does.
            $reason = sanitize_text_field( wp_unslash( $_POST['suspend_reason'] ?? 'manual_suspension' ) );
            $notes  = sanitize_textarea_field( wp_unslash( $_POST['suspend_notes'] ?? '' ) );
            $mod->suspendUser( $userId, $reason, $notes );
        },
        'unsuspend_user'     => static function () use ( $mod ) {
            $mod->unsuspendUser( absint( $_POST['user_id'] ?? 0 ) );
        },
        'lift_ban'           => static function () use ( $mod ) {
            $mod->liftBan( absint( $_POST['user_id'] ?? 0 ) );
        },
        'clear_votes'        => static function () use ( $mod ) {
            $mod->clearVotes( absint( $_POST['user_id'] ?? 0 ) );
        },
        'restore_votes'      => static function () use ( $mod ) {
            $mod->restoreVotes( absint( $_POST['user_id'] ?? 0 ) );
        },
        'clear_fingerprints' => static function () use ( $mod ) {
            $mod->clearFingerprints( absint( $_POST['user_id'] ?? 0 ) );
        },
        'reset_fraud_score'  => static function () use ( $mod ) {
            $mod->resetFraudScore( absint( $_POST['user_id'] ?? 0 ) );
        },
        'reanalyze_user'     => static function () use ( $mod ) {
            $userId = absint( $_POST['user_id'] ?? 0 );
            // Fraud analysis fails CLOSED on a read it cannot trust (it
            // throws rather than score a failed read as clean). Show that as
            // a notice, not WordPress's critical-error screen.
            try {
                $mod->reanalyzeUser( $userId );
            } catch ( \Throwable $e ) {
                \BCC\Core\Log\Logger::error( '[bcc-trust] admin reanalyse failed', [
                    'user_id' => $userId,
                    'error'   => $e->getMessage(),
                ] );
                echo '<div class="notice notice-error"><p>Reanalysis failed: the fraud data could not be read. Nothing was changed. Try again shortly.</p></div>';
            }
        },
        'override_score'     => static function () use ( $mod ) {
            $userId   = absint( $_POST['user_id'] ?? 0 );
            $newScore = absint( $_POST['override_score_value'] ?? 0 );
            $reason   = sanitize_textarea_field( wp_unslash( $_POST['override_reason'] ?? '' ) ); // F-315 (L1)
            $mod->overrideScore( $userId, $newScore, $reason );
        },
        'undo_score_override' => static function () use ( $mod ) {
            $mod->undoScoreOverride( absint( $_POST['user_id'] ?? 0 ) );
        },
        'add_whitelist'      => static function () use ( $mod ) {
            $type  = sanitize_text_field( wp_unslash( $_POST['whitelist_type'] ?? '' ) );
            $value = sanitize_text_field( wp_unslash( $_POST['whitelist_value'] ?? '' ) );
            $mod->addToWhitelist( $type, $value );
        },
        'remove_whitelist'   => static function () use ( $mod ) {
            $type  = sanitize_text_field( wp_unslash( $_POST['whitelist_type'] ?? '' ) );
            $value = sanitize_text_field( wp_unslash( $_POST['whitelist_value'] ?? '' ) );
            $mod->removeFromWhitelist( $type, $value );
        },
    ];

    foreach ( $post_actions as $key => $handler ) {
        if ( isset( $_POST[ $key ] ) && check_admin_referer( 'bcc_trust_moderation' ) ) {
            $handler();
            break;
        }
    }

    // Route to correct view
    $user_id     = isset( $_GET['user_id'] )    ? absint( $_GET['user_id'] )              : 0;
    $ip          = isset( $_GET['ip'] )          ? sanitize_text_field( $_GET['ip'] )      : '';
    $fingerprint = isset( $_GET['fingerprint'] ) ? sanitize_text_field( $_GET['fingerprint'] ) : '';
    $tab         = isset( $_GET['tab'] )         ? sanitize_key( $_GET['tab'] )            : 'users';

    // Detail views bypass tabs
    if ( $user_id ) {
        bcc_trust_render_user_moderation( $user_id );
        return;
    }
    if ( $ip ) {
        bcc_trust_render_ip_moderation( $ip );
        return;
    }
    if ( $fingerprint ) {
        bcc_trust_render_fingerprint_moderation( $fingerprint );
        return;
    }

    // ── Tab navigation ──────────────────────────────────────────
    $base_url = admin_url( 'admin.php?page=bcc-trust-moderation' );
    ?>
    <div class="wrap bcc-admin-wrap bcc-trust-admin">
        <h1 class="wp-heading-inline">Trust Moderation</h1>
        <nav class="nav-tab-wrapper" style="margin-bottom:15px;">
            <a href="<?php echo esc_url( add_query_arg( 'tab', 'users', $base_url ) ); ?>"
               class="nav-tab <?php echo $tab === 'users' ? 'nav-tab-active' : ''; ?>">Users</a>
            <a href="<?php echo esc_url( add_query_arg( 'tab', 'pages', $base_url ) ); ?>"
               class="nav-tab <?php echo $tab === 'pages' ? 'nav-tab-active' : ''; ?>">Pages</a>
            <a href="<?php echo esc_url( add_query_arg( 'tab', 'communities', $base_url ) ); ?>"
               class="nav-tab <?php echo $tab === 'communities' ? 'nav-tab-active' : ''; ?>">Communities</a>
        </nav>

    <?php
    if ( $tab === 'pages' ) {
        bcc_trust_render_page_list();
    } elseif ( $tab === 'communities' ) {
        \BCC\Trust\Core\Admin\CommunitiesTab::render();
    } else {
        bcc_trust_render_user_list();
    }
    ?>
    </div>
    <?php
}

// ──────────────────────────────────────────────
// SCORE → TIER HELPER
// (All colour/tier helpers live in \BCC\Trust\Core\Support\Formatting)
// ──────────────────────────────────────────────

/**
 * Resolve the display info array for a page's tier.
 *
 * Prefers the STORED reputation_tier when the caller has it. Since the §J.12
 * elite gate, a tier can no longer be derived from a score alone — `elite`
 * additionally requires the cross-table eligibility flag and a native-conduct
 * floor, neither of which is visible from a bare number. Re-deriving here
 * would show `Elite` in the admin table for a page the engine has gated down
 * to `Trusted`.
 *
 * The score-only fallback remains for callers whose query genuinely has no
 * tier column; it is an APPROXIMATION that assumes the gate passes, and will
 * over-report elite. Pass $stored_tier wherever it is available.
 *
 * Delegates to \BCC\Trust\Core\Support\Formatting::tierInfo( $tier_name ).
 *
 * @param  int|float   $score
 * @param  string|null $stored_tier The row's reputation_tier column, if present.
 * @return array{label:string, color:string, icon:string}
 */
function bcc_trust_get_tier_info_from_score( $score, ?string $stored_tier = null ): array {
    if ( is_string( $stored_tier ) && $stored_tier !== '' ) {
        return \BCC\Trust\Core\Support\Formatting::tierInfo( $stored_tier );
    }

    $score = (float) $score;
    $name  = \BCC\Trust\Core\Services\TrustScoreService::tierFor( $score, $score, true );

    return \BCC\Trust\Core\Support\Formatting::tierInfo( $name );
}