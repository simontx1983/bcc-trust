<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Admin\ChainsPage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Chains ▸ Identity: the Media Library picker for the Icon URL field.
 *
 * enqueue_assets() loads the core media modal and the picker script on that
 * one tab only, and only for a user who can both manage the page and upload
 * files. The rendered field and button must agree on ids, because the script
 * finds the input through the button's data-target.
 */
#[CoversClass(ChainsPage::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ChainsPageMediaPickerTest extends TestCase
{
    private const HOOK = 'bcc-system_page_bcc-onchain-chains';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/media-picker-enqueue-stubs.php';

        \BccAdminTestState::reset();
        \BccEnqueueLog::reset();
        $_GET = [];
    }

    // ── enqueue ──────────────────────────────────────────────────────────

    public function testTheIdentityTabLoadsTheModalAndThePicker(): void
    {
        $_GET['subtab'] = 'identity';

        ChainsPage::enqueue_assets(self::HOOK);

        self::assertSame(1, \BccEnqueueLog::$media);
        self::assertCount(1, \BccEnqueueLog::$scripts);
        $script = \BccEnqueueLog::$scripts[0];
        self::assertSame(ChainsPage::MEDIA_PICKER_HANDLE, $script['handle']);
        self::assertSame(BCC_TRUST_URL . 'assets/js/bcc-media-url-picker.js', $script['src']);
        self::assertSame(['media-views'], $script['deps'], 'wp.media must be defined before the picker runs');
        self::assertTrue($script['footer']);
        self::assertFileExists(dirname(__DIR__, 2) . '/assets/js/bcc-media-url-picker.js');
    }

    public function testOtherTabsAndPagesLoadNothing(): void
    {
        foreach ([
            [self::HOOK, null],                                      // the default tab (Validators)
            [self::HOOK, 'validators'],
            [self::HOOK, 'halls'],
            [self::HOOK, ['identity']],                              // not a string
            ['bcc-system_page_bcc-onchain-nft-discovery', 'identity'],
            ['bcc-system_page_bcc-onchain-chains-archive', 'identity'],
            ['', 'identity'],
        ] as [$hook, $subtab]) {
            $_GET = $subtab === null ? [] : ['subtab' => $subtab];
            ChainsPage::enqueue_assets($hook);
        }

        self::assertSame(0, \BccEnqueueLog::$media);
        self::assertSame([], \BccEnqueueLog::$scripts);
    }

    public function testWithoutUploadFilesOrManageOptionsNothingLoads(): void
    {
        $_GET['subtab'] = 'identity';

        foreach (['upload_files', 'manage_options'] as $missing) {
            \BccAdminTestState::$deniedCaps = [$missing];
            ChainsPage::enqueue_assets(self::HOOK);
            self::assertSame(0, \BccEnqueueLog::$media, 'without ' . $missing);
            self::assertSame([], \BccEnqueueLog::$scripts, 'without ' . $missing);
        }
    }

    /** The boot file is what registers the enqueue; without it the button never appears. */
    public function testThePluginBootCallsTheEnqueue(): void
    {
        $boot = (string) file_get_contents(dirname(__DIR__, 2) . '/bcc-trust.php');

        self::assertStringContainsString(
            "\\BCC\\Trust\\Onchain\\Admin\\ChainsPage::enqueue_assets(is_string(\$hook) ? \$hook : '');",
            $boot
        );
    }

    // ── markup ───────────────────────────────────────────────────────────

    public function testTheFieldTheButtonAndThePreviewAgreeOnIds(): void
    {
        $html = self::renderIdentityTab(self::chain('https://cms.example/wp-content/uploads/2026/12/eth.png'));

        self::assertStringContainsString('<label for="bcc-chain-icon-url-4"', $html);
        self::assertStringContainsString('<input type="url" id="bcc-chain-icon-url-4" name="icon_url"', $html);
        self::assertMatchesRegularExpression(
            '/<button type="button" class="button bcc-media-url-pick" hidden\s+data-target="bcc-chain-icon-url-4"\s+data-preview="bcc-chain-icon-url-4-preview"/',
            $html,
            'the button starts hidden and names the field and the preview'
        );
        self::assertMatchesRegularExpression(
            '/<img id="bcc-chain-icon-url-4-preview"[^>]*\ssrc="https:\/\/cms\.example\/wp-content\/uploads\/2026\/12\/eth\.png"/',
            $html
        );
    }

    public function testAChainWithNoIconRendersAHiddenPreviewWithNoSource(): void
    {
        $html = self::renderIdentityTab(self::chain(null));

        self::assertSame(1, preg_match('/<img id="bcc-chain-icon-url-4-preview"[^>]*>/', $html, $m));
        self::assertStringNotContainsString('src=', $m[0]);
        self::assertStringContainsString('display:none', $m[0]);
        self::assertMatchesRegularExpression('/<input type="url" id="bcc-chain-icon-url-4" name="icon_url"[^>]*\svalue=""/', $html);
    }

    private static function chain(?string $icon): object
    {
        return (object) [
            'id'          => '4',
            'slug'        => 'ethereum',
            'name'        => 'Ethereum',
            'description' => null,
            'icon_url'    => $icon,
            'color'       => null,
        ];
    }

    private static function renderIdentityTab(object $chain): string
    {
        $m = new \ReflectionMethod(ChainsPage::class, 'render_identity_tab');
        ob_start();
        try {
            $m->invoke(null, [$chain]);
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }
}
