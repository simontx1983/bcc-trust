<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Core\Security\AuditMeta;
use BCC\Trust\Onchain\Support\LogText;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/** Every address, key and host here is made up. */
#[CoversClass(LogText::class)]
final class LogTextTest extends TestCase
{
    private const COSMOS   = 'cosmos1qqqsyqcyq5rqwzqfpg9scrgwpugpzysnzs23v9';
    private const EVM      = '0x00112233445566778899aabbccddeeff00112233';
    private const SOLANA   = 'ExampLeAddressNotReaLExampLeAddressNotReaLxx';
    private const POLKADOT = '15exampLeAddressNotReaL9exampLeAddressNotReaL77';
    private const KEY      = 'madeUpKey_0123456789-abcdefghij';

    /** @return array<string, array{string, string}> */
    public static function texts(): array
    {
        $question = base64_encode((string) json_encode(['tokens' => ['owner' => self::COSMOS]]));

        return [
            'Cosmos path'         => ['Cosmos LCD /cosmos/staking/v1beta1/delegations/' . self::COSMOS, 'Cosmos LCD /cosmos/staking/v1beta1/delegations/[redacted]'],
            'address in the middle' => ['/validators/' . self::COSMOS . '/delegations', '/validators/[redacted]/delegations'],
            'EVM address'         => ['no code at ' . self::EVM . ', giving up', 'no code at [redacted], giving up'],
            'no digit in it'      => ['owner ' . self::SOLANA . ' unknown', 'owner [redacted] unknown'],
            'Polkadot address'    => ['stash ' . self::POLKADOT, 'stash [redacted]'],
            'NEAR name'           => ['account made-up.near is gone.', 'account [redacted] is gone.'],
            'NEAR name, sentence end' => ['no account sub.made-up.near.', 'no account [redacted].'],
            'NEAR name, other endings' => ['no account made-up.tg or sub.made-up.testnet', 'no account [redacted] or [redacted]'],
            'contract question'   => ['/cosmwasm/wasm/v1/contract/abc/smart/' . rawurlencode($question), '/cosmwasm/wasm/v1/contract/abc/smart/[redacted]'],
            'contract question in short pieces' => ['/contract/abc/smart/eyJh/eyJi failed', '/contract/abc/smart/[redacted] failed'],
            'query of a path'     => ['GET /v2/api?owner=x&page=2 failed', 'GET /v2/api?[redacted] failed'],
            'key in a URL path'   => ['for https://rpc.example.com/v2/short', 'for https://rpc.example.com/[redacted]'],
            'query of a URL'      => ['for https://rpc.example.com:8443?k=1 now', 'for https://rpc.example.com:8443/[redacted] now'],
            'login in a URL'      => ['for https://me:pw@rpc.example.com now', 'for https://rpc.example.com now'],
            'login and path'      => ['for https://me:pw@rpc.example.com/a now', 'for https://rpc.example.com/[redacted] now'],
            'URL-encoded address' => ['/smart-query/owner%22%3A%22' . self::COSMOS . '%22', '/smart-query/[redacted]'],
            'encoded question elsewhere' => ['/raw/' . rtrim($question, '='), '/raw/[redacted]'],
            'THORChain node'      => ['THORNode /thorchain/node/thor1qqqsyqcyq5rqwzqfpg9scrgwpugpzysnexampl', 'THORNode /thorchain/node/[redacted]'],
            'short key by name'   => ['apikey=abc rejected', 'apikey=[redacted] rejected'],
            'authorization'       => ['Authorization: Bearer abcdefgh1 rejected', 'Authorization: Bearer [redacted] rejected'],
            'long key, no name'   => ['refused ' . self::KEY . '!', 'refused [redacted]!'],
            'shortest key with a digit' => ['refused madeUpKey01234567890 today', 'refused [redacted] today'],
            'short key by name in JSON' => ['refused {"apiKey": "abc", "page": "2"}', 'refused {"apiKey":"[redacted]", "page": "2"}'],
            'UUID'                => ['id 01234567-89ab-cdef-0123-456789abcdef.', 'id [redacted].'],
            'email address'       => ['ask someone@example.com now', 'ask [redacted] now'],
            'line break'          => ["first\r\n[2030-01-01] [ERROR] second", 'first [2030-01-01] [ERROR] second'],
        ];
    }

    #[DataProvider('texts')]
    public function testItTakesOutAddressesQueryStringsAndKeys(string $raw, string $expected): void
    {
        self::assertSame($expected, LogText::clean($raw));
        self::assertSame($expected, LogText::clean($expected), 'cleaning twice changes nothing');
    }

    /** @return array<string, array{string}> */
    public static function harmless(): array
    {
        return [
            'timeout'       => ['cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received'],
            'name lookup'   => ['cURL error 6: Could not resolve host: solana-mainnet.g.example.com'],
            'refused'       => ['cURL error 7: Failed to connect to rest.example.near.org port 443 after 12 ms: Connection refused'],
            'attempts'      => ['SERVER ERROR (503) EVM alchemy_getContractMetadata — attempt 2/4'],
            'fixed path'    => ['HTTP 429 for /cosmos/staking/v1beta1/validators'],
            'method name'   => ['Solana RPC getSignaturesForAddress — attempt 1/4'],
            'host only'     => ['no answer from https://rpc.example.com/'],
            'provider said' => ['MATIC_MAINNET is not enabled for this app.'],
            'short word'    => ['madeUpName012345678 is 19 characters'],
            'breaker'       => ['BLOCKED by circuit breaker: Subscan /api/scan/staking/validators (chain 12)'],
        ];
    }

    #[DataProvider('harmless')]
    public function testItKeepsWhatAnOperatorNeeds(string $text): void
    {
        self::assertSame($text, LogText::clean($text));
    }

    /** In a process of its own: an expression that already ran keeps its limits. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testNothingPassesWhenTheTextCannotBeChecked(): void
    {
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');

        $clean = LogText::clean('owner ' . self::EVM . ' at https://rpc.example.com/a');

        // Back before the assertion: PHPUnit uses expressions itself.
        ini_restore('pcre.backtrack_limit');
        ini_restore('pcre.jit');

        self::assertSame('[redacted]', $clean);
    }

    /** The audit rules can check this text; the rules for log lines cannot. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testNothingPassesWhenOnlyTheLaterRulesGiveUp(): void
    {
        $text = str_repeat('_', 2000) . ' @';
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1000');

        $audited = AuditMeta::scrubCredentials($text);
        $clean   = LogText::clean($text);

        ini_restore('pcre.backtrack_limit');
        ini_restore('pcre.jit');

        self::assertSame($text, $audited);
        self::assertSame('[redacted]', $clean);
    }
}
