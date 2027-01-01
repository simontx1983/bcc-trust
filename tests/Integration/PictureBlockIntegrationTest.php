<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Log\Logger;
use BCC\Core\Media\ClosedFolder;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\BlockedFileRepository;
use BCC\Trust\Core\Repositories\PostPictureRepository;
use BCC\Trust\Core\Repositories\RemovalRequestRepository;
use BCC\Trust\Core\Services\PictureBlockService;
use BCC\Trust\Core\Services\RemovalRequestMailer;
use BCC\Trust\Core\Services\RemovalRequestService;
use BCC\Trust\Core\Support\RemovalRequestSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoActivitiesTable.php';

/**
 * One picture goes offline in every size and comes back unchanged, on a real
 * database and real folders. The "pictures" are short texts.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(PictureBlockService::class)]
#[CoversClass(BlockedFileRepository::class)]
#[CoversClass(PostPictureRepository::class)]
final class PictureBlockIntegrationTest extends TestCase
{
    private const PHOTO   = '00112233445566778899aabbccddeeff';
    private const ANOTHER = 'ffeeddccbbaa99887766554433221100';
    private const ROOT    = 'https://cms.bcc.test/wp-content/';
    private const STAFF   = 3;

    private string $base;

    /** @var list<string> tables this test made, and drops again */
    private array $made = [];

    protected function setUp(): void
    {
        require_once __DIR__ . '/removal-request-stubs.php';
        define('BCC_ENCRYPTION_KEY', 'a key for this test');
        define('BCC_TURNSTILE_SITE_KEY', 'site');
        define('BCC_TURNSTILE_SECRET_KEY', 'secret');
        define('BCC_FRONTEND_ORIGIN', 'https://app.bcc.test');
        define('BCC_REQUEST_PEOPLE', '3,4');
        global $wpdb;
        $wpdb->clearFaultInjection();
        foreach ([$wpdb->prefix . 'peepso_photos', $wpdb->prefix . 'peepso_activities', TableRegistry::postShortcodes()] as $table) {
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
                $this->made[] = $table;
            }
        }
        // PeepSo's own columns, as its installer declares them, for what BCC reads.
        self::assertNotFalse($wpdb->query("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}peepso_photos (
                pho_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                pho_album_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                pho_owner_id BIGINT UNSIGNED NOT NULL,
                pho_post_id BIGINT UNSIGNED NOT NULL,
                pho_stored TINYINT UNSIGNED DEFAULT 0,
                pho_filesystem_name VARCHAR(100),
                pho_token VARCHAR(200) NULL,
                pho_thumbs TEXT,
                pho_ext VARCHAR(10),
                pho_module_id INT UNSIGNED DEFAULT 0,
                PRIMARY KEY (pho_id), INDEX album_id (pho_album_id), INDEX post_id (pho_post_id), INDEX owner (pho_owner_id)) DEFAULT CHARSET=utf8mb4"));
        PeepSoActivitiesTable::ensure();
        require_once dirname(__DIR__, 2) . '/includes/database/schema-post-shortcodes.php';
        bcc_trust_create_post_shortcodes_table();
        TableRegistry::flushExistenceCache();
        if ($wpdb->get_results("SHOW COLUMNS FROM {$wpdb->posts} LIKE 'post_excerpt'") === []) {
            self::assertNotFalse($wpdb->query("ALTER TABLE {$wpdb->posts} ADD COLUMN post_excerpt TEXT NULL"), $wpdb->last_error);
        }
        self::emptyTables();
        $GLOBALS['__rr'] = ['used' => [], 'asked' => [], 'jobs' => [], 'mail' => true, 'sent' => []];
        $GLOBALS['__bcc_test_options'][RemovalRequestSettings::OPTION] = '1';
        Logger::reset();

        $this->base = str_replace('\\', '/', (string) realpath(sys_get_temp_dir())) . '/bcc-block-' . bin2hex(random_bytes(6));
        mkdir($this->base . '/closed', 0777, true);
        $this->store('users/7/photos/' . self::PHOTO . '.jpg', 'the picture');
        $this->store('users/7/photos/' . self::PHOTO . '.gif', 'the moving one');
        $this->store('users/7/photos/thumbs/' . self::PHOTO . '_l.jpg', 'large');
        $this->store('users/7/photos/thumbs/' . self::PHOTO . '_s_s.jpg', 'small');
        $this->store('users/7/photos/' . self::ANOTHER . '.jpg', 'another picture');
        $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->prefix}peepso_photos (pho_owner_id, pho_post_id, pho_filesystem_name) VALUES (7, 90, %s)", self::PHOTO . '.jpg'));
        $wpdb->query("INSERT INTO {$wpdb->users} (ID, user_login) VALUES (7, 'seven')");
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        self::emptyTables();
        foreach ($this->made as $table) {
            $wpdb->query("DROP TABLE {$table}");
        }
        unset($GLOBALS['__bcc_test_options'][RemovalRequestSettings::OPTION]);
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->base, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->base);
    }

    private static function emptyTables(): void
    {
        global $wpdb;
        foreach ([TableRegistry::blockedFiles(), TableRegistry::removalRequests(), TableRegistry::postShortcodes(), $wpdb->prefix . 'peepso_photos', $wpdb->prefix . 'peepso_activities'] as $table) {
            $wpdb->query("DELETE FROM {$table}");
        }
        $wpdb->query("DELETE FROM {$wpdb->usermeta} WHERE user_id IN (7, 8)");
        $wpdb->query("DELETE FROM {$wpdb->users} WHERE ID = 7");
        $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE post_id IN (12, 90, 500, 501, 502)");
        $wpdb->query("DELETE FROM {$wpdb->posts} WHERE ID IN (90, 500, 501, 502)");
    }

    /** @param string $path starts with the area */
    private function store(string $path, string $content): void
    {
        $full = $this->base . '/web/' . $path;
        if (!is_dir(dirname($full))) {
            mkdir(dirname($full), 0777, true);
        }
        file_put_contents($full, $content);
        touch($full, 1700000000);
    }

    /** @return array<string, string> every stored file: content and time by path */
    private function web(): array
    {
        clearstatcache();
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->base . '/web', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = str_replace('\\', '/', $file->getPathname());
            $found[substr($path, strlen($this->base . '/web/'))] = file_get_contents($path) . ' @' . filemtime($path);
        }
        ksort($found);

        return $found;
    }

    private function blocker(bool $ready = true): PictureBlockService
    {
        return new PictureBlockService(
            new BlockedFileRepository(),
            $ready ? ClosedFolder::at($this->base . '/closed', $this->base . '/web') : null,
            ['users' => $this->base . '/web/users', 'groups' => $this->base . '/web/groups', 'uploads' => $this->base . '/web/uploads']
        );
    }

    private static function address(string $name = self::PHOTO): string
    {
        return self::ROOT . 'peepso/users/7/photos/' . $name . '.jpg';
    }

    /** @return list<array<string, string|null>> */
    private static function rows(): array
    {
        global $wpdb;

        return array_map(static fn (object $row): array => (array) $row, $wpdb->get_results('SELECT * FROM ' . TableRegistry::blockedFiles() . ' ORDER BY id'));
    }

    // ── block and undo ───────────────────────────────────────────────

    public function testEverySizeGoesAndComesBackExactlyAsItWas(): void
    {
        $before = $this->web();

        $answer = $this->blocker()->block(self::address(), 5, self::STAFF);

        self::assertSame([PictureBlockService::BLOCKED, 4], [$answer['status'], $answer['files']]);
        self::assertSame(['users/7/photos/' . self::ANOTHER . '.jpg'], array_keys($this->web()), 'only the named picture goes');
        $rows = self::rows();
        self::assertCount(4, $rows);
        self::assertSame(['5', '3', 'users/7/photos/' . self::PHOTO], [$rows[0]['request_id'], $rows[0]['blocked_by'], $rows[0]['picture']]);
        foreach ($rows as $row) {
            self::assertSame($row['sha256'], hash_file('sha256', $this->base . '/closed/' . $row['block'] . '/' . $row['part']));
        }

        $undo = $this->blocker()->undo((string) $answer['block'], self::STAFF);

        self::assertSame(['status' => PictureBlockService::RESTORED, 'files' => 4, 'gone' => 0], $undo);
        self::assertSame($before, $this->web());
        self::assertSame(['.', '..'], scandir($this->base . '/closed'));
        self::assertSame([['3', '0']], array_values(array_unique(array_map(static fn (array $row): array => [$row['restored_by'], $row['gone']], self::rows()), SORT_REGULAR)));
        self::assertSame(PictureBlockService::NOT_FOUND, $this->blocker()->undo((string) $answer['block'], self::STAFF)['status']);
    }

    public function testASmallSizeNamesTheWholePicture(): void
    {
        $answer = $this->blocker()->block('https://bcc.test/_next/image?w=64&url=' . rawurlencode(self::ROOT . 'peepso/users/7/photos/thumbs/' . self::PHOTO . '_s_s.jpg'), 0, self::STAFF);

        self::assertSame(4, $answer['files']);
    }

    public function testAnAddressThatIsNotClearMovesNothing(): void
    {
        $before = $this->web();

        foreach (['https://bcc.test/u/somebody', self::address() . ' ' . self::address(self::ANOTHER), ''] as $address) {
            self::assertSame(['status' => PictureBlockService::NOT_CLEAR, 'block' => null, 'files' => 0], $this->blocker()->block($address, 0, self::STAFF));
        }
        self::assertSame($before, $this->web());
    }

    public function testWithoutAClosedFolderNothingMovesAndItSaysSo(): void
    {
        $before = $this->web();

        self::assertSame(PictureBlockService::NOT_READY, $this->blocker(false)->block(self::address(), 0, self::STAFF)['status']);
        self::assertSame(PictureBlockService::NOT_READY, $this->blocker(false)->undo(str_repeat('a', 32), self::STAFF)['status']);
        self::assertSame($before, $this->web());
        self::assertSame([], self::rows());
    }

    public function testBlockedTwiceIsAlreadyBlocked(): void
    {
        $first = $this->blocker()->block(self::address(), 0, self::STAFF);
        $again = $this->blocker()->block(self::address(), 0, self::STAFF);

        self::assertSame(['status' => PictureBlockService::ALREADY, 'block' => $first['block'], 'files' => 0], $again);
        self::assertSame(PictureBlockService::NOT_FOUND, $this->blocker()->block(self::address(str_repeat('0', 32)), 0, self::STAFF)['status']);

        // Brought back and then deleted by the member: nothing is blocked any more.
        $this->blocker()->undo((string) $first['block'], self::STAFF);
        foreach (array_keys($this->web()) as $path) {
            unlink($this->base . '/web/' . $path);
        }
        self::assertSame(PictureBlockService::NOT_FOUND, $this->blocker()->block(self::address(), 0, self::STAFF)['status']);
    }

    public function testAPictureThatCannotBeWrittenDownStays(): void
    {
        global $wpdb;
        $before = $this->web();
        $wpdb->failQueriesMatching = '/INSERT INTO \S*bcc_blocked_files/';

        self::assertSame(PictureBlockService::FAILED, $this->blocker()->block(self::address(), 0, self::STAFF)['status']);
        self::assertSame($before, $this->web());
    }

    public function testAPictureThatCannotBeMovedStaysAndIsNotWrittenDown(): void
    {
        $before  = $this->web();
        $blocker = $this->blocker();
        rmdir($this->base . '/closed');

        self::assertSame(['status' => PictureBlockService::FAILED, 'block' => null, 'files' => 0], $blocker->block(self::address(), 0, self::STAFF));
        self::assertSame($before, $this->web());
        self::assertSame([], self::rows());
    }

    public function testUndoCanBeRepeatedWhenItCouldNotBeWrittenDown(): void
    {
        global $wpdb;
        $before = $this->web();
        $block  = (string) $this->blocker()->block(self::address(), 0, self::STAFF)['block'];
        $wpdb->failQueriesMatching = '/UPDATE \S*bcc_blocked_files/';
        $this->blocker()->undo($block, self::STAFF);
        $wpdb->clearFaultInjection();

        self::assertSame(['status' => PictureBlockService::RESTORED, 'files' => 4, 'gone' => 0], $this->blocker()->undo($block, self::STAFF));
        self::assertSame($before, $this->web());
    }

    public function testUndoWritesOverNothing(): void
    {
        $block = (string) $this->blocker()->block(self::address(), 0, self::STAFF)['block'];
        $this->store('users/7/photos/' . self::PHOTO . '.jpg', 'somebody else');

        self::assertSame(['status' => PictureBlockService::FAILED, 'files' => 3, 'gone' => 0], $this->blocker()->undo($block, self::STAFF));
        self::assertSame('somebody else @1700000000', $this->web()['users/7/photos/' . self::PHOTO . '.jpg']);
    }

    // ── one post ─────────────────────────────────────────────────────

    private static function post(int $id, string $type, int $author, string $name = '', string $text = ''): void
    {
        global $wpdb;
        self::assertSame(1, $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->posts} (ID, post_author, post_type, post_name, post_status, post_content, post_excerpt) VALUES (%d, %d, %s, %s, 'publish', %s, '')",
            $id,
            $author,
            $type,
            $name,
            $text
        )), $wpdb->last_error);
    }

    /** Post 90 is activity 900, with the letters AbCdEfGh. Its two photos are stored already. */
    private function postWithTwoPhotos(string $text = ''): void
    {
        global $wpdb;
        self::post(90, 'peepso-post', 7, 'a-post', $text);
        self::assertSame(1, $wpdb->query("INSERT INTO {$wpdb->prefix}peepso_activities (act_id, act_owner_id, act_module_id, act_external_id) VALUES (900, 7, 4, 90)"), $wpdb->last_error);
        self::assertSame(1, $wpdb->query('INSERT INTO ' . TableRegistry::postShortcodes() . " (act_id, short_id, created_at) VALUES (900, 'AbCdEfGh', '2027-01-01 00:00:00')"), $wpdb->last_error);
        $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->prefix}peepso_photos (pho_owner_id, pho_post_id, pho_filesystem_name) VALUES (7, 90, %s)", self::ANOTHER . '.jpg'));
    }

    public function testTheAddressOfAPostTakesAllItsPicturesAsOneBlock(): void
    {
        global $wpdb;
        $this->postWithTwoPhotos();
        $this->store('users/7/photos/' . str_repeat('3', 32) . '.jpg', 'listed under somebody else');
        $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->prefix}peepso_photos (pho_owner_id, pho_post_id, pho_filesystem_name) VALUES (8, 90, %s)", str_repeat('3', 32) . '.jpg'));
        $before = $this->web();

        foreach (['https://app.bcc.test/u/some.body/post/AbCdEfGh', 'Look at app.bcc.test/post/900, please', 'https://www.app.bcc.test/post/900?intent=comment', 'https://app.bcc.test/post/900 and again https://app.bcc.test/post/900'] as $address) {
            $answer = $this->blocker()->block($address, 0, self::STAFF);

            self::assertSame([PictureBlockService::BLOCKED, 5], [$answer['status'], $answer['files']], $address);
            self::assertSame(['users/7/photos/' . str_repeat('3', 32) . '.jpg'], array_keys($this->web()));
            self::assertSame(['status' => PictureBlockService::ALREADY, 'block' => $answer['block'], 'files' => 0], $this->blocker()->block($address, 0, self::STAFF));
            self::assertSame(['status' => PictureBlockService::RESTORED, 'files' => 5, 'gone' => 0], $this->blocker()->undo((string) $answer['block'], self::STAFF));
            self::assertSame($before, $this->web());
        }
    }

    public function testOnlyOnePostOnOurOwnSiteIsClear(): void
    {
        $this->postWithTwoPhotos();
        $before = $this->web();

        foreach (['https://other.test/post/900', 'https://notapp.bcc.test.evil.test/post/900', 'https://app.bcc.test/u/somebody', 'https://app.bcc.test/communities/a-hall', 'https://app.bcc.test/messages/900', 'https://app.bcc.test/post/900 https://app.bcc.test/post/901', 'https://xapp.bcc.test/post/900'] as $address) {
            self::assertSame(PictureBlockService::NOT_CLEAR, $this->blocker()->block($address, 0, self::STAFF)['status'], $address);
        }
        foreach (['https://app.bcc.test/post/901', 'https://app.bcc.test/u/somebody/post/ZzZzZzZz'] as $address) {
            self::assertSame(PictureBlockService::NOT_FOUND, $this->blocker()->block($address, 0, self::STAFF)['status'], $address);
        }
        self::assertSame($before, $this->web());
    }

    public function testAPictureNamedBesideItsPostIsTheOnlyOneThatGoes(): void
    {
        $this->postWithTwoPhotos();

        $this->blocker()->block('https://app.bcc.test/post/900 ' . self::address(self::ANOTHER), 0, self::STAFF);

        self::assertCount(4, $this->web());
        self::assertArrayNotHasKey('users/7/photos/' . self::ANOTHER . '.jpg', $this->web());
    }

    public function testAnArticleLosesItsOwnPicturesAndNobodyElses(): void
    {
        global $wpdb;
        $this->store('uploads/2027/01/cover-aaaaaaaaaaaaaaaa.jpg', 'the cover');
        $this->store('uploads/2027/01/cover-bbbbbbbbbbbbbbbb.jpg', 'in the text');
        $this->store('uploads/2027/01/cover-bbbbbbbbbbbbbbbb-300x200.jpg', 'in the text, small');
        $this->store('uploads/2027/01/cover-cccccccccccccccc.jpg', 'of somebody else');
        $this->store('users/8/photos/' . str_repeat('4', 32) . '.jpg', 'also of somebody else');
        foreach ([500 => ['a', 7], 501 => ['b', 7], 502 => ['c', 8]] as $id => [$sign, $author]) {
            self::post($id, 'attachment', $author, 'cover-' . str_repeat($sign, 16));
            self::meta('postmeta', 'post_id', $id, '_wp_attached_file', '2027/01/cover-' . str_repeat($sign, 16) . '.jpg');
        }
        $this->postWithTwoPhotos('<img src="' . self::ROOT . 'uploads/2027/01/cover-' . str_repeat('b', 16) . '-300x200.jpg"> ' . self::ROOT . 'uploads/2027/01/cover-' . str_repeat('c', 16) . '.jpg ' . self::ROOT . 'peepso/users/8/photos/' . str_repeat('4', 32) . '.jpg');
        $wpdb->query("DELETE FROM {$wpdb->prefix}peepso_photos");
        self::meta('postmeta', 'post_id', 90, '_thumbnail_id', '500');

        $answer = $this->blocker()->block('https://app.bcc.test/post/900', 0, self::STAFF);

        self::assertSame([PictureBlockService::BLOCKED, 3], [$answer['status'], $answer['files']]);
        self::assertArrayHasKey('uploads/2027/01/cover-' . str_repeat('c', 16) . '.jpg', $this->web());
        self::assertArrayHasKey('users/8/photos/' . str_repeat('4', 32) . '.jpg', $this->web());

        // One of the two was deleted in the meantime: the other one comes back.
        self::meta('postmeta', 'post_id', 501, '_wp_attached_file', null);
        self::assertSame(['status' => PictureBlockService::RESTORED, 'files' => 1, 'gone' => 2], $this->blocker()->undo((string) $answer['block'], self::STAFF));
        self::assertArrayHasKey('uploads/2027/01/cover-' . str_repeat('a', 16) . '.jpg', $this->web());
    }

    public function testAPhotoInACommunitysFolderGoesToo(): void
    {
        $this->postWithTwoPhotos();
        self::meta('postmeta', 'post_id', 90, 'peepso_group_id', '12');
        $this->store('groups/12/photos/' . self::ANOTHER . '.jpg', 'another picture');
        $this->store('groups/13/photos/' . self::ANOTHER . '.jpg', 'not this community');

        $answer = $this->blocker()->block('https://app.bcc.test/post/900', 0, self::STAFF);

        self::assertSame(6, $answer['files']);
        self::assertSame(['groups/13/photos/' . self::ANOTHER . '.jpg'], array_keys($this->web()));
        self::assertSame(['status' => PictureBlockService::RESTORED, 'files' => 6, 'gone' => 0], $this->blocker()->undo((string) $answer['block'], self::STAFF));

        // The same again, and the member's account is deleted meanwhile.
        $block = (string) $this->blocker()->block('https://app.bcc.test/post/900', 0, self::STAFF)['block'];
        $GLOBALS['wpdb']->query("DELETE FROM {$GLOBALS['wpdb']->users} WHERE ID = 7");
        self::assertSame(['status' => PictureBlockService::GONE, 'files' => 0, 'gone' => 6], $this->blocker()->undo($block, self::STAFF));
    }

    public function testAPostWithMoreThanIsReadHereSaysSo(): void
    {
        global $wpdb;
        $text = '';
        for ($i = 0; $i <= 50; $i++) {
            $text .= self::ROOT . 'uploads/2027/01/cover-' . sprintf('%016x', $i) . '.jpg ';
        }
        $this->postWithTwoPhotos($text);
        $answer = $this->blocker()->block('https://app.bcc.test/post/900', 0, self::STAFF);
        self::assertSame([PictureBlockService::FAILED, 5], [$answer['status'], $answer['files']]);
        self::assertSame(PictureBlockService::FAILED, $this->blocker()->block('https://app.bcc.test/post/900', 0, self::STAFF)['status'], 'the rest is not offline');
        self::assertSame(PictureBlockService::RESTORED, $this->blocker()->undo((string) $answer['block'], self::STAFF)['status']);

        $wpdb->query("UPDATE {$wpdb->posts} SET post_content = '' WHERE ID = 90");
        self::assertSame(PictureBlockService::BLOCKED, ($answer = $this->blocker()->block('https://app.bcc.test/post/900', 0, self::STAFF))['status']);
        $this->blocker()->undo((string) $answer['block'], self::STAFF);
        for ($i = 0; $i < 98; $i++) {
            $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->prefix}peepso_photos (pho_owner_id, pho_post_id, pho_filesystem_name) VALUES (7, 90, %s)", sprintf('%032x', $i) . '.jpg'));
        }
        self::assertSame(PictureBlockService::FAILED, $this->blocker()->block('https://app.bcc.test/post/900', 0, self::STAFF)['status']);
    }

    public function testAPostThatCannotBeReadMovesNothing(): void
    {
        global $wpdb;
        $this->postWithTwoPhotos();
        $before = $this->web();

        foreach (['/peepso_activities/', '/FROM \S*peepso_photos/', '/meta_key IN/', '/bcc_post_shortcodes/'] as $fault) {
            $wpdb->failQueriesMatching = $fault;
            self::assertSame(PictureBlockService::FAILED, $this->blocker()->block('https://app.bcc.test/u/somebody/post/AbCdEfGh', 0, self::STAFF)['status'], $fault);
            $wpdb->clearFaultInjection();
        }
        self::assertSame($before, $this->web());
    }

    public function testARequestForAPostCountsOnceAgainstTheCeiling(): void
    {
        $this->postWithTwoPhotos();

        $this->request('https://app.bcc.test/u/somebody/post/AbCdEfGh');

        self::assertSame([], $this->web());
        self::assertSame(1, $GLOBALS['__rr']['used']['picture_block:server']);
        self::assertCount(1, array_unique(array_column(self::rows(), 'block')));
    }

    // ── removed while it was blocked ─────────────────────────────────

    public function testADeletedPhotoDoesNotComeBack(): void
    {
        global $wpdb;
        $block = (string) $this->blocker()->block(self::address(), 0, self::STAFF)['block'];
        $wpdb->query("DELETE FROM {$wpdb->prefix}peepso_photos");

        self::assertSame(['status' => PictureBlockService::GONE, 'files' => 0, 'gone' => 4], $this->blocker()->undo($block, self::STAFF));
        self::assertCount(1, $this->web());
    }

    public function testAPhotoOfADeletedAccountDoesNotComeBack(): void
    {
        global $wpdb;
        $block = (string) $this->blocker()->block(self::address(), 0, self::STAFF)['block'];
        $wpdb->query("DELETE FROM {$wpdb->users} WHERE ID = 7");

        self::assertSame(['status' => PictureBlockService::GONE, 'files' => 0, 'gone' => 4], $this->blocker()->undo($block, self::STAFF));
        self::assertCount(1, $this->web());
    }

    public function testAnUnreadableAnswerBringsNothingBack(): void
    {
        global $wpdb;
        $block = (string) $this->blocker()->block(self::address(), 0, self::STAFF)['block'];
        $wpdb->failQueriesMatching = '/FROM \S*peepso_photos/';

        self::assertSame(PictureBlockService::FAILED, $this->blocker()->undo($block, self::STAFF)['status']);
        self::assertCount(1, $this->web());
    }

    public function testAProfilePictureComesBackUnlessItWasRemovedOrReplaced(): void
    {
        $this->store('users/8/0a1b2c3d4e-avatar.jpg', 'face');
        $this->store('users/8/0a1b2c3d4e-avatar-full.jpg', 'large face');
        $this->store('users/8/0a1b2c3d4e-cover.jpg', 'a cover with the same start');
        self::meta('usermeta', 'user_id', 8, 'peepso_avatar_hash', '0a1b2c3d4e');
        $address = self::ROOT . 'peepso/users/8/0a1b2c3d4e-avatar-full.jpg';
        $before  = $this->web();

        $answer = $this->blocker()->block($address, 0, self::STAFF);
        self::assertSame(2, $answer['files']);
        self::assertSame(PictureBlockService::RESTORED, $this->blocker()->undo((string) $answer['block'], self::STAFF)['status']);
        self::assertSame($before, $this->web());

        // Somebody else's removal changes nothing, their own does.
        $block = (string) $this->blocker()->block($address, 0, self::STAFF)['block'];
        PictureBlockService::onAvatarRemoved(7);
        self::assertSame(['0', '0'], array_column(array_slice(self::rows(), 2), 'gone'));
        $this->store('users/8/photos/' . self::ANOTHER . '.jpg', 'a photo');
        $this->blocker()->block(self::ROOT . 'peepso/users/8/photos/' . self::ANOTHER . '.jpg', 0, self::STAFF);
        PictureBlockService::onAvatarRemoved(8);
        self::assertSame(['0', '0', '1', '1', '0'], array_column(self::rows(), 'gone'), 'neither the block that was undone nor the photo');
        self::assertSame(PictureBlockService::NOT_FOUND, $this->blocker()->undo($block, self::STAFF)['status']);

        // A new picture took its place.
        $this->store('users/8/aaaaaaaaaa-avatar.jpg', 'old face');
        $old = (string) $this->blocker()->block(self::ROOT . 'peepso/users/8/aaaaaaaaaa-avatar.jpg', 0, self::STAFF)['block'];
        self::assertSame(PictureBlockService::GONE, $this->blocker()->undo($old, self::STAFF)['status']);
    }

    public function testACommunityCoverAndAnUploadComeBackWhileTheyAreUsed(): void
    {
        $this->store('groups/12/5f6e7d8c9b-cover.jpg', 'community');
        $this->store('uploads/2027/01/cover-0123456789abcdef.png', 'article');
        $this->store('uploads/2027/01/cover-0123456789abcdef-300x200.png', 'article, small');
        self::meta('postmeta', 'post_id', 12, 'peepso_group_cover_hash', '5f6e7d8c9b');
        self::meta('postmeta', 'post_id', 12, 'group_cover_photo', self::ROOT . 'peepso/groups/12/5f6e7d8c9b-cover.jpg');
        self::meta('postmeta', 'post_id', 500, '_wp_attached_file', '2027/01/cover-0123456789abcdef.png');
        $before = $this->web();

        $cover  = $this->blocker()->block(self::ROOT . 'peepso/groups/12/5f6e7d8c9b-cover.jpg', 0, self::STAFF);
        $upload = $this->blocker()->block(self::ROOT . 'uploads/2027/01/cover-0123456789abcdef-300x200.png', 0, self::STAFF);
        self::assertSame([1, 2], [$cover['files'], $upload['files']]);
        self::assertSame(PictureBlockService::RESTORED, $this->blocker()->undo((string) $cover['block'], self::STAFF)['status']);
        self::assertSame(PictureBlockService::RESTORED, $this->blocker()->undo((string) $upload['block'], self::STAFF)['status']);
        self::assertSame($before, $this->web());

        $upload = $this->blocker()->block(self::ROOT . 'uploads/2027/01/cover-0123456789abcdef.png', 0, self::STAFF);
        self::meta('postmeta', 'post_id', 500, '_wp_attached_file', null);
        self::assertSame(PictureBlockService::GONE, $this->blocker()->undo((string) $upload['block'], self::STAFF)['status']);

        // A new cover meanwhile: the old one stays away for good.
        $cover = $this->blocker()->block(self::ROOT . 'peepso/groups/12/5f6e7d8c9b-cover.jpg', 0, self::STAFF);
        self::meta('postmeta', 'post_id', 12, 'group_cover_photo', self::ROOT . 'peepso/groups/12/aaaaaaaaaa-cover.jpg');
        self::assertSame(PictureBlockService::GONE, $this->blocker()->undo((string) $cover['block'], self::STAFF)['status']);
        self::meta('postmeta', 'post_id', 12, 'group_cover_photo', self::ROOT . 'peepso/groups/12/5f6e7d8c9b-cover.jpg');
        self::assertSame(PictureBlockService::NOT_FOUND, $this->blocker()->undo((string) $cover['block'], self::STAFF)['status']);
        $this->store('groups/12/5f6e7d8c9b-cover.jpg', 'community');

        // PeepSo removes a community's cover this way: the address goes, the ten signs stay.
        $cover = $this->blocker()->block(self::ROOT . 'peepso/groups/12/5f6e7d8c9b-cover.jpg', 0, self::STAFF);
        self::meta('postmeta', 'post_id', 12, 'group_cover_photo', null);
        self::assertSame(PictureBlockService::GONE, $this->blocker()->undo((string) $cover['block'], self::STAFF)['status']);
    }

    public function testACommunitysProfilePictureComesBackWhileItIsUsed(): void
    {
        $this->store('groups/12/5f6e7d8c9b-avatar-full.jpg', 'community');
        self::meta('postmeta', 'post_id', 12, 'peepso_group_avatar_hash', '5f6e7d8c9b');
        $address = self::ROOT . 'peepso/groups/12/5f6e7d8c9b-avatar-full.jpg';

        $block = (string) $this->blocker()->block($address, 0, self::STAFF)['block'];
        // PeepSo says "no picture of its own" as soon as the file is away, so that says nothing here.
        self::meta('postmeta', 'post_id', 12, 'group_avatar_custom', '0');
        self::assertSame(PictureBlockService::RESTORED, $this->blocker()->undo($block, self::STAFF)['status']);

        $block = (string) $this->blocker()->block($address, 0, self::STAFF)['block'];
        self::meta('postmeta', 'post_id', 12, 'peepso_group_avatar_hash', 'aaaaaaaaaa');
        self::assertSame(PictureBlockService::GONE, $this->blocker()->undo($block, self::STAFF)['status']);
    }

    private static function meta(string $table, string $column, int $id, string $key, ?string $value): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}{$table} WHERE {$column} = %d AND meta_key = %s", $id, $key));
        if ($value !== null) {
            $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->prefix}{$table} ({$column}, meta_key, meta_value) VALUES (%d, %s, %s)", $id, $key, $value));
        }
    }

    // ── the same file elsewhere ──────────────────────────────────────

    public function testTheSameFileIsFoundUnderOtherNames(): void
    {
        $this->store('groups/12/photos/' . str_repeat('1', 32) . '.jpg', 'the picture');
        $this->store('uploads/2027/01/cover-0123456789abcdef.jpg', 'the picture');
        $this->store('users/8/photos/' . str_repeat('2', 32) . '.jpg', 'same length');
        $this->store('uploads/2027/01/staking-guide.jpg', 'the picture');
        $block = (string) $this->blocker()->block(self::address(), 0, self::STAFF)['block'];

        $same = $this->blocker()->sameElsewhere($block);

        self::assertTrue($same['complete']);
        self::assertSame([
            '/wp-content/peepso/groups/12/photos/' . str_repeat('1', 32) . '.jpg',
            '/wp-content/uploads/2027/01/cover-0123456789abcdef.jpg',
        ], $same['addresses']);
        self::assertSame(PictureBlockService::BLOCKED, $this->blocker()->block($same['addresses'][0], 0, self::STAFF)['status']);
        self::assertSame(['addresses' => [], 'complete' => true], $this->blocker()->sameElsewhere(str_repeat('a', 32)));
    }

    // ── the server by itself ─────────────────────────────────────────

    private function request(string $place, bool $passed = true, int $status = 200, string $contact = ''): void
    {
        $GLOBALS['__rr']['reply'] = ['code' => $status, 'body' => json_encode(['success' => $passed, 'action' => 'removal-request', 'hostname' => 'app.bcc.test', 'error-codes' => []])];
        $requests = new RemovalRequestRepository();
        $answer   = (new RemovalRequestService($requests, new RemovalRequestMailer($requests), $this->blocker()))->submit(['kind' => 'intimate_picture', 'place' => $place, 'contact' => $contact, 'captcha_token' => 'token']);
        self::assertSame(['number'], array_keys($answer), 'the answer never says what happened to the picture');
    }

    public function testARequestThatPassedTheBotCheckBlocksItsPictureAtOnce(): void
    {
        global $wpdb;
        $this->request('It is here: ' . self::address());

        self::assertCount(1, $this->web());
        $row = self::rows()[0];
        self::assertSame('0', $row['blocked_by']);
        self::assertSame($wpdb->get_var('SELECT id FROM ' . TableRegistry::removalRequests()), $row['request_id']);
        self::assertStringNotContainsString(self::PHOTO, (string) json_encode(Logger::$lines), 'no log names the picture');
    }

    public function testAPostOfWhichOnePictureIsOfflineAlreadyNeedsThatBlockToo(): void
    {
        global $wpdb;
        $this->postWithTwoPhotos();
        $this->request(self::address());
        $this->request('https://app.bcc.test/post/900');

        $ids    = array_map('intval', $wpdb->get_col('SELECT id FROM ' . TableRegistry::removalRequests() . ' ORDER BY id'));
        $blocks = (new BlockedFileRepository())->blocksFor($ids);
        self::assertSame([[4, 1]], array_map(static fn (array $block): array => [$block['files'], $block['others']], $blocks[$ids[0]]));
        self::assertSame([[4, 1], [1, 0]], array_map(static fn (array $block): array => [$block['files'], $block['others']], $blocks[$ids[1]]));
    }

    public function testWithoutAPassedBotCheckTheServerBlocksNothing(): void
    {
        $before = $this->web();

        $this->request(self::address(), false);
        $this->request(self::address(), true, 500);
        $this->request('https://bcc.test/u/somebody');

        self::assertSame($before, $this->web());
    }

    public function testTheServerStopsAtItsCeilingAndAPersonDoesNot(): void
    {
        for ($i = 0; $i <= PictureBlockService::AUTOMATIC_PER_HOUR; $i++) {
            $this->store('users/8/photos/' . sprintf('%032x', $i) . '.jpg', "picture {$i}");
        }
        for ($i = 0; $i <= PictureBlockService::AUTOMATIC_PER_HOUR; $i++) {
            $this->request(self::ROOT . 'peepso/users/8/photos/' . sprintf('%032x', $i) . '.jpg');
            // The same one again, and one that isn't there, use nothing up.
            $this->request(self::ROOT . 'peepso/users/8/photos/' . sprintf('%032x', $i % PictureBlockService::AUTOMATIC_PER_HOUR) . '.jpg');
        }

        self::assertCount(PictureBlockService::AUTOMATIC_PER_HOUR, self::rows());
        $last = sprintf('%032x', PictureBlockService::AUTOMATIC_PER_HOUR);
        self::assertArrayHasKey("users/8/photos/{$last}.jpg", $this->web());

        self::assertSame(PictureBlockService::BLOCKED, $this->blocker()->block(self::ROOT . "peepso/users/8/photos/{$last}.jpg", 0, self::STAFF)['status']);
    }

    public function testTheServerAsksForItsCeilingBeforeItReadsAFile(): void
    {
        $file = $this->base . '/web/users/7/photos/' . self::ANOTHER . '.jpg';
        $GLOBALS['__rr']['before']['picture_block:server'] = static fn () => unlink($file);

        // The file goes at that moment: whoever reads it afterwards fails.
        self::assertSame(PictureBlockService::FAILED, $this->blocker()->block(self::address(self::ANOTHER), 0, 0)['status']);
    }

    public function testTheMailIsQueuedBeforeThePictureGoes(): void
    {
        $seen = null;
        $GLOBALS['__rr']['before'][RemovalRequestMailer::HOOK] = function () use (&$seen): void {
            $seen = count($this->web());
        };

        $this->request(self::address(), contact: 'person@example.test');

        self::assertSame(5, $seen, 'every picture was still there');
        self::assertCount(1, $this->web());
    }

    public function testNoErrorOfTheBlockReachesTheSender(): void
    {
        // A folder that is no text breaks the service in the middle.
        $broken = new PictureBlockService(new BlockedFileRepository(), ClosedFolder::at($this->base . '/closed', $this->base . '/web'), ['users' => null]);

        $broken->blockForRequest(5, self::address());

        self::assertStringContainsString('could not be blocked', (string) json_encode(Logger::$lines));
        self::assertCount(5, $this->web());
    }

    public function testAFailureOfTheBlockLosesNoRequest(): void
    {
        global $wpdb;
        $wpdb->failQueriesMatching = '/bcc_blocked_files/';

        $this->request(self::address());

        self::assertSame('1', $wpdb->get_var('SELECT COUNT(*) FROM ' . TableRegistry::removalRequests()));
        self::assertArrayHasKey('users/7/photos/' . self::PHOTO . '.jpg', $this->web());
        self::assertStringContainsString('not every file', (string) json_encode(Logger::$lines));
    }
}
