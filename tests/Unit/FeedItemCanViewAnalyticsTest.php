<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Services\Feed\FeedHydrationPipeline;
use BCC\Trust\Core\Services\PostAnalyticsService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

require_once __DIR__ . '/../Stubs/feed-hydration-stubs.php';

/**
 * F-324 — `permissions.can_view_analytics` on a FeedItem.
 *
 * The stats panel on a post's own page shows only when this says yes, and
 * the client never compares the author with the viewer itself. So it must
 * give exactly the answer `GET /me/posts/:id/analytics` gives: the author
 * yes, everyone else no, anonymous included, and no administrator bypass
 * (unlike `can_delete`). Both read one predicate,
 * {@see PostAnalyticsService::isOwner()}; these tests pin that predicate
 * and the hydration that uses it. The route side, and the post's own page
 * end to end, are pinned against a real database in
 * MyGroupsFeedIntegrationTest.
 *
 * The entry is the post-local 2-key `{allowed, unlock_hint}` (contract
 * §3.3, decided 2026-11-24), so the permissions map stays homogeneous.
 */
#[CoversClass(FeedHydrationPipeline::class)]
#[CoversClass(PostAnalyticsService::class)]
final class FeedItemCanViewAnalyticsTest extends TestCase
{
    private const AUTHOR = 9;
    private const OTHER  = 5;

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_feed_is_admin']);
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function hydrate(array $items, int $viewerId): array
    {
        $m = new ReflectionMethod(FeedHydrationPipeline::class, 'hydrateViewerPermissions');
        $m->setAccessible(true);
        /** @var list<array<string, mixed>> $out */
        $out = $m->invoke(null, $items, $viewerId);
        return $out;
    }

    /** @return array<string, mixed> */
    private static function item(int $authorId): array
    {
        return ['author' => ['id' => $authorId], 'permissions' => []];
    }

    /**
     * @param array<string, mixed> $item
     * @return mixed
     */
    private static function entry(array $item)
    {
        return $item['permissions']['can_view_analytics'] ?? null;
    }

    public function testTheAuthorMayViewTheirPostsAnalytics(): void
    {
        $out = $this->hydrate([self::item(self::AUTHOR)], self::AUTHOR);

        self::assertSame(['allowed' => true, 'unlock_hint' => null], self::entry($out[0]));
    }

    public function testAnotherMemberMayNot(): void
    {
        $out = $this->hydrate([self::item(self::OTHER)], self::AUTHOR);

        self::assertSame(['allowed' => false, 'unlock_hint' => null], self::entry($out[0]));
    }

    /**
     * No "Sign in to …" hint, unlike can_report: signing in would not unlock
     * another member's stats.
     */
    public function testAnAnonymousViewerMayNotAndIsGivenNoHint(): void
    {
        $out = $this->hydrate([self::item(self::AUTHOR)], 0);

        self::assertSame(['allowed' => false, 'unlock_hint' => null], self::entry($out[0]));
    }

    /**
     * The route has no administrator bypass, so neither does the hint. The
     * same admin may delete the post (the control shows the stub really
     * answers "admin").
     */
    public function testAnAdministratorWhoIsNotTheAuthorMayNot(): void
    {
        $GLOBALS['__bcc_feed_is_admin'] = true;

        $out = $this->hydrate([self::item(self::OTHER)], self::AUTHOR);

        self::assertTrue($out[0]['permissions']['can_delete']['allowed'], 'control: this viewer is an admin');
        self::assertSame(['allowed' => false, 'unlock_hint' => null], self::entry($out[0]));
    }

    public function testAnAdministratorWhoIsTheAuthorMay(): void
    {
        $GLOBALS['__bcc_feed_is_admin'] = true;

        $out = $this->hydrate([self::item(self::AUTHOR)], self::AUTHOR);

        self::assertSame(['allowed' => true, 'unlock_hint' => null], self::entry($out[0]));
    }

    /**
     * ⚠ The 0 === 0 trap. An item with no readable author id, seen by an
     * anonymous viewer, compares 0 with 0. Without the > 0 guards that is
     * "the owner", and the panel would show to logged-out readers.
     *
     * @return iterable<string, array{0: array<string, mixed>, 1: int}>
     */
    public static function noReadableAuthor(): iterable
    {
        yield 'author id 0, anonymous viewer'  => [['author' => ['id' => 0], 'permissions' => []], 0];
        yield 'no author id, anonymous viewer' => [['author' => [], 'permissions' => []], 0];
        yield 'no author block, signed in'     => [['permissions' => []], self::AUTHOR];
        yield 'a string author id, signed in'  => [['author' => ['id' => (string) self::AUTHOR], 'permissions' => []], self::AUTHOR];
        yield 'legacy user_id key only'        => [['author' => ['user_id' => self::AUTHOR], 'permissions' => []], self::AUTHOR];
    }

    /** @param array<string, mixed> $item */
    #[DataProvider('noReadableAuthor')]
    public function testAnItemWithNoReadableAuthorIsNobodysToView(array $item, int $viewerId): void
    {
        $out = $this->hydrate([$item], $viewerId);

        self::assertSame(['allowed' => false, 'unlock_hint' => null], self::entry($out[0]));
    }

    /**
     * Present on every item of a page, each answered for its own author, and
     * every entry in the map keeps exactly the two keys.
     */
    public function testEveryItemOfAPageCarriesItsOwnTwoKeyAnswer(): void
    {
        $out = $this->hydrate(
            [self::item(self::AUTHOR), self::item(self::OTHER), self::item(self::AUTHOR)],
            self::AUTHOR
        );

        self::assertSame([true, false, true], array_map(
            static fn (array $i): bool => $i['permissions']['can_view_analytics']['allowed'],
            $out
        ));
        foreach ($out as $i => $item) {
            foreach ($item['permissions'] as $key => $permission) {
                self::assertSame(['allowed', 'unlock_hint'], array_keys($permission), "item {$i} {$key}: the 2-key entry");
            }
        }
    }

    /**
     * The hydration asks the predicate, rather than restating it: across
     * every (author, viewer) pair here, the two agree.
     */
    public function testTheHydrationAgreesWithTheRoutesPredicateEverywhere(): void
    {
        $ids = [0, self::OTHER, self::AUTHOR, -1];
        foreach ([false, true] as $admin) {
            $GLOBALS['__bcc_feed_is_admin'] = $admin;
            foreach ($ids as $author) {
                foreach ($ids as $viewer) {
                    $out = $this->hydrate([self::item($author)], $viewer);
                    self::assertSame(
                        PostAnalyticsService::isOwner($author, $viewer),
                        $out[0]['permissions']['can_view_analytics']['allowed'],
                        "author {$author}, viewer {$viewer}, admin " . ($admin ? 'yes' : 'no')
                    );
                }
            }
        }
    }

    /** @return iterable<string, array{0: int, 1: int, 2: bool}> */
    public static function ownership(): iterable
    {
        yield 'the author'          => [self::AUTHOR, self::AUTHOR, true];
        yield 'another member'      => [self::OTHER, self::AUTHOR, false];
        yield 'anonymous'           => [self::AUTHOR, 0, false];
        yield 'no author, anonymous' => [0, 0, false];
        yield 'no author, signed in' => [0, self::AUTHOR, false];
        yield 'negative ids'        => [-1, -1, false];
    }

    #[DataProvider('ownership')]
    public function testTheOwnerRule(int $authorId, int $viewerId, bool $owner): void
    {
        self::assertSame($owner, PostAnalyticsService::isOwner($authorId, $viewerId));
    }
}
