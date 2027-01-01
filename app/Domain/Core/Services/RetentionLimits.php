<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Repositories\StoredDetailsRepository;
use BCC\Trust\Core\Repositories\UnconfirmedSignupRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Three kinds of data with an end date (includes/config/limits.php), deleted or
 * emptied by the daily clean-up ({@see CronService::dailyCleanup()}).
 *
 * ⚠ Each one is OFF until it is switched on by itself with
 * `wp bcc-trust retention <name>` ({@see \BCC\Trust\Core\CLI\RetentionCommand}),
 * after its count was read. A deploy deletes nothing, and there is no way
 * back for what is gone.
 */
final class RetentionLimits
{
    public const REVIEW_ADDRESSES    = 'review-addresses';
    public const HOLD_ATTEMPTS       = 'hold-attempts';
    public const UNCONFIRMED_SIGNUPS = 'unconfirmed-signups';

    /** Each one alone, in this order; the longest is last. */
    public const ALL = [self::REVIEW_ADDRESSES, self::HOLD_ATTEMPTS, self::UNCONFIRMED_SIGNUPS];

    /** Option: the names that are on, as a list. Anything else counts as none. */
    public const SWITCH_OPTION = 'bcc_trust_retention_on';

    private const ROWS_PER_BATCH   = 1000;
    private const BATCHES          = 20;
    private const SIGNUPS_PER_DAY  = 50;
    private const SIGNUPS_SECONDS  = 20;

    public function __construct(
        private readonly StoredDetailsRepository $details,
        private readonly UnconfirmedSignups $signups
    ) {
    }

    public static function create(): self
    {
        return new self(new StoredDetailsRepository(), new UnconfirmedSignups(new UnconfirmedSignupRepository()));
    }

    public static function isOn(string $name): bool
    {
        $on = get_option(self::SWITCH_OPTION);

        return is_array($on) && in_array($name, self::ALL, true) && in_array($name, $on, true);
    }

    /** False when the switch was not stored. */
    public static function set(string $name, bool $on): bool
    {
        $names = array_values(array_filter(self::ALL, static fn (string $n): bool => $n === $name ? $on : self::isOn($n)));
        update_option(self::SWITCH_OPTION, $names, false);

        return self::isOn($name) === $on;
    }

    /**
     * What one of them would take now. Reads only.
     *
     * @return array{count: int, oldest: string|null, kept: int, unchecked: int, without_mark: int, keys: list<string>}
     *         `keys` changes whenever the answer does; the three before it are for the sign-ups.
     * @throws RepositoryReadFailure
     */
    public function look(string $name, ?int $now = null): array
    {
        $more = ['kept' => 0, 'unchecked' => 0, 'without_mark' => 0];
        if ($name === self::UNCONFIRMED_SIGNUPS) {
            $found = $this->signups->look($now);
            $keys  = array_map('strval', $found['ids']);

            return ['count' => count($keys), 'oldest' => $found['oldest'], 'kept' => $found['kept'], 'unchecked' => $found['unchecked'], 'without_mark' => $found['without_mark'], 'keys' => [$name, ...$keys]];
        }
        $found = match ($name) {
            self::REVIEW_ADDRESSES => $this->details->reviewAddresses(self::reviewsBefore($now)),
            self::HOLD_ATTEMPTS    => $this->details->holdAttempts(self::attemptsBefore($now)),
            default                => throw new \InvalidArgumentException('unknown limit'),
        };

        return $found + $more + ['keys' => [$name, (string) $found['count'], (string) $found['oldest']]];
    }

    /** One that fails is logged and doesn't stop the others, or the daily clean-up. */
    public function runDaily(?int $now = null): void
    {
        foreach (self::ALL as $name) {
            if (!self::isOn($name)) {
                continue;
            }
            try {
                $this->run($name, $now);
            } catch (\Throwable $e) {
                Logger::error('[bcc-trust] a retention limit was not applied', ['limit' => $name, 'type' => get_class($e), 'error' => $e->getMessage()]);
            }
        }
    }

    private function run(string $name, ?int $now): void
    {
        $done = match ($name) {
            self::REVIEW_ADDRESSES    => self::inBatches(fn (): ?int => $this->details->emptyReviewAddresses(self::reviewsBefore($now), self::ROWS_PER_BATCH)),
            self::HOLD_ATTEMPTS       => self::inBatches(fn (): ?int => $this->details->emptyHoldAttempts(self::attemptsBefore($now), self::ROWS_PER_BATCH)),
            self::UNCONFIRMED_SIGNUPS => $this->signups->deleteSome(self::SIGNUPS_PER_DAY, microtime(true) + self::SIGNUPS_SECONDS, $now),
            default                   => throw new \InvalidArgumentException('unknown limit'),
        };

        if ($done['failed'] > 0) {
            Logger::error('[bcc-trust] a retention limit was not applied completely', ['limit' => $name] + $done);
        } elseif ($done['deleted'] > 0 || $done['more']) {
            Logger::info('[bcc-trust] retention limit applied', ['limit' => $name] + $done);
        }
    }

    /**
     * @param \Closure(): (int|null) $batch
     * @return array{deleted: int, failed: int, more: bool}
     */
    private static function inBatches(\Closure $batch): array
    {
        $deleted = 0;
        for ($i = 0; $i < self::BATCHES; $i++) {
            $changed = $batch();
            if ($changed === null) {
                return ['deleted' => $deleted, 'failed' => 1, 'more' => false];
            }
            $deleted += $changed;
            if ($changed < self::ROWS_PER_BATCH) {
                return ['deleted' => $deleted, 'failed' => 0, 'more' => false];
            }
        }

        return ['deleted' => $deleted, 'failed' => 0, 'more' => true];
    }

    /** Site time, like the column. */
    private static function reviewsBefore(?int $now): string
    {
        $site = $now === null ? \BCC\Trust\Core\Support\SiteClock::now() : gmdate('Y-m-d H:i:s', $now);

        return self::monthsBefore($site, BCC_TRUST_CLEANUP_REVIEW_ADDRESS_MONTHS);
    }

    /** UTC, like the column. */
    private static function attemptsBefore(?int $now): string
    {
        return self::monthsBefore(gmdate('Y-m-d H:i:s', $now ?? time()), BCC_TRUST_CLEANUP_HOLD_ATTEMPT_MONTHS);
    }

    private static function monthsBefore(string $moment, int $months): string
    {
        return (new \DateTimeImmutable($moment, new \DateTimeZone('UTC')))->modify("-{$months} months")->format('Y-m-d H:i:s');
    }
}
