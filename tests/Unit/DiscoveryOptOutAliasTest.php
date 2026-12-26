<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Support\PrivacySettings;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * F-257 (option A): "hidden from member search" is ONE flag.
 *
 * `discovery_optout` on /me/privacy and `hide_from_search` on
 * /me/profile-prefs used to be two settings with one meaning, stored apart
 * (`bcc_privacy_discovery_optout` vs PeepSo's
 * `peepso_is_hide_profile_from_user_listing`), so they could disagree.
 * PeepSo's key is the single source of truth; `discovery_optout` stays on
 * /me/privacy as an ALIAS that reads and writes it.
 *
 * User meta is an in-memory double: $GLOBALS['__bcc_um'][$userId][$key].
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class DiscoveryOptOutAliasTest extends TestCase
{
    private const USER = 42;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__bcc_um']      = [];
        $GLOBALS['__bcc_actions'] = [];
        if (!\function_exists('do_action')) {
            eval('function do_action(string $hook, ...$args): void { $GLOBALS["__bcc_actions"][] = [$hook, $args]; }');
        }
        if (!\function_exists('get_user_meta')) {
            eval(<<<'PHP'
                function get_user_meta(int $userId, string $key = '', bool $single = false)
                {
                    $v = $GLOBALS['__bcc_um'][$userId][$key] ?? null;
                    return $single ? ($v ?? '') : ($v === null ? [] : [$v]);
                }
                function update_user_meta(int $userId, string $key, $value): bool
                {
                    $GLOBALS['__bcc_um'][$userId][$key] = (string) $value;
                    return true;
                }
                PHP);
        }
    }

    /** @return array<string, string> */
    private static function meta(): array
    {
        return $GLOBALS['__bcc_um'][self::USER] ?? [];
    }

    public function testWritingTheAliasWritesTheOneFlag(): void
    {
        PrivacySettings::writePartial(self::USER, ['discovery_optout' => true]);

        self::assertSame('1', self::meta()[PrivacySettings::HIDE_FROM_LISTING_META] ?? null);
        self::assertArrayNotHasKey(
            PrivacySettings::LEGACY_DISCOVERY_OPTOUT_META,
            self::meta(),
            'the legacy key is no longer written'
        );

        PrivacySettings::writePartial(self::USER, ['discovery_optout' => false]);
        self::assertSame('0', self::meta()[PrivacySettings::HIDE_FROM_LISTING_META]);
    }

    public function testReadingTheAliasReadsTheOneFlag(): void
    {
        // What PATCH /me/profile-prefs hide_from_search=true writes.
        $GLOBALS['__bcc_um'][self::USER][PrivacySettings::HIDE_FROM_LISTING_META] = '1';

        self::assertTrue(PrivacySettings::flag(self::USER, 'discovery_optout'));
        self::assertTrue(PrivacySettings::readAllOrUnknown(self::USER)['discovery_optout']);
    }

    /**
     * A pre-F-257 row with the flag since turned off through profile-prefs.
     * Until the fold is done search still leaves this member out on the
     * legacy row, so the alias says so (F-519); once it is done the legacy
     * row no longer counts and the one flag decides.
     */
    public function testTheLegacyKeyDecidesTheAliasOnlyUntilTheFold(): void
    {
        if (!\function_exists('get_option')) {
            eval('function get_option(string $key, $default = false) { return $GLOBALS["__bcc_opts"][$key] ?? $default; }');
        }
        $GLOBALS['__bcc_opts'] = [];
        $GLOBALS['__bcc_um'][self::USER][PrivacySettings::LEGACY_DISCOVERY_OPTOUT_META] = '1';
        $GLOBALS['__bcc_um'][self::USER][PrivacySettings::HIDE_FROM_LISTING_META]       = '0';

        self::assertTrue(PrivacySettings::flag(self::USER, 'discovery_optout'), 'before the fold');
        self::assertTrue(PrivacySettings::readAllOrUnknown(self::USER)['discovery_optout'], 'before the fold, /me/privacy');

        $GLOBALS['__bcc_opts'][PrivacySettings::FOLD_DONE_OPTION] = 1_700_000_000;

        self::assertFalse(PrivacySettings::flag(self::USER, 'discovery_optout'), 'after the fold: the one flag wins');
        self::assertFalse(PrivacySettings::readAllOrUnknown(self::USER)['discovery_optout'], 'after the fold, /me/privacy');
    }

    public function testTheOtherPrivacyKeysKeepTheirOwnMeta(): void
    {
        PrivacySettings::writePartial(self::USER, ['reviews_hidden' => true]);

        self::assertSame('1', self::meta()['bcc_privacy_reviews_hidden'] ?? null);
        self::assertArrayNotHasKey(PrivacySettings::HIDE_FROM_LISTING_META, self::meta());
    }

    public function testTheFieldStaysOnPrivacyForCompatibility(): void
    {
        self::assertContains('discovery_optout', PrivacySettings::ALL_KEYS);
        self::assertArrayHasKey('discovery_optout', PrivacySettings::readAllOrUnknown(self::USER));
    }

    /** F-294 item 13: a write announces the keys it actually wrote, so caches can react. */
    public function testAWriteAnnouncesTheKeysItWrote(): void
    {
        PrivacySettings::writePartial(self::USER, ['real_name_hidden' => true, 'not_a_key' => true]);

        self::assertSame(
            [['bcc_privacy_settings_changed', [self::USER, ['real_name_hidden']]]],
            $GLOBALS['__bcc_actions']
        );
    }

    public function testNothingWrittenNothingAnnounced(): void
    {
        PrivacySettings::writePartial(self::USER, ['not_a_key' => true]);

        self::assertSame([], $GLOBALS['__bcc_actions']);
    }
}
