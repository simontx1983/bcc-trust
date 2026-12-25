<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\Log\Logger;
use BCC\Core\Security\Throttle;
use BCC\Trust\Core\Repositories\NoMoreMessagesRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The page "Do not contact me again": keeps the code of whoever pressed the
 * button, and hands the codes to the owner's list.
 *
 * It stores the code and the time. It doesn't know which codes were ever
 * given out and doesn't say so. No log line here holds a code or a visitor.
 */
final class NoMoreMessagesService
{
    /** The code is safely stored. The only answer that may become "Done". */
    public const SAVED = 'saved';
    /** Too many presses just now; nothing was stored. */
    public const LIMITED = 'limited';
    /** Not stored: the list is full or the database did not answer. */
    public const UNAVAILABLE = 'unavailable';

    /**
     * Presses per hour from one network. High, because a mail company
     * presses for many people from few addresses.
     */
    public const PRESSES_PER_NETWORK = 30;
    /** New codes per hour from everybody together. */
    public const NEW_CODES_PER_HOUR = 300;
    /** Codes kept in all, a few more or fewer if several arrive in the same moment. */
    public const MOST_CODES = 100000;
    /** Far more than are expected. From here on the log says once an hour that the list is filling up. */
    public const WARN_AT_CODES = 8000;

    public const PAGE_SIZE = 500;

    /**
     * A row is listed once it is this old. Two rows saved in the same moment
     * can become visible in the other order; a reader who pages by id would
     * then skip one for good.
     */
    private const SETTLE_SECONDS = 10;

    private const WINDOW_SECONDS = 3600;

    public function __construct(private readonly NoMoreMessagesRepository $repository = new NoMoreMessagesRepository())
    {
    }

    /** Exactly 12 characters, 0-9 and a-f. */
    public static function isCode(mixed $code): bool
    {
        return is_string($code) && preg_match('/^[0-9a-f]{12}$/D', $code) === 1;
    }

    /**
     * @param string $code    a code that passed isCode()
     * @param string $network the visitor's network as a fingerprint the website made; '' = unknown
     * @return self::SAVED|self::LIMITED|self::UNAVAILABLE
     */
    public function save(string $code, string $network): string
    {
        try {
            if ($this->repository->has($code)) {
                return self::SAVED;
            }

            // The visitor's own limit first: one network can't use up the
            // hour for everybody.
            if (!self::allow('no_more_messages_network_' . ($network !== '' ? $network : 'unknown'), self::PRESSES_PER_NETWORK)) {
                return self::LIMITED;
            }

            $stored = $this->repository->highestId();
            if ($stored >= self::MOST_CODES) {
                self::logOncePerHour('full', '[NoMoreMessages] the list is full; nothing more is saved', $stored);
                return self::UNAVAILABLE;
            }

            if (!self::allow('no_more_messages_everybody', self::NEW_CODES_PER_HOUR)) {
                self::logOncePerHour('busy', '[NoMoreMessages] the hourly limit for everybody is reached; people are asked to write an e-mail', $stored);
                return self::LIMITED;
            }

            if (!$this->repository->add($code, gmdate('Y-m-d H:i:s'))) {
                Logger::error('[NoMoreMessages] a code could not be saved');
                return self::UNAVAILABLE;
            }

            if ($stored + 1 >= self::WARN_AT_CODES) {
                self::logOncePerHour('filling', '[NoMoreMessages] the list is filling up', $stored + 1);
            }

            return self::SAVED;
        } catch (\Throwable $e) {
            // The class only: a database message can hold the statement.
            Logger::error('[NoMoreMessages] saving did not work', ['error' => $e::class]);

            return self::UNAVAILABLE;
        }
    }

    /**
     * One page of the list, oldest first.
     *
     * @return array{items: list<array{code: string, at: string}>, next: string}
     * @throws \Throwable when the list can't be read
     */
    public function page(int $afterId): array
    {
        $settled = gmdate('Y-m-d H:i:s', time() - self::SETTLE_SECONDS);
        $items   = [];
        $lastId  = $afterId;

        foreach ($this->repository->after($afterId, self::PAGE_SIZE + 1) as $row) {
            if ($row['created_at'] > $settled) {
                break; // and nothing behind it either, so no row is skipped
            }
            if (count($items) === self::PAGE_SIZE) {
                return ['items' => $items, 'next' => (string) $lastId];
            }
            $items[] = ['code' => $row['code'], 'at' => str_replace(' ', 'T', $row['created_at']) . 'Z'];
            $lastId  = $row['id'];
        }

        return ['items' => $items, 'next' => ''];
    }

    /** A refused press doesn't count, so pressing again doesn't extend the wait. */
    private static function allow(string $bucket, int $limit): bool
    {
        return Throttle::allow('no_more_messages', $limit, self::WINDOW_SECONDS, $bucket, false);
    }

    private static function logOncePerHour(string $what, string $message, int $stored): void
    {
        $key = 'bcc_no_more_messages_log_' . $what;
        if (get_transient($key) !== false) {
            return;
        }
        set_transient($key, 1, self::WINDOW_SECONDS);

        Logger::warning($message, ['stored' => $stored, 'most' => self::MOST_CODES]);
    }
}
