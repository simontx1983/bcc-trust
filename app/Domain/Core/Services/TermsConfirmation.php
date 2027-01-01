<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\DB\AdvisoryLock;
use BCC\Core\Log\Logger;
use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\Support\ApiResponse;
use WP_REST_Request;
use WP_REST_Response;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The box "I'm 18 or older, and I agree to the Terms of Service.": what is
 * saved when a member ticks it, and who still has to answer.
 *
 * The record is one private user-meta entry per member: a JSON list with one
 * item per answer, each with exactly four values ({@see self::newRecord()}):
 * that the member is 18 or older, the version of the Terms agreed to, the
 * version of the Privacy Policy shown beside it, and the time in UTC. One
 * entry, not one per answer: bcc-core's reader is for keys with a single one.
 * The request says that the box was ticked and which versions the page
 * showed. They count only when this class knows them ({@see
 * self::shownIn()}); from any other page the answer is "reload" and nothing
 * is stored, so a record never names a text the member did not see. The time
 * is always the server's.
 *
 * Nobody is given a record they did not make: nothing fills one in for an
 * earlier member, and the time is always the moment of the answer.
 *
 * Only this class reads or writes the entry. Any other code that tries to
 * add, change or remove it through WordPress is refused ({@see
 * self::guardWrite()}). A new answer is added to the list; the earlier ones
 * stay until the account is deleted, which removes all of its user meta.
 *
 * Three switches, each OFF until an operator turns it on:
 *   wp option update bcc_terms_confirmation_save 1     save an answer
 *   wp option update bcc_terms_confirmation_require 1  no account without it
 *   wp option update bcc_terms_confirmation_ask 1      ask members who have
 *                                                      no answer yet, and hold
 *                                                      their writing until then
 * Requiring or asking saves as well, whatever the first one says.
 *
 * Before any of them is turned on, compare the dates on the live /terms and
 * /privacy pages with the two lists below. A date that is missing here refuses
 * every sign-up with a ticked box.
 */
final class TermsConfirmation
{
    public const OPTION_SAVE    = 'bcc_terms_confirmation_save';
    public const OPTION_REQUIRE = 'bcc_terms_confirmation_require';
    public const OPTION_ASK     = 'bcc_terms_confirmation_ask';

    /** The request field. Only the JSON value `true` counts as ticked. */
    public const PARAM = 'age_and_terms_confirmed';

    /** The request fields for the versions the page showed beside the box. */
    public const PARAM_TERMS   = 'terms_version';
    public const PARAM_PRIVACY = 'privacy_version';

    /**
     * The versions a page may show: the effective date each text carries, as
     * YYYY-MM-DD (bcc-frontend src/lib/legal/config.ts).
     *
     * When a text changes, its new date is added here and goes live FIRST, the
     * page follows, and the old date is taken out later. So sign-up never
     * stops in between, and a page left open keeps working until then.
     */
    public const TERMS_VERSIONS   = ['2026-12-25'];
    public const PRIVACY_VERSIONS = ['2026-12-30'];

    /**
     * The newest version of the Terms that needs a new yes. An answer to this
     * version or a later one still counts. A change that needs no new yes, and
     * every change of the Privacy Policy, leaves this date alone. Turn the
     * question off while this moves, until the page shows the new text.
     */
    public const TERMS_NEW_YES_SINCE = '2026-12-25';

    /** createAccount()'s error when the box was not ticked. Nothing was created. */
    public const NOT_CONFIRMED = 'bcc_age_not_confirmed';

    public const NOT_CONFIRMED_MESSAGE = "Please confirm that you're 18 or older and agree to the Terms.";

    /** The page showed a text this server does not accept an answer for. */
    public const CHANGED         = 'bcc_terms_changed';
    public const CHANGED_MESSAGE = 'Our Terms have changed. Please reload the page.';

    private const META = '_bcc_terms_confirmation';

