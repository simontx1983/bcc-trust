<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\REST\PostViewBeaconEndpoint;
use BCC\Trust\Core\Services\PostViewRecorder;
use BCC\Trust\Tests\Support\CoreSibling;
use BCC\Trust\Tests\Support\PostGroupFactsWpdb;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * POST /bcc/v1/posts/views: what a request may hold, what of it is counted,
 * and that the answer never says which.
 *
 * The real endpoint, PostViewRecorder, FeedItemReportVisibility and bcc-core
 * FeedItemNormalizer. The activity read and the page rule are doubled
 * (feed-item-gate-stubs.php, announcement-page-access-stub.php), and so is
 * the write (posts-views-endpoint-stubs.php); against real SQL:
 * PostViewAudienceIntegrationTest.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PostViewsEndpointTest extends TestCase
{
    private const VIEWER = 5;
    private const AUTHOR = 6;

    private PostGroupFactsWpdb $facts;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/posts-views-endpoint-stubs.php';
        require_once __DIR__ . '/../Stubs/feed-item-gate-stubs.php';
        require_once __DIR__ . '/../Stubs/announcement-page-access-stub.php';
        require_once CoreSibling::require('src/Feed/FeedItemNormalizer.php');

        $GLOBALS['__bcc_pv'] = [
            'options' => ['bcc_post_views_enabled' => '1'],
            'throttle' => [], 'written' => [], 'routes' => [],
        ];
        // Every id from 1 to 60 is an ordinary published post of AUTHOR.
        $GLOBALS['__bcc_fig_module_by_act'] = array_fill(1, 60, '1');
        $GLOBALS['__bcc_fig_author']        = self::AUTHOR;
        $GLOBALS['__bcc_fig_viewer']        = self::VIEWER;
        $GLOBALS['__bcc_fig_batches']       = 0;
        $GLOBALS['__bcc_apa']               = ['hidden' => [], 'calls' => []];
        unset($GLOBALS['__bcc_fig_status'], $GLOBALS['__bcc_fig_hidden_acts'], $GLOBALS['__bcc_fig_author_by_act']);

        // No post here is in a community; the check reads that from the database.
        $this->facts     = new PostGroupFactsWpdb(static fn (int $id, string $key): string => '');
        $GLOBALS['wpdb'] = $this->facts;
    }

    public function testTheRouteIsRegisteredForEverybodyAndChecksItsPosts(): void
    {
        PostViewBeaconEndpoint::register();

        self::assertCount(1, $GLOBALS['__bcc_pv']['routes']);
        [$namespace, $path, $route] = $GLOBALS['__bcc_pv']['routes'][0];
        self::assertSame(['bcc/v1', '/posts/views', 'POST', '__return_true'], [$namespace, $path, $route['methods'], $route['permission_callback']]);
        self::assertSame(['views'], array_keys($route['args']));
        self::assertTrue($route['args']['views']['required']);
    }

    public function testSeveralPostsAreCountedInOneWriteEachWithItsPlace(): void
    {
        // As form fields arrive (strings) and as JSON does (numbers).
        $this->send(['feed' => ['3', '1'], 'tag' => ['2']]);
        $this->send(['feed' => [3, 1], 'tag' => [2]]);

        $day = gmdate('Y-m-d');
        self::assertSame(
            [[$day, [3 => 'feed', 1 => 'feed', 2 => 'tag']], [$day, [3 => 'feed', 1 => 'feed', 2 => 'tag']]],
            $GLOBALS['__bcc_pv']['written']
        );
    }

    public function testAPostNamedTwiceCountsOnceForTheFirstPlace(): void
    {
        $this->send(['hot' => [7, 7], 'feed' => [7, 8]]);

        self::assertSame([7 => 'hot', 8 => 'feed'], $GLOBALS['__bcc_pv']['written'][0][1]);
    }

    public function testFiftyDifferentPostsAreTheMost(): void
    {
        $fifty = range(1, 50);
        self::assertTrue($this->accepts(['feed' => $fifty]));
        self::assertTrue($this->accepts(['feed' => $fifty, 'tag' => $fifty]), 'the same fifty twice are fifty');
        self::assertFalse($this->accepts(['feed' => range(1, 51)]));
        self::assertFalse($this->accepts(['feed' => $fifty, 'tag' => [51]]), 'counted over all places');

        $this->send(['feed' => $fifty]);
        self::assertCount(50, $GLOBALS['__bcc_pv']['written'][0][1]);
        self::assertSame(1, $GLOBALS['__bcc_fig_batches'], 'the posts are read together');
        self::assertSame(1, $this->facts->factsReads, 'and so are their communities');
    }

    /** @return array<string, array{mixed}> */
    public static function malformed(): array
    {
        return [
            'nothing'                     => [null],
            'no list'                     => ['12'],
            'an empty list'               => [[]],
            'a place with no post'        => [['feed' => []]],
            'an unknown place'            => [['email' => [1]]],
            'cold start is no place'      => [['cold-start' => [1]]],
            'one unknown among known'     => [['feed' => [1], 'email' => [2]]],
            'posts without a place'       => [[[1, 2]]],
            'a place that is no list'     => [['feed' => '1']],
            'zero'                        => [['feed' => [0]]],
            'a negative number'           => [['feed' => [-4]]],
            'a negative number as text'   => [['feed' => ['-4']]],
            'text'                        => [['feed' => ['abc']]],
            'a number and text'           => [['feed' => ['12abc']]],
            'a fraction'                  => [['feed' => [1.5]]],
            'true'                        => [['feed' => [true]]],
            'a list in the list'          => [['feed' => [[1]]]],
            'one bad id among good ones'  => [['feed' => [1, 2, 'x']]],
        ];
    }

    #[DataProvider('malformed')]
    public function testAMalformedRequestIsRefusedWhole(mixed $views): void
    {
        self::assertFalse($this->accepts($views));

        $this->send($views);
        self::assertSame([], $GLOBALS['__bcc_pv']['written'], 'and nothing of it is counted');
        self::assertSame([], $GLOBALS['__bcc_pv']['throttle']);
    }

    /** Off is the default: 204 before the throttle, a read or a write. */
    public function testSwitchedOffItAnswers204AndDoesNothing(): void
    {
        foreach ([[], ['bcc_post_views_enabled' => false], ['bcc_post_views_enabled' => '0']] as $options) {
            $GLOBALS['__bcc_pv']['options'] = $options;
            self::assertFalse(PostViewRecorder::enabled());
            $this->send(['feed' => [1, 2]]);
        }

        self::assertSame([], $GLOBALS['__bcc_pv']['throttle']);
        self::assertSame([], $GLOBALS['__bcc_pv']['written']);
        self::assertSame(0, $GLOBALS['__bcc_fig_batches']);
        self::assertSame(0, $this->facts->factsReads);

        $GLOBALS['__bcc_pv']['options'] = ['bcc_post_views_enabled' => '1'];
        $this->send(['feed' => [1, 2]]);
        self::assertCount(1, $GLOBALS['__bcc_pv']['written'], 'the control: switched on');
    }

    /**
     * In 5 minutes 12 requests of a member, or 30 of a network when signed
     * out; one throttle for all posts. With no key of its own the throttle
     * takes the member, or the network when signed out.
     */
    public function testTheThrottleNamesNoPostAndOverItNothingIsCounted(): void
    {
        $this->send(['feed' => [1]]);
        $this->send(['tag' => [2, 3]]);
        $GLOBALS['__bcc_fig_viewer'] = 0;
        $this->send(['feed' => [1]]);
        self::assertSame(
            [['post_views', 12, 300], ['post_views', 12, 300], ['post_views', 30, 300]],
            $GLOBALS['__bcc_pv']['throttle']
        );

        $GLOBALS['__bcc_pv']['written'] = [];
        $GLOBALS['__bcc_pv']['allow']   = false;
        $this->send(['feed' => [1]]);
        self::assertSame([], $GLOBALS['__bcc_pv']['written']);
    }

    public function testTheAuthorsOwnPostsAreNotCounted(): void
    {
        $GLOBALS['__bcc_fig_author_by_act'] = [2 => self::VIEWER];

        $this->send(['feed' => [1, 2, 3]]);
        self::assertSame([1 => 'feed', 3 => 'feed'], $GLOBALS['__bcc_pv']['written'][0][1]);

        // Signed out there is nobody whose own post it could be, whatever the row says.
        $GLOBALS['__bcc_fig_viewer']        = 0;
        $GLOBALS['__bcc_fig_author_by_act'] = [2 => 0];
        $this->send(['feed' => [1, 2]]);
        self::assertSame([1 => 'feed', 2 => 'feed'], $GLOBALS['__bcc_pv']['written'][1][1]);
    }

    /** What this viewer may not see is left out, and the rest of the request still counts. */
    public function testOnlyThePostsTheViewerMaySeeAreCounted(): void
    {
        $GLOBALS['__bcc_fig_module_by_act'][10] = '205';                     // a page's announcement
        $GLOBALS['__bcc_apa']['hidden']         = [10];
        $GLOBALS['__bcc_fig_hidden_acts']       = [11];                       // hidden by moderation
        $GLOBALS['__bcc_fig_module_by_act'][12] = '6';                       // nothing a feed shows

        $this->send(['feed' => [10, 11, 12, 13, 999]]);

        self::assertSame([13 => 'feed'], $GLOBALS['__bcc_pv']['written'][0][1]);
        self::assertSame(['10:' . self::VIEWER, '11:' . self::VIEWER, '13:' . self::VIEWER], $GLOBALS['__bcc_apa']['calls'], 'asked for this viewer');

        $GLOBALS['__bcc_apa']['hidden'] = [];
        $this->send(['feed' => [10]]);
        self::assertSame([10 => 'feed'], $GLOBALS['__bcc_pv']['written'][1][1], 'the control: its page admits the viewer');
    }

    #[DataProvider('unpublished')]
    public function testAnUnpublishedPostIsNotCounted(string $status): void
    {
        $GLOBALS['__bcc_fig_status'] = $status;
        self::assertSame([], PostViewRecorder::record(['feed' => [1]], self::VIEWER));
    }

    /** @return list<array{string}> */
    public static function unpublished(): array
    {
        return [['draft'], ['trash'], ['pending'], ['private']];
    }

    /** A check or a write that could not run loses the views, and is no error the reader could meet. */
    public function testAFailureLosesTheViewsAndStillAnswers204(): void
    {
        $this->facts->failRead = true;
        $this->send(['feed' => [1]]);
        self::assertSame([[gmdate('Y-m-d'), []]], $GLOBALS['__bcc_pv']['written']);
        $this->facts->failRead = false;

        $GLOBALS['__bcc_pv']['explode'] = true;
        $this->send(['feed' => [1]]);
        self::assertSame([], PostViewRecorder::record(['feed' => [1]], self::VIEWER));
        $GLOBALS['__bcc_pv']['explode'] = false;
        self::assertSame(
            array_fill(0, 2, ['[bcc-trust] post views could not be counted', ['error' => 'no database']]),
            $GLOBALS['__bcc_pv']['logged'],
            'the line names neither the post nor the reader'
        );

        self::assertSame([1], PostViewRecorder::record(['feed' => [1]], self::VIEWER), 'the control');
    }

    private function accepts(mixed $views): bool
    {
        $GLOBALS['__bcc_pv']['routes'] = [];
        PostViewBeaconEndpoint::register();

        return $GLOBALS['__bcc_pv']['routes'][0][2]['args']['views']['validate_callback']($views);
    }

    /** Every request that reaches the handler gets the same answer. */
    private function send(mixed $views): void
    {
        $response = (new PostViewBeaconEndpoint())->handle(new \WP_REST_Request(['views' => $views]));

        self::assertSame(204, $response->status);
        self::assertNull($response->data);
        self::assertSame(['Cache-Control' => 'private, no-store'], $response->headers);
    }
}
