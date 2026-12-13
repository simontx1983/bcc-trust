<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Core\Repositories\PostMetaRepository;
use BCC\Trust\Onchain\Services\PageClaimRolePolicy as Policy;
use BCC\Trust\Onchain\Services\PageTeamSettings;
use PHPUnit\Framework\TestCase;

/**
 * A page's team settings are read FAIL-CLOSED, because the defaults grant
 * things: nothing stored is [] (the defaults), an untrusted read or a
 * value that is not a grid is NULL (nothing granted), and several rows fold
 * strictest-wins. Core's post-meta read is the unit-suite double.
 */
final class PageTeamSettingsTest extends TestCase
{
    private const PAGE = 4401;

    protected function setUp(): void
    {
        parent::setUp();
        PostMetaRepository::reset();
    }

    protected function tearDown(): void
    {
        PostMetaRepository::reset();
        parent::tearDown();
    }

    /** @param list<string> $values */
    private static function stored(array $values): void
    {
        PostMetaRepository::$answers[self::PAGE] = [PageTeamSettings::META_KEY => $values];
    }

    public function testNothingStoredIsTheDefaults(): void
    {
        self::stored([]);

        self::assertSame([], PageTeamSettings::read(self::PAGE));
        self::assertTrue(Policy::may('representative', Policy::POWER_REPLY_REVIEWS, PageTeamSettings::read(self::PAGE), false), 'control: [] means the defaults');
    }

    public function testAReadThatCannotBeTrustedGrantsNothing(): void
    {
        PostMetaRepository::$failAll = true;
        self::assertNull(PageTeamSettings::read(self::PAGE));

        PostMetaRepository::reset();
        PostMetaRepository::$answers[self::PAGE] = null;
        self::assertNull(PageTeamSettings::read(self::PAGE));
        self::assertFalse(Policy::may('representative', Policy::POWER_REPLY_REVIEWS, PageTeamSettings::read(self::PAGE), true));
    }

    public function testAValueThatIsNotAGridGrantsNothing(): void
    {
        foreach (['{not json', '"text"', '{"roles": "all"}', '{"grid": {}}', '[]'] as $raw) {
            self::stored([$raw]);
            self::assertNull(PageTeamSettings::read(self::PAGE), $raw);
        }
    }

    public function testAStoredGridOverridesOnlyDelegablePowersHoldingABoolean(): void
    {
        self::stored([(string) json_encode(['roles' => [
            'representative' => ['reply_reviews' => false, 'edit_links' => true, 'change_permissions' => true, 'post_feed' => 'yes'],
            'owner'          => ['reply_reviews' => true],
        ]])]);

        $grid = PageTeamSettings::read(self::PAGE);

        self::assertNotNull($grid);
        self::assertFalse($grid['representative']['reply_reviews']);
        self::assertTrue($grid['representative']['edit_links']);
        self::assertFalse($grid['representative']['post_feed'], 'a non-boolean keeps the default');
        self::assertArrayNotHasKey('change_permissions', $grid['representative'], 'a locked power is never data');
        self::assertSame(Policy::DEFAULTS['administrator'], $grid['administrator'], 'a role not stored keeps its defaults');
    }

    public function testSeveralRowsFoldStrictestWins(): void
    {
        self::stored([
            (string) json_encode(['roles' => ['administrator' => ['edit_links' => false], 'representative' => ['edit_links' => true]]]),
            (string) json_encode(['roles' => ['administrator' => ['edit_links' => true], 'representative' => ['edit_links' => true, 'reply_reviews' => false]]]),
        ]);

        $grid = PageTeamSettings::read(self::PAGE);

        self::assertNotNull($grid);
        self::assertFalse($grid['administrator']['edit_links'], 'granted only where every row grants it');
        self::assertTrue($grid['representative']['edit_links']);
        self::assertFalse($grid['representative']['reply_reviews']);
    }

    public function testOneUnreadableRowAmongSeveralGrantsNothing(): void
    {
        self::stored([(string) json_encode(['roles' => []]), '{broken']);

        self::assertNull(PageTeamSettings::read(self::PAGE));
    }

    public function testNoPageIsNotReadAndGrantsNothing(): void
    {
        self::assertNull(PageTeamSettings::read(0));
        self::assertSame([], PostMetaRepository::$calls);
    }

    public function testTheBatchUsesTheSameStrictestFoldAndConfirmedAbsenceAsSingleReads(): void
    {
        self::stored([
            json_encode(['roles' => ['representative' => ['reply_reviews' => true]]], JSON_THROW_ON_ERROR),
            json_encode(['roles' => ['representative' => ['reply_reviews' => false]]], JSON_THROW_ON_ERROR),
        ]);
        PostMetaRepository::$answers[self::PAGE + 1] = [PageTeamSettings::META_KEY => []];
        PostMetaRepository::$answers[self::PAGE + 2] = [PageTeamSettings::META_KEY => ['{broken']];
        $batch = PageTeamSettings::readMany([self::PAGE, self::PAGE + 1, self::PAGE + 2]);
        self::assertNotNull($batch);
        self::assertSame(PageTeamSettings::read(self::PAGE), $batch[self::PAGE]);
        self::assertFalse($batch[self::PAGE]['representative']['reply_reviews']);
        self::assertSame([], $batch[self::PAGE + 1]);
        self::assertNull($batch[self::PAGE + 2]);
    }

    public function testAnUnavailableOrOutOfBoundBatchCannotSupplyDefaultGrants(): void
    {
        PostMetaRepository::$failAll = true;
        self::assertNull(PageTeamSettings::readMany([self::PAGE]));
        PostMetaRepository::reset();
        self::assertNull(PageTeamSettings::readMany([0]));
        self::assertNull(PageTeamSettings::readMany(range(1, 101)));
        self::assertSame([], PostMetaRepository::$calls);
    }
}
