<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\REST\UsersEndpoint;
use BCC\Trust\Core\Services\MemberProfileComposer;
use BCC\Trust\Core\Support\ProfileSectionVisibility;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * F-612 END TO END: the verified-wallet count answers to the member's
 * VERIFICATIONS switch everywhere `GET /bcc/v1/users/{handle}` emits it.
 *
 * ⚠⚠ WHY THIS FILE EXISTS, and it is a gap I reported about my own work.
 * `WalletCountFollowsVerificationsTest` (unit) proves two things separately:
 * that `buildIdentityMeta()` omits the row for a zero count, and that
 * `compose()`'s SOURCE resolves the switch and passes the gated value. It
 * cannot prove the gate is reached at RUNTIME — `compose()` has a dozen
 * collaborators behind `getUser()`, so the unit file reads source text
 * instead, and said so. That is the same gap shape as F-323: a rule with
 * unit coverage, its wiring with a static check, and no test driving the
 * route over real rows.
 *
 * This drives the REAL route: `UsersEndpoint::getUser()` calls
 * `Plugin::instance()->memberProfileComposer()->compose()` (`:25`), the
 * switch is read from a REAL `wp_usermeta` row through the real
 * `ProfileSectionVisibility` / `ProfileAccess` / `UserMetaRepository` chain,
 * and the count is a REAL `wallet_links` row with a non-null `verified_at`.
 * Only the user lookup is stubbed, as the neighbouring profile suites do.
 *
 * ⭐ THE ASSERTION THAT MATTERS is not "the row is absent" on its own: it is
 * that `verifications.wallets_verified` and the `identity_meta` "Wallets" row
 * AGREE INSIDE ONE PAYLOAD. A response that reported `0` in one block while
 * printing the count in the other would contradict itself, and that
 * difference is itself a signal — it is what makes a HIDDEN section
 * distinguishable from an empty one. Two blocks, one switch, one response:
 * that is the property, and only an end-to-end read can see it.
 *
 * ⛔ THE FAILED-READ CASES ARE HERE, and my first version wrongly left them
 * out. I claimed fault injection would mean changing
 * `profile-groups-integration-stubs.php`, which several profile suites load.
 * That was wrong: `tests/Integration/MysqliWpdb.php` — the SHARED wpdb every
 * integration suite already runs on — carries `failQueriesMatching`,
 * `failSilentlyMatching`, `injectedFailures` and `clearFaultInjection`, and
 * `SecretPagesOnMemberCardsIntegrationTest` uses them beside the very same
 * profile stub. I had grepped for the property, seen only `Integration/*.php`
 * test files in a truncated result, and concluded "per-suite doubles" without
 * looking for a shared wpdb in that same directory. Caught in review.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(MemberProfileComposer::class)]
#[CoversClass(UsersEndpoint::class)]
#[CoversClass(ProfileSectionVisibility::class)]
final class WalletCountFollowsVerificationsIntegrationTest extends TestCase
{
    private const OWNER    = 961201;
    private const STRANGER = 961202;
    private const ADMIN    = 961203;

    private const HANDLE = 'f612owner';

    /** The `bcc_show_*` flag for the VERIFICATIONS section. ABSENT MEANS ON. */
    private const SHOW_KEY = 'bcc_show_verifications_on_profile';

    /** One verified wallet, so the row the switch governs has something to say. */
    private const WALLET_POST = 961301;

    /**
     * The batched user-meta read the switch is resolved through
     * (`ReadsMetaRows::readMetaRows`, via `UserMetaRepository::valuesOrUnknown`).
     *
     * ⚠ Deliberately matched on the COLUMN LIST, not the table: that triple
     * is unique to this read, while a `usermeta` pattern would also catch
     * WordPress's own reads and make the fault broader than the case claims.
     */
    private const META_READ = '/SELECT user_id, meta_key, meta_value\s+FROM/i';

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/profile-groups-integration-stubs.php';

