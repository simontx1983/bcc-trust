<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Services\PageClaimRolePolicy as P;
use BCC\Trust\Onchain\Services\PagePowerAccess;
use BCC\Trust\Onchain\Services\PagePowerContext;
use BCC\Trust\Onchain\Services\RelationshipRefusal;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PagePowerAccessTest extends TestCase
{
    private const PAGE = 610;
    private const ACTOR = 602;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/page-power-access-stubs.php';
        require_once __DIR__ . '/../../app/Domain/Onchain/Services/PagePowerContext.php';
        require_once __DIR__ . '/../../app/Domain/Onchain/Services/PagePowerAccess.php';
        \PagePowerWorld::reset();
    }

    public function testTheLiveTeamGrantKeepsActorAndOwnerDistinct(): void
    {
        $context = PagePowerAccess::requirePower(self::PAGE, self::ACTOR, P::POWER_REPLY_REVIEWS);
        self::assertSame(self::ACTOR, $context->actorId);
        self::assertSame(601, $context->ownerUserId);
        self::assertSame('representative', $context->postedRole());
        self::assertFalse($context->may(P::LOCKED_CHANGE_PERMISSIONS));
        self::assertFalse($context->may(P::POWER_EDIT_PROFILE));
    }

    public function testTheOwnerDoesNotDependOnTheDelegatedSettingsRead(): void
    {
        \PagePowerWorld::$role = 'operator';
        \PagePowerWorld::$settings = null;
        $context = PagePowerAccess::requirePower(self::PAGE, self::ACTOR, P::POWER_EDIT_PROFILE);
        self::assertSame(self::ACTOR, $context->ownerUserId);
        self::assertNull($context->postedRole());
        self::assertNotContains('settings:' . self::PAGE, \PagePowerWorld::$calls);
    }

    public function testAnUnpublishedBindingKeepsItsScopeButGrantsNoPowerContext(): void
    {
        \PagePowerWorld::$published = false;
        self::assertTrue(PagePowerAccess::isValidatorPage(self::PAGE));
        self::assertNull(PagePowerAccess::read(self::PAGE, self::ACTOR));
        $facts = PagePowerAccess::readForPairs([['page_id' => self::PAGE, 'user_id' => self::ACTOR]]);
        self::assertSame([self::PAGE => 601], $facts['pages']);
        self::assertSame([], $facts['published_pages']);
        self::assertNull($facts['contexts'][self::PAGE . ':' . self::ACTOR]);
        self::assertNotContains('eligible:' . self::ACTOR, \PagePowerWorld::$calls);
        self::assertNotContains('place:' . self::ACTOR . ':' . self::PAGE, \PagePowerWorld::$calls);
    }

    public function testTheStoredGridControlsTheActualPower(): void
    {
        \PagePowerWorld::$settings = ['representative' => ['reply_reviews' => false, 'edit_links' => true]];
        self::assertFalse(PagePowerAccess::allowed(self::PAGE, self::ACTOR, P::POWER_REPLY_REVIEWS));
        self::assertTrue(PagePowerAccess::allowed(self::PAGE, self::ACTOR, P::POWER_EDIT_LINKS));
    }

    public function testPairedReadsConsumeTheStrictEligibilitySeamWithoutLegacyFallback(): void
    {
        $key = self::PAGE . ':' . self::ACTOR;
        $facts = PagePowerAccess::readForPairs([['page_id' => self::PAGE, 'user_id' => self::ACTOR]]);
        self::assertTrue($facts['contexts'][$key]?->may(P::POWER_REPLY_REVIEWS));
        self::assertContains('strict-eligibility', \PagePowerWorld::$calls);
        self::assertNotContains('legacy-eligibility', \PagePowerWorld::$calls);
    }

    public function testUnknownPairedEligibilityCannotProduceAPartialOwnerOrTeamContext(): void
    {
        \PagePowerWorld::$batchEligibilityUnknown = true;
        $this->expectException(RepositoryReadFailure::class);
        PagePowerAccess::readForPairs([
            ['page_id' => self::PAGE, 'user_id' => 601],
            ['page_id' => self::PAGE, 'user_id' => self::ACTOR],
        ]);
    }

    public function testKnownIneligiblePairDoesNotUseAnOwnerOrTeamFallback(): void
    {
        \PagePowerWorld::$eligible = false;
        $facts = PagePowerAccess::readForPairs([
            ['page_id' => self::PAGE, 'user_id' => 601],
            ['page_id' => self::PAGE, 'user_id' => self::ACTOR],
        ]);
        self::assertSame([self::PAGE . ':601' => null, self::PAGE . ':' . self::ACTOR => null], $facts['contexts']);
    }

    public function testReconfirmationRestrictsOnlyTheDelegatorReachingTools(): void
    {
        \PagePowerWorld::$role = 'administrator';
        \PagePowerWorld::$reconfirmed = false;
        foreach ([P::POWER_PUBLISH_ANNOUNCEMENTS, P::POWER_REPLY_MESSAGES, P::POWER_POST_FEED] as $power) {
            self::assertFalse(PagePowerAccess::allowed(self::PAGE, self::ACTOR, $power));
        }
        self::assertTrue(PagePowerAccess::allowed(self::PAGE, self::ACTOR, P::POWER_REPLY_REVIEWS));
        self::assertTrue(PagePowerAccess::allowed(self::PAGE, self::ACTOR, P::POWER_EDIT_PROFILE));
    }

    public function testPendingRevokedAndUnknownRolesHaveNoToolAccess(): void
    {
        foreach ([null, 'invited', 'revoked', 'owner', 'creator', 'unexpected'] as $role) {
            \PagePowerWorld::$role = $role;
            self::assertFalse(PagePowerAccess::allowed(self::PAGE, self::ACTOR, P::POWER_REPLY_REVIEWS));
        }
    }

    public function testUnavailableSettingsAreAnUnavailableWriteAndDeniedControl(): void
    {
        \PagePowerWorld::$settings = null;
        self::assertFalse(PagePowerAccess::allowed(self::PAGE, self::ACTOR, P::POWER_REPLY_REVIEWS));
        try {
            PagePowerAccess::requirePower(self::PAGE, self::ACTOR, P::POWER_REPLY_REVIEWS);
            self::fail('An unavailable grid cannot authorize a tool write.');
        } catch (RelationshipRefusal $e) {
            self::assertSame('unavailable', $e->reason);
            self::assertSame(503, $e->status);
        }
    }

    public function testAReadFailureIsNeverAnAbsentRelationship(): void
    {
        \PagePowerWorld::$readFails = true;
        self::assertFalse(PagePowerAccess::allowed(self::PAGE, self::ACTOR, P::POWER_REPLY_REVIEWS));
        $this->expectException(RepositoryReadFailure::class);
        PagePowerAccess::requirePower(self::PAGE, self::ACTOR, P::POWER_REPLY_REVIEWS);
    }

    public function testIneligibleAndOutOfScopeActorsAreDenied(): void
    {
        \PagePowerWorld::$eligible = false;
        self::assertNull(PagePowerAccess::read(self::PAGE, self::ACTOR));
        \PagePowerWorld::$eligible = true;
        \PagePowerWorld::$validator = false;
        self::assertNull(PagePowerAccess::read(self::PAGE, self::ACTOR));
        self::assertNull(PagePowerAccess::read(self::PAGE, 0));
    }

    public function testReadsDoNotRememberARevokedGrant(): void
    {
        self::assertTrue(PagePowerAccess::allowed(self::PAGE, self::ACTOR, P::POWER_REPLY_REVIEWS));
        \PagePowerWorld::$role = null;
        self::assertFalse(PagePowerAccess::allowed(self::PAGE, self::ACTOR, P::POWER_REPLY_REVIEWS));
    }

    public function testATeamRoleDoesNotBypassThePagesVisibility(): void
    {
        \PagePowerWorld::$pageVisible = false;
        self::assertFalse(PagePowerAccess::allowed(self::PAGE, self::ACTOR, P::POWER_REPLY_REVIEWS));
        self::assertContains('visible:610:602:no-exemption', \PagePowerWorld::$calls);
    }

    public function testTheWriteRechecksAfterAcquiringTheCanonicalPageLock(): void
    {
        self::assertTrue(PagePowerAccess::allowed(self::PAGE, self::ACTOR, P::POWER_REPLY_REVIEWS));
        \PagePowerWorld::$calls = [];
        \PagePowerWorld::$onLock = static function (): void { \PagePowerWorld::$role = null; };
        $called = false;
        try {
            PagePowerAccess::write(self::PAGE, self::ACTOR, P::POWER_REPLY_REVIEWS, static function () use (&$called): void { $called = true; });
            self::fail('The revoked grant must not reach the writer.');
        } catch (RelationshipRefusal $e) {
            self::assertSame(403, $e->status);
        }
        self::assertFalse($called);
        self::assertSame('acquire:bcc_claim:page:610:operator', \PagePowerWorld::$calls[0]);
        self::assertSame('release:bcc_claim:page:610:operator', end(\PagePowerWorld::$calls));
    }

    public function testABusyLockWritesNothing(): void
    {
        \PagePowerWorld::$lockBusy = true;
        try {
            PagePowerAccess::write(self::PAGE, self::ACTOR, P::POWER_REPLY_REVIEWS, static fn (): string => 'unexpected');
            self::fail('A busy lock must refuse.');
        } catch (RelationshipRefusal $e) {
            self::assertSame(503, $e->status);
        }
        self::assertSame(['acquire:bcc_claim:page:610:operator'], \PagePowerWorld::$calls);
    }

    public function testTheWriterReceivesActualActorAndItsTypedResultIsPreserved(): void
    {
        $result = PagePowerAccess::write(self::PAGE, self::ACTOR, P::POWER_REPLY_REVIEWS, static function (PagePowerContext $context): array {
            \PagePowerWorld::$calls[] = 'write';
            return ['actor' => $context->actorId, 'owner' => $context->ownerUserId];
        });
        self::assertSame(['actor' => self::ACTOR, 'owner' => 601], $result);
        self::assertSame('release:bcc_claim:page:610:operator', end(\PagePowerWorld::$calls));
    }

    public function testAWriterExceptionReleasesThePageLock(): void
    {
        try {
            PagePowerAccess::write(self::PAGE, self::ACTOR, P::POWER_REPLY_REVIEWS, static function (): never { throw new \RuntimeException('test'); });
            self::fail('Expected the writer failure.');
        } catch (\RuntimeException $e) {
            self::assertSame('test', $e->getMessage());
        }
        self::assertSame('release:bcc_claim:page:610:operator', end(\PagePowerWorld::$calls));
    }
}
