<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Support\ValidatorContentSafety;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorContentSafetyAvailabilityTest extends TestCase
{
    public function testARequiredCoreCallFailureNeverBecomesPersonalContentAdmission(): void
    {
        require_once __DIR__ . '/../Stubs/validator-content-safety-stubs.php';
        require_once __DIR__ . '/../Stubs/validator-content-safety-missing-core-stubs.php';
        require_once CoreSibling::require('src/Repositories/ProbesReads.php');
        global $wpdb;
        $wpdb = new \StrictBrandingWpdb();
        $wpdb->answers = [[(object) ['ID' => '11', 'usr_role' => 'member']], [], []];
        self::assertNull(ValidatorContentSafety::admittedActors([11], 7));
        self::assertCount(3, $wpdb->queries, 'Known earlier facts cannot replace the missing block proof.');
        self::assertSame([], $wpdb->answers);
    }
}
