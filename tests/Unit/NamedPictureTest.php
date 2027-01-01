<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Support\NamedPicture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which stored picture an address names, and which files are sizes of it. */
#[CoversClass(NamedPicture::class)]
final class NamedPictureTest extends TestCase
{
    private const PHOTO = '00112233445566778899aabbccddeeff';
    private const ROOT  = 'https://cms.bcc.test/wp-content/';

    /** @return array<string, array{string, string, int}> address, key, owner */
    public static function pictures(): array
    {
        $photo = 'users/7/photos/' . self::PHOTO;

        return [
            'a photo'                       => [self::ROOT . 'peepso/' . $photo . '.jpg', $photo, 7],
            'a small size of a photo'       => [self::ROOT . 'peepso/users/7/photos/thumbs/' . self::PHOTO . '_m_s.jpg', $photo, 7],
            'a photo in a community'        => [self::ROOT . 'peepso/groups/12/photos/' . self::PHOTO . '.gif', 'groups/12/photos/' . self::PHOTO, 12],
            'a profile picture'             => [self::ROOT . 'peepso/users/7/0a1b2c3d4e-avatar-full.jpg', 'users/7/0a1b2c3d4e-avatar', 7],
            'a profile cover'               => [self::ROOT . 'peepso/users/7/5f6e7d8c9b-cover-750.jpg?v=2', 'users/7/5f6e7d8c9b-cover', 7],
            'an upload'                     => [self::ROOT . 'uploads/2027/01/cover-0123456789abcdef.png', 'uploads/2027/01/cover-0123456789abcdef', 0],
            'a size of an upload'           => [self::ROOT . 'uploads/2027/01/cover-0123456789abcdef-300x200.png', 'uploads/2027/01/cover-0123456789abcdef', 0],
            'a validator logo'              => [self::ROOT . 'uploads/2027/01/validator-5-logo-300x300.png', 'uploads/2027/01/validator-5-logo', 0],
            'a second logo'                 => [self::ROOT . 'uploads/2027/01/validator-5-logo-1-300x300.png', 'uploads/2027/01/validator-5-logo-1', 0],
            'through the picture service'   => ['https://bcc.test/_next/image?url=' . rawurlencode(self::ROOT . 'peepso/' . $photo . '.jpg') . '&w=640&q=75', $photo, 7],
            'encoded twice'                 => [rawurlencode('https://bcc.test/_next/image?url=' . rawurlencode(self::ROOT . 'peepso/' . $photo . '.jpg')), $photo, 7],
            'in the middle of a sentence'   => ["It is here:\n" . self::ROOT . 'peepso/' . $photo . '.jpg, on a profile.', $photo, 7],
        ];
    }

    #[DataProvider('pictures')]
    public function testAnAddressNamesOnePicture(string $address, string $key, int $owner): void
    {
        $found = NamedPicture::allIn($address);

        self::assertCount(1, $found);
        self::assertSame($key, $found[0]->key());
        self::assertSame($owner, $found[0]->ownerId());
    }

    /** @return array<string, array{string}> */
    public static function others(): array
    {
        return [
            'a page'                  => ['https://bcc.test/u/somebody'],
            'another file of ours'    => [self::ROOT . 'uploads/2027/01/staking-guide.png'],
            'a theme file'            => [self::ROOT . 'themes/astra/screenshot.jpg'],
            'a default picture'       => [self::ROOT . 'peepso/avatars-svg/1.svg'],
            'a longer name'           => [self::ROOT . 'peepso/users/7/photos/' . self::PHOTO . 'a.jpg'],
            'a path that climbs'      => [self::ROOT . 'peepso/users/../../photos/' . self::PHOTO . '.jpg'],
            'a settings file'         => [self::ROOT . 'peepso/users/7/../../../wp-config.php'],
            'nothing'                 => [''],
        ];
    }

    #[DataProvider('others')]
    public function testOtherAddressesNameNone(string $address): void
    {
        self::assertSame([], NamedPicture::allIn($address));
    }

    public function testTwoSizesAreOnePictureAndTwoNamesAreTwo(): void
    {
        $one   = self::ROOT . 'peepso/users/7/photos/' . self::PHOTO . '.jpg ' . self::ROOT . 'peepso/users/7/photos/thumbs/' . self::PHOTO . '_l.jpg';
        $other = self::ROOT . 'peepso/users/8/0a1b2c3d4e-avatar.jpg';

        self::assertCount(1, NamedPicture::allIn($one));
        self::assertCount(2, NamedPicture::allIn($one . ' ' . $other));
    }

    public function testItOwnsItsSizesAndNothingElse(): void
    {
        $photo = NamedPicture::ofFile('users/7/photos/' . self::PHOTO . '.jpg');
        self::assertNotNull($photo);
        self::assertSame(['7/photos', '7/photos/thumbs', '7/photos/tmp'], $photo->folders());
        self::assertTrue($photo->owns(self::PHOTO . '.gif'));
        self::assertTrue($photo->owns(self::PHOTO . '_s_s.jpg'));
        self::assertFalse($photo->owns(self::PHOTO . 'b.jpg'));
        self::assertFalse($photo->owns('a' . self::PHOTO . '.jpg'));

        $avatar = NamedPicture::ofFile('users/7/0a1b2c3d4e-avatar.jpg');
        self::assertNotNull($avatar);
        self::assertTrue($avatar->owns('0a1b2c3d4e-avatar-orig.jpg'));
        self::assertFalse($avatar->owns('0a1b2c3d4e-cover.jpg'));

        $logo = NamedPicture::ofFile('uploads/2027/01/validator-5-logo.png');
        self::assertNotNull($logo);
        self::assertSame(['2027/01'], $logo->folders());
        self::assertTrue($logo->owns('validator-5-logo-150x150.png'));
        self::assertTrue($logo->owns('validator-5-logo-scaled.png'));
        self::assertFalse($logo->owns('validator-5-logo-1.png'));
        self::assertFalse($logo->owns('validator-50-logo.png'));
    }
}
