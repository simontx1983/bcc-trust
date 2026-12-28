<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Support\MemberDirectoryTypeCounts;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The /members chip counts are counted per viewer, through the list's own
 * privacy filter, so a chip equals the list's total for that type.
 * Rationale: F-428 (private tracker).
 *
 * The fake search models what the code relies on from PeepSoUserSearch
 * (a WP_User_Query underneath):
 *   - `total` is the number of members this viewer may list, out of
 *     `include` — PeepSo's privacy clauses run inside the query;
 *   - `include => []` is NO constraint: WP_User_Query then counts every
 *     member the viewer may list, which is why an empty owner set must
 *     never reach it.
 * Injected rather than declared as a global `\PeepSoUserSearch`: several
 * unit tests already declare one, and the first loaded would win. The
 * object cache is injected the same way (an array here), so no global
 * `wp_cache_*` stub is involved.
 */
#[CoversClass(MemberDirectoryTypeCounts::class)]
final class MemberDirectoryTypeCountsTest extends TestCase
{
    /** Every member account in the fixture. */
    private const MEMBERS = [1, 2, 3, 4, 5, 6, 7, 8];

    /** Members a signed-in viewer may not list (hidden, suspended, blocked …). */
    private const HIDDEN_FROM_SIGNED_IN = [3, 4];

    /** A signed-out viewer additionally may not list members-only profiles. */
    private const HIDDEN_FROM_ANONYMOUS = [3, 4, 5];

    private const OWNERS = [
        'validator' => [1, 3, 5],
        'project'   => [2],
        'nft'       => [],
        'dao'       => [3, 4],
    ];

    private const VIEWER = 6;

    /** @var list<array{args: array<string, mixed>, viewer: int|null, term: string}> */
    private array $searches = [];

    /** @var list<string> */
    private array $ownerReads = [];

    /** The type whose owners' switches can't be read. */
    private string $unreadableType = '';

    /** @var array<string, mixed> the fake object cache, key => value */
    private array $cache = [];

    /** @var list<string> */
    private array $cacheReads = [];

    /** @var list<array{key: string, counts: array<string, int>, ttl: int}> */
    private array $cacheWrites = [];

    private function counter(bool $peepso = true, bool $cached = false): MemberDirectoryTypeCounts
    {
        $ownersOf = function (string $type): ?array {
            $this->ownerReads[] = $type;
            return $type === $this->unreadableType ? null : self::OWNERS[$type];
        };

        $newSearch = function (array $args, ?int $viewer, string $term): object {
            $this->searches[] = ['args' => $args, 'viewer' => $viewer, 'term' => $term];

            /** @var list<int> $include */
            $include = $args['include'] ?? [];
            $pool    = $include === [] ? self::MEMBERS : $include;   // WP: empty include = no constraint
            $hidden  = $viewer === null ? self::HIDDEN_FROM_ANONYMOUS : self::HIDDEN_FROM_SIGNED_IN;
            $listed  = array_values(array_diff($pool, $hidden));

            return new class ($listed) {
                /** @var list<int> */
                public array $results;
                public int $total;

                /** @param list<int> $listed */
                public function __construct(array $listed)
                {
                    $this->results = array_slice($listed, 0, 1);
                    $this->total   = count($listed);
                }
            };
        };

        $cacheGet = function (string $key): mixed {
            $this->cacheReads[] = $key;
            return $this->cache[$key] ?? false;
        };
        $cacheSet = function (string $key, array $counts, int $ttl): void {
            $this->cacheWrites[] = ['key' => $key, 'counts' => $counts, 'ttl' => $ttl];
            $this->cache[$key]   = $counts;
        };

        return new MemberDirectoryTypeCounts(
            \Closure::fromCallable($ownersOf),
            $peepso ? \Closure::fromCallable($newSearch) : null,
            $cached ? \Closure::fromCallable($cacheGet) : null,
            $cached ? \Closure::fromCallable($cacheSet) : null,
        );
    }

    /** The cache key of one viewer (0 = every signed-out visitor). */
    private static function key(int $viewer): string
    {
        return 'counts:v1:' . $viewer;
    }

