<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\AttestationService;
use BCC\Trust\Core\Services\EndorsementService;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * `can_endorse` for one page and for a list: not on a page of one's own, and
 * "try again" when its owners can't be read. The write's half is in
 * AttestationTargetValidationTest.
 */
#[CoversClass(EndorsementService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class EndorseOwnPageTest extends TestCase
{
    private const VIEWER = 5;
    private const PAGES  = [10, 11, 12]; // an owner of it, its author, somebody else's

    private EndorsementService $service;

    protected function setUp(): void
    {
        parent::setUp();
        require_once CoreSibling::require('src/Contracts/PageOwnerResolverInterface.php');
        require_once dirname(__DIR__) . '/Stubs/page-owner-resolver-stubs.php';
        \OwnerWorld::reset();
        \OwnerWorld::$authors = [10 => 6, 11 => self::VIEWER, 12 => 6];
        \OwnerWorld::$rows['wp_peepso_page_members'] = [[10, 6], [10, self::VIEWER], [11, 6], [12, 6]];
        $GLOBALS['wpdb'] = new \OwnerWpdb();

        $attestations = (new \ReflectionClass(AttestationService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(AttestationService::class, 'viewerActionPermsCache'))->setValue($attestations, [
            self::VIEWER . ':0' => ['can_vouch' => ['allowed' => true, 'unlock_hint' => null]],
        ]);
        $this->service = (new \ReflectionClass(EndorsementService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(EndorsementService::class, 'attestationService'))->setValue($this->service, $attestations);
    }

    public function testAnOwnerAndTheAuthorCannotVouchForTheirPage(): void
    {
        $list = $this->service->getEndorseEligibilityForPages(self::VIEWER, self::PAGES);

        self::assertCount(2, \OwnerWorld::$queries, 'the table, then all pages in one read');
        self::assertSame(['self_action_blocked', 'self_action_blocked', null], array_column($list, 'reason_code'));
        self::assertSame([false, false, true], array_column($list, 'allowed'));
        self::assertSame($list, $this->onePageAtATime());
    }

    public function testOwnersThatCannotBeReadAreTryAgain(): void
    {
        \OwnerWorld::$fails = 'pm_user_id';

        $list = $this->service->getEndorseEligibilityForPages(self::VIEWER, self::PAGES);

        self::assertSame(['unavailable', 'self_action_blocked', 'unavailable'], array_column($list, 'reason_code'));
        self::assertSame('We could not complete this right now. Please try again.', $list[12]['unlock_hint']);
        self::assertSame($list, $this->onePageAtATime());
    }

    /** @return array<int, array{allowed: bool, unlock_hint: string|null, reason_code: string|null}> */
    private function onePageAtATime(): array
    {
        $out = [];
        foreach (self::PAGES as $page) {
            $out[$page] = $this->service->getEndorseEligibility(self::VIEWER, $page);
        }

        return $out;
    }
}
