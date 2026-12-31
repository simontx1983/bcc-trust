<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Services {
    // Real WordPress strips one level of slashes on the way into post meta.
    if (!function_exists(__NAMESPACE__ . '\wp_slash')) {
        function wp_slash(string $value): string
        {
            return addslashes($value);
        }
    }
    if (!function_exists(__NAMESPACE__ . '\update_post_meta')) {
        function update_post_meta(int $postId, string $key, mixed $value): bool
        {
            return \update_post_meta($postId, $key, is_string($value) ? stripslashes($value) : $value);
        }
    }
    if (!function_exists(__NAMESPACE__ . '\delete_post_meta')) {
        function delete_post_meta(int $postId, string $key): bool
        {
            global $wpdb;

            return (bool) $wpdb->delete($wpdb->postmeta, ['post_id' => $postId, 'meta_key' => $key]);
        }
    }
    if (!function_exists(__NAMESPACE__ . '\clean_post_cache')) {
        function clean_post_cache(int $postId): void
        {
            $GLOBALS['__title_sync_cleaned'][] = $postId;
        }
    }
}

namespace BCC\Trust\Onchain\Tests\Integration {

use BCC\Core\DB\DB;
use BCC\Trust\Onchain\Repositories\FormerAddressRepository;
use BCC\Trust\Onchain\Repositories\ValidatorPageTitleRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Services\ValidatorPageTitleSync;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Which stored titles follow the validator's name, on real tables: the owner
 * check, the compare-and-set write and the way back are all SQL.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(ValidatorPageTitleSync::class)]
#[CoversClass(ValidatorPageTitleRepository::class)]
final class ValidatorPageTitleSyncIntegrationTest extends TestCase
{
    private const ADDRESS = '7Np41oeYqPefeNQEHSv1UDhYrehxin3NStELsSKCT4K2';
    private const SHORT   = '7Np41o...T4K2';

    // Its own: other suites drop columns from the shared wp_posts.
    private const POSTS = 'wp_bcc_title_sync_posts';

    private static int $seq = 0;

    private string $sharedPosts = '';

    protected function setUp(): void
    {
        global $wpdb;
        $wpdb->query('DROP TABLE IF EXISTS `' . self::POSTS . '`');
        self::assertNotFalse($wpdb->query('CREATE TABLE `' . self::POSTS . "` (
            ID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            post_title TEXT NOT NULL,
            post_name VARCHAR(200) NOT NULL DEFAULT '',
            post_author BIGINT UNSIGNED NOT NULL DEFAULT 0,
            post_type VARCHAR(20) NOT NULL DEFAULT 'post',
            post_status VARCHAR(20) NOT NULL DEFAULT 'publish',
            post_date_gmt DATETIME NOT NULL DEFAULT '2026-01-01 00:00:00',
            post_modified_gmt DATETIME NOT NULL DEFAULT '2026-01-01 00:00:00',
            PRIMARY KEY (ID),
            KEY type_status (post_type, post_status)
        ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"), $wpdb->last_error);
        $this->sharedPosts = $wpdb->posts;
        $wpdb->posts       = self::POSTS;
        $this->clean();
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $this->clean();
        $wpdb->posts = $this->sharedPosts;
        $wpdb->query('DROP TABLE IF EXISTS `' . self::POSTS . '`');
    }

    private function clean(): void
    {
        global $wpdb;
        $wpdb->query('TRUNCATE TABLE `' . ValidatorRepository::table() . '`');
        foreach (['_bcc_onchain_validator_id', ValidatorPageTitleRepository::SAVED_META] as $key) {
            $wpdb->delete($wpdb->postmeta, ['meta_key' => $key]);
        }
        $wpdb->query('DELETE FROM `' . DB::table('onchain_claims') . '`');
        $wpdb->query('DELETE FROM `' . FormerAddressRepository::table() . '`');
        delete_option(ValidatorPageTitleSync::STOP_OPTION);
        $GLOBALS['__title_sync_cleaned'] = [];
    }

    /** @param array<string, mixed> $post */
    private static function page(string $title, ?string $moniker, array $post = [], string $address = self::ADDRESS): int
    {
        global $wpdb;
        // (chain_id, operator_address) is unique, so each page has its own chain.
        $validator = $wpdb->insert(ValidatorRepository::table(), [
            'operator_address' => $address,
            'chain_id'         => 1000 + (++self::$seq),
            'moniker'          => $moniker,
            'status'           => 'active',
            'fetched_at'       => '2026-12-01 00:00:00',
            'expires_at'       => '2026-12-01 04:00:00',
        ]);
        self::assertNotFalse($validator, $wpdb->last_error);
        $validatorId = (int) $wpdb->insert_id;

        self::assertNotFalse($wpdb->insert($wpdb->posts, $post + [
            'post_title'        => $title,
            'post_name'         => 'page-' . self::$seq,
            'post_type'         => 'peepso-page',
            'post_status'       => 'publish',
            'post_author'       => 0,
            'post_date_gmt'     => '2026-11-01 10:00:00',
            'post_modified_gmt' => '2026-11-01 10:00:00',
        ]), $wpdb->last_error);
        $pageId = (int) $wpdb->insert_id;
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, [
            'post_id'    => $pageId,
            'meta_key'   => '_bcc_onchain_validator_id',
            'meta_value' => (string) $validatorId,
        ]));

        return $pageId;
    }

