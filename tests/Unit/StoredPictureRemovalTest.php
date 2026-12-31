<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\AttachmentUsageRepository;
use BCC\Trust\Core\Repositories\PhotoAltRepository;
use BCC\Trust\Core\Repositories\PhotoRepository;
use BCC\Trust\Core\Services\Feed\PhotoBodyHydrator;
use BCC\Trust\Core\Services\StoredPictureRemovalService;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * When a picture stops existing, its files stop existing: a deleted photo post's files,
 * a deleted comment's picture, a replaced or removed page image or blog cover.
 *
 * ── HOW THE EVIDENCE IS GATHERED ───────────────────────────
 * Photo files are REAL files in a temp folder; the service and bcc-core's remover run for
 * real, and every case asserts the END STATE on disk: what had to go is gone, and what had to stay
 * (another member's file with the same name, a file outside the folder) is there byte for byte.
 * Uploaded pictures are a tiny in-memory WordPress (tests/Stubs/stored-picture-removal-stubs.php)
 * whose reads answer from arrays; the usage queries are answered from the same arrays, so a picture
 * "in use" is a real row the real repository finds.
 *
 * ⚠ The hooks that call the service are wired in Plugin.php, PagesEndpoint and PostsService, which a
 * unit test cannot boot: they are pinned by source text, which proves they are present and in order,
 * not that WordPress calls them.
 *
 * Subprocess-only; setUp() pulls in the stubs.
 */
#[RunTestsInSeparateProcesses]
final class StoredPictureRemovalTest extends TestCase
{
    private string $base;
    private string $users;

    /** @var list<string> */
    private array $links = [];

    protected function setUp(): void
    {
        parent::setUp();
        $tmp = realpath(sys_get_temp_dir());
        self::assertNotFalse($tmp);
        $this->base  = str_replace('\\', '/', $tmp) . '/bcc-spr-' . bin2hex(random_bytes(6));
        $this->users = $this->base . '/peepso/users';
        mkdir($this->users, 0777, true);

        $GLOBALS['__bcc_spr'] = [
            'posts' => [], 'meta' => [], 'files' => [], 'photos' => [], 'alts' => [],
            'deleted' => [], 'fail' => [], 'logs' => [], 'logo_attachments' => [],
        ];
        // PhotoBodyHydrator cleans the caption with the real bcc-core class.
        require_once CoreSibling::require('src/Feed/ActivityFeedService.php');
        // The disputes table's name.
        require_once CoreSibling::require('src/DB/DB.php');
        require_once __DIR__ . '/../Stubs/stored-picture-removal-stubs.php';
        // The stub file ran once per process: reset the wpdb error flag it carries.
        $GLOBALS['wpdb']->last_error = '';
    }

    protected function tearDown(): void
    {
        foreach ($this->links as $link) {
            if (file_exists($link) || is_link($link)) {
                @rmdir($link) || @unlink($link);
            }
        }
        self::wipe($this->base);
        parent::tearDown();
    }

    // ── A deleted photo post ─────────────────────────────────────────────

    public function testItRemovesThePostsPhotoFilesAndRowsAndNothingElse(): void
    {
        $this->photoPost(10, 7);
        $this->photo(1, 10, 7, 'abc.jpg', ['s_s' => 'abc-s.jpg', 's_m' => 'abc-m.jpg']);
        $this->file('7/photos/abc.jpg', 'main');
        $this->file('7/photos/abc.gif', 'original gif');
        $this->file('7/photos/thumbs/abc-s.jpg', 's');
        $this->file('7/photos/thumbs/abc-m.jpg', 'm');
        $this->file('7/photos/other.jpg', 'a different photo of the same member');
        $this->file('8/photos/abc.jpg', 'another member, same name');
        $this->photo(2, 99, 7, 'other.jpg', []);

        $this->service()->onPostRemoved(10);

        self::assertFileDoesNotExist($this->users . '/7/photos/abc.jpg');
        self::assertFileDoesNotExist($this->users . '/7/photos/abc.gif');
        self::assertFileDoesNotExist($this->users . '/7/photos/thumbs/abc-s.jpg');
        self::assertFileDoesNotExist($this->users . '/7/photos/thumbs/abc-m.jpg');
        self::assertFileExists($this->users . '/7/photos/other.jpg', 'a photo of another post stays');
        self::assertFileExists($this->users . '/8/photos/abc.jpg', 'another member\'s file with the same name stays');
        self::assertSame([2], array_map('intval', array_column($GLOBALS['__bcc_spr']['photos'], 'pho_id')), 'only this post\'s rows go');
        self::assertSame([1], $GLOBALS['__bcc_spr']['alts'], 'and their alt-text rows');
    }

    public function testARestoredPostComesBackWithoutAPictureNotWithABrokenOne(): void
    {
        $this->photoPost(10, 7);
        $this->photo(1, 10, 7, 'abc.jpg', []);
        $this->file('7/photos/abc.jpg', 'main');

        $this->service()->onPostRemoved(10);

        $bodies = (new PhotoBodyHydrator(new PhotoRepository(), new PhotoAltRepository()))->loadPhotoBodies([10]);
        self::assertSame('', $bodies[10]['photo_url'] ?? 'MISSING', 'no row: the body is caption-only with an empty address');
    }

    public function testARestoredPhotoOnlyPostComesBackAsAnEmptyCardNotAnError(): void
    {
        $this->photoPost(10, 7);
        $GLOBALS['__bcc_spr']['posts'][10]->post_content = ' '; // the writer pads an empty caption with one space
        $this->photo(1, 10, 7, 'abc.jpg', []);
        $this->file('7/photos/abc.jpg', 'main');

        $this->service()->onPostRemoved(10);

        $bodies = (new PhotoBodyHydrator(new PhotoRepository(), new PhotoAltRepository()))->loadPhotoBodies([10]);
        self::assertNull($bodies[10]['caption'], 'no caption and no picture: an empty card, which is what a restore shows');
        self::assertSame('', $bodies[10]['photo_url']);
    }

    public function testRemovingTwiceChangesNothing(): void
    {
        $this->photoPost(10, 7);
        $this->photo(1, 10, 7, 'abc.jpg', []);
        $this->file('7/photos/abc.jpg', 'main');
        $this->file('7/photos/keep.jpg', 'keep');

        $this->service()->onPostRemoved(10);
        $this->service()->onPostRemoved(10);

        self::assertFileExists($this->users . '/7/photos/keep.jpg');
        self::assertSame([], $GLOBALS['__bcc_spr']['photos']);
    }

    public function testARowOwnedBySomeoneElseKeepsItsFilesAndItsRow(): void
    {
        $this->photoPost(10, 7);
        $this->photo(1, 10, 8, 'abc.jpg', []);
        $this->file('8/photos/abc.jpg', 'someone else');

        $this->service()->onPostRemoved(10);

        self::assertFileExists($this->users . '/8/photos/abc.jpg');
        self::assertCount(1, $GLOBALS['__bcc_spr']['photos']);
    }

    public function testAPhotoOnRemoteStorageIsLeftAlone(): void
    {
        $this->photoPost(10, 7);
        $this->photo(1, 10, 7, 'abc.jpg', [], 'https://bucket.s3.amazonaws.com/abc.jpg', 1);
        $this->file('7/photos/abc.jpg', 'local copy');

        $this->service()->onPostRemoved(10);

        self::assertFileExists($this->users . '/7/photos/abc.jpg');
        self::assertCount(1, $GLOBALS['__bcc_spr']['photos']);
    }

    /** @return array<string, array{string}> */
    public static function unusableNames(): array
    {
        return [
            'a path climbing out' => ['../8/photos/abc.jpg'],
            'a folder part' => ['sub/abc.jpg'],
            'a leading dot' => ['.htaccess'],
            'a backslash path' => ['..\\abc.jpg'],
            'empty' => [''],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unusableNames')]
    public function testAnUnusableFileNameKeepsTheWholeRow(string $name): void
    {
        $this->photoPost(10, 7);
        $this->photo(1, 10, 7, $name, []);
        $this->file('7/photos/abc.jpg', 'main');
        $this->file('8/photos/abc.jpg', 'neighbour');
        file_put_contents($this->users . '/7/.htaccess', 'precious');

        $this->service()->onPostRemoved(10);

        self::assertFileExists($this->users . '/7/photos/abc.jpg');
        self::assertFileExists($this->users . '/8/photos/abc.jpg');
        self::assertFileExists($this->users . '/7/.htaccess');
        self::assertCount(1, $GLOBALS['__bcc_spr']['photos']);
    }

    public function testAThumbnailGivenAsAnAddressIsRemovedByItsNameAndARemoteOneIsSkipped(): void
    {
        $this->photoPost(10, 7);
        $this->photo(1, 10, 7, 'abc.jpg', ['s_s' => 'https://example.test/wp-content/peepso/users/7/photos/thumbs/abc-s.jpg', 's_m' => 'https://b.s3.amazonaws.com/abc-m.jpg']);
        $this->file('7/photos/abc.jpg', 'main');
        $this->file('7/photos/thumbs/abc-s.jpg', 's');
        $this->file('7/photos/thumbs/abc-m.jpg', 'a local file that shares the remote one\'s name');

        $this->service()->onPostRemoved(10);

        self::assertFileDoesNotExist($this->users . '/7/photos/thumbs/abc-s.jpg');
        self::assertFileExists($this->users . '/7/photos/thumbs/abc-m.jpg', 'a remote address names no local file');
        self::assertSame([], $GLOBALS['__bcc_spr']['photos']);
    }

    public function testAFileTheRemoverRefusesKeepsTheRowSoALaterRunCanFinish(): void
    {
        $this->photoPost(10, 7);
        $this->photo(1, 10, 7, 'abc.jpg', ['s_s' => 'abc-s.jpg']);
        $outside = $this->base . '/elsewhere';
        mkdir($outside . '/thumbs', 0777, true);
        file_put_contents($outside . '/thumbs/abc-s.jpg', 'precious');
        mkdir($this->users . '/7', 0777, true);
        $this->linkDir($this->users . '/7/photos', $outside);

        $this->service()->onPostRemoved(10);

        self::assertSame('precious', file_get_contents($outside . '/thumbs/abc-s.jpg'));
        self::assertCount(1, $GLOBALS['__bcc_spr']['photos'], 'the row stays, so the work is not forgotten');
    }

    public function testALinkAtTheMemberFolderIsRefusedAndTheOtherMembersFilesStay(): void
    {
        $this->photoPost(10, 5);
        $this->photo(1, 10, 5, 'abc.jpg', ['s_s' => 'abc-s.jpg']);
        $this->file('6/photos/abc.jpg', 'six');
        $this->file('6/photos/thumbs/abc-s.jpg', 'six-thumb');
        $this->linkDir($this->users . '/5', $this->users . '/6');

        $this->service()->onPostRemoved(10);

        self::assertSame('six', file_get_contents($this->users . '/6/photos/abc.jpg'));
        self::assertSame('six-thumb', file_get_contents($this->users . '/6/photos/thumbs/abc-s.jpg'));
        self::assertCount(1, $GLOBALS['__bcc_spr']['photos'], 'the row stays: nothing was removed');
    }

    public function testWithoutCoresRemoverNothingIsRemovedAndTheRowStaysWithOneWarning(): void
    {
        $this->photoPost(10, 7);
        $this->photo(1, 10, 7, 'abc.jpg', []);
        $this->file('7/photos/abc.jpg', 'main');
        $service = $this->service();
        (new PhotoRepository())->findFilesByPostId(10); // load what the service needs before the autoloaders go
        $loaders = spl_autoload_functions();
        foreach ($loaders as $loader) {
            spl_autoload_unregister($loader);
        }
        try {
            $present = class_exists('BCC\\Core\\Media\\MemberFileRemover');
            $service->onPostRemoved(10);
        } finally {
            foreach ($loaders as $loader) {
                spl_autoload_register($loader);
            }
        }
        self::assertFalse($present, 'this process has no core remover');

        self::assertFileExists($this->users . '/7/photos/abc.jpg');
        self::assertCount(1, $GLOBALS['__bcc_spr']['photos']);
        $warnings = array_filter($GLOBALS['__bcc_spr']['logs'], static fn ($l) => str_contains((string) $l, 'file remover is not loaded'));
        self::assertCount(1, $warnings);
    }

    /** @return array<string, array{string}> */
    public static function unreadableThumbLists(): array
    {
        return ['truncated' => ['{"s_s":"abc-s.jp'], 'not a list' => ['"abc-s.jpg"'], 'a number' => ['123'], 'null' => ['null']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unreadableThumbLists')]
    public function testAThumbnailListThatCannotBeReadKeepsTheRowAndRemovesNothing(string $raw): void
    {
        $this->photoPost(10, 7);
        $this->photo(1, 10, 7, 'abc.jpg', []);
        $GLOBALS['__bcc_spr']['photos'][0]['pho_thumbs'] = $raw;
        $this->file('7/photos/abc.jpg', 'main');
        $this->file('7/photos/thumbs/abc-s.jpg', 'thumb');

        $this->service()->onPostRemoved(10);

        self::assertFileExists($this->users . '/7/photos/abc.jpg', 'the main file stays too: the row is judged whole');
        self::assertFileExists($this->users . '/7/photos/thumbs/abc-s.jpg');
        self::assertCount(1, $GLOBALS['__bcc_spr']['photos']);
        self::assertStringNotContainsString('abc', implode("\n", $GLOBALS['__bcc_spr']['logs']), 'the log carries the id, never the name');
    }

    public function testAnEmptyThumbnailListMeansNoThumbnails(): void
    {
        $this->photoPost(10, 7);
        $this->photo(1, 10, 7, 'abc.jpg', []);
        $GLOBALS['__bcc_spr']['photos'][0]['pho_thumbs'] = '';
        $this->file('7/photos/abc.jpg', 'main');

        $this->service()->onPostRemoved(10);

        self::assertFileDoesNotExist($this->users . '/7/photos/abc.jpg');
        self::assertSame([], $GLOBALS['__bcc_spr']['photos']);
    }

    public function testAThumbnailWithAnOddNameKeepsTheRowAndRemovesNothing(): void
    {
        $this->photoPost(10, 7);
        $this->photo(1, 10, 7, 'abc.jpg', ['s_s' => 'abc-s.jpg', 's_m' => 'odd name;.jpg']);
        $this->file('7/photos/abc.jpg', 'main');
        $this->file('7/photos/thumbs/abc-s.jpg', 'thumb');

        $this->service()->onPostRemoved(10);

        self::assertFileExists($this->users . '/7/photos/abc.jpg');
        self::assertFileExists($this->users . '/7/photos/thumbs/abc-s.jpg');
        self::assertCount(1, $GLOBALS['__bcc_spr']['photos']);
    }

    public function testAMemberFolderThatIsGoneMeansTheFilesAreGone(): void
    {
        $this->photoPost(10, 7);
        $this->photo(1, 10, 7, 'abc.jpg', []);

        $this->service()->onPostRemoved(10);

        self::assertSame([], $GLOBALS['__bcc_spr']['photos']);
    }

    public function testAnUnreadablePhotoListRemovesNothingAndSaysSo(): void
    {
        $this->photoPost(10, 7);
        $this->photo(1, 10, 7, 'abc.jpg', []);
        $this->file('7/photos/abc.jpg', 'main');
        $GLOBALS['__bcc_spr']['fail']['photos_read'] = true;

        $this->service()->onPostRemoved(10);

        self::assertFileExists($this->users . '/7/photos/abc.jpg');
        self::assertCount(1, $GLOBALS['__bcc_spr']['photos']);
        self::assertStringContainsString('photo rows could not be read', implode("\n", $GLOBALS['__bcc_spr']['logs']));
    }

    public function testAPostThatIsNotAFeedPostIsNeverTouched(): void
    {
        $this->post(10, 'page', 7);
        $this->photo(1, 10, 7, 'abc.jpg', []);
        $this->file('7/photos/abc.jpg', 'main');

        $this->service()->onPostRemoved(10);
        $this->service()->onPostRemoved(0);
        $this->service()->onPostRemoved(404);

        self::assertFileExists($this->users . '/7/photos/abc.jpg');
        self::assertCount(1, $GLOBALS['__bcc_spr']['photos']);
    }

    public function testNothingIsLoggedWithAFileNameOrAPath(): void
    {
        $this->photoPost(10, 7);
        $this->photo(1, 10, 7, 'secret-name.jpg', []);
        $this->file('7/photos/secret-name.jpg', 'main');

        $this->service()->onPostRemoved(10);

        $logs = implode("\n", $GLOBALS['__bcc_spr']['logs']);
        self::assertStringContainsString('photo post files', $logs);
        self::assertStringNotContainsString('secret-name', $logs);
        self::assertStringNotContainsString($this->base, $logs);
    }

    // ── A blog post's cover ──────────────────────────────────────────────

    public function testADeletedBlogPostLosesItsCoverPointerAndItsOwnUnusedCover(): void
    {
        $this->post(20, StoredPictureRemovalService::POST_TYPE, 7);
        $this->upload(50, 7, 'cover-abc123.jpg');
        $GLOBALS['__bcc_spr']['meta'][20]['_thumbnail_id'] = '50';

        $this->service()->onPostRemoved(20);

        self::assertSame([50], $GLOBALS['__bcc_spr']['deleted']);
        self::assertArrayNotHasKey('_thumbnail_id', $GLOBALS['__bcc_spr']['meta'][20], 'a restored post has no pointer to a deleted file');
    }

    // ── A deleted comment's picture ──────────────────────────────────────

    public function testADeletedCommentLosesItsPictureAndThePointerToIt(): void
    {
        $this->post(30, StoredPictureRemovalService::COMMENT_TYPE, 7);
        $this->upload(51, 7, 'cover-def456.jpg');
        $GLOBALS['__bcc_spr']['meta'][30]['_bcc_comment_media'] = json_encode(['type' => 'photo', 'attachment_id' => 51]);

        $this->service()->onCommentRemoved(30);

        self::assertSame([51], $GLOBALS['__bcc_spr']['deleted']);
        self::assertArrayNotHasKey('_bcc_comment_media', $GLOBALS['__bcc_spr']['meta'][30]);
    }

    public function testAGifCommentHasNoUploadedFileToRemove(): void
    {
        $this->post(30, StoredPictureRemovalService::COMMENT_TYPE, 7);
        $GLOBALS['__bcc_spr']['meta'][30]['_bcc_comment_media'] = json_encode(['type' => 'gif', 'url' => 'https://media.giphy.com/x.gif']);

        $this->service()->onCommentRemoved(30);

        self::assertSame([], $GLOBALS['__bcc_spr']['deleted']);
        self::assertArrayNotHasKey('_bcc_comment_media', $GLOBALS['__bcc_spr']['meta'][30], 'the pointer still goes');
    }

    public function testAnItemThatIsNotACommentIsNeverTreatedAsOne(): void
    {
        $this->post(32, StoredPictureRemovalService::POST_TYPE, 7);
        $this->upload(54, 7, 'cover-ghi789.jpg');
        $GLOBALS['__bcc_spr']['meta'][32]['_bcc_comment_media'] = json_encode(['type' => 'photo', 'attachment_id' => 54]);

        $this->service()->onCommentRemoved(32);

        self::assertSame([], $GLOBALS['__bcc_spr']['deleted']);
        self::assertArrayHasKey('_bcc_comment_media', $GLOBALS['__bcc_spr']['meta'][32]);
    }

    public function testACommentWithoutAPictureIsANoOp(): void
    {
        $this->post(30, StoredPictureRemovalService::COMMENT_TYPE, 7);

        $this->service()->onCommentRemoved(30);
        $this->service()->onCommentRemoved(31);

        self::assertSame([], $GLOBALS['__bcc_spr']['deleted']);
    }

    // ── A replaced or removed image ──────────────────────────────────────

    public function testAReplacedImageIsDeletedAndTheCurrentOneIsNot(): void
    {
        $this->post(40, 'peepso-page', 3);
        $this->upload(52, 7, 'cover-old111.jpg');
        $this->upload(53, 7, 'cover-new222.jpg');
        $GLOBALS['__bcc_spr']['meta'][40]['_thumbnail_id'] = '53';

        $this->service()->onImageChanged(40, 52, 7);
        $this->service()->onImageChanged(40, 53, 7);

        self::assertSame([52], $GLOBALS['__bcc_spr']['deleted'], 'the image still pointed at is never deleted (the usage check sees the pointer)');
    }

    public function testARemovedImageIsDeleted(): void
    {
        $this->post(40, 'peepso-page', 3);
        $this->upload(52, 7, 'cover-old111.jpg');

        $this->service()->onImageChanged(40, 52, 7);

        self::assertSame([52], $GLOBALS['__bcc_spr']['deleted']);
    }

    public function testNoPreviousImageIsANoOp(): void
    {
        $this->service()->onImageChanged(40, 0, 7);
        $this->service()->onImageChanged(0, 52, 7);

        self::assertSame([], $GLOBALS['__bcc_spr']['deleted']);
    }

    // ── The proofs an uploaded picture must pass ─────────────────────────

    public function testAPictureAnotherMemberUploadedIsKept(): void
    {
        $this->upload(52, 9, 'cover-old111.jpg');

        self::assertSame(StoredPictureRemovalService::KEPT, $this->service()->releaseAttachment(52, 7));
        self::assertSame([], $GLOBALS['__bcc_spr']['deleted']);
    }

    public function testAPictureWithAParentIsKept(): void
    {
        $this->upload(52, 7, 'cover-old111.jpg');
        $GLOBALS['__bcc_spr']['posts'][52]->post_parent = 12;

        self::assertSame(StoredPictureRemovalService::KEPT, $this->service()->releaseAttachment(52, 7));
        self::assertSame([], $GLOBALS['__bcc_spr']['deleted']);
    }

    /** @return array<string, array{string}> */
    public static function notOurUploads(): array
    {
        return [
            'an imported logo' => ['validator-12-logo.png'],
            'a plain upload' => ['photo.jpg'],
            'the bare prefix' => ['cover-.jpg'],
            'no name' => [''],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notOurUploads')]
    public function testAFileThatIsNotOneOfOurUploadsIsKept(string $name): void
    {
        $this->upload(52, 7, $name);

        self::assertSame(StoredPictureRemovalService::KEPT, $this->service()->releaseAttachment(52, 7));
        self::assertSame([], $GLOBALS['__bcc_spr']['deleted']);
    }

    public function testSomethingThatIsNotAnAttachmentIsKept(): void
    {
        $this->post(60, 'post', 7);
        $GLOBALS['__bcc_spr']['files'][60] = '/x/cover-abc.jpg';

        self::assertSame(StoredPictureRemovalService::KEPT, $this->service()->releaseAttachment(60, 7));
        self::assertSame(StoredPictureRemovalService::KEPT, $this->service()->releaseAttachment(404, 7));
        self::assertSame(StoredPictureRemovalService::KEPT, $this->service()->releaseAttachment(60, 0));
        self::assertSame([], $GLOBALS['__bcc_spr']['deleted']);
    }

    public function testAPictureStillUsedElsewhereIsKept(): void
    {
        $this->upload(52, 7, 'cover-old111.jpg');
        $this->post(41, 'peepso-page', 3);
        $GLOBALS['__bcc_spr']['meta'][41]['_thumbnail_id'] = '52';

        self::assertSame(StoredPictureRemovalService::KEPT, $this->service()->releaseAttachment(52, 7));
        self::assertSame([], $GLOBALS['__bcc_spr']['deleted']);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function commentBlobs(): array
    {
        return [
            'the id followed by more fields' => [['type' => 'photo', 'attachment_id' => 52, 'width' => 1]],
            'the id as the last field' => [['type' => 'photo', 'width' => 1, 'attachment_id' => 52]],
        ];
    }

    /**
     * @param array<string, mixed> $blob
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('commentBlobs')]
    public function testAPictureAnotherCommentStillShowsIsKept(array $blob): void
    {
        $this->upload(52, 7, 'cover-old111.jpg');
        $this->post(31, StoredPictureRemovalService::COMMENT_TYPE, 7);
        $GLOBALS['__bcc_spr']['meta'][31]['_bcc_comment_media'] = json_encode($blob);

        self::assertSame(StoredPictureRemovalService::KEPT, $this->service()->releaseAttachment(52, 7));
        self::assertSame([], $GLOBALS['__bcc_spr']['deleted']);
    }

    public function testAnIdThatOnlyStartsLikeOursIsNotTheSamePicture(): void
    {
        $this->upload(52, 7, 'cover-old111.jpg');
        $this->post(31, StoredPictureRemovalService::COMMENT_TYPE, 7);
        $GLOBALS['__bcc_spr']['meta'][31]['_bcc_comment_media'] = json_encode(['type' => 'photo', 'attachment_id' => 520]);

        self::assertSame(StoredPictureRemovalService::RELEASED, $this->service()->releaseAttachment(52, 7));
    }

    public function testAPicturePastedIntoABodyByItsNameIsKept(): void
    {
        $this->upload(52, 7, 'cover-old111.jpg');
        $this->post(70, StoredPictureRemovalService::POST_TYPE, 7);
        $GLOBALS['__bcc_spr']['posts'][70]->post_content = 'see ![x](https://example.test/uploads/cover-old111.jpg)';

        self::assertSame(StoredPictureRemovalService::KEPT, $this->service()->releaseAttachment(52, 7));
        self::assertSame([], $GLOBALS['__bcc_spr']['deleted']);
    }

    public function testAPictureAnOperatorProfileUsesAsItsLogoIsKept(): void
    {
        $this->upload(52, 7, 'cover-old111.jpg');
        $GLOBALS['__bcc_spr']['logo_attachments'] = [52];

        self::assertSame(StoredPictureRemovalService::KEPT, $this->service()->releaseAttachment(52, 7));
        self::assertSame([], $GLOBALS['__bcc_spr']['deleted']);
    }

    /** @return array<string, array{string}> */
    public static function evidenceLinks(): array
    {
        return [
            'the picture itself'      => ['https://example.test/uploads/cover-old111.jpg'],
            'a resized version'       => ['https://example.test/uploads/cover-old111-300x200.jpg'],
            'through an image proxy'  => ['https://proxy.example.test/image?url=https%3A%2F%2Fexample.test%2Fuploads%2Fcover-old111.jpg&w=640'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('evidenceLinks')]
    public function testAPictureADisputeNamesAsEvidenceIsKept(string $url): void
    {
        $this->upload(52, 7, 'cover-old111.jpg');
        $GLOBALS['__bcc_spr']['evidence_urls'] = ['https://example.test/other', $url];

        self::assertSame(StoredPictureRemovalService::KEPT, $this->service()->releaseAttachment(52, 7));
        self::assertSame([], $GLOBALS['__bcc_spr']['deleted']);
    }

    public function testAnotherPictureAsEvidenceKeepsNothing(): void
    {
        $this->upload(52, 7, 'cover-old111.jpg');
        $GLOBALS['__bcc_spr']['evidence_urls'] = ['https://example.test/uploads/cover-old222.jpg'];

        self::assertSame(StoredPictureRemovalService::RELEASED, $this->service()->releaseAttachment(52, 7));
    }

    public function testEvidenceLinksThatCannotBeReadKeepThePicture(): void
    {
        $this->upload(52, 7, 'cover-old111.jpg');
        $GLOBALS['__bcc_spr']['fail']['evidence_read'] = true;

        self::assertSame(StoredPictureRemovalService::KEPT, $this->service()->releaseAttachment(52, 7));
        self::assertSame([], $GLOBALS['__bcc_spr']['deleted']);
    }

    public function testAnUnreadableUsageCheckKeepsThePicture(): void
    {
        $this->upload(52, 7, 'cover-old111.jpg');
        $GLOBALS['__bcc_spr']['fail']['usage_read'] = true;

        self::assertSame(StoredPictureRemovalService::KEPT, $this->service()->releaseAttachment(52, 7));
        self::assertSame([], $GLOBALS['__bcc_spr']['deleted']);
    }

    public function testAProvenPictureIsDeleted(): void
    {
        $this->upload(52, 7, 'cover-old111.jpg');

        self::assertSame(StoredPictureRemovalService::RELEASED, $this->service()->releaseAttachment(52, 7));
        self::assertSame([52], $GLOBALS['__bcc_spr']['deleted']);
    }

    public function testAnErrorInsideNeverReachesTheCaller(): void
    {
        $this->photoPost(10, 7);
        $this->photo(1, 10, 7, 'abc.jpg', []);
        $service = new StoredPictureRemovalService(new PhotoRepository(), new PhotoAltRepository(), new AttachmentUsageRepository(), static function (): string {
            throw new \RuntimeException('boom');
        });

        $service->onPostRemoved(10);

        self::assertStringContainsString('picture files not removed', implode("\n", $GLOBALS['__bcc_spr']['logs']));
    }

    // ── The wiring (source pins: present and in order, not proof WordPress calls them) ──

    public function testTheHooksAndCallSitesArePresent(): void
    {
        $root   = dirname(__DIR__, 2) . '/app/Domain/Core';
        $plugin = (string) file_get_contents($root . '/Plugin.php');
        foreach (["add_action('bcc_post_deleted', function (\$viewerId, \$actId, \$mode, \$postId) use (\$removeStoredPictures)",
                  "add_action('bcc_comment_deleted', function (\$viewerId, \$parentActId, \$commentActId, \$commentPostId) use (\$removeStoredPictures)",
                  "add_action('before_delete_post', function (\$postId, \$post = null) use (\$removeStoredPictures)"] as $needle) {
            self::assertStringContainsString($needle, $plugin);
        }

        $pages = (string) file_get_contents($root . '/REST/PagesEndpoint.php');
        self::assertSame(2, substr_count($pages, 'storedPictureRemovalService()->onImageChanged('), 'upload and remove both release the old image');
        self::assertLessThan(
            (int) strpos($pages, 'onImageChanged($pageId, $previousId, $userId);'),
            (int) strpos($pages, '$previousId   = (int) get_post_thumbnail_id($pageId);'),
            'the previous image is read BEFORE it is replaced'
        );

        $posts = (string) file_get_contents($root . '/Services/PostsService.php');
        self::assertStringContainsString('storedPictureRemovalService()->onImageChanged(', $posts);
        self::assertLessThan(
            (int) strpos($posts, "elseif (\$coverAction === 'clear')"),
            (int) strpos($posts, '$previousCoverId = $coverAction !== \'unchanged\' ? (int) get_post_thumbnail_id($postId) : 0;'),
            'the previous cover is read BEFORE it is replaced'
        );
    }

    // ── Fixtures ─────────────────────────────────────────────────────────

    private function service(): StoredPictureRemovalService
    {
        $users = $this->users;

        return new StoredPictureRemovalService(
            new PhotoRepository(),
            new PhotoAltRepository(),
            new AttachmentUsageRepository(),
            static fn (): string => $users
        );
    }

    private function post(int $id, string $type, int $author): void
    {
        $post              = new \WP_Post();
        $post->ID          = $id;
        $post->post_type   = $type;
        $post->post_author = $author;
        $GLOBALS['__bcc_spr']['posts'][$id] = $post;
        $GLOBALS['__bcc_spr']['meta'][$id]  = [];
    }

    private function photoPost(int $id, int $author): void
    {
        $this->post($id, StoredPictureRemovalService::POST_TYPE, $author);
    }

    /** @param array<string, string> $thumbs */
    private function photo(int $phoId, int $postId, int $owner, string $name, array $thumbs, string $token = '', int $stored = 0): void
    {
        $GLOBALS['__bcc_spr']['photos'][] = [
            'pho_id' => (string) $phoId, 'pho_post_id' => (string) $postId, 'pho_owner_id' => (string) $owner,
            'pho_filesystem_name' => $name, 'pho_thumbs' => json_encode($thumbs), 'pho_token' => $token === '' ? null : $token,
            'pho_stored' => (string) $stored,
        ];
    }

    private function upload(int $id, int $author, string $fileName): void
    {
        $this->post($id, 'attachment', $author);
        $GLOBALS['__bcc_spr']['files'][$id] = '/var/www/uploads/2026/12/' . $fileName;
    }

    private function file(string $relative, string $bytes): void
    {
        $path = $this->users . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $bytes);
    }

    private function linkDir(string $link, string $target): void
    {
        $this->links[] = $link;
        if (@symlink($target, $link)) {
            return;
        }
        if (DIRECTORY_SEPARATOR === '\\') {
            @exec('cmd /c mklink /J "' . str_replace('/', '\\', $link) . '" "' . str_replace('/', '\\', $target) . '" 2>&1');
            clearstatcache();
            if (file_exists($link)) {
                return;
            }
        }
        self::markTestSkipped('This host cannot make a folder link.');
    }

    private static function wipe(string $path): void
    {
        if (is_link($path)) {
            @unlink($path) || @rmdir($path);

            return;
        }
        if (is_dir($path)) {
            foreach (scandir($path) ?: [] as $name) {
                if ($name !== '.' && $name !== '..') {
                    self::wipe($path . '/' . $name);
                }
            }
            @rmdir($path);

            return;
        }
        if (file_exists($path)) {
            @unlink($path);
        }
    }
}
