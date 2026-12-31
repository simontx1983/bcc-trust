<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\AdminDashboardRepository;
use BCC\Trust\Core\Repositories\DeviceFingerprintRepository;
use BCC\Trust\Core\Security\DeviceFingerprinter;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * "IP Investigation" and the devices seen from that address.
 *
 * The device table holds the first 16 characters of a keyed hash instead of
 * the address. A search therefore hashes the address it is given the same
 * way. Runs against the installer's real table: the column size is part of
 * the rule.
 *
 * Separate processes: BCC_ENCRYPTION_KEY is a constant.
 */
#[Group('integration')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversMethod(AdminDashboardRepository::class, 'getFingerprintsByIp')]
final class DeviceAddressSearchIntegrationTest extends TestCase
{
    private const V4 = '203.0.113.7';
    private const V6 = '2001:db8::7';

    protected function setUp(): void
    {
        if (!defined('BCC_ENCRYPTION_KEY')) {
            define('BCC_ENCRYPTION_KEY', 'test-key-for-this-suite-only');
        }
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->query('DELETE FROM `' . TableRegistry::fingerprints() . '`');
        self::assertSame('varbinary(16)', $wpdb->get_var($wpdb->prepare(
            'SELECT column_type FROM information_schema.COLUMNS
              WHERE table_schema = DATABASE() AND table_name = %s AND column_name = %s',
            TableRegistry::fingerprints(),
            'ip_address'
        )), 'precondition: the real column');
    }

    private function store(int $userId, string $fingerprint, string $ip, string $risk = 'low'): void
    {
        (new DeviceFingerprintRepository())->upsertServerFingerprint(
            $userId,
            $fingerprint,
            (string) DeviceFingerprinter::storedIpHash($ip),
            'a browser'
        );
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->query($wpdb->prepare(
            'UPDATE `' . TableRegistry::fingerprints() . '` SET risk_level = %s WHERE user_id = %d AND fingerprint = %s',
            $risk,
            $userId,
            $fingerprint
        ));
    }

    /** @return array<string, object> by fingerprint */
    private function search(string $ip): array
    {
        $rows = (new AdminDashboardRepository())->getFingerprintsByIp((string) inet_pton($ip));
        return array_column($rows, null, 'fingerprint');
    }

    public function testTheDevicesOfAnAddressAreFound(): void
    {
        $this->store(1, 'laptop', self::V4);
        $this->store(2, 'laptop', self::V4);
        $this->store(1, 'phone', self::V4);
        $this->store(3, 'tablet', self::V6);
        $this->store(4, 'elsewhere', '203.0.113.8');

        $found = $this->search(self::V4);
        self::assertEqualsCanonicalizing(['laptop', 'phone'], array_keys($found));
        self::assertSame(2, (int) $found['laptop']->device_count);
        self::assertSame(['tablet'], array_keys($this->search(self::V6)));
        self::assertSame([], $this->search('198.51.100.1'));
    }

    /** Rows written before now: MySQL kept the first 16 characters itself. */
    public function testRowsStoredEarlierAreFoundToo(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->query($wpdb->prepare(
            'INSERT INTO `' . TableRegistry::fingerprints() . '` (user_id, fingerprint, ip_address) VALUES (5, %s, CAST(LEFT(%s, 16) AS BINARY))',
            'older',
            (string) DeviceFingerprinter::keyedHash(self::V4)
        ));

        self::assertSame(['older'], array_keys($this->search(self::V4)));
    }

    public function testAnUnknownAddressFindsNothing(): void
    {
        $this->store(1, 'no address', '0.0.0.0');

        self::assertSame([], $this->search('0.0.0.0'));
    }

    public function testTheHighestRiskIsTheMostSerious(): void
    {
        foreach (['medium', 'high', 'low'] as $i => $risk) {
            $this->store($i + 1, 'three risks', self::V4, $risk);
        }
        $this->store(1, 'worst', self::V4, 'medium');
        $this->store(2, 'worst', self::V4, 'critical');
        $this->store(1, 'odd', self::V4, 'something else');

        $found = $this->search(self::V4);
        self::assertSame('high', $found['three risks']->risk_level);
        self::assertSame('critical', $found['worst']->risk_level);
        self::assertNull($found['odd']->risk_level);
    }
}
