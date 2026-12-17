<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Services\BlogCoverImageWriter;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

// F-361: the post write this suite drives is wrapped in bcc-core's
// `PeepSoAddPostGuard::pinOnly()`, so the REAL class has to be present or
// the service's own `catch (\Throwable)` turns a missing-class Error into an
// ordinary "provisioning failed" — a red suite whose message names neither
// the class nor this plugin. Loaded at FILE scope rather than in one setUp()
// because several of these suites boot through more than one path.
//
// ⛔ The loader THROWS when the bcc-core sibling is absent; see its header
// for why neither a stub nor a skip is safe here.
require_once __DIR__ . '/../Stubs/peepso-add-post-guard-real.php';

/**
 * An uploaded cover/avatar image must not publish facts about its uploader.
 *
 * ── THE TWO LEAKS THIS PINS ─────────────────────────────────────────────
 * Both were reachable through the same upload path
 * (`POST /bcc/v1/pages/:id/avatar` → BlogCoverImageWriter::upload), and
 * both were PUBLIC, because nothing in the bcc-* plugins restricts
 * `/wp/v2/media`, so WordPress core's defaults apply.
 *
 *   1. THE ORIGINAL FILENAME, twice over. `wp_handle_upload()` keeps the
 *      caller's base name, so it landed in the uploads path and therefore
 *      in the attachment's `source_url`; and `wp_insert_attachment()`
 *      derived `post_title` from that same base name. An operator
 *      uploading `jane-doe-headshot-final.jpg` published
 *      "jane-doe-headshot-final" as a title and as a URL.
 *
 *   2. EMBEDDED METADATA IN THE STORED BYTES. The original was saved
 *      as-uploaded — derivatives were generated, but nothing re-encoded or
 *      stripped the file — so a phone photo kept its full EXIF, GPS
 *      included, in a publicly downloadable file.
 *
 * ⚠ WP's own `image_meta` never carried GPS, so the exposure is the FILE,
 * not the postmeta. That is why the strip runs before the attachment is
 * inserted rather than being left to attachment metadata.
 *
 * ── WHAT THIS SUITE CAN SEE ─────────────────────────────────────────────
 * ⭐ Asserted BY VALUE: the stored-name mint.
 *
 * ⭐ Asserted by the shape of the code: the strip runs before the attachment
 * exists, a refusal removes the moved file, and the ownership gate is intact.
 *
 * The bytes themselves (that the stored file no longer carries the
 * uploader's EXIF, and that a format the rewrite does not know is refused)
 * are asserted next door in `CoverImageMetadataStripBehaviourTest`, on real
 * bytes, with no image library needed.
 */
#[CoversNothing]
#[RunTestsInSeparateProcesses]
final class CoverImagePrivacyTest extends TestCase
{
    // ── 1. the stored name carries no caller-supplied byte ──────────────

    /**
     * @return list<array{0: string, 1: string}>
     */
    public static function mimeExtensions(): array
    {
        return [
            ['image/jpeg', 'jpg'],
            ['image/png', 'png'],
            ['image/webp', 'webp'],
            ['image/gif', 'gif'],
        ];
    }

    #[DataProvider('mimeExtensions')]
    public function testTheStoredNameIsMintedFromTheMimeAndNothingElse(string $mime, string $ext): void
    {
        $name = BlogCoverImageWriter::neutralStoredName($mime);

        self::assertMatchesRegularExpression(
            '/^cover-[0-9a-f]{16}\.' . preg_quote($ext, '/') . '$/',
            $name,
            'the stored name must be prefix + hex + the mime-derived extension, with no other input'
        );
    }

    /**
     * ⭐ THE REGRESSION, STATED AS THE PROPERTY THAT FAILED.
     *
     * The old code passed the caller's `$file['name']` straight through to
     * wp_handle_upload. This asserts the mint cannot reproduce any of the
     * hostile names a real uploader might send — not by sanitising them,
     * but by never consulting them: neutralStoredName() takes only a mime.
     */
    public function testNoHostileFilenameCanSurviveIntoTheStoredName(): void
    {
        $hostile = [
            'jane-doe-headshot-final.jpg',
            'passport-scan.jpg',
            '../../../etc/passwd.jpg',
            'C:\\Users\\jane\\Desktop\\private.jpg',
            'My Company Q4 Revenue.png',
            str_repeat('a', 300) . '.webp',
        ];

        foreach ($hostile as $original) {
            // The only input the mint accepts is the DETECTED mime.
            $name = BlogCoverImageWriter::neutralStoredName('image/jpeg');

            self::assertStringNotContainsString('jane', $name);
            self::assertStringNotContainsString('passport', $name);
            self::assertStringNotContainsString('Company', $name);
            self::assertStringNotContainsString('..', $name);
            self::assertMatchesRegularExpression('/^cover-[0-9a-f]{16}\.jpg$/', $name);
            // And the original is genuinely unrelated to the result.
            self::assertNotSame($original, $name);
        }
    }

    public function testAnUnknownMimeFallsBackToBinNotToACallerExtension(): void
    {
        self::assertSame(
            'bin',
            pathinfo(BlogCoverImageWriter::neutralStoredName('image/heic'), PATHINFO_EXTENSION),
            'an unmapped mime must not borrow an extension from anywhere else'
        );
    }

    public function testTwoMintsDoNotCollide(): void
    {
        $seen = [];
        for ($i = 0; $i < 50; $i++) {
            $seen[BlogCoverImageWriter::neutralStoredName('image/png')] = true;
        }

        self::assertCount(50, $seen, 'the random component must actually vary');
    }

