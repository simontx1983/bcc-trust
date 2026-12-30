<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\REST\MyBlocksEndpoint;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * DELETE /me/blocks/:user_id answers "unblocked" only when no block is left.
 *
 * A delete that failed answers 503 `bcc_unavailable`, as a failed block does,
 * and writes no audit line. Nothing to unblock stays a success, so a double
 * tap is harmless.
 *
 * The real handler and the real bcc-core PeepSoBlockWriter run over an
 * in-memory peepso_blocks table.
 */
#[CoversClass(MyBlocksEndpoint::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class UnblockFailureAnswerTest extends TestCase
{
    private const VIEWER  = 7;
    private const BLOCKED = 12;

    private \BccBlockAnyIdFakeWpdb $wpdb;

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__) . '/Stubs/block-any-id-stubs.php';
        require_once CoreSibling::require('src/PeepSo/PeepSoBlockWriter.php');

        $GLOBALS['__bcc_blk'] = ['viewer' => self::VIEWER, 'actions' => [], 'audit' => []];
        $this->wpdb         = new \BccBlockAnyIdFakeWpdb();
        $this->wpdb->blocks = [['blk_user_id' => self::VIEWER, 'blk_blocked_id' => self::BLOCKED]];
        $GLOBALS['wpdb']    = $this->wpdb;
    }

    public function testAFailedUnblockIsNotReportedAsDone(): void
    {
        $this->wpdb->deleteFails = true;

        $resp = self::unblock(self::BLOCKED);

        self::assertSame(503, $resp->get_status());
        $data = $resp->get_data();
        self::assertIsArray($data);
        self::assertSame('bcc_unavailable', $data['error']['code'] ?? null);
        self::assertCount(1, $this->wpdb->blocks, 'the block still stands');
        self::assertSame([], $GLOBALS['__bcc_blk']['audit']);
        self::assertSame([], $GLOBALS['__bcc_blk']['actions']);
    }

    public function testAnUnblockAndASecondTapAreBothASuccess(): void
    {
        $first  = self::unblock(self::BLOCKED);
        $second = self::unblock(self::BLOCKED);

        self::assertSame(200, $first->get_status());
        self::assertTrue($first->get_data()['data']['removed']);
        self::assertSame([], $this->wpdb->blocks);

        self::assertSame(200, $second->get_status());
        self::assertFalse($second->get_data()['data']['removed']);
        self::assertSame([['user_unblocked', self::BLOCKED]], $GLOBALS['__bcc_blk']['audit'], 'one line, for the first');
    }

    private static function unblock(int $userId): \WP_REST_Response
    {
        return (new MyBlocksEndpoint())->remove(new \WP_REST_Request(['user_id' => $userId]));
    }
}
