<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Whoever becomes a page's owner stops watching it, and so do the members in
 * a block with them (PeepSoIntegration::endWatchesAgainstOwner()).
 *
 * There is no one place that every owner change passes, so this names every
 * place in the code that sets a post's author. A new one makes it fail: if
 * it can give an existing page an owner, it has to end those watches too.
 */
#[Group('unit')]
final class PageOwnerChangeEndsWatchesTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../';

    private const INTEGRATION = 'app/Domain/Core/Integration/PeepSoIntegration.php';

    /** file => places in it, comments left out */
    private const AUTHOR_WRITES = [
        'app/Domain/Core/Integration/PeepSoIntegration.php'          => 3, // the claim, the release (to nobody), the swap's call
        'app/Domain/Core/Repositories/PeepSoQueryRepository.php'     => 2, // the swap's own statement
        'app/Domain/Core/Services/AnnouncementWriteService.php'      => 1, // a new announcement, no page
        'app/Domain/Core/Services/BlogCoverImageWriter.php'          => 1, // a new picture, no page
        'app/Domain/Core/Services/Feed/ActivityStreamWriter.php'     => 1, // a new post, no page
        'app/Domain/Core/Services/ProfilePostService.php'            => 1, // a new post, no page
        'app/Domain/Onchain/Services/ValidatorPageMinter.php'        => 1, // a new page, owned by nobody
    ];

    public function testEveryPlaceThatSetsAnAuthorIsKnown(): void
    {
        $found = [];
        foreach (['app', 'includes'] as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                $places = preg_match_all(
                    '/[\'"]post_author[\'"]\s*(=>|\]\s*=[^=])|->post_author\s*=[^=]|\bSET\s+(\w+\.)?post_author\b|\bcompareAndSetPageAuthor\(/',
                    php_strip_whitespace($file->getPathname())
                );
                if ($places > 0) {
                    $path         = str_replace('\\', '/', substr($file->getPathname(), strlen(self::ROOT)));
                    $found[$path] = $places;
                }
            }
        }
        ksort($found);

        self::assertSame(self::AUTHOR_WRITES, $found, 'a new way to set an author: can it give an existing page an owner? Then it ends the watches too');
    }

    /** @return iterable<string, array{0: string}> */
    public static function ownerChanges(): iterable
    {
        yield 'a claim, by wallet or by a staff link' => ['onPageClaimed'];
        yield 'a claim sent again'                    => ['onClaimFollowersDrain'];
        yield 'one owner after another'               => ['swapClaimedPageOwner'];
        yield 'another author in the page editor'     => ['handleOwnerChange'];
    }

    #[DataProvider('ownerChanges')]
    public function testItEndsTheWatches(string $method): void
    {
        $src = (string) file_get_contents(self::ROOT . self::INTEGRATION);

        self::assertSame(1, preg_match('/function ' . $method . '\(.*?\R    \}\R/s', $src, $body));
        self::assertStringContainsString('self::endWatchesAgainstOwner($pageId, ', $body[0]);
    }
}
