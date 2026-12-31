<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** PROOF, never merge: the first two must be gone; the third shows the planted mistake. */
#[Group('integration')]
#[Group('mariadb')]
#[CoversNothing]
#[RunTestsInSeparateProcesses]
final class PlantedLeftoverTwoIntegrationTest extends TestCase
{
    public function testTheRowIsGone(): void
    {
        global $wpdb;
        self::assertSame('0', (string) $wpdb->get_var("SELECT COUNT(*) FROM wp_options WHERE option_name = 'planted_row'"));
    }

    public function testTheTableIsGone(): void
    {
        global $wpdb;
        self::assertNull($wpdb->get_var("SHOW TABLES LIKE 'wp_planted_seen'"));
    }

    public function testMustBeRedTheTableTheMistakeKeeps(): void
    {
        global $wpdb;
        $kept = $wpdb->get_var("SHOW TABLES LIKE 'wp_planted_unseen'");
        $wpdb->query('DROP TABLE IF EXISTS wp_planted_unseen');
        self::assertNull($kept);
    }
}
