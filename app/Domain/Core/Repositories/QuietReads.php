<?php

namespace BCC\Trust\Core\Repositories;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Reads whose statement holds something a person typed. When such a read
 * fails, it is reported without what was typed.
 *
 * wpdb writes a failed statement to the PHP error log in full unless told
 * not to, so that line is off while the statement runs and back afterwards,
 * exceptions included. And the database's own sentence can quote the
 * statement, so `last_error` is cut at its first quotation mark: every later
 * reader of it gets the short form. It is never emptied, so a failure stays
 * visible as one.
 *
 * ⚠ The caller has to report the failure, because WordPress no longer does.
 *
 * The same rule as bcc-search's `SearchReads::quietly()`.
 */
final class QuietReads
{
    /**
     * Run one statement, by whatever calls it (a WP_User_Query as well).
     *
     * @template T
     * @param  callable(): T $statement
     * @return T
     */
    public static function run(callable $statement): mixed
    {
        global $wpdb;

        // An error left over from an earlier statement is not this one's.
        $wpdb->last_error = '';
        $printed          = $wpdb->suppress_errors(true);
        try {
            return $statement();
        } finally {
            $wpdb->suppress_errors($printed);

            $error = (string) $wpdb->last_error;
            // The apostrophe of "Can't" or "doesn't" is no quotation mark.
            if (preg_match('/["`]|(?<!n)\'|\'(?!t\b)/i', $error, $mark, PREG_OFFSET_CAPTURE) === 1) {
                $wpdb->last_error = substr($error, 0, $mark[0][1]) . '...';
            }
        }
    }

    /**
     * Run a SELECT and return its rows ONLY when they are this query's.
     *
     * ⚠⚠ `last_error` ALONE IS NOT AN EXHAUSTIVE FAILURE SIGNAL.
     * `get_results()` and `get_var()` call `query()` and DISCARD its return
     * value, and `wpdb::query()` has failure paths that return **false
     * without setting `last_error`**: the `! $this->ready` guard after a
     * failed reconnect, and an empty result from the `query` filter. Both
     * return BEFORE `flush()`, so `last_result` still holds the PREVIOUS
     * query's rows: the caller would get an unrelated query's rows as an
     * answer. So `query()` is called explicitly and BOTH signals are read,
     * as in bcc-core's `ProbesReads`.
     *
     * ⚠ The comparison is `=== false`, never falsy: for a SELECT `query()`
     * returns the ROW COUNT, so a legitimate empty result returns 0.
     *
     * @return list<object>|null null = the read did not run; the caller logs it
     */
    public static function rows(string $sql): ?array
    {
        global $wpdb;

        $ok = self::run(static fn () => $wpdb->query($sql));
        if ($ok === false || (string) $wpdb->last_error !== '') {
            return null;
        }

        $rows = $wpdb->last_result;

        return is_array($rows) ? array_values($rows) : [];
    }
}
