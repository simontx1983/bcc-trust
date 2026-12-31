<?php
/**
 * BCC Moderation → Feedback: what members tell the team.
 *
 * Counts per kind and per kind of page, the list with its two filters, and the
 * address the mails go to. Site administrators only. Every action is
 * POST + nonce + manage_options, and the audit log gets the entry's number,
 * never its text or the address.
 *
 * Uncached: few people open it, and the table holds a year at most. One view
 * is five reads, for one row or twenty: the total, the rows, their members and
 * the members' handles, and one for all counts.
 *
 * @package BCC\Trust\Core\Admin
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Admin;

use BCC\Trust\Core\Repositories\FeedbackRepository;
use BCC\Trust\Core\Services\FeedbackMailer;
use BCC\Trust\Core\Support\FeedbackContext;
use BCC\Trust\Core\Support\FeedbackKind;
use BCC\Trust\Onchain\Admin\AdminActionSupport;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

final class FeedbackPage
{
    public const PAGE_SLUG = 'bcc-feedback';

    public const DO_DONE    = 'bcc_feedback_done';
    public const DO_REOPEN  = 'bcc_feedback_reopen';
    public const DO_DELETE  = 'bcc_feedback_delete';
    public const DO_ADDRESS = 'bcc_feedback_address';

    /** Pages shown in the count table. */
    private const MOST_PAGES = 20;

    private const NOTICES = [
        'done'            => ['Marked as done.', 'success'],
        'reopened'        => ['Open again.', 'success'],
        'deleted'         => ['Deleted.', 'success'],
        'nothing'         => ['Nothing changed. Somebody else may have been faster.', 'warning'],
        'address_saved'   => ['Address saved.', 'success'],
        'address_removed' => ['Address removed. No email is sent now.', 'success'],
        'address_wrong'   => ['That is not an email address. Nothing was changed.', 'error'],
    ];

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'registerMenu'], 20);
        add_action('admin_post_' . self::DO_DONE, [self::class, 'handleDone']);
        add_action('admin_post_' . self::DO_REOPEN, [self::class, 'handleReopen']);
        add_action('admin_post_' . self::DO_DELETE, [self::class, 'handleDelete']);
        add_action('admin_post_' . self::DO_ADDRESS, [self::class, 'handleAddress']);
    }

    public static function registerMenu(): void
    {
        add_submenu_page(AdminMenus::MODERATION, 'Feedback', 'Feedback', 'manage_options', self::PAGE_SLUG, [self::class, 'render']);
    }

    /** The word for a "done" filter in addresses and forms. */
    public static function stateOf(?bool $done): string
    {
        return $done === null ? 'all' : ($done ? 'done' : 'open');
    }

    // ── actions ─────────────────────────────────────────────────────────

    public static function handleDone(): void
    {
        $id = self::entryFrom(self::DO_DONE);
        self::finish((new FeedbackRepository())->setDone($id, true, get_current_user_id()), 'admin_feedback_done', $id, 'done');
    }

    public static function handleReopen(): void
    {
        $id = self::entryFrom(self::DO_REOPEN);
        self::finish((new FeedbackRepository())->setDone($id, false, get_current_user_id()), 'admin_feedback_reopened', $id, 'reopened');
    }

    public static function handleDelete(): void
    {
        $id = self::entryFrom(self::DO_DELETE);
        self::finish((new FeedbackRepository())->delete($id), 'admin_feedback_deleted', $id, 'deleted');
    }

    public static function handleAddress(): void
    {
        self::guard(self::DO_ADDRESS);

        $address = isset($_POST['feedback_address']) && is_string($_POST['feedback_address'])
            ? trim(wp_unslash($_POST['feedback_address']))
            : '';
        if ($address !== '' && !is_email($address)) {
            self::back('address_wrong');
        }
        update_option(FeedbackMailer::ADDRESS_OPTION, $address, false);
        AdminActionSupport::audit($address === '' ? 'admin_feedback_address_removed' : 'admin_feedback_address_saved', 'feedback');

        self::back($address === '' ? 'address_removed' : 'address_saved');
    }

    private static function guard(string $nonce): void
    {
        AdminActionSupport::requireCapability();
        AdminActionSupport::requirePost();
        AdminActionSupport::requireNonce($nonce);
    }

    /** The entry a button belongs to, once the request is proven. */
    private static function entryFrom(string $action): int
    {
        $id = isset($_POST['feedback_id']) && is_scalar($_POST['feedback_id']) ? absint($_POST['feedback_id']) : 0;
        self::guard($action . '_' . $id);

        return $id;
    }

    private static function finish(bool $changed, string $audit, int $id, string $notice): never
    {
        if ($changed) {
            AdminActionSupport::audit($audit, 'feedback', $id);
        }
        self::back($changed ? $notice : 'nothing');
    }

    /** Back to the same view: filters and page come along with every button. */
    private static function back(string $notice): never
    {
        AdminActionSupport::redirect(array_filter([
            'page'           => self::PAGE_SLUG,
            'feedback_kind'  => self::kindFrom($_POST),
            'feedback_state' => self::stateOf(self::doneFrom($_POST)),
            'paged'          => isset($_POST['paged']) && is_scalar($_POST['paged']) ? max(1, absint($_POST['paged'])) : 1,
            'bcc_feedback'   => $notice,
        ]));
    }

    /** @param array<mixed> $from */
    private static function kindFrom(array $from): string
    {
        $kind = $from['feedback_kind'] ?? '';

        return is_string($kind) && isset(FeedbackKind::LABELS[$kind]) ? $kind : '';
    }

    /**
     * Not done is what staff see first.
     *
     * @param array<mixed> $from
     */
    private static function doneFrom(array $from): ?bool
    {
        return match ($from['feedback_state'] ?? 'open') {
            'all'   => null,
            'done'  => true,
            default => false,
        };
    }

    // ── page ────────────────────────────────────────────────────────────

    public static function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $kind       = self::kindFrom($_GET);
        $done       = self::doneFrom($_GET);
        $repository = new FeedbackRepository();

        echo '<div class="wrap bcc-admin-wrap bcc-trust-admin"><h1>Feedback</h1>';
        echo '<p class="bcc-page-lead">What members tell us from the feedback form. An entry is deleted '
            . esc_html((string) FeedbackRepository::KEEP_MONTHS) . ' months after it was sent, or with the member\'s account.</p>';
        self::renderNotice();

        try {
            $counts = $repository->countsPerPageAndKind();
            $table  = new FeedbackListTable($repository, $kind, $done);
            $table->prepare_items();
            self::renderFilters($counts, $kind, $done);
            $table->display();
            self::renderPages($counts);
        } catch (RepositoryReadFailure) {
            echo '<div class="notice notice-error"><p>The feedback could not be read. Please reload the page.</p></div>';
        }

        self::renderAddress();
        echo '</div>';
    }

    private static function renderNotice(): void
    {
        $code = $_GET['bcc_feedback'] ?? '';
        if (is_string($code) && isset(self::NOTICES[$code])) {
            [$text, $type] = self::NOTICES[$code];
            printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr($type), esc_html($text));
        }
    }

    /** @param list<object{page_kind: string, kind: string, total: numeric-string, open: numeric-string}> $counts */
    private static function renderFilters(array $counts, string $kind, ?bool $done): void
    {
        $total = [];
        $open  = [];
        foreach ($counts as $row) {
            foreach (['', $row->kind] as $for) {
                $total[$for] = ($total[$for] ?? 0) + (int) $row->total;
                $open[$for]  = ($open[$for] ?? 0) + (int) $row->open;
            }
        }
        $number = static fn (string $for, ?bool $state): int => match ($state) {
            null  => $total[$for] ?? 0,
            true  => ($total[$for] ?? 0) - ($open[$for] ?? 0),
            false => $open[$for] ?? 0,
        };

        $states = [];
        foreach (['Not done' => false, 'Done' => true, 'All' => null] as $label => $state) {
            $states[] = self::link($label, $number($kind, $state), $kind, $state, $state === $done);
        }
        $kinds = [self::link('Every kind', $number('', $done), '', $done, $kind === '')];
        foreach (FeedbackKind::LABELS as $value => $label) {
            $kinds[] = self::link($label, $number($value, $done), $value, $done, $kind === $value);
        }
        echo '<ul class="subsubsub"><li>' . implode(' |</li><li>', $states) . '</li></ul><br class="clear">'
            . '<ul class="subsubsub"><li>' . implode(' |</li><li>', $kinds) . '</li></ul>';
    }

    private static function link(string $label, int $count, string $kind, ?bool $done, bool $current): string
    {
        return sprintf(
            '<a href="%s"%s>%s <span class="count">(%d)</span></a>',
            esc_url(add_query_arg(
                array_filter(['page' => self::PAGE_SLUG, 'feedback_kind' => $kind, 'feedback_state' => self::stateOf($done)]),
                admin_url('admin.php')
            )),
            $current ? ' class="current" aria-current="page"' : '',
            esc_html($label),
            $count
        );
    }

    /**
     * Which pages come up, those with the most bad and ugly first.
     *
     * @param list<object{page_kind: string, kind: string, total: numeric-string, open: numeric-string}> $counts
     */
    private static function renderPages(array $counts): void
    {
        $pages = [];
        foreach ($counts as $row) {
            $pages[$row->page_kind][$row->kind] = (int) $row->total;
        }
        if ($pages === []) {
            return;
        }
        $weight = static fn (array $page): array => [($page['bad'] ?? 0) + ($page['ugly'] ?? 0), array_sum($page)];
        uasort($pages, static fn (array $a, array $b): int => $weight($b) <=> $weight($a));

        echo '<h2>By page</h2><p>Everything we still have, done or not. Pages with the most bad and ugly come first.</p>'
            . '<table class="widefat striped" style="max-width:720px"><thead><tr><th scope="col">Page</th>';
        foreach (FeedbackKind::LABELS as $label) {
            echo '<th scope="col">' . esc_html($label) . '</th>';
        }
        echo '<th scope="col">Total</th></tr></thead><tbody>';
        foreach (array_slice($pages, 0, self::MOST_PAGES, true) as $page => $numbers) {
            echo '<tr><th scope="row">' . esc_html(FeedbackContext::pageLabel((string) $page)) . '</th>';
            foreach (array_keys(FeedbackKind::LABELS) as $kind) {
                echo '<td>' . (int) ($numbers[$kind] ?? 0) . '</td>';
            }
            echo '<td>' . (int) array_sum($numbers) . '</td></tr>';
        }
        echo '</tbody></table>';
    }

    private static function renderAddress(): void
    {
        $address = FeedbackMailer::address();

        echo '<h2>Email to the team</h2><p>'
            . ($address === '' ? '<strong>No address is set, so no email is sent.</strong> ' : '')
            . 'Each message is also sent to this address, without the member\'s name. '
            . 'Leave the field empty to send nothing. Delete these emails at least once a year: our Privacy Policy says we do.</p>'
            . '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::DO_ADDRESS) . '">';
        wp_nonce_field(self::DO_ADDRESS);
        echo '<label for="bcc-feedback-address">Address</label> '
            . '<input type="email" id="bcc-feedback-address" name="feedback_address" class="regular-text" value="' . esc_attr($address) . '"> '
            . '<button type="submit" class="button button-primary">Save address</button></form>';
    }
}
