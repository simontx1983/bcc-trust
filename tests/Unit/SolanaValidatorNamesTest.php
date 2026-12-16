<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Support\SolanaValidatorNames as Names;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Names are written by strangers. These pin what is refused, what is cleaned,
 * and that two identities publishing the same name are BOTH shown with their
 * short address, never one hidden.
 */
#[CoversClass(Names::class)]
final class SolanaValidatorNamesTest extends TestCase
{
    private const TAG = 'Va1idator1nfo111111111111111111111111111111';

    /** @return array<string, mixed> */
    private static function info(string $identity, ?string $name, bool $tag = true, int $signers = 1): array
    {
        $keys = [['pubkey' => $tag ? self::TAG : 'SomethingElse1111111111111111111111111111111', 'signer' => false]];
        for ($i = 0; $i < $signers; $i++) {
            $keys[] = ['pubkey' => $i === 0 ? $identity : $identity . $i, 'signer' => true];
        }

        return ['pubkey' => 'acct' . $identity, 'account' => ['data' => ['program' => 'config', 'parsed' => [
            'type' => 'validatorInfo',
            'info' => ['keys' => $keys, 'configData' => $name === null ? [] : ['name' => $name]],
        ]]]];
    }

    // ── fromConfigAccounts ───────────────────────────────────────────────

    public function testReadsOneNamePerIdentity(): void
    {
        $out = Names::fromConfigAccounts([self::info('IdA', 'Alpha'), self::info('IdB', 'Beta')]);

        self::assertSame(['IdA' => 'Alpha', 'IdB' => 'Beta'], $out['names']);
        self::assertSame(2, $out['accounts']);
        self::assertSame(0, $out['ambiguous']);
    }

    public function testAnIdentityWithTwoInfoAccountsGetsNoName(): void
    {
        $out = Names::fromConfigAccounts([self::info('IdA', 'Old'), self::info('IdA', 'New'), self::info('IdB', 'Beta')]);

        self::assertSame(['IdB' => 'Beta'], $out['names']);
        self::assertSame(1, $out['ambiguous']);
    }

    public function testAccountsThatAreNotOneSignerValidatorInfoAreSkipped(): void
    {
        $out = Names::fromConfigAccounts([
            self::info('IdA', 'NoTag', false),
            self::info('IdB', 'TwoSigners', true, 2),
            self::info('IdC', 'Kept'),
            ['pubkey' => 'x', 'account' => ['data' => 'base64==']],
            'garbage',
            ['account' => ['data' => ['parsed' => ['type' => 'stakeConfig', 'info' => []]]]],
        ]);

        self::assertSame(['IdC' => 'Kept'], $out['names']);
    }

    public function testNotAListOrNoInfoAccountAtAllIsUnusable(): void
    {
        self::assertNull(Names::fromConfigAccounts(null));
        self::assertNull(Names::fromConfigAccounts('nope'));
        self::assertNull(Names::fromConfigAccounts([]), 'a healthy cluster always has some: empty is not "nobody has a name"');
        self::assertNull(Names::fromConfigAccounts([['account' => ['data' => 'x']]]));
    }

    public function testAnInfoAccountWithNoNameIsReadButNamesNothing(): void
    {
        $out = Names::fromConfigAccounts([self::info('IdA', null), self::info('IdB', 'Beta')]);

        self::assertSame(['IdB' => 'Beta'], $out['names']);
        self::assertSame(2, $out['accounts']);
    }

    // ── clean ────────────────────────────────────────────────────────────

    /** @return array<string, array{string, ?string}> */
    public static function cleaning(): array
    {
        return [
            'plain'                    => ['Hello Validators', 'Hello Validators'],
            'trim and collapse'        => ["  Hello \t  World  ", 'Hello World'],
            'zero width removed'       => ["Hel\u{200B}lo", 'Hello'],
            'bidi override removed'    => ["\u{202E}Hello\u{202C}", 'Hello'],
            'bidi isolate removed'     => ["A\u{2066}B\u{2069}", 'AB'],
            'control removed'          => ["Hel\x00lo\x07", 'Hello'],
            'newline becomes nothing'  => ["Hello\nWorld", 'HelloWorld'],
            'no break space collapses' => ["Hello\u{00A0}\u{00A0}World", 'Hello World'],
            'empty'                    => ['', null],
            'only invisible'           => ["\u{200B}\u{202E}  ", null],
            'an address'               => ['7Np41oeYqPefeNQEHSv1UDhYrehxin3NStELsSKCT4K2', null],
            'a link'                   => ['visit https://evil.example now', null],
            'a bare scheme link'       => ['ftp://x', null],
            'www link'                 => ['www.evil.example', null],
            'non ascii kept'           => ['Validator Ünïcode 日本', 'Validator Ünïcode 日本'],
            'invalid utf8'             => ["Bad\xC3\x28Name", null],
        ];
    }

