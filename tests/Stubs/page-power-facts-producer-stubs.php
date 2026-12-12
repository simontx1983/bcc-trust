<?php

declare(strict_types=1);

namespace {
    final class PagePowerFactsWpdb
    {
        public string $posts = 'wp_posts';
        public string $postmeta = 'wp_postmeta';
        public string $last_error = '';
        /** @var list<object>|null */
        public ?array $last_result = [];
        /** @var list<object>|null */
        public ?array $answer = [];
        public bool $fails = false;
        public int $queries = 0;

        public function prepare(string $sql, int ...$args): string
        {
            return $sql;
        }

        public function query(string $sql): int|false
        {
            ++$this->queries;
            if ($this->fails) {
                return false; // faithful pre-flush failure: old rows remain
            }
            $this->last_result = $this->answer;
            return is_array($this->answer) ? count($this->answer) : 0;
        }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    final class ValidatorRepository
    {
        public static function table(): string { return 'wp_bcc_onchain_validators'; }
    }
    final class WalletRepository
    {
        public static function table(): string { return 'wp_bcc_wallet_links'; }
    }
    final class ChainRepository
    {
        public static function table(): string { return 'wp_bcc_onchain_chains'; }
    }
}

namespace BCC\Core\Log {
    final class Logger
    {
        /** @param array<string,mixed> $context */
        public static function error(string $message, array $context = []): void {}
    }
}
