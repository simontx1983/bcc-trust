<?php

declare(strict_types=1);

/**
 * A clock that moves with {@see \BccWire}: every scripted wait and every
 * recorded sleep passes on it, so a time limit can be tested in no time.
 *
 * A namespaced `time()` wins over the global one for unqualified calls. Load
 * this before the first call, in a test that runs in its own process.
 */

namespace BCC\Trust\Onchain\Support {
    function time(): int
    {
        return \time() + \BccWire::$elapsed;
    }
}

namespace BCC\Trust\Onchain\Fetchers {
    function time(): int
    {
        return \time() + \BccWire::$elapsed;
    }
}

namespace BCC\Trust\Onchain\Services {
    function time(): int
    {
        return \time() + \BccWire::$elapsed;
    }
}
