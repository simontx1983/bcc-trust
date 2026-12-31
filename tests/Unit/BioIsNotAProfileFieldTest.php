<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\REST\MyProfileFieldsEndpoint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The bio has one switch for who sees it, `show_about_on_profile`. So the
 * list of profile fields leaves PeepSo's About field out, and neither write
 * route takes it. Every other field works as before.
 *
 * Subprocess-only: setUp() loads stand-ins for PeepSo's classes.
 */
#[CoversClass(MyProfileFieldsEndpoint::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class BioIsNotAProfileFieldTest extends TestCase
{
    private const BIO = 12;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/profile-field-list-stubs.php';
        require_once __DIR__ . '/../Stubs/suspension-gate-stubs.php';
        $GLOBALS['__bcc_susp_fixture'] = [
            'user_id'        => 7,
            'suspended'      => false,
            'user_meta'      => [],
            'bypass_args'    => [],
            'throttled'      => false,
            'throttle_calls' => [],
        ];
        // `99` is a field an administrator added: its name is its number.
        \PeepSoField::$catalogue = [11 => 'first_name', self::BIO => 'description', 99 => '99'];
        \PeepSoField::$writes    = [];
    }

    public function testTheListLeavesTheBioOut(): void
    {
        $response = (new MyProfileFieldsEndpoint())->getAll(new \WP_REST_Request());

        self::assertSame(200, $response->get_status());
        self::assertSame(['first_name', '99'], array_column($response->get_data()['data']['fields'], 'key'));
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function writes(): iterable
    {
        foreach (['by its name' => 'description', 'in capitals' => 'Description', 'by its post number' => (string) self::BIO] as $how => $key) {
            yield "the text, {$how}"         => ['patchValue', ['key' => $key, 'value' => 'Hello']];
            yield "who sees it, {$how}"      => ['patchVisibility', ['key' => $key, 'visibility' => 'private']];
        }
    }

    /** @param array<string, string> $params */
    #[DataProvider('writes')]
    public function testNeitherWriteRouteTakesTheBio(string $method, array $params): void
    {
        $response = (new MyProfileFieldsEndpoint())->{$method}(new \WP_REST_Request($params));

        self::assertSame(404, $response->get_status());
        self::assertSame('bcc_not_found', $response->get_data()['error']['code']);
        self::assertSame([], \PeepSoField::$writes);
    }

    /** @return iterable<string, array{string}> */
    public static function otherFields(): iterable
    {
        yield 'a field of PeepSo'                  => ['first_name'];
        yield 'a field the administrator added'    => ['99'];
    }

    #[DataProvider('otherFields')]
    public function testEveryOtherFieldIsStillWritten(string $key): void
    {
        $endpoint = new MyProfileFieldsEndpoint();

        self::assertSame(200, $endpoint->patchValue(new \WP_REST_Request(['key' => $key, 'value' => 'Hello']))->get_status());
        self::assertSame(200, $endpoint->patchVisibility(new \WP_REST_Request(['key' => $key, 'visibility' => 'private']))->get_status());
        self::assertSame(["peepso_user_field_{$key}", "peepso_user_field_{$key}_acc"], \PeepSoField::$writes);
    }
}
