<?php
/**
 * The staff list of feedback, 20 to a page.
 *
 * What members typed is printed as plain text: escaped, no links.
 *
 * @package BCC\Trust\Core\Admin
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Admin;

use BCC\Trust\Core\Repositories\FeedbackRepository;
use BCC\Trust\Core\Services\HandleService;
use BCC\Trust\Core\Support\FeedbackContext;
use BCC\Trust\Core\Support\FeedbackKind;
use BCC\Trust\Onchain\Admin\AdminActionSupport;
use WP_List_Table;

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('WP_List_Table')) {
    require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * @phpstan-import-type FeedbackRow from FeedbackRepository
 */
final class FeedbackListTable extends WP_List_Table
{
    public const PER_PAGE = 20;

    public function __construct(
        private readonly FeedbackRepository $feedback,
        private readonly string $kind,
        private readonly ?bool $done
    ) {
        parent::__construct(['singular' => 'feedback', 'plural' => 'feedback', 'ajax' => false]);
    }

    /** @return array<string, string> */
    public function get_columns(): array
    {
        return [
            'sent'    => 'Sent (UTC)',
            'kind'    => 'Kind',
            'message' => 'Message',
            'page'    => 'Page',
            'member'  => 'Member',
            'device'  => 'Device',
            'mail'    => 'Email',
            'actions' => 'Actions',
        ];
    }

    public function prepare_items(): void
    {
        $total = $this->feedback->countForStaff($this->kind, $this->done);
        $this->set_pagination_args(['total_items' => $total, 'per_page' => self::PER_PAGE]);
        $this->items = $this->feedback->listForStaff($this->kind, $this->done, self::PER_PAGE, ($this->get_pagenum() - 1) * self::PER_PAGE);
        // One read for all members of this page, handles included.
        cache_users(array_values(array_unique(array_map(static fn (object $row): int => (int) $row->user_id, $this->items))));
        $this->_column_headers = [$this->get_columns(), [], []];
    }

    public function no_items(): void
    {
        echo 'No feedback here.';
    }

    /**
     * @param FeedbackRow $item
     * @param string      $column_name
     */
    public function column_default($item, $column_name): string
    {
        return match ($column_name) {
            'sent'    => esc_html(substr($item->sent_at, 0, 16)),
            'kind'    => esc_html(FeedbackKind::label($item->kind)),
            'message' => self::text($item->message)
                . ($item->follow_up === null ? '' : '<p><strong>Second answer</strong><br>' . self::text($item->follow_up) . '</p>'),
            'page'    => esc_html(FeedbackContext::pageLabel($item->page_kind))
                . ($item->page_path === null ? '' : '<br><code>' . esc_html($item->page_path) . '</code>'),
            'member'  => self::member($item),
            'device'  => self::device($item),
            'mail'    => $item->mailed_at === null ? 'Not sent' : 'Sent',
            'actions' => $this->actions($item),
            default   => '',
        };
    }

    private static function text(string $typed): string
    {
        return nl2br(esc_html($typed), false);
    }

    /** @param FeedbackRow $item */
    private static function member(object $item): string
    {
        $userId = (int) $item->user_id;
        $handle = get_user_meta($userId, HandleService::META_HANDLE, true);
        $runs   = match ($item->runs_validator_page) {
            null    => 'Validator page: unknown',
            '0'     => '',
            default => 'Runs a validator page',
        };

        return implode('<br>', array_filter([
            sprintf(
                '<a href="%s">%s</a>',
                esc_url(admin_url('admin.php?page=bcc-trust-moderation&user_id=' . $userId)),
                esc_html(is_string($handle) && $handle !== '' ? '@' . $handle : '#' . $userId)
            ),
            (int) $item->may_message === 1 ? 'You may message them about this' : '',
            $runs,
        ]));
    }

    /** @param FeedbackRow $item */
    private static function device(object $item): string
    {
        $window = $item->window_width !== null && $item->window_height !== null
            ? $item->window_width . ' × ' . $item->window_height
            : null;

        return implode('<br>', array_map('esc_html', [
            ucfirst($item->device ?? 'device unknown'),
            $item->browser === null ? 'Browser unknown' : trim(ucfirst($item->browser) . ' ' . $item->browser_version),
            $window === null ? 'Window unknown' : 'Window ' . $window,
            $item->theme === null ? 'Light or dark unknown' : ucfirst($item->theme) . ' mode',
            $item->site_version === null ? 'Site version unknown' : 'Site version ' . $item->site_version,
        ]));
    }

    /** @param FeedbackRow $item */
    private function actions(object $item): string
    {
        $id = (int) $item->id;

        return ($item->done_at === null
            ? $this->form(FeedbackPage::DO_DONE, $id, 'Done', 'button button-primary button-small')
            : $this->form(FeedbackPage::DO_REOPEN, $id, 'Open again', 'button button-small'))
            . $this->form(
                FeedbackPage::DO_DELETE,
                $id,
                'Delete',
                'button-link button-link-delete',
                'Delete this message for good? This can\'t be undone.'
            );
    }

    private function form(string $action, int $id, string $label, string $class, string $confirm = ''): string
    {
        return sprintf(
            '<form method="post" action="%s"%s>'
            . '<input type="hidden" name="action" value="%s"><input type="hidden" name="feedback_id" value="%d">'
            . '<input type="hidden" name="feedback_kind" value="%s"><input type="hidden" name="feedback_state" value="%s">'
            . '<input type="hidden" name="paged" value="%d">%s'
            . '<button type="submit" class="%s">%s</button></form>',
            esc_url(admin_url('admin-post.php')),
            $confirm === '' ? '' : ' onsubmit="return confirm(' . esc_attr(AdminActionSupport::confirmLiteral($confirm)) . ')"',
            esc_attr($action),
            $id,
            esc_attr($this->kind),
            esc_attr(FeedbackPage::stateOf($this->done)),
            $this->get_pagenum(),
            wp_nonce_field($action . '_' . $id, '_wpnonce', true, false),
            esc_attr($class),
            esc_html($label)
        );
    }
}
