<?php
/**
 * What `GET /floor/ledger` DECLARES to WordPress.
 *
 * ── ⚠⚠ THE DEFECT THIS FILE EXISTS TO MAKE IMPOSSIBLE ──────────────────
 *
 * The route shipped with `minimum: 1` / `maximum: 20` and no
 * `validate_callback`. `register_rest_route()` attaches no default
 * validator and `has_valid_params()` calls only one that is SET, so those
 * two lines validated nothing — they merely implied a check that does not
 * run. `absint` then coerced the raw value and the service's own clamp
 * absorbed the rest, so `?limit=999` answered **200 with 20 items**, `-3`
 * answered 3, and `abc` answered 8, while contract §4.36 said each was a
 * 400. The same trap is written up at CardsListEndpoint's `q` arg.
 *
 * ⭐ ASSERTED ON THE DECLARATION, not through a response, and that is the
 * whole point: this layer cannot reach WordPress's dispatch, so no
 * handler-level test can see the difference. Both before and after the
 * fix the handler receives an integer and answers 200 — the regression is
 * visible ONLY in the route array. {@see FloorLedgerServiceTest} covers
 * the service's clamp, which is the SECOND line of defence and was never
 * the thing the contract described.
 */

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\REST\FloorLedgerEndpoint;
use BCC\Trust\Core\Services\FloorLedgerService;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FloorLedgerRouteDeclarationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Shared capture stub (§11): shadows register_rest_route() in the
        // endpoints' own namespace and collects into $GLOBALS['__bcc_routes'].
        require_once __DIR__ . '/../Stubs/route-registration-stubs.php';
        $GLOBALS['__bcc_routes'] = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_routes']);
        parent::tearDown();
    }

    /**
     * The route's OPTIONS array — methods, callbacks and `args`.
     *
     * ⚠ The capture stub stores register_rest_route()'s third parameter
     * under the key `args`, and that parameter is the whole options array,
     * so a declared parameter lives at `['args']['args'][<name>]`. Flattening
     * one level too few is how an assertion reads `null` and passes with a
     * `?? null` beside it.
     *
     * @return array<string, mixed>
     */
    private function routeOptions(): array
    {
        FloorLedgerEndpoint::register();

        $routes = $GLOBALS['__bcc_routes'];
        self::assertCount(1, $routes, 'the endpoint registers exactly one route');
        self::assertSame('bcc/v1', $routes[0]['namespace']);
        self::assertSame('/floor/ledger', $routes[0]['route']);

        return $routes[0]['args'];
    }

    /** @return array<string, mixed> */
    private function declaredArgs(): array
    {
        $args = $this->routeOptions()['args'];
        self::assertIsArray($args, 'the route declares no parameters at all');

        return $args;
    }

    /**
     * ⭐ THE REGRESSION GUARD. A declared bound with no validator of its
     * own is worse than no bound at all: it reads as a promise the
     * contract then repeats.
     */
    public function testLimitDeclaresTheValidatorThatMakesItsBoundsReal(): void
    {
        $limit = $this->declaredArgs()['limit'];

        self::assertSame(
            'rest_validate_request_arg',
            $limit['validate_callback'] ?? null,
            'without this, `minimum` and `maximum` below are decoration and an out-of-range limit is silently clamped'
        );

        // The bounds themselves, which the validator above enforces.
        self::assertSame('integer', $limit['type']);
        self::assertSame(1, $limit['minimum']);
        self::assertSame(FloorLedgerService::MAX_LIMIT, $limit['maximum']);
        self::assertSame(FloorLedgerService::DEFAULT_LIMIT, $limit['default']);
        self::assertFalse($limit['required'], 'the landing page must be able to omit it');
        self::assertSame('absint', $limit['sanitize_callback']);
    }

    /**
     * ⚠ Anti-vacuity: `maximum` must be the service's own ceiling, not a
     * number that happens to match today. A route that admitted more than
     * the service serves would answer 200 with a short page and no
     * explanation.
     */
    public function testTheDeclaredCeilingIsTheServiceCeiling(): void
    {
        self::assertSame(20, FloorLedgerService::MAX_LIMIT);
        self::assertSame(8, FloorLedgerService::DEFAULT_LIMIT);
        self::assertSame(FloorLedgerService::MAX_LIMIT, $this->declaredArgs()['limit']['maximum']);
    }

    /**
     * Public and anonymous, read-only. `__return_true` is deliberate here
     * and not an oversight, so it is pinned: the contract calls this route
     * anonymous and viewer-independent, and a permission callback appearing
     * later would make it neither.
     */
    public function testTheRouteIsAnonymousAndReadOnly(): void
    {
        $options = $this->routeOptions();

        self::assertSame('__return_true', $options['permission_callback']);
        self::assertSame('GET', $options['methods']);
    }

    /**
     * `limit` is the ONLY parameter. A ledger that grew a `kind`, `handle`
     * or `after` filter would stop being one shared, viewer-independent
     * page, so a new arg has to be a decision.
     */
    public function testLimitIsTheOnlyParameter(): void
    {
        self::assertSame(['limit'], array_keys($this->declaredArgs()));
    }
}
