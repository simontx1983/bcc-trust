<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Onchain\Fetchers\CosmosFetcher;
use BCC\Trust\Onchain\OnchainPlugin;
use BCC\Trust\Onchain\Repositories\ValidatorGroupRepository;
use BCC\Trust\Onchain\REST\ValidatorGroupsEndpoint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoBlocksTableFixture.php';

/**
 * A delegator community on a network that has stopped: the network is not
 * asked, the answer stays "not known", and nobody loses their membership.
 *
 * Every case runs a second community on a running network beside it, whose chain
 * answers "no delegation". That one IS asked and its member IS removed, so a
 * sweep that did nothing at all could not pass.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(CosmosFetcher::class)]
final class StoppedNetworkDelegatorsIntegrationTest extends TestCase
{
    use PeepSoBlocksTableFixture;

    private const MEMBER_STOPPED = 721;
    private const MEMBER_RUNNING = 722;
    private const NEWCOMER       = 723;

    protected function setUp(): void
    {
        if (!defined('BCC_ENCRYPTION_KEY')) {
            define('BCC_ENCRYPTION_KEY', 'page-claim-integration-test-key');
        }
        require_once dirname(__DIR__) . '/Stubs/stopped-network-delegators-stubs.php';
        $this->ensurePeepSoBlocksTable();

        $GLOBALS['__bcc_actions']           = [];
        $GLOBALS['__bcc_hooks']             = [];
        $GLOBALS['__bcc_posts']             = [];
        $GLOBALS['__bcc_usermeta']          = [];
        $GLOBALS['__bcc_wire']              = [];
        $GLOBALS['__bcc_throttle_calls']    = [];
        $GLOBALS['__bcc_throttle_denied']   = false;
        $GLOBALS['__bcc_current_user']      = 0;
        $GLOBALS['__bcc_test_object_cache'] = [];
        $GLOBALS['__bcc_mail']              = [];
        delete_option('bcc_validator_group_revoke_cursor');

        global $wpdb;
        $wpdb->query(
            "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}peepso_group_members` (
                gm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                gm_user_id BIGINT UNSIGNED NOT NULL,
                gm_group_id BIGINT UNSIGNED NOT NULL,
                gm_user_status VARCHAR(32) NOT NULL DEFAULT 'member',
                gm_joined DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (gm_id)
            )"
        );
        foreach ([
            $wpdb->prefix . 'bcc_wallet_links',
            $wpdb->prefix . 'peepso_group_members',
            $wpdb->prefix . 'bcc_trust_activity',
            $wpdb->postmeta,
            $wpdb->posts,
        ] as $table) {
            self::assertNotFalse($wpdb->query("DELETE FROM `{$table}`"), $wpdb->last_error);
        }
    }

    protected function tearDown(): void
    {
        $this->removePeepSoBlocksTable();
    }

    public function testTheSweepAsksNoStoppedNetworkAndRemovesNobodyThere(): void
    {
        $stopped = $this->community('kujira');
        $running = $this->community('osmosis');
        $this->member(self::MEMBER_STOPPED, $stopped, 'kujira');
        $this->member(self::MEMBER_RUNNING, $running, 'osmosis');

        $stats = OnchainPlugin::instance()->validatorGroupRevokeService()->sweep();

        self::assertSame(2, $stats['checked']);
        self::assertSame(1, $stats['skipped_unknown'], 'the stopped network stays "not known"');
        self::assertSame(1, $stats['revoked'], 'the running network answered, and its answer counts');
        self::assertSame('member', $this->memberStatus(self::MEMBER_STOPPED, $stopped));
        self::assertNull($this->memberStatus(self::MEMBER_RUNNING, $running));
        $this->assertOnlyTheRunningNetworkWasAsked();
    }

    public function testJoiningOnAStoppedNetworkIsNotDecidedAgainstTheMember(): void
    {
        $stopped = $this->community('kujira');
        $running = $this->community('osmosis');
        $this->wallet(self::NEWCOMER, 'kujira');
        $this->wallet(self::NEWCOMER, 'osmosis');
        $GLOBALS['__bcc_current_user'] = self::NEWCOMER;

        $onStopped = $this->join($stopped);
        self::assertSame([], $GLOBALS['__bcc_wire']);
        $onRunning = $this->join($running);

        self::assertSame(503, $onStopped->get_status());
        self::assertSame('bcc_upstream_unavailable', $onStopped->get_data()['error']['code']);
        self::assertSame(403, $onRunning->get_status());
        self::assertNull($this->memberStatus(self::NEWCOMER, $stopped));
        self::assertNull($this->memberStatus(self::NEWCOMER, $running));
        $this->assertOnlyTheRunningNetworkWasAsked();
    }

    private function assertOnlyTheRunningNetworkWasAsked(): void
    {
        self::assertCount(1, $GLOBALS['__bcc_wire']);
        self::assertStringStartsWith((string) $this->chain('osmosis')->rest_url, $GLOBALS['__bcc_wire'][0]);
    }

    private function join(int $groupId): \WP_REST_Response
    {
        return (new ValidatorGroupsEndpoint())->postJoin(new \WP_REST_Request(['id' => $groupId]));
    }

    /** The seeded row: it still has an address, so only the list can refuse. */
    private function chain(string $slug): object
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT id, rest_url, bech32_prefix FROM `{$wpdb->prefix}bcc_chains` WHERE slug = %s", $slug));
        self::assertIsObject($row, $slug . ' is seeded');
        self::assertNotSame('', (string) $row->rest_url, $slug . ' has an address');
        self::assertNotSame('', (string) $row->bech32_prefix, $slug . ' has an address form');

        return $row;
    }

    private function community(string $slug): int
    {
        global $wpdb;
        $wpdb->insert($wpdb->posts, [
            'post_title'  => 'Delegators: ' . $slug,
            'post_name'   => 'delegators-' . $slug,
            'post_type'   => 'peepso-group',
            'post_status' => 'publish',
        ]);
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id);
        $chain = $this->chain($slug);
        ValidatorGroupRepository::writeGateConfig($id, (int) $chain->id, 1, $chain->bech32_prefix . 'valoper1fixture', '1');

        return $id;
    }

    private function member(int $userId, int $groupId, string $slug): void
    {
        global $wpdb;
        $this->wallet($userId, $slug);
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_group_members', [
            'gm_group_id' => $groupId, 'gm_user_id' => $userId, 'gm_user_status' => 'member',
        ]));
    }

    private function wallet(int $userId, string $slug): void
    {
        global $wpdb;
        $chain = $this->chain($slug);
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_wallet_links', [
            'user_id'        => $userId,
            'post_id'        => 0,
            'wallet_address' => $chain->bech32_prefix . '1wallet' . $userId,
            'chain_id'       => (int) $chain->id,
            'wallet_type'    => 'user',
            'verified_at'    => gmdate('Y-m-d H:i:s'),
        ]), $wpdb->last_error);
    }

    private function memberStatus(int $userId, int $groupId): ?string
    {
        global $wpdb;
        $status = $wpdb->get_var($wpdb->prepare(
            "SELECT gm_user_status FROM `{$wpdb->prefix}peepso_group_members` WHERE gm_user_id = %d AND gm_group_id = %d",
            $userId,
            $groupId
        ));

        return $status === null ? null : (string) $status;
    }
}
