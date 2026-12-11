<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Security;

/** Legacy Hide tests use no pending state; their storage double refuses writes before mutation. */
if (!class_exists(TransactionManager::class, false)) {
    final class TransactionManager
    {
        public static function run(callable $callback, ?int $retryAttempts = null): mixed
        {
            return $callback();
        }
    }
}