    /** UsersEndpoint.php with comments stripped and whitespace collapsed. */
    private static function endpointCode(): string
    {
        $src = file_get_contents(dirname(__DIR__, 2) . '/app/Domain/Core/REST/UsersEndpoint.php');
        self::assertIsString($src, 'cannot read UsersEndpoint.php');
        $code = '';
        foreach (token_get_all($src) as $t) {
            if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($t) ? $t[1] : $t;
        }
        return (string) preg_replace('/\s+/', ' ', $code);
    }

    /** Just the body of members(), so neighbouring routes cannot satisfy a check. */
    private static function membersBody(): string
    {
        $code  = self::endpointCode();
        $start = strpos($code, 'function members(');
        self::assertIsInt($start, 'members() not found');
        $next = strpos($code, ' function ', $start + 10);
        return $next === false ? substr($code, $start) : substr($code, $start, $next - $start);
    }

    public function testEachChipCountsOnlyTheOwnersThisViewerMayList(): void
    {
        self::assertSame(
            ['validator' => 2, 'project' => 1, 'nft' => 0, 'dao' => 0],
            $this->counter()->forViewer(self::VIEWER)
        );
    }

    public function testASignedOutViewerGetsTheSignedOutFilter(): void
    {
        $counts = $this->counter()->forViewer(0);

        self::assertSame(['validator' => 1, 'project' => 1, 'nft' => 0, 'dao' => 0], $counts);
        self::assertSame([null, null, null], array_column($this->searches, 'viewer'), 'anonymous is passed as null, as members() does');
    }

    public function testAnEmptyOwnerSetIsZeroAndNeverSearched(): void
    {
        $counts = $this->counter()->forViewer(self::VIEWER);

        self::assertSame(0, $counts['nft']);
        self::assertCount(3, $this->searches, 'no search for the type nobody owns');
        foreach ($this->searches as $search) {
            self::assertNotSame([], $search['args']['include']);
        }
    }

    public function testTheSearchIsTheListsSearchForOneTypeWithAnEmptyTerm(): void
    {
        $this->counter()->forViewer(self::VIEWER);

        self::assertSame(
            [
                'args'   => ['number' => 1, 'offset' => 0, 'fields' => 'ID', 'count_total' => true, 'cache_results' => false, 'orderby' => 'username', 'order' => 'ASC', 'include' => [1, 3, 5]],
                'viewer' => self::VIEWER,
                'term'   => '',
            ],
            $this->searches[0]
        );
        self::assertSame(['validator', 'project', 'nft', 'dao'], $this->ownerReads);
    }

    public function testWithoutPeepSoEveryChipIsZero(): void
    {
        self::assertSame(
            ['validator' => 0, 'project' => 0, 'nft' => 0, 'dao' => 0],
            $this->counter(peepso: false)->forViewer(self::VIEWER)
        );
        self::assertSame([], $this->ownerReads, 'nothing is read when nothing can be counted');
    }

    // ── The per-viewer cache (B5c-2) ─────────────────────────────────

    public function testASecondReadForTheSameViewerIsServedFromTheCache(): void
    {
        $counter = $this->counter(cached: true);
        $first   = $counter->forViewer(self::VIEWER);
        $reads   = count($this->ownerReads);
        $finds   = count($this->searches);

        self::assertSame($first, $counter->forViewer(self::VIEWER));
        self::assertCount($reads, $this->ownerReads, 'no owner read on a hit');
        self::assertCount($finds, $this->searches, 'no search on a hit');
    }

    public function testTheEntryIsKeptForTheContractsSixtySeconds(): void
    {
        self::assertSame(60, MemberDirectoryTypeCounts::CACHE_TTL, 'the contract states the chip lag as 60 s');

        $this->counter(cached: true)->forViewer(self::VIEWER);

        self::assertSame(
            [['key' => self::key(self::VIEWER), 'counts' => ['validator' => 2, 'project' => 1, 'nft' => 0, 'dao' => 0], 'ttl' => 60]],
            $this->cacheWrites
        );
    }

