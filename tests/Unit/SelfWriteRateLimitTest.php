<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\REST\CelebrationsEndpoint;
use BCC\Trust\Core\REST\HallsEndpoint;
use BCC\Trust\Core\REST\HighlightsEndpoint;
use BCC\Trust\Core\REST\MessagesEndpoint;
use BCC\Trust\Core\REST\MeToursSeenEndpoint;
use BCC\Trust\Core\REST\MyMessagesPrefsEndpoint;
use BCC\Trust\Core\REST\MyNotificationPrefsEndpoint;
use BCC\Trust\Core\REST\MyPrivacyEndpoint;
use BCC\Trust\Core\REST\MyProfileEndpoint;
use BCC\Trust\Core\REST\MyProfileFieldsEndpoint;
use BCC\Trust\Core\REST\MyProfilePrefsEndpoint;
use BCC\Trust\Core\REST\MyPushSubscriptionEndpoint;
use BCC\Trust\Core\REST\NotificationsEndpoint;
use BCC\Trust\Core\REST\OnboardingEndpoint;
use BCC\Trust\Core\REST\PostsEndpoint;
use BCC\Trust\Onchain\REST\OperatorProfileEndpoint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * F-134 — cheap self-scoped write routes are rate limited per ACCOUNT.
 *
 * Cheap /me write routes had no rate limit at all. Each now takes the
 * shared 'me_write' bucket (ME_WRITE_RATE_LIMIT / 60 s) keyed EXPLICITLY on
 * the signed-in account — right after the sign-in check, before any work.
 * PATCH /me/handle also takes 'me_handle' (HANDLE_CHANGE_RATE_LIMIT / hour).
 * Pinned against the REAL handlers (suspension-gate stubs: user 7, a
 * recording Throttle):
 *   - a denied bucket answers 429 bcc_rate_limited, before any other work;
 *   - the bucket, limit, window and per-account key are exactly as stated.
 * Not covered here, by design: avatar/cover/logo uploads (own limits) and
 * POST /me/reports (ContentReportService already throttles it).
 *
 * ## Isolation
 * Subprocess-only; setUp() loads tests/Stubs/suspension-gate-stubs.php.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SelfWriteRateLimitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/suspension-gate-stubs.php';
        $GLOBALS['__bcc_susp_fixture'] = [
            'user_id'        => 7,
            'suspended'      => false,
            'user_meta'      => [],
            'bypass_args'    => [],
            'throttled'      => true,
            'throttle_calls' => [],
        ];
    }

    /** @return iterable<string, array{class-string, string}> */
    public static function routes(): iterable
    {
        yield 'POST /me/celebrations/consume'             => [CelebrationsEndpoint::class, 'consume'];
        yield 'POST /me/halls/{id}/primary'                => [HallsEndpoint::class, 'setPrimary'];
        yield 'DELETE /me/halls/primary'                   => [HallsEndpoint::class, 'clearPrimary'];
        yield 'PATCH /me/handle'                           => [OnboardingEndpoint::class, 'updateHandle'];
        yield 'POST /me/highlights/{id}'                   => [HighlightsEndpoint::class, 'dismiss'];
        yield 'DELETE /me/operator-profile/logo'           => [OperatorProfileEndpoint::class, 'deleteLogo'];
        yield 'DELETE /me/operator-profile/pages/{id}'     => [OperatorProfileEndpoint::class, 'resetPageOverride'];
        yield 'PATCH /me/operator-profile'                 => [OperatorProfileEndpoint::class, 'updateShared'];
        yield 'PATCH /me/operator-profile/pages/{id}'      => [OperatorProfileEndpoint::class, 'updatePageOverride'];
        yield 'PATCH /me/messages-prefs'                   => [MyMessagesPrefsEndpoint::class, 'patch'];
        yield 'PATCH /me/notification-prefs'               => [MyNotificationPrefsEndpoint::class, 'patch'];
        yield 'POST /me/notifications/mark-read'           => [NotificationsEndpoint::class, 'markRead'];
        yield 'POST /me/onboarding/complete'               => [OnboardingEndpoint::class, 'completeOnboarding'];
        yield 'PATCH /me/privacy'                          => [MyPrivacyEndpoint::class, 'patch'];
        yield 'PATCH /me/profile'                          => [MyProfileEndpoint::class, 'patch'];
        yield 'DELETE /me/profile/avatar'                  => [MyProfileEndpoint::class, 'deleteAvatar'];
        yield 'DELETE /me/profile/cover'                   => [MyProfileEndpoint::class, 'deleteCover'];
        yield 'PATCH /me/profile-prefs'                    => [MyProfilePrefsEndpoint::class, 'patch'];
        yield 'PATCH /me/profile/cover/position'           => [MyProfileEndpoint::class, 'patchCoverPosition'];
        yield 'PATCH /me/profile/fields/{key}'             => [MyProfileFieldsEndpoint::class, 'patchValue'];
        yield 'PATCH /me/profile/fields/{key}/visibility'  => [MyProfileFieldsEndpoint::class, 'patchVisibility'];
        yield 'DELETE /me/push-subscriptions/{id}'         => [MyPushSubscriptionEndpoint::class, 'revoke'];
        yield 'POST /me/tours-seen'                        => [MeToursSeenEndpoint::class, 'markSeen'];
        yield 'DELETE /me/reviews/{id}'                    => [PostsEndpoint::class, 'removeReview'];
    }

    /** @param class-string $class */
    #[DataProvider('routes')]
    public function testADeniedBucketAnswers429BeforeAnyWork(string $class, string $method): void
    {
        $endpoint = (new ReflectionClass($class))->newInstanceWithoutConstructor();

        $res = $endpoint->{$method}(new \WP_REST_Request());

        self::assertSame(429, $res->get_status());
        self::assertSame('bcc_rate_limited', $res->get_data()['error']['code'] ?? null);
        self::assertSame(
            [['me_write', AuthSupport::ME_WRITE_RATE_LIMIT, 60, 'me_write:7']],
            $GLOBALS['__bcc_susp_fixture']['throttle_calls'],
            'one per-ACCOUNT bucket, taken first'
        );
    }

    public function testAHandleChangeAlsoHasItsOwnHourlyCapChargedOnlyOnARealChange(): void
    {
        $src = self::methodSource(OnboardingEndpoint::class, 'updateHandle');
        $at  = static fn(string $needle): int => (int) strpos($src, $needle);

        self::assertStringContainsString(
            "Throttle::allow('me_handle', \BCC\Trust\Core\REST\Auth\AuthSupport::HANDLE_CHANGE_RATE_LIMIT, 3600, 'me_handle:' . \$userId)",
            $src,
            'per account, per hour'
        );
        foreach (['is_not_suspended(', 'cooldownExpiresAt(', '->validate(', '->isAvailable(', '$current === $handle'] as $check) {
            self::assertGreaterThan($at($check), $at("'me_handle'"), "me_handle is charged only after $check");
        }
        self::assertLessThan($at('update_user_meta($userId, HandleService::META_HANDLE,'), $at("'me_handle'"), '…and before the write');
    }

    private static function methodSource(string $class, string $method): string
    {
        $m     = new \ReflectionMethod($class, $method);
        $lines = file((string) $m->getFileName());
        self::assertIsArray($lines);
        return implode('', array_slice($lines, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));
    }

    public function testTheLimitsAreTheApprovedOnes(): void
    {
        self::assertSame(120, AuthSupport::ME_WRITE_RATE_LIMIT);
        self::assertSame(10, AuthSupport::HANDLE_CHANGE_RATE_LIMIT);
    }
}
