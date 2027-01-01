<?php
/**
 * F-270: the prefs switch reports what the profile GATE is enforcing.
 *
 * `show_groups_on_profile` on GET /me/profile-prefs was the SECOND reader
 * of `bcc_show_groups_on_profile` — `self::flag(…, true)`, its own
 * `get_user_meta()` with its own permissive default. Two readers of one
 * flag is how defaults drift apart, and it is the duplication F-283 was.
 * It now reads through `ProfileAccess::showsGroupsOnProfileOrUnknown()`,
 * the same reader the gate uses, exactly as `hide_from_search` and
 * `hidden_hall_ids` already do in this payload.
 *
 * ⚠ THE UNGATED READER, deliberately. The gate answers true for the owner
 * by construction — the owner must see their own groups — and the owner is
 * who is asking here, so a form reading the gate would show every member
 * their switch as ON whatever they had chosen. That is why
 * `showsGroupsOnProfileOrUnknown()` exists and why it is named to make
 * routing a viewer-facing decision through it look wrong.
 *
 * ⚠ AN UNREADABLE READ REFUSES THE PAGE (503). ON would say the groups are
 * listed while the gate withholds them; OFF could be saved back as the
 * member's choice by a form that sends the whole payload.
 *
 * @package BCC\Trust\Tests\Unit
 */

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\PeepSo\DefaultPostAudience;
use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\REST\MyProfilePrefsEndpoint;
use BCC\Trust\Core\Services\MentorListingService;
use BCC\Trust\Core\Support\ProfileAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

