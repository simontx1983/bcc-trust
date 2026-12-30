<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\AttachmentUsageRepository;
use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Repositories\HiddenActivityRepository;
use BCC\Trust\Core\Repositories\PeepSoActivityWriter;
use BCC\Trust\Core\Services\Feed\BlogStatusTransitionHandler;
use BCC\Trust\Core\Services\PostsService;
use BCC\Trust\Core\Services\StoredPictureRemovalService;
use BCC\Trust\Core\Announcements\AnnouncementPostType;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoActivitiesTable.php';

/**
 * The pictures in an article's text go with the article, or with the edit that
 * takes them out, and never while anything else still shows them. Plus: an edit
 * writes the activity row a publish could not.
 *
 * Real: every row, updateBlog(), the removal service, the usage and lookup
 * queries, the status handler and the activity row writer. Doubled: WordPress's
 * own functions, which work on the real rows.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(StoredPictureRemovalService::class)]
#[CoversClass(AttachmentUsageRepository::class)]
#[CoversClass(PostsService::class)]
final class ArticleTextPicturesIntegrationTest extends TestCase
{
    private const AUTHOR = 979101;
    private const OTHER  = 979102;

    private const FOLDER = 'https://cms.example.test/wp-content/uploads/2026/12/';

    /** @var list<int> */
    private array $postIds = [];

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/article-text-pictures-stubs.php';

        $GLOBALS['__bcc_actions']             = [];
        $GLOBALS['__bcc_listeners']           = [];
        $GLOBALS['__bcc_deleted_attachments'] = [];
        $GLOBALS['__bcc_current_user']        = self::AUTHOR;
        $this->buildTables();

        // The listeners Plugin.php registers for these three hooks.
        $pictures = Plugin::instance()->storedPictureRemovalService();
        add_action('bcc_post_deleted', static function ($viewer, $act, $mode, $postId) use ($pictures): void {
            $pictures->onPostRemoved((int) $postId);
        }, 40, 4);
        add_action('before_delete_post', static function ($postId, $post) use ($pictures): void {
            if ($post->post_type === StoredPictureRemovalService::POST_TYPE) {
                $pictures->onPostRemoved((int) $postId);
            }
        }, 10, 2);
        $handler = new BlogStatusTransitionHandler(new PeepSoActivityWriter());
        add_action('transition_post_status', [$handler, 'handle'], 10, 3);
        add_action('bcc_blog_post_created', [Plugin::instance()->activityStreamWriter(), 'handleBlogPostCreated'], 10, 2);

        Logger::reset();
    }

    /** Only this suite's own rows; the shared schema is left alone. */
    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $in = implode(',', array_merge([0], $this->postIds));
        $wpdb->query("DELETE FROM {$wpdb->prefix}bcc_hidden_activities WHERE act_id IN (SELECT act_id FROM {$wpdb->prefix}peepso_activities WHERE act_external_id IN ({$in}))");
        $wpdb->query("DELETE FROM {$wpdb->prefix}peepso_activities WHERE act_external_id IN ({$in})");
        $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$in})");
        $wpdb->query("DELETE FROM {$wpdb->posts} WHERE ID IN ({$in})");
        $wpdb->query('DELETE FROM ' . bcc_onchain_operator_profiles_table() . ' WHERE user_id = ' . self::OTHER);
        $wpdb->query('DELETE FROM ' . DisputeRepository::disputes_table() . ' WHERE reporter_id = ' . self::OTHER);
        unset($GLOBALS['__bcc_current_user']);
    }

    // ── The article is deleted ───────────────────────────────────────────

    public function testPermanentDeletionRemovesTheAuthorsPicturesInItsText(): void
    {
        $full    = $this->upload('a');
        $resized = $this->upload('b');
        $scaled  = $this->upload('c', file: '-scaled.jpg');
        $excerpt = $this->upload('d');
        $cover   = $this->upload('e');
        $unnamed = $this->upload('f');
        $article = $this->article(
            self::image('a') . ' twice ' . self::image('a') . "\n" . self::image('b', '-300x200.jpg') . ' [c](' . self::address('c') . ')',
            excerpt: self::image('d')
        );
        set_post_thumbnail($article, $cover);

        self::assertNotFalse(wp_delete_post($article, true));

        self::assertNull(get_post($article));
        $this->assertDeleted([$full, $resized, $scaled, $excerpt, $cover]);
        self::assertNotNull(get_post($unnamed), 'an upload the text does not name is not touched');
    }

    /** @return array<string, array{string}> */
    public static function reversibleMoves(): array
    {
        return ['draft' => ['draft'], 'trash' => ['trash']];
    }

    /** The trash here is the one of wp-admin: the status alone, without the app's delete event. */
    #[DataProvider('reversibleMoves')]
    public function testADraftOrTheTrashRemovesNothingUntilThePermanentDeletion(string $status): void
    {
        $inText  = $this->upload('a');
        $cover   = $this->upload('b');
        $article = $this->article(self::image('a'));
        set_post_thumbnail($article, $cover);

        $status === 'trash' ? wp_trash_post($article) : wp_update_post(['ID' => $article, 'post_status' => $status]);

        self::assertSame($status, get_post($article)->post_status);
        $this->assertDeleted([]);

        wp_delete_post($article, true);
        $this->assertDeleted([$inText, $cover]);
    }

    /** @return array<string, array{int}> */
    public static function whoDeletes(): array
    {
        return ['the author' => [self::AUTHOR], 'staff' => [self::OTHER]];
    }

    /** The cover and the text's pictures go together, also when the cover is pasted into the text. */
    #[DataProvider('whoDeletes')]
    public function testADeleteInTheAppRemovesTheCoverAndTheTextsPicturesAtOnce(int $viewer): void
    {
        $inText   = $this->upload('a');
        $cover    = $this->upload('b');
        $excerpt  = $this->upload('c');
        $shared   = $this->upload('d');
        $article  = $this->article(self::image('a') . self::image('b') . self::image('d'), excerpt: self::image('c'));
        $this->article(self::image('d'), 'trash');
        set_post_thumbnail($article, $cover);

        $this->deleteInTheApp($article, $viewer);

        self::assertSame('trash', get_post($article)->post_status);
        $this->assertDeleted([$inText, $cover, $excerpt]);
        self::assertNotNull(get_post($shared), 'another trashed article still names it');

        // Emptying the trash later finds nothing left to remove.
        self::assertNotFalse(wp_delete_post($article, true));
        $this->assertDeleted([$inText, $cover, $excerpt]);
    }

    /** What the moderation queue does to a reported article: the row's access, never the post. */
    public function testAHiddenArticleKeepsItsPictures(): void
    {
        $this->upload('a');
        $article = $this->article(self::image('a'));
        $actId   = (new PeepSoActivityWriter())->insert(self::AUTHOR, self::AUTHOR, 'blog', $article);
        self::assertGreaterThan(0, $actId);

        self::assertTrue((new HiddenActivityRepository())->add($actId, self::OTHER, 'admin_action', 0));
        self::assertTrue((new HiddenActivityRepository())->exists($actId), 'control: hidden');

        $this->assertDeleted([]);
    }

    #[DataProvider('failingReads')]
    public function testAFailedReadDuringADeleteInTheAppKeepsThePicture(string $read, string $log): void
    {
        global $wpdb;
        $inText  = $this->upload('a');
        $article = $this->article(self::image('a'));

        $wpdb->failQueriesMatching = $read;
        $this->deleteInTheApp($article, self::AUTHOR);
        self::assertGreaterThan(0, $wpdb->injectedFailures, 'control: the read did fail');
        $wpdb->clearFaultInjection();

        self::assertSame('trash', get_post($article)->post_status);
        $this->assertDeleted([]);
        self::assertSame(1, $this->logged($log));

        // The permanent deletion finishes it.
        wp_delete_post($article, true);
        $this->assertDeleted([$inText]);
    }

    public function testOnlyTheAuthorsOwnUploadsGo(): void
    {
        $foreign  = $this->upload('a', self::OTHER);
        $attached = $this->upload('b');
        $GLOBALS['wpdb']->update($GLOBALS['wpdb']->posts, ['post_parent' => 12], ['ID' => $attached]);
        $article  = $this->article(self::image('a') . self::image('b') . ' ![x](https://elsewhere.example/cover-photo.jpg)');

        wp_delete_post($article, true);

        self::assertNull(get_post($article));
        $this->assertDeleted([]);
        self::assertNotNull(get_post($foreign));
    }

    public function testAnotherKindOfPostLosesNoPictureNamedInItsText(): void
    {
        $this->upload('a');
        $status = $this->row('peepso-post', self::image('a'));

        wp_delete_post($status, true);

        self::assertNull(get_post($status));
        $this->assertDeleted([]);
    }

    public function testMorePicturesThanAreHandledAtOnceAreKeptAndLogged(): void
    {
        $text = '';
        for ($i = 0; $i < 51; $i++) {
            $name = sprintf('cover-%016x', $i);
            $this->uploadNamed($name, self::AUTHOR, $name . '.jpg');
            $text .= '![](' . self::FOLDER . $name . ".jpg)\n";
        }
        $article = $this->article($text);

        wp_delete_post($article, true);

        self::assertCount(50, $GLOBALS['__bcc_deleted_attachments']);
        self::assertSame(1, $this->logged('the rest are kept'));
    }

    // ── Still used elsewhere ─────────────────────────────────────────────

    /** @return array<string, array{string}> */
    public static function otherUses(): array
    {
        return array_combine($uses = [
            'published article', 'draft', 'trashed article', 'resized in an article', 'excerpt of an article', 'comment text',
            'comment picture', 'cover of an article', 'page picture', 'announcement', 'announcement summary', 'operator logo',
            'evidence of a dispute', 'evidence through an image proxy',
        ], array_map(static fn (string $u): array => [$u], $uses));
    }

    #[DataProvider('otherUses')]
    public function testAPictureUsedAnywhereElseIsKept(string $use): void
    {
        global $wpdb;
        // Stored as WordPress stores a large upload, so the attachment's own file name is in no text.
        $picture = $this->upload('a', file: '-scaled.jpg');
        $image   = self::image('a');
        $user    = 0;
        match ($use) {
            'published article'     => $user = $this->article($image, author: self::OTHER),
            'draft'                 => $user = $this->article($image, 'draft'),
            'trashed article'       => $user = $this->article($image, 'trash'),
            'resized in an article' => $user = $this->article(self::image('a', '-1024x768.jpg')),
            'excerpt of an article' => $user = $this->article('body', excerpt: $image),
            'comment text'          => $user = $this->row('peepso-comment', $image),
            'comment picture'       => update_post_meta($user = $this->row('peepso-comment', 'x'), CommentRepository::MEDIA_META_KEY, (string) json_encode(['type' => 'photo', 'attachment_id' => $picture])),
            'cover of an article'   => set_post_thumbnail($user = $this->article('body'), $picture),
            'page picture'          => set_post_thumbnail($user = $this->row('peepso-page', ''), $picture),
            'announcement'          => $user = $this->row(AnnouncementPostType::POST_TYPE, $image),
            'announcement summary'  => $user = $this->row(AnnouncementPostType::POST_TYPE, 'body', excerpt: $image),
            'operator logo'         => self::assertNotFalse($wpdb->insert(bcc_onchain_operator_profiles_table(), ['user_id' => self::OTHER, 'bio' => '', 'logo_attachment_id' => $picture])),
            'evidence of a dispute' => $this->dispute(self::address('a')),
            'evidence through an image proxy' => $this->dispute('https://proxy.example.test/image?url=' . rawurlencode(self::address('a')) . '&w=640'),
        };
        $article = $this->article($image);

        self::assertTrue($this->edit($article, 'no picture any more')['ok'] ?? false);
        $this->assertDeleted([]);

        wp_update_post(['ID' => $article, 'post_content' => $image]);
        $this->deleteInTheApp($article, self::AUTHOR);
        $this->assertDeleted([]);

        wp_delete_post($article, true);
        self::assertNull(get_post($article), 'the article itself is deleted');
        $this->assertDeleted([]);

        // The control: with that last use gone, the same picture goes.
        if ($user > 0) {
            $wpdb->delete($wpdb->posts, ['ID' => $user]);
            $wpdb->delete($wpdb->postmeta, ['post_id' => $user]);
        } else {
            $wpdb->delete(bcc_onchain_operator_profiles_table(), ['user_id' => self::OTHER]);
            $wpdb->delete(DisputeRepository::disputes_table(), ['reporter_id' => self::OTHER]);
        }
        wp_delete_post($this->article($image), true);
        $this->assertDeleted([$picture]);
    }

    // ── A read that fails ────────────────────────────────────────────────

    /** @return array<string, array{string, string}> */
    public static function failingReads(): array
    {
        return [
            'the kind of post' => ["/_bcc_activity_module/", 'the kind of post could not be read'],
            'the lookup'       => ['/post_name IN/', 'could not be looked up'],
            'the usage check'  => ["/post_type NOT IN \('attachment', 'revision'\)/", 'usage_unreadable'],
            'the evidence links' => ['/evidence_url LIKE/', 'usage_unreadable'],
        ];
    }

    #[DataProvider('failingReads')]
    public function testAFailedReadKeepsThePictureIsLoggedAndNeverBlocksTheDeletion(string $read, string $log): void
    {
        global $wpdb;
        $this->upload('a');
        $article = $this->article(self::image('a'));

        $wpdb->failQueriesMatching = $read;
        $deleted = wp_delete_post($article, true);
        self::assertGreaterThan(0, $wpdb->injectedFailures, 'control: the read did fail');
        $wpdb->clearFaultInjection();

        self::assertNotFalse($deleted);
        self::assertNull(get_post($article));
        $this->assertDeleted([]);
        self::assertSame(1, $this->logged($log));
    }

    // ── An edit ──────────────────────────────────────────────────────────

    /** @return array<string, array{string}> */
    public static function editableStatuses(): array
    {
        return ['published' => ['publish'], 'draft' => ['draft']];
    }

    #[DataProvider('editableStatuses')]
    public function testAnEditRemovesThePictureItTookOutAndNoOther(string $status): void
    {
        $gone    = $this->upload('a');
        $this->upload('b');
        $this->upload('c');
        $article = $this->article(self::image('a') . self::image('b') . self::image('c'), $status);

        // b stays in another size, c moves to the excerpt.
        $out = $this->edit($article, self::image('b', '-300x200.jpg'), excerpt: str_pad(self::image('c'), 120, ' x'));

        self::assertTrue($out['ok'] ?? false, (string) json_encode($out));
        $this->assertDeleted([$gone]);
    }

    /** The limit counts the pictures an edit took out, not the ones that stayed. */
    public function testThePictureTakenOutOfALongArticleGoes(): void
    {
        $stays = '';
        for ($i = 0; $i < 50; $i++) {
            $stays .= '![](' . self::FOLDER . sprintf('cover-%016x', $i) . ".jpg)\n";
        }
        $gone    = $this->upload('a');
        $article = $this->article($stays . self::image('a'));

        self::assertTrue($this->edit($article, $stays)['ok'] ?? false);

        $this->assertDeleted([$gone]);
        self::assertSame(0, $this->logged('the rest are kept'));
    }

    public function testAnEditThatLeavesTheTextAloneRemovesNothing(): void
    {
        $this->upload('a');
        $article = $this->article(self::image('a'));

        self::assertTrue($this->edit($article, null, title: 'A new title')['ok'] ?? false);

        $this->assertDeleted([]);
    }

    public function testAnEditThatCouldNotBeSavedRemovesNothing(): void
    {
        global $wpdb;
        $this->upload('a');
        $article = $this->article(self::image('a'));

        $wpdb->failQueriesMatching = '/^UPDATE `?wp_posts/';
        $out = $this->edit($article, 'no picture');
        self::assertGreaterThan(0, $wpdb->injectedFailures);
        $wpdb->clearFaultInjection();

        self::assertSame('bcc_unavailable', $out['error'] ?? null);
        $this->assertDeleted([]);
    }

    public function testAPictureThatIsStillTheCoverStaysWhenItLeavesTheText(): void
    {
        $cover   = $this->upload('a');
        $article = $this->article(self::image('a'));
        set_post_thumbnail($article, $cover);

        $this->edit($article, 'no picture');
        $this->assertDeleted([]);

        // And it goes once the cover goes too.
        $this->edit($article, null, cover: 0);
        $this->assertDeleted([$cover]);
    }

    public function testOneEditThatDropsItAsCoverAndFromTheTextRemovesIt(): void
    {
        $cover   = $this->upload('a');
        $article = $this->article(self::image('a'));
        set_post_thumbnail($article, $cover);

        $this->edit($article, 'no picture', cover: 0);

        $this->assertDeleted([$cover]);
    }

    // ── Backslashes ──────────────────────────────────────────────────────

    public function testAnEditStoresTextTitleExcerptAndSidecarsExactlyAsWritten(): void
    {
        $this->upload('a');
        $article = $this->article(self::image('a'));
        $code    = "```\nprintf(\"a\\n\\\\b\"); // C:\\new \\d+\n```\n" . self::image('a');
        $title   = 'C:\\dev, "quotes" and O\'Brien';
        $excerpt = str_pad('An excerpt with \\d+ in it', 120, '.');
        $note    = "I hold \"some\", né \\ here\nand there";
        $source  = 'https://example.com/a?q=\\"é"';

        // Twice: a second save of the same words must not change them either.
        for ($i = 0; $i < 2; $i++) {
            $out = $this->edit($article, $code, $title, $excerpt, disclosure: ['tickers' => ['ATOM'], 'note' => $note], sources: [$source]);
            self::assertTrue($out['ok'] ?? false, (string) json_encode($out));

            $saved = get_post($article);
            self::assertSame($code, $saved->post_content);
            self::assertSame($title, $saved->post_title);
            self::assertSame($excerpt, $saved->post_excerpt);
            self::assertSame(['tickers' => ['ATOM'], 'note' => $note], json_decode((string) get_post_meta($article, '_bcc_blog_disclosure', true), true));
            self::assertSame([$source], json_decode((string) get_post_meta($article, '_bcc_blog_sources', true), true));
        }
        $this->assertDeleted([]);
    }

    public function testANewArticlesDisclosureAndSourcesAreStoredExactlyAsWritten(): void
    {
        $disclosure = ['tickers' => ['ATOM'], 'note' => "I hold \"some\", né \\ here\nand there"];
        $source     = 'https://example.com/a?q=\\"é"';

        $out = (new \ReflectionClass(PostsService::class))->newInstanceWithoutConstructor()->createBlog(
            self::AUTHOR,
            str_pad('An excerpt', 120, '.'),
            'body',
            disclosure: $disclosure,
            status: 'draft',
            sources: [$source]
        );

        self::assertTrue($out['ok'] ?? false, (string) json_encode($out));
        $article         = (int) $out['post_id'];
        $this->postIds[] = $article;
        self::assertSame($disclosure, json_decode((string) get_post_meta($article, '_bcc_blog_disclosure', true), true));
        self::assertSame([$source], json_decode((string) get_post_meta($article, '_bcc_blog_sources', true), true));
    }

    // ── The activity row a publish could not write ───────────────────────

    public function testAnEditWritesTheMissingRowOnceAndFiresNoPublishEvent(): void
    {
        $article = $this->articleWithoutItsRow();

        self::assertTrue($this->edit($article, 'a new text')['ok'] ?? false);
        self::assertCount(1, $this->rowsOf($article));
        $row = $this->rowsOf($article);

        self::assertTrue($this->edit($article, 'and another')['ok'] ?? false);
        self::assertSame($row, $this->rowsOf($article), 'an article that has its row keeps it');
        self::assertNotContains('bcc_blog_post_created', $GLOBALS['__bcc_actions']);
    }

    /** A lookup that failed is not "no row": the edit is saved and the article keeps the one row it has. */
    public function testAFailedRowLookupDuringAnEditWritesNoSecondRow(): void
    {
        global $wpdb;
        $article = $this->articleWithoutItsRow();
        self::assertTrue($this->edit($article, 'a new text')['ok'] ?? false);
        $row = $this->rowsOf($article);
        self::assertCount(1, $row);

        $wpdb->failQueriesMatching = '/SELECT act_id FROM \S*peepso_activities/';
        self::assertTrue($this->edit($article, 'and another')['ok'] ?? false);
        self::assertGreaterThan(0, $wpdb->injectedFailures, 'control: the lookup did fail');
        $wpdb->clearFaultInjection();

        self::assertSame($row, $this->rowsOf($article));
    }

    public function testAnEditThatMovesItToDraftWritesNoRow(): void
    {
        $article = $this->articleWithoutItsRow();

        self::assertSame('draft', $this->edit($article, 'a new text', status: 'draft')['status'] ?? null);

        self::assertSame([], $this->rowsOf($article));
        self::assertSame(0, $this->logged('not published'), 'the row writer is not asked about a draft');
    }

    /** Published without its group because the revert failed too: a row would show it outside the group. */
    public function testAnArticleThatNeverReachedItsGroupGetsNoRow(): void
    {
        $parked = $this->articleWithoutItsRow();
        update_post_meta($parked, PostsService::BLOG_PENDING_GROUP_META, '9100');
        $neverAnnounced = $this->article('body');

        $this->edit($parked, 'a new text');
        $this->edit($neverAnnounced, 'a new text');

        self::assertSame([], $this->rowsOf($parked));
        self::assertSame([], $this->rowsOf($neverAnnounced));
    }

    public function testAnUnreadableMarkerWritesNoRow(): void
    {
        global $wpdb;
        $article = $this->articleWithoutItsRow();

        $wpdb->failQueriesMatching = "/meta_key IN \('_bcc_activity_sidecar_id'/";
        self::assertTrue($this->edit($article, 'a new text')['ok'] ?? false);
        self::assertGreaterThan(0, $wpdb->injectedFailures, 'control: the read did fail');
        $wpdb->clearFaultInjection();

        self::assertSame([], $this->rowsOf($article));
    }

    // ── Fixtures ─────────────────────────────────────────────────────────

    /** Published for real, with the insert of its activity row failing. */
    private function articleWithoutItsRow(): int
    {
        global $wpdb;
        $article = $this->article('body', 'draft');
        $wpdb->failQueriesMatching = '/INSERT INTO `?\S*peepso_activities/';
        wp_update_post(['ID' => $article, 'post_status' => 'publish']);
        self::assertGreaterThan(0, $wpdb->injectedFailures, 'fixture: the insert did fail');
        $wpdb->clearFaultInjection();
        self::assertSame([], $this->rowsOf($article));
        $GLOBALS['__bcc_actions'] = [];

        return $article;
    }

    /** PostsService::deletePost() after its checks: the trash, then the event, with the viewer signed in. */
    private function deleteInTheApp(int $article, int $viewer): void
    {
        $GLOBALS['__bcc_current_user'] = $viewer;
        self::assertNotFalse(wp_trash_post($article));
        do_action('bcc_post_deleted', $viewer, 1, $viewer === self::AUTHOR ? 'owner' : 'admin', $article);
        $GLOBALS['__bcc_current_user'] = self::AUTHOR;
    }

    /**
     * @param array<string, mixed> $disclosure
     * @param list<string>|null    $sources
     * @return array<string, mixed>
     */
    private function edit(int $article, ?string $content, ?string $title = null, ?string $excerpt = null, ?int $cover = null, ?string $status = null, array $disclosure = ['__noop__' => true], ?array $sources = null): array
    {
        $service = (new \ReflectionClass(PostsService::class))->newInstanceWithoutConstructor();

        return $service->updateBlog($article, self::AUTHOR, $title, $excerpt, $content, null, null, null, $disclosure, $cover, $status, $sources);
    }

    /** The stored name of upload `a`, `b`, …: 16 hex characters, as BlogCoverImageWriter makes them. */
    private static function storedName(string $letter): string
    {
        return 'cover-' . str_repeat($letter . '1', 8);
    }

    private static function address(string $letter, string $suffix = '.jpg'): string
    {
        return self::FOLDER . self::storedName($letter) . $suffix;
    }

    private static function image(string $letter, string $suffix = '.jpg'): string
    {
        return '![a picture](' . self::address($letter, $suffix) . ')';
    }

    private function upload(string $letter, int $author = self::AUTHOR, string $file = '.jpg'): int
    {
        return $this->uploadNamed(self::storedName($letter), $author, self::storedName($letter) . $file);
    }

    private function uploadNamed(string $name, int $author, string $file): int
    {
        $id = $this->row('attachment', '', 'inherit', $author, name: $name);
        update_post_meta($id, '_wp_attached_file', '2026/12/' . $file);

        return $id;
    }

    private function article(string $content, string $status = 'publish', string $excerpt = '', int $author = self::AUTHOR): int
    {
        $id = $this->row('peepso-post', $content, $status, $author, $excerpt);
        update_post_meta($id, '_bcc_activity_module', 'blog');

        return $id;
    }

    private function row(string $type, string $content, string $status = 'publish', int $author = self::AUTHOR, string $excerpt = '', string $name = ''): int
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->posts, [
            'post_type'    => $type,
            'post_status'  => $status,
            'post_author'  => $author,
            'post_name'    => $name,
            'post_title'   => 'A title',
            'post_content' => $content,
            'post_excerpt' => $excerpt,
        ]), $wpdb->last_error);

        return $this->postIds[] = (int) $wpdb->insert_id;
    }

    /** @param list<int> $expected */
    private function assertDeleted(array $expected): void
    {
        self::assertEqualsCanonicalizing($expected, $GLOBALS['__bcc_deleted_attachments']);
    }

    /** @return list<int> */
    private function rowsOf(int $article): array
    {
        global $wpdb;

        return array_values(array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT act_id FROM {$wpdb->prefix}peepso_activities WHERE act_module_id = 204 AND act_external_id = %d",
            $article
        ))));
    }

    private function logged(string $fragment): int
    {
        return count(array_filter(
            Logger::$lines,
            static fn (array $l): bool => str_contains($l['message'] . json_encode($l['context']), $fragment)
        ));
    }

    private function buildTables(): void
    {
        global $wpdb;
        $existing = $wpdb->get_col($wpdb->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            $wpdb->posts
        ));
        $adds = [];
        foreach ([
            'post_excerpt'  => 'TEXT NULL',
            'post_parent'   => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
            'post_date_gmt' => "DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'",
        ] as $column => $definition) {
            if (!in_array($column, $existing, true)) {
                $adds[] = "ADD COLUMN {$column} {$definition}";
            }
        }
        if ($adds !== []) {
            self::assertNotFalse($wpdb->query("ALTER TABLE {$wpdb->posts} " . implode(', ', $adds)), $wpdb->last_error);
        }
        PeepSoActivitiesTable::ensure();
        require_once dirname(__DIR__, 2) . '/includes/database/schema-hidden-activities.php';
        bcc_trust_create_hidden_activities_table();

        // The installer reads DB_NAME, which wp-config defines and the harness does not.
        if (!defined('DB_NAME')) {
            define('DB_NAME', (string) $wpdb->get_var('SELECT DATABASE()'));
        }
        $disputes = DisputeRepository::disputes_table();
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $disputes)) !== $disputes) {
            DisputeRepository::install();
        }
    }

    /** A closed dispute whose evidence is this link. */
    private function dispute(string $evidence): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert(DisputeRepository::disputes_table(), [
            'vote_id'      => self::OTHER,
            'page_id'      => 1,
            'reporter_id'  => self::OTHER,
            'voter_id'     => self::AUTHOR,
            'reason'       => 'a reason',
            'evidence_url' => $evidence,
            'status'       => 'dismissed',
        ]), $wpdb->last_error);
    }
}
