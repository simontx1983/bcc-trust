<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Admin;

use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Repositories\MemberBanRepository;
use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\Services\HandleService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * What kind of account this is, in words for staff.
 *
 * Every state that holds is shown: an account that is banned and suspended is
 * not free after "Lift ban" alone. "Member" stands only where nothing else
 * does, and never for something that could not be read.
 */
final class AccountStanding
{
    /**
     * What the Moderate page shows about one member. The ban is the stored
     * one, so its end can be past ({@see MemberBanRepository::storedBan()}).
     *
     * @return array{html: string, ban: array{end: int|null, over: bool}|null, handle: string}
     *         `ban` is null without a ban, and when it could not be read: `html` tells which
     */
    public static function ofMember(int $userId, bool $suspended): array
    {
        $ban = null;
        try {
            $ban    = (new MemberBanRepository())->storedBan($userId);
            $banned = $ban !== null;
        } catch (RepositoryException) {
            $banned = null; // logged there
        }

        return [
            'html'   => self::html(
                user_can($userId, 'manage_options'),
                $banned,
                $suspended,
                self::isWaitingForEmail($userId),
                $ban['end'] ?? null
            ),
            'ban'    => $ban,
            'handle' => (string) get_user_meta($userId, HandleService::META_HANDLE, true),
        ];
    }

    /** Our own mark. PeepSo's "register" and "verified" are not it. */
    public static function isWaitingForEmail(int $userId): bool
    {
        return (string) get_user_meta($userId, AuthSupport::META_EMAIL_VERIFIED, true) === '0';
    }

    /**
     * Escaped HTML.
     *
     * @param bool|null $banned    null = could not be read
     * @param bool|null $suspended null = could not be read
     * @param int|null  $banEnd    Unix time at which the ban ends, when it has one
     */
    public static function html(
        bool $administrator,
        ?bool $banned,
        ?bool $suspended,
        bool $waitingForEmail,
        ?int $banEnd = null
    ): string {
        $badges = [];
        if ($administrator) {
            $badges[] = AdminUiCompat::badge('Administrator', AdminUiCompat::INFO);
        }
        if ($banned === true) {
            $until    = $banEnd !== null ? ' until ' . gmdate('M j, Y, H:i', $banEnd) . ' UTC' : '';
            $badges[] = AdminUiCompat::badge('Banned' . $until, AdminUiCompat::BAD);
        }
        if ($suspended === true) {
            $badges[] = AdminUiCompat::badge('Suspended', AdminUiCompat::BAD);
        }
        if ($banned === null || $suspended === null) {
            $badges[] = AdminUiCompat::badge('Could not be read', AdminUiCompat::WARN);
        }
        if ($waitingForEmail) {
            $badges[] = AdminUiCompat::badge('Waiting for email', AdminUiCompat::WARN);
        }

        return $badges === [] ? AdminUiCompat::badge('Member', AdminUiCompat::OK) : implode(' ', $badges);
    }
}
