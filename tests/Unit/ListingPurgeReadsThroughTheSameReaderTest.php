<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\REST\MyProfilePrefsEndpoint;
use BCC\Trust\Core\Services\MentorListingService;
use BCC\Trust\Core\Support\PrivacySettings;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The members-tag purge decides on the SAME reading of a setting that
 * enforces it.
 *
 * `PrivacyChangeFiresOnlyOnChangeTest` covers the keys that go through
 * `PrivacySettings::writePartial`. The two keys in this test do NOT: the
 * About show-flag is written directly and the opt-out through its own
 * writer, so `MyProfilePrefsEndpoint` reads their before-state itself.
 * That read used to be hand-rolled — it re-derived each key's default and
 * took the FIRST meta row. Now it asks each key's existing owner:
 * `ProfileAccess::showFlagOrUnknown()` and
 * `PrivacySettings::flagOrUnknown()`.
 *
 * ⚠⚠ THIS IS NOT A COSMETIC CHANGE, and the two ⭐ tests below are the
 * reason. A reader that disagrees with the one being enforced can leave
 * the purge undone: the rendered listing changes while the comparison
 * says the setting did not move, and every anonymous viewer keeps the
 * stale card for the rest of its TTL.
 *
 * The real endpoint runs; WordPress, PeepSo and the mentor service are
 * doubled (tests/Stubs/profile-prefs-*.php), the same world
 * `HideFromSearchReadsAsSearchTest` uses.
 */
