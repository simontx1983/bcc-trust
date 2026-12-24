<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Admin;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Support\VotingPointsSettings;
use BCC\Trust\Disputes\Services\DisputeVoteService;
use BCC\Trust\Onchain\Admin\AdminActionSupport;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * BCC System → Voting Points: how many points earned on BCC a member needs
 * for a downvote or a vote on a dispute. One number for both, in force at
 * once ({@see VotingPointsSettings}).
 *
 * Saving is POST + nonce + manage_options, and leaves one audit line when
 * the number really changed.
 */
final class VotingPointsPage
{
    public const PAGE_SLUG = 'bcc-voting-points';

    private const NONCE_SAVE = 'bcc_voting_points_save';

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'registerMenu']);
        add_action('admin_post_' . self::NONCE_SAVE, [self::class, 'handleSave']);
    }

    public static function registerMenu(): void
    {
        add_submenu_page(
            AdminMenus::parentFor(self::PAGE_SLUG),
            'Voting Points',
            'Voting Points',
            'manage_options',
            self::PAGE_SLUG,
            [self::class, 'render']
        );
    }

    public static function handleSave(): void
    {
        AdminActionSupport::requireCapability();
        AdminActionSupport::requirePost();
        AdminActionSupport::requireNonce(self::NONCE_SAVE);

        $wanted = VotingPointsSettings::parse(wp_unslash($_POST['minimum'] ?? null));
        if ($wanted === null) {
            self::back('refused');
        }

        $before = VotingPointsSettings::minimum();
        if ($wanted === $before) {
            self::back('unchanged');
        }
        if (!VotingPointsSettings::save($wanted, get_current_user_id())) {
            self::back('failed');
        }

        AdminActionSupport::audit('admin_voting_points_minimum_saved', 'voting_points', null, [
            'before' => $before,
            'after'  => $wanted,
        ]);
        self::back('saved');
    }

    private static function back(string $notice): never
    {
        AdminActionSupport::redirect(['page' => self::PAGE_SLUG, 'bcc_voting_points' => $notice]);
    }

    public static function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $minimum = number_format(VotingPointsSettings::minimum(), 1, '.', '');

        echo '<div class="wrap bcc-admin-wrap bcc-trust-admin"><h1>Voting Points</h1>';
        echo '<p>A member needs this many points earned on BCC to give a downvote or to vote on a dispute. '
            . 'Reviews, vouches and backing from other members count. Wallet points, and points added by staff, don\'t. '
            . 'A vouch or backing counts once the member who gives it has been here for ' . VotingPointsSettings::VOUCH_MIN_DAYS . ' days.</p>';
        self::renderNotice();

        echo '<table class="widefat striped" style="max-width:720px"><tbody>';
        printf('<tr><th>Points needed now</th><td>%s</td></tr>', esc_html($minimum));
        printf('<tr><th>Last change</th><td>%s</td></tr>', esc_html(self::lastChange()));
        printf('<tr><th>Open dispute votes</th><td>%s</td></tr>', esc_html(self::openVotes()));
        echo '</tbody></table>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr(self::NONCE_SAVE) . '">';
        wp_nonce_field(self::NONCE_SAVE);
        printf(
            '<p><label for="bcc-voting-points-minimum">Points needed</label> '
                . '<input type="number" id="bcc-voting-points-minimum" name="minimum" min="%s" max="%s" step="0.1" value="%s" class="small-text" required></p>',
            esc_attr((string) VotingPointsSettings::MIN),
            esc_attr((string) VotingPointsSettings::MAX),
            esc_attr($minimum)
        );
        echo '<p class="description">Open votes are counted with the number that applies when they close. '
            . 'Downvotes already given stay.</p>';
        submit_button('Save');
        echo '</form></div>';
    }

    private static function renderNotice(): void
    {
        $notices = [
            'saved'     => ['success', 'Saved. The new number applies from now on.'],
            'unchanged' => ['info', 'That is the number already in force. Nothing was changed.'],
            'refused'   => ['error', sprintf(
                'Enter a number from %d to %d, with at most one decimal. Nothing was changed.',
                (int) VotingPointsSettings::MIN,
                (int) VotingPointsSettings::MAX
            )],
            'failed'    => ['error', 'The number could not be saved. Please try again.'],
        ];
        $notice = $notices[sanitize_key((string) ($_GET['bcc_voting_points'] ?? ''))] ?? null;
        if ($notice !== null) {
            printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr($notice[0]), esc_html($notice[1]));
        }
    }

    private static function lastChange(): string
    {
        $change = VotingPointsSettings::lastChange();
        if ($change === null) {
            return 'Never changed';
        }
        $staff = get_userdata($change['by']);

        return $change['at'] . ' UTC, ' . ($staff ? $staff->display_name : 'deleted account') . ' (#' . $change['by'] . ')';
    }

    private static function openVotes(): string
    {
        try {
            return (string) Plugin::instance()->pollRepository()->countOpenOrFail(DisputeVoteService::POLL_TYPE);
        } catch (RepositoryReadFailure) {
            return 'Unknown (the count could not be read)';
        }
    }
}
