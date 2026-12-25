<?php
/**
 * `wp bcc-trust erasure`: look at what deleted accounts left behind. Reads
 * only; the job does the work (MemberErasureJob).
 *
 * @package BCC\Trust\Core\CLI
 */

declare(strict_types=1);

namespace BCC\Trust\Core\CLI;

use BCC\Core\Repositories\PeepSoMemberErasureRepository;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Repositories\MemberErasureRepository;
use BCC\Trust\Core\Services\MemberErasureSteps;
use WP_CLI;

if (!defined('ABSPATH')) {
    exit;
}

final class ErasureCommand
{
    /**
     * The deleted accounts whose data is not all gone yet: open steps with
     * their last answer, failed tries and the next run (UTC).
     *
     * ## EXAMPLES
     *
     *   wp bcc-trust erasure status
     *
     * @when after_wp_load
     *
     * @param array<int, string>    $args
     * @param array<string, string> $assoc_args
     */
    public function status(array $args, array $assoc_args): void
    {
        unset($args, $assoc_args);

        try {
            $rows = (new MemberErasureRepository())->soonest(200);
        } catch (\Throwable $e) {
            WP_CLI::error('The list could not be read: ' . $e->getMessage());

            return;
        }

        foreach ($rows as $row) {
            $steps = [];
            foreach ($row['open_steps'] as $step => $answer) {
                $steps[] = $step . ' (' . $answer . ')';
            }
            WP_CLI::log(sprintf(
                'member %d, deleted %s, failed tries %d, next run %s: %s',
                $row['user_id'],
                $row['requested_at'],
                $row['tries'],
                (string) $row['next_run_at'],
                implode(', ', $steps)
            ));
        }
        WP_CLI::success(count($rows) === 0 ? 'Nothing is open.' : count($rows) . ' open, 200 at most are shown.');
    }

    /**
     * Count the rows that hold one member's number, per table and column the
     * erasure empties. For before and after a deletion.
     *
     * ## OPTIONS
     *
     * --user=<id>
     * : The member's number. The account may be gone.
     *
     * ## EXAMPLES
     *
     *   wp bcc-trust erasure check --user=123
     *
     * @when after_wp_load
     *
     * @param array<int, string>    $args
     * @param array<string, string> $assoc_args
     */
    public function check(array $args, array $assoc_args): void
    {
        unset($args);

        $userId = (int) ($assoc_args['user'] ?? 0);
        if ($userId <= 0) {
            WP_CLI::error('--user=<id> is needed.');

            return;
        }

        $repository = new MemberErasureRepository();
        $total      = 0;
        try {
            foreach (MemberErasureSteps::places($userId) as [$table, $column, $number]) {
                if (TableRegistry::existsOrUnknown($table) === false) {
                    WP_CLI::log("{$table}.{$column}: no such table");
                    continue;
                }
                $rows   = $repository->countRows($table, $column, $number);
                $total += $rows;
                WP_CLI::log("{$table}.{$column}: {$rows}");
            }

            // No column of its own: the profile's owner also stands on comments.
            $onProfile = PeepSoMemberErasureRepository::profilePostsOn($userId, 1000);
            if ($onProfile === null) {
                throw new \RuntimeException('the posts on their profile');
            }
            $total += count($onProfile);
            WP_CLI::log('posts on their profile, 1000 at most are counted: ' . count($onProfile));
        } catch (\Throwable $e) {
            WP_CLI::error('A table could not be read: ' . $e->getMessage());

            return;
        }
        WP_CLI::success("{$total} rows.");
    }
}
