<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\CardViewService;
use BCC\Trust\Onchain\Services\ClaimService;
use BCC\Trust\Onchain\Support\ValidatorDisplayName;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The name a validator is shown under: its current name, else a title somebody
 * gave the page, else "Unnamed validator" and the short address. Claimed or
 * not makes no difference.
 *
 * Only the DISPLAYED name follows a rename. `handle` stays the slug from the
 * mint, so a shared `/v/<slug>` link survives it.
 */
#[CoversClass(ValidatorDisplayName::class)]
#[CoversClass(CardViewService::class)]
final class ValidatorProfileMonikerTest extends TestCase
{
    private const ADDRESS = '7Np41oeYqPefeNQEHSv1UDhYrehxin3NStELsSKCT4K2';

    /** The whole rule, by value. */
    #[DataProvider('nameCases')]
    public function testTheDisplayedNamePrefersTheCurrentMoniker(
        string $label,
        ?string $moniker,
        string $storedTitle,
        string $expected
    ): void {
        self::assertSame($expected, self::prefer($moniker, $storedTitle), $label);
    }

    /** @return list<array{0:string,1:?string,2:string,3:string}> */
    public static function nameCases(): array
    {
        return [
            // ⛔ The required case: a stale title with a newer moniker.
            ['a renamed validator', 'Ledger by Bitwise', 'Ledger by Chorus One', 'Ledger by Bitwise'],
            [
                'a validator shutting down',
                '[Shutting down] cosmostation please redelegate',
                'Cosmostation',
                '[Shutting down] cosmostation please redelegate',
            ],
            [
                'a validator decommissioning',
                'Kraken Decommissioning node, re-delegate to another node',
                'Kraken01',
                'Kraken Decommissioning node, re-delegate to another node',
            ],

            // ⛔ The required fallback: no moniker available.
            ['no moniker at all (null)', null, 'Minted Title', 'Minted Title'],
            ['an empty moniker', '', 'Minted Title', 'Minted Title'],
            ['a whitespace-only moniker', "   \t  ", 'Minted Title', 'Minted Title'],

            // ⚠ Production carries monikers with real leading whitespace.
            ['a padded moniker is trimmed', ' polkachu.com', 'polkachu.com', 'polkachu.com'],
            ['a padded renamed moniker', '  Stakecito Labs  ', 'Stakecito', 'Stakecito Labs'],

            // ⚠ THE FALSY-STRING TRAP. '0' is a legal moniker and is falsy in
            // PHP, so an `empty()` or `?:` test would silently fall back to the
            // stale title. Only a `!== ''` comparison keeps it.
            ['the moniker "0"', '0', 'Zero', '0'],

            // Unchanged when they already agree.
            ['moniker equals title', 'Chorus One', 'Chorus One', 'Chorus One'],

            // No name anywhere: the address, in full or shortened, is not one.
            ['the title is the address', null, self::ADDRESS, 'Unnamed validator 7Np41o...T4K2'],
            ['the title is the short address', '', '7Np41o...T4K2', 'Unnamed validator 7Np41o...T4K2'],
            ['the stored name is the short address', '7Np41o...T4K2', self::ADDRESS, 'Unnamed validator 7Np41o...T4K2'],
            ['no title either', null, '', 'Unnamed validator 7Np41o...T4K2'],
            ['a title of spaces', null, '   ', 'Unnamed validator 7Np41o...T4K2'],
            ['only the stored name is the address', '7Np41o...T4K2', 'Chorus One', 'Chorus One'],
        ];
    }

    /**
     * ⚠ The fallback is returned EXACTLY as stored, not trimmed. Trimming it
     * would quietly change what an un-enriched page and every non-validator
     * card renders, which is outside what this change is allowed to touch.
     */
    public function testTheFallbackTitleIsReturnedVerbatim(): void
    {
        self::assertSame('  Padded Title  ', self::prefer(null, '  Padded Title  '));
        self::assertSame('Page title', ValidatorDisplayName::shown(null, '', 'Page title'), 'no validator row: the title');
        self::assertSame('', ValidatorDisplayName::shown(null, ''), 'nothing known: nothing is made up');
        self::assertSame('Unnamed validator short.near', ValidatorDisplayName::shown(null, 'short.near'), 'a short address stays whole');
    }

