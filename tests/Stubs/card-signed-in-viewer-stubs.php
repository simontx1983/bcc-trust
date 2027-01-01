<?php

declare(strict_types=1);

/**
 * What a page card asks bcc-core for a SIGNED-IN viewer only. Apart from
 * card-cover-wiring-stubs.php on purpose: code there takes another path when
 * this class exists, so the signed-out suites run without it.
 */

namespace BCC\Core\Permissions;

if (!\class_exists(Permissions::class, false)) {
    final class Permissions
    {
        /** No viewer in these suites owns the page. */
        public static function owns_page(int $pageId, int $userId = 0): bool
        {
            return false;
        }

        /** Nor is anybody suspended. */
        public static function suspensionState(?int $userId = null, bool $allowAdminBypass = true): ?bool
        {
            return false;
        }
    }
}