        $GLOBALS['__bcc_pg'] = ['viewer' => 0, 'users' => [], 'meta' => []];
        foreach ([self::OWNER => 'owner', self::STRANGER => 'stranger', self::ADMIN => 'admin'] as $id => $name) {
            $handle = $name === 'owner' ? self::HANDLE : 'f612' . $name;
            $GLOBALS['__bcc_pg']['users'][$id] = [
                'login'  => 'f612_' . $name,
                'handle' => $handle,
                'name'   => 'F612 ' . $name,
            ];
            $GLOBALS['__bcc_pg']['meta'][$id] = ['bcc_handle' => $handle];
        }
        $GLOBALS['__bcc_test_caps'] = [];

        // ⚠ Without this, bcc-core resolves its NULL trust-read service, which
        // fails closed and reports every profile owner as suspended — so every
        // non-owner read 403s as `profile_private` before the section rule
        // runs, and all three viewer cases below would "pass" for the wrong
        // reason. Copied from the sibling profile suites, which hit it first.
        $locatorCache = new \ReflectionProperty(\BCC\Core\ServiceLocator::class, 'cache');
        $resolved     = (array) $locatorCache->getValue();
        $resolved['bcc.resolve.trust_read_service'] = \BCC\Trust\Core\Plugin::instance()->trustReadService();
        $locatorCache->setValue(null, $resolved);