    /** Nobody can name a node on THORChain, so its address stands alone, in the form it is stored in. */
    public function testAThorchainNodeIsShownByItsAddress(): void
    {
        $node = 'thor1qpgxwq6ga88u3h5hsdyzlrnhpj5yxc6szq3rmf';

        self::assertSame('thor1qpg...3rmf', ValidatorDisplayName::shown('thor1qpg...3rmf', $node, 'thor1qpg...3rmf'));
        self::assertSame('thor1qpg...3rmf', ValidatorDisplayName::shown(null, $node));
        self::assertSame('Our Node', ValidatorDisplayName::shown('thor1qpg...3rmf', $node, 'Our Node'), 'a title somebody gave it');
        self::assertSame('thor1node', ValidatorDisplayName::shown(null, 'thor1node'), 'a short address stays whole');
        self::assertSame('Unnamed validator thorn1...near', ValidatorDisplayName::shown(null, 'thorn1.pool.near'), 'another network');
    }

    /** Without a logo, a card shows letters: from the address, or all unnamed ones would show the same. */
    public function testTheCrestOfAnUnnamedValidatorComesFromItsAddress(): void
    {
        $build = new \ReflectionMethod(CardViewService::class, 'buildCrest');
        $crest = static fn (string $name): array => $build->invoke(null, $name, 'tier', 'neutral');

        $unnamed = $crest(ValidatorDisplayName::shown(null, self::ADDRESS));
        self::assertSame($crest('7Np41o...T4K2'), $unnamed, 'letters and colour as from the short address');
        self::assertSame('7', $unnamed['initials']);
        self::assertSame('M', $crest(ValidatorDisplayName::shown(null, 'mLoWNNabcdefghijkNRfW'))['initials']);
        self::assertSame('CO', $crest('Chorus One')['initials'], 'a name is used as it is');
        self::assertSame('UV', $crest('Unnamed validator of Texas')['initials'], 'also one that begins with the same words');
        self::assertSame('Unnamed validator', ValidatorDisplayName::forCrest('Unnamed validator'));
    }

    public function testStoredIsOnlyARealName(): void
    {
        self::assertSame('Chorus One', ValidatorDisplayName::stored(' Chorus One ', self::ADDRESS));
        self::assertSame('0', ValidatorDisplayName::stored('0', self::ADDRESS));
        self::assertSame('', ValidatorDisplayName::stored('7Np41o...T4K2', self::ADDRESS));
        self::assertSame('', ValidatorDisplayName::stored(null, self::ADDRESS));
    }

    /** The answer to an operator whose wallet doesn't match names the validator the same way. */
    public function testTheAnswerToANonMatchingWalletNamesTheValidator(): void
    {
        $answer = new \ReflectionMethod(ClaimService::class, 'noMatchMessage');
        $to     = static fn (?string $moniker): string => $answer->invoke(null, 'validator', (object) ['moniker' => $moniker, 'operator_address' => self::ADDRESS]);

        self::assertStringContainsString('the operator address for Chorus One. Connect', $to('Chorus One'));
        self::assertStringContainsString('the operator address for Unnamed validator 7Np41o...T4K2. Connect', $to(''));
        self::assertStringContainsString('the operator address for Unnamed validator 7Np41o...T4K2. Connect', $to(null));
    }

    /**
     * ⛔ PAGE IDENTITY IS UNTOUCHED, asserted rather than asserted-in-prose.
     * `handle` must still be the slug, and this service must not acquire the
     * ability to rename a page.
     */
    public function testPageIdentityIsNotTouched(): void
    {
        // ⚠ COMMENT-STRIPPED, and the first run of this case proved why:
        // the only `wp_update_post` in this file is the word inside the new
        // comment explaining that there is no wp_update_post. Asserting over
        // raw source let the file's own prose defeat the check.
        $code = self::codeOnly(self::source());

        self::assertStringContainsString(
            "\$handle = (string) \$post->post_name;",
            $code,
            'the handle must stay the stored slug'
        );
        self::assertStringNotContainsString(
            'wp_update_post',
            $code,
            'nothing in the card service may rewrite a page'
        );
        self::assertStringNotContainsString(
            "'post_name'",
            $code,
            'and it must not write a slug either'
        );
    }

