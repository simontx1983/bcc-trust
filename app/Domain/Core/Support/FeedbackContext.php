<?php
/**
 * What is kept of the page and the browser a member sent feedback from.
 *
 * The website already sends little. This decides again, so that an old or a
 * changed browser cannot store more: every value is on a short list or passes
 * a strict check, and anything else is null, "unknown". It never refuses.
 *
 * The page: only public pages that belong to no person keep their address.
 * For everything else only the kind of page is kept.
 *
 * @package BCC\Trust\Core\Support
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

if (!defined('ABSPATH')) {
    exit;
}

final class FeedbackContext
{
    /** An address this list doesn't know. */
    public const PAGE_OTHER = 'other';

    /** Kind of page => the staff word for it. @var array<string, string> */
    public const PAGE_LABELS = [
        'home'          => 'Home',
        'validator'     => 'Validator page',
        'project'       => 'Project page',
        'collection'    => 'NFT collection page',
        'explore'       => 'Explore',
        'guide'         => 'Guide',
        'info'          => 'Information page',
        'profile'       => 'Profile',
        'post'          => 'Post or article',
        'articles'      => 'Articles',
        'community'     => 'Community',
        'messages'      => 'Messages',
        'disputes'      => 'Disputes',
        'own_pages'     => 'Own account pages',
        'members'       => 'Members',
        'notifications' => 'Notifications',
        'search'        => 'Search',
        'topic'         => 'Topic',
        'watching'      => 'Watching',
        self::PAGE_OTHER => 'Other page',
    ];

    /** First part of the address => kind; followed by one name that is public. */
    private const NAMED_PAGES = [
        'v'       => 'validator',
        'p'       => 'project',
        'c'       => 'collection',
        'staking' => 'guide',
    ];

    /** Whole address => kind. */
    private const FIXED_PAGES = [
        '/'                              => 'home',
        '/explore'                       => 'explore',
        '/explore/validators'            => 'explore',
        '/explore/validator-communities' => 'explore',
        '/explore/projects'              => 'explore',
        '/explore/creators'              => 'explore',
        '/explore/creators/groups'       => 'explore',
        '/education'                     => 'guide',
        '/what-is-staking'               => 'guide',
        '/what-is-a-validator'           => 'guide',
        '/how-to-choose-a-validator'     => 'guide',
        '/unstaking-times'               => 'guide',
        '/staking-risks'                 => 'guide',
        '/contact'                       => 'info',
        '/cookies'                       => 'info',
        '/for-validators'                => 'info',
        '/privacy'                       => 'info',
        '/terms'                         => 'info',
        '/welcome'                       => 'info',
        '/who-we-are'                    => 'info',
    ];

    /** First part of the address => kind; the rest is not kept. */
    private const KIND_ONLY = [
        'u'             => 'profile',
        'post'          => 'post',
        'articles'      => 'articles',
        'communities'   => 'community',
        'messages'      => 'messages',
        'disputes'      => 'disputes',
        'me'            => 'own_pages',
        'members'       => 'members',
        'notifications' => 'notifications',
        'search'        => 'search',
        't'             => 'topic',
        'watching'      => 'watching',
    ];

    private const DEVICES  = ['phone', 'tablet', 'computer'];
    private const BROWSERS = ['chrome', 'safari', 'firefox', 'edge', 'opera', 'samsung'];
    private const THEMES   = ['light', 'dark'];

    private const MAX_BROWSER_VERSION = 999;
    private const MAX_WINDOW          = 10000;
    /** Window sizes are kept to this many pixels. */
    private const WINDOW_STEP         = 10;
    private const SITE_VERSION_LENGTH = 12;

    /**
     * @return array{
     *     page_kind: string,
     *     page_path: string|null,
     *     device: string|null,
     *     browser: string|null,
     *     browser_version: int|null,
     *     window_width: int|null,
     *     window_height: int|null,
     *     theme: string|null,
     *     site_version: string|null
     * }
     */
    public static function clean(mixed $sent): array
    {
        $sent    = is_array($sent) ? $sent : [];
        $browser = self::oneOf($sent['browser'] ?? null, self::BROWSERS);
        $version = $sent['site_version'] ?? null;

        return self::page($sent['path'] ?? null) + [
            'device'          => self::oneOf($sent['device'] ?? null, self::DEVICES),
            'browser'         => $browser,
            'browser_version' => $browser === null ? null : self::number($sent['browser_version'] ?? null, self::MAX_BROWSER_VERSION),
            'window_width'    => self::window($sent['window_width'] ?? null),
            'window_height'   => self::window($sent['window_height'] ?? null),
            'theme'           => self::oneOf($sent['theme'] ?? null, self::THEMES),
            'site_version'    => is_string($version) && preg_match('/^[0-9a-f]{7,40}\z/', $version) === 1
                ? substr($version, 0, self::SITE_VERSION_LENGTH)
                : null,
        ];
    }

    /** @return array{page_kind: string, page_path: string|null} */
    public static function page(mixed $path): array
    {
        if (!is_string($path) || !str_starts_with($path, '/')) {
            return ['page_kind' => self::PAGE_OTHER, 'page_path' => null];
        }

        $path = substr($path, 0, strcspn($path, '?#'));
        $path = '/' . trim($path, '/');
        if (isset(self::FIXED_PAGES[$path])) {
            return ['page_kind' => self::FIXED_PAGES[$path], 'page_path' => $path];
        }

        $parts = explode('/', $path);
        if (isset(self::NAMED_PAGES[$parts[1]])) {
            $name = $parts[2] ?? '';

            return [
                'page_kind' => self::NAMED_PAGES[$parts[1]],
                'page_path' => preg_match('/^[a-z0-9][a-z0-9_-]{0,149}\z/i', $name) === 1 ? '/' . $parts[1] . '/' . $name : null,
            ];
        }

        return ['page_kind' => self::KIND_ONLY[$parts[1]] ?? self::PAGE_OTHER, 'page_path' => null];
    }

    public static function pageLabel(string $kind): string
    {
        return self::PAGE_LABELS[$kind] ?? $kind;
    }

    /** @param list<string> $known */
    private static function oneOf(mixed $value, array $known): ?string
    {
        return is_string($value) && in_array($value, $known, true) ? $value : null;
    }

    private static function number(mixed $value, int $max): ?int
    {
        return is_int($value) && $value >= 1 && $value <= $max ? $value : null;
    }

    private static function window(mixed $value): ?int
    {
        $size = self::number($value, self::MAX_WINDOW);

        return $size === null ? null : max(self::WINDOW_STEP, (int) round($size / self::WINDOW_STEP) * self::WINDOW_STEP);
    }
}
