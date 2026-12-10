<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Core\Repositories\PostMetaRepository;
use BCC\Trust\Onchain\Repositories\GatedGroupRepository;
use BCC\Trust\Onchain\Repositories\ValidatorGroupRepository;
use BCC\Trust\Onchain\ValueObjects\GatedGroupConfig;
use BCC\Trust\Onchain\ValueObjects\ValidatorGatedGroupConfig;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * F-487: a gated group's config is built from ONE probed read of its meta
 * (bcc-core's PostMetaRepository, never get_post_meta()), and "not gated"
 * is told from "could not read":
 *
 *   - getGateConfig() keeps its shape (null for both), because every caller
 *     of it treats null as "no gate to apply", which grants nothing;
 *   - isHoldersGroupOrUnknown() / isDelegatorCommunityOrUnknown() are the
 *     tri-state the eviction hook records its rejoin block from (null =
 *     unknown, which it treats as gated);
 *   - findManyByGroupIds() answers [] on an untrusted read (nothing granted)
 *     and findManyByGroupIdsOrUnknown() answers null, in one read per chunk.
 *
 * Over the PostMetaRepository double (tests/Stubs/core-post-meta-double.php).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class GateConfigReadTest extends TestCase
{
    private const HOLDERS    = 501;
    private const DELEGATORS = 502;
    private const PLAIN      = 503;

    protected function setUp(): void
    {
        PostMetaRepository::reset();
        PostMetaRepository::$answers[self::HOLDERS] = [
            GatedGroupRepository::META_KIND       => ['holders'],
            GatedGroupRepository::META_CHAIN_ID   => ['1'],
            GatedGroupRepository::META_CONTRACT   => ['0xAbC'],
            GatedGroupRepository::META_MIN_BAL    => ['0'],
            GatedGroupRepository::META_COLLECTION => ['77'],
        ];
        PostMetaRepository::$answers[self::DELEGATORS] = [
            ValidatorGroupRepository::META_KIND         => ['delegators'],
            ValidatorGroupRepository::META_CHAIN_ID     => ['3'],
            ValidatorGroupRepository::META_VALIDATOR_ID => ['9'],
            ValidatorGroupRepository::META_OPERATOR     => ['CosmosValoper1ABC'],
            ValidatorGroupRepository::META_MIN_STAKE    => ['2.5'],
        ];
        PostMetaRepository::$answers[self::PLAIN] = [];
    }

    // ── the config, from one read ───────────────────────────────────────

    public function testAHoldersGroupConfigComesFromOneReadOfItsFiveKeys(): void
    {
        $cfg = GatedGroupRepository::getGateConfig(self::HOLDERS);

        self::assertInstanceOf(GatedGroupConfig::class, $cfg);
        self::assertSame([self::HOLDERS, 1, '0xAbC', 1, 77], [$cfg->groupId, $cfg->chainId, $cfg->contractAddress, $cfg->minBalance, $cfg->collectionId]);
        self::assertCount(1, PostMetaRepository::$calls, 'one read, not one per key');
        self::assertSame([self::HOLDERS], PostMetaRepository::$calls[0]['ids']);
        self::assertCount(5, PostMetaRepository::$calls[0]['keys']);
    }

    public function testADelegatorCommunityConfigComesFromOneReadAndLowercasesTheOperator(): void
    {
        $cfg = ValidatorGroupRepository::getGateConfig(self::DELEGATORS);

        self::assertInstanceOf(ValidatorGatedGroupConfig::class, $cfg);
        self::assertSame([self::DELEGATORS, 3, 9, 'cosmosvaloper1abc', 2.5], [$cfg->groupId, $cfg->chainId, $cfg->validatorId, $cfg->operatorAddress, $cfg->minStake]);
        self::assertCount(1, PostMetaRepository::$calls);
    }

    public function testAPlainGroupHasNoConfigOnEitherSide(): void
    {
        self::assertNull(GatedGroupRepository::getGateConfig(self::PLAIN));
        self::assertNull(ValidatorGroupRepository::getGateConfig(self::PLAIN));
    }

    public function testAnIncompleteConfigIsNoConfig(): void
    {
        PostMetaRepository::$answers[self::HOLDERS][GatedGroupRepository::META_CONTRACT] = [''];
        PostMetaRepository::$answers[self::DELEGATORS][ValidatorGroupRepository::META_VALIDATOR_ID] = ['0'];

        self::assertNull(GatedGroupRepository::getGateConfig(self::HOLDERS));
        self::assertNull(ValidatorGroupRepository::getGateConfig(self::DELEGATORS));
    }

    public function testTheFirstRowOfADuplicatedKeyCountsAsBefore(): void
    {
        PostMetaRepository::$answers[self::HOLDERS][GatedGroupRepository::META_MIN_BAL] = ['3', '9'];

        $cfg = GatedGroupRepository::getGateConfig(self::HOLDERS);

        self::assertNotNull($cfg);
        self::assertSame(3, $cfg->minBalance, 'lowest meta_id first, what get_post_meta(..., true) answered');
    }

    // ── unknown ─────────────────────────────────────────────────────────

    public function testAnUntrustedReadIsNoConfigNeverAnInventedOne(): void
    {
        PostMetaRepository::$failAll = true;

        self::assertNull(GatedGroupRepository::getGateConfig(self::HOLDERS));
        self::assertNull(ValidatorGroupRepository::getGateConfig(self::DELEGATORS));
        self::assertSame([], GatedGroupRepository::findManyByGroupIds([self::HOLDERS]), 'nothing granted');
        self::assertSame([], ValidatorGroupRepository::findManyByGroupIds([self::DELEGATORS]));
        self::assertNull(GatedGroupRepository::findManyByGroupIdsOrUnknown([self::HOLDERS]));
        self::assertNull(ValidatorGroupRepository::findManyByGroupIdsOrUnknown([self::DELEGATORS]));
    }

    public function testTheKindIsATriStateForTheEvictionHook(): void
    {
        self::assertTrue(GatedGroupRepository::isHoldersGroupOrUnknown(self::HOLDERS));
        self::assertFalse(GatedGroupRepository::isHoldersGroupOrUnknown(self::DELEGATORS));
        self::assertFalse(GatedGroupRepository::isHoldersGroupOrUnknown(self::PLAIN));
        self::assertTrue(ValidatorGroupRepository::isDelegatorCommunityOrUnknown(self::DELEGATORS));
        self::assertFalse(ValidatorGroupRepository::isDelegatorCommunityOrUnknown(self::HOLDERS));
        self::assertFalse(ValidatorGroupRepository::isDelegatorCommunityOrUnknown(self::PLAIN));

        PostMetaRepository::$failAll = true;

        self::assertNull(GatedGroupRepository::isHoldersGroupOrUnknown(self::HOLDERS), 'unknown, not "not gated"');
        self::assertNull(ValidatorGroupRepository::isDelegatorCommunityOrUnknown(self::DELEGATORS));
    }

    /** A holders group whose config is incomplete is still a holders group to the hook. */
    public function testTheKindDoesNotNeedACompleteConfig(): void
    {
        PostMetaRepository::$answers[self::HOLDERS] = [GatedGroupRepository::META_KIND => ['holders']];

        self::assertNull(GatedGroupRepository::getGateConfig(self::HOLDERS));
        self::assertTrue(GatedGroupRepository::isHoldersGroupOrUnknown(self::HOLDERS));
    }

    // ── the batch ───────────────────────────────────────────────────────

    public function testABatchIsOneReadAndDropsTheOtherKinds(): void
    {
        $map = GatedGroupRepository::findManyByGroupIds([self::HOLDERS, self::DELEGATORS, self::PLAIN, 0]);

        self::assertSame([self::HOLDERS], array_keys($map));
        self::assertCount(1, PostMetaRepository::$calls, 'one read for the whole batch');
        self::assertSame([self::HOLDERS, self::DELEGATORS, self::PLAIN], PostMetaRepository::$calls[0]['ids']);
    }

    public function testABatchAboveBatchMaxIsChunkedNotRefused(): void
    {
        // 1..BATCH_MAX+1 spans two chunks and contains the one delegator community.
        $ids = range(1, PostMetaRepository::BATCH_MAX + 1);

        $map = ValidatorGroupRepository::findManyByGroupIdsOrUnknown($ids);

        self::assertNotNull($map);
        self::assertSame([self::DELEGATORS], array_keys($map), 'the one gated group is found; nothing else is');
        self::assertCount(2, PostMetaRepository::$calls, 'two chunks');
        self::assertCount(PostMetaRepository::BATCH_MAX, PostMetaRepository::$calls[0]['ids']);
        self::assertCount(1, PostMetaRepository::$calls[1]['ids']);
    }

    public function testAnEmptyBatchReadsNothing(): void
    {
        self::assertSame([], GatedGroupRepository::findManyByGroupIds([]));
        self::assertSame([], ValidatorGroupRepository::findManyByGroupIdsOrUnknown([0]));
        self::assertSame([], PostMetaRepository::$calls);
    }
}
