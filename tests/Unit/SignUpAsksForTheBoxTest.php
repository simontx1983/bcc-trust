<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\REST\Auth\OAuthController;
use BCC\Trust\Core\REST\Auth\PasswordAuthController;
use BCC\Trust\Core\REST\Auth\WalletAuthController;
use BCC\Trust\Core\Services\TermsConfirmation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The box "I'm 18 or older, and I agree to the Terms" on the three ways to
 * sign up: by email, with a wallet, and with Google, X or GitHub. Against the
 * REAL routes, called directly as anybody could:
 *   - while it is required, no account without it, and nothing is stored,
 *     logged or used up, so the same sign-up works with the box ticked;
 *   - with it, one account and one record;
 *   - while it is only saved, a sign-up without it still works.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SignUpAsksForTheBoxTest extends TestCase
{
    private const KEY    = '_bcc_terms_confirmation';
    private const WALLET = '0xabcdef0000000000000000000000000000000001';
    private const EMAIL  = 'newcomer@example.test';
    private const YES    = [
        'age_and_terms_confirmed' => true,
        'terms_version'           => TermsConfirmation::TERMS_VERSIONS[0],
        'privacy_version'         => TermsConfirmation::PRIVACY_VERSIONS[0],
    ];

    private static function world(string $way): void
    {
        $stubs = [
            'email'    => ['handle-rename-identity-stubs', 'account-prehijack-stubs', 'breached-password-stubs', 'signup-cleanup-stubs', 'OAuthIdentityReads'],
            'wallet'   => ['pending-email-stubs', 'wallet-signup-stubs', 'wallet-login-throttle-stubs', 'account-prehijack-stubs', 'OAuthIdentityReads'],
            'provider' => ['handle-rename-identity-stubs', 'account-prehijack-stubs', 'OAuthIdentityReads'],
        ][$way];
        foreach ($stubs as $stub) {
            require_once __DIR__ . '/../Stubs/' . $stub . '.php';
        }
        $GLOBALS['__bcc_hibp'] = ['calls' => [], 'metrics' => [], 'logs' => []];
        $GLOBALS['__bcc_ph']   = [
            'users' => [], 'meta' => [], 'passwords' => [], 'transients' => [], 'mail' => [], 'actions' => [],
            'audit' => [], 'audit_log' => [], 'deleted' => [], 'wallets' => [], 'locks' => [], 'options' => [],
            'canary' => [], 'core_email_notice' => [], 'current_user' => 0,
        ];
        $GLOBALS['__bcc_wl'] = [
            'challenges' => [self::WALLET => [['chain_id' => 8, 'message' => 'msg-base']]],
            'valid'      => ['evm|msg-base|good-sig'],
            'consumed'   => [], 'verified' => [], 'inserted_meta' => [], 'insert_ok' => true, 'link_result' => 900,
        ];
        $GLOBALS['wpdb'] = new class {
            use \BCC\Trust\Core\Tests\Stubs\OAuthIdentityReads;

            /** @return null no wallet link yet, and nobody else has the wallet */
            public function get_var(string $sql): null
            {
                return null;
            }

            /** @param array<int, mixed> $args */
            public function __call(string $name, array $args): never
            {
                throw new \RuntimeException('no database in unit tests');
            }
        };
        if ($way === 'provider') {
            AuthSupport::storeOauthProviderToken('provider-token-1', [
                'provider' => 'google', 'provider_id' => 'google-sub-1', 'email' => self::EMAIL,
                'email_verified' => true, 'display_name' => 'Newcomer',
            ]);
        }
    }

    /**
     * @param array<string, mixed> $box
     * @return array{int, string} status and error code
     */
    private static function signUp(string $way, array $box): array
    {
        $response = match ($way) {
            'email'    => (new PasswordAuthController())->signup(new \WP_REST_Request(
                ['handle' => 'newcomer', 'email' => self::EMAIL, 'password' => 'correct horse battery'] + $box
            )),
            'wallet'   => (new WalletAuthController())->walletSignup(new \WP_REST_Request(
                ['wallet_address' => self::WALLET, 'signature' => 'good-sig', 'handle' => 'newcomer', 'email' => self::EMAIL] + $box
            )),
            'provider' => (new OAuthController())->oauthComplete(new \WP_REST_Request(
                ['provider_token' => 'provider-token-1', 'handle' => 'newcomer'] + $box
            )),
        };
        $data = $response->get_data();

        return [$response->get_status(), is_array($data) ? (string) ($data['error']['code'] ?? '') : ''];
    }

    /** @return list<mixed> the records written with the accounts made so far */
    private static function records(): array
    {
        $metas = [...array_values($GLOBALS['__bcc_ph']['meta']), ...$GLOBALS['__bcc_wl']['inserted_meta']];

        return array_merge(...array_map(static fn (string $json): array => json_decode($json, true), array_column($metas, self::KEY)));
    }

    /** @return array<string, array{string}> */
    public static function ways(): array
    {
        return ['email' => ['email'], 'wallet' => ['wallet'], 'Google, X or GitHub' => ['provider']];
    }

    /** @return iterable<string, array{string, array<string, mixed>, int, string}> */
    public static function refused(): iterable
    {
        $p        = TermsConfirmation::PARAM;
        $versions = array_diff_key(self::YES, [$p => 1]);
        foreach (self::ways() as $name => [$way]) {
            foreach (['missing' => [], 'false' => [$p => false], 'text' => [$p => 'true'], 'number' => [$p => 1], 'empty' => [$p => '']] as $what => $box) {
                yield "$name, $what" => [$way, $box + $versions, 400, 'bcc_age_not_confirmed'];
            }
            yield "$name, no version"      => [$way, [$p => true], 409, 'bcc_terms_changed'];
            yield "$name, invented Terms"  => [$way, ['terms_version' => '2099-01-01'] + self::YES, 409, 'bcc_terms_changed'];
            yield "$name, older Privacy"   => [$way, ['privacy_version' => '2020-01-01'] + self::YES, 409, 'bcc_terms_changed'];
        }
    }

    /** @param array<string, mixed> $box */
    #[DataProvider('refused')]
    public function testWithoutTheBoxThereIsNoAccountAndNothingIsKeptOrUsedUp(string $way, array $box, int $status, string $code): void
    {
        self::world($way);
        $GLOBALS['__bcc_ph']['options'][TermsConfirmation::OPTION_REQUIRE] = '1';
        $world  = $GLOBALS['__bcc_ph'];
        $wallet = $GLOBALS['__bcc_wl'];

        self::assertSame([$status, $code], self::signUp($way, $box));

        $after = $GLOBALS['__bcc_ph'];
        foreach (array_keys($after) as $part) {
            if (!str_starts_with((string) $part, 'throttle_')) { // the short-lived counter
                self::assertSame($world[$part] ?? null, $after[$part], (string) $part);
            }
        }
        self::assertSame($wallet, $GLOBALS['__bcc_wl'], 'the signed challenge was not touched');

        self::assertSame([201, ''], self::signUp($way, self::YES), 'the same sign-up goes through once it is right');
        self::assertCount(1, self::records());
    }

    #[DataProvider('ways')]
    public function testAnAccountHasOneRecordWithTheFourValues(string $way): void
    {
        self::world($way);
        $GLOBALS['__bcc_ph']['options'][TermsConfirmation::OPTION_SAVE] = '1';

        self::assertSame([201, ''], self::signUp($way, self::YES + ['confirmed_at' => '2001-01-01T00:00:00Z']));

        self::assertCount(1, self::records());
        $record = self::records()[0];
        self::assertSame(['age_18_or_older', 'terms_version', 'privacy_version', 'confirmed_at'], array_keys($record));
        self::assertTrue($record['age_18_or_older']);
        self::assertSame(self::YES['terms_version'], $record['terms_version']);
        self::assertSame(self::YES['privacy_version'], $record['privacy_version']);
        self::assertEqualsWithDelta(time(), strtotime($record['confirmed_at']), 5);
    }

    #[DataProvider('ways')]
    public function testWhileItIsOnlySavedASignUpWithoutItStillWorks(string $way): void
    {
        self::world($way);
        $GLOBALS['__bcc_ph']['options'][TermsConfirmation::OPTION_SAVE] = '1';

        self::assertSame([201, ''], self::signUp($way, []));
        self::assertSame([], self::records(), 'nothing is made up for them');
    }

    #[DataProvider('ways')]
    public function testWhileEverythingIsOffTheFieldsChangeNothing(string $way): void
    {
        foreach ([['terms_version' => '2099-01-01'] + self::YES, self::YES] as $box) {
            self::world($way);

            self::assertSame([201, ''], self::signUp($way, $box));
            self::assertSame([], self::records());
        }
    }

    /** The mark for members who still have to answer stands beside `suspended` in every answer that carries it. */
    public function testEverySignInAnswerCarriesTheMark(): void
    {
        $dir   = dirname(__DIR__, 2) . '/app/Domain/Core/REST/Auth';
        $pairs = 0;
        foreach (glob($dir . '/*.php') ?: [] as $file) {
            $source = (string) file_get_contents($file);
            $pairs += preg_match_all(
                "~resolveSuspended\((\\\$\w+)\),\s+'can_moderate'\s*=> (?:self|AuthSupport)::resolveCanModerate\(\\1\),\s+\.\.\.(?:self|AuthSupport)::termsPendingFlag\(\\1\),~",
                $source
            );
        }

        self::assertSame(9, $pairs, 'the sign-ins, the sign-ups, /auth/refresh and /auth/session');
    }
}
