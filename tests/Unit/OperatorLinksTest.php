<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\REST\OperatorProfileEndpoint;
use BCC\Trust\Onchain\Support\OperatorLinkRules;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** The addresses and own links of an operator, through the routes that save and return them. */
#[CoversNothing]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class OperatorLinksTest extends TestCase
{
    private const DOCS   = [['label' => 'Docs', 'url' => 'https://docs.example/a']];
    private const STATUS = [['label' => 'Status', 'url' => 'https://status.example']];

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/operator-profile-takedown-stubs.php';
        \TakedownWorld::$claims = [(object) ['page_id' => 5, 'validator_id' => 1, 'operator_address' => 'cosmosvaloper1a']];
    }

    /** @param array<string, mixed> $body */
    private function send(string $handler, array $body = []): \WP_REST_Response
    {
        return (new OperatorProfileEndpoint())->{$handler}(new class ($body) extends \WP_REST_Request {
            /** @param array<string, mixed> $sent */
            public function __construct(private array $sent)
            {
            }

            public function get_json_params(): mixed
            {
                return $this->sent;
            }

            public function get_param($key): mixed
            {
                return $key === 'page_id' ? 5 : null;
            }

            /** @return array<string, array<string, string>> */
            public function get_file_params(): array
            {
                return ['logo' => ['tmp_name' => 'x']];
            }
        });
    }

    /** @param array<string, string> $fields */
    private static function saved(array $fields): void
    {
        \TakedownWorld::$profile = $fields + [
            'user_id' => 7, 'brand_name' => 'Anvil', 'bio' => '', 'website_url' => '', 'x_url' => '', 'discord_url' => '',
            'telegram_url' => '', 'youtube_url' => '', 'links' => '', 'logo_attachment_id' => null, 'hidden_at' => null, 'updated_at' => '',
        ];
    }

    public function testASaveStoresTheListAsOneTextAndTheAddressAsTyped(): void
    {
        self::assertSame(200, $this->send('updateShared', ['links' => self::DOCS, 'youtube_url' => 'https://youtu.be/abc'])->status);

        self::assertSame(
            [['shared', 7, ['youtube_url' => 'https://youtu.be/abc', 'links' => '[{"label":"Docs","url":"https://docs.example/a"}]']]],
            \TakedownWorld::$writes
        );
    }

    public function testOnAPageNullInheritsAndAnEmptyListShowsNone(): void
    {
        $this->send('updatePageOverride', ['links' => null]);
        $this->send('updatePageOverride', ['links' => []]);

        self::assertSame([['page', 5, ['links' => null]], ['page', 5, ['links' => '']]], \TakedownWorld::$writes);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function refusals(): iterable
    {
        yield 'http in a fixed box'  => ['updateShared', ['bio' => 'ok', 'website_url' => 'http://anvil.example'], 'website_url'];
        yield 'another site'         => ['updatePageOverride', ['discord_url' => 'https://anvil.example'], 'discord_url'];
        yield 'an own link'          => ['updateShared', ['links' => [...self::DOCS, ['label' => '', 'url' => 'https://a.example']]], 'links[1].label'];
        yield 'null for all pages'   => ['updateShared', ['links' => null], 'links'];
        yield 'an address as a list' => ['updateShared', ['x_url' => []], 'x_url'];
        yield 'a name too long'      => ['updateShared', ['brand_name' => str_repeat('a', 101)], 'brand_name'];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('refusals')]
    public function testARefusedValueNamesItsBoxAndSavesNothing(string $handler, array $body, string $field): void
    {
        $answer = $this->send($handler, $body);

        self::assertSame(400, $answer->status);
        self::assertSame(['code' => 'bcc_invalid_request', 'data' => ['field' => $field]], $answer->data);
        self::assertSame([], \TakedownWorld::$writes);
    }

    public function testTheOperatorGetsListsAndTheLimits(): void
    {
        self::saved(['links' => OperatorLinkRules::toStore(self::DOCS), 'youtube_url' => 'https://youtu.be/abc']);
        $data = $this->send('get')->data;

        self::assertSame(['max' => 5, 'label_max' => 30, 'url_max' => 255], $data['link_limits']);
        self::assertSame(self::DOCS, $data['profile']['links']);
        self::assertSame('https://youtu.be/abc', $data['profile']['youtube_url']);
        self::assertNull($data['pages'][0]['overrides']['links'], 'inherited');
        self::assertSame(self::DOCS, $data['pages'][0]['effective']['links']);

        \TakedownWorld::$overrides = [5 => ['links' => '']];
        $page = $this->send('get')->data['pages'][0];
        self::assertSame([], $page['overrides']['links']);
        self::assertSame([], $page['effective']['links'], 'none on this page');
    }

    /** @return iterable<string, array{string, string}> the read that fails, the route */
    public static function unreadable(): iterable
    {
        yield 'opening the form'         => ['profile', 'get'];
        yield 'opening it, page values'  => ['overrides', 'get'];
        yield 'a new logo'               => ['profile', 'uploadLogo'];
        yield 'taking the logo off'      => ['profile', 'deleteLogo'];
    }

    #[DataProvider('unreadable')]
    public function testWhatCannotBeReadIsNeverShownAsEmpty(string $read, string $handler): void
    {
        \TakedownWorld::$unreadable = $read;

        $answer = $this->send($handler);

        self::assertSame(503, $answer->status);
        self::assertSame(['code' => 'bcc_unavailable', 'data' => null], $answer->data);
        self::assertSame([], \TakedownWorld::$writes);
        self::assertSame($handler === 'uploadLogo' ? [4343] : [], \TakedownWorld::$deletedPictures, 'only the picture just uploaded goes');
    }

    public function testWhatWasThereBeforeIsWrittenNowhere(): void
    {
        self::saved(['links' => OperatorLinkRules::toStore(self::DOCS), 'telegram_url' => 'https://t.me/anvil']);
        \TakedownWorld::$overrides = [5 => ['links' => OperatorLinkRules::toStore(self::DOCS)]];

        self::assertSame(200, $this->send('updateShared', ['links' => self::STATUS, 'telegram_url' => ''])->status);
        self::assertSame(200, $this->send('updatePageOverride', ['links' => []])->status);
        self::assertSame(200, $this->send('resetPageOverride')->status);

        self::assertCount(3, \TakedownWorld::$writes);
        self::assertSame([], \TakedownWorld::$audit, 'an address the operator removed is gone');
    }
}
