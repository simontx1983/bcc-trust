<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Admin\WalletAuditPage;
use BCC\Trust\Onchain\Admin\Views\NftIndexerStatusView;
use BCC\Trust\Onchain\Services\NftIndexerHealthSnapshot;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AdminStatusBadgeRenderTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/onchain-admin-render-stubs.php';
        require_once CoreSibling::require('src/Admin/AdminUi.php');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function healthStates(): iterable
    {
        yield 'healthy' => [NftIndexerHealthSnapshot::STATUS_GREEN, 'HEALTHY', 'ok'];
        yield 'attention' => [NftIndexerHealthSnapshot::STATUS_YELLOW, 'ATTENTION', 'warn'];
        yield 'action required' => [NftIndexerHealthSnapshot::STATUS_RED, 'ACTION REQUIRED', 'bad'];
        yield 'unrecognized stays an error' => ['unrecognized', 'ACTION REQUIRED', 'bad'];
    }

    #[DataProvider('healthStates')]
    public function testHealthLabelPreservesTheSnapshotVerdict(string $state, string $label, string $tone): void
    {
        $summary = [
            'status' => $state,
            'active_chains_count' => 1,
            'total_evm_chains_count' => 1,
            'cron_scheduled' => true,
            'cron_overdue' => false,
            'cron_overdue_seconds' => 0,
            'degraded_chains' => [],
            'stalled_chains' => [],
            'cu_pressure_chains' => [],
            'call_count_pressure_chains' => [],
            'regression_chains' => [],
            'fake_healthy_chains' => [],
            'lag_drift_chains' => [],
            'helius_freshness' => ['state' => 'not_provisioned', 'age_seconds' => null],
            'dedupe_overgrown' => false,
            'v1_fetch_failure_chains' => [],
            'issues' => ['Synthetic issue retained.'],
        ];

        ob_start();
        try {
            (new \ReflectionMethod(NftIndexerStatusView::class, 'renderHealthSummary'))->invoke(null, $summary);
        } finally {
            $html = (string) ob_get_clean();
        }

        self::assertStringContainsString('<span class="bcc-badge bcc-badge--' . $tone . '">' . $label . '</span>', $html);
        self::assertStringContainsString('Synthetic issue retained.', $html);
    }

    /** @return iterable<string, array{string, string}> */
    public static function walletActions(): iterable
    {
        yield 'linked prefix' => ['wallet_linked_admin', 'ok'];
        yield 'unlinked prefix' => ['wallet_unlinked_admin', 'warn'];
        yield 'other wallet event' => ['wallet_verified', 'info'];
    }

    #[DataProvider('walletActions')]
    public function testWalletLabelRetainsItsExactActionAndPrefixMeaning(string $action, string $tone): void
    {
        ob_start();
        try {
            (new \ReflectionMethod(WalletAuditPage::class, 'renderRecentEvents'))->invoke(null, [(object) ['action' => $action]]);
        } finally {
            $html = (string) ob_get_clean();
        }

        self::assertStringContainsString('<span class="bcc-badge bcc-badge--' . $tone . '">' . $action . '</span>', $html);
    }
}
