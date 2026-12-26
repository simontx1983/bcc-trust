<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Planted on purpose for the CI trial. Removed again before measuring. */
final class SplitTrialPlantedFailureTest extends TestCase
{
    public function testPlantedFailure(): void
    {
        self::fail('Planted on purpose: the required check must go red.');
    }
}
