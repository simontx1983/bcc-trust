<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Admin\UsersScreen;
use BCC\Trust\Core\Support\FrontendOrigin;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** wp-admin › Users: what staff see, what no longer runs, and which roles can be given. */
#[CoversClass(UsersScreen::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class UsersScreenTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/users-screen-stubs.php';
        \UsersScreenWorld::$users = [
            1 => new \WP_User(1, 'boss', 'The Boss', '2026-04-02 03:00:00', ['administrator']),
            2 => new \WP_User(2, 'u_sam-rivets', 'Sam Rivets'),
            3 => new \WP_User(3, 'u_old', "<b>Ola</b> O'Neil Third", '2026-04-02 03:00:00', ['editor']),
        ];
        \UsersScreenWorld::$meta = [
            1 => ['bcc_handle' => 'boss'],
            2 => ['bcc_handle' => 'sam-rivets', '_bcc_email_verified' => '1'],
        ];
        $GLOBALS['wp_list_table'] = (object) ['items' => \UsersScreenWorld::$users];
    }

    // ── What no longer runs ─────────────────────────────────────────────

    /** @return list<string> PeepSo's callbacks that are still hooked */
    private static function peepSoLeft(): array
    {
        $left = [];
        foreach (\UsersScreenWorld::$hooks as $hook => $hooked) {
            foreach ($hooked as [$callback]) {
                if (is_array($callback) && is_object($callback[0])) {
                    $left[] = $hook . ' ' . $callback[0]::class . '::' . $callback[1];
                }
            }
        }
        sort($left);

        return $left;
    }

    private static function peepSoIsLoaded(): void
    {
        \PeepSoAdmin::get_instance();
        \PeepSoActivityStream::get_instance();
        \PeepSoVIP::get_instance();
        self::assertCount(10, self::peepSoLeft(), 'control: PeepSo hooked all of them');
    }

    public function testPeepSosWorkIsTakenOffTheUsersScreen(): void
    {
        self::peepSoIsLoaded();
        UsersScreen::register();
        self::assertCount(10, self::peepSoLeft(), 'every other screen keeps them');

        UsersScreen::onList();

        self::assertSame(['current_screen PeepSoAdmin::update_user_roles'], self::peepSoLeft(), "PeepSo's own dashboard uses this one");
    }

    public function testTheSwitchAgainstAutomaticRemovalStaysWhereRemovalIsOn(): void
    {
        self::peepSoIsLoaded();
        \UsersScreenWorld::$peepso['remove_inactive_users'] = 1;

        UsersScreen::onList();

        self::assertSame([
            'current_screen PeepSoAdmin::update_user_roles',
            'manage_users_columns PeepSoAdmin::filter_user_list_columns',
            'manage_users_custom_column PeepSoAdmin::filter_custom_user_column',
            'user_row_actions PeepSoAdmin::filter_user_actions',
        ], self::peepSoLeft());
        $columns = UsersScreen::columns(['cb' => 'x', 'username' => 'U', 'role' => 'R', 'peepso_role' => 'P', 'peepso_protect' => 'Auto-delete', 'peepso_storage' => 'S']);
        self::assertSame('Auto-delete', $columns['peepso_protect']);
        self::assertArrayNotHasKey('peepso_role', $columns);
        self::assertArrayNotHasKey('peepso_storage', $columns);
    }

    public function testNoPictureIsLoadedForTheRows(): void
    {
        self::assertArrayNotHasKey('pre_option_show_avatars', \UsersScreenWorld::$hooks);
        UsersScreen::beforeRows('top');
        self::assertSame('0', (\UsersScreenWorld::$hooks['pre_option_show_avatars'][0][0])());
    }

    public function testPeepSosResetCheckRunsForNoRow(): void
    {
        $check = ['PeepSoBruteForce', 'allow_password_reset'];
        add_filter('allow_password_reset', $check, 10, 2);

        UsersScreen::onList();
        self::assertSame([[$check, 10]], \UsersScreenWorld::$hooks['allow_password_reset'], 'only the rows go without it');

        UsersScreen::beforeRows('top');
        self::assertSame([], \UsersScreenWorld::$hooks['allow_password_reset']);
        self::assertSame([[[UsersScreen::class, 'bulkActions'], PHP_INT_MAX]], \UsersScreenWorld::$hooks['bulk_actions-users']);
        self::assertSame(['delete' => 'Delete'], UsersScreen::bulkActions(['delete' => 'Delete', 'resetpassword' => 'Send password reset']));
    }

    /** @return array<string, array{array<string, mixed>, string}> address, what is added to WordPress's form */
    public static function listForms(): array
    {
        $field = static fn (string $kind): string => '<input type="hidden" name="bcc_account" value="' . $kind . '" />';

        return [
            'waiting for email'   => [['bcc_account' => 'waiting'], $field('waiting')],
            'suspended'           => [['bcc_account' => 'suspended', 's' => 'sam'], $field('suspended')],
            'banned'              => [['bcc_account' => 'banned'], $field('banned')],
            'every account'       => [[], ''],
            'a role'              => [['role' => 'administrator'], ''],
            'a kind nobody knows' => [['bcc_account' => 'others'], ''],
            'a list'              => [['bcc_account' => ['banned']], ''],
        ];
    }

    /**
     * A search or a typed page number stays inside the list it was made in.
     *
     * @param array<string, mixed> $get
     */
    #[DataProvider('listForms')]
    public function testTheFormKeepsTheKind(array $get, string $added): void
    {
        $_GET = $get;
        ob_start();
        UsersScreen::beforeRows('top');
        $top = ob_get_clean();
        ob_start();
        UsersScreen::beforeRows('bottom');

        self::assertSame([$added, ''], [$top, ob_get_clean()], 'once, above the rows');
    }

    public function testTheListCannotChangeRoles(): void
    {
        self::assertSame(
            ['edit_users' => true, 'promote_users' => false, 'manage_options' => true],
            UsersScreen::withoutRoleChange(['edit_users' => true, 'promote_users' => true, 'manage_options' => true])
        );
    }

    // ── The list ────────────────────────────────────────────────────────

    public function testTheColumns(): void
    {
        $columns = UsersScreen::columns(['cb' => '<input>', 'username' => 'Username', 'name' => 'Name', 'email' => 'Email', 'role' => 'Role', 'posts' => 'Posts', 'other' => 'Another plugin']);

        self::assertSame(['<input>', 'Member', 'Name', 'Email', 'Account', 'Last sign-in', 'Joined', 'Another plugin'], array_values($columns));
        self::assertSame('bcc_member', UsersScreen::primary('username', 'users'));
        self::assertSame('title', UsersScreen::primary('title', 'edit-post'));
        self::assertSame(['email', 'bcc_name', 'bcc_joined'], array_keys(UsersScreen::sortable(['username' => ['login'], 'email' => ['email']])));
    }

    public function testTheMemberCell(): void
    {
        $sam = UsersScreen::cell('', 'bcc_member', 2);
        self::assertStringContainsString('user_id=2">@sam-rivets</a>', $sam);
        self::assertStringContainsString('>SR</span>', $sam);
        self::assertStringNotContainsString('u_sam', $sam, 'the internal name is not shown');

        \UsersScreenWorld::$meta[2]['bcc_handle'] = 'a"<b>';
        self::assertStringContainsString('>@a&quot;&lt;b&gt;</a>', UsersScreen::cell('', 'bcc_member', 2));

        $old = UsersScreen::cell('', 'bcc_member', 3);
        self::assertStringContainsString('No handle', $old);
        self::assertStringContainsString('Sign-in name: u_old', $old);
        self::assertStringContainsString('>&lt;O</span>', $old);
        self::assertSame('&lt;b&gt;Ola&lt;/b&gt; O&#039;Neil Third', UsersScreen::cell('', 'bcc_name', 3));

        self::assertSame('theirs', UsersScreen::cell('theirs', 'other', 2), "another plugin's column");
        self::assertSame('theirs', UsersScreen::cell('theirs', 'bcc_name', 99), 'an account that is gone');
    }

    /** @return array<string, array{int, array<string, mixed>, string}> user, world, the words */
    public static function accounts(): array
    {
        $states = [2 => ['suspended' => true, 'last_login' => null]];

        return [
            'a member'                    => [2, [], '[Member]'],
            'an administrator'            => [1, [], '[Administrator]'],
            'suspended'                   => [2, ['states' => $states], '[Suspended]'],
            'banned'                      => [2, ['banned' => [2]], '[Banned]'],
            'both'                        => [2, ['banned' => [2], 'states' => $states], '[Banned] [Suspended]'],
            'somebody else is banned'     => [2, ['banned' => [3]], '[Member]'],
            'bans could not be read'      => [2, ['banned' => null], '[Could not be read]'],
            'states could not be read'    => [2, ['states' => null], '[Could not be read]'],
            'waiting for email'           => [3, ['meta' => [3 => ['_bcc_email_verified' => '0']]], '[Waiting for email]'],
            "PeepSo's archive account"    => [3, ['peepso' => ['archive_uid' => 3]], '[System account]'],
            "PeepSo's anonymous account"  => [3, ['peepso' => ['anon_id' => 3]], '[System account]'],
        ];
    }

    /** @param array<string, mixed> $world */
    #[DataProvider('accounts')]
    public function testTheAccountCell(int $userId, array $world, string $words): void
    {
        foreach ($world as $name => $value) {
            \UsersScreenWorld::$$name = $value;
        }

        self::assertSame($words, UsersScreen::cell('', 'bcc_account', $userId));
    }

    public function testTheLastSignInIsShownWhereThisSiteIs(): void
    {
        \UsersScreenWorld::$states = [
            1 => ['suspended' => false, 'last_login' => '2026-12-25 02:00:00'],
            2 => ['suspended' => false, 'last_login' => null],
        ];

        self::assertSame('Dec 24, 2026', UsersScreen::cell('', 'bcc_last_sign_in', 1));
        self::assertSame('Not recorded', UsersScreen::cell('', 'bcc_last_sign_in', 2));
        self::assertSame('Not recorded', UsersScreen::cell('', 'bcc_last_sign_in', 3), 'no row at all');
        self::assertSame('Apr 1, 2026', UsersScreen::cell('', 'bcc_joined', 2));
    }

    public function testALastSignInThatCouldNotBeReadIsNotNotRecorded(): void
    {
        \UsersScreenWorld::$states = null;
        self::assertSame('Could not be read', UsersScreen::cell('', 'bcc_last_sign_in', 2));
    }

    public function testAllRowsAreReadAtOnce(): void
    {
        foreach ([1, 2, 3] as $id) {
            foreach (['bcc_member', 'bcc_name', 'bcc_account', 'bcc_last_sign_in', 'bcc_joined'] as $column) {
                UsersScreen::cell('', $column, $id);
            }
        }

        self::assertSame(['bans 1,2,3', 'states 1,2,3'], \UsersScreenWorld::$reads);
    }

    public function testTheLinksUnderAName(): void
    {
        $all = ['edit' => 'E', 'delete' => 'D', 'view' => 'V', 'resetpassword' => 'R', 'profile' => 'P', 'other' => 'O'];

        $sam = UsersScreen::actions($all, \UsersScreenWorld::$users[2]);
        self::assertSame(['edit', 'bcc_moderate', 'bcc_view', 'resetpassword', 'other', 'delete'], array_keys($sam));
        self::assertStringContainsString('page=bcc-trust-moderation&amp;user_id=2"', $sam['bcc_moderate']);
        self::assertStringContainsString('"https://site.test/u/sam-rivets"', $sam['bcc_view']);

        self::assertArrayNotHasKey('bcc_view', UsersScreen::actions($all, \UsersScreenWorld::$users[3]), 'no handle, no page');
        self::assertArrayNotHasKey('delete', UsersScreen::actions(['edit' => 'E'], \UsersScreenWorld::$users[1]));
        FrontendOrigin::$origin = null;
        \UsersScreenWorld::$mayManage = false;
        self::assertSame(['edit'], array_keys(UsersScreen::actions(['edit' => 'E'], \UsersScreenWorld::$users[2])));
    }

    // ── The links above the list, and the search ────────────────────────

    public function testTheLinksAboveTheListNeedOneCount(): void
    {
        self::assertSame(['total_users' => 1200, 'avail_roles' => ['administrator' => 2]], UsersScreen::countUsers(null));
        self::assertSame(['other'], UsersScreen::countUsers(['other']), 'somebody else answered already');

        $_GET  = ['bcc_account' => 'banned'];
        $links = UsersScreen::links(['all' => 'x', 'administrator' => 'x', 'editor' => 'x', 'none' => 'x', 'theirs' => 'T']);

        self::assertSame(['All (1,200)', 'Administrators (2)', 'Waiting for email (3)', 'Suspended (4)', 'Banned (5)', 'T'], array_values(array_map('strip_tags', $links)));
        self::assertSame(['banned'], array_keys(array_filter($links, static fn (string $link): bool => str_contains($link, 'aria-current'))));
        self::assertStringContainsString('users.php?bcc_account=banned"', $links['banned']);
        self::assertStringContainsString('users.php?role=administrator"', $links['administrators']);
        self::assertSame(['counts'], \UsersScreenWorld::$reads);
    }

    public function testCountsThatCouldNotBeReadShowNoNumber(): void
    {
        \UsersScreenWorld::$counts = null;

        self::assertNull(UsersScreen::countUsers(null), 'WordPress counts for itself');
        self::assertSame(['All', 'Administrators', 'Waiting for email', 'Suspended', 'Banned'], array_values(array_map('strip_tags', UsersScreen::links([]))));
        self::assertSame(['counts'], \UsersScreenWorld::$reads, 'and it is not asked twice');
    }

    /** @return array<string, array{array<string, mixed>, string, string}> request, WordPress's search, what is added */
    public static function requests(): array
    {
        return [
            'the plain list'        => [[], '', ''],
            'a kind'                => [['bcc_account' => 'suspended'], '', ' AND kind(suspended)'],
            'a search'              => [[], '*@sam*', ' AND search(sam)'],
            'both'                  => [['bcc_account' => 'waiting'], '*sam@x.test*', ' AND kind(waiting) AND search(sam@x.test)'],
            'a kind nobody offers'  => [['bcc_account' => "x' OR 1=1"], '', ''],
            'a list where one word' => [['bcc_account' => ['banned']], '', ''],
        ];
    }

    /** @param array<string, mixed> $get */
    #[DataProvider('requests')]
    public function testOnlyTheListIsNarrowed(array $get, string $search, string $added): void
    {
        $_GET = $get;
        $args = UsersScreen::queryArgs(['number' => 20, 'search' => $search]);

        self::assertSame($added !== '' ? '' : $search, $args['search']);
        self::assertSame($added !== '' ? false : null, $args['cache_results'] ?? null, 'a remembered list would miss a new suspension');

        $query = new \WP_User_Query($args);
        UsersScreen::narrow($query);
        UsersScreen::narrow($query);
        self::assertSame('WHERE 1=1' . $added, $query->query_where, 'once, however often the action fires');

        $other = new \WP_User_Query(['number' => 5]);
        UsersScreen::narrow($other);
        self::assertSame('WHERE 1=1', $other->query_where);
    }

    // ── The roles ───────────────────────────────────────────────────────

    /** @return array<string, array{array<string, mixed>, list<string>}> request, the names offered */
    public static function people(): array
    {
        return [
            'a new account'             => [[], ['Administrator', 'Subscriber (normal member)']],
            'a member'                  => [['user_id' => '2'], ['Administrator', 'Subscriber (normal member)']],
            'somebody with an old role' => [['user_id' => '3'], ['Administrator', 'Editor', 'Subscriber (normal member)']],
            'nobody'                    => [['user_id' => ['3']], ['Administrator', 'Subscriber (normal member)']],
        ];
    }

    /**
     * @param array<string, mixed> $request
     * @param list<string>         $offered
     */
    #[DataProvider('people')]
    public function testTheRolesThatCanBeGiven(array $request, array $offered): void
    {
        $_REQUEST = $request;
        $roles    = UsersScreen::roles([
            'administrator' => ['name' => 'Administrator'], 'editor' => ['name' => 'Editor'],
            'author' => ['name' => 'Author'], 'subscriber' => ['name' => 'Subscriber'],
        ]);

        self::assertSame($offered, array_column($roles, 'name'));
    }

    /** @return array<string, array{array<string, mixed>, bool}> */
    public static function forms(): array
    {
        return [
            'no role'                       => [['role' => ''], true],
            'only spaces'                   => [['role' => '  '], true],
            'a zero, no role to WordPress'  => [['role' => '0'], true],
            'a list instead of a word'      => [['role' => ['subscriber']], true],
            'a role'                        => [['role' => 'subscriber'], false],
            'a form that has no role field' => [[], false],
        ];
    }

    /** @param array<string, mixed> $post */
    #[DataProvider('forms')]
    public function testNoRoleIsRefused(array $post, bool $refused): void
    {
        $_POST  = $post;
        $errors = new \WP_Error();
        UsersScreen::refuseNoRole($errors);

        self::assertSame($refused ? ["Choose a role. Without one, this member can't edit their own articles."] : [], array_values($errors->errors));
    }

    public function testEachScreenGetsOnlyItsOwnHooks(): void
    {
        UsersScreen::register();
        self::assertSame(['load-users.php', 'load-user-new.php', 'load-user-edit.php'], array_keys(\UsersScreenWorld::$hooks));

        \UsersScreenWorld::$hooks = [];
        UsersScreen::onForm();
        self::assertSame([
            'editable_roles'             => 'roles',
            'user_profile_update_errors' => 'refuseNoRole',
        ], self::ownHooks(), 'staff can still make an administrator there');

        \UsersScreenWorld::$hooks = [];
        UsersScreen::onList();
        self::assertEquals([
            'manage_users_columns'          => 'columns',
            'manage_users_sortable_columns' => 'sortable',
            'list_table_primary_column'     => 'primary',
            'manage_users_custom_column'    => 'cell',
            'user_row_actions'              => 'actions',
            'bulk_actions-users'            => 'bulkActions',
            'views_users'                   => 'links',
            'pre_count_users'               => 'countUsers',
            'users_list_table_query_args'   => 'queryArgs',
            'pre_user_query'                => 'narrow',
            'user_has_cap'                  => 'withoutRoleChange',
            'restrict_manage_users'         => 'beforeRows',
            'admin_print_footer_scripts'    => 'searchHint',
        ], self::ownHooks());
    }

    /** @return array<string, string> hook => the method of this screen that is on it */
    private static function ownHooks(): array
    {
        $own = [];
        foreach (\UsersScreenWorld::$hooks as $hook => $hooked) {
            foreach ($hooked as [$callback]) {
                if (is_array($callback) && $callback[0] === UsersScreen::class) {
                    self::assertArrayNotHasKey($hook, $own, 'once is enough');
                    $own[$hook] = $callback[1];
                }
            }
        }

        return $own;
    }
}
