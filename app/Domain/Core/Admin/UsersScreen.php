<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Admin;

use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Repositories\MemberBanRepository;
use BCC\Trust\Core\Repositories\UsersScreenRepository;
use BCC\Trust\Core\Security\WordPressSignInGate;
use BCC\Trust\Core\Services\HandleService;
use BCC\Trust\Core\Support\CardUrlMap;
use BCC\Trust\Core\Support\FrontendOrigin;
use WP_Error;
use WP_User;
use WP_User_Query;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * wp-admin › Users: one word per account, the handle instead of the internal
 * sign-in name, and only the two roles this site uses.
 *
 * ⚠ A column that is only hidden is still worked out for every row. PeepSo's
 * columns are therefore not hidden: its callbacks are taken off this screen
 * ({@see detachPeepSo()}), and what the rows need is read once for all of them.
 *
 * Nothing is stored. Without {@see register()} WordPress's and PeepSo's own
 * screens are back.
 */
final class UsersScreen
{
    private const FILTER = 'bcc_account';

    /** The mark on WordPress's list query, and what it is narrowed to. */
    private const QUERY_VAR = 'bcc_users_screen';

    private const COL_MEMBER  = 'bcc_member';
    private const COL_NAME    = 'bcc_name';
    private const COL_ACCOUNT = 'bcc_account';
    private const COL_SIGN_IN = 'bcc_last_sign_in';
    private const COL_JOINED  = 'bcc_joined';

    private const DATE = 'M j, Y';

    /** WordPress's own columns that go, and PeepSo's in case its callback has to stay. */
    private const COLUMNS_GONE = ['username', 'name', 'role', 'posts', 'peepso_role', 'peepso_storage'];

    /** The roles staff can give: the ordinary member and the administrator. */
    private const ROLES = ['subscriber', 'administrator'];

    /**
     * PeepSo's callbacks on this screen: class, hook, method, priority, and
     * whether its switch against automatic removal needs it.
     */
    private const PEEPSO = [
        ['PeepSoAdmin', 'views_users', 'filter_user_views', 100, false],
        ['PeepSoAdmin', 'restrict_manage_users', 'peepso_roles', 10, false],
        ['PeepSoAdmin', 'manage_users_columns', 'filter_user_list_columns', 10, true],
        ['PeepSoAdmin', 'manage_users_custom_column', 'filter_custom_user_column', 10, true],
        ['PeepSoAdmin', 'user_row_actions', 'filter_user_actions', 10, true],
        ['PeepSoActivityStream', 'manage_users_columns', 'filter_user_list_columns', 10, false],
        ['PeepSoActivityStream', 'manage_users_custom_column', 'filter_user_columns', 20, false],
        ['PeepSoVIP', 'manage_users_columns', 'filter_user_list_columns', 10, false],
        ['PeepSoVIP', 'manage_users_custom_column', 'filter_custom_user_column', 10, false],
    ];

    /** @var array<string, int>|null|false false = not read yet */
    private static array|null|false $counts = false;

    /**
     * What was read for the rows on the screen.
     *
     * @var array{states: array<int, array{suspended: bool, last_login: string|null}>|null, banned: array<int, int>|null}|null
     */
    private static ?array $rows = null;

    public static function register(): void
    {
        add_action('load-users.php', [self::class, 'onList']);
        add_action('load-user-new.php', [self::class, 'onForm']);
        add_action('load-user-edit.php', [self::class, 'onForm']);
    }

    public static function onList(): void
    {
        self::detachPeepSo();

        add_filter('manage_users_columns', [self::class, 'columns'], PHP_INT_MAX);
        add_filter('manage_users_sortable_columns', [self::class, 'sortable'], PHP_INT_MAX);
        add_filter('list_table_primary_column', [self::class, 'primary'], 10, 2);
        add_filter('manage_users_custom_column', [self::class, 'cell'], 10, 3);
        add_filter('user_row_actions', [self::class, 'actions'], PHP_INT_MAX, 2);
        add_filter('bulk_actions-users', [self::class, 'bulkActions'], PHP_INT_MAX);
        add_filter('views_users', [self::class, 'links'], PHP_INT_MAX);
        add_filter('pre_count_users', [self::class, 'countUsers']);
        add_filter('users_list_table_query_args', [self::class, 'queryArgs']);
        add_action('pre_user_query', [self::class, 'narrow']);
        add_filter('user_has_cap', [self::class, 'withoutRoleChange']);
        add_action('restrict_manage_users', [self::class, 'beforeRows']);
        add_action('admin_print_footer_scripts', [self::class, 'searchHint']);
    }

