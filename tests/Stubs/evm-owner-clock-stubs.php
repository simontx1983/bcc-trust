<?php

declare(strict_types=1);

/**
 * A clock that stands still between requests: only {@see \BccEvmWire} moves
 * it, by the seconds a request takes. Read by the second source and by the
 * real ApiRetry. Load it in a process of its own.
 */

namespace BCC\Trust\Onchain\Services {
    function time(): int
    {
        return 1_800_000_000 + \BccEvmWire::$elapsed;
    }
}

namespace BCC\Trust\Onchain\Support {
    function time(): int
    {
        return 1_800_000_000 + \BccEvmWire::$elapsed;
    }
}