#[Group('unit')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ListingPurgeReadsThroughTheSameReaderTest extends TestCase
{
    private const USER_ID = 77;

    private const SHOW_ABOUT = 'bcc_show_about_on_profile';

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__) . '/Stubs/profile-prefs-stubs.php';

        $GLOBALS['__bcc_prefs_user']         = self::USER_ID;
        $GLOBALS['__bcc_prefs_writes']       = [];
        $GLOBALS['__bcc_prefs_meta']         = [];
        $GLOBALS['__bcc_prefs_write_count']  = 0;
        $GLOBALS['__bcc_prefs_fail_on']      = 0;
        $GLOBALS['__bcc_prefs_logs']         = [];
        $GLOBALS['__bcc_prefs_options']      = [];
        $GLOBALS['__bcc_prefs_option_reads'] = [];
        $GLOBALS['__bcc_prefs_actions']      = [];

        UserMetaRepository::$rows       = [];
        UserMetaRepository::$unreadable     = [];
        UserMetaRepository::$unreadableKeys = [];

        $mentor = new class extends MentorListingService {
            public function __construct()
            {
            }

            /** @return array{opted_in: bool, listed: bool, reason: string|null} */
            public function listingFor(int $userId): array
            {
                return ['opted_in' => false, 'listed' => false, 'reason' => null];
            }
        };
        (new ReflectionClass(Plugin::class))
            ->getProperty('mentorListingService')
            ->setValue(Plugin::instance(), $mentor);
    }

    protected function tearDown(): void
    {
        UserMetaRepository::$rows       = [];
        UserMetaRepository::$unreadable     = [];
        UserMetaRepository::$unreadableKeys = [];
        parent::tearDown();
    }

    /**
     * Stored rows for the member, in umeta_id order. The FIRST row is also
     * what `get_user_meta(..., true)` answers — the read the purge used to
     * make, which is what several tests here turn on.
     *
     * @param list<string> $values
     */
    private static function rows(string $key, array $values): void
    {
        UserMetaRepository::$rows[self::USER_ID][$key]     = $values;
        $GLOBALS['__bcc_prefs_meta'][self::USER_ID][$key] = $values[0];
    }

    private static function foldDone(): void
    {
        $GLOBALS['__bcc_prefs_options'][PrivacySettings::FOLD_DONE_OPTION] = 1700000000;
    }

    /**
     * PATCH the endpoint and report the listing keys it announced as
     * changed — `[]` when it fired nothing.
     *
     * @param  array<string, mixed> $body
     * @return list<string>
     */
    private function purgeKeysFor(array $body): array
    {
        $response = (new MyProfilePrefsEndpoint())->patch(new \WP_REST_Request($body));
        self::assertSame(200, $response->get_status(), 'the save itself must succeed');

        foreach ($GLOBALS['__bcc_prefs_actions'] as $fired) {
            if (($fired[0] ?? '') === 'bcc_member_listing_fields_changed') {
                self::assertSame(self::USER_ID, $fired[1], 'fired for the wrong member');

                return $fired[2];
            }
        }

        return [];
    }

    // -- the show flag ---------------------------------------------------

    /**
     * ⭐ DUPLICATE ROWS, AND THE CASE THAT MADE THIS CHANGE WORTH MAKING.
     *
     * Rows `['1', '0']`: the FIRST row says shown, the STRICTEST says
     * hidden — and strictest is what the profile gate enforces, so this
     * member's About section is hidden right now. The save switches it ON,
     * which makes the rendered card change.
     *
     * Reading the first row answers "already shown", sees the save as a
     * resend and purges NOTHING, leaving every cached listing stale.
     * Reading as the gate reads gives the right answer.
     *
     * ⚠ Only a direct `add_user_meta()` produces two rows —
     * `update_user_meta()` rewrites them all — so this is corrupt data,
     * not a path a member can walk. It is in the suite because it is the
     * one input that tells the two readers apart.
     */
    public function testDuplicateRowsAreReadAsTheGateReadsThem(): void
    {
        self::rows(self::SHOW_ABOUT, ['1', '0']);

        self::assertSame(
            ['show_about_on_profile'],
            $this->purgeKeysFor(['show_about_on_profile' => true]),
            'strictest-row says hidden, so switching the section on is a real change'
        );
    }

    /**
     * ⭐ ANTI-VACUITY CONTROL for the test above: the same duplicate rows,
     * saved to the value the gate ALREADY enforces, purge nothing.
     *
     * Without this, a reader that purged unconditionally would pass.
     */
    public function testDuplicateRowsSavedToTheEnforcedValuePurgeNothing(): void
    {
        self::rows(self::SHOW_ABOUT, ['1', '0']);

        self::assertSame(
            [],
            $this->purgeKeysFor(['show_about_on_profile' => false]),
            'strictest-row already says hidden, so saving hidden moves nothing'
        );
    }

    /**
     * The permissive default survives the change: no row at all is SHOWN,
     * so switching the section off is a change.
     */
    public function testNoRowIsShownSoSwitchingOffPurges(): void
    {
        self::assertSame(
            ['show_about_on_profile'],
            $this->purgeKeysFor(['show_about_on_profile' => false])
        );
    }

    /** And its control: no row, saved ON, is a resend of the default. */
    public function testNoRowSavedOnPurgesNothing(): void
    {
        self::assertSame([], $this->purgeKeysFor(['show_about_on_profile' => true]));
    }

    // -- the opt-out -----------------------------------------------------

    /**
     * ⭐ THE LEGACY OPT-OUT COUNTS, because the purge now reads the flag as
     * SEARCH APPLIES IT.
     *
     * New key `'0'`, legacy `'1'`, fold not done, so search leaves this
     * member out: they are ALREADY hidden. Saving "hide me" changes
     * nothing a listing renders, and the hand-rolled read — which never
     * looked at the legacy key — called it a change and threw away every
     * cached member listing.
     */
    public function testTheLegacyOptOutIsPartOfTheBeforeState(): void
    {
        self::rows(PrivacySettings::HIDE_FROM_LISTING_META, ['0']);
        self::rows(PrivacySettings::LEGACY_DISCOVERY_OPTOUT_META, ['1']);

        self::assertSame(
            [],
            $this->purgeKeysFor(['hide_from_search' => true]),
            'already hidden by the legacy key, so this save moves nothing'
        );
    }

    /**
     * ⭐ ITS PAIR, and the proof the legacy key is really being consulted:
     * the SAME rows, once the fold is done, answer differently. The legacy
     * row no longer counts, so the member is listed, and hiding them is a
     * change.
     *
     * One input, two answers, decided by the option — a reader that
     * ignored the legacy key could not produce both.
     */
    public function testOnceFoldedTheLegacyRowNoLongerHoldsTheBeforeState(): void
    {
        self::rows(PrivacySettings::HIDE_FROM_LISTING_META, ['0']);
        self::rows(PrivacySettings::LEGACY_DISCOVERY_OPTOUT_META, ['1']);
        self::foldDone();

        self::assertSame(
            ['discovery_optout'],
            $this->purgeKeysFor(['hide_from_search' => true])
        );
    }

    /**
     * The opt-out is announced under its PUBLIC name, not the PeepSo meta
     * key — the cache layer keeps one vocabulary.
     * {@see \BCC\Trust\Infrastructure\EdgeCache::MEMBER_LISTING_KEYS}
     */
    public function testTheOptOutIsAnnouncedUnderItsPublicName(): void
    {
        $keys = $this->purgeKeysFor(['hide_from_search' => true]);

        self::assertSame(['discovery_optout'], $keys);
        self::assertNotContains(PrivacySettings::HIDE_FROM_LISTING_META, $keys);
    }

    // -- both at once ----------------------------------------------------

    /** Both keys moving in one save are announced together, once. */
    public function testBothKeysMovingAreAnnouncedTogether(): void
    {
        $keys = $this->purgeKeysFor([
            'show_about_on_profile' => false,
            'hide_from_search'      => true,
        ]);

        sort($keys);
        self::assertSame(['discovery_optout', 'show_about_on_profile'], $keys);
    }

    // -- the fail direction ----------------------------------------------

    /**
     * ⚠⚠ AN UNTRUSTED BEFORE-READ ANNOUNCES THE KEY ANYWAY.
     *
     * The asymmetry that decides the fail direction: over-purging costs a
     * cache miss, under-purging serves a stale listing to everyone for the
     * rest of its TTL. So this save is a RESEND — the row already says
     * shown and `true` is being written — and it still purges, because
     * the before-value could not be read.
     *
     * ⚠ `$unreadableKeys` rather than `$unreadable`: each reader makes its
     * own call, so this fails the About flag's read and leaves the rest of
     * the request working. Failing EVERY read is a different outcome
     * entirely — see the test below.
     */
    public function testAnUnreadableBeforeValueAnnouncesTheKeyWhenSwitchingOn(): void
    {
        self::rows(self::SHOW_ABOUT, ['1']);
        UserMetaRepository::$unreadableKeys[self::SHOW_ABOUT] = true;

        self::assertSame(
            ['show_about_on_profile'],
            $this->purgeKeysFor(['show_about_on_profile' => true]),
            'a resend whose before-value is unknown must purge, not assume'
        );
    }

    /**
     * ⭐⭐ THE SAME PROPERTY, SWITCHING OFF — and the only test that can
     * see it.
     *
     * A surviving mutant put this here. Dropping the untrusted-read bail
     * and letting `null` fall through as a boolean passes the test above,
     * because `(bool) null` is `false` and `false !== true` announces the
     * key anyway: the right answer for the wrong reason. Writing OFF is
     * where the two part, since `false === false` reads as a resend and
     * announces NOTHING.
     *
     * So: the before-value is unknown, OFF is being written, and the key
     * must still be announced. Unknown is not a value.
     */
    public function testAnUnreadableBeforeValueAnnouncesTheKeyWhenSwitchingOff(): void
    {
        self::rows(self::SHOW_ABOUT, ['0']);
        UserMetaRepository::$unreadableKeys[self::SHOW_ABOUT] = true;

        self::assertSame(
            ['show_about_on_profile'],
            $this->purgeKeysFor(['show_about_on_profile' => false]),
            'unknown must not be compared as false'
        );
    }

    /**
     * ⭐ AND WHEN EVERY READ FAILS, THE SAVE IS REFUSED (F-610) — which is
     * a stronger guarantee than purging, and worth pinning because it
     * means the untrusted-read path above is reached only by a read that
     * fails on its own.
     *
     * Nothing is written, so nothing a listing renders can have moved,
     * so there is nothing to purge. A 503 here is the right answer, not a
     * gap in the purge.
     */
    public function testAnAllReadsFailureRefusesTheSaveInsteadOfPurging(): void
    {
        UserMetaRepository::$unreadable[self::USER_ID] = true;

        $response = (new MyProfilePrefsEndpoint())->patch(new \WP_REST_Request([
            'show_about_on_profile' => true,
            'hide_from_search'      => false,
        ]));

        self::assertSame(503, $response->get_status(), 'F-610: an unreadable member is refused');
        self::assertSame([], $GLOBALS['__bcc_prefs_writes'], 'and nothing was written');

        foreach ($GLOBALS['__bcc_prefs_actions'] as $fired) {
            self::assertNotSame(
                'bcc_member_listing_fields_changed',
                $fired[0] ?? '',
                'no write, so no listing field changed'
            );
        }
    }
}