#[Group('unit')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ProfileGroupsPrefsReadsAsGateTest extends TestCase
{
    private const USER_ID   = 77;
    private const STRANGER  = 904;
    private const SHOW_META = 'bcc_show_groups_on_profile';

    /** Runs with the mentor opt-in, the last write of a save. */
    public static ?\Closure $afterLastWrite = null;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/profile-prefs-stubs.php';
        // A save with the mentor switch asks whether the account is suspended.
        require_once dirname(__DIR__) . '/Stubs/permissions-suspension-stub.php';

        $GLOBALS['__bcc_prefs_user']         = self::USER_ID;
        $GLOBALS['__bcc_prefs_writes']       = [];
        $GLOBALS['__bcc_prefs_meta']         = [];
        $GLOBALS['__bcc_prefs_write_count']  = 0;
        $GLOBALS['__bcc_prefs_fail_on']      = 0;
        $GLOBALS['__bcc_prefs_logs']         = [];
        $GLOBALS['__bcc_prefs_options']      = [];
        $GLOBALS['__bcc_prefs_option_reads'] = [];
        UserMetaRepository::$unreadable      = [];
        UserMetaRepository::$rows            = [];

        self::$afterLastWrite = null;
        $mentor = new class extends MentorListingService {
            public function __construct()
            {
            }

            public function setOptIn(int $userId, bool $optIn): void
            {
                (ProfileGroupsPrefsReadsAsGateTest::$afterLastWrite ?? static fn () => null)();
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

    /** GET /me/profile-prefs `show_groups_on_profile`. */
    private function switchValue(): bool
    {
        $data = (new MyProfilePrefsEndpoint())->get(new \WP_REST_Request([]))->get_data()['data'];
        self::assertIsBool($data['show_groups_on_profile'], 'the field is always a bool');

        return $data['show_groups_on_profile'];
    }

    /**
     * Stored rows for the member, in umeta_id order. The FIRST row is also
     * what get_user_meta(…, true) answers — the read the switch used
     * before — so a divergence between the two shows up here.
     *
     * @param list<string> $values
     */
    private static function rows(array $values): void
    {
        UserMetaRepository::$rows[self::USER_ID][self::SHOW_META]     = $values;
        $GLOBALS['__bcc_prefs_meta'][self::USER_ID][self::SHOW_META] = $values[0];
    }

    // ── the stored choice ──────────────────────────────────────────────

    /** ⭐ CONTROL. An untouched setting reports ON: absent means shown. */
    public function testAnUntouchedSettingReportsOn(): void
    {
        self::assertTrue($this->switchValue());
    }

    /** ⭐ CONTROL. A stored off reports OFF, so the switch is not stuck on. */
    public function testAStoredOffReportsOff(): void
    {
        self::rows(['0']);

        self::assertFalse($this->switchValue());
    }

    public function testAStoredOnReportsOn(): void
    {
        self::rows(['1']);

        self::assertTrue($this->switchValue());
    }

    /**
     * ⚠ The switch now applies the STRICTEST row, as the gate does. The
     * first row is what the old reader saw, so this is a case where the
     * two answers differ: `['1', '0']` read as ON before and HIDES now.
     *
     * @param list<string> $rows
     */
    #[DataProvider('rowSets')]
    public function testTheSwitchFoldsRowsAsTheGateDoes(array $rows, bool $expected, string $why): void
    {
        self::rows($rows);

        self::assertSame($expected, $this->switchValue(), $why);
        self::assertSame(
            ProfileAccess::showsGroupsOnProfile(self::USER_ID, self::STRANGER),
            $this->switchValue(),
            'the switch and the gate must agree about a member who is not exempt'
        );
    }

    /** @return iterable<string, array{0: list<string>, 1: bool, 2: string}> */
    public static function rowSets(): iterable
    {
        yield 'on then off' => [['1', '0'], false, 'the old reader saw only the first row and said ON'];
        yield 'off then on' => [['0', '1'], false, 'any row that is not on hides'];
        yield 'both on'     => [['1', '1'], true, 'every row says show'];
    }

    // ── the unreadable read ────────────────────────────────────────────

    /**
     * ⭐ Each switch's own read decides: one that fails refuses the page and
     * the save, whatever the others say.
     *
     * @param non-empty-string $metaKey
     */
    #[DataProvider('switchKeys')]
    public function testOneUnreadableSwitchRefusesTheGet(string $metaKey): void
    {
        UserMetaRepository::$unreadableKeys = [$metaKey => true];

        self::assertUnreadable((new MyProfilePrefsEndpoint())->get(new \WP_REST_Request([])));
    }

    /**
     * ⭐ Before the first write, so a 503 never follows a saved change.
     *
     * @param non-empty-string $metaKey
     */
    #[DataProvider('switchKeys')]
    public function testOneUnreadableSwitchRefusesTheSaveBeforeItWrites(string $metaKey): void
    {
        UserMetaRepository::$unreadableKeys = [$metaKey => true];

        self::assertUnreadable((new MyProfilePrefsEndpoint())->patch(new \WP_REST_Request(['hide_online' => true])));
        self::assertSame([], $GLOBALS['__bcc_prefs_writes']);
    }

    /** @return iterable<string, array{0: string}> */
    public static function switchKeys(): iterable
    {
        yield 'groups'    => [self::SHOW_META];
        yield 'reviews'   => ['bcc_privacy_reviews_hidden'];
        yield 'disputes'  => ['bcc_privacy_disputes_hidden'];
        yield 'search'    => ['peepso_is_hide_profile_from_user_listing'];
        yield 'hide list' => [ProfileAccess::META_HIDDEN_HALL_IDS];
        foreach (self::sectionSwitches() as $name => [, $metaKey]) {
            yield $name => [$metaKey];
        }
    }

    private static function assertUnreadable(\WP_REST_Response $response): void
    {
        self::assertSame(503, $response->get_status());
        self::assertSame('bcc_unavailable', $response->get_data()['error']['code'] ?? null);
        self::assertSame('private, no-store', $response->headers['Cache-Control'] ?? null);
    }

    /**
     * ⭐ Everything saved, then nothing readable: still a 200, and it shows
     * the settings as they are now. The mentor opt-in is the last write.
     */
    public function testASaveThatCannotBeReadBackShowsWhatIsStored(): void
    {
        self::rows(['0']);
        $GLOBALS['__bcc_prefs_meta'][self::USER_ID]['bcc_show_blogs_on_profile'] = '0';
        self::$afterLastWrite = static function (): void {
            UserMetaRepository::$unreadable[self::USER_ID] = true;
        };

        $response = (new MyProfilePrefsEndpoint())->patch(new \WP_REST_Request([
            'hide_online'             => true,
            'hide_from_search'        => true,
            'show_blogs_on_profile'   => true,
            'show_about_on_profile'   => false,
            'show_reviews_on_profile' => false,
            'hidden_hall_ids'         => [5, 9],
            'mentor_opt_in'           => true,
        ]));

        self::assertSame(200, $response->get_status());
        $data = $response->get_data()['data'];
        self::assertSame([
            'hide_from_search'              => true,
            'show_groups_on_profile'        => false, // stored before, not sent
            'show_about_on_profile'         => false,
            'show_verifications_on_profile' => true,
            'show_operator_on_profile'      => true,
            'show_blogs_on_profile'         => true,
            'show_reviews_on_profile'       => false,
            'show_disputes_on_profile'      => true,
            'hidden_hall_ids'               => [5, 9],
        ], array_filter(
            $data,
            static fn (string $k): bool => $k === 'hide_from_search' || $k === 'hidden_hall_ids' || str_starts_with($k, 'show_'),
            ARRAY_FILTER_USE_KEY
        ));
        self::assertTrue($data['hide_online']);
    }

    /**
     * Three reads serve every switch and the hide list. The fourth is the
     * default post audience, which comes from the reader the post writers use.
     */
    public function testThePageTakesThreeReadsAndOneForTheDefaultAudience(): void
    {
        UserMetaRepository::$memoize = true;

        (new MyProfilePrefsEndpoint())->get(new \WP_REST_Request([]));

        $reads = array_column(UserMetaRepository::$reads, 'keys');
        self::assertCount(4, $reads);
        self::assertContains('bcc_privacy_reviews_hidden', $reads[0]);
        self::assertContains(self::SHOW_META, $reads[1]);
        self::assertSame([ProfileAccess::META_HIDDEN_HALL_IDS], $reads[2]);
        self::assertSame([DefaultPostAudience::META_KEY], $reads[3]);
    }

    /** The ungated reader says null, which is what the endpoint folds. */
    public function testTheUnderlyingReaderSaysNullRatherThanGuessing(): void
    {
        UserMetaRepository::$unreadable[self::USER_ID] = true;

        self::assertNull(ProfileAccess::showsGroupsOnProfileOrUnknown(self::USER_ID));
    }

    // ── the round trip ─────────────────────────────────────────────────

    /**
     * ⚠ A PATCH echo and a fresh GET must agree, or a client that writes
     * and re-reads sees the switch flip under it. The write path is
     * unchanged by F-270; this pins that the NEW reader still agrees with
     * it, which a reader with a different default would not.
     */
    public function testAPatchAndASubsequentGetAgree(): void
    {
        $off = (new MyProfilePrefsEndpoint())->patch(new \WP_REST_Request(['show_groups_on_profile' => false]))
            ->get_data()['data'];
        self::assertFalse($off['show_groups_on_profile'], 'the PATCH echo');
        self::assertFalse($this->switchValue(), 'and the GET that follows it');

        $on = (new MyProfilePrefsEndpoint())->patch(new \WP_REST_Request(['show_groups_on_profile' => true]))
            ->get_data()['data'];
        self::assertTrue($on['show_groups_on_profile'], 'the PATCH echo');
        self::assertTrue($this->switchValue(), 'and the GET that follows it');
    }

    /**
     * ⭐ CONTROL: with the read WORKING and nothing stored, each switch
     * reports ON.
     *
     * @param non-empty-string $field
     * @param non-empty-string $metaKey
     */
    #[DataProvider('sectionSwitches')]
    public function testASectionSwitchReportsOnWhenUntouched(string $field, string $metaKey): void
    {
        unset($metaKey);

        $data = (new MyProfilePrefsEndpoint())->get(new \WP_REST_Request([]))->get_data();
        self::assertTrue($data['data'][$field], "{$field} must report ON when absent");
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function sectionSwitches(): iterable
    {
        yield 'about'         => ['show_about_on_profile', 'bcc_show_about_on_profile'];
        yield 'verifications' => ['show_verifications_on_profile', 'bcc_show_verifications_on_profile'];
        yield 'operator'      => ['show_operator_on_profile', 'bcc_show_operator_on_profile'];
        yield 'blogs'         => ['show_blogs_on_profile', 'bcc_show_blogs_on_profile'];
    }
}
