<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\Support\PrivacySettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * `bcc_privacy_settings_changed` fires for the keys that MOVED.
 *
 * ## Why the distinction matters
 *
 * The action used to carry every key a save TOUCHED
 * (`array_intersect(array_keys($partial), ALL_KEYS)`), and a settings form
 * resends every value — so it fired on every save. Its comment said "only
 * the keys this call actually wrote", which reads as change-detection and
 * was not: a comment describing a guarantee the code does not give is
 * worse than no comment, because the next listener is written against it.
 *
 * There is exactly one listener today, `FeedRankingService` on
 * `real_name_hidden`, and it dropped a cache entry for nothing on every
 * save. Firing only on a real change makes it strictly more accurate.
 *
 * ⚠ The fail direction is asymmetric, which is why the unknown case has
 * its own test: an unknown before-read reports EVERY touched key. A
 * listener acting on a change that did not happen does redundant work; one
 * that misses a change that did happen is stale until something else
 * moves.
 */
#[Group('unit')]
#[CoversClass(PrivacySettings::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PrivacyChangeFiresOnlyOnChangeTest extends TestCase
{
    private const USER = 9300;

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__) . '/Stubs/privacy-change-stubs.php';

        $GLOBALS['__bcc_pcs'] = ['meta' => [], 'fired' => []];

        UserMetaRepository::$memoize   = false;
        UserMetaRepository::$unreadable = [];
    }

    protected function tearDown(): void
    {
        UserMetaRepository::$unreadable = [];
        unset($GLOBALS['__bcc_pcs']);
        parent::tearDown();
    }

    /**
     * ⭐ A RESEND OF IDENTICAL VALUES FIRES NOTHING.
     *
     * This is the case the old payload got wrong, and the one a settings
     * form produces on every save.
     */
    public function testAResendOfIdenticalValuesFiresNothing(): void
    {
        $this->given(['bcc_privacy_real_name_hidden' => '1', 'bcc_privacy_watching_hidden' => '0']);

        PrivacySettings::writePartial(self::USER, [
            'real_name_hidden' => true,
            'watching_hidden'  => false,
        ]);

        self::assertSame([], $this->fired(), 'a resend of the same values fired the action');
    }

    /** ⭐ A real change fires with EXACTLY the keys that moved. */
    public function testARealChangeFiresWithExactlyTheMovedKeys(): void
    {
        $this->given(['bcc_privacy_real_name_hidden' => '0', 'bcc_privacy_watching_hidden' => '0']);

        PrivacySettings::writePartial(self::USER, [
            'real_name_hidden' => true,   // moved
            'watching_hidden'  => false,  // unchanged
        ]);

        self::assertSame([['real_name_hidden']], $this->fired());
    }

    /**
     * ⭐ AN UNKNOWN BEFORE-READ FIRES EVERY TOUCHED KEY.
     *
     * Not a nicety: a read that cannot be trusted means we do not know
     * whether the listing is stale, and serving a stale one is the only
     * outcome here that is wrong rather than merely wasteful.
     */
    public function testAnUnknownBeforeReadFiresEveryTouchedKey(): void
    {
        $this->given(['bcc_privacy_real_name_hidden' => '1']);
        UserMetaRepository::$unreadable[self::USER] = true;

        PrivacySettings::writePartial(self::USER, [
            'real_name_hidden' => true,   // identical, and fires anyway
            'watching_hidden'  => true,
        ]);

        self::assertSame([['real_name_hidden', 'watching_hidden']], $this->fired());
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** @param array<string, string> $meta */
    private function given(array $meta): void
    {
        $GLOBALS['__bcc_pcs']['meta'][self::USER] = $meta;
    }

    /** @return list<list<string>> every fire's key list, in order */
    private function fired(): array
    {
        /** @var list<list<string>> $f */
        $f = $GLOBALS['__bcc_pcs']['fired'] ?? [];

        return $f;
    }

}
