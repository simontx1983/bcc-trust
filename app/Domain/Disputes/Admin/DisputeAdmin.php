<?php

namespace BCC\Trust\Disputes\Admin;

use BCC\Trust\Core\Admin\AdminMenus;

use BCC\Trust\Disputes\Services\DisputeNotificationService;
use BCC\Trust\Disputes\Repositories\DisputeAdminRepository;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Disputes\Repositories\UserReportRepository;

if (!defined('ABSPATH')) {
    exit;
}

class DisputeAdmin
{
    public static function boot(): void
    {
        add_action('admin_menu', [self::class, 'register_menu'], 20);
        add_action('admin_init', [self::class, 'handle_actions']);
        add_action('admin_init', [self::class, 'handle_report_actions']);
    }

    public static function register_menu(): void
    {
        add_submenu_page(
            AdminMenus::MODERATION,
            __('Disputes', 'bcc-trust'),
            __('Disputes', 'bcc-trust'),
            'manage_options',
            'bcc-disputes',
            [self::class, 'render_page']
        );

        add_submenu_page(
            AdminMenus::MODERATION,
            __('User Reports', 'bcc-trust'),
            __('User Reports', 'bcc-trust'),
            'manage_options',
            'bcc-reports',
            [self::class, 'render_reports_page']
        );
    }

    // ── Router ──────────────────────────────────────────────────────────────

    public static function render_page(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $dispute_id = isset($_GET['dispute_id']) ? absint($_GET['dispute_id']) : 0;

        if ($dispute_id) {
            self::render_detail($dispute_id);
        } else {
            self::render_list();
        }
    }

    // ── List view ───────────────────────────────────────────────────────────

    private static function render_list(): void
    {
        $table = new DisputeListTable();
        $table->prepare_items();

        echo '<div class="wrap bcc-admin-wrap bcc-trust-admin">';
        echo '<h1>' . esc_html__('Disputes', 'bcc-disputes') . '</h1>';
        $table->views();
        echo '<form method="get">';
        echo '<input type="hidden" name="page" value="bcc-disputes" />';
        if (isset($_GET['dispute_status'])) {
            printf('<input type="hidden" name="dispute_status" value="%s" />', esc_attr(sanitize_key($_GET['dispute_status'])));
        }
        $table->display();
        echo '</form>';
        echo '</div>';
    }

    // ── Detail view ─────────────────────────────────────────────────────────

