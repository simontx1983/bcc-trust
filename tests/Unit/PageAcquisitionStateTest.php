<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\ValueObjects\PageAcquisitionState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PageAcquisitionStateTest extends TestCase
{
    public static function state(?int $owner = 41, string $token = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'): array
    {
        return ['version' => 1, 'state' => 'current', 'owner_user_id' => $owner,
            'binding_hash' => str_repeat('b', 64), 'token' => $token];
    }

    public function testCanonicalPositiveAndConfirmedUnclaimedValuesRoundTrip(): void
    {
        foreach ([self::state(), self::state(null)] as $state) {
            $raw = json_encode($state, JSON_THROW_ON_ERROR);
            self::assertSame($raw, PageAcquisitionState::encode($state));
            self::assertSame($state, PageAcquisitionState::decode($raw));
        }
    }

    public function testInvalidatedStateCannotBeConfusedWithConfirmedUnclaimed(): void
    {
        $state = array_replace(self::state(null), ['state' => 'invalidated']);
        self::assertSame($state, PageAcquisitionState::decode(json_encode($state, JSON_THROW_ON_ERROR)));
    }

    #[DataProvider('invalidRaw')]
    public function testNoncanonicalOrMalformedBytesAreRefused(string $raw): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PageAcquisitionState::decode($raw);
    }

    public static function invalidRaw(): iterable
    {
        $state = self::state();
        $raw = json_encode($state, JSON_THROW_ON_ERROR);
        yield 'empty' => [''];
        yield 'oversized' => [str_repeat(' ', 513)];
        yield 'invalid JSON' => ['{'];
        yield 'list' => ['[]'];
        yield 'extra field' => [json_encode($state + ['extra' => true], JSON_THROW_ON_ERROR)];
        yield 'wrong order' => [json_encode(array_reverse($state, true), JSON_THROW_ON_ERROR)];
        yield 'duplicate key' => [str_replace('"owner_user_id":41', '"owner_user_id":99,"owner_user_id":41', $raw)];
        yield 'space-normalized' => [' ' . $raw];
        foreach (['version' => 2, 'state' => 'unknown', 'owner_user_id' => 0,
            'binding_hash' => str_repeat('B', 64), 'token' => str_repeat('g', 32)] as $key => $value) {
            yield $key => [json_encode(array_replace($state, [$key => $value]), JSON_THROW_ON_ERROR)];
        }
        foreach (['41', 41.0, false, -1] as $index => $owner) {
            yield 'invalid owner ' . $index => [json_encode(array_replace($state, ['owner_user_id' => $owner]), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)];
        }
        yield 'missing owner' => [json_encode(array_diff_key($state, ['owner_user_id' => true]), JSON_THROW_ON_ERROR)];
    }
}
