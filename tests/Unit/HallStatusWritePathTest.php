<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Tests\Support\GateOrder;
use PHPUnit\Framework\TestCase;

/**
 * Topic Halls 3b (F-597): a Hall's post status moves only through WordPress.
 *
 * bcc-core's deny list (every unpublished Hall) and its public trending
 * ranking are cached, and dropped by a `transition_post_status` listener
 * (PeepSoGroupRepository::bustOnGroupStatusChange). wp_update_post() fires
 * that action; a direct SQL status update would not, and an archived Hall's
 * posts would stay in the feeds for the caches' TTL. So archive / unarchive
 * write through wp_update_post(), pinned, and nothing here writes `posts` in
 * SQL. (The write itself is driven in AdminHallArchiveTest.)
 */
final class HallStatusWritePathTest extends TestCase
{
    private const SERVICE    = 'app/Domain/Core/Services/AdminHallsService.php';
    private const REPOSITORY = 'app/Domain/Onchain/Repositories/HallRepository.php';

    public function testArchiveAndUnarchiveWriteThroughWordPressPinned(): void
    {
        $body = GateOrder::body(GateOrder::code(self::SERVICE), 'writeStatus');

        self::assertStringContainsString("wp_update_post(['ID' => \$groupId, 'post_status' => \$to], true)", $body, 'the WordPress post write, which fires transition_post_status');
        GateOrder::assertOrder($body, ['PeepSoAddPostGuard::pinOnly(', 'wp_update_post('], 'inside the pin');
        self::assertSame(1, substr_count($body, 'wp_update_post('), 'one write');

        foreach (['archive', 'unarchive'] as $method) {
            self::assertStringContainsString('$this->writeStatus(', GateOrder::body(GateOrder::code(self::SERVICE), $method), "{$method} writes through writeStatus()");
        }
    }

    public function testNoHallStatusIsWrittenInSql(): void
    {
        foreach ([self::SERVICE, self::REPOSITORY] as $file) {
            $code = GateOrder::code($file);

            self::assertDoesNotMatchRegularExpression('/\bUPDATE\s+\{?\$wpdb->posts/i', $code, "{$file}: no SQL write of the posts table");
            self::assertStringNotContainsString('$wpdb->update(', $code, "{$file}: no wpdb row update");
        }
        self::assertStringNotContainsString('$wpdb', GateOrder::code(self::SERVICE), 'the service holds no SQL at all');
    }
}
