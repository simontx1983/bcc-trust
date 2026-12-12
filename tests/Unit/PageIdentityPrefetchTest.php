<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\CardViewService;
use BCC\Trust\Core\Support\PageCardPrefetcher;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PageIdentityPrefetchTest extends TestCase
{
    protected function setUp(): void { require_once __DIR__ . '/../Stubs/page-identity-prefetch-stubs.php'; }

    public function testRealIdentityBatchReusesCanonicalNameAndAvatarWithoutCardControlsOrSinglePageFallbacks(): void
    {
        \PageIdentityWorld::$posts = [101 => \PageIdentityWorld::page(101), 102 => new \WP_Post(\PageIdentityWorld::page(102)), 201 => \PageIdentityWorld::page(201)];
        \PageIdentityWorld::$meta = [101 => ['_bcc_page_type' => ['validator'], '_thumbnail_id' => ['201']], 102 => ['_bcc_page_type' => ['validator']], 201 => []];
        \PageIdentityWorld::$rows = [101 => [(object) ['moniker' => 'Canonical name', 'logo_url' => 'https://example.test/imported.png']], 102 => [(object) ['moniker' => '', 'logo_url' => '']]];
        \PageIdentityWorld::$logos = [102 => 'https://example.test/fallback.png'];
        $out = PageCardPrefetcher::identitiesForPublishedPages([101 => 0, 102 => 0], 41);
        self::assertSame(['id', 'card_kind', 'name', 'handle', 'avatar_url'], array_keys($out[101]));
        self::assertSame('Canonical name', $out[101]['name']);
        self::assertSame('https://example.test/media/201/thumbnail', $out[101]['avatar_url']);
        self::assertSame('Imported title', $out[102]['name']);
        self::assertSame('https://example.test/fallback.png', $out[102]['avatar_url']);
        $names = array_column(\PageIdentityWorld::$calls, 0);
        foreach (['visibility', 'rows', 'logos', 'operators', 'profiles'] as $name) { self::assertSame(1, count(array_keys($names, $name, true)), $name); }
        self::assertCount(2, array_keys($names, 'prime', true));
    }

    public function testMissingCacheFactsMalformedTypesAndUnpublishedPostsNeverFallBackOrFabricateIdentities(): void
    {
        \PageIdentityWorld::$posts = [101 => \PageIdentityWorld::page(101), 102 => \PageIdentityWorld::page(102), 103 => \PageIdentityWorld::page(103), 104 => \PageIdentityWorld::page(104)];
        \PageIdentityWorld::$posts[103]->post_status = 'draft';
        \PageIdentityWorld::$meta = [102 => ['_bcc_page_type' => [['malformed']]], 103 => ['_bcc_page_type' => ['validator']], 104 => ['_bcc_page_type' => ['validator'], '_thumbnail_id' => ['999']]];
        self::assertSame([], PageCardPrefetcher::identitiesForPublishedPages([101 => 0, 102 => 0, 103 => 0, 104 => 0], 41));
    }

    public function testUnknownPrivacyAndAnotherViewerNeverTriggerBrandingOrControls(): void
    {
        self::assertSame([], PageCardPrefetcher::identitiesForPublishedPages([101 => 0], 42));
        self::assertSame([], \PageIdentityWorld::$calls);
        \PageIdentityWorld::$privacyUnavailable = true;
        self::assertSame([], PageCardPrefetcher::identitiesForPublishedPages([101 => 0], 41));
        self::assertSame(['visibility'], array_column(\PageIdentityWorld::$calls, 0));
    }

    public function testTheIdentityBuilderRejectsPartialBundlesWithoutSingleReads(): void
    {
        $service = (new \ReflectionClass(CardViewService::class))->newInstanceWithoutConstructor();
        self::assertNull($service->getPageIdentityForList('validator', 101, []));
        self::assertNull($service->getPageIdentityForList('validator', 101, ['posts' => [101 => new \WP_Post(\PageIdentityWorld::page(101))], 'page_types' => [101 => 'validator']]));
        self::assertSame([], \PageIdentityWorld::$calls);
    }

    public function testUnknownBrandingInTheSecondBoundedChunkDiscardsTheWholeIdentityBatch(): void
    {
        $pages = [];
        foreach (range(101, 200) as $id) {
            $pages[$id] = 0;
            \PageIdentityWorld::$posts[$id] = \PageIdentityWorld::page($id);
            \PageIdentityWorld::$meta[$id] = ['_bcc_page_type' => ['validator']];
        }
        \PageIdentityWorld::$unknownBrandingPages = [200];
        self::assertSame([], PageCardPrefetcher::identitiesForPublishedPages($pages, 41));
        $calls = array_values(array_filter(\PageIdentityWorld::$calls, static fn(array $call): bool => $call[0] === 'rows'));
        self::assertCount(2, $calls);
        foreach ($calls as $call) { self::assertCount(50, $call[1]); }
    }
}
