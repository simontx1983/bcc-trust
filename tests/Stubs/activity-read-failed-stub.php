<?php

declare(strict_types=1);

namespace BCC\Core\Contracts;

// The exception bcc-core throws when a feed read did not run. Declared here,
// guarded, for unit tests that must not depend on the bcc-core sibling being
// checked out beside this repo. The real class wins when it is loaded first.
if (!class_exists(ActivityReadFailedException::class, false)) {
    final class ActivityReadFailedException extends \RuntimeException
    {
    }
}