    public function testEachSignedInViewerHasTheirOwnEntry(): void
    {
        $counter = $this->counter(cached: true);
        $counter->forViewer(6);
        $counter->forViewer(7);

        self::assertSame([self::key(6), self::key(7)], array_column($this->cacheWrites, 'key'));
        self::assertSame([6, 6, 6, 7, 7, 7], array_column($this->searches, 'viewer'), 'each counted through their own filter');
    }

    public function testEverySignedOutVisitorSharesOneEntryThatNoSignedInViewerTouches(): void
    {
        $counter = $this->counter(cached: true);
        $counter->forViewer(self::VIEWER);
        self::assertNotContains(self::key(0), $this->cacheReads, 'a signed-in viewer never reads the shared entry');
        self::assertNotContains(self::key(0), array_column($this->cacheWrites, 'key'), 'nor writes it');

        $this->searches = [];
        self::assertSame(['validator' => 1, 'project' => 1, 'nft' => 0, 'dao' => 0], $counter->forViewer(0));
        self::assertSame([null, null, null], array_column($this->searches, 'viewer'), 'the shared entry is counted through the signed-out filter');
        self::assertSame(['validator' => 1, 'project' => 1, 'nft' => 0, 'dao' => 0], $counter->forViewer(-3), 'a non-positive id is a signed-out visitor');
        self::assertCount(3, $this->searches, 'served from the one shared entry');
    }

    public function testASignedInViewerIsNeverServedTheSharedEntry(): void
    {
        $this->cache[self::key(0)] = ['validator' => 99, 'project' => 99, 'nft' => 99, 'dao' => 99];

        self::assertSame(
            ['validator' => 2, 'project' => 1, 'nft' => 0, 'dao' => 0],
            $this->counter(cached: true)->forViewer(self::VIEWER)
        );
    }

    public function testWithoutPeepSoNothingIsReadFromOrWrittenToTheCache(): void
    {
        $this->cache[self::key(self::VIEWER)] = ['validator' => 5, 'project' => 5, 'nft' => 5, 'dao' => 5];

        self::assertSame(
            ['validator' => 0, 'project' => 0, 'nft' => 0, 'dao' => 0],
            $this->counter(peepso: false, cached: true)->forViewer(self::VIEWER),
            'fail closed, even over a cached entry'
        );
        self::assertSame([], $this->cacheReads);
        self::assertSame([], $this->cacheWrites);
    }

    public function testATypeWhoseOwnersCannotBeReadIsZeroAndTheCountsAreNotKept(): void
    {
        $this->unreadableType = 'validator';
        $counter              = $this->counter(cached: true);

        self::assertSame(['validator' => 0, 'project' => 1, 'nft' => 0, 'dao' => 0], $counter->forViewer(self::VIEWER));
        self::assertNotContains([], array_column(array_column($this->searches, 'args'), 'include'), 'never searched without a constraint');
        self::assertSame([], $this->cacheWrites);

        $this->unreadableType = '';
        self::assertSame(['validator' => 2, 'project' => 1, 'nft' => 0, 'dao' => 0], $counter->forViewer(self::VIEWER), 'right again at the next read');
    }

