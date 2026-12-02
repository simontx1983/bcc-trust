<?php
/**
 * bcc-core's OrphanedPostRepair as it is BEFORE core #205: it has
 * afterDestroy() and no afterFailedRevert(). Production core 4c8ec47f is
 * this shape.
 *
 * Load it BEFORE blog-group-attach-stubs.php, in a separate process, so the
 * spy there is skipped. A test then proves PostsService still answers, and
 * logs that no repair was available, instead of calling a missing method.
 */

declare(strict_types=1);

namespace BCC\Core\PeepSo;

if (!class_exists(OrphanedPostRepair::class, false)) {
    final class OrphanedPostRepair
    {
        public static function afterDestroy(int $postId): void
        {
            $GLOBALS['__bcc_repair_destroy_calls'][] = $postId;
        }
    }
}
