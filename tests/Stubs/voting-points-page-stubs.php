<?php
/**
 * The option write behind VotingPointsPage (VotingPointsPageTest). Reads go
 * through voting-points-stubs.php. Needs a separate process.
 *
 * @package BCC\Trust\Tests
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

function update_option(string $name, mixed $value, bool $autoload): bool
{
    \PHPUnit\Framework\Assert::assertTrue($autoload, 'read on every page view, so loaded with the rest');
    if (!empty($GLOBALS['__voting_points_save_fails'])) {
        return false;
    }
    $GLOBALS['__voting_points_options'][$name] = $value;
    return true;
}