    private static function render_detail(int $dispute_id): void
    {
        $dispute = DisputeAdminRepository::getDisputeDetailForAdmin($dispute_id);

        if (!$dispute) {
            echo '<div class="wrap bcc-admin-wrap bcc-trust-admin"><h1>' . esc_html__('Dispute Not Found', 'bcc-disputes') . '</h1></div>';
            return;
        }

        // Enrich with vote data from trust-engine via interface.
        // NullTrustReadService::getVotesByIds() returns [] — admin sees "no vote data".
        $vote = null;
        if ($dispute->vote_id) {
            $votes = \BCC\Core\ServiceLocator::resolveTrustReadService()->getVotesByIds([(int) $dispute->vote_id]);
            $vote  = $votes[(int) $dispute->vote_id] ?? null;
        }

        $back_url = admin_url('admin.php?page=bcc-disputes');
        $is_open  = $dispute->status === 'reviewing';

        echo '<div class="wrap bcc-admin-wrap bcc-trust-admin">';

        // Header
        printf(
            '<h1><a href="%s">← %s</a> &nbsp; %s #%d</h1>',
            esc_url($back_url),
            esc_html__('Disputes', 'bcc-disputes'),
            esc_html__('Dispute', 'bcc-disputes'),
            (int) $dispute->id
        );

        // Admin notices from actions.
        if (isset($_GET['resolve_queued'])) {
            $queued = sanitize_key($_GET['resolve_queued']);
            if ($queued === 'in_progress') {
                echo '<div class="notice notice-warning is-dismissible"><p>'
                   . esc_html__('A resolution is already queued for this dispute (community vote or a prior action). Refresh to see the final status.', 'bcc-disputes')
                   . '</p></div>';
            } else {
                printf(
                    '<div class="notice notice-success is-dismissible"><p>%s</p></div>',
                    esc_html(sprintf(__('Resolution queued as %s. The dispute will update shortly.', 'bcc-disputes'), $queued))
                );
            }
        } elseif (isset($_GET['resolved'])) {
            // Legacy synchronous-path notice, preserved for back-links that
            // still carry the ?resolved=… query string.
            $outcome = sanitize_key($_GET['resolved']);
            printf(
                '<div class="notice notice-success is-dismissible"><p>%s</p></div>',
                esc_html(sprintf(__('Dispute resolved as %s.', 'bcc-disputes'), $outcome))
            );
        } elseif (isset($_GET['resolve_failed'])) {
            echo '<div class="notice notice-error is-dismissible"><p>'
               . esc_html__('Resolution could not be queued (Action Scheduler unavailable). The dispute remains open.', 'bcc-disputes')
               . '</p></div>';
        }

        echo '<div class="bcc-dashboard-grid" style="display:grid;gap:20px;margin-top:16px;">';

        // ── Left column: Dispute info ───────────────────────────────────────

        echo '<div>';

        // Reporter claim card
        echo '<div class="card" style="max-width:none;">';
        echo '<h2>' . esc_html__('Reporter Claim', 'bcc-disputes') . '</h2>';
        echo '<table class="widefat striped" style="border:none;">';
        self::detail_row(__('Reporter', 'bcc-disputes'), esc_html($dispute->reporter_name ?: 'Unknown') . ' (#' . (int) $dispute->reporter_id . ')');
        self::detail_row(__('Reason', 'bcc-disputes'), esc_html($dispute->reason));
        if ($dispute->evidence_url) {
            self::detail_row(
                __('Evidence', 'bcc-disputes'),
                sprintf('<a href="%s" target="_blank" rel="noopener">%s</a>', esc_url($dispute->evidence_url), esc_html($dispute->evidence_url))
            );
        }
        self::detail_row(__('Filed', 'bcc-disputes'), esc_html($dispute->created_at));
        echo '</table>';
        echo '</div>';

        // Vote details card
        echo '<div class="card" style="max-width:none;margin-top:16px;">';
        echo '<h2>' . esc_html__('Disputed Vote', 'bcc-disputes') . '</h2>';

        if (!$vote && $dispute->vote_id) {
            echo '<p class="description" style="color:var(--bcc-danger);">'
               . esc_html__('Vote data unavailable — trust engine may be inactive.', 'bcc-disputes')
               . '</p>';
        }

        echo '<table class="widefat striped" style="border:none;">';
        self::detail_row(__('Vote ID', 'bcc-disputes'), '#' . (int) $dispute->vote_id);
        self::detail_row(__('Page', 'bcc-disputes'), esc_html($dispute->page_title ?: '(no title)') . ' (#' . (int) $dispute->page_id . ')');
        self::detail_row(__('Voter', 'bcc-disputes'), esc_html($dispute->voter_name ?: 'Unknown') . ' (#' . (int) $dispute->voter_id . ')');

        $vote_label = '—';
        if ($vote !== null) {
            $vote_label = $vote['vote_type'] > 0 ? '▲ Upvote' : '▼ Downvote';
        }
        self::detail_row(__('Vote Type', 'bcc-disputes'), esc_html($vote_label));
        self::detail_row(__('Weight', 'bcc-disputes'), $vote !== null ? round($vote['weight'], 2) : '—');
        self::detail_row(__('Vote Reason', 'bcc-disputes'), esc_html($vote ? ($vote['reason'] ?: '(none)') : '—'));
        self::detail_row(__('Vote Date', 'bcc-disputes'), esc_html($vote ? ($vote['created_at'] ?: '—') : '—'));
        echo '</table>';
        echo '</div>';

        echo '</div>'; // end left column

        // ── Right column: Metadata + Actions ────────────────────────

        echo '<div>';

        // Dispute metadata card
        echo '<div class="card" style="max-width:none;">';
        echo '<h2>' . esc_html__('Dispute Metadata', 'bcc-disputes') . '</h2>';
        echo '<table class="widefat striped" style="border:none;">';

        $status_colors = [
            'reviewing'         => '#0288d1',
            'accepted'          => '#2e7d32',
            'rejected'          => '#c62828',
            'timeout_no_quorum' => '#9e9e9e',
            'dismissed'         => '#6d4c41',
        ];
        $status_labels = [
            'reviewing'         => __('Reviewing', 'bcc-disputes'),
            'accepted'          => __('Accepted', 'bcc-disputes'),
            'rejected'          => __('Rejected', 'bcc-disputes'),
            'timeout_no_quorum' => __('Expired (no quorum)', 'bcc-disputes'),
            'dismissed'         => __('Dismissed', 'bcc-disputes'),
        ];
        $scolor = $status_colors[$dispute->status] ?? '#666';
        $slabel = $status_labels[$dispute->status] ?? ucfirst($dispute->status);
        self::detail_row(
            __('Status', 'bcc-disputes'),
            sprintf('<strong style="color:%s;">%s</strong>', esc_attr($scolor), esc_html($slabel))
        );
        self::detail_row(__('Resolved', 'bcc-disputes'), esc_html($dispute->resolved_at ?: '—'));
        echo '</table>';
        echo '</div>';

        // Admin actions card
        if ($is_open) {
            echo '<div class="card" style="max-width:none;margin-top:16px;">';
            echo '<h2>' . esc_html__('Admin Actions', 'bcc-disputes') . '</h2>';
            echo '<p class="description">' . esc_html__('Force-resolve this dispute. This overrides the community vote.', 'bcc-disputes') . '</p>';

            echo '<div style="display:flex;gap:8px;margin-top:12px;">';

            // Accept form
            self::action_button($dispute_id, 'accepted', __('Approve Dispute', 'bcc-disputes'), 'button-primary');

            // Reject form
            self::action_button($dispute_id, 'rejected', __('Reject Dispute', 'bcc-disputes'), 'button-secondary');

            echo '</div>';
            echo '</div>';
        }

        echo '</div>'; // end right column
        echo '</div>'; // end grid
        echo '</div>'; // end wrap
    }

