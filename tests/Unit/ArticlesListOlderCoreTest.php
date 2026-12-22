<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Contracts\ActivityReadFailedException;
use BCC\Core\Feed\ActivityFeedService;
use BCC\Trust\Core\Repositories\HiddenActivityRepository;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Services\Feed\FeedHydrationPipeline;
use BCC\Trust\Core\Services\Feed\FeedRankingService;
use BCC\Trust\Core\Services\GroupContextResolver;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The articles list on a bcc-core that cannot list one kind of post yet. The
 * core stub here takes no module list by name, as that version doesn't, and
 * has a page of posts of every kind ready: none of it may be served.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ArticlesListOlderCoreTest extends TestCase
{
    public function testItIsUnavailableAndReadsNothing(): void
    {
        require_once dirname(__DIR__) . '/Stubs/secret-page-list-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/secret-page-feed-stubs.php';
        require_once CoreSibling::require('src/Contracts/ActivityReadFailedException.php');
        \bcc_spl_load_core();
        $GLOBALS['__bcc_spl'] = ['secret' => [], 'statuses' => [], 'posts' => []];
        $GLOBALS['__bcc_spf'] = ['pages' => ['' => \bcc_spf_page([\bcc_spf_item(1, 'status', 101, 42)])], 'reads' => []];

        $wpdb            = new \BccSecretPageListWpdb();
        $wpdb->other     = \Closure::fromCallable('bcc_spf_parents_sql');
        $GLOBALS['wpdb'] = $wpdb;

        try {
            (new FeedRankingService(
                new ActivityFeedService(),
                new ReputationRepository(),
                new HiddenActivityRepository(),
                new GroupContextResolver(),
                new FeedHydrationPipeline()
            ))->getArticles(0);
            self::fail('a list was served');
        } catch (ActivityReadFailedException $e) {
            self::assertStringContainsString('bcc-core', $e->getMessage());
        }

        self::assertSame([], $GLOBALS['__bcc_spf']['reads']);
    }
}
