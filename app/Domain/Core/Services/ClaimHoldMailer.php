<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Trust\Core\Support\AdminMail;
use BCC\Trust\Core\Support\FrontendRedirect;
use BCC\Trust\Onchain\Repositories\AdminValidatorRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Tells every administrator about a claiming hold: set, ended, or an owner
 * linked by hand while one runs. So no single person can do any of it unseen.
 *
 * Called after the commit. Never throws; false means no email went out, and
 * the staff screen then says so.
 */
final class ClaimHoldMailer
{
    private const FAILURE_EVENT = 'validator_log_mail_failed';

    /** @param string $ownerKey the owner key held with it, or '' */
    public static function set(int $pageId, int $staffId, string $source, string $ownerKey, string $yes): bool
    {
        $more = ($ownerKey === '' ? '' : "\n\nThis owner key is on hold too, for every page it could prove: {$ownerKey}")
            . "\n\nPhillip's yes: " . ($yes === '' ? 'not needed' : $yes);

        return self::send($pageId, [$staffId], static fn (string $page, array $who): array => [
            'Claiming on hold: ',
            "{$who[0]} put wallet claiming on hold for {$page}. Announcement: {$source}\n\nUntil the hold ends, nobody can claim it with a wallet.{$more}",
        ]);
    }

    public static function ended(int $pageId, int $staffId, string $reason): bool
    {
        return self::send($pageId, [$staffId], static fn (string $page, array $who): array => [
            'Claiming open again: ',
            "{$who[0]} ended the hold on {$page}. Reason: {$reason}\n\nWallet claiming is open again.",
        ]);
    }

    /** @param bool $here the hold is on this page's key; else on an owner key that could be its key too */
    public static function linked(int $pageId, int $staffId, int $ownerId, string $yes, bool $here): bool
    {
        $hold = $here ? 'Claiming is on hold there.' : "Another validator's owner key is on hold, and it could be this page's key too.";
        $yes  = $yes === '' ? 'not needed, another administrator set the hold' : $yes;

        return self::send($pageId, [$staffId, $ownerId], static fn (string $page, array $who): array => [
            $here ? 'Owner linked while on hold: ' : "Owner linked, another validator's key on hold: ",
            "{$who[0]} linked {$who[1]} as the owner of {$page} by hand. {$hold}\n\nPhillip's yes: {$yes}",
        ]);
    }

    /**
     * @param list<int> $userIds
     * @param callable(string, list<string>): array{0: string, 1: string} $words subject start and text
     */
    private static function send(int $pageId, array $userIds, callable $words): bool
    {
        try {
            $page  = AdminValidatorRepository::bindings($pageId)[0] ?? [];
            $title = (string) ($page['title'] ?? 'a validator page');
            $users = AdminValidatorReadService::users($userIds);
            [$subject, $text] = $words(
                $title . ' (' . (string) ($page['chain_name'] ?? '') . ')',
                array_map(static fn (int $id): string => isset($users[$id]) ? '@' . $users[$id]['handle'] : 'An administrator', $userIds)
            );
            $url = rtrim(FrontendRedirect::firstOrigin() ?? home_url('/'), '/') . '/admin/validators/' . $pageId;

            // A title can hold anything its owner typed; a subject is one line.
            $sent = AdminMail::send(
                $subject . trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $title)),
                $text . "\n\nNot expected? Check it on the staff page: " . $url,
                self::FAILURE_EVENT
            );
            if ($sent === 0) {
                \BCC\Core\Log\Logger::error('[bcc-trust] claiming hold: no email to the administrators went out', ['page_id' => $pageId]);
            }

            return $sent > 0;
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::error('[bcc-trust] claiming hold: the administrators were not emailed', ['page_id' => $pageId, 'error' => $e->getMessage()]);

            return false;
        }
    }
}
