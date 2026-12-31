<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** PROOF, never merge: leaves three things behind. */
#[Group('integration')]
#[Group('mariadb')]
#[CoversNothing]
#[RunTestsInSeparateProcesses]
final class PlantedLeftoverOneIntegrationTest extends TestCase
{
    public function testLeavesThingsBehind(): void
    {
        global $wpdb;
        self::assertSame(1, $wpdb->query("INSERT INTO wp_options (option_name, option_value) VALUES ('planted_row', '1')"));
        foreach (['wp_planted_seen', 'wp_planted_unseen'] as $table) {
            self::assertNotFalse($wpdb->query("CREATE TABLE {$table} (id INT)"));
        }
    }
}
