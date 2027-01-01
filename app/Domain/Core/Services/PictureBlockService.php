<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\Log\Logger;
use BCC\Core\Media\ClosedFolder;
use BCC\Core\Media\MemberFolders;
use BCC\Core\PeepSo\PeepSoMediaCache;
use BCC\Core\Security\Throttle;
use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Repositories\BlockedFileRepository;
use BCC\Trust\Core\Repositories\PostPictureRepository;
use BCC\Trust\Core\Repositories\RemovalRequestRepository;
use BCC\Trust\Core\Support\NamedPicture;
use BCC\Trust\Core\Support\PostAddress;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Takes one picture offline, in every size, and brings it back. Or all
 * pictures of one post, as one block.
 *
 * "Block" moves the files out of the web folder (bcc-core's ClosedFolder), so
 * their addresses answer nothing. Nothing is deleted, no post, comment or
 * profile is changed. "Undo" puts the same files back in the same places.
 *
 * The address must be clear: exactly one picture of ours, or else exactly one
 * post on our website. A picture named beside a post is the more exact of the
 * two. Anything else (a profile, a page, a community, a conversation) moves
 * nothing, and a person decides.
 *
 * Every file is written down before the first one moves, so a run that stops
 * halfway can be undone. "Block" again takes what is still there.
 *
 * It does not ask who is calling: the route in front of it does.
 *
 * @phpstan-type BlockResult array{status: self::BLOCKED|self::ALREADY|self::NOT_CLEAR|self::NOT_FOUND|self::NOT_READY|self::TOO_MANY|self::FAILED, block: string|null, files: int}
 * @phpstan-type UndoResult array{status: self::RESTORED|self::GONE|self::NOT_FOUND|self::NOT_READY|self::FAILED, files: int, gone: int}
 */
final class PictureBlockService
{
    public const BLOCKED   = 'blocked';
    public const ALREADY   = 'already';     // it is offline
    public const NOT_CLEAR = 'not_clear';   // neither one picture of ours nor one post is named
    public const NOT_FOUND = 'not_found';   // no such file, or a post without a picture of ours
    public const NOT_READY = 'not_ready';   // no closed folder on this server
    public const TOO_MANY  = 'too_many';    // the server has done enough by itself for this hour
    public const FAILED    = 'failed';      // not every file moved; what moved can be undone
    public const RESTORED  = 'restored';
    public const GONE      = 'gone';        // removed or replaced while it was blocked

    /** What the server blocks by itself in an hour, for the whole site. */
    public const AUTOMATIC_PER_HOUR = 10;

    /** Files looked at in one search for the same picture. */
    private const SEARCH_LIMIT = 200000;

    /** @var array{users: string, groups: string, uploads: string}|null */
    private ?array $roots;

    /**
     * @param array{users: string, groups: string, uploads: string}|null $roots tests only
     */
    public function __construct(
        private readonly BlockedFileRepository $files,
        private readonly ?ClosedFolder $folder,
        ?array $roots = null,
        private readonly PostPictureRepository $posts = new PostPictureRepository(),
        private readonly RemovalRequestRepository $requests = new RemovalRequestRepository()
    ) {
        $this->roots = $roots;
    }

    public static function onThisServer(): self
    {
        // The two plugins are released one after the other.
        return new self(new BlockedFileRepository(), class_exists(ClosedFolder::class) ? ClosedFolder::fromSettings() : null);
    }

    /**
     * What the server does by itself when a request has passed the bot check.
     * The request is saved already and nothing here may reach the person who sent it.
     */
    public function blockForRequest(int $requestId, #[\SensitiveParameter] string $place): void
    {
        try {
            $status = $this->block($place, $requestId, 0)['status'];
            if ($status === self::TOO_MANY) {
                RemovalRequestAlerts::queueLimit();
            }
            if ($status === self::FAILED) {
                Logger::warning('[bcc-trust] not every file of a picture could be blocked', ['request_id' => $requestId]);
            }
        } catch (\Throwable $e) {
            Logger::error('[bcc-trust] a picture could not be blocked', ['request_id' => $requestId, 'error' => $e::class]);
        }
    }

    /**
     * @param string $address a text that names the picture, or the post, by its address
     * @param int $requestId 0 = no request
     * @param int $userId the person who pressed, 0 = the server
     * @return BlockResult
     */
    public function block(#[\SensitiveParameter] string $address, int $requestId, int $userId): array
    {
        try {
            $named = $this->named($address);
        } catch (RepositoryReadFailure) {
            return self::blockAnswer(self::FAILED);
        }
        if ($named === null) {
            return self::blockAnswer(self::NOT_CLEAR);
        }
        if ($this->folder === null) {
            Logger::error('[bcc-trust] no closed folder: a picture could not be blocked', ['request_id' => $requestId]);

            return self::blockAnswer(self::NOT_READY);
        }

        $pictures = $named['pictures'];
        $there    = [];
        $away     = [];
        foreach ($pictures as $picture) {
            $paths = self::filesOf($picture, $this->root($picture->area));
            if ($paths === []) {
                $away[] = $picture->key();
            }
            foreach ($paths as $path) {
                $there[] = ['picture' => $picture->key(), 'path' => $picture->area . '/' . $path];
            }
        }
        $left  = max(0, count($there) - BlockedFileRepository::MAX_FILES) + ($named['complete'] ? 0 : 1);
        $there = array_slice($there, 0, BlockedFileRepository::MAX_FILES);

        try {
            $earlier = $away === [] ? null : $this->files->blockOf($away);
            if ($earlier !== null && $requestId > 0) {
                $this->requests->alsoNeeds($requestId, $earlier);
            }
            if ($there === []) {
                return self::blockAnswer(match (true) {
                    $left > 0         => self::FAILED,
                    $earlier === null => self::NOT_FOUND,
                    default           => self::ALREADY,
                }, $earlier);
            }
            if ($userId === 0 && !Throttle::allow('picture_block_by_server', self::AUTOMATIC_PER_HOUR, HOUR_IN_SECONDS, 'picture_block:server', countDenied: false)) {
                Logger::warning('[bcc-trust] the server blocks no more pictures this hour', ['request_id' => $requestId]);

                return self::blockAnswer(self::TOO_MANY);
            }
            $found = [];
            foreach ($there as $file) {
                $place = $this->placeOf($file['path'])[1];
                $bytes = @filesize($place);
                $print = @hash_file('sha256', $place);
                if ($bytes === false || $print === false) {
                    return self::blockAnswer(self::FAILED);
                }
                $found[] = $file + ['bytes' => $bytes, 'sha256' => $print];
            }
            $block = bin2hex(random_bytes(16));
            $this->files->add($block, $found, $requestId, $userId, gmdate('Y-m-d H:i:s'));
        } catch (RepositoryException | RepositoryReadFailure) {
            return self::blockAnswer(self::FAILED);
        }

        $stayed = [];
        foreach ($found as $part => $file) {
            [$root, $place] = $this->placeOf($file['path']);
            $status = $this->folder->takeIn($root, $place, $block . '/' . $part);
            if ($status !== ClosedFolder::MOVED) {
                $stayed[] = $part;
                $left    += $status === ClosedFolder::MISSING ? 0 : 1;
            }
        }
        $this->files->forget($block, $stayed);
        self::forgetAddresses($pictures);
        $moved = count($found) - count($stayed);
        Logger::audit('[bcc-trust] picture blocked', ['block' => $block, 'request_id' => $requestId, 'by' => $userId, 'files' => $moved, 'left' => $left]);

        return self::blockAnswer($left > 0 ? self::FAILED : self::BLOCKED, $moved > 0 ? $block : null, $moved);
    }

    /**
     * Bring back exactly the files of one block. A picture that was deleted or
     * replaced in the meantime stays closed, from now on for good.
     *
     * @return UndoResult
     */
    public function undo(string $block, int $userId): array
    {
        if ($this->folder === null) {
            return self::undoAnswer(self::NOT_READY);
        }
        $pictures = [];
        $used     = [];
        try {
            $closed = $this->files->closedFiles($block);
            if ($closed === []) {
                return self::undoAnswer(self::NOT_FOUND);
            }
            foreach ($closed as $file) {
                if (isset($used[$file->picture])) {
                    continue;
                }
                $picture = NamedPicture::ofFile($file->path);
                $used[$file->picture] = $picture !== null && $this->files->isStillUsed($picture);
                if ($picture !== null) {
                    $pictures[] = $picture;
                }
            }
        } catch (RepositoryReadFailure) {
            return self::undoAnswer(self::FAILED);
        }

        $back = [];
        $gone = [];
        foreach ($closed as $file) {
            if (!$used[$file->picture]) {
                $gone[] = (int) $file->part;
                continue;
            }
            $name = $block . '/' . $file->part;
            [$root, $place] = $this->placeOf($file->path);
            $status = $this->folder->putBack($name, $root, $place);
            // Already at its place: an earlier run stopped before it could write that down.
            if ($status === ClosedFolder::MOVED || (!$this->folder->holds($name) && is_file($place))) {
                $back[] = (int) $file->part;
            }
        }
        $this->files->markRestored($block, $back, $userId, gmdate('Y-m-d H:i:s'));
        $this->files->markGone($block, $gone);
        self::forgetAddresses($pictures);
        $left = count($closed) - count($back) - count($gone);
        Logger::audit('[bcc-trust] picture brought back', ['block' => $block, 'by' => $userId, 'files' => count($back), 'gone' => count($gone), 'left' => $left]);

        return self::undoAnswer(match (true) {
            $left > 0    => self::FAILED,
            $back === [] => self::GONE,
            default      => self::RESTORED,
        }, count($back), count($gone));
    }

    /**
     * Other pictures on this server that are the same file, byte for byte, as a
     * blocked one. Each address can be given to {@see block()}.
     *
     * Reads the size of every stored picture, so only for a person who asks.
     *
     * @return array{addresses: list<string>, complete: bool} complete = every file was looked at
     */
    public function sameElsewhere(string $block): array
    {
        try {
            $prints = $this->files->fingerprints($block);
        } catch (RepositoryReadFailure) {
            return ['addresses' => [], 'complete' => false];
        }
        $found = [];
        $seen  = 0;
        foreach (['users', 'groups', 'uploads'] as $area) {
            $root = $this->root($area);
            if (!is_dir($root)) {
                continue;
            }
            try {
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                    if (++$seen > self::SEARCH_LIMIT) {
                        return ['addresses' => array_values($found), 'complete' => false];
                    }
                    /** @var \SplFileInfo $file */
                    if (!$file->isFile() || !isset($prints[$file->getSize()])) {
                        continue;
                    }
                    $full    = str_replace('\\', '/', $file->getPathname());
                    $path    = $area . substr($full, strlen($root));
                    $picture = NamedPicture::ofFile($path);
                    if ($picture !== null && in_array(@hash_file('sha256', $full), $prints[$file->getSize()], true)) {
                        $found[$picture->key()] = '/wp-content/' . ($area === 'uploads' ? '' : 'peepso/') . $path;
                    }
                }
            } catch (\UnexpectedValueException | \RuntimeException) {
                return ['addresses' => array_values($found), 'complete' => false];
            }
        }

        return ['addresses' => array_values($found), 'complete' => true];
    }

    /** A member took their profile picture away. */
    public static function onAvatarRemoved(mixed $userId): void
    {
        if (is_numeric($userId) && (int) $userId > 0) {
            (new BlockedFileRepository())->markAvatarGone((int) $userId);
        }
    }

    /**
     * @return array{pictures: list<NamedPicture>, complete: bool}|null null = not clear, no pictures = a post without a picture of ours
     * @throws RepositoryReadFailure
     */
    private function named(#[\SensitiveParameter] string $address): ?array
    {
        $pictures = NamedPicture::allIn($address);
        if ($pictures !== []) {
            return count($pictures) === 1 ? ['pictures' => $pictures, 'complete' => true] : null;
        }
        $posts = PostAddress::allIn($address);

        return count($posts) === 1 ? $this->posts->ofPost($posts[0]) : null;
    }

    /** @return array{string, string} the folder of the file's area, and the file's full path */
    private function placeOf(string $path): array
    {
        [$area, $below] = explode('/', $path, 2) + [1 => ''];
        $root = $this->root($area === 'users' || $area === 'groups' ? $area : 'uploads');

        return [$root, $root . '/' . $below];
    }

    /** @return list<string> paths below the area */
    private static function filesOf(NamedPicture $picture, string $root): array
    {
        $paths = [];
        foreach ($picture->folders() as $folder) {
            $names = is_dir($root . '/' . $folder) ? @scandir($root . '/' . $folder) : [];
            foreach ($names === false ? [] : $names as $name) {
                if ($picture->owns($name) && is_file($root . '/' . $folder . '/' . $name)) {
                    $paths[] = $folder . '/' . $name;
                }
            }
        }

        return $paths;
    }

    /** @param 'users'|'groups'|'uploads' $area */
    private function root(string $area): string
    {
        if ($this->roots === null) {
            $users       = MemberFolders::usersRoot();
            $uploads     = wp_upload_dir(null, false)['basedir'] ?? '';
            $this->roots = ['users' => $users, 'groups' => $users === '' ? '' : dirname($users) . '/groups', 'uploads' => rtrim(str_replace('\\', '/', (string) $uploads), '/')];
        }

        return $this->roots[$area];
    }

    /**
     * Pages keep a member's picture addresses for a while.
     *
     * @param list<NamedPicture> $pictures
     */
    private static function forgetAddresses(array $pictures): void
    {
        foreach ($pictures as $picture) {
            if ($picture->area === 'users' && $picture->kind !== 'photo') {
                PeepSoMediaCache::bust($picture->ownerId());
            }
        }
    }

    /**
     * @param self::RESTORED|self::GONE|self::NOT_FOUND|self::NOT_READY|self::FAILED $status
     * @return UndoResult
     */
    private static function undoAnswer(string $status, int $files = 0, int $gone = 0): array
    {
        return ['status' => $status, 'files' => $files, 'gone' => $gone];
    }

    /**
     * @param self::BLOCKED|self::ALREADY|self::NOT_CLEAR|self::NOT_FOUND|self::NOT_READY|self::TOO_MANY|self::FAILED $status
     * @return BlockResult
     */
    private static function blockAnswer(string $status, ?string $block = null, int $files = 0): array
    {
        return ['status' => $status, 'block' => $block, 'files' => $files];
    }
}
