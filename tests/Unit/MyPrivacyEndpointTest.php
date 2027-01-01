<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\REST\MyPrivacyEndpoint;
use BCC\Trust\Core\Support\PrivacySettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * GET and PATCH /me/privacy show what is stored, or say that they can't: a
 * 503 means nothing was changed, and a save that failed is never a 200. The
 * real endpoint and the real PrivacySettings run on an in-memory meta store.
 */
#[CoversClass(MyPrivacyEndpoint::class)]
#[CoversClass(PrivacySettings::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MyPrivacyEndpointTest extends TestCase
{
    private const ME = 4101;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/privacy-change-stubs.php';
        require_once __DIR__ . '/../Stubs/push-delete-and-list-cache-stubs.php';

        $GLOBALS['wpdb']      = (object) ['last_error' => ''];
        $GLOBALS['__bcc_pdl'] = ['user_id' => self::ME];
        $GLOBALS['__bcc_pcs'] = [
            'meta'   => [self::ME => ['bcc_privacy_reviews_hidden' => '1']],
            'fired'  => [],
            'fail'   => [],
            'writes' => [],
        ];
        UserMetaRepository::$unreadable = [];
    }

    private static function get(): \WP_REST_Response
    {
        return (new MyPrivacyEndpoint())->get(new \WP_REST_Request());
    }

    /** @param array<string, bool> $body */
    private static function patch(array $body): \WP_REST_Response
    {
        return (new MyPrivacyEndpoint())->patch(new \WP_REST_Request($body));
    }

    /**
     * @param list<string> $on
     * @return array<string, bool>
     */
    private static function settings(array $on): array
    {
        $all = array_fill_keys(PrivacySettings::ALL_KEYS, false);

        return array_replace($all, array_fill_keys($on, true));
    }

    private static function assertUnreadable(\WP_REST_Response $response): void
    {
        self::assertSame(503, $response->get_status());
        self::assertSame('bcc_unavailable', $response->get_data()['error']['code']);
        self::assertSame('Your privacy settings could not be read. Please try again.', $response->get_data()['error']['message']);
        self::assertSame('private, no-store', $response->get_headers()['Cache-Control'] ?? null);
    }

    public function testTheMemberSeesWhatIsStored(): void
    {
        $response = self::get();

        self::assertSame(200, $response->get_status());
        self::assertSame(self::settings(['reviews_hidden']), $response->get_data()['data']);
        self::assertSame('no-store', $response->get_headers()['Cache-Control'] ?? null);
    }

    /** ⭐ Not "everything is hidden": that may be wrong. */
    public function testSettingsThatCannotBeReadAreUnavailable(): void
    {
        UserMetaRepository::$unreadable = [self::ME => true];

        self::assertUnreadable(self::get());
    }

    /** ⭐ A 503 never follows a change that was saved. */
    public function testNothingIsWrittenWhenTheSettingsCannotBeRead(): void
    {
        UserMetaRepository::$unreadable = [self::ME => true];

        self::assertUnreadable(self::patch(['reviews_hidden' => false]));
        self::assertSame([[], []], [$GLOBALS['__bcc_pcs']['writes'], $GLOBALS['__bcc_pcs']['fired']]);
    }

    public function testASaveAnswersWithEverySetting(): void
    {
        $response = self::patch(['reviews_hidden' => false, 'email_hidden' => true]);

        self::assertSame(200, $response->get_status());
        self::assertSame(self::settings(['email_hidden']), $response->get_data()['data']);
        self::assertSame([['reviews_hidden', 'email_hidden']], $GLOBALS['__bcc_pcs']['fired']);
    }

    /** ⭐ Saved, then not readable: still saved, and the answer is right. */
    public function testASaveThatCannotBeReadBackIsStillASave(): void
    {
        add_action('bcc_privacy_settings_changed', static function (): void {
            UserMetaRepository::$unreadable = [self::ME => true];
        });

        $response = self::patch(['email_hidden' => true]);

        self::assertSame(200, $response->get_status());
        self::assertSame(self::settings(['reviews_hidden', 'email_hidden']), $response->get_data()['data']);
    }

    /** ⭐ The first write the database refuses stops the rest; what was saved is named. */
    public function testAFailedWriteIsNeverASave(): void
    {
        $GLOBALS['__bcc_pcs']['fail'] = ['bcc_privacy_real_name_hidden'];

        $response = self::patch(['reviews_hidden' => false, 'real_name_hidden' => true, 'email_hidden' => true]);

        self::assertSame(500, $response->get_status());
        $error = $response->get_data()['error'];
        self::assertSame('bcc_internal_error', $error['code']);
        self::assertSame('Some of your privacy settings could not be saved. Please try again.', $error['message']);
        self::assertSame(['saved' => ['reviews_hidden'], 'failed' => 'real_name_hidden'], $error['data']);
        self::assertSame(['bcc_privacy_reviews_hidden'], $GLOBALS['__bcc_pcs']['writes'], 'nothing after the failed one');
        self::assertSame([['reviews_hidden']], $GLOBALS['__bcc_pcs']['fired'], 'only what was saved has changed');
        self::assertCount(1, $GLOBALS['__bcc_pdl']['errors']);
    }

    /** @return array<string, array{string, list<string>}> the refused key, who is told */
    public static function searchWrites(): array
    {
        return [
            'the flag itself'       => [PrivacySettings::HIDE_FROM_LISTING_META, []],
            'the older flag beside' => [PrivacySettings::LEGACY_DISCOVERY_OPTOUT_META, [PrivacySettings::HIDE_FROM_LISTING_META]],
        ];
    }

    /**
     * Showing oneself in search again is two writes; either can fail.
     *
     * @param list<string> $written
     */
    #[DataProvider('searchWrites')]
    public function testTheSearchSettingIsCheckedToo(string $refused, array $written): void
    {
        $GLOBALS['__bcc_pcs']['meta'][self::ME] = [PrivacySettings::HIDE_FROM_LISTING_META => '1'];
        $GLOBALS['__bcc_pcs']['fail']           = [$refused];

        $response = self::patch(['discovery_optout' => false]);

        self::assertSame(500, $response->get_status());
        self::assertSame(['saved' => [], 'failed' => 'discovery_optout'], $response->get_data()['error']['data']);
        self::assertSame($written, $GLOBALS['__bcc_pcs']['writes']);
        self::assertSame([['discovery_optout']], $GLOBALS['__bcc_pcs']['fired'], 'it may have moved, so caches hear of it');
    }

    /** An error an earlier, unrelated query left behind is not this save's. */
    public function testAnEarlierErrorDoesNotFailTheSave(): void
    {
        $GLOBALS['wpdb']->last_error = 'an earlier statement failed';

        self::assertSame(200, self::patch(['email_hidden' => true])->get_status());
    }
}