    #[DataProvider('cleaning')]
    public function testClean(string $raw, ?string $expected): void
    {
        self::assertSame($expected, Names::clean($raw));
    }

    public function testCleanCapsTheLength(): void
    {
        $out = Names::clean(str_repeat('a', 200));

        self::assertSame(Names::MAX_LENGTH, mb_strlen((string) $out));
    }

    public function testCleanKeepsHtmlAsTextForTheOutputLayerToEscape(): void
    {
        // Escaping is the output layer's job. The name is stored as text, not
        // as markup; stripping would corrupt a legitimate "A&B Staking".
        self::assertSame('A&B <Staking>', Names::clean('A&B <Staking>'));
    }

    // ── resolve ──────────────────────────────────────────────────────────

    public function testAUniqueNameIsKeptAsIs(): void
    {
        $out = Names::resolve(['IdA' => 'Alpha', 'IdB' => 'Beta'], ['IdA', 'IdB', 'IdC']);

        self::assertSame(['IdA' => 'Alpha', 'IdB' => 'Beta'], $out['monikers']);
        self::assertSame(0, $out['shared']);
    }

    /** @return array<string, array{string, string}> */
    public static function sameNames(): array
    {
        return [
            'identical'       => ['Coinbase Cloud', 'Coinbase Cloud'],
            'case'            => ['Coinbase Cloud', 'COINBASE CLOUD'],
            'spacing'         => ['Coinbase Cloud', 'Coinbase  Cloud'],
            'punctuation'     => ['Coinbase Cloud', 'Coinbase-Cloud!'],
            'cyrillic a/o/c'  => ['Coinbase Cloud', "C\u{043E}\u{0456}nbase Cl\u{043E}ud"],
            'zero for o'      => ['Coinbase Cloud', 'C0inbase Cl0ud'],
            'one for l'       => ['Coinbase Cloud', 'Coinbase C1oud'],
        ];
    }

    #[DataProvider('sameNames')]
    public function testEveryIdentitySharingANameShowsItsShortAddress(string $first, string $second): void
    {
        $a = 'AAAA1111111111111111111111111111111111aaaa';
        $b = 'BBBB2222222222222222222222222222222222bbbb';
        $c = 'CCCC3333333333333333333333333333333333cccc';

        $out = Names::resolve([$a => $first, $b => $second, $c => 'Different'], [$a, $b, $c]);

        self::assertSame($first . ' (AAAA...aaaa)', $out['monikers'][$a], 'the first is NOT left bare');
        self::assertSame(Names::clean($second) . ' (BBBB...bbbb)', $out['monikers'][$b], 'none is hidden');
        self::assertSame('Different', $out['monikers'][$c], 'a unique name is untouched');
        self::assertSame(2, $out['shared']);
    }

    public function testDifferentNamesAreNotCollapsed(): void
    {
        $out = Names::resolve(['IdA' => 'Alpha Stake', 'IdB' => 'Alpha Stakes'], ['IdA', 'IdB']);

        self::assertSame('Alpha Stake', $out['monikers']['IdA']);
        self::assertSame('Alpha Stakes', $out['monikers']['IdB']);
    }

    public function testOnlyListedIdentitiesAreResolvedAndRefusedNamesAreCounted(): void
    {
        $out = Names::resolve(
            ['IdA' => 'Alpha', 'IdGone' => 'Gone', 'IdB' => "\u{200B}", 'IdC' => 'https://x.test'],
            ['IdA', 'IdB', 'IdC']
        );

        self::assertSame(['IdA' => 'Alpha'], $out['monikers']);
        self::assertSame(2, $out['rejected']);
    }

    public function testANameOfOnlyPunctuationIsNotAName(): void
    {
        $out = Names::resolve(['IdA' => '!!!', 'IdB' => '---'], ['IdA', 'IdB']);

        self::assertSame([], $out['monikers'], 'two empty skeletons must not collide into "shared"');
        self::assertSame(2, $out['rejected']);
        self::assertSame(0, $out['shared']);
    }
}