    public static function onForm(): void
    {
        add_filter('editable_roles', [self::class, 'roles'], PHP_INT_MAX);
        add_action('user_profile_update_errors', [self::class, 'refuseNoRole'], 10, 1);
    }

    // ── What goes ───────────────────────────────────────────────────────

    /**
     * Take PeepSo's callbacks off this screen, so that their work doesn't run.
     *
     * Its handler for the links on its own dashboard stays, and so does its
     * switch against automatic removal where that removal is on.
     */
    private static function detachPeepSo(): void
    {
        $removal = self::peepSoOption('remove_inactive_users') === 1;
        foreach (self::PEEPSO as [$class, $hook, $method, $priority, $neededForSwitch]) {
            // Without autoload: a class nobody has used has hooked nothing.
            if (($removal && $neededForSwitch) || !class_exists($class, false)) {
                continue;
            }
            $instance = [$class, 'get_instance'];
            if (is_callable($instance)) {
                remove_filter($hook, [$instance(), $method], $priority);
            }
        }
    }

    private static function peepSoOption(string $name): int
    {
        return class_exists('\PeepSo', false) ? (int) \PeepSo::get_option($name, 0) : 0;
    }

    /**
     * This hook fires right before the rows, and after everything else on the
     * page that shows a picture.
     *
     * WordPress loads a picture for every row, also when no column shows it,
     * and PeepSo loads its account for each.
     *
     * For WordPress's link "Send password reset", PeepSo looks something up in
     * every row. Its answer counts for nothing here: only the site itself
     * starts a reset ({@see WordPressSignInGate::allowPasswordReset()}).
     *
     * The place is inside WordPress's form, for the search and for a typed page
     * number. That form keeps only the role, so ours is added to it.
     *
     * @param string $which 'top' or 'bottom': the hook fires above and below the rows
     */
    public static function beforeRows(string $which): void
    {
        $kind = self::kind();
        if ($which === 'top' && $kind !== null) {
            echo '<input type="hidden" name="' . esc_attr(self::FILTER) . '" value="' . esc_attr($kind) . '" />';
        }

        add_filter('pre_option_show_avatars', static fn (): string => '0');
        remove_filter('allow_password_reset', ['PeepSoBruteForce', 'allow_password_reset'], 10);
    }

    /**
     * "Send password reset" for several accounts goes: it sent nothing, by the
     * same rule.
     *
     * @param array<string, mixed> $actions
     * @return array<string, mixed>
     */
    public static function bulkActions(array $actions): array
    {
        unset($actions['resetpassword']);

        return $actions;
    }

    /**
     * No "Change role to…" on the list, and a request sent by hand is refused.
     *
     * @param array<string, bool> $capabilities
     * @return array<string, bool>
     */
    public static function withoutRoleChange(array $capabilities): array
    {
        $capabilities['promote_users'] = false;

        return $capabilities;
    }

    // ── The list ────────────────────────────────────────────────────────

    /**
     * @param array<string, string> $columns
     * @return array<string, string>
     */
    public static function columns(array $columns): array
    {
        $ours = [
            'cb'              => $columns['cb'] ?? '',
            self::COL_MEMBER  => 'Member',
            self::COL_NAME    => 'Name',
            'email'           => 'Email',
            self::COL_ACCOUNT => 'Account',
            self::COL_SIGN_IN => 'Last sign-in',
            self::COL_JOINED  => 'Joined',
        ];

        // Whatever another plugin adds stays, behind ours.
        return $ours + array_diff_key($columns, array_flip(self::COLUMNS_GONE));
    }

    /**
     * @param array<string, mixed> $columns
     * @return array<string, mixed>
     */
    public static function sortable(array $columns): array
    {
        unset($columns['username']);

        return $columns + [
            self::COL_NAME   => ['display_name', false],
            self::COL_JOINED => ['registered', true],
        ];
    }

    public static function primary(string $column, string $screen): string
    {
        return $screen === 'users' ? self::COL_MEMBER : $column;
    }

    /**
     * @param mixed $value  what another plugin put there
     * @param mixed $userId
     * @return mixed
     */
    public static function cell($value, string $column, $userId)
    {
        $user = get_userdata((int) $userId);
        if (!$user instanceof WP_User) {
            return $value;
        }

        return match ($column) {
            self::COL_MEMBER  => self::memberCell($user),
            self::COL_NAME    => esc_html($user->display_name),
            self::COL_ACCOUNT => self::accountCell($user),
            self::COL_SIGN_IN => esc_html(self::lastSignIn($user->ID)),
            self::COL_JOINED  => esc_html(self::date($user->user_registered)),
            default           => $value,
        };
    }