    // ── Handle admin POST actions ───────────────────────────────────────────

    public static function handle_actions(): void
    {
        if (!isset($_POST['bcc_dispute_action'])) {
            return;
        }

        if (!current_user_can('manage_options')) {
            wp_die(__('Unauthorized.', 'bcc-disputes'));
        }

        $dispute_id = absint($_POST['dispute_id'] ?? 0);
        $action     = sanitize_key($_POST['bcc_dispute_action']);

        if (!$dispute_id) {
            return;
        }

        // SECURITY: Scope the nonce per-dispute. A non-scoped nonce was
        // effectively a session token — an admin with a valid nonce for
        // dispute A could replay it to force-resolve any other dispute by
        // editing the hidden dispute_id field. The nonce must be tied to
        // the specific action target to do its job.
        check_admin_referer('bcc_dispute_admin_action_' . $dispute_id);

        $dispute = DisputeRepository::getDisputeById($dispute_id);

        if (!$dispute) {
            return;
        }

        // Prevent re-resolving already-resolved disputes
        if ($dispute->status !== 'reviewing') {
            return;
        }

        // Enqueue the async resolve instead of running the adjudicator call
        // inline — the admin UI used to block on trust-engine latency. The
        // claim gate prevents duplicate jobs if a poll-close enqueue is
        // already in flight; in that case we surface a distinct "already
        // queued" notice so the admin knows to refresh rather than retry.
        $query_args = ['page' => 'bcc-disputes', 'dispute_id' => $dispute_id];

        if ($action !== 'accepted' && $action !== 'rejected') {
            $query_args['resolve_failed'] = 1;
            wp_safe_redirect(add_query_arg($query_args, admin_url('admin.php')));
            exit;
        }

        if (!DisputeRepository::claimResolutionEnqueue($dispute_id)) {
            $query_args['resolve_queued'] = 'in_progress';
            wp_safe_redirect(add_query_arg($query_args, admin_url('admin.php')));
            exit;
        }

        $enqueued = false;
        try {
            $enqueued = DisputeNotificationService::enqueueAsync(
                'bcc_disputes_async_resolve',
                [
                    $dispute_id,
                    (int) $dispute->vote_id,
                    (int) $dispute->page_id,
                    (int) $dispute->voter_id,
                    (int) $dispute->reporter_id,
                    $action,
                ]
            );
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::error('[bcc-disputes] admin_force_resolve_enqueue_exception', [
                'dispute_id' => $dispute_id,
                'admin_id'   => get_current_user_id(),
                'decision'   => $action,
                'error'      => $e->getMessage(),
            ]);
        }

        if ($enqueued) {
            \BCC\Core\Log\Logger::audit('[Disputes] admin_force_resolve_queued', [
                'dispute_id' => $dispute_id,
                'admin_id'   => get_current_user_id(),
                'decision'   => $action,
            ]);
            $query_args['resolve_queued'] = $action;
        } else {
            // The claim was won but no job was queued (false return or a
            // throw). Release it so an admin retry, or the vote-close path,
            // can claim again; otherwise only the daily backstop re-drives
            // the dispute. We own the claim we just won. Same as the REST
            // force-resolve.
            DisputeRepository::releaseResolutionEnqueue($dispute_id);
            $query_args['resolve_failed'] = 1;
        }

        wp_safe_redirect(add_query_arg($query_args, admin_url('admin.php')));
        exit;
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * @param string|int|float|null $value
     */
    private static function detail_row(string $label, $value): void
    {
        printf(
            '<tr><th style="width:120px;">%s</th><td>%s</td></tr>',
            esc_html($label),
            wp_kses_post((string) $value)
        );
    }

    private static function action_button(int $dispute_id, string $action, string $label, string $class): void
    {
        echo '<form method="post" style="display:inline;" onsubmit="return confirm(\'' . esc_js(sprintf(__('Are you sure you want to %s?', 'bcc-disputes'), strtolower(wp_strip_all_tags($label)))) . '\');">';
        // Per-dispute nonce: paired with check_admin_referer in handle_actions.
        wp_nonce_field('bcc_dispute_admin_action_' . $dispute_id);
        printf('<input type="hidden" name="dispute_id" value="%d" />', $dispute_id);
        printf('<input type="hidden" name="bcc_dispute_action" value="%s" />', esc_attr($action));
        printf('<button type="submit" class="button %s">%s</button>', esc_attr($class), esc_html($label));
        echo '</form>';
    }

    // ── User Reports page ───────────────────────────────────────────────────

    public static function render_reports_page(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $table = new ReportListTable();
        $table->prepare_items();

        echo '<div class="wrap bcc-admin-wrap bcc-trust-admin">';
        echo '<h1>' . esc_html__('User Reports', 'bcc-disputes') . '</h1>';

        if (isset($_GET['report_updated'])) {
            $new_status = sanitize_key($_GET['report_updated']);
            printf(
                '<div class="notice notice-success is-dismissible"><p>%s</p></div>',
                esc_html(sprintf(__('Report marked as %s.', 'bcc-disputes'), $new_status))
            );
        }

        // F-312 (M2): the handlers have always redirected with `error`, and
        // nothing rendered it — a refused action looked like nothing happened.
        $errors = [
            'already_resolved' => __('That report was already resolved, so nothing changed. Another moderator may have acted on it.', 'bcc-disputes'),
            'invalid_penalty'  => __('The penalty must be between 1 and 20 points. Nothing changed.', 'bcc-disputes'),
            'penalty_failed'   => __('The penalty could not be applied, so the report was left open and the score is unchanged. The details are in the bcc-trust log.', 'bcc-disputes'),
        ];
        $error = isset($_GET['error']) ? sanitize_key((string) $_GET['error']) : '';
        if (isset($errors[$error])) {
            printf(
                '<div class="notice notice-error is-dismissible"><p>%s</p></div>',
                esc_html($errors[$error])
            );
        }

        $table->views();
        echo '<form method="get">';
        echo '<input type="hidden" name="page" value="bcc-reports" />';
        if (isset($_GET['report_status'])) {
            printf('<input type="hidden" name="report_status" value="%s" />', esc_attr(sanitize_key($_GET['report_status'])));
        }
        $table->display();
        echo '</form>';
        // F-308: the row action forms, OUTSIDE the GET form above. Nested
        // inside it, the first one was dropped by the HTML parser.
        $table->renderRowForms();
        echo '</div>';
    }

    public static function handle_report_actions(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        // Handle POST-based actions (reviewed, dismissed)
        // SECURITY: These are state-mutating operations and MUST use POST
        // to prevent CSRF via anchor tag nonce extraction.
        if (isset($_POST['report_action']) && in_array($_POST['report_action'], ['reviewed', 'dismissed'], true)
            && isset($_POST['page']) && $_POST['page'] === 'bcc-reports') {
            self::handle_report_status_change();
            return;
        }

        // Handle POST-based penalize action
        if (isset($_POST['report_action']) && $_POST['report_action'] === 'penalize') {
            self::handle_report_penalize();
            return;
        }
    }

    private static function handle_report_status_change(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(__('Unauthorized.', 'bcc-disputes'));
        }

        $report_id = absint($_POST['report_id'] ?? 0);
        $action    = sanitize_key($_POST['report_action']);

        if (!$report_id || !in_array($action, ['reviewed', 'dismissed'], true)) {
            return;
        }

        check_admin_referer('bcc_report_action_' . $report_id);

        // updateReportStatus uses WHERE status = 'open', so it handles
        // non-existent and already-resolved reports in one atomic check.
        $update_ok = UserReportRepository::updateReportStatus($report_id, $action);

        if (!$update_ok) {
            wp_safe_redirect(self::reportsReturnUrl(['error' => 'already_resolved']));
            exit;
        }

        wp_safe_redirect(self::reportsReturnUrl(['report_updated' => $action]));
        exit;
    }

