<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Admin;

use BCC\Core\Repositories\PeepSoGroupPrivacy;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Core\Repositories\PostMetaRepository;
use BCC\Trust\Core\Services\HandleService;
use BCC\Trust\Core\Support\CardUrlMap;
use BCC\Trust\Core\Support\FrontendOrigin;
use BCC\Trust\Core\ValueObjects\PeepSoPrivacy;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\GatedGroupRepository;
use BCC\Trust\Onchain\Repositories\HallRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * BCC Moderation › Moderation › Communities: every community, by its kind.
 *
 * It shows and links; nothing can be changed here. Secret, unpublished and
 * archived communities are in it, so it is drawn only by
 * bcc_trust_render_moderation(), which asks for `manage_options` first.
 *
 * What could not be read says so. An empty cell or an empty list always means
 * that nothing is there.
 */
final class CommunitiesTab
{
    private const PER_PAGE = 30;

    private const UNCLEAR = 'unclear';

    /**
     * The links above the list: label, the kinds it holds, and whether it is
     * there also while nothing has that kind.
     */
    private const LINKS = [
        'hall'                                  => ['Halls', ['hall'], true],
        'holders'                               => ['NFT holders', ['holders'], true],
        'delegators'                            => ['Validator stakers', ['delegators'], true],
        PeepSoGroupRepository::COMMUNITY_MEMBER => ['Member communities', [PeepSoGroupRepository::COMMUNITY_MEMBER], true],
        'system'                                => ['System', ['system'], false],
        self::UNCLEAR                           => ['Kind unclear', [PeepSoGroupRepository::COMMUNITY_TWO_KINDS, PeepSoGroupRepository::COMMUNITY_UNKNOWN_KIND], true],
    ];

    public static function render(): void
    {
        $kind   = self::request('kind');
        $kind   = isset(self::LINKS[$kind]) ? $kind : 'all';
        $search = trim(self::request('s'));
        $page   = max(1, (int) self::request('paged'));

        $kinds  = self::LINKS[$kind][1] ?? [];
        $counts = PeepSoGroupRepository::communityCountsOrUnknown($search);
        $rows   = PeepSoGroupRepository::listCommunitiesOrUnknown($kinds, ($page - 1) * self::PER_PAGE, self::PER_PAGE, $search);

        echo self::links($kind, $search, $counts);
        self::renderSearch($kind, $search);

        if ($rows === null || $counts === null) {
            echo '<div class="notice notice-error inline" style="clear:both;"><p>This list could not be read. Please try again.</p></div>';
            return;
        }

        self::renderTable($rows);

        $total = $kinds === [] ? array_sum($counts) : array_sum(array_intersect_key($counts, array_flip($kinds)));
        $pages = (int) ceil($total / self::PER_PAGE);
        if ($pages > 1) {
            echo '<div class="tablenav bottom"><div class="tablenav-pages">' . paginate_links([
                'base'    => add_query_arg('paged', '%#%', self::url($kind, $search)),
                'format'  => '',
                'total'   => $pages,
                'current' => $page,
            ]) . '</div></div>';
        }
    }

    private static function request(string $name): string
    {
        return is_string($_GET[$name] ?? null) ? sanitize_text_field(wp_unslash($_GET[$name])) : '';
    }

    private static function url(string $kind, string $search): string
    {
        return admin_url('admin.php?page=bcc-trust-moderation&tab=communities')
            . ($kind === 'all' ? '' : '&kind=' . $kind)
            . ($search === '' ? '' : '&s=' . rawurlencode($search));
    }

    /** @param array<string, int>|null $counts */
    private static function links(string $current, string $search, ?array $counts): string
    {
        $links = ['all' => [
            'label'  => 'All',
            'url'    => self::url('all', $search),
            'count'  => $counts === null ? null : array_sum($counts),
            'always' => true,
        ]];
        foreach (self::LINKS as $kind => [$label, $kinds, $always]) {
            $links[$kind] = [
                'label'  => $label,
                'url'    => self::url($kind, $search),
                'count'  => $counts === null ? null : array_sum(array_intersect_key($counts, array_flip($kinds))),
                'always' => $always,
            ];
        }

        return KindLinks::html($links, $current);
    }

    private static function renderSearch(string $kind, string $search): void
    {
        ?>
        <form method="get" style="text-align:right;margin:0 0 8px;">
            <input type="hidden" name="page" value="bcc-trust-moderation">
            <input type="hidden" name="tab" value="communities">
            <?php if ($kind !== 'all'): ?>
                <input type="hidden" name="kind" value="<?php echo esc_attr($kind); ?>">
            <?php endif; ?>
            <input type="search" name="s" value="<?php echo esc_attr($search); ?>" placeholder="Name" aria-label="Name">
            <input type="submit" class="button" value="Search">
        </form>
        <?php
    }