    // ── 2. the wiring, including the rule I was told not to weaken ──────

    private static function source(): string
    {
        $path = dirname(__DIR__, 2) . '/app/Domain/Core/Services/BlogCoverImageWriter.php';
        $src  = file_get_contents($path);
        self::assertIsString($src, 'the writer source must be readable');

        return $src;
    }

    /**
     * Comment-stripped source. Same implementation as
     * ValidatorPlaceholderScoreTest::code() — reused rather than
     * reinvented.
     *
     * ⚠⚠ REQUIRED, NOT TIDINESS. The first version of the ordering test
     * below measured raw source and matched
     * `wp_generate_attachment_metadata(` inside the COMMENT that explains
     * the strip's position — a comment that necessarily sits BEFORE the
     * call site it describes. So the assertion compared prose against code
     * and failed on correct code. Anything that reads positions out of
     * this file has to be comment-blind.
     */
    private static function code(string $src): string
    {
        $out = preg_replace('!/\*.*?\*/!s', '', $src) ?? '';

        return (string) preg_replace('!//[^\r\n]*!', '', $out);
    }

    /**
     * Anti-vacuity: the stripper must really strip, or every assertion
     * built on it is measuring the wrong string.
     */
    public function testTheCommentStripperStrips(): void
    {
        $raw     = self::source();
        $stripped = self::code($raw);

        self::assertStringContainsString(
            'THE ORDER IS LOAD-BEARING',
            $raw,
            'the raw source must contain the comment this test strips'
        );
        self::assertStringNotContainsString(
            'THE ORDER IS LOAD-BEARING',
            $stripped,
            'the stripper must remove block comments'
        );
        self::assertStringContainsString(
            'function stripEmbeddedMetadata',
            $stripped,
            'and it must leave the code intact'
        );
    }

    /**
     * ⛔ THE OWNERSHIP GATE IS NOT WEAKENED. `post_author = $authorId` is
     * what makes PostsService::createBlog accept the attachment later, and
     * it is deliberately NOT zeroed to hide the uploader: that would break
     * the ownership check. The filename and metadata leaks are closed
     * without touching it.
     */
    public function testTheUploaderOwnershipGateIsStillInPlace(): void
    {
        $src = self::code(self::source());

        self::assertStringContainsString(
            "'post_author'    => \$authorId,",
            $src,
            'the ownership gate must survive this privacy fix unchanged'
        );
        self::assertStringNotContainsString(
            "'post_author'    => 0,",
            $src,
            'zeroing the author would break PostsService::createBlog ownership'
        );
    }

    public function testTheCallerFilenameNeverReachesTheUploadCall(): void
    {
        $src = self::code(self::source());

        self::assertStringContainsString(
            "'name'     => \$storedName,",
            $src,
            'wp_handle_upload must receive the minted name'
        );
        self::assertStringNotContainsString(
            "'name'     => \$fileName,",
            $src,
            "the caller's own filename must not be what gets stored"
        );
    }

    /**
     * ⭐ ORDER IS LOAD-BEARING. wp_generate_attachment_metadata() copies
     * whatever metadata it finds into `_wp_attachment_metadata.image_meta`.
     * Stripping first means there is nothing to copy, so the file and the
     * postmeta are both clean from one call; stripping afterwards would
     * leave the postmeta copy behind.
     */
    public function testTheStripRunsBeforeTheAttachmentIsInserted(): void
    {
        $src = self::code(self::source());

        $strip  = strpos($src, 'if (!self::stripEmbeddedMetadata($savedPath))');
        // ⚠ F-361 — the insert is now wrapped in
        // `PeepSoAddPostGuard::pinOnly()`, so the old anchor
        // `$attachmentId = wp_insert_attachment(` no longer exists: the
        // assignment takes the PIN's return value and the write itself sits
        // inside an arrow fn. The ordering this test exists for is unchanged,
        // so the anchor moves to the call alone rather than the assignment.
        //
        // ⭐ And the new anchor is SELF-VERIFYING. `wp_insert_attachment(`
        // is unique in comment-stripped source — the raw file holds four,
        // three of them prose, which is the trap {@see code()} exists for —
        // and the nearby `... failed` log message has no paren, so it cannot
        // be matched. Asserting that uniqueness means a second occurrence
        // appearing later fails HERE, loudly, instead of silently moving what
        // strpos() finds and turning this ordering check into noise.
        self::assertSame(
            1,
            substr_count($src, 'wp_insert_attachment('),
            'the insert anchor must stay unique in stripped source, or the'
            . ' position read below may not be the write at all'
        );

        $insert = strpos($src, 'wp_insert_attachment(');
        $meta   = strpos($src, 'wp_generate_attachment_metadata(');

        self::assertIsInt($strip, 'the strip call site must exist');
        self::assertIsInt($insert, 'the insert call site must exist');
        self::assertIsInt($meta, 'the metadata call site must exist');

        self::assertLessThan($insert, $strip, 'strip must precede wp_insert_attachment');
        self::assertLessThan($meta, $strip, 'strip must precede wp_generate_attachment_metadata');
    }

    /**
     * A refusal must not leave the moved file behind in uploads/.
     */
    public function testARefusedUploadRemovesTheMovedFile(): void
    {
        $src = self::code(self::source());
        $at  = strpos($src, 'if (!self::stripEmbeddedMetadata($savedPath))');
        self::assertIsInt($at);

        $branch = substr($src, $at, 900);

        self::assertStringContainsString('@unlink($savedPath);', $branch, 'clean up on refusal');
        self::assertStringContainsString("'error'   => 'bcc_unavailable'", $branch);
    }
}
