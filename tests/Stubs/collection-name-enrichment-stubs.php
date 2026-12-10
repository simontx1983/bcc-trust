<?php

declare(strict_types=1);

namespace BCC\Core\DB {
    final class DB
    {
        public static function table(string $name): string { return 'wp_bcc_' . $name; }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    function current_time(string $type, bool $gmt = false): string { return '2026-01-01 00:00:00'; }
}