    /** @param list<object{id: numeric-string, post_name: string, post_title: string, post_status: string, kind: string, member_count: numeric-string}> $rows */
    private static function renderTable(array $rows): void
    {
        $ids     = array_map(static fn (object $row): int => (int) $row->id, $rows);
        $chains  = self::chains($ids);
        $privacy = PeepSoGroupPrivacy::privacyForGroups($ids);
        $owners  = PeepSoGroupRepository::ownersOrUnknown($ids);
        // The owners' accounts in one go, before the first row asks for one.
        cache_users(array_values(array_filter(array_column($owners ?? [], 'owner_id'))));
        ?>
        <table class="wp-list-table widefat striped" style="clear:both;">
            <thead>
                <tr><?php foreach (['Community', 'Kind', 'Chain', 'Owner', 'Members', 'Status'] as $column): ?><th scope="col"><?php echo esc_html($column); ?></th><?php endforeach; ?></tr>
            </thead>
            <tbody>
                <?php if ($rows === []): ?>
                    <tr><td colspan="6">No communities found.</td></tr>
                <?php endif; ?>
                <?php foreach ($rows as $row): ?>
                    <?php $id = (int) $row->id; ?>
                    <tr>
                        <td><?php echo self::nameCell($row, PeepSoPrivacy::fromStoredValue($privacy[$id] ?? null) === PeepSoPrivacy::Secret); ?></td>
                        <td><?php echo self::kindBadge($row->kind); ?></td>
                        <td><?php echo $chains === null ? self::unread() : esc_html($chains[$id] ?? '—'); ?></td>
                        <td><?php echo $owners === null ? self::unread() : self::ownerCell($owners[$id]['owner_id'] ?? null, $row->kind); ?></td>
                        <td><?php echo esc_html(number_format_i18n((int) $row->member_count)); ?></td>
                        <td><?php echo self::statusBadge($row->post_status, $row->kind); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    /** @param object{post_name: string, post_title: string, post_status: string, kind: string} $row */
    private static function nameCell(object $row, bool $secret): string
    {
        $html = '<strong>' . esc_html($row->post_title !== '' ? $row->post_title : '(No title)') . '</strong><br><small>/' . esc_html($row->post_name) . '</small>';

        $origin = FrontendOrigin::canonical();
        $links  = [];
        if ($origin !== null && $row->post_status === 'publish') {
            // The site has no page for a kind it can't decide, and shows a
            // secret community to its members only.
            if (!$secret && $row->kind !== PeepSoGroupRepository::COMMUNITY_TWO_KINDS) {
                $links[] = '<a href="' . esc_url($origin . CardUrlMap::groupUrl($row->kind, $row->post_name)) . '">View on the site</a>';
            }
            if ($row->kind === 'hall') {
                $links[] = '<a href="' . esc_url($origin . '/admin/halls?q=' . rawurlencode($row->post_title)) . '">Edit Hall</a>';
            }
        }
        if ($links !== []) {
            $html .= '<br>' . implode(' | ', $links);
        }

        return $html . match ($row->kind) {
            PeepSoGroupRepository::COMMUNITY_TWO_KINDS    => '<br><small>Two different kinds are stored.</small>',
            PeepSoGroupRepository::COMMUNITY_UNKNOWN_KIND => '<br><small>The stored kind is not known.</small>',
            default                                       => '',
        };
    }

    private static function kindBadge(string $kind): string
    {
        return match ($kind) {
            'hall'                                  => AdminUiCompat::badge('Hall', AdminUiCompat::INFO),
            'holders'                               => AdminUiCompat::badge('NFT holders', AdminUiCompat::WARN),
            'delegators'                            => AdminUiCompat::badge('Validator stakers', AdminUiCompat::OK),
            'system'                                => AdminUiCompat::badge('System'),
            PeepSoGroupRepository::COMMUNITY_MEMBER => AdminUiCompat::badge('Member community'),
            default                                 => AdminUiCompat::badge('Kind unclear', AdminUiCompat::BAD),
        };
    }

    /** BCC's own accounts own the Halls and most holder communities. */
    private static function ownerCell(?int $ownerId, string $kind): string
    {
        if ($ownerId === null) {
            return AdminUiCompat::badge('No owner', AdminUiCompat::BAD);
        }
        $handle = (string) get_user_meta($ownerId, HandleService::META_HANDLE, true);
        $name   = match (true) {
            $kind !== PeepSoGroupRepository::COMMUNITY_MEMBER && user_can($ownerId, 'manage_options') => 'BCC',
            $handle !== '' => '@' . $handle,
            default        => 'No handle',
        };

        return '<a href="' . esc_url(admin_url('admin.php?page=bcc-trust-moderation&user_id=' . $ownerId)) . '">' . esc_html($name) . '</a>';
    }

    /** Only a Hall can be archived; its status is WordPress's "private". */
    private static function statusBadge(string $status, string $kind): string
    {
        return match (true) {
            $status === 'publish'                                          => AdminUiCompat::badge('Published', AdminUiCompat::OK),
            $status === HallRepository::STATUS_ARCHIVED && $kind === 'hall' => AdminUiCompat::badge('Archived'),
            default                                                        => AdminUiCompat::badge('Unpublished', AdminUiCompat::WARN),
        };
    }

    private static function unread(): string
    {
        return AdminUiCompat::badge('Could not be read', AdminUiCompat::WARN);
    }

    /**
     * The chain each community belongs to, by name; none for a community
     * without one.
     *
     * @param list<int> $ids
     * @return array<int, string>|null null = could not be read
     */
    private static function chains(array $ids): ?array
    {
        $keys   = [HallRepository::META_CHAIN_TAG, GatedGroupRepository::META_CHAIN_ID];
        $stored = PostMetaRepository::valuesOrUnknown($ids, $keys);
        if ($stored === null) {
            return null;
        }
        $chainIds = array_filter(array_map(
            static fn (array $values): array => array_unique(array_filter(array_map('intval', array_merge(...array_values($values))))),
            $stored
        ));

        $names = [];
        foreach ($chainIds === [] ? [] : ChainRepository::getAll() as $chain) {
            $names[(int) $chain->id] = (string) $chain->name;
        }

        return array_map(
            static fn (array $ofOne): string => implode(', ', array_map(static fn (int $chainId): string => $names[$chainId] ?? '#' . $chainId, $ofOne)),
            $chainIds
        );
    }
}
