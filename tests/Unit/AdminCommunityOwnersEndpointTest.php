<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\REST\AdminCommunityOwnersEndpoint;
use BCC\Trust\Core\Support\BearerAuth;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The two routes for communities without an owner. Both are registered
 * with BearerAuth::requireAdmin and check again themselves (anonymous 401,
 * signed-in non-admin 403) before any work; every answer is `no-store`. The
 * stubs cannot serve the service, so a request that ran on fails the test.
 */
#[CoversClass(AdminCommunityOwnersEndpoint::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AdminCommunityOwnersEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/cards-search-throttle-stubs.php';
        $GLOBALS['__bcc_cst']  = ['user_id' => 0, 'throttle_allow' => true, 'throttle_calls' => [], 'routes' => []];
        $GLOBALS['__bcc_caps'] = [];
        if (!function_exists('current_user_can')) {
            eval('function current_user_can($capability, ...$args): bool { return in_array($capability, $GLOBALS["__bcc_caps"] ?? [], true); }');
        }
    }

    private static function signIn(bool $admin): void
    {
        $GLOBALS['__bcc_cst']['user_id'] = 7;
        $GLOBALS['__bcc_caps']           = $admin ? [BearerAuth::ADMIN_CAPABILITY] : [];
    }

    /**
     * @param array<string, mixed> $params
     * @return array{int, mixed, mixed}
     */
    private static function call(string $handler, array $params = []): array
    {
        try {
            return self::parts((new AdminCommunityOwnersEndpoint())->{$handler}(new \WP_REST_Request($params)));
        } catch (\Throwable $e) {
            self::fail('the request was not refused before the service: ' . $e->getMessage());
        }
    }

    /** @return array{int, mixed, mixed} status, error code, Cache-Control */
    private static function parts(\WP_REST_Response $response): array
    {
        return [$response->get_status(), $response->get_data()['error']['code'] ?? null, $response->get_headers()['Cache-Control'] ?? null];
    }

    public function testBothRoutesGateThroughRequireAdmin(): void
    {
        AdminCommunityOwnersEndpoint::register();

        $seen = [];
        foreach ($GLOBALS['__bcc_cst']['routes'] as [$namespace, $route, $args]) {
            self::assertSame('bcc/v1', $namespace);
            self::assertSame([BearerAuth::class, 'requireAdmin'], $args['permission_callback'], $route);
            $seen[$args['methods'] . ' ' . $route] = array_keys($args['args']);
        }
        self::assertSame([
            'GET /admin/communities/without-owner'       => ['cursor', 'page_size'],
            // `current_password` is left out on purpose: declaring it would sanitize it.
            'POST /admin/communities/(?P<id>\d+)/owner' => ['id', 'user_id'],
        ], $seen);
    }

    /** @return array<string, array{string}> */
    public static function handlers(): array
    {
        return ['the list' => ['list'], 'the appointment' => ['appoint']];
    }

    #[DataProvider('handlers')]
    public function testOnlyAnAdministratorGetsAnyWorkDone(string $handler): void
    {
        self::assertSame([401, 'bcc_unauthorized', 'no-store'], self::call($handler, ['id' => 40, 'user_id' => 7]));
        self::signIn(false);
        self::assertSame([403, 'bcc_forbidden', 'no-store'], self::call($handler, ['id' => 40, 'user_id' => 7]));
    }

    public function testAnAppointmentNeedsAMembersNumber(): void
    {
        self::signIn(true);
        foreach ([null, 0, -7, 'x', '-7', '7x', ' 7', '7.5', 7.5, '', true, [7]] as $userId) {
            self::assertSame([400, 'bcc_invalid_request', 'no-store'], self::call('appoint', ['id' => 40, 'user_id' => self::sanitized($userId)]), var_export($userId, true));
        }
    }

    /** ⭐ Read as sent: a sanitizer that made 7 of -7 would name another member. */
    public function testAMembersNumberReachesTheServiceUnchanged(): void
    {
        self::signIn(true);
        foreach ([7, '7'] as $userId) {
            try {
                (new AdminCommunityOwnersEndpoint())->appoint(new \WP_REST_Request(['id' => 40, 'user_id' => self::sanitized($userId)]));
                self::fail('the service was not reached');
            } catch (\Error $e) {
                self::assertStringNotContainsString('the service was not reached', $e->getMessage()); // the stubs can't serve it
            }
        }
    }

    /** What WordPress hands the handler: the value after the argument's own sanitizer. */
    private static function sanitized(mixed $value): mixed
    {
        $GLOBALS['__bcc_cst']['routes'] = [];
        AdminCommunityOwnersEndpoint::register();
        $args = array_column($GLOBALS['__bcc_cst']['routes'], 2, 1)['/admin/communities/(?P<id>\d+)/owner']['args'];

        return $args['user_id']['sanitize_callback']($value);
    }

    /** @return array<string, array{array<string, mixed>, int}> */
    public static function results(): array
    {
        return [
            'the list'            => [['items' => []], 200],
            'the kind'            => [['error' => 'bcc_invalid_request', 'message' => 'x', 'data' => ['reason' => 'kind_not_supported']], 400],
            'the password'        => [['error' => 'bcc_step_up_failed', 'message' => 'x', 'data' => ['reason' => 'password']], 403],
            'the member'          => [['error' => 'bcc_forbidden', 'message' => 'x', 'data' => ['reason' => 'receiver_ineligible']], 403],
            'no such community'   => [['error' => 'bcc_not_found', 'message' => 'x'], 404],
            'it has an owner'     => [['error' => 'bcc_conflict', 'message' => 'x', 'data' => ['reason' => 'has_owner']], 409],
            'too many tries'      => [['error' => 'bcc_rate_limited', 'message' => 'x', 'data' => ['retry_after' => 120]], 429],
            'a read that failed'  => [['error' => 'bcc_unavailable', 'message' => 'x'], 503],
        ];
    }

    /** @param array<string, mixed> $result */
    #[DataProvider('results')]
    public function testAResultIsMappedToItsStatus(array $result, int $status): void
    {
        $response = AdminCommunityOwnersEndpoint::respond($result);

        self::assertSame([$status, $result['error'] ?? null, 'no-store'], self::parts($response));
        self::assertSame($result['data'] ?? null, $response->get_data()['error']['data'] ?? null);
        self::assertSame($status === 429 ? '120' : null, $response->get_headers()['Retry-After'] ?? null);
    }
}
