<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The people who answer removal requests. Nobody else can open them, other
 * administrators included.
 *
 * Named by their account numbers in wp-config.php, like "12,34". Not in an
 * option: every administrator can change those. A person on the list must also
 * still be an administrator.
 */
final class RequestPeople
{
    public const SETTING = 'BCC_REQUEST_PEOPLE';

    /** A refusal needs two. */
    private const ENOUGH = 2;

    /** @return list<int> */
    public static function ids(): array
    {
        $set = defined(self::SETTING) ? constant(self::SETTING) : '';
        $ids = is_scalar($set) ? array_map('intval', explode(',', (string) $set)) : [];

        return array_values(array_unique(array_filter($ids, BearerAuth::userIsAdmin(...))));
    }

    public static function areEnough(): bool
    {
        return count(self::ids()) >= self::ENOUGH;
    }
}