    /**
     * The card reads the name from rows it already has: the directory grid's
     * bundle, or the page's own rows on a single card. A query of its own here
     * would cost one per card in the directory.
     */
    public function testTheCardNamesAValidatorFromRowsItAlreadyHas(): void
    {
        $code = self::codeOnly(self::source());

        $gate = strpos($code, "if (\$kind === 'validator') {\n            \$firstRow = \$chainRows[0] ?? null;");
        self::assertNotFalse($gate, 'only a validator card, and from the rows read before');
        $block = substr($code, $gate, 260);
        self::assertStringContainsString('ValidatorDisplayName::shown($firstRow->moniker, $firstRow->operator_address, $name)', $block);
        self::assertStringNotContainsString('Repository::', $block, 'no query for the name');
    }

    /**
     * The batch that already serves chains, signals and the logo now carries
     * the name too — that is what makes the list path free.
     */
    public function testTheBatchSelectCarriesTheMoniker(): void
    {
        $repo = (string) file_get_contents(
            dirname(__DIR__, 2) . '/app/Domain/Onchain/Repositories/ValidatorRepository.php'
        );
        self::assertNotSame('', $repo);

        // ⛔ ASSERT INSIDE THE BATCH SELECT, NOT ANYWHERE IN THE FILE.
        // A mutation control proved the weaker form worthless: `v.moniker`
        // appears EIGHT times here and six of those predate this change, so
        // deleting it from $selectCols left the file still containing the
        // string and the assertion still green. Scope it to the one select
        // that feeds the prefetched bundle.
        $fn = strpos($repo, 'public static function findCardRowsByPageIds');
        self::assertNotFalse($fn, 'the batch method must exist');

        $assign = strpos($repo, '$selectCols =', $fn);
        self::assertNotFalse($assign, 'the batch must build a column list');

        $end = strpos($repo, '";', $assign);
        self::assertNotFalse($end, 'the column list must terminate');

        $selectCols = substr($repo, $assign, $end - $assign);

        self::assertStringContainsString(
            'v.moniker',
            $selectCols,
            'the batch select itself must fetch the moniker, or the directory '
                . 'grid pays one query per card for the name'
        );
        self::assertStringNotContainsString(
            'SELECT *',
            $selectCols,
            'and it must stay an explicit column list'
        );
        // ⚠ NOT substr_count('moniker: string'). That also matches the
        // `moniker: string|null` already declared on six other row shapes in
        // this file, which is why the first run of this case read 12 and not 2.
        self::assertSame(
            2,
            preg_match_all('/moniker: string(?!\|)/', $repo),
            'both ValidatorCardRow and ValidatorCardPageRow must declare a '
                . 'non-null moniker, since one $selectCols feeds both'
        );
    }

    /** Both ways a page is bound to a validator carry the name. */
    public function testTheSingleCardReadCarriesTheMonikerBothWays(): void
    {
        $repo  = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Domain/Onchain/Repositories/ValidatorRepository.php');
        $start = strpos($repo, 'public static function findAllByPageId');
        self::assertNotFalse($start);
        $body = substr($repo, $start, (int) strpos($repo, 'return $result', $start) - $start);

        self::assertSame(2, preg_match_all('/v\.moniker\s+FROM/', $body));
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private static function prefer(?string $moniker, string $title): string
    {
        return ValidatorDisplayName::shown($moniker, self::ADDRESS, $title);
    }

    /**
     * Comments removed, so the file's own prose can neither satisfy nor
     * defeat a structural check.
     */
    private static function codeOnly(string $src): string
    {
        $out = preg_replace('!/\*.*?\*/!s', '', $src) ?? '';

        return str_replace("\r\n", "\n", (string) preg_replace('!//[^\r\n]*!', '', $out));
    }

    private static function source(): string
    {
        $src = file_get_contents(
            dirname(__DIR__, 2) . '/app/Domain/Core/Services/CardViewService.php'
        );
        self::assertNotFalse($src, 'could not read CardViewService.php');
        self::assertNotSame('', $src);

        return (string) $src;
    }
}
