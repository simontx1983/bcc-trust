<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Tests\Support\GateOrder;
use PHPUnit\Framework\TestCase;

/**
 * Both staff routes go through DisputeDecisionService and nothing else, and
 * nothing in the plugin queues the old resolve job any more. Pinned in
 * source: the wp-admin handler ends in exit(), and "nobody does X" has no
 * behaviour to observe.
 */
final class DisputeStaffRoutesTest extends TestCase
{
    public function testTheAdminPageChecksRightAndNonceBeforeItDecides(): void
    {
        GateOrder::assertOrder(
            GateOrder::body(GateOrder::code('app/Domain/Disputes/Admin/DisputeDecisionPanel.php'), 'handle'),
            ["current_user_can('manage_options')", 'check_admin_referer(self::nonceAction($disputeId))', '->decide('],
            'handle: right, nonce, decision'
        );
    }

    public function testTheFormTokenIsForOneDispute(): void
    {
        self::assertStringContainsString(
            "'bcc_dispute_decide_' . " . '$disputeId',
            GateOrder::body(GateOrder::code('app/Domain/Disputes/Admin/DisputeDecisionPanel.php'), 'nonceAction')
        );
    }

    public function testTheRestRouteOnlyDecides(): void
    {
        $body = GateOrder::body(GateOrder::code('app/Domain/Disputes/Controllers/DisputeController.php'), 'force_resolve');

        self::assertStringContainsString('disputeDecisionService()->decide(', $body);
        self::assertStringNotContainsString('enqueueAsync', $body);
        self::assertStringNotContainsString('DisputeRepository::', $body);
    }

    public function testNothingQueuesTheOldResolveJobAndNothingElseCarriesOut(): void
    {
        $resolvers = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/app')) as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (str_contains($source, "'bcc_disputes_async_resolve'")) {
                self::assertSame('DisputeScheduler.php', $file->getFilename());
                self::assertSame(1, substr_count($source, "'bcc_disputes_async_resolve'"), 'only the listener for old jobs');
            }
            if (str_contains($source, 'beginResolveTransaction($')) {
                $resolvers[] = $file->getFilename();
            }
        }
        sort($resolvers);

        self::assertSame(['DisputeResolver.php'], $resolvers);
    }
}
