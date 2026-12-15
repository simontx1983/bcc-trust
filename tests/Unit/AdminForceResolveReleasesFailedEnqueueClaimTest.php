<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Tests\Support\GateOrder;
use PHPUnit\Framework\TestCase;

/**
 * wp-admin › Disputes › force-resolve claims `resolution_enqueued_at` before it
 * queues the async resolve. When the enqueue returned false or threw, the claim
 * stayed set: an admin retry hit "in_progress", the vote-close path returned at
 * its own claim, and only the daily backstop could re-drive the dispute. The REST
 * force-resolve (DisputeController) and DisputeVoteService both release the
 * claim on a failed enqueue; the admin handler must too. Pinned in source,
 * because the handler ends in exit().
 */
final class AdminForceResolveReleasesFailedEnqueueClaimTest extends TestCase
{
    public function testAFailedEnqueueReleasesTheClaimBeforeTheFailureRedirect(): void
    {
        $body = GateOrder::body(
            GateOrder::code('app/Domain/Disputes/Admin/DisputeAdmin.php'),
            'handle_actions'
        );
        GateOrder::assertOrder(
            $body,
            ['DisputeRepository::claimResolutionEnqueue(', 'DisputeNotificationService::enqueueAsync('],
            'handle_actions: claim, then enqueue'
        );
        // From the enqueue on (earlier redirects are the pre-claim exits).
        $afterEnqueue = substr($body, (int) strpos($body, 'DisputeNotificationService::enqueueAsync('));
        GateOrder::assertOrder(
            $afterEnqueue,
            [
                'DisputeRepository::releaseResolutionEnqueue($dispute_id)',
                "wp_safe_redirect(add_query_arg(\$query_args, admin_url('admin.php')));",
            ],
            'handle_actions: release on failure, then redirect'
        );

        // The release must be in the failure branch only: a queued job needs
        // its claim to stay set so a second enqueue cannot be claimed.
        $release      = (int) strpos($afterEnqueue, 'releaseResolutionEnqueue(');
        $ifQueued     = (int) strpos($afterEnqueue, 'if ($enqueued)');
        $else         = (int) strpos($afterEnqueue, 'else', $ifQueued);
        self::assertGreaterThan($else, $release, 'the release sits in the else branch of if ($enqueued)');
        self::assertSame(1, substr_count($body, 'releaseResolutionEnqueue('), 'one release covers both a false return and a throw');
    }
}
