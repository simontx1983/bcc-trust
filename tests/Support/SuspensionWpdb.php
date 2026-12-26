<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Support;

/**
 * The `$wpdb` the feed tests need for one statement only: the REAL
 * UserInfoRepository::suspendedAmongOrUnknown(). Nobody is suspended unless a
 * test says so. A test installs it in setUp() and puts back what was there.
 */
final class SuspensionWpdb
{
    public string $prefix     = 'wp_';
    public string $usermeta   = 'wp_usermeta';
    public string $last_error = '';

    /** @var list<int> */
    public array $suspended = [];

    /** @var list<string> */
    public array $queries = [];

    /** @var list<string> */
    private array $found = [];

    public static function install(): self
    {
        return $GLOBALS['wpdb'] = new self();
    }

    /** @return list<int> the suspended ids a suspension read asks about */
    public static function askedAbout(string $sql): array
    {
        return preg_match('/is_suspended = 1\s+AND user_id IN \(([\d,]+)\)/', $sql, $m) === 1
            ? array_map('intval', explode(',', $m[1]))
            : [];
    }

    public function query(string $sql): int
    {
        $this->queries[] = $sql;
        $this->found     = array_map('strval', array_values(array_intersect($this->suspended, self::askedAbout($sql))));

        return count($this->found);
    }

    /** @return list<string> */
    public function get_col(?string $sql = null): array
    {
        return $this->found;
    }
}
