<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Admin\NftCollectionListIntake as Intake;
use BCC\Trust\Onchain\Admin\Views\NftCollectionListPanel;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Support\CollectionListRun as Run;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** A pasted list on NFT Discovery, through its real routes. */
#[CoversClass(Intake::class)]
#[CoversClass(Run::class)]
#[CoversClass(NftCollectionListPanel::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class NftCollectionListFlowTest extends TestCase
{
    private const ETH    = 3;
    private const BASE   = 4;
    private const HUB    = 5;
    private const SOLANA = 6;
    private const POLYGON = 9;

    private const COSMOS_ADDRESS = 'cosmos1qurswpc8qurswpc8qurswpc8qurswpc8qurswpc8qurswpc8qurs79d55s';
    private const OTHER_COSMOS_ADDRESS = 'cosmos1pyysjzgfpyysjzgfpyysjzgfpyysjzgfpyysjzgfpyysjzgfpyysrhqpcg';
    private const OSMO_ADDRESS   = 'osmo1qurswpc8qurswpc8qurswpc8qurswpc8qurswpc8qurswpc8qurstc4vrk';

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/nft-collection-list-stubs.php';
        \BccAdminTestState::reset();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [];
        ChainRepository::$chains = [
            self::chain(self::ETH, 'ethereum', 'Ethereum', 'evm', '0x1'),
            self::chain(self::BASE, 'base', 'Base', 'evm', '0x2105'),
            self::chain(self::HUB, 'cosmos', 'Cosmos Hub', 'cosmos', null, 'cosmos'),
            self::chain(self::SOLANA, 'solana', 'Solana', 'solana'),
            self::chain(self::POLYGON, 'polygon', 'Polygon', 'evm', '0x89'),
        ];
    }

    private static function chain(
        int $id,
        string $slug,
        string $name,
        string $type,
        ?string $hex = null,
        ?string $prefix = null
    ): object {
        return (object) [
            'id' => (string) $id, 'slug' => $slug, 'name' => $name, 'chain_type' => $type,
            'chain_id_hex' => $hex, 'bech32_prefix' => $prefix, 'explorer_url' => 'https://explorer.test',
            'is_active' => '1', 'bcc_supports_nft_collections' => '1', 'manual_collection_discovery_enabled' => '1',
        ];
    }

    private static function evm(int $n): string
    {
        return '0x' . str_pad(dechex($n), 40, '0', STR_PAD_LEFT);
    }

    /** The provider knows this contract, and its collection is stored under $id. */
    private static function known(string $contract, int $id, ?string $name, int $chain = self::ETH, array $extra = []): void
    {
        $family = ChainRepository::getById($chain)->chain_type;
        \NftListSpy::$answers[$contract] = ['ok' => true, 'collection_id' => $id];
        \NftListSpy::$rows[$id] = (object) ($extra + [
            'id' => (string) $id, 'chain_id' => (string) $chain, 'chain_type' => $family,
            'canonical_identifier' => $contract, 'contract_address' => $contract,
            'collection_name' => $name, 'image_url' => 'https://pictures.example/' . $id . '.png',
            'is_hidden' => '0', 'provisioning_state' => 'none',
        ]);
    }

    /** @param array<string, mixed> $fields */
    private function post(string $route, string $nonce, array $fields = []): string
    {
        $_POST = $fields + ['family' => 'evm'];
        \BccAdminTestState::$validNonceAction = $nonce;
        try {
            Intake::{'handle_' . $route}();
        } catch (\BccAdminRedirect $redirect) {
            self::assertSame(['page', 'family', 'bcc_nftlist'], array_keys($redirect->args));
            self::assertSame([], \NftListSpy::$locks, 'the list lock is given back');

            return (string) $redirect->args['bcc_nftlist'];
        }
        self::fail('Every route ends in a redirect.');
    }

    private function paste(string $text): string
    {
        return $this->post('start', 'bcc_nftd_list_start', ['bcc_nftd_list' => addslashes($text)]);
    }

    private function step(?int $line = null): string
    {
        $run  = $this->run_();
        $line ??= $run->next() ?? self::fail('no line is waiting');

        return $this->post('step', "bcc_nftd_list_step_{$run->id()}_{$line}", ['list' => $run->id(), 'line' => (string) $line]);
    }

    private function finish(): void
    {
        for ($i = 0; $this->run_()->next() !== null; $i++) {
            self::assertLessThan(60, $i, 'the list never ends');
            $this->step();
        }
    }

    /** @param array<int, string> $names */
    private function confirm(array $lines, array $names = []): string
    {
        $run = $this->run_();
        $ticked = [];
        foreach ($lines as $line) {
            $ticked[$line] = $run->mark($line);
        }

        return $this->post('confirm', 'bcc_nftd_list_confirm_' . $run->id(), [
            'list' => $run->id(), 'lines' => $ticked, 'names' => $names,
        ]);
    }

    private function run_(): Run
    {
        return Run::load(\BccAdminTestState::$userId) ?? self::fail('there is no list');
    }

    /** @return list<string> */
    private function states(): array
    {
        return array_column($this->run_()->lines(), 'state');
    }

    /** @return list<array<int, mixed>> */
    private function calls(string $kind): array
    {
        return array_values(array_filter(\NftListSpy::$calls, static fn (array $call): bool => $call[0] === $kind));
    }

    private function html(string $result = ''): string
    {
        ob_start();
        NftCollectionListPanel::render('evm', $result);

        return (string) ob_get_clean();
    }

    // ── Reading the pasted text ─────────────────────────────────────────

    public function testEveryLineIsJudgedByItsFormBeforeAnyCall(): void
    {
        $a = self::evm(1);
        self::assertSame('next', $this->paste(implode("\r\n", [
            "Ethereum, $a",
            "ethereum\t0x" . strtoupper(substr($a, 2)),
            "Base $a",
            '',
            'Cosmos Hub ' . self::COSMOS_ADDRESS,
            'cosmos;' . self::OSMO_ADDRESS,
            "Nochain $a",
            "Polygon $a",
            'Ethereum 0x123',
            $a,
            "Ethereum:\u{00A0}\u{200B}" . self::evm(2),
        ])));

        self::assertSame([
            'waiting', 'twice', 'waiting', 'waiting', 'other_chain',
            'unknown_chain', 'chain_off', 'bad_address', 'unknown_chain', 'waiting',
        ], $this->states());
        self::assertSame([], \NftListSpy::$calls);
    }

    /** @return array<string, array{0: string}> */
    public static function switches(): array
    {
        return [
            'inactive'   => ['is_active'],
            'no support' => ['bcc_supports_nft_collections'],
            'no manual'  => ['manual_collection_discovery_enabled'],
        ];
    }

    #[DataProvider('switches')]
    public function testAChainThatIsSwitchedOffIsNotAsked(string $column): void
    {
        ChainRepository::$chains[0]->{$column} = '0';
        $this->paste('Ethereum ' . self::evm(1) . "\nBase " . self::evm(1));
        self::assertSame(['chain_off', 'waiting'], $this->states());
    }

    public function testFiftyLinesAreTakenAndFiftyOneAreNot(): void
    {
        $lines = array_map(static fn (int $n): string => 'Base ' . self::evm($n), range(1, 51));
        self::assertSame('too_many', $this->paste(implode("\n", $lines)));
        self::assertSame([], \NftListSpy::$meta);

        array_pop($lines);
        self::assertSame('next', $this->paste(implode("\n", $lines)));
        self::assertCount(50, $this->run_()->lines());
    }

    public function testNothingToReadIsSaidAndNotSaved(): void
    {
        self::assertSame('empty', $this->paste(" \n \n"));
        ChainRepository::$chains = [];
        self::assertSame('not_saved', $this->paste('Base ' . self::evm(1)));
        self::assertSame([], \NftListSpy::$meta);
    }

    // ── One contract per form post ──────────────────────────────────────

    public function testOneStepAsksForExactlyOneContractAndMarksItFirst(): void
    {
        self::known(self::evm(1), 41, 'One');
        $this->paste('Ethereum ' . self::evm(1) . "\nEthereum " . self::evm(2));

        self::assertSame('next', $this->step());
        self::assertSame([['add', 'evm', self::ETH, self::evm(1), 7]], \NftListSpy::$calls);
        self::assertSame(['asking', 'waiting'], array_column(\NftListSpy::$stateDuringCall, 'state'));
        self::assertSame(['ready', 'waiting'], $this->states());
    }

    public function testALineThatIsDoneIsNotAskedAgain(): void
    {
        self::known(self::evm(1), 41, 'One');
        $this->paste('Ethereum ' . self::evm(1) . "\nEthereum " . self::evm(2));
        $this->step(0);
        $this->step(0);
        self::assertCount(1, $this->calls('add'));
    }

    public function testNothingIsAskedWhenTheLineCannotBeMarked(): void
    {
        $this->paste('Ethereum ' . self::evm(1));
        \NftListSpy::$metaFails = true;
        self::assertSame('not_saved', $this->step());
        self::assertSame([], \NftListSpy::$calls);
    }

    public function testASecondTabDoesNothingWhileALineIsInProgress(): void
    {
        $this->paste('Ethereum ' . self::evm(1));
        \NftListSpy::$lockTaken = true;
        self::assertSame('busy', $this->step());
        self::assertSame([], \NftListSpy::$calls);
        self::assertSame(['waiting'], $this->states());
    }

    public function testAnotherAdministratorCannotMoveTheListOn(): void
    {
        $this->paste('Ethereum ' . self::evm(1));
        $id = $this->run_()->id();
        \BccAdminTestState::$userId = 8;
        foreach (['step' => "_{$id}_0", 'confirm' => "_{$id}"] as $route => $target) {
            self::assertSame('gone', $this->post($route, 'bcc_nftd_list_' . $route . $target, ['list' => $id, 'line' => '0']));
        }
        $this->post('discard', 'bcc_nftd_list_discard_' . $id, ['list' => $id]);
        self::assertArrayHasKey('_bcc_nftd_list', \NftListSpy::$meta[7]);
        self::assertSame([], \NftListSpy::$calls);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function routes(): array
    {
        return [
            'start'   => ['start', 'bcc_nftd_list_start'],
            'step'    => ['step', 'bcc_nftd_list_step_%s_1'],
            'confirm' => ['confirm', 'bcc_nftd_list_confirm_%s'],
            'discard' => ['discard', 'bcc_nftd_list_discard_%s'],
        ];
    }

    #[DataProvider('routes')]
    public function testEveryRouteNeedsAnAdministratorAPostAndItsOwnNonce(string $route, string $nonce): void
    {
        $this->paste('Ethereum ' . self::evm(1) . "\nEthereum " . self::evm(2));
        $before = \NftListSpy::$meta;
        $id     = $this->run_()->id();
        $fields = ['list' => $id, 'line' => '1', 'bcc_nftd_list' => 'Base ' . self::evm(1)];

        foreach ([
            'capability' => 403, 'method' => 405, 'nonce of another line' => 403, 'nonce of another list' => 403,
        ] as $gate => $status) {
            \BccAdminTestState::$can = $gate !== 'capability';
            $_SERVER['REQUEST_METHOD'] = $gate === 'method' ? 'GET' : 'POST';
            $given = match ($gate) {
                'nonce of another line' => "bcc_nftd_list_step_{$id}_0",
                'nonce of another list' => sprintf($nonce, str_repeat('a', 16)) . ($route === 'start' ? 'x' : ''),
                default                 => sprintf($nonce, $id),
            };
            try {
                $this->post($route, $given, $fields);
                self::fail("$gate must stop the request");
            } catch (\BccAdminDie $error) {
                self::assertSame($status, $error->status, $gate);
            }
            self::assertSame($before, \NftListSpy::$meta);
            self::assertSame([], \NftListSpy::$calls);
        }
    }

    // ── What a lookup may end in ────────────────────────────────────────

    /** @return array<string, array{0: array<string, mixed>|\Throwable, 1: string}> */
    public static function refusals(): array
    {
        $unavailable = static fn (string ...$evidence): array => ['ok' => false, 'reason' => 'could_not_validate', 'evidence' => $evidence];

        return [
            'time-out'             => [$unavailable('provider_timeout'), 'no_answer'],
            'rate limit'           => [$unavailable('provider_rate_limited'), 'no_answer'],
            'nothing there'        => [$unavailable('malformed_response'), 'no_answer_chain'],
            'junk after a yes'     => [$unavailable('interface_confirmed', 'malformed_response'), 'no_answer'],
            'no contract there'    => [['ok' => false, 'reason' => 'no_contract_at_address', 'evidence' => ['no_code_at_address']], 'no_contract'],
            'does not say it is'   => [['ok' => false, 'reason' => 'nft_not_declared', 'evidence' => ['interface_not_declared']], 'not_declared'],
            'not an NFT contract'  => [['ok' => false, 'reason' => 'cw721_validation_failed'], 'not_nft'],
            'other standard'       => [['ok' => false, 'reason' => 'standard_not_supported_yet'], 'unsupported'],
            'address clash'        => [['ok' => false, 'reason' => 'identifier_key_collision'], 'collision'],
            'not stored'           => [['ok' => false, 'reason' => 'write_failed'], 'save_failed'],
            'switched off since'   => [['ok' => false, 'reason' => 'manual_discovery_disabled'], 'chain_off'],
            'an error in our code' => [new \RuntimeException('x'), 'save_failed'],
        ];
    }

    #[DataProvider('refusals')]
    public function testARefusalAndNoAnswerAreNeverMixedUp(array|\Throwable $answer, string $state): void
    {
        \NftListSpy::$answers[self::evm(1)] = $answer;
        $this->paste('Ethereum ' . self::evm(1));
        self::assertSame('idle', $this->step());
        self::assertSame([$state], $this->states());
    }

    public function testAStoredCollectionIsJudgedByWhatWeKnowAboutIt(): void
    {
        self::known(self::evm(1), 41, 'Ready one');
        self::known(self::evm(2), 42, ' ');
        self::known(self::evm(3), 43, 'Has a community', self::ETH, ['provisioning_state' => 'provisioned']);
        self::known(self::evm(4), 44, 'Has an older community');
        \NftListSpy::$groups[self::ETH . '|' . self::evm(4)] = 23;
        self::known(self::evm(5), 45, 'Hidden', self::ETH, ['is_hidden' => '1']);
        \NftListSpy::$answers[self::evm(6)] = ['ok' => false, 'reason' => 'duplicate_canonical_identity', 'duplicate_of' => 46];
        \NftListSpy::$rows[46] = (object) (['id' => '46', 'canonical_identifier' => self::evm(6), 'collection_name' => 'Known already'] + (array) \NftListSpy::$rows[41]);
        self::known(self::evm(7), 47, 'Unreadable');
        \NftListSpy::$unreadable = [47];

        $this->paste(implode("\n", array_map(static fn (int $n): string => 'Ethereum ' . self::evm($n), range(1, 7))));
        $this->finish();

        self::assertSame(['ready', 'needs_name', 'exists', 'exists', 'hidden', 'ready', 'save_failed'], $this->states());
        self::assertCount(7, \NftListSpy::$calls, 'looking up verifies and creates nothing');
    }

    public function testTwoUnansweredLinesInARowStopOnlyThatChain(): void
    {
        self::known(self::evm(9), 49, 'On Base', self::BASE);
        $this->paste(implode("\n", [
            'Ethereum ' . self::evm(1), 'Ethereum ' . self::evm(2), 'Ethereum ' . self::evm(3),
            'Ethereum ' . self::evm(4), 'Base ' . self::evm(9),
        ]));
        $this->finish();
        self::assertSame(['no_answer', 'no_answer', 'not_checked', 'not_checked', 'ready'], $this->states());
        self::assertCount(3, $this->calls('add'));

        // Trying one again while the chain is still silent asks for that one only.
        self::assertSame('idle', $this->step(2));
        self::assertCount(4, $this->calls('add'));

        // One answer opens the chain for the lines that were left alone.
        self::known(self::evm(1), 41, 'One');
        self::known(self::evm(4), 44, 'Four');
        self::assertSame('next', $this->step(0));
        self::assertSame(['ready', 'no_answer', 'no_answer', 'waiting', 'ready'], $this->states());
        $this->finish();
        self::assertSame('ready', $this->states()[3]);
    }

    public function testOneUnansweredLineStopsACosmosChain(): void
    {
        self::known(self::evm(1), 41, 'One');
        $this->paste(implode("\n", [
            'Cosmos Hub ' . self::COSMOS_ADDRESS, 'Cosmos Hub ' . self::OTHER_COSMOS_ADDRESS, 'Ethereum ' . self::evm(1),
        ]));
        $this->finish();
        self::assertSame(['no_answer', 'not_checked', 'ready'], $this->states());
        self::assertCount(2, $this->calls('add'));
    }

    public function testAnAnswerInBetweenStartsTheCountAgain(): void
    {
        self::known(self::evm(2), 42, 'Two');
        $this->paste(implode("\n", array_map(static fn (int $n): string => 'Ethereum ' . self::evm($n), range(1, 5))));
        $this->finish();
        self::assertSame(['no_answer', 'ready', 'no_answer', 'no_answer', 'not_checked'], $this->states());
    }

    public function testAddressesWithoutAContractDoNotStopTheChain(): void
    {
        $lines = [];
        foreach (range(1, 4) as $n) {
            \NftListSpy::$answers[self::evm($n)] = ['ok' => false, 'reason' => 'could_not_validate', 'evidence' => ['malformed_response']];
            $lines[] = 'Ethereum ' . self::evm($n);
        }
        $this->paste(implode("\n", $lines));
        $this->finish();
        self::assertSame(array_fill(0, 4, 'no_answer_chain'), $this->states());
    }

    public function testAWrongCosmosAddressDoesNotStopItsChainAndCanBeTriedAgain(): void
    {
        \NftListSpy::$answers[self::COSMOS_ADDRESS] = ['ok' => false, 'reason' => 'no_contract_at_address', 'evidence' => ['no_code_at_address']];
        self::known(self::OTHER_COSMOS_ADDRESS, 51, 'There', self::HUB);
        $this->paste('Cosmos Hub ' . self::COSMOS_ADDRESS . "\nCosmos Hub " . self::OTHER_COSMOS_ADDRESS);
        $this->finish();
        self::assertSame(['no_contract', 'ready'], $this->states());
        self::assertStringContainsString('No contract found at this address', $this->html());

        self::known(self::COSMOS_ADDRESS, 52, 'Now known', self::HUB);
        $this->step(0);
        self::assertSame(['ready', 'ready'], $this->states());
    }

    public function testOrdinaryTokensDoNotStopTheChainAndCannotBeTriedAgain(): void
    {
        $lines = [];
        foreach (range(1, 4) as $n) {
            \NftListSpy::$answers[self::evm($n)] = ['ok' => false, 'reason' => 'nft_not_declared', 'evidence' => ['interface_not_declared']];
            $lines[] = 'Ethereum ' . self::evm($n);
        }
        self::known(self::evm(5), 45, 'Five');
        $this->paste(implode("\n", [...$lines, 'Ethereum ' . self::evm(5)]));
        $this->finish();
        self::assertSame([...array_fill(0, 4, 'not_declared'), 'ready'], $this->states());

        $html = $this->html();
        self::assertStringContainsString('This contract doesn’t say it is an NFT collection', $html);
        self::assertStringContainsString('5 lines: 1 ready, 4 not possible', $html);
        self::assertStringNotContainsString('Try again', $html);

        $this->step(0);
        self::assertCount(5, $this->calls('add'), 'pressing an old button asks nothing');
    }

    public function testAChainThatIsClosedIsNotKnockedOnTwice(): void
    {
        \NftListSpy::$resting = [self::ETH];
        self::known(self::evm(3), 43, 'On Base', self::BASE);
        $this->paste('Ethereum ' . self::evm(1) . "\nEthereum " . self::evm(2) . "\nBase " . self::evm(3));
        $this->finish();
        self::assertSame(['no_answer', 'not_checked', 'ready'], $this->states());
        self::assertCount(2, $this->calls('add'));
    }

    public function testAMissingKeyStopsTheChainAtOnce(): void
    {
        \NftListSpy::$answers[self::evm(1)] = ['ok' => false, 'reason' => 'could_not_validate', 'evidence' => ['credentials_missing']];
        $this->paste('Ethereum ' . self::evm(1) . "\nEthereum " . self::evm(2));
        $this->finish();
        self::assertSame(['no_answer', 'not_checked'], $this->states());
        self::assertCount(1, $this->calls('add'));
    }

    public function testALostRequestThatStopsItsChainAlsoHoldsBackTheNextLine(): void
    {
        $this->paste('Cosmos Hub ' . self::COSMOS_ADDRESS . "\nCosmos Hub " . self::OTHER_COSMOS_ADDRESS);
        \NftListSpy::$meta[7]['_bcc_nftd_list']['lines'][0]['state'] = 'asking';
        self::assertSame('idle', $this->step(1));
        self::assertSame(['no_answer', 'not_checked'], $this->states());
        self::assertSame([], $this->calls('add'));

        $this->step(1);
        self::assertCount(1, $this->calls('add'), 'a person may still send it');
    }

    // ── Pages that never came back ──────────────────────────────────────

    public function testALineWhoseRequestNeverCameBackCanBeTriedAgain(): void
    {
        self::known(self::evm(2), 42, 'Two');
        $this->paste('Ethereum ' . self::evm(1) . "\nEthereum " . self::evm(2));
        \NftListSpy::$meta[7]['_bcc_nftd_list']['lines'][0]['state'] = 'asking';
        $this->step();
        self::assertSame(['no_answer', 'ready'], $this->states());
        self::assertSame([['add', 'evm', self::ETH, self::evm(2), 7]], $this->calls('add'));
    }

    public function testAnUnfinishedListIsNotReplacedAndADayOldOneIsForgotten(): void
    {
        $this->paste('Ethereum ' . self::evm(1));
        $id = $this->run_()->id();
        self::assertSame('unfinished', $this->paste('Base ' . self::evm(1)));
        self::assertSame($id, $this->run_()->id());

        \NftListSpy::$meta[7]['_bcc_nftd_list']['at'] = time() - 86401;
        self::assertNull(Run::load(7));
        self::assertSame('next', $this->paste('Base ' . self::evm(1)));
    }

    public function testATabThatStillShowsAnOlderListCannotTouchTheNewOne(): void
    {
        self::known(self::evm(1), 41, 'One');
        self::known(self::evm(2), 42, 'Two');
        $this->paste('Ethereum ' . self::evm(1));
        $this->finish();
        $old  = $this->run_()->id();
        $mark = $this->run_()->mark(0);

        $this->post('discard', "bcc_nftd_list_discard_$old", ['list' => $old]);
        self::assertSame('next', $this->paste('Ethereum ' . self::evm(2)));
        $new = $this->run_()->lines();
        \NftListSpy::$calls = [];

        self::assertSame('gone', $this->post('step', "bcc_nftd_list_step_{$old}_0", ['list' => $old, 'line' => '0']));
        self::assertSame('gone', $this->post('confirm', "bcc_nftd_list_confirm_$old", ['list' => $old, 'lines' => [$mark]]));
        self::assertSame('idle', $this->post('discard', "bcc_nftd_list_discard_$old", ['list' => $old]));
        self::assertSame([], \NftListSpy::$calls);
        self::assertSame($new, $this->run_()->lines());
    }

    public function testDiscardingForgetsTheListAndNothingElse(): void
    {
        self::known(self::evm(1), 41, 'One');
        $this->paste('Ethereum ' . self::evm(1));
        $this->finish();
        $id = $this->run_()->id();
        self::assertSame('idle', $this->post('discard', 'bcc_nftd_list_discard_' . $id, ['list' => $id]));
        self::assertNull(Run::load(7));
        self::assertCount(1, \NftListSpy::$calls);
    }

    // ── Creating ────────────────────────────────────────────────────────

    private function twoReady(): void
    {
        self::known(self::evm(1), 41, 'O\'Neil "One" \\ x');
        self::known(self::evm(2), 42, 'Two');
        $this->paste('Ethereum ' . self::evm(1) . "\nEthereum " . self::evm(2));
        $this->finish();
        \NftListSpy::$calls = [];
    }

    public function testOnlyTickedLinesAreCreatedOnePerPostInTodaysOrder(): void
    {
        $this->twoReady();
        self::assertSame('next', $this->confirm([0]));
        self::assertSame([], \NftListSpy::$calls, 'ticking creates nothing by itself');

        self::assertSame('idle', $this->step());
        self::assertSame([['verify', [41], 7], ['request', 41, 7], ['provision', 41]], \NftListSpy::$calls);
        self::assertSame(['created', 'ready'], $this->states());

        // Sent again: nothing more happens.
        $this->step(0);
        self::assertCount(3, \NftListSpy::$calls);
    }

    public function testALineLeftOutNeverComesBackTicked(): void
    {
        self::known(self::evm(1), 41, 'One');
        self::known(self::evm(2), 42, 'Two');
        self::known(self::evm(3), 43, null);
        $this->paste(implode("\n", array_map(static fn (int $n): string => 'Ethereum ' . self::evm($n), range(1, 3))));
        $this->finish();
        self::assertSame(2, substr_count($this->html(), 'checked>'));

        $this->confirm([0]);
        $this->finish();
        self::assertSame(['created', 'ready', 'needs_name'], $this->states());
        $html = $this->html();
        self::assertSame(2, substr_count($html, 'type="checkbox"'), 'both can still be chosen');
        self::assertStringNotContainsString('checked>', $html);
        self::assertStringContainsString('Create 0 communities', $html);

        self::assertSame('next', $this->confirm([1]));
        $this->finish();
        self::assertSame(['created', 'created', 'needs_name'], $this->states());
    }

    public function testATickTakenBackIsRememberedEvenWhenNothingIsTicked(): void
    {
        $this->twoReady();
        self::assertSame('none_ticked', $this->confirm([]));
        self::assertStringNotContainsString('checked>', $this->html());
    }

    public function testALineIsMarkedBeforeItsCommunityIsCreated(): void
    {
        $this->twoReady();
        $this->confirm([0]);
        $this->step();
        self::assertSame(['creating', 'ready'], array_column(\NftListSpy::$stateDuringCall, 'state'));
    }

    public function testACommunitySomebodyElseIsCreatingSaysSoAndCanBeTriedAgain(): void
    {
        $this->twoReady();
        $this->confirm([0]);
        \NftListSpy::$provision[41] = 'busy';
        $this->finish();
        self::assertSame(['pending', 'ready'], $this->states());
        self::assertStringContainsString('Community creation is already running.', $this->html());

        \NftListSpy::$provision[41] = 'exists';
        $this->step(0);
        self::assertSame(['exists', 'ready'], $this->states());
    }

    public function testNothingTickedIsSaid(): void
    {
        $this->twoReady();
        self::assertSame('none_ticked', $this->confirm([]));
        self::assertSame(['ready', 'ready'], $this->states());
    }

    public function testATickFromAnOlderPageConfirmsNothing(): void
    {
        $this->twoReady();
        $run = $this->run_();
        self::assertSame('none_ticked', $this->post('confirm', 'bcc_nftd_list_confirm_' . $run->id(), [
            'list' => $run->id(), 'lines' => [0 => $run->mark(1), 1 => ['x']],
        ]));
        self::assertSame(['ready', 'ready'], $this->states());
    }

    public function testLinesThatCannotBeTickedAreNotCreatedWhateverIsSent(): void
    {
        self::known(self::evm(1), 41, null);
        self::known(self::evm(2), 42, 'Hidden', self::ETH, ['is_hidden' => '1']);
        self::known(self::evm(3), 43, 'There', self::ETH, ['provisioning_state' => 'provisioned']);
        $this->paste(implode("\n", array_map(static fn (int $n): string => 'Ethereum ' . self::evm($n), range(1, 4))));
        $this->finish();
        self::assertSame(['needs_name', 'hidden', 'exists', 'no_answer'], $this->states());

        self::assertSame('none_ticked', $this->confirm([0, 1, 2, 3], [0 => '  ', 1 => 'x']));
        self::assertSame(['needs_name', 'hidden', 'exists', 'no_answer'], $this->states());
        self::assertSame([], $this->calls('verify'));
    }

    public function testAMissingNameIsCleanedAndSavedFirst(): void
    {
        self::known(self::evm(1), 41, null);
        $this->paste('Ethereum ' . self::evm(1));
        $this->finish();
        \NftListSpy::$calls = [];
        self::assertSame('next', $this->confirm([0], [0 => addslashes("<b>O'Neil</b>  Club")]));
        $this->step();
        self::assertSame(['name', 41, "O'Neil Club"], \NftListSpy::$calls[0]);
        self::assertSame(['created'], $this->states());
        self::assertSame("O'Neil Club", $this->run_()->lines()[0]['seen']['name']);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function changes(): array
    {
        return [
            'name'     => ['collection_name', 'Another name'],
            'picture'  => ['image_url', 'https://pictures.example/other.png'],
            'contract' => ['canonical_identifier', '0x' . 'b' . '000000000000000000000000000000000000000'],
        ];
    }

    #[DataProvider('changes')]
    public function testACollectionThatChangedSinceTheLookupIsNotCreated(string $column, string $value): void
    {
        $this->twoReady();
        $this->confirm([0, 1]);
        \NftListSpy::$rows[41]->{$column} = $value;
        $this->finish();
        self::assertSame(['changed', 'created'], $this->states());
        self::assertSame([[42]], array_column($this->calls('verify'), 1));
    }

    public function testACollectionHiddenSinceTheLookupIsNotVerified(): void
    {
        $this->twoReady();
        $this->confirm([0, 1]);
        \NftListSpy::$rows[41]->is_hidden = '1';
        $this->step();
        self::assertSame(['hidden', 'chosen'], $this->states());

        \NftListSpy::$provisioningUnavailable = true;
        $this->step();
        self::assertSame(['hidden', 'create_failed'], $this->states());
        self::assertSame([], $this->calls('verify'));
    }

    public function testOneFailureDoesNotHoldUpTheOthersAndCanBeTriedAgain(): void
    {
        $this->twoReady();
        $this->confirm([0, 1]);
        \NftListSpy::$provision[41] = new \RuntimeException('x');
        $this->finish();
        self::assertSame(['create_failed', 'created'], $this->states());

        \NftListSpy::$provision[41] = 'exists';
        self::assertSame('idle', $this->step(0));
        self::assertSame(['exists', 'created'], $this->states());
    }

    // ── The page ────────────────────────────────────────────────────────

    public function testDrawingThePageAsksNothingAndChangesNothing(): void
    {
        $this->twoReady();
        $before = \NftListSpy::$meta;
        $html   = $this->html('next');
        self::assertSame([], \NftListSpy::$calls);
        self::assertSame($before, \NftListSpy::$meta);
        self::assertStringContainsString('Create 2 communities', $html);
        self::assertSame(2, substr_count($html, 'checked>'));
        self::assertStringNotContainsString('name="bcc_nftd_list"', $html, 'no second list while one is open');
    }

    public function testEverythingFromOutsideIsEscaped(): void
    {
        self::known(self::evm(1), 41, '"><script>bad()</script>');
        $this->paste('Ethereum ' . self::evm(1) . "\n\"><img src=x onerror=bad()> y");
        $lines = \NftListSpy::$meta[7]['_bcc_nftd_list']['lines'];
        $this->finish();
        \NftListSpy::$meta[7]['_bcc_nftd_list']['lines'][1]['contract'] = '"><img src=x>';
        $html = $this->html();
        self::assertCount(2, $lines);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('<img src', $html);
    }

    public function testACollectionWithATwinNameStartsUnticked(): void
    {
        self::known(self::evm(1), 41, 'Same');
        self::known(self::evm(2), 42, 'same ', self::BASE);
        self::known(self::evm(3), 43, 'Verified elsewhere');
        self::known(self::evm(4), 44, 'Only one');
        \NftListSpy::$verifiedNames = ['Verified elsewhere'];
        $this->paste('Ethereum ' . self::evm(1) . "\nBase " . self::evm(2) . "\nEthereum " . self::evm(3) . "\nEthereum " . self::evm(4));
        $this->finish();
        $html = $this->html();
        self::assertSame(3, substr_count($html, 'Same name as another collection.'));
        self::assertSame(1, substr_count($html, 'checked>'));
        self::assertStringContainsString('Create 1 community<', $html);
        self::assertSame('next', $this->confirm([0]), 'a person may still choose it');
    }

    /** The number that was stored with the lookup. An unknown one is said so, never 0. */
    public function testTheTableShowsHowManyPiecesEachCollectionHas(): void
    {
        self::known(self::evm(1), 41, 'Big', self::ETH, ['total_supply' => '10000']);
        self::known(self::evm(2), 42, 'Empty', self::ETH, ['total_supply' => '0']);
        self::known(self::evm(3), 43, 'Silent', self::ETH, ['total_supply' => null]);
        $this->paste(implode("\n", array_map(static fn (int $n): string => 'Ethereum ' . self::evm($n), range(1, 4))));
        self::assertSame(['-', '-', '-', '-'], $this->pieces(), 'nothing looked up yet');
        $this->finish();
        self::assertSame(['10,000', '0', 'Not known', '-'], $this->pieces());

        // A list stored before the number was kept with it.
        foreach (\NftListSpy::$meta[\BccAdminTestState::$userId] as &$stored) {
            unset($stored['lines'][0]['seen']['pieces']);
        }
        unset($stored);
        self::assertSame(['Not known', '0', 'Not known', '-'], $this->pieces());
    }

    /** A collection can grow between the lookup and the confirmation. */
    public function testAnotherNumberOfPiecesIsStillTheSameCollection(): void
    {
        self::known(self::evm(1), 41, 'Growing', self::ETH, ['total_supply' => '10']);
        $this->paste('Ethereum ' . self::evm(1));
        $this->finish();
        \NftListSpy::$rows[41]->total_supply = '11';
        $this->confirm([0]);
        $this->finish();
        self::assertSame(['created'], $this->states());
    }

    /** @return list<string> the "Pieces" cell of every line */
    private function pieces(): array
    {
        preg_match_all('~<td data-label="Pieces"[^>]*>\s*(.*?)\s*</td>~s', $this->html(), $cells);

        return $cells[1];
    }

    public function testNoPictureLoadsByItselfAndOnlyKnownHostsNeedNoPress(): void
    {
        define('BCC_IPFS_GATEWAY', 'gateway.example');
        $cid = 'Qm' . str_repeat('a', 44);
        foreach ([
            1 => 'ipfs://' . $cid . '/1.png',
            2 => 'https://i.seadn.io/s/raw/2.png',
            3 => 'https://pictures.example/3.png',
            4 => 'https://i.seadn.io.pictures.example/4.png',
            5 => 'https://x@i.seadn.io/5.png',
            6 => 'https://i.seadn.io:8443/6.png',
            7 => 'http://i.seadn.io/7.png',
            8 => null,
        ] as $n => $image) {
            self::known(self::evm($n), 40 + $n, 'No ' . $n, self::ETH, ['image_url' => $image]);
            $lines[] = 'Ethereum ' . self::evm($n);
        }
        $this->paste(implode("\n", $lines));
        self::assertStringNotContainsString('<img', $this->html('next'), 'no pictures while the list runs');
        $this->finish();

        $html = $this->html();
        self::assertDoesNotMatchRegularExpression('/<img[^>]*\ssrc=/', $html);
        preg_match_all('/data-bcc-src="([^"]+)" data-when="(\w+)"\s+referrerpolicy="([\w-]+)"/', $html, $m, PREG_SET_ORDER);
        self::assertSame([
            ['https://gateway.example/ipfs/' . $cid . '/1.png', 'visible', 'origin'],
            ['https://i.seadn.io/s/raw/2.png', 'visible', 'no-referrer'],
            ['https://pictures.example/3.png', 'press', 'no-referrer'],
            ['https://i.seadn.io.pictures.example/4.png', 'press', 'no-referrer'],
            ['https://x@i.seadn.io/5.png', 'press', 'no-referrer'],
            ['https://i.seadn.io:8443/6.png', 'press', 'no-referrer'],
        ], array_map(static fn (array $row): array => array_slice($row, 1), $m));
        self::assertStringContainsString('href="https://ipfs.io/ipfs/' . $cid . '/1.png"', $html);
        self::assertStringContainsString('Show the other pictures', $html);
    }

    public function testPicturesAndTicksWaitUntilEveryLineIsDone(): void
    {
        self::known(self::evm(1), 41, 'One');
        self::known(self::evm(2), 42, 'Two');
        $this->paste('Ethereum ' . self::evm(1) . "\nEthereum " . self::evm(2));
        $this->step();

        $running = $this->html();
        self::assertStringContainsString('One', $running);
        self::assertStringNotContainsString('data-bcc-src', $running);
        self::assertStringNotContainsString('type="checkbox"', $running);

        $this->step();
        self::assertSame(2, substr_count($this->html(), 'data-bcc-src'));
        self::assertSame(2, substr_count($this->html(), 'type="checkbox"'));
    }

    public function testWithoutOurGatewayAnIpfsPictureWaitsToo(): void
    {
        self::known(self::evm(1), 41, 'One', self::ETH, ['image_url' => 'ipfs://Qm' . str_repeat('a', 44)]);
        $this->paste('Ethereum ' . self::evm(1));
        $this->finish();
        self::assertStringContainsString('data-when="press"', $this->html());
    }

    public function testTheOtherPicturesButtonIsAbsentWhenThereAreNone(): void
    {
        self::known(self::evm(1), 41, 'One', self::ETH, ['image_url' => 'https://i.seadn.io/1.png']);
        $this->paste('Ethereum ' . self::evm(1));
        $this->finish();
        self::assertStringNotContainsString('Show the other pictures', $this->html());
    }

    public function testThePageOnlyGoesOnByItselfAfterAGoodStep(): void
    {
        $this->paste('Ethereum ' . self::evm(1) . "\nEthereum " . self::evm(2));
        self::assertStringContainsString('data-bcc-next', $this->html('next'));
        self::assertStringContainsString('Checking line 1 of 2.', $this->html('next'));
        foreach (['', 'busy', 'not_saved', 'gone'] as $result) {
            self::assertStringNotContainsString('data-bcc-next', $this->html($result));
        }
    }
}