        $this->purge();
        $this->seedVerifiedWallet();
    }

    protected function tearDown(): void
    {
        // ⚠ Faults first: a fault left armed would make `purge()` fail
        // silently and leak this suite's rows into whatever runs next.
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
        parent::tearDown();
    }

    private function purge(): void
    {
        global $wpdb;
        $wallets = WalletRepository::table();

        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->usermeta} WHERE user_id BETWEEN %d AND %d",
            self::OWNER,
            self::ADMIN
        ));
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wallets} WHERE user_id BETWEEN %d AND %d",
            self::OWNER,
            self::ADMIN
        ));
    }

    /**
     * ⭐ Non-vacuity on the FIXTURE. An insert that silently failed would read
     * as "this member has no verified wallet", every assertion below would
     * see no Wallets row, and the suite would pass while proving nothing.
     */
    private function seedVerifiedWallet(): void
    {
        global $wpdb;

        $wpdb->insert(WalletRepository::table(), [
            'user_id'        => self::OWNER,
            'post_id'        => self::WALLET_POST,
            'wallet_address' => 'cosmos1f612ownertestwalletaddress0000000',
            'chain_id'       => 1,
            'verified_at'    => '2026-01-02 03:04:05',
        ]);

        self::assertSame(
            1,
            WalletRepository::getVerifiedCountsForUsers([self::OWNER])[self::OWNER] ?? 0,
            'fixture: the owner must have exactly one VERIFIED wallet, or every case below is vacuous'
        );
    }

    /** Write (or clear) the member's VERIFICATIONS switch in the real table. */
    private function setVerificationsShown(?bool $shown): void
    {
        global $wpdb;

        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s",
            self::OWNER,
            self::SHOW_KEY
        ));

        if ($shown !== null) {
            $wpdb->insert($wpdb->usermeta, [
                'user_id'    => self::OWNER,
                'meta_key'   => self::SHOW_KEY,
                'meta_value' => $shown ? '1' : '0',
            ]);

            self::assertSame(
                $shown ? '1' : '0',
                (string) $wpdb->get_var($wpdb->prepare(
                    "SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s",
                    self::OWNER,
                    self::SHOW_KEY
                )),
                'fixture: the switch must really be stored in wp_usermeta'
            );
        }

        // ⚠⚠ DROP THE MEMO, or a second read in the same process answers from
        // the first. `UserMetaRepository` memoizes per (user, key) and clears
        // that memo from the `added_user_meta` / `updated_user_meta` /
        // `deleted_user_meta` hooks only (UserMetaRepository.php:305) — and
        // the raw `$wpdb` writes above fire NONE of them. Without this,
        // changing the switch mid-test changes nothing the gate can see, and
        // a case that reads twice compares an answer with itself.
        //
        // ⭐ This bit me: the indistinguishability case below passed by
        // comparing HIDDEN with HIDDEN. Caught in review, not by me, in the
        // same file where I wrote three other anti-vacuity guards.
        UserMetaRepository::forget(self::OWNER);
    }

    private function actAs(int $viewer, bool $admin = false): void
    {
        $GLOBALS['__bcc_pg']['viewer'] = $viewer;
        $GLOBALS['__bcc_test_caps']    = $admin ? ['manage_options'] : [];
    }

    /** The profile payload for the owner's handle, as the route returns it. */
    private function profile(): array
    {
        $response = (new UsersEndpoint())->getUser(new \WP_REST_Request(['handle' => self::HANDLE]));
        self::assertSame(200, $response->get_status(), (string) json_encode($response->get_data()));

        $data    = $response->get_data();
        $payload = $data['data'] ?? $data;
        self::assertIsArray($payload, (string) json_encode($data));

        return $payload;
    }

    /** The "Wallets" value in `identity_meta`, or null when the row is absent. */
    private static function walletsRow(array $payload): ?string
    {
        $strip = $payload['identity_meta'] ?? [];
        self::assertIsArray($strip, 'identity_meta must be present on the profile payload');

        foreach ($strip as $item) {
            if (is_array($item) && ($item['label'] ?? null) === 'Wallets') {
                return (string) ($item['value'] ?? '');
            }
        }

        return null;
    }

    private static function walletsVerified(array $payload): int
    {
        return (int) ($payload['verifications']['wallets_verified'] ?? -1);
    }

    // ──────────────────────────────────────────────────────────────────

    /**
     * ⭐⭐ THE CASE F-612 IS ABOUT, and the one the unit file cannot reach:
     * the two blocks must AGREE inside the payload the route actually
     * returned.
     */
    public function testAStrangerGetsNeitherTheCountNorTheRowWhenTheSectionIsHidden(): void
    {
        $this->setVerificationsShown(false);
        $this->actAs(self::STRANGER);

        $payload = $this->profile();

        self::assertNull(
            self::walletsRow($payload),
            'the identity strip must omit the Wallets row for a viewer the section is hidden from'
        );
        self::assertSame(
            0,
            self::walletsVerified($payload),
            'verifications.wallets_verified must report 0 to the same viewer'
        );
    }

    /**
     * ⚠ ANTI-VACUITY, and the control that matters most here. Without it,
     * "never emit the Wallets row" passes every other case in this file —
     * and the row exists precisely so a visitor can see a member's verified
     * wallets.
     */
    public function testAStrangerGetsBothWhenTheSectionIsShown(): void
    {
        $this->setVerificationsShown(null); // absent means ON
        $this->actAs(self::STRANGER);

        $payload = $this->profile();

        self::assertSame('1 linked', self::walletsRow($payload));
        self::assertSame(1, self::walletsVerified($payload));
    }

    /** The owner always sees their own section, switch or no switch. */
    public function testTheOwnerStillSeesTheirOwnRow(): void
    {
        $this->setVerificationsShown(false);
        $this->actAs(self::OWNER);

        $payload = $this->profile();

        self::assertSame('1 linked', self::walletsRow($payload));
        self::assertSame(1, self::walletsVerified($payload));
    }

    /**
     * The §F-02 exemption, inherited from the F-341 gate rather than
     * re-implemented — so an admin's view cannot differ between surfaces.
     */
    public function testAnExemptAdminStillSeesTheRow(): void
    {
        $this->setVerificationsShown(false);
        $this->actAs(self::ADMIN, true);

        $payload = $this->profile();

        self::assertSame('1 linked', self::walletsRow($payload));
        self::assertSame(1, self::walletsVerified($payload));
    }

    /**
     * ⛔ AN UNREADABLE SWITCH WITHHOLDS THE COUNT (F-610's rule, reached
     * through this route).
     *
     * `failQueriesMatching` sets `last_error`; `failSilentlyMatching` returns
     * false with none and leaves the previous query's rows in `last_result` —
     * the nastier shape, because a reader that trusts `last_error` sees
     * success. `valuesOrUnknown()` checks `query()`'s own return, so both
     * resolve to "cannot answer", and `hides()` answers HIDDEN.
     *
     * ⚠ The assertion is "the count is never PUBLISHED", not a fixed status.
     * The fault hits every `wp_usermeta` read in the request, not only this
     * key, so a fail-closed stack may legitimately refuse the whole response
     * instead of serving a gated one. Both outcomes satisfy the privacy rule;
     * pinning 200 would make a correct refusal look like a regression. The
     * run's actual choice is reported in the failure message.
     *
     * @param 'failQueriesMatching'|'failSilentlyMatching' $mode
     */
    #[DataProvider('faultModes')]
    public function testAnUnreadableSwitchNeverPublishesTheCountToAStranger(string $mode): void
    {
        $this->setVerificationsShown(true);   // shown, so only the fault can hide it
        $this->actAs(self::STRANGER);

        $GLOBALS['wpdb']->{$mode} = self::META_READ;

        $response = (new UsersEndpoint())->getUser(new \WP_REST_Request(['handle' => self::HANDLE]));
        $status   = $response->get_status();

        if ($status === 200) {
            $data    = $response->get_data();
            $payload = $data['data'] ?? $data;
            self::assertNull(
                self::walletsRow((array) $payload),
                'an unreadable switch must not publish the Wallets row'
            );
            self::assertSame(
                0,
                self::walletsVerified((array) $payload),
                'an unreadable switch must report wallets_verified as 0'
            );
        } else {
            self::assertGreaterThanOrEqual(
                400,
                $status,
                'a non-200 must be a refusal, not a redirect: ' . (string) json_encode($response->get_data())
            );
        }

        // ⭐ NON-VACUITY: without this the case passes when the regex matches
        // nothing at all, which is how a fault-injection test quietly stops
        // testing the fault.
        self::assertGreaterThan(
            0,
            $GLOBALS['wpdb']->injectedFailures + $GLOBALS['wpdb']->silentFailures,
            'the fault never hit a usermeta read, so this case proved nothing'
        );
    }

    /** @return iterable<string, array{string}> */
    public static function faultModes(): iterable
    {
        yield 'a failed read'        => ['failQueriesMatching'];
        yield 'a SILENT failed read' => ['failSilentlyMatching'];
    }

    /**
     * ⚠ THE CONTROL for the two above. The owner is answered BEFORE the
     * switch is read at all (`hides()` returns false on `$viewerId ===
     * $ownerId`), so a fault on the meta read must not cost them their own
     * row. Without this, "withhold whenever anything fails" would satisfy
     * both fault cases while breaking every owner's profile during a blip.
     */
    public function testAFaultedReadDoesNotCostTheOwnerTheirOwnRow(): void
    {
        $this->setVerificationsShown(true);
        $this->actAs(self::OWNER);

        $GLOBALS['wpdb']->failQueriesMatching = self::META_READ;

        $payload = $this->profile();

        self::assertSame('1 linked', self::walletsRow($payload));
        self::assertSame(1, self::walletsVerified($payload));
    }

    /**
     * ⭐ The privacy property, stated as indistinguishability rather than as
     * absence: a gated viewer receives the SAME strip a member with no
     * verified wallet sends. No marker, no "0 linked", nothing that
     * separates "hidden" from "none".
     */
    public function testAGatedViewerSeesWhatAMemberWithNoVerifiedWalletSends(): void
    {
        $this->setVerificationsShown(false);
        $this->actAs(self::STRANGER);
        $gated = $this->profile()['identity_meta'];

        // Same member, same viewer, switch ON, but the wallet unverified.
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . WalletRepository::table() . ' SET verified_at = NULL WHERE user_id = %d',
            self::OWNER
        ));
        self::assertSame(
            0,
            WalletRepository::getVerifiedCountsForUsers([self::OWNER])[self::OWNER] ?? 0,
            'fixture: the wallet must now be unverified, or this comparison is vacuous'
        );
        $this->setVerificationsShown(null);
        $this->actAs(self::STRANGER);

        // ⭐⭐ THE DISCRIMINATING ASSERTION, and the one whose absence made
        // this case a tautology. The baseline must be a SHOWN section with no
        // verified wallet — not the same hidden section read twice. If the
        // switch did not really flip for this viewer, the two strips below
        // are identical for the wrong reason and prove nothing.
        self::assertFalse(
            ProfileSectionVisibility::hides(
                ProfileSectionVisibility::SECTION_VERIFICATIONS,
                self::OWNER,
                self::STRANGER
            ),
            'the baseline must be a SHOWN section; a stale memo here makes the comparison vacuous'
        );

        $noWallet = $this->profile()['identity_meta'];

        self::assertSame(
            $noWallet,
            $gated,
            'a gated viewer must receive byte-for-byte what a member with no verified wallet sends'
        );
    }
}
