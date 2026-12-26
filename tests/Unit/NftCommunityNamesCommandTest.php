<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\CLI\NftCommunityNamesCommand;
use BCC\Trust\Onchain\Services\GatedGroupProvisioningService;
use BCC\Trust\Onchain\Services\NftCommunityRename;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * `wp bcc-trust nft-community-names`: which names lose the "Holders: ", what
 * the list shows, and that nothing is written without the exact token, the
 * saved old name and an unchanged name. The real command, service and
 * ApplyGuard over tests/Stubs/nft-community-names-stubs.php.
 */
#[CoversClass(NftCommunityNamesCommand::class)]
#[CoversClass(NftCommunityRename::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class NftCommunityNamesCommandTest extends TestCase
{
    private const ADMIN = 7;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/nft-community-names-stubs.php';
        \NamesWorld::$admins = [self::ADMIN];
    }

    /** @param array<string, mixed> $assoc */
    private static function runCommand(string $direction = 'rename', array $assoc = []): int
    {
        \NamesWorld::$out = [];
        try {
            (new NftCommunityNamesCommand())->{$direction}([], $assoc);
            return 0;
        } catch (\NamesHalt $halt) {
            return $halt->getCode();
        }
    }

    private static function text(): string
    {
        return implode("\n", \NamesWorld::$out);
    }

    private static function tokenFrom(string $direction = 'rename'): string
    {
        self::assertSame(0, self::runCommand($direction));
        self::assertSame(1, preg_match('/ ' . $direction . ' --apply --confirm=([0-9a-f]{16}) /', self::text(), $m), self::text());

        return $m[1];
    }

    private static function apply(string $direction = 'rename', ?string $token = null, int $userId = self::ADMIN): int
    {
        $token ??= self::tokenFrom($direction);

        return self::runCommand($direction, ['apply' => true, 'confirm' => $token, 'user-id' => (string) $userId]);
    }

    // ── Which names ─────────────────────────────────────────────────────

    /** @return iterable<string, array{string, string|null, string, string|null, string|null}> stored name, collection name, description, new name, reason */
    public static function names(): iterable
    {
        yield 'the collection has this name' => ['Holders: Sample Cats', 'Sample Cats', '', 'Sample Cats', null];
        yield 'spaces around the collection name' => ['Holders: Sample Cats', ' Sample Cats ', '', 'Sample Cats', null];
        yield 'renamed later, our description still has it' => ['Holders: Sample Cats', 'Sample Lions', 'On-chain verified holders of Sample Cats. Auto-managed.', 'Sample Cats', null];
        yield 'no collection, our description has it' => ['Holders: Sample Cats', null, 'On-chain verified holders of Sample Cats. Auto-managed.', 'Sample Cats', null];
        yield 'stored "&amp;", collection "&"' => ['Holders: Cats &amp; Dogs', 'Cats & Dogs', '', 'Cats &amp; Dogs', null];
        yield 'stored "&", collection "&amp;"' => ['Holders: Cats & Dogs', 'Cats &amp; Dogs', '', 'Cats & Dogs', null];
        yield 'the prefix twice: only ours goes' => ['Holders: Holders: Cats', 'Holders: Cats', '', 'Holders: Cats', null];
        yield 'another script' => ['Holders: 猫たち', '猫たち', '', '猫たち', null];
        yield 'changed by hand' => ['Holders: Our Cat Club', 'Sample Cats', 'On-chain verified holders of Sample Cats. Auto-managed.', null, NftCommunityRename::LEFT_BY_HAND];
        yield 'other letter case is by hand' => ['Holders: sample cats', 'Sample Cats', '', null, NftCommunityRename::LEFT_BY_HAND];
        yield 'our sentence inside a longer text is not proof' => ['Holders: Cats', 'Lions', 'On-chain verified holders of Cats. Auto-managed. And more.', null, NftCommunityRename::LEFT_BY_HAND];
        yield 'nothing known' => ['Holders: Sample Cats', null, 'A club.', null, NftCommunityRename::LEFT_NO_COLLECTION];
        yield 'blank collection name' => ['Holders: Sample Cats', '  ', '', null, NftCommunityRename::LEFT_NO_COLLECTION];
        yield 'nothing after the prefix' => ['Holders: ', '', '', null, NftCommunityRename::LEFT_EMPTY];
        yield 'nothing after the prefix, trimmed' => ['Holders:', '', '', null, NftCommunityRename::LEFT_EMPTY];
        yield 'no prefix' => ['Sample Cats', 'Sample Cats', '', null, null];
        yield 'the word without our spelling' => ['holders: Sample Cats', 'Sample Cats', '', null, null];
        yield 'the prefix in the middle' => ['All Holders: Cats', 'Cats', '', null, null];
    }

    #[DataProvider('names')]
    public function testWhichNamesAreOurs(string $stored, ?string $collection, string $description, ?string $to, ?string $reason): void
    {
        \NamesWorld::add(1, $stored, 'holders', $collection, $description);

        self::assertSame(['to' => $to, 'reason' => $reason], NftCommunityRename::newName(\NamesWorld::$communities[1]));
    }

    public function testOnlyNftCommunitiesAreRenamed(): void
    {
        \NamesWorld::add(1, 'Holders: Sample Cats', '', 'Sample Cats');
        \NamesWorld::add(2, 'Holders: Sample Dogs', 'delegators', 'Sample Dogs');
        \NamesWorld::add(3, 'Holders: Sample Birds', 'hall', 'Sample Birds');
        \NamesWorld::add(4, 'Holders: Sample Fish', 'holders', 'Sample Fish', '', 'draft');

        self::assertSame(0, self::apply());

        self::assertSame(
            [1 => 'Holders: Sample Cats', 2 => 'Holders: Sample Dogs', 3 => 'Holders: Sample Birds', 4 => 'Sample Fish'],
            \NamesWorld::names()
        );
    }

    // ── The list ────────────────────────────────────────────────────────

    public function testADryRunShowsEveryNameAndWritesNothing(): void
    {
        \NamesWorld::add(1, 'Holders: Cats &amp; Dogs', 'holders', 'Cats & Dogs');
        \NamesWorld::add(2, 'Holders: Our Club', 'holders', 'Sample Birds');
        \NamesWorld::add(3, 'Sample Fish', 'holders', 'Sample Fish');
        \NamesWorld::add(4, "Holders: Evil\e[2J\u{202E}Name", 'holders', "Evil\e[2J\u{202E}Name");
        \NamesWorld::add(5, 'Holders: Five', 'holders', 'Five');
        $before = \NamesWorld::names();

        self::assertSame(0, self::runCommand());

        $text = self::text();
        self::assertStringContainsString("Names to write: 3\n  #1 address-1 [publish]\n      old: Holders: Cats & Dogs\n      new: Cats & Dogs\n", $text);
        self::assertStringContainsString('new: Evil?[2J?Name', $text, 'control and invisible characters are shown, not sent to the terminal');
        self::assertStringContainsString('new: Five', $text, 'the second batch is read too');
        self::assertStringContainsString("Left alone: 1\n  #2 address-2: Holders: Our Club (" . NftCommunityRename::LEFT_BY_HAND . ')', $text);
        self::assertStringContainsString('Already without "Holders: ": 1', $text);
        self::assertStringContainsString('DRY RUN: nothing was written.', $text);
        self::assertStringNotContainsString('>>>', $text);
        self::assertSame([$before, [], [], []], [\NamesWorld::names(), \NamesWorld::$saved, \NamesWorld::$steps, \NamesWorld::$audit]);
    }

    /** @return iterable<string, array{string}> */
    public static function memberMadeNames(): iterable
    {
        yield 'the same' => ['Sample Cats'];
        yield 'letter case and spaces' => ['sampleCATS '];
        yield 'an invisible character' => ["Sample\u{200B} Cats"];
        yield 'with the old prefix' => ['Holders: Sample Cats'];
    }

    #[DataProvider('memberMadeNames')]
    public function testAMemberMadeCommunityWithTheSameNameIsMarked(string $name): void
    {
        \NamesWorld::add(1, 'Holders: Sample Cats', 'holders', 'Sample Cats');
        \NamesWorld::add(2, 'Holders: Sample Dogs', 'holders', 'Sample Dogs');
        \NamesWorld::add(9, $name, '', null, '', 'draft');

        self::assertSame(0, self::runCommand());

        $text = self::text();
        self::assertStringContainsString("new: Sample Cats\n  >>> CHECK, SAME NAME, MADE BY A MEMBER: #9 address-9 [draft]: ", $text);
        self::assertSame(1, substr_count($text, '>>> CHECK'), 'only on the community it concerns');
        self::assertStringContainsString('>>> Marked above: 1. A community made by a member has the same name.', $text);
        self::assertSame($name, \NamesWorld::$communities[9]['name']);
    }

    public function testOtherCommunitiesOfTheSameNameAreShownWithoutTheMark(): void
    {
        \NamesWorld::add(1, 'Holders: Sample Cats', 'holders', 'Sample Cats');
        \NamesWorld::add(2, 'Holders: Sample Cats', 'holders', 'Sample Cats');
        \NamesWorld::add(3, 'Sample Cats', 'hall');
        \NamesWorld::add(4, 'Sample Cats', '', null, '', 'trash');

        self::assertSame(0, self::runCommand());

        $text = self::text();
        self::assertStringContainsString("same name (holders): #2 address-2 [publish]: Sample Cats\n      same name (hall): #3 ", $text);
        self::assertStringContainsString('same name (holders): #1 address-1', $text);
        self::assertStringNotContainsString('>>>', $text, 'a deleted community is not one anybody can take for another');
        self::assertStringNotContainsString('#4 ', $text);
    }

    #[DataProvider('failingReads')]
    public function testAListThatCouldNotBeReadToTheEndIsNoList(int $failsAt): void
    {
        foreach (range(1, 5) as $id) {
            \NamesWorld::add($id, 'Holders: C' . $id, 'holders', 'C' . $id);
        }
        \NamesWorld::$readFailsAt = $failsAt;

        self::assertSame(3, self::runCommand());

        self::assertStringContainsString('could not all be read', self::text());
        self::assertStringNotContainsString('--confirm=', self::text());
    }

    /** @return iterable<string, array{int}> */
    public static function failingReads(): iterable
    {
        yield 'first batch' => [1];
        yield 'second batch' => [2];
    }

    // ── Applying ────────────────────────────────────────────────────────

    public function testApplySavesTheOldNameFirstThenWritesAndClearsOnlyItsOwnCopies(): void
    {
        \NamesWorld::add(1, "Holders: O'Neil \\ \"Cats\" 猫", 'holders', "O'Neil \\ \"Cats\" 猫");
        \NamesWorld::add(2, 'Holders: Our Club', 'holders', 'Sample Birds');
        \NamesWorld::add(3, 'Sample Fish', 'holders', 'Sample Fish');

        self::assertSame(0, self::apply(), self::text());

        self::assertSame([1 => "O'Neil \\ \"Cats\" 猫", 2 => 'Holders: Our Club', 3 => 'Sample Fish'], \NamesWorld::names());
        self::assertSame(['save:1', 'write:1', 'cache:1', 'hot-feed'], \NamesWorld::$steps);
        self::assertSame(
            ['first' => "Holders: O'Neil \\ \"Cats\" 猫", 'last' => "O'Neil \\ \"Cats\" 猫"],
            json_decode(\NamesWorld::$saved[1], true)
        );
        self::assertSame(
            [['nft_community_names_rename', null, ['environment' => 'unknown', 'written' => 1, 'changed' => 0, 'failed' => 0, 'not_tried' => 0], 'system', self::ADMIN]],
            \NamesWorld::$audit
        );
    }

    public function testASecondRunHasNothingToWrite(): void
    {
        \NamesWorld::add(1, 'Holders: Sample Cats', 'holders', 'Sample Cats');
        self::apply();
        \NamesWorld::$steps = [];

        self::assertSame(0, self::runCommand());
        self::assertStringContainsString('Names to write: 0', self::text());
        self::assertStringContainsString('Already without "Holders: ": 1', self::text());
        self::assertStringNotContainsString('--confirm=', self::text());
        self::assertSame([], \NamesWorld::$steps);
    }

    /** @return iterable<string, array{array<string, mixed>, list<mixed>|string|null}> flags, and what happened since the list: arguments for NamesWorld::add(), or a BCC_ENV */
    public static function refusals(): iterable
    {
        yield 'no token' => [['confirm' => null], null];
        yield 'a wrong token' => [['confirm' => '0123456789abcdef'], null];
        yield 'no administrator named' => [['user-id' => null], null];
        yield 'not an administrator' => [['user-id' => '8'], null];
        yield 'no such account' => [['user-id' => '5000'], null];
        yield 'an unknown flag' => [['force' => true], null];
        yield 'a new community to rename since the list' => [[], [3, 'Holders: Sample Fish', 'holders', 'Sample Fish']];
        yield 'one renamed by hand since the list' => [[], [2, 'Club', 'holders', 'Sample Dogs']];
        yield 'a member took the name since the list' => [[], [3, 'Sample Dogs', '']];
        yield 'the token of another environment' => [[], 'staging'];
    }

    /**
     * @param array<string, mixed>      $flags
     * @param list<mixed>|string|null $since
     */
    #[DataProvider('refusals')]
    public function testNothingIsWrittenWithoutTheExactTokenAndAnAdministrator(array $flags, array|string|null $since): void
    {
        \NamesWorld::add(1, 'Holders: Sample Cats', 'holders', 'Sample Cats');
        \NamesWorld::add(2, 'Holders: Sample Dogs', 'holders', 'Sample Dogs');
        $token = self::tokenFrom();
        if (is_array($since)) {
            \NamesWorld::add(...$since);
        } elseif (is_string($since)) {
            define('BCC_ENV', $since);
        }
        $before = \NamesWorld::names();
        $assoc  = array_filter($flags + ['apply' => true, 'confirm' => $token, 'user-id' => (string) self::ADMIN], static fn (mixed $v): bool => $v !== null);

        self::assertSame(2, self::runCommand('rename', $assoc), self::text());

        self::assertSame([$before, [], [], []], [\NamesWorld::names(), \NamesWorld::$saved, \NamesWorld::$steps, \NamesWorld::$audit]);
    }

    public function testATokenOfTheRenameDoesNotUndo(): void
    {
        self::assertNotSame(
            NftCommunityRename::token('production', NftCommunityRename::RENAME, []),
            NftCommunityRename::token('production', NftCommunityRename::UNDO, [])
        );
    }

    public function testANameThatIsNotSavedIsNotChanged(): void
    {
        \NamesWorld::add(1, 'Holders: Sample Cats', 'holders', 'Sample Cats');
        \NamesWorld::add(2, 'Holders: Sample Dogs', 'holders', 'Sample Dogs');
        \NamesWorld::$saveFails = [1];

        self::assertSame(3, self::apply());

        self::assertSame([1 => 'Holders: Sample Cats', 2 => 'Sample Dogs'], \NamesWorld::names());
        self::assertSame(['save:1', 'save:2', 'write:2', 'cache:2', 'hot-feed'], \NamesWorld::$steps);
        self::assertSame(1, \NamesWorld::$audit[0][2]['failed'], 'the run is recorded although part of it failed');
    }

    /** An older saved name that could not be replaced is not taken for this one. */
    public function testASavedNameFromBeforeIsNotEnough(): void
    {
        \NamesWorld::add(1, 'Holders: Sample Cats', 'holders', 'Sample Cats');
        \NamesWorld::$saved     = [1 => '{"first":"Holders: Older","last":"Sample Cats"}'];
        \NamesWorld::$saveFails = [1];

        self::assertSame(3, self::apply());
        self::assertSame([1 => 'Holders: Sample Cats'], \NamesWorld::names());
    }

    public function testANameChangedInBetweenStays(): void
    {
        \NamesWorld::add(1, 'Holders: Sample Cats', 'holders', 'Sample Cats');
        \NamesWorld::$changedMeanwhile = [1 => 'By hand'];

        self::assertSame(0, self::apply());

        self::assertSame([1 => 'By hand'], \NamesWorld::names());
        self::assertStringContainsString('Names written: 0 · changed by somebody since the list: 1 · failed: 0 · not tried: 0', self::text());
        self::assertNotContains('hot-feed', \NamesWorld::$steps, 'nothing changed, so no cache is touched');
        self::assertNotContains('cache:1', \NamesWorld::$steps);
    }

    public function testARunStopsAfterTooManyFailures(): void
    {
        foreach (range(1, 8) as $id) {
            \NamesWorld::add($id, 'Holders: C' . $id, 'holders', 'C' . $id);
        }
        \NamesWorld::$writeFails = range(1, 8);

        self::assertSame(3, self::apply());
        self::assertStringContainsString('failed: 5 · not tried: 3', self::text());
    }

    public function testAnErrorOnOneNameDoesNotStopTheOthersOrTheRecord(): void
    {
        \NamesWorld::add(1, 'Holders: Sample Cats', 'holders', 'Sample Cats');
        \NamesWorld::add(2, 'Holders: Sample Dogs', 'holders', 'Sample Dogs');
        \NamesWorld::$throws = [1];

        self::assertSame(3, self::apply());
        self::assertSame('Sample Dogs', \NamesWorld::$communities[2]['name']);
        self::assertSame(['written' => 1, 'changed' => 0, 'failed' => 1, 'not_tried' => 0], array_slice(\NamesWorld::$audit[0][2], 1));
    }

    // ── Undo ────────────────────────────────────────────────────────────

    public function testUndoPutsBackOnlyTheNamesStillOurs(): void
    {
        foreach (['Cats &amp; Dogs', 'Birds', 'Fish', 'Mice'] as $i => $name) {
            \NamesWorld::add($i + 1, 'Holders: ' . $name, 'holders', $name);
        }
        $before = \NamesWorld::names();
        self::apply();
        \NamesWorld::$communities[2]['name'] = 'By hand';
        \NamesWorld::$steps = \NamesWorld::$audit = [];

        self::assertSame(0, self::runCommand('undo'));
        self::assertStringContainsString("Names to write: 3\n  #1 address-1 [publish]\n      old: Cats & Dogs\n      new: Holders: Cats & Dogs", self::text());
        self::assertStringContainsString("Left alone: 1\n  #2 address-2: By hand (" . NftCommunityRename::LEFT_CHANGED_SINCE . ')', self::text());
        self::assertSame([], \NamesWorld::$steps, 'a dry run writes nothing');

        self::assertSame(0, self::apply('undo'), self::text());
        self::assertSame([2 => 'By hand'] + $before, [2 => \NamesWorld::$communities[2]['name']] + \NamesWorld::names());
        self::assertSame(['write:1', 'forget:1', 'cache:1'], array_slice(\NamesWorld::$steps, 0, 3));
        self::assertSame('hot-feed', \NamesWorld::$steps[array_key_last(\NamesWorld::$steps)]);
        self::assertSame([2], array_keys(\NamesWorld::$saved));
        self::assertSame('nft_community_names_undo', \NamesWorld::$audit[0][0]);

        self::assertSame(0, self::runCommand('undo'));
        self::assertStringContainsString('Names to write: 0', self::text());
    }

    public function testASavedNameThatCannotBeReadIsLeftAlone(): void
    {
        \NamesWorld::add(1, 'Sample Cats', 'holders', 'Sample Cats');
        \NamesWorld::$saved = [1 => 'not json'];

        self::assertSame(0, self::runCommand('undo'));
        self::assertStringContainsString("Names to write: 0\nLeft alone: 1", self::text());
    }

    public function testThePrefixIsTheOneThatWasWritten(): void
    {
        self::assertSame('Holders: ', GatedGroupProvisioningService::OLD_NAME_PREFIX);
    }
}