    private const LOCK_PREFIX = 'bcc_terms_confirmation_';

    /** Seconds the second of two answers at the same moment waits for the first. */
    private const LOCK_WAIT = 5;

    /** True only while this class itself writes the entry. */
    private static bool $writing = false;

    public static function register(): void
    {
        add_filter('add_user_metadata', [self::class, 'guardWrite'], 10, 3);
        add_filter('update_user_metadata', [self::class, 'guardWrite'], 10, 3);
        add_filter('delete_user_metadata', [self::class, 'guardWrite'], 10, 3);
    }

    public static function isSaving(): bool
    {
        return self::isOn(self::OPTION_SAVE) || self::isRequired() || self::isAsking();
    }

    public static function isRequired(): bool
    {
        return self::isOn(self::OPTION_REQUIRE);
    }

    public static function isAsking(): bool
    {
        return self::isOn(self::OPTION_ASK);
    }

    /** Was the box ticked? A text, a number or a missing field is not a tick. */
    public static function confirmedIn(WP_REST_Request $request): bool
    {
        return $request->get_param(self::PARAM) === true;
    }

    /**
     * The versions the member said yes to, when the box was ticked and both
     * are ones a page may show, the Terms not older than $termsSince. Null
     * otherwise.
     *
     * @return array{terms: string, privacy: string}|null
     */
    public static function shownIn(WP_REST_Request $request, string $termsSince = ''): ?array
    {
        $terms   = $request->get_param(self::PARAM_TERMS);
        $privacy = $request->get_param(self::PARAM_PRIVACY);

        return self::confirmedIn($request)
            && in_array($terms, self::TERMS_VERSIONS, true)
            && in_array($privacy, self::PRIVACY_VERSIONS, true)
            && strcmp($terms, $termsSince) >= 0
                ? ['terms' => $terms, 'privacy' => $privacy]
                : null;
    }

    /**
     * The sign-up routes' first check, or null to go on: a tick is required
     * and this request has none, or it was given to another text. Before
     * anything is stored or used up, so the same sign-up can be sent again.
     */
    public static function signUpRefusal(WP_REST_Request $request): ?WP_REST_Response
    {
        if (!self::confirmedIn($request)) {
            return self::isRequired() ? self::notConfirmed() : null;
        }

        return self::isSaving() && self::shownIn($request) === null ? self::changed() : null;
    }

    public static function notConfirmed(): WP_REST_Response
    {
        return ApiResponse::error(self::NOT_CONFIRMED, self::NOT_CONFIRMED_MESSAGE, 400);
    }

    public static function changed(): WP_REST_Response
    {
        return ApiResponse::error(self::CHANGED, self::CHANGED_MESSAGE, 409);
    }

    /**
     * Create an account together with its record. $insert gets the user data
     * with the record in `meta_input`, or without one when there was no yes
     * ($shown is null) or nothing is saved. A record passed in by the caller
     * is dropped.
     *
     * @param array<string, mixed> $userdata as for wp_insert_user()
     * @param array{terms: string, privacy: string}|null $shown {@see self::shownIn()}
     * @param callable(array<string, mixed>): (int|\WP_Error) $insert
     */
    public static function createWithRecord(array $userdata, ?array $shown, callable $insert): int|\WP_Error
    {
        $meta = isset($userdata['meta_input']) && is_array($userdata['meta_input']) ? $userdata['meta_input'] : [];
        unset($meta[self::META]);
        if ($shown !== null && self::isSaving()) {
            $meta[self::META] = self::encode([self::newRecord($shown)]);
        }
        $userdata['meta_input'] = $meta;

        $id = self::whileWriting(static fn (): int|\WP_Error => $insert($userdata));
        if (isset($meta[self::META]) && is_int($id) && get_user_meta($id, self::META, true) === '') {
            // The account exists all the same; the question reaches this member once it is asked.
            Logger::error('[bcc-trust] terms confirmation: an account was created, its answer was not saved');
        }

        return $id;
    }

