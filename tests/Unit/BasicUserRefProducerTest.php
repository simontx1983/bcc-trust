<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Repositories\AdminValidatorRepository;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class BasicUserRefProducerTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/strict-branding-read-stubs.php';
        $GLOBALS['wpdb'] = new \StrictBrandingWpdb();
    }

    public function testStrictRowsKeepOnlyNamedFieldsAndConfirmedMissingAccountsStayAbsent(): void
    {
        global $wpdb;
        $wpdb->answers = [[self::row(11), self::row(12, ['handle' => null])]];
        self::assertSame([
            11 => ['user_id' => 11, 'user_login' => 'private-login', 'display_name' => 'Public name', 'handle' => 'public-handle'],
            12 => ['user_id' => 12, 'user_login' => 'private-login', 'display_name' => 'Public name', 'handle' => null],
        ], AdminValidatorRepository::usersStrictOrUnknown([11, 12, 13]));
        self::assertCount(1, $wpdb->queries);
        self::assertStringContainsString('MIN(h.umeta_id)', $wpdb->queries[0]);
        self::assertStringContainsString('LIMIT 4', $wpdb->queries[0]);
        self::assertSame([], AdminValidatorRepository::usersStrictOrUnknown([]));
        self::assertCount(1, $wpdb->queries);
    }

    public function testRawMalformedForeignDuplicateAndOverflowResultsNeverPartiallySucceed(): void
    {
        global $wpdb;
        $missingHandle = self::row(11);
        unset($missingHandle->handle);
        foreach ([false, null, [self::row(99)], [self::row(11), self::row(11)],
            [self::row(11, ['user_id' => '1.1e1'])], [self::row(11, ['user_id' => 11.0])],
            [self::row(11, ['user_login' => null])], [self::row(11, ['display_name' => 123])],
            [self::row(11, ['handle' => false])], [$missingHandle], [self::row(11), self::row(12)],
        ] as $bad) {
            $wpdb->answers = [$bad];
            $wpdb->last_result = [self::row(11)];
            self::assertNull(AdminValidatorRepository::usersStrictOrUnknown([11]));
        }
    }

    public function testRawBoundsApplyBeforeDeduplicationAndMaximumBatchUsesOneRead(): void
    {
        global $wpdb;
        foreach ([array_fill(0, 101, 11), range(1, 101), ['11'], [11.0], [0], [null], [false], [true]] as $bad) {
            self::assertNull(AdminValidatorRepository::usersStrictOrUnknown($bad));
        }
        self::assertSame([], $wpdb->queries);
        $ids = range(1, 100);
        $wpdb->answers = [array_map(static fn (int $id): object => self::row($id), $ids)];
        self::assertCount(100, AdminValidatorRepository::usersStrictOrUnknown($ids));
        self::assertCount(1, $wpdb->queries);
        self::assertStringContainsString('LIMIT 101', $wpdb->queries[0]);
    }

    public function testLegacyAndStrictReadersShareTheSameSqlAndHandleOrdering(): void
    {
        global $wpdb;
        $wpdb->answers = [[self::row(11)], [self::row(11)]];
        AdminValidatorRepository::users([11]);
        AdminValidatorRepository::usersStrictOrUnknown([11]);
        self::assertSame($wpdb->queries[0], str_replace('LIMIT 2', 'LIMIT 100', $wpdb->queries[1]));
    }

    /** @param array<string,mixed> $extra */
    private static function row(int $id, array $extra = []): object
    {
        return (object) array_replace(['user_id' => (string) $id, 'user_login' => 'private-login',
            'display_name' => 'Public name', 'handle' => 'public-handle', 'email' => 'private@example.invalid'], $extra);
    }
}