    /**
     * F-312 (M2): back to the User Reports list the admin acted from — same
     * status filter, same page — plus the outcome arg the page renders.
     *
     * @param array<string, string> $extra
     */
    private static function reportsReturnUrl(array $extra): string
    {
        $args   = ['page' => 'bcc-reports'];
        $status = isset($_POST['report_status']) ? sanitize_key((string) $_POST['report_status']) : '';
        if ($status !== '') {
            $args['report_status'] = $status;
        }
        $paged = isset($_POST['paged']) ? absint($_POST['paged']) : 0;
        if ($paged > 1) {
            $args['paged'] = (string) $paged;
        }
        return add_query_arg(array_merge($args, $extra), admin_url('admin.php'));
    }

    private static function handle_report_penalize(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(__('Unauthorized.', 'bcc-disputes'));
        }

        $report_id      = absint($_POST['report_id'] ?? 0);
        $penalty_points = absint($_POST['penalty_points'] ?? 0);
        $penalty_reason = sanitize_textarea_field(wp_unslash((string) ($_POST['penalty_reason'] ?? '')));

        if (!$report_id) {
            return;
        }

        check_admin_referer('bcc_report_penalize_' . $report_id);

        // F-312 (M2): a notice on the list, not a bare wp_die screen.
        if ($penalty_points < 1 || $penalty_points > 20) {
            wp_safe_redirect(self::reportsReturnUrl(['error' => 'invalid_penalty']));
            exit;
        }

