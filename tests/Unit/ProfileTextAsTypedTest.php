<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\REST\MyProfileEndpoint;
use BCC\Trust\Core\REST\MyProfileFieldsEndpoint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A member's display name, bio and profile fields are stored as typed,
 * backslashes included. WordPress takes one level of backslashes off whatever
 * it stores; the stand-ins do the same.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ProfileTextAsTypedTest extends TestCase
{
    private const USER = 42;
    private const KEY  = 'peepso_user_field_about';

    /** @return array<string, array{string}> */
    public static function texts(): array
    {
        return [
            'plain'                => ['Plain text'],
            'quotes'               => ['It\'s "fine"'],
            'backslashes'          => ['C:\\new\\0 and \\\\server'],
            'backslash and quotes' => ['C:\\new "it\'s"'],
            'ends with one'        => ['C:\\'],
        ];
    }

    // ── display name and bio (wp_update_user) ───────────────────────

    #[DataProvider('texts')]
    public function testADisplayNameAndABioAreStoredAsTyped(string $text): void
    {
        eval(<<<'PHP'
            function wp_update_user(array $data)
            {
                $GLOBALS['__stored'] = array_map(static fn ($v) => is_string($v) ? stripslashes($v) : $v, $data);
                throw new \RuntimeException('stop after the write: the view-model is out of scope');
            }
            function wp_slash(array $value): array { return array_map(static fn ($v) => is_string($v) ? addslashes($v) : $v, $value); }
            function sanitize_textarea_field(string $s): string { return trim($s); }
            PHP);
        require_once __DIR__ . '/../Stubs/handle-rename-identity-stubs.php';
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';
        $GLOBALS['__bcc_ph'] = ['users' => [], 'meta' => [], 'updates' => [], 'current_user' => self::USER];

        try {
            (new MyProfileEndpoint())->patch(new \WP_REST_Request(['bio' => $text, 'display_name' => $text]));
            self::fail('the write was not reached');
        } catch (\RuntimeException) {
        }

        self::assertSame(
            ['ID' => self::USER, 'description' => $text, 'display_name' => $text],
            $GLOBALS['__stored']
        );
    }

    // ── profile fields (PeepSo) ─────────────────────────────────────

    private static function field(bool $core = false, int $max = 0): \PeepSoField
    {
        if (!class_exists('PeepSoField', false)) {
            require_once __DIR__ . '/../Stubs/wp-user-meta-stubs.php';
            require_once __DIR__ . '/../Stubs/peepso-field-stub.php';
        }
        return new \PeepSoField('about', self::USER, $core, $max);
    }

    private static function save(\PeepSoField $field, mixed $value): bool
    {
        return (new \ReflectionMethod(MyProfileFieldsEndpoint::class, 'saveValue'))->invoke(null, $field, self::USER, $value);
    }

    #[DataProvider('texts')]
    public function testAProfileFieldIsStoredAsTypedAndSavingItAgainIsNoError(string $text): void
    {
        self::assertTrue(self::save(self::field(), $text));
        self::assertSame($text, get_user_meta(self::USER, self::KEY, true));

        self::assertTrue(self::save(self::field(), $text), 'the same text again');
        self::assertSame($text, get_user_meta(self::USER, self::KEY, true));
        self::assertSame(2, \PeepSoField::$announced, 'each save is announced once');
    }

    #[DataProvider('texts')]
    public function testAFieldKeptByWordPressIsStoredAsTyped(string $text): void
    {
        self::assertTrue(self::save(self::field(core: true), $text));

        self::assertSame(['ID' => self::USER, 'about' => $text], \PeepSoField::$userUpdate);
        self::assertSame(1, \PeepSoField::$announced);
    }

    public function testAFieldKeptByWordPressThatCouldNotBeSavedIsAnError(): void
    {
        $field = self::field(core: true);
        \PeepSoField::$userUpdateFails = true;

        self::assertFalse(self::save($field, 'C:\\new'));
        self::assertSame(0, \PeepSoField::$announced);
    }

    /** PeepSo's own write would take "as stored, with one level more" for unchanged. */
    public function testFewerBackslashesThanBeforeAreStored(): void
    {
        self::assertTrue(self::save(self::field(), 'a\\\\b'));
        self::assertTrue(self::save(self::field(), 'a\\b'));

        self::assertSame('a\\b', get_user_meta(self::USER, self::KEY, true));
    }

    public function testTheLengthLimitCountsTheTextAsTyped(): void
    {
        self::assertTrue(self::save(self::field(max: 6), 'C:\\new'));
        self::assertSame('C:\\new', get_user_meta(self::USER, self::KEY, true));

        $field = self::field(max: 6);
        self::assertFalse(self::save($field, 'C:\\newer'));
        self::assertSame(['lengthmax'], array_keys($field->validation_errors));
        self::assertSame('C:\\new', get_user_meta(self::USER, self::KEY, true), 'nothing written');
    }

    /** PeepSo keeps a location as an array and makes it from the text itself. */
    public function testALocationWithABackslashIsStillStoredAsPeepSosArray(): void
    {
        $field = self::field();
        $field->data_type = 'array';
        $text = (string) json_encode(['name' => 'The "Dock"', 'latitude' => '1', 'longitude' => '2']);
        self::assertStringContainsString('\\', $text);

        self::assertTrue(self::save($field, $text));

        self::assertSame([[$text, false]], \PeepSoField::$saves, 'one save() of PeepSo, with the text untouched');
        self::assertSame(
            ['name' => 'The "Dock"', 'latitude' => '1', 'longitude' => '2'],
            get_user_meta(self::USER, self::KEY, true)
        );
    }

    /** @return array<string, array{mixed}> */
    public static function untouched(): array
    {
        return ['plain' => ['Plain text'], 'quotes' => ['It\'s "fine"'], 'empty' => [''], 'choices' => [['a', 'b']]];
    }

    #[DataProvider('untouched')]
    public function testAValueWithoutABackslashGoesThroughPeepSosOwnSave(mixed $value): void
    {
        self::assertTrue(self::save(self::field(), $value));

        self::assertSame([[$value, false]], \PeepSoField::$saves, 'one save(), with the value untouched');
    }
}