    private static function memberCell(WP_User $user): string
    {
        $handle = self::handle($user);
        $words  = preg_split('/\s+/u', trim($user->display_name), 3, PREG_SPLIT_NO_EMPTY) ?: [$handle];
        $first  = implode('', array_map(static fn (string $word): string => mb_strtoupper(mb_substr($word, 0, 1)), array_slice($words, 0, 2)));
        $circle = '<span aria-hidden="true" style="float:left;width:32px;height:32px;margin-right:10px;border-radius:50%;'
            . 'background:var(--bcc-accent,#1f5f9e);color:#fff;font-weight:600;line-height:32px;text-align:center;">' . esc_html($first) . '</span>';

        if ($handle === '') {
            return $circle . '<strong>No handle</strong><br /><small>Sign-in name: ' . esc_html($user->user_login) . '</small>';
        }

        return $circle . '<strong><a href="' . esc_url(get_edit_user_link($user->ID)) . '">@' . esc_html($handle) . '</a></strong><br />';
    }

    private static function accountCell(WP_User $user): string
    {
        if (in_array($user->ID, [self::peepSoOption('archive_uid'), self::peepSoOption('anon_id')], true)) {
            return AdminUiCompat::badge('System account', AdminUiCompat::MUTED);
        }

        $rows = self::rows($user->ID);

        return AccountStanding::html(
            $user->has_cap('manage_options'),
            $rows['banned'] === null ? null : isset($rows['banned'][$user->ID]),
            $rows['states'] === null ? null : ($rows['states'][$user->ID]['suspended'] ?? false),
            AccountStanding::isWaitingForEmail($user->ID)
        );
    }

    private static function lastSignIn(int $userId): string
    {
        $states = self::rows($userId)['states'];
        if ($states === null) {
            return 'Could not be read';
        }
        $at = $states[$userId]['last_login'] ?? null;

        return $at === null ? 'Not recorded' : self::date($at);
    }

    /** A time stored in UTC, as a date where this site is. */
    private static function date(string $utc): string
    {
        $time = strtotime($utc . ' UTC');

        return $time === false || $time <= 0 ? 'Not recorded' : (string) wp_date(self::DATE, $time);
    }

    private static function handle(WP_User $user): string
    {
        return (string) get_user_meta($user->ID, HandleService::META_HANDLE, true);
    }

    /**
     * Two reads for the whole page, at its first row.
     *
     * @return array{states: array<int, array{suspended: bool, last_login: string|null}>|null, banned: array<int, int>|null}
     */
    private static function rows(int $userId): array
    {
        if (self::$rows === null) {
            $table = $GLOBALS['wp_list_table'] ?? null;
            $ids   = is_object($table) && is_array($table->items ?? null) ? array_map('intval', array_keys($table->items)) : [];
            $ids[] = $userId;
            try {
                $banned = array_flip((new MemberBanRepository())->bannedAmong($ids));
            } catch (RepositoryException) {
                $banned = null; // logged there
            }
            self::$rows = ['states' => UsersScreenRepository::states($ids), 'banned' => $banned];
        }

        return self::$rows;
    }

    /**
     * @param array<string, string> $actions
     * @return array<string, string>
     */
    public static function actions(array $actions, WP_User $user): array
    {
        // "View" is a WordPress page this site doesn't have, "profile" PeepSo's.
        unset($actions['view'], $actions['profile']);

        $ours = [];
        if (isset($actions['edit'])) {
            $ours['edit'] = $actions['edit'];
        }
        if (current_user_can('manage_options')) {
            $url = admin_url('admin.php?page=bcc-trust-moderation&user_id=' . $user->ID);
            $ours['bcc_moderate'] = '<a href="' . esc_url($url) . '">Moderate</a>';
        }
        $handle = self::handle($user);
        $origin = FrontendOrigin::canonical();
        if ($handle !== '' && $origin !== null) {
            $url = $origin . CardUrlMap::frontendUrl('member', rawurlencode($handle));
            $ours['bcc_view'] = '<a href="' . esc_url($url) . '">View on the site</a>';
        }

        $delete = array_intersect_key($actions, ['delete' => '']);

        return $ours + array_diff_key($actions, $delete) + $delete;
    }

    // ── The links above the list, and the search ────────────────────────

    /** @return array<string, int>|null */
    private static function counts(): ?array
    {
        if (self::$counts === false) {
            self::$counts = UsersScreenRepository::counts();
        }

        return self::$counts;
    }

    /**
     * WordPress goes through every account's roles for its own links. Ours
     * need one count, and it knows the total.
     *
     * @param mixed $result
     * @return mixed
     */
    public static function countUsers($result)
    {
        $counts = self::counts();

        return $result !== null || $counts === null ? $result : [
            'total_users' => $counts['all'],
            'avail_roles' => ['administrator' => $counts[UsersScreenRepository::ADMINISTRATORS]],
        ];
    }