    /** @return iterable<string, array{0: mixed}> */
    public static function notFourCounts(): iterable
    {
        yield 'a miss'               => [false];
        yield 'not an array'         => ['2,1,0,0'];
        yield 'empty'                => [[]];
        yield 'a key missing'        => [['validator' => 2, 'project' => 1, 'nft' => 0]];
        yield 'an extra key'         => [['validator' => 2, 'project' => 1, 'nft' => 0, 'dao' => 0, 'other' => 1]];
        yield 'keys out of order'    => [['project' => 1, 'validator' => 2, 'nft' => 0, 'dao' => 0]];
        yield 'a numeric string'     => [['validator' => '2', 'project' => 1, 'nft' => 0, 'dao' => 0]];
        yield 'a negative count'     => [['validator' => -1, 'project' => 1, 'nft' => 0, 'dao' => 0]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notFourCounts')]
    public function testAnEntryThatIsNotFourCountsIsRecountedAndReplaced(mixed $entry): void
    {
        $this->cache[self::key(self::VIEWER)] = $entry;

        self::assertSame(
            ['validator' => 2, 'project' => 1, 'nft' => 0, 'dao' => 0],
            $this->counter(cached: true)->forViewer(self::VIEWER)
        );
        self::assertCount(1, $this->cacheWrites);
    }

    // ── The listed type's chip is the list's own total ────────────────

    public function testTheListedTypesChipIsTheListsTotal(): void
    {
        $cached = ['validator' => 2, 'project' => 1, 'nft' => 0, 'dao' => 0];

        self::assertSame(
            ['validator' => 3, 'project' => 1, 'nft' => 0, 'dao' => 0],
            MemberDirectoryTypeCounts::withListedTotal($cached, 'validator', 3)
        );
        self::assertSame(
            ['validator' => 2, 'project' => 1, 'nft' => 0, 'dao' => 0],
            MemberDirectoryTypeCounts::withListedTotal($cached, 'project', 1),
            'only the listed chip changes'
        );
        self::assertSame(
            ['validator' => 2, 'project' => 0, 'nft' => 0, 'dao' => 0],
            MemberDirectoryTypeCounts::withListedTotal($cached, 'project', 0)
        );
    }

    public function testAnUnknownTotalOrTypeLeavesTheCountsAlone(): void
    {
        $cached = ['validator' => 2, 'project' => 1, 'nft' => 0, 'dao' => 0];

        self::assertSame($cached, MemberDirectoryTypeCounts::withListedTotal($cached, 'validator', null), 'other filters narrowed the list');
        self::assertSame($cached, MemberDirectoryTypeCounts::withListedTotal($cached, '', 5), 'no type listed');
        self::assertSame($cached, MemberDirectoryTypeCounts::withListedTotal($cached, 'other', 5), 'not a chip');
        self::assertSame(
            ['validator' => 0, 'project' => 1, 'nft' => 0, 'dao' => 0],
            MemberDirectoryTypeCounts::withListedTotal($cached, 'validator', -4),
            'never negative'
        );
    }

    /** One owner set for both, so a chip and its list can't differ on who shows their pages. */
    public function testTheListStartsFromTheSetTheChipsCount(): void
    {
        self::assertStringContainsString('MemberDirectoryTypeCounts::ownersOrUnknown($type) ?? []', self::membersBody());
        self::assertStringNotContainsString('getUserIdsOwningPagesOfType', self::endpointCode());
    }

    /**
     * members() reaches Plugin::instance() and PeepSo, so it cannot run in a
     * unit test (MembersBoundsEnforcementTest reads it the same way). Its two
     * exits for an exact `?type=X` request are pinned here: the empty-owner
     * exit and the populated payload.
     */
    public function testMembersCorrectsTheListedChipAtTheEmptyOwnerExit(): void
    {
        self::assertStringContainsString(
            'if ($typeIds === []) { return self::membersEmptyResponse($page, $perPage, \\BCC\\Trust\\Core\\Support\\MemberDirectoryTypeCounts::withListedTotal($typeCounts, $type, 0)); }',
            self::membersBody()
        );
    }

    public function testMembersCorrectsTheListedChipInThePayloadOnlyWhenNothingElseNarrowedIt(): void
    {
        self::assertStringContainsString(
            "'type_counts' => \\BCC\\Trust\\Core\\Support\\MemberDirectoryTypeCounts::withListedTotal(\$typeCounts, \$type, (\$q === '' && \$verifiedAxes === [] && !\$mentorFilter) ? \$total : null),",
            self::membersBody()
        );
    }

    public function testMembersReadsTheCachedCountsOnceAndPassesThemUnchangedAtTheNarrowedExits(): void
    {
        $body = self::membersBody();

        self::assertSame(1, substr_count($body, 'MemberDirectoryTypeCounts::live()->forViewer($viewerId)'));
        self::assertSame(1, substr_count($body, "'type_counts' =>"), 'one payload carries the counts');
        // The remaining empty exits (a verified, mentors or q filter left
        // nothing) are narrowed lists: their totals say nothing about a chip.
        self::assertSame(4, substr_count($body, 'self::membersEmptyResponse($page, $perPage, $typeCounts)'));
        self::assertSame(5, substr_count($body, 'self::membersEmptyResponse('));
    }
}
