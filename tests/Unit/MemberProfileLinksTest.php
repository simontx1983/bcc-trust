<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Services\UserViewService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The `links` block of a member's profile (contract §3.1): the member's page
 * and their reviews page, and nothing else.
 */
#[CoversClass(UserViewService::class)]
final class MemberProfileLinksTest extends TestCase
{
    /** @return array<string, string> */
    private static function links(string $handle): array
    {
        /** @var array<string, string> $links */
        $links = (new ReflectionMethod(UserViewService::class, 'buildLinks'))->invoke(null, $handle);
        return $links;
    }

    public function testExactlyTheProfileAndTheReviewsPageAreSent(): void
    {
        self::assertSame(
            ['self' => '/u/anvil', 'reviews' => '/u/anvil/reviews'],
            self::links('anvil')
        );
    }

    public function testTheStoredExampleAnswerHoldsTheSameLinks(): void
    {
        $json = file_get_contents(dirname(__DIR__) . '/golden/profile-phillipcosmos.json');
        self::assertIsString($json);
        $profile = json_decode($json, true);
        self::assertIsArray($profile);

        // The stored example is sorted by key.
        $links = self::links('phillipcosmos');
        ksort($links);
        self::assertSame($links, $profile['links'] ?? null);
    }
}
