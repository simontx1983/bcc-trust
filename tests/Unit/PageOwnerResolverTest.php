<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\PeepSoQueryRepository;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Core\Services\PageOwnerResolver;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Who owns a page, who doesn't, and "it could not be read", through the real
 * PeepSoQueryRepository. The SQL itself runs in PageOwnerReadIntegrationTest.
 */
#[CoversClass(PageOwnerResolver::class)]
#[CoversClass(PeepSoQueryRepository::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PageOwnerResolverTest extends TestCase
{
    private const PAGE    = 10;
    private const OTHER   = 11;
    private const OWNER   = 5;
    private const AUTHOR  = 6;
    private const MEMBERS = 'wp_peepso_page_members';

    private PageOwnerResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        require_once CoreSibling::require('src/Contracts/PageOwnerResolverInterface.php');
        require_once dirname(__DIR__) . '/Stubs/page-owner-resolver-stubs.php';
        \OwnerWorld::reset();
        \OwnerWorld::$authors = [self::PAGE => self::AUTHOR, self::OTHER => self::AUTHOR];
        $GLOBALS['wpdb']      = new \OwnerWpdb();
        $this->resolver       = new PageOwnerResolver();
    }

    public function testTheOwnerRowDecidesNotTheAuthor(): void
    {
        \OwnerWorld::$rows[self::MEMBERS] = [[self::PAGE, self::OWNER]];

        self::assertSame([self::OWNER], $this->resolver->ownersOrFail(self::PAGE));
        self::assertTrue($this->resolver->isOwner(self::PAGE, self::OWNER));
        self::assertFalse($this->resolver->isOwner(self::PAGE, self::AUTHOR));
        self::assertFalse($this->resolver->isOwner(self::PAGE, 0));
        self::assertSame(self::OWNER, $this->resolver->getPageOwner(self::PAGE));
        self::assertCount(2, \OwnerWorld::$queries, 'the table, then its rows; after that it is remembered');
    }

    public function testWithoutAnOwnerRowItIsTheAuthor(): void
    {
        self::assertTrue($this->resolver->isOwner(self::PAGE, self::AUTHOR));

        \OwnerWorld::$authors[self::OTHER] = 0;
        self::assertSame([], $this->resolver->ownersOrFail(self::OTHER), 'nobody has claimed it');
        self::assertSame(0, $this->resolver->getPageOwner(self::OTHER));
        self::assertSame([], $this->resolver->ownersOrFail(404), 'there is no such page');
    }

    public function testAMembersOwnPageNeedsNoRead(): void
    {
        self::assertTrue($this->resolver->isOwner(MemberSelfPageService::selfPageId(self::OWNER), self::OWNER));
        self::assertFalse($this->resolver->isOwner(MemberSelfPageService::selfPageId(self::OWNER), self::AUTHOR));
        self::assertSame([], \OwnerWorld::$queries);
    }

    /** @return iterable<string, array{string}> */
    public static function failures(): iterable
    {
        yield 'the check for the table' => ['SHOW TABLES'];
        yield 'the owner rows'          => ['pm_user_id'];
        yield 'the author'              => ['post_author'];
    }

    /** Nothing of a failed read stays: the next question gets the real answer. */
    #[DataProvider('failures')]
    public function testAFailedReadIsNeverAnAnswerAndNeverRemembered(string $fails): void
    {
        if ($fails === 'post_author') {
            \OwnerWorld::$notFound = [self::PAGE]; // WordPress's answer for a failed read, too
        } else {
            \OwnerWorld::$rows[self::MEMBERS] = [[self::PAGE, self::OWNER]];
        }
        \OwnerWorld::$fails = $fails;

        $this->resolver->primeOwnerCache([self::PAGE, self::OTHER]);
        foreach ([self::OWNER, self::AUTHOR] as $member) {
            self::assertNull($this->resolver->isOwner(self::PAGE, $member));
        }
        try {
            $this->resolver->ownersOrFail(self::PAGE);
            self::fail('it answered');
        } catch (RepositoryReadFailure) {
            $this->addToAssertionCount(1);
        }
        self::assertSame($fails === 'post_author' ? 0 : self::AUTHOR, $this->resolver->getPageOwner(self::PAGE), 'only to show something');

        \OwnerWorld::$fails = null;
        $owner = $fails === 'post_author' ? self::AUTHOR : self::OWNER;
        self::assertTrue($this->resolver->isOwner(self::PAGE, $owner));
        self::assertSame($owner, $this->resolver->getPageOwner(self::PAGE));
    }

    /** What only the owner may do is refused, with one line in the log and nobody named. */
    public function testWithTwoOwnersNobodyIsTheOwner(): void
    {
        \OwnerWorld::$rows[self::MEMBERS] = [[self::PAGE, self::OWNER], [self::PAGE, 7]];

        self::assertSame([self::OWNER, 7], $this->resolver->ownersOrFail(self::PAGE), 'both, for what an owner may not do');
        self::assertSame([], \OwnerWorld::$logged);
        foreach ([self::OWNER, 7, self::AUTHOR] as $member) {
            self::assertFalse($this->resolver->isOwner(self::PAGE, $member));
        }
        self::assertSame(self::OWNER, $this->resolver->getPageOwner(self::PAGE), 'the first one, always');
        self::assertCount(1, \OwnerWorld::$logged);
        self::assertStringEndsWith('{"page_id":10}', \OwnerWorld::$logged[0]);
    }

    /** For what nobody may do for their own page. */
    public function testAPageIsOwnToEveryOwnerAndToItsAuthor(): void
    {
        \OwnerWorld::$rows[self::MEMBERS] = [[self::PAGE, self::OWNER], [self::PAGE, 7]];
        $own = fn (int $member): ?bool => (new PageOwnerResolver())->isOwnPage(self::PAGE, $member);

        self::assertSame([true, true, true, false, false], array_map($own, [self::OWNER, 7, self::AUTHOR, 8, 0]));
        self::assertTrue($this->resolver->isOwnPage(MemberSelfPageService::selfPageId(8), 8));
        self::assertFalse($this->resolver->isOwnPage(MemberSelfPageService::selfPageId(8), 7));

        (new \ReflectionProperty(PageOwnerResolver::class, 'ownerCache'))->setValue(null, []);
        \OwnerWorld::$fails = 'pm_user_id';
        self::assertSame([null, true, null], array_map($own, [self::OWNER, self::AUTHOR, 8]));
    }

    public function testTheSamePersonTwiceIsOneOwner(): void
    {
        \OwnerWorld::$rows[self::MEMBERS] = [[self::PAGE, self::OWNER], [self::PAGE, self::OWNER]];

        self::assertTrue($this->resolver->isOwner(self::PAGE, self::OWNER));
        self::assertSame([], \OwnerWorld::$logged);
    }

    public function testAListIsReadAtOnceAndOnce(): void
    {
        \OwnerWorld::$rows[self::MEMBERS] = [[self::OTHER, self::OWNER]];

        $this->resolver->primeOwnerCache([self::PAGE, self::OTHER]);
        $reads = count(\OwnerWorld::$queries);
        self::assertSame([[self::AUTHOR], [self::OWNER]], [$this->resolver->ownersOrFail(self::PAGE), $this->resolver->ownersOrFail(self::OTHER)]);
        $this->resolver->primeOwnerCache([self::PAGE, self::OTHER]);

        self::assertCount($reads, \OwnerWorld::$queries);
    }

    public function testOlderPeepSoTablesAreAskedOnlyForWhatIsMissing(): void
    {
        \OwnerWorld::$tables = [self::MEMBERS, 'wp_peepso_page_users'];
        \OwnerWorld::$rows   = [self::MEMBERS => [[self::PAGE, self::OWNER]], 'wp_peepso_page_users' => [[self::PAGE, 8], [self::OTHER, 9]]];

        self::assertSame([self::PAGE => [self::OWNER], self::OTHER => [9]], PeepSoQueryRepository::ownersOrFail([self::PAGE, self::OTHER]));
    }

    public function testMoreRowsThanOneReadReturnsIsNoAnswer(): void
    {
        \OwnerWorld::$rows[self::MEMBERS] = array_map(static fn (int $id): array => [self::PAGE, $id], range(1, 1000));

        self::assertNull($this->resolver->isOwner(self::PAGE, 1));
    }
}