    /** @return array{post_title: string, post_name: string, post_modified_gmt: string} */
    private static function stored(int $pageId): array
    {
        global $wpdb;

        return (array) $wpdb->get_row("SELECT post_title, post_name, post_modified_gmt FROM `{$wpdb->posts}` WHERE ID = {$pageId}");
    }

    private static function title(int $pageId): string
    {
        return self::stored($pageId)['post_title'];
    }

    private static function rename(int $pageId, string $moniker): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'UPDATE `' . ValidatorRepository::table() . "` SET moniker = %s WHERE id = (SELECT meta_value FROM `{$wpdb->postmeta}` WHERE post_id = %d AND meta_key = '_bcc_onchain_validator_id' LIMIT 1)",
            $moniker,
            $pageId
        ));
    }

    /** @return array<string, int> only the counters that are not 0 */
    private static function counts(bool $dryRun = false): array
    {
        return array_filter(ValidatorPageTitleSync::run($dryRun), static fn (mixed $v): bool => is_int($v) && $v !== 0);
    }

    public function testAnAddressTitleBecomesTheNameAndNothingElseChanges(): void
    {
        $short = self::page(self::SHORT, "Frank's \\o/ \"Node\" 🚀");
        $full  = self::page(self::ADDRESS, 'Full');
        $thor  = self::page('7Np41oeY...T4K2', 'Eight');
        $before = self::stored($short);

        self::assertSame(['updated' => 3, 'from_address' => 3], self::counts());

        self::assertSame(['post_title' => "Frank's \\o/ \"Node\" 🚀"] + $before, self::stored($short), 'web address and modified date stay');
        self::assertSame(['Full', 'Eight'], [self::title($full), self::title($thor)]);
        self::assertSame([$short, $full, $thor], $GLOBALS['__title_sync_cleaned']);
        self::assertSame([], self::counts(), 'a second run has nothing to do');
    }

    /** A title made of the address a validator had before is still an address, also when somebody saved the page. */
    public function testATitleMadeOfAFormerAddressFollows(): void
    {
        global $wpdb;
        $former = '4Vc1fJcfUfPYsW1fL2tJxqPmB9d7sWZr6kGh3nQxKq9Z';
        $saved  = ['post_modified_gmt' => '2026-11-02 00:00:00'];
        $page   = self::page('4Vc1fJ...Kq9Z', 'Name', $saved);
        $other  = self::page('4Vc1fJ...Kq9Z', 'Other', $saved);
        $id     = (int) $wpdb->get_var("SELECT meta_value FROM `{$wpdb->postmeta}` WHERE post_id = {$page} AND meta_key = '_bcc_onchain_validator_id'");
        FormerAddressRepository::add($id, 1000, 'AnotherOldAddress1111111111111111111111111111', 'staff');
        FormerAddressRepository::add($id, 1000, $former, 'run');

        self::assertSame(['updated' => 1, 'from_address' => 1, 'edited' => 1], self::counts());
        self::assertSame(['Name', '4Vc1fJ...Kq9Z'], [self::title($page), self::title($other)]);
    }

    public function testARenameIsFollowedAndAgainAfterThat(): void
    {
        $page = self::page('Old name', 'New name');
        self::assertSame(['updated' => 1], self::counts());

        // Saved by somebody since, but the title is still the one written here.
        global $wpdb;
        $wpdb->update($wpdb->posts, ['post_modified_gmt' => '2026-12-05 00:00:00'], ['ID' => $page]);
        self::rename($page, 'Newer name');
        self::assertSame(['updated' => 1], self::counts());
        self::assertSame('Newer name', self::title($page));

        // The name was taken away: the card shows the short address, so does the title.
        self::rename($page, self::SHORT);
        self::counts();
        self::assertSame(self::SHORT, self::title($page));
    }

    public function testAClaimedPageIsNeverTouched(): void
    {
        global $wpdb;
        $owned       = self::page(self::SHORT, 'Owned', ['post_author' => 7]);
        $pageClaim   = self::page(self::SHORT, 'Claimed');
        $entityClaim = self::page(self::SHORT, 'Claimed too');
        $revoked     = self::page(self::SHORT, 'Free again');
        $validatorId = (int) $wpdb->get_var("SELECT meta_value FROM `{$wpdb->postmeta}` WHERE post_id = {$entityClaim} AND meta_key = '_bcc_onchain_validator_id'");

        foreach ([['page', $pageClaim, 'verified'], ['validator', $validatorId, 'verified'], ['page', $revoked, 'revoked']] as $i => [$type, $id, $status]) {
            self::assertNotFalse($wpdb->insert(DB::table('onchain_claims'), [
                'user_id' => 50 + $i, 'entity_type' => $type, 'entity_id' => $id, 'chain_id' => 1,
                'wallet_address' => 'w' . $i, 'claim_role' => 'operator', 'status' => $status,
            ]), $wpdb->last_error);
        }

        self::assertSame(['updated' => 1, 'from_address' => 1, 'claimed' => 3], self::counts());
        self::assertSame(
            [self::SHORT, self::SHORT, self::SHORT, 'Free again'],
            array_map(self::title(...), [$owned, $pageClaim, $entityClaim, $revoked])
        );
    }

    public function testATitleSomebodyWroteStays(): void
    {
        $edited  = self::page('Written by staff', 'Name', ['post_modified_gmt' => '2026-11-02 00:00:00']);
        $address = self::page(self::SHORT, 'Name', ['post_modified_gmt' => '2026-11-02 00:00:00']);

        self::assertSame(['updated' => 1, 'from_address' => 1, 'edited' => 1], self::counts());
        self::assertSame(['Written by staff', 'Name'], [self::title($edited), self::title($address)]);
    }

    public function testAValidatorWithoutANameKeepsItsTitle(): void
    {
        $pages = [
            self::page(self::ADDRESS, self::SHORT), // one address form is no better than another
            self::page('Kept', null),
            self::page('Kept', '  '),
            self::page('Draft', 'Name', ['post_status' => 'draft']),
            self::page('Other', 'Name', ['post_type' => 'page']),
        ];
        global $wpdb;

        self::assertSame([], self::counts());
        self::assertSame([self::ADDRESS, 'Kept', 'Kept', 'Draft', 'Other'], array_map(self::title(...), $pages));
        $wpdb->delete($wpdb->posts, ['ID' => $pages[4]]);
    }

    public function testARunStopsAtItsLimitAndTheNextOneGoesOn(): void
    {
        for ($i = 0; $i < ValidatorPageTitleSync::MAX_PER_RUN + 5; $i++) {
            self::page(self::SHORT, 'Name ' . $i);
        }

        self::assertSame(['updated' => 205, 'from_address' => 205], self::counts(true), 'a dry run counts them all');
        self::assertSame(['updated' => 200, 'from_address' => 200, 'left' => 5], self::counts());
        self::assertSame(['updated' => 5, 'from_address' => 5], self::counts());
    }

    public function testADryRunAndAStoppedRunWriteNothing(): void
    {
        $page = self::page(self::SHORT, 'Name');

        self::assertSame(['updated' => 1, 'from_address' => 1], self::counts(true));
        self::assertSame(self::SHORT, self::title($page));
        self::assertSame('', get_post_meta($page, ValidatorPageTitleRepository::SAVED_META, true));

        foreach ([1, '1', 'off', true] as $stop) {
            update_option(ValidatorPageTitleSync::STOP_OPTION, $stop);
            self::assertTrue(ValidatorPageTitleSync::run()['stopped']);
        }
        self::assertSame(self::SHORT, self::title($page));

        update_option(ValidatorPageTitleSync::STOP_OPTION, '0');
        self::assertSame(['updated' => 1, 'from_address' => 1], self::counts());
    }

    public function testUndoPutsTheFirstTitleBackExactly(): void
    {
        global $wpdb;
        $first   = "O'Neil \\ \"old\" name";
        $twice   = self::page($first, 'Second');
        $changed = self::page(self::SHORT, 'Name');
        self::counts();
        self::rename($twice, 'Third');
        self::counts();
        self::assertSame('Third', self::title($twice));
        $wpdb->update($wpdb->posts, ['post_title' => 'By staff'], ['ID' => $changed]);

        self::assertSame(['restored' => 1, 'kept' => 1, 'failed' => 0, 'complete' => true], ValidatorPageTitleSync::undo(true));
        self::assertSame('Third', self::title($twice), 'a dry run writes nothing');

        self::assertSame(['restored' => 1, 'kept' => 1, 'failed' => 0, 'complete' => true], ValidatorPageTitleSync::undo());
        self::assertSame([$first, 'By staff'], [self::title($twice), self::title($changed)]);
        self::assertSame(['restored' => 0, 'kept' => 1, 'failed' => 0, 'complete' => true], ValidatorPageTitleSync::undo());
    }

    /** The write asks again: the title exactly as read (letter case too), and still no author. */
    public function testATitleThatChangedMeanwhileIsNotOverwritten(): void
    {
        $page = self::page('name', 'Name');
        self::assertFalse(ValidatorPageTitleRepository::compareAndSetTitle($page, 'Name', 'X'));
        self::assertTrue(ValidatorPageTitleRepository::compareAndSetTitle($page, 'name', 'X'));

        $owned = self::page('name', 'Name', ['post_author' => 3]);
        self::assertFalse(ValidatorPageTitleRepository::compareAndSetTitle($owned, 'name', 'X'));
        self::assertTrue(ValidatorPageTitleRepository::compareAndSetTitle($owned, 'name', 'X', true));
    }
}

}