    /**
     * @param array<string, string> $views
     * @return array<string, string>
     */
    public static function links(array $views): array
    {
        $current = self::kind() ?? (self::request('role') === 'administrator' ? UsersScreenRepository::ADMINISTRATORS : 'all');
        $counts  = self::counts();

        $links = [];
        foreach ([
            'all'                                 => ['All', 'users.php'],
            UsersScreenRepository::ADMINISTRATORS => ['Administrators', 'users.php?role=administrator'],
            UsersScreenRepository::WAITING        => ['Waiting for email', 'users.php?' . self::FILTER . '=' . UsersScreenRepository::WAITING],
            UsersScreenRepository::SUSPENDED      => ['Suspended', 'users.php?' . self::FILTER . '=' . UsersScreenRepository::SUSPENDED],
            UsersScreenRepository::BANNED         => ['Banned', 'users.php?' . self::FILTER . '=' . UsersScreenRepository::BANNED],
        ] as $kind => [$label, $url]) {
            $links[$kind] = '<a href="' . esc_url(admin_url($url)) . '"' . ($kind === $current ? ' class="current" aria-current="page"' : '') . '>' . esc_html($label)
                . ($counts === null ? '' : ' <span class="count">(' . number_format_i18n($counts[$kind]) . ')</span>') . '</a>';
        }

        return $links + array_diff_key($views, ['all' => '', 'none' => ''], wp_roles()->role_names);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public static function queryArgs(array $args): array
    {
        $term = ltrim(trim((string) ($args['search'] ?? ''), '* '), '@');
        $kind = self::kind();
        if ($term === '' && $kind === null) {
            return $args;
        }

        // WordPress's own search doesn't know the handle.
        $args['search']        = '';
        $args[self::QUERY_VAR] = ['term' => $term, 'kind' => $kind];
        // WordPress remembers a list until an account changes. A suspension and
        // a ban are not part of the account.
        $args['cache_results'] = false;

        return $args;
    }

    /** Narrow the list, and no other query on this page. */
    public static function narrow(WP_User_Query $query): void
    {
        $wanted = $query->get(self::QUERY_VAR);
        if (!is_array($wanted)) {
            return;
        }
        $query->set(self::QUERY_VAR, null); // this action can fire again on the same query

        if (is_string($wanted['kind'] ?? null)) {
            $query->query_where .= ' AND ' . UsersScreenRepository::kindSql($wanted['kind']);
        }
        if (is_string($wanted['term'] ?? null) && $wanted['term'] !== '') {
            $query->query_where .= ' AND ' . UsersScreenRepository::searchSql($wanted['term']);
        }
    }

    private static function kind(): ?string
    {
        $kind = self::request(self::FILTER);

        return in_array($kind, UsersScreenRepository::KINDS, true) ? $kind : null;
    }

    private static function request(string $name): string
    {
        return is_string($_GET[$name] ?? null) ? sanitize_key($_GET[$name]) : '';
    }

    public static function searchHint(): void
    {
        echo '<script>(function(){var s=document.getElementById("user-search-input");if(s){s.placeholder="Handle, name or email";}})();</script>';
    }

    // ── A member's own page, and "Add User" ─────────────────────────────

    /**
     * The two roles this site uses. Whoever has another one keeps it in their
     * own list: without it WordPress would preselect "No role", and Save would
     * take their role away.
     *
     * @param array<string, array<string, mixed>> $roles
     * @return array<string, array<string, mixed>>
     */
    public static function roles(array $roles): array
    {
        $id   = $_REQUEST['user_id'] ?? 0;
        $user = is_numeric($id) && (int) $id > 0 ? get_userdata((int) $id) : false;
        $keep = array_flip([...self::ROLES, ...($user instanceof WP_User ? $user->roles : [])]);

        $roles = array_intersect_key($roles, $keep);
        if (isset($roles['subscriber'])) {
            $roles['subscriber']['name'] = 'Subscriber (normal member)';
        }

        return $roles;
    }

    /** WordPress always offers "No role for this site"; such a member can't edit their own articles. */
    public static function refuseNoRole(WP_Error $errors): void
    {
        // Cleaned and compared as WordPress does, so spaces are no role either.
        if (isset($_POST['role']) && empty(sanitize_text_field($_POST['role'])) && current_user_can('promote_users')) {
            $errors->add('bcc_no_role', "Choose a role. Without one, this member can't edit their own articles.");
        }
    }
}
