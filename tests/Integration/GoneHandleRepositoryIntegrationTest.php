<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\GoneHandleRepository;
use BCC\Trust\Core\Services\GoneHandles;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The list of gone handles on a real engine: the table the installer makes,
 * adding a handle twice, and a request that arrives before the table exists.
 * (GoneHandlesTest covers the rules, over an in-memory table.)
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class GoneHandleRepositoryIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        global $wpdb;
        $wpdb->clearFaultInjection();
        self::ensureTable();
        $wpdb->query('DELETE FROM ' . TableRegistry::goneHandles());
        self::assertSame('', (string) $wpdb->last_error);
    }

    protected function tearDown(): void
    {
        global $wpdb;
        self::ensureTable(); // other suites read it through HandleService
        $wpdb->query('DELETE FROM ' . TableRegistry::goneHandles());
        parent::tearDown();
    }

    /** The bootstrap made it; a test here may have dropped it. */
    private static function ensureTable(): void
    {
        global $wpdb;
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', TableRegistry::goneHandles())) === null) {
            bcc_trust_create_gone_handles_table();
        }
    }

    private static function rows(): int
    {
        global $wpdb;

        return (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . TableRegistry::goneHandles());
    }

    public function testTheTableHoldsOneColumnAndNothingElse(): void
    {
        global $wpdb;

        $columns = array_map(
            static fn (object $c): string => (string) $c->Field,
            (array) $wpdb->get_results('SHOW COLUMNS FROM ' . TableRegistry::goneHandles())
        );

        self::assertSame(['fingerprint'], $columns);
    }

    public function testAnAddedHandleIsFoundAndAddingItAgainChangesNothing(): void
    {
        $repository = new GoneHandleRepository();
        $alice      = GoneHandles::fingerprint('alice');
        $bob        = GoneHandles::fingerprint('bob');

        self::assertFalse($repository->has($alice));
        self::assertTrue($repository->add([$alice, $bob]));
        self::assertTrue($repository->add([$bob]));

        self::assertTrue($repository->has($alice));
        self::assertTrue($repository->has($bob));
        self::assertFalse($repository->has(GoneHandles::fingerprint('carol')));
        self::assertSame(2, self::rows());
    }

    public function testAReadBeforeTheTableExistsCreatesIt(): void
    {
        global $wpdb;
        $wpdb->query('DROP TABLE ' . TableRegistry::goneHandles());

        self::assertFalse((new GoneHandleRepository())->has(GoneHandles::fingerprint('alice')));

        self::assertSame(0, self::rows());
        self::assertSame('', (string) $wpdb->last_error, 'the table is there now');
    }

    public function testAWriteBeforeTheTableExistsCreatesItAndKeepsTheHandle(): void
    {
        global $wpdb;
        $wpdb->query('DROP TABLE ' . TableRegistry::goneHandles());
        $alice = GoneHandles::fingerprint('alice');

        self::assertTrue((new GoneHandleRepository())->add([$alice]));

        self::assertTrue((new GoneHandleRepository())->has($alice));
    }

    public function testEveryStoredHandleOfAMemberIsRead(): void
    {
        global $wpdb;
        $user = 987654;
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->usermeta} WHERE user_id IN (%d, %d)", $user, $user + 1));
        $expected = [];
        foreach (range(1, 12) as $n) {
            $key = $n === 12 ? 'bcc_handle' : 'bcc_handle_retired';
            $wpdb->insert($wpdb->usermeta, ['user_id' => $user, 'meta_key' => $key, 'meta_value' => 'alice' . $n]);
            $expected[] = 'alice' . $n;
        }
        $wpdb->insert($wpdb->usermeta, ['user_id' => $user, 'meta_key' => 'nickname', 'meta_value' => 'Alice']);
        $wpdb->insert($wpdb->usermeta, ['user_id' => $user + 1, 'meta_key' => 'bcc_handle', 'meta_value' => 'bob']);

        $handles = (new GoneHandleRepository())->handlesOf($user, 'bcc_handle', 'bcc_handle_retired');

        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->usermeta} WHERE user_id IN (%d, %d)", $user, $user + 1));
        self::assertSame($expected, $handles);
    }
}
