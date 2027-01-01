<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A stored picture, found by its name in an address.
 *
 * Every picture a member can add gets a name of its own, and every size of it
 * starts with that name. So the name alone says which files belong together:
 *
 *   photos              <users|groups>/<id>/photos/<32 hex>.jpg, thumbs/<32 hex>_m.jpg
 *   profile, community  <users|groups>/<id>/<10 hex>-avatar-full.jpg, -cover-750.jpg
 *   uploads             uploads/2027/01/cover-<16 hex>-300x200.jpg
 *   validator logos     uploads/2027/01/validator-5-logo.png
 *
 * Other files of the site (guides, themes, default pictures) are none of these.
 *
 * The host in an address is not looked at: whether the picture is ours, the
 * file on the disk answers.
 */
final class NamedPicture
{
    /** Where it may stand, the folders its sizes lie in, and what may follow the name. */
    private const KINDS = [
        'photo'  => ['(?:peepso/)(users|groups)/(\d{1,20}/photos)/(?:thumbs/|tmp/)?([0-9a-f]{32})', ['', '/thumbs', '/tmp'], '(?=[_.])'],
        'avatar' => ['(?:peepso/)(users|groups)/(\d{1,20})/([0-9a-f]{10}-avatar)', [''], '(?=[-.])'],
        'cover'  => ['(?:peepso/)(users|groups)/(\d{1,20})/([0-9a-f]{10}-cover)', [''], '(?=[-.])'],
        'upload' => ['(uploads)/(\d{4}/\d{2})/(cover-[0-9a-f]{16}|validator-\d{1,20}-logo(?:-\d+)?)', [''], '(?=\.|-(?:\d+x\d+|scaled|rotated)[.-])'],
    ];

    /**
     * @param 'photo'|'avatar'|'cover'|'upload' $kind
     * @param 'users'|'groups'|'uploads' $area
     * @param string $folder below the area
     * @param string $name what every size starts with
     */
    private function __construct(
        public readonly string $kind,
        public readonly string $area,
        public readonly string $folder,
        public readonly string $name
    ) {
    }

    /**
     * Every picture a text names, each once. An address inside an address (the
     * website's picture service) counts too.
     *
     * @return list<self>
     */
    public static function allIn(string $text): array
    {
        for ($i = 0; $i < 3; $i++) {
            $text = rawurldecode($text);
        }
        $found = [];
        foreach (self::KINDS as $kind => [$where, , $after]) {
            preg_match_all('#/wp-content/' . $where . $after . '#', $text, $matches, PREG_SET_ORDER);
            foreach ($matches as [, $area, $folder, $name]) {
                /** @var 'users'|'groups'|'uploads' $area */
                $picture = new self($kind, $area, $folder, $name);
                $found[$picture->key()] = $picture;
            }
        }

        return array_values($found);
    }

    /** The picture a file under one of the areas belongs to. */
    public static function ofFile(string $path): ?self
    {
        return self::allIn('/wp-content/' . (str_starts_with($path, 'uploads/') ? '' : 'peepso/') . $path)[0] ?? null;
    }

    /** Names the picture without its size. */
    public function key(): string
    {
        return $this->area . '/' . $this->folder . '/' . $this->name;
    }

    /** @return list<string> the folders its sizes lie in, each below the area */
    public function folders(): array
    {
        return array_map(fn (string $sub): string => $this->folder . $sub, self::KINDS[$this->kind][1]);
    }

    /** Whether a file in one of these folders is a size of it. */
    public function owns(string $fileName): bool
    {
        return preg_match('#\A' . preg_quote($this->name, '#') . self::KINDS[$this->kind][2] . '#', $fileName) === 1;
    }

    /** The member or community it belongs to. 0 for an upload. */
    public function ownerId(): int
    {
        return $this->area === 'uploads' ? 0 : (int) $this->folder;
    }
}
