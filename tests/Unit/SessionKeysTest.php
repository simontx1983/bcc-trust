<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Security\SessionKeys;
use BCC\Trust\Core\Support\JwtToken;
use BCC\Trust\Tests\Support\BootFileScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * S2: the secrets sessions rest on.
 *
 *   - Bearer tokens are signed with wp_salt('auth'), which silently falls
 *     back to a value kept in the database when AUTH_KEY / AUTH_SALT is
 *     missing, empty, the placeholder, or shared with another of the ten key
 *     constants. Then JwtToken issues nothing (encode throws) and trusts
 *     nothing (decode answers ERR_KEYS_UNSAFE), logged once and never with a
 *     value.
 *   - bcc-trust.php's boot treats a BCC_ENCRYPTION_KEY under 32 bytes (once
 *     trimmed) exactly like a missing one.
 *
 * Every value here is a throwaway test string. Each test runs in its own
 * process: some define constants.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SessionKeysTest extends TestCase
{
    /** Ten distinct throwaway values, as a proper wp-config has. */
    private static function proper(): array
    {
        $out = [];
        foreach (SessionKeys::WORDPRESS_KEY_CONSTANTS as $name) {
            $out[$name] = 'throwaway-' . strtolower($name) . '-value';
        }
        return $out;
    }

    // ── The rule ─────────────────────────────────────────────────────────────

    /** @return array<string, array{array<string, mixed>, bool}> */
    public static function keySets(): array
    {
        $p = self::proper();

        $without = static function (string $name) use ($p): array {
            unset($p[$name]);
            return $p;
        };
        $with = static fn (array $changes): array => array_merge($p, $changes);

        return [
            'all ten proper'                         => [$p, true],
            'only the two signing constants'         => [['AUTH_KEY' => 'throwaway-a', 'AUTH_SALT' => 'throwaway-b'], true],
            'AUTH_KEY missing'                       => [$without('AUTH_KEY'), false],
            'AUTH_SALT missing'                      => [$without('AUTH_SALT'), false],
            'AUTH_KEY empty'                         => [$with(['AUTH_KEY' => '']), false],
            "AUTH_SALT '0'"                          => [$with(['AUTH_SALT' => '0']), false],
            'AUTH_KEY not a string'                  => [$with(['AUTH_KEY' => 12345]), false],
            'AUTH_KEY the placeholder'               => [$with(['AUTH_KEY' => SessionKeys::PLACEHOLDER]), false],
            'AUTH_SALT the translated placeholder'   => [$with(['AUTH_SALT' => 'throwaway-translated-phrase']), false],
            'AUTH_KEY equal to AUTH_SALT'            => [$with(['AUTH_SALT' => $p['AUTH_KEY']]), false],
            'AUTH_KEY shared with SECURE_AUTH_KEY'   => [$with(['SECURE_AUTH_KEY' => $p['AUTH_KEY']]), false],
            'AUTH_SALT shared with SECRET_SALT'      => [$with(['SECRET_SALT' => $p['AUTH_SALT']]), false],
            // Only the signing pair decides: another pair's fault is wp_salt()'s
            // problem for another scheme, not a bearer token's.
            'NONCE_KEY shared with NONCE_SALT'       => [$with(['NONCE_SALT' => $p['NONCE_KEY']]), true],
            'SECRET_KEY the placeholder'             => [$with(['SECRET_KEY' => SessionKeys::PLACEHOLDER]), true],
        ];
    }

    /** @param array<string, mixed> $defined */
    #[DataProvider('keySets')]
    public function testTheSigningKeysRule(array $defined, bool $safe): void
    {
        self::assertSame($safe, SessionKeys::signingKeysAreSafeIn($defined, [SessionKeys::PLACEHOLDER, 'throwaway-translated-phrase']));
    }

    /** @return array<string, array{mixed, bool}> */
    public static function encryptionKeys(): array
    {
        return [
            '32 bytes'                         => [str_repeat('k', 32), true],
            '64 bytes'                         => [str_repeat('k', 64), true],
            '31 bytes'                         => [str_repeat('k', 31), false],
            '31 bytes padded with spaces'      => ['  ' . str_repeat('k', 31) . "  \n", false],
            'a documented placeholder'         => ['your-secret-key-here', false],
            'empty'                            => ['', false],
            'not a string'                     => [[str_repeat('k', 40)], false],
            'null'                             => [null, false],
        ];
    }

    #[DataProvider('encryptionKeys')]
    public function testTheEncryptionKeyRule(mixed $value, bool $usable): void
    {
        self::assertSame($usable, SessionKeys::isUsableEncryptionKey($value));
    }

    // ── The constants ────────────────────────────────────────────────────────

    /** The unit bootstrap's throwaway AUTH_KEY / AUTH_SALT pass. */
    public function testTheBootstrapKeysAreSafe(): void
    {
        self::assertTrue(SessionKeys::wordPressKeysAreSafe());
    }

    /** A placeholder the site's language turns into the signing key's value counts too. */
    public function testTheTranslatedPlaceholderIsRefused(): void
    {
        eval('function __(string $text, string $domain = "default"): string { return $text === "put your unique phrase here" ? (string) constant("AUTH_SALT") : $text; }');

        self::assertFalse(SessionKeys::wordPressKeysAreSafe());
    }

    /**
     * A key constant sharing AUTH_KEY's value: a token minted before is no
     * longer trusted, none is minted, it is logged once, and never the value.
     */
    public function testSharedKeysRefuseEveryTokenAndAreLoggedOnceWithoutTheValue(): void
    {
        require_once __DIR__ . '/../Stubs/sessions-command-stubs.php';
        $GLOBALS['wpdb']     = new \SessionsWpdb();
        $GLOBALS['__bcc_s2'] = ['log' => []];

        $token = JwtToken::encode(7, 'member');
        self::assertTrue(JwtToken::decode($token)['ok']);

        define('SECURE_AUTH_KEY', constant('AUTH_KEY'));
        self::assertFalse(SessionKeys::wordPressKeysAreSafe());

        self::assertSame(['ok' => false, 'error' => JwtToken::ERR_KEYS_UNSAFE], JwtToken::decode($token));
        self::assertSame(['ok' => false, 'error' => JwtToken::ERR_KEYS_UNSAFE], JwtToken::decodeForRefresh($token));
        // Caught into a variable: PHPUnit's own failure is a RuntimeException
        // too, so a fail() inside the try would be swallowed.
        $thrown = null;
        try {
            JwtToken::encode(7, 'member');
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
        self::assertInstanceOf(\RuntimeException::class, $thrown, 'A token was minted with shared signing keys.');
        self::assertStringContainsString('No session token issued', $thrown->getMessage());
        self::assertStringNotContainsString((string) constant('AUTH_KEY'), $thrown->getMessage());

        $logged = $GLOBALS['__bcc_s2']['log'];
        self::assertCount(1, $logged, 'once per request');
        self::assertStringContainsString('signing keys unsafe', $logged[0][1]);
        self::assertStringNotContainsString((string) constant('AUTH_KEY'), serialize($logged));
    }

    public function testNoEncryptionKeyIsNotUsable(): void
    {
        self::assertFalse(SessionKeys::encryptionKeyIsUsable());
    }

    public function testAShortEncryptionKeyIsNotUsable(): void
    {
        define('BCC_ENCRYPTION_KEY', 'throwaway-too-short');
        self::assertFalse(SessionKeys::encryptionKeyIsUsable());
    }

    public function testALongEnoughEncryptionKeyIsUsable(): void
    {
        define('BCC_ENCRYPTION_KEY', 'throwaway-encryption-key-of-forty-bytes!');
        self::assertTrue(SessionKeys::encryptionKeyIsUsable());
    }

    /** The boot guard asks SessionKeys, at file scope, before anything else runs. */
    public function testTheBootGuardUsesTheRule(): void
    {
        self::assertSame(
            [true],
            BootFileScope::calls('bcc-trust.php', '\\BCC\\Trust\\Core\\Security\\SessionKeys', 'encryptionKeyIsUsable')
        );
    }
}