    /**
     * Does this member still have to answer? False while nobody is asked.
     * Null when their record could not be read: then it is not known.
     */
    public static function isPending(int $userId): ?bool
    {
        if ($userId <= 0 || !self::isAsking()) {
            return false;
        }
        $records = self::records($userId);

        return $records === null ? null : !self::coversTerms($records, self::TERMS_NEW_YES_SINCE);
    }

    /**
     * Save this member's yes, once: a second answer, or one from another tab
     * at the same moment, changes nothing and keeps the first time.
     *
     * @param array{terms: string, privacy: string} $shown {@see self::shownIn()}
     * @return bool false: nothing was saved, try again
     */
    public static function confirm(int $userId, array $shown): bool
    {
        $lock = self::LOCK_PREFIX . $userId;
        if ($userId <= 0 || !AdvisoryLock::acquire($lock, self::LOCK_WAIT)) {
            return false;
        }
        try {
            // Fresh: another request may have saved while this one waited.
            $records = self::records($userId, true);
            if ($records === null) {
                return false;
            }
            if (self::coversTerms($records, self::TERMS_NEW_YES_SINCE)) {
                return true;
            }

            return self::whileWriting(
                static fn (): bool => update_user_meta(
                    $userId,
                    self::META,
                    self::encode([...$records, self::newRecord($shown)])
                ) !== false
            );
        } finally {
            AdvisoryLock::release($lock);
        }
    }

    /**
     * Is there a yes to version $since of the Terms, or to a later one?
     * An item that is not a complete record does not count.
     *
     * @param list<mixed> $records
     */
    public static function coversTerms(array $records, string $since): bool
    {
        foreach ($records as $record) {
            if (is_array($record)
                && ($record['age_18_or_older'] ?? null) === true
                && is_string($record['terms_version'] ?? null)
                && strcmp($record['terms_version'], $since) >= 0
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * `add_`, `update_` and `delete_user_metadata`: anything but this class
     * that touches the entry is answered "false" and changes nothing.
     * Deleting an account removes rows by their id and doesn't pass here.
     *
     * @param mixed $check
     * @param mixed $userId
     * @param mixed $key
     * @return mixed
     */
    public static function guardWrite($check, $userId, $key)
    {
        // The column compares without letter case, so this does too.
        return !self::$writing && is_string($key) && strtolower($key) === self::META ? false : $check;
    }

    /**
     * @param array{terms: string, privacy: string} $shown
     * @return array{age_18_or_older: true, terms_version: string, privacy_version: string, confirmed_at: string}
     */
    private static function newRecord(array $shown): array
    {
        return [
            'age_18_or_older' => true,
            'terms_version'   => $shown['terms'],
            'privacy_version' => $shown['privacy'],
            'confirmed_at'    => gmdate('Y-m-d\TH:i:s\Z'),
        ];
    }

    /** @param list<mixed> $records */
    private static function encode(array $records): string
    {
        return (string) wp_json_encode($records);
    }

    /**
     * This member's answers, or null when they could not be read.
     *
     * @return list<mixed>|null
     */
    private static function records(int $userId, bool $fresh = false): ?array
    {
        $values = UserMetaRepository::valuesOrUnknown([$userId], [self::META], $fresh);

        if ($values === null) {
            return null;
        }
        $records = json_decode($values[$userId][self::META][0] ?? '[]', true);

        return is_array($records) ? array_values($records) : [];
    }

    /**
     * @template T
     * @param callable(): T $write
     * @return T
     */
    private static function whileWriting(callable $write): mixed
    {
        $outer         = self::$writing;
        self::$writing = true;
        try {
            return $write();
        } finally {
            self::$writing = $outer;
        }
    }

    /** On only for what WordPress stores for "on"; any other text is off. */
    private static function isOn(string $option): bool
    {
        return in_array(get_option($option, false), [true, 1, '1'], true);
    }
}
