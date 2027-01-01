<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\REST\CommunitySettingsEndpoint as Endpoint;
use BCC\Trust\Core\REST\MyGroupsEndpoint;
use BCC\Trust\Core\Services\Capability\CapabilityResolver;
use BCC\Trust\Core\Services\Feed\FeedRankingService;
use BCC\Trust\Core\Services\GroupContextResolver;
use BCC\Trust\Core\Support\BearerAuth;
use BCC\Trust\Core\ValueObjects\GroupType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use SettingsWorld as World;

/**
 * The three staff routes for an ordinary community, over the real service: who gets in, the limit
 * per staff member, the status of each answer. And that creation (POST /me/groups) uses the same
 * rules for a name and a description.
 */
#[CoversClass(Endpoint::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CommunitySettingsEndpointTest extends TestCase
{
    private const GROUP  = 40;
    private const ADMIN  = 1;
    private const MEMBER = 7;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/cards-search-throttle-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/community-settings-stubs.php';
        $GLOBALS['__bcc_cst'] = ['user_id' => self::ADMIN, 'throttle_allow' => true, 'throttle_calls' => [], 'routes' => []];
        World::$admins        = [self::ADMIN];
        World::$groups        = [self::GROUP => ['name' => 'Old name', 'text' => 'Old text', 'status' => 'publish', 'privacy' => 0, 'kind' => GroupType::User]];
        foreach (['groupContextResolver' => new GroupContextResolver(), 'feedRankingService' => new FeedRankingService(), 'capabilityResolver' => new CapabilityResolver()] as $name => $service) {
            (new \ReflectionProperty(Plugin::class, $name))->setValue(Plugin::instance(), $service);
        }
    }

    /** @param array<string, mixed> $params */
    private static function call(string $handler, array $params = []): \WP_REST_Response
    {
        return (new Endpoint())->{$handler}(new \WP_REST_Request($params + ['id' => self::GROUP]));
    }

    /** @return array{int, string|null, string|null} status, code, Cache-Control */
    private static function parts(\WP_REST_Response $response): array
    {
        return [$response->get_status(), $response->get_data()['error']['code'] ?? null, $response->get_headers()['Cache-Control'] ?? null];
    }

    public function testEveryRouteGatesThroughRequireAdmin(): void
    {
        Endpoint::register();

        $seen = [];
        foreach ($GLOBALS['__bcc_cst']['routes'] as [$namespace, $route, $args]) {
            foreach (isset($args['methods']) ? [$args] : $args as $one) {
                self::assertSame([BearerAuth::class, 'requireAdmin'], $one['permission_callback'], $route);
                // The PATCH fields stay out on purpose: a declared one would answer rest_invalid_param.
                self::assertSame(['id'], array_keys($one['args']));
                $seen["{$one['methods']} {$namespace}{$route}"] = $one['callback'][1];
            }
        }
        self::assertSame([
            'GET bcc/v1/me/groups/(?P<id>\d+)/settings'   => 'getSettings',
            'PATCH bcc/v1/me/groups/(?P<id>\d+)/settings' => 'patchSettings',
            'DELETE bcc/v1/me/groups/(?P<id>\d+)/cover'   => 'deleteCover',
        ], $seen);
    }

    /** @return array<string, array{string, string, int}> */
    public static function handlers(): array
    {
        return ['the form' => ['getSettings', 'read', 60], 'the edit' => ['patchSettings', 'write', 20], 'the cover' => ['deleteCover', 'write', 20]];
    }

    #[DataProvider('handlers')]
    public function testOnlyAnAdministratorGetsAnyWorkDone(string $handler, string $bucket, int $perMinute): void
    {
        $GLOBALS['__bcc_cst']['user_id'] = 0;
        self::assertSame([401, 'bcc_unauthorized', 'no-store'], self::parts(self::call($handler, ['name' => 'New name'])));
        $GLOBALS['__bcc_cst']['user_id'] = self::MEMBER;
        self::assertSame([403, 'bcc_forbidden', 'no-store'], self::parts(self::call($handler, ['name' => 'New name'])));
        self::assertSame([], $GLOBALS['__bcc_cst']['throttle_calls']);

        $GLOBALS['__bcc_cst']['user_id'] = self::ADMIN;
        World::$suspended                = [self::ADMIN];
        $suspended                       = self::call($handler, ['name' => 'New name']);
        self::assertSame([403, 'bcc_forbidden', 'no-store'], self::parts($suspended));
        self::assertSame('Your account is suspended.', $suspended->get_data()['error']['message'] ?? null, 'refused by the route itself');
        self::assertSame(['reason_code' => 'account_suspended'], $suspended->get_data()['error']['data'] ?? null, 'as every other write');
        self::assertSame([["community_settings_{$bucket}:1", $perMinute, 60, null]], $GLOBALS['__bcc_cst']['throttle_calls'], 'counted per staff member');
        self::assertSame([[], []], [World::$calls, World::$doors]);
    }

    #[DataProvider('handlers')]
    public function testAnUnreadableAccountStatusIsNotCalledSuspended(string $handler): void
    {
        World::$unreadable = [self::ADMIN];
        self::assertSame([503, 'bcc_unavailable', 'no-store'], self::parts(self::call($handler, ['name' => 'New name'])));
        self::assertSame([[], []], [World::$calls, World::$doors]);
    }

    #[DataProvider('handlers')]
    public function testOverTheLimitNothingIsReadOrWritten(string $handler): void
    {
        $GLOBALS['__bcc_cst']['throttle_allow'] = false;
        $response                               = self::call($handler, ['name' => 'New name']);
        self::assertSame([429, 'bcc_rate_limited', 'no-store'], self::parts($response));
        self::assertArrayNotHasKey('Retry-After', $response->get_headers(), 'the envelope knows the real wait');
        self::assertSame([[], []], [World::$calls, World::$doors]);
    }

    public function testTheThreeRoutesAnswer(): void
    {
        $form = self::call('getSettings');
        self::assertSame([200, null, 'no-store'], self::parts($form));
        self::assertSame('Old text', $form->get_data()['data']['description'] ?? null);

        $edit = self::call('patchSettings', ['name' => 'New name', 'description' => 'New text', 'privacy' => 'closed', 'slug' => 'x']);
        self::assertSame([200, null, 'no-store'], self::parts($edit));
        self::assertSame(['name', 'description', 'privacy'], $edit->get_data()['data']['changed'] ?? null);

        self::assertSame([200, null, 'no-store'], self::parts(self::call('deleteCover')));
        self::assertSame(['edit', 'cover'], array_column(World::$doors, 0));
        self::assertSame([self::ADMIN], array_column(World::$audits, 4), 'the signed-in account is the one recorded');
    }

    public function testARefusalKeepsItsStatusAndDetails(): void
    {
        $bad = self::call('patchSettings', ['name' => 'x']);
        self::assertSame([400, 'bcc_invalid_request', 'no-store'], self::parts($bad));
        self::assertSame(['reason' => 'invalid_value', 'field' => 'name', 'rule' => 'min_length'], $bad->get_data()['error']['data'] ?? null);

        World::$requests = [self::GROUP => 1];
        self::assertSame([409, 'bcc_conflict', 'no-store'], self::parts(self::call('patchSettings', ['privacy' => 'secret'])));
        self::assertSame([404, 'bcc_not_found', 'no-store'], self::parts(self::call('getSettings', ['id' => 999])));

        World::$answer = ['outcome' => 'unconfirmed', 'changed' => ['name']];
        $lost          = self::call('patchSettings', ['name' => 'New name', 'privacy' => 'closed']);
        self::assertSame([503, 'bcc_unavailable', 'no-store'], self::parts($lost));
        self::assertSame(['reason' => 'unconfirmed', 'changed' => ['name']], $lost->get_data()['error']['data'] ?? null);
    }

    // ── Creation uses the same rules ─────────────────────────────────────

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function creations(): array
    {
        $chain = "Pick a chain tag for your community. This locks at creation and can't be changed later.";
        return [
            'a short name' => [['name' => ' a<b>b</b> '], 'Community name must be at least 3 characters.'],
            'a long name'  => [['name' => str_repeat('é', 101)], 'Community name must be 100 characters or fewer.'],
            'a long text'  => [['name' => 'abc', 'description' => str_repeat('&', 401)], 'Description must be 2000 characters or fewer.'],
            'at the limit' => [['name' => str_repeat('é', 100), 'description' => str_repeat('é', 2000)], $chain],
            'no text'      => [['name' => 'abc'], $chain],
        ];
    }

    /** @param array<string, mixed> $params */
    #[DataProvider('creations')]
    public function testCreationHasTheSameLimits(array $params, string $message): void
    {
        $response = (new MyGroupsEndpoint())->postCreate(new \WP_REST_Request($params));
        self::assertSame([400, 'bcc_invalid_request', null], self::parts($response));
        self::assertSame($message, $response->get_data()['error']['message'] ?? null);
        self::assertArrayNotHasKey('data', $response->get_data()['error'], 'creation keeps its answer');
    }

    /** The community page says who may open the form. The rule itself: CommunitySettingsServiceTest. */
    public function testTheCommunityPageCarriesTheFlag(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Domain/Core/Services/GroupsService.php');
        self::assertStringContainsString("'can_edit'                     => CommunitySettingsService::canEdit(\$viewerId, \$ctx),", $src);
    }
}
