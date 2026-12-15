<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Tests\Support\GateOrder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Per-user endpoints that answer `private, max-age=N` must also send
 * `Vary: Authorization, Cookie`. `private` keeps the body out of a shared
 * cache, but a browser that signs out and in as someone else would reuse the
 * previous member's stored response for the TTL under the same URL; `Vary`
 * keys the two apart. The siblings (UserAlbumsEndpoint, UserFollowsEndpoint,
 * UsersEndpoint, ...) already do.
 *
 * Pinned in source for the three endpoints without a behavioural harness
 * (their handlers need the Plugin service graph). Onboarding suggestions and
 * cards search assert the header on the real response in
 * OnboardingSuggestionsChainBiasTest and CardsSearchIncompleteTest.
 */
final class PerUserPrivateCacheVaryTest extends TestCase
{
    /** @return array<string, array{0: string, 1: int}> file => number of `private, max-age` responses */
    public static function endpoints(): array
    {
        return [
            'me/badges'      => ['app/Domain/Core/REST/MeBadgesEndpoint.php', 1],
            'me/reliability' => ['app/Domain/Core/REST/MeReliabilityEndpoint.php', 1],
            'integrations'   => ['app/Domain/Core/REST/IntegrationsEndpoint.php', 2],
        ];
    }

    #[DataProvider('endpoints')]
    public function testEveryPrivateMaxAgeResponseCarriesVary(string $file, int $responses): void
    {
        $code = GateOrder::code($file);

        self::assertSame($responses, preg_match_all("/header\(\s*'Cache-Control',\s*'private, max-age=\d+'\s*\)/", $code), 'the cached responses of ' . $file);
        self::assertSame(
            $responses,
            preg_match_all("/header\(\s*'Cache-Control',\s*'private, max-age=\d+'\s*\);\s*\\\$\w+->header\(\s*'Vary',\s*'Authorization, Cookie'\s*\);/", $code),
            'each of them sets Vary: Authorization, Cookie right after the Cache-Control, in ' . $file
        );
    }
}
