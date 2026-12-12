<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorGroupRepository as Repository;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Canonical group/minimum SQL parity; disposable CI databases only. */
#[Group('integration')]
#[Group('mariadb')]
final class DelegatorCommunityStrictReadIntegrationTest extends TestCase
{
    private const FIRST = 1308101;
    private const SECOND = 1308102;
    private const VALIDATOR = 1308201;

    protected function setUp(): void { $this->purge(); }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $this->purge();
    }

    public function testStrictGroupSelectionKeepsPublishedPredicateAndExistingMinimumIdRule(): void
    {
        global $wpdb;
        $this->group(self::FIRST, 'publish');
        $this->group(self::SECOND, 'draft');
        self::assertSame([self::VALIDATOR => self::FIRST], Repository::findGroupIdsForValidatorsStrict([self::VALIDATOR]));
        self::assertSame(Repository::findGroupIdsForValidators([self::VALIDATOR]), Repository::findGroupIdsForValidatorsStrict([self::VALIDATOR]));
        self::assertNotFalse($wpdb->update($wpdb->posts, ['post_status' => 'publish'], ['ID' => self::SECOND]));
        self::assertSame([self::VALIDATOR => self::FIRST], Repository::findGroupIdsForValidatorsStrict([self::VALIDATOR]));
        self::assertSame([], Repository::findGroupIdsForValidatorsStrict([self::VALIDATOR + 1]));
    }

    public function testStrictGroupReadFailureNeverBecomesNoCommunity(): void
    {
        global $wpdb;
        $this->group(self::FIRST, 'publish');
        $wpdb->failSilentlyMatching = '/MIN\(pm_validator.post_id\)/';
        try { Repository::findGroupIdsForValidatorsStrict([self::VALIDATOR]); self::fail('Unknown group facts cannot permit a second creation.'); }
        catch (RepositoryReadFailure) { self::assertSame(1, $wpdb->silentFailures); }
    }

    public function testStoredMinimumFormsRoundTripWithoutANewCapOrFormatRestriction(): void
    {
        global $wpdb;
        foreach ([[' 1.50 ', '1.50'], ['1e2', '1e2'], ['1e309', '1e309'], ['10000000000', '10000000000']] as [$raw, $normalized]) {
            $wpdb->delete($wpdb->postmeta, ['post_id' => self::FIRST, 'meta_key' => Repository::META_MIN_STAKE]);
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => self::FIRST, 'meta_key' => Repository::META_MIN_STAKE, 'meta_value' => $raw]));
            self::assertSame([$raw], Repository::readMinStakeValuesStrict(self::FIRST));
            self::assertSame($normalized, Repository::readMinStake(self::FIRST));
            self::assertSame($normalized, Repository::normalizeStoredMinStake($raw));
        }
    }

    public function testMalformedAndUnreadableMinimumNeverSelectTheAbsentDefault(): void
    {
        global $wpdb;
        self::assertSame([], Repository::readMinStakeValuesStrict(self::FIRST));
        self::assertSame('1', Repository::readMinStake(self::FIRST));
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => self::FIRST, 'meta_key' => Repository::META_MIN_STAKE, 'meta_value' => 'bad']));
        try { Repository::readMinStakeValuesStrict(self::FIRST); self::fail('Malformed is not absent.'); }
        catch (RepositoryReadFailure) { self::assertSame('1', Repository::readMinStake(self::FIRST), 'Legacy display fallback is unchanged.'); }
        $wpdb->failSilentlyMatching = '/SELECT post_id, meta_key, meta_value/';
        try { Repository::readMinStakeValuesStrict(self::FIRST); self::fail('Unknown is not absent.'); }
        catch (RepositoryReadFailure) { self::assertSame(1, $wpdb->silentFailures); }
    }

    private function group(int $id, string $status): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->posts, ['ID' => $id, 'post_author' => 1308301, 'post_type' => 'peepso-group', 'post_status' => $status]));
        foreach ([Repository::META_KIND => Repository::KIND_DELEGATORS, Repository::META_VALIDATOR_ID => (string) self::VALIDATOR] as $key => $value) {
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $id, 'meta_key' => $key, 'meta_value' => $value]));
        }
    }

    private function purge(): void
    {
        global $wpdb;
        foreach ([self::FIRST, self::SECOND] as $id) {
            $wpdb->delete($wpdb->postmeta, ['post_id' => $id]);
            $wpdb->delete($wpdb->posts, ['ID' => $id]);
        }
    }
}
