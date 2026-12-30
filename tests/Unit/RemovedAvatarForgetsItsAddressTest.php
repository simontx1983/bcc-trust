<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\REST\MyProfileEndpoint;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * DELETE /me/profile/avatar: the address of a removed picture is dropped
 * from the media cache at once, and a removal that did not happen is not
 * answered as a success.
 *
 * PeepSo's delete_avatar() deletes the files and keeps `peepso_avatar_hash`,
 * so none of the member fields that clear bcc-core's PeepSoMediaCache change.
 * It also reports nothing when a file stays. The PeepSoUser double below
 * works on real files in a temp folder, and the cache class is the real one.
 *
 * DELETE /me/profile/cover answers in the same way. PeepSo forgets a cover's
 * hash even when the file stays, so a failed removal has to bring it back.
 *
 * A success goes on to build the profile view-model, which needs far more of
 * WordPress than this harness has, so `null` here means "got past the
 * removal without an error answer".
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RemovedAvatarForgetsItsAddressTest extends TestCase
{
    private const USER = 7;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/suspension-gate-stubs.php';
        require_once CoreSibling::require('src/PeepSo/PeepSoMediaCache.php');
        eval(<<<'PHP'
            namespace BCC\Core\Log {
                final class Logger
                {
                    public static function error(string $message, array $context = []): void
                    {
                        $GLOBALS['__av']['errors'][] = [$message, $context];
                    }
                }
            }
            namespace {
                function wp_cache_delete($key, string $group = ''): bool
                {
                    $GLOBALS['__av']['cache_deleted'][] = "$group|$key";
                    return true;
                }
                function do_action(string $hook, ...$args): void
                {
                    $GLOBALS['__av']['cache_deleted'][] = $hook . '|' . implode(',', $args);
                }
                function update_user_meta(int $userId, string $key, $value): bool
                {
                    $GLOBALS['__bcc_susp_fixture']['user_meta'][$userId][$key] = $value;
                    return true;
                }
                final class PeepSoUser
                {
                    public static function get_instance(int $id): self { return new self(); }
                    public function get_image_dir(): string { return $GLOBALS['__av']['dir']; }
                    public function delete_avatar(): void
                    {
                        if ($GLOBALS['__av']['mode'] === 'throws') {
                            throw new \RuntimeException('simulated');
                        }
                        $this->unlink('*avatar*.jpg');
                    }
                    public function delete_cover_photo(): bool
                    {
                        $meta = &$GLOBALS['__bcc_susp_fixture']['user_meta'][7];
                        $hash = $meta['peepso_cover_hash'] ?? '';
                        $this->unlink($hash . '-cover*.jpg');
                        unset($meta['peepso_cover_hash']);
                        if ($GLOBALS['__av']['mode'] === 'throws') {
                            throw new \RuntimeException('simulated');
                        }
                        return true;
                    }
                    private function unlink(string $files): void
                    {
                        foreach (glob($this->get_image_dir() . $files) ?: [] as $file) {
                            if ($GLOBALS['__av']['mode'] !== basename($file)) {
                                unlink($file);
                            }
                        }
                    }
                }
            }
            PHP);
        $this->dir = sys_get_temp_dir() . '/bcc-avatar-' . bin2hex(random_bytes(6)) . '/';
        mkdir($this->dir);
        $GLOBALS['__av'] = ['dir' => $this->dir, 'mode' => 'ok', 'errors' => [], 'cache_deleted' => []];
        $GLOBALS['__bcc_susp_fixture'] = ['user_id' => self::USER, 'user_meta' => []];
        // The view-model stops at its first query.
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';

            /** @param array<int, mixed> $args */
            public function __call(string $name, array $args): never
            {
                throw new \RuntimeException('no database in unit tests');
            }
        };
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    private function picture(string $hash): void
    {
        $prefix = $hash === '' ? '' : $hash . '-';
        foreach (['avatar.jpg', 'avatar-full.jpg', 'avatar-orig.jpg'] as $name) {
            file_put_contents($this->dir . $prefix . $name, 'x');
        }
        $GLOBALS['__bcc_susp_fixture']['user_meta'][self::USER]['peepso_avatar_hash'] = $hash;
    }

    private function cover(string $hash): void
    {
        $prefix = $hash === '' ? '' : $hash . '-';
        foreach (['cover.jpg', 'cover-750.jpg'] as $name) {
            file_put_contents($this->dir . $prefix . $name, 'x');
        }
        $GLOBALS['__bcc_susp_fixture']['user_meta'][self::USER]['peepso_cover_hash'] = $hash;
    }

    private static function coverHash(): ?string
    {
        return $GLOBALS['__bcc_susp_fixture']['user_meta'][self::USER]['peepso_cover_hash'] ?? null;
    }

    /** @param 'deleteAvatar'|'deleteCover' $route */
    private static function remove(string $route = 'deleteAvatar'): ?\WP_REST_Response
    {
        try {
            $res = (new MyProfileEndpoint())->$route(new \WP_REST_Request());
        } catch (\Throwable $e) {
            return null; // reached the view-model
        }
        return $res;
    }

    private static function assertAddressForgotten(): void
    {
        $done = $GLOBALS['__av']['cache_deleted'];
        self::assertContains('bcc_core:user_media|avatar:' . self::USER, $done);
        // Pages that hold a copy are told after that, so a rebuild reads the default picture.
        self::assertSame('bcc_avatar_removed|' . self::USER, end($done));
    }

    public function testARemovedPictureIsForgottenAtOnce(): void
    {
        $this->picture('abc123');

        self::assertNull(self::remove(), 'no error answer');
        self::assertSame([], glob($this->dir . '*'));
        self::assertAddressForgotten();
        self::assertSame([], $GLOBALS['__av']['errors']);
    }

    public function testAMemberWithoutAPictureIsNotAnError(): void
    {
        self::assertNull(self::remove());
        self::assertAddressForgotten();
    }

    /** @return iterable<string, array{string, string}> hash, the file that stays */
    public static function filesThatStay(): iterable
    {
        yield 'the full size'            => ['abc123', 'abc123-avatar-full.jpg'];
        yield 'the small one'            => ['abc123', 'abc123-avatar.jpg'];
        yield 'the original'             => ['abc123', 'abc123-avatar-orig.jpg'];
        yield 'a picture without a hash' => ['', 'avatar-full.jpg'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('filesThatStay')]
    public function testAFileThatStaysIsAnError(string $hash, string $stays): void
    {
        $this->picture($hash);
        $GLOBALS['__av']['mode'] = $stays;

        self::assertRefused(self::remove());
    }

    public function testAnExceptionIsAnError(): void
    {
        $this->picture('abc123');
        $GLOBALS['__av']['mode'] = 'throws';

        self::assertRefused(self::remove());
    }

    public function testARemovedCoverIsGone(): void
    {
        $this->picture('abc123');
        $this->cover('def456');

        self::assertNull(self::remove('deleteCover'), 'no error answer');
        self::assertSame([], glob($this->dir . '*cover*'));
        self::assertCount(3, (array) glob($this->dir . '*avatar*'), 'the profile picture stays');
        self::assertNull(self::coverHash());
        self::assertContains('bcc_core:user_media|cover:' . self::USER, $GLOBALS['__av']['cache_deleted']);
        self::assertSame([], $GLOBALS['__av']['errors']);
    }

    public function testAMemberWithoutACoverIsNotAnError(): void
    {
        self::assertNull(self::remove('deleteCover'));
        self::assertNull(self::coverHash());
        self::assertSame([], $GLOBALS['__av']['errors']);
    }

    /** @return iterable<string, array{string}> */
    public static function coverFilesThatStay(): iterable
    {
        yield 'the full size' => ['def456-cover.jpg'];
        yield 'the small one' => ['def456-cover-750.jpg'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('coverFilesThatStay')]
    public function testACoverFileThatStaysIsAnErrorAndTheNextTryRemovesIt(string $stays): void
    {
        $this->cover('def456');
        $GLOBALS['__av']['mode'] = $stays;

        self::assertCoverRefused(self::remove('deleteCover'));
        self::assertSame('def456', self::coverHash());

        $GLOBALS['__av']['mode'] = 'ok';
        self::assertNull(self::remove('deleteCover'));
        self::assertSame([], glob($this->dir . '*'));
        self::assertNull(self::coverHash());
    }

    public function testACoverWithoutAHashThatStaysIsAnError(): void
    {
        $this->cover('');

        self::assertCoverRefused(self::remove('deleteCover'));
        self::assertNull(self::coverHash());
    }

    public function testAnExceptionWhileRemovingACoverIsAnError(): void
    {
        $this->cover('def456');
        $GLOBALS['__av']['mode'] = 'throws';

        self::assertCoverRefused(self::remove('deleteCover'));
        self::assertNull(self::coverHash(), 'no file is left to find');
    }

    private static function assertCoverRefused(?\WP_REST_Response $res): void
    {
        self::assertNotNull($res, 'a removal that did not happen is not a success');
        self::assertSame(500, $res->get_status());
        self::assertSame('bcc_internal_error', $res->get_data()['error']['code'] ?? null);
        self::assertStringContainsString('cover photo', $res->get_data()['error']['message'] ?? '');
        self::assertCount(1, $GLOBALS['__av']['errors'], 'logged once, as an error');
        self::assertContains('bcc_core:user_media|cover:' . self::USER, $GLOBALS['__av']['cache_deleted']);
    }

    private static function assertRefused(?\WP_REST_Response $res): void
    {
        self::assertNotNull($res, 'a removal that did not happen is not a success');
        self::assertSame(500, $res->get_status());
        self::assertSame('bcc_internal_error', $res->get_data()['error']['code'] ?? null);
        self::assertCount(1, $GLOBALS['__av']['errors'], 'logged once, as an error');
        self::assertAddressForgotten();
    }
}