        // Claim the report atomically FIRST — prevents double-penalize race.
        // updateReportStatus uses WHERE status = 'open', so only one request wins.
        $update_ok = UserReportRepository::updateReportStatus($report_id, 'penalized');

        if (!$update_ok) {
            wp_safe_redirect(self::reportsReturnUrl(['error' => 'already_resolved']));
            exit;
        }

        // Status claimed — now safe to apply penalty (only runs once).
        $report = UserReportRepository::getReportById($report_id);
        if (!$report) {
            // F-310 (M1): give the claim back rather than leave a report
            // marked penalized with no penalty behind it.
            UserReportRepository::reopenReport($report_id, 'penalized');
            wp_safe_redirect(self::reportsReturnUrl(['error' => 'penalty_failed']));
            exit;
        }
        $reported_user_id = (int) $report->reported_id;

        // The trust engine applies the penalty through its own service
        // layer and ANSWERS whether it landed (F-310 M1: this was an action
        // whose listener swallowed every failure, so the panel reported
        // success on an unchanged score). No answer = not applied.
        $applied = (bool) apply_filters(
            'bcc.trust.admin_report_penalty_applied',
            false,
            $reported_user_id,
            abs($penalty_points),
            $penalty_reason
        );
        if (!$applied) {
            UserReportRepository::reopenReport($report_id, 'penalized');
            wp_safe_redirect(self::reportsReturnUrl(['error' => 'penalty_failed']));
            exit;
        }

        \BCC\Core\Log\Logger::audit('[Disputes] admin_report_penalty', [
            'report_id'  => $report_id,
            'user_id'    => $reported_user_id,
            'penalty'    => $penalty_points,
            'reason'     => $penalty_reason,
            'admin_id'   => get_current_user_id(),
        ]);

        wp_safe_redirect(self::reportsReturnUrl(['report_updated' => 'penalized']));
        exit;
    }
}
