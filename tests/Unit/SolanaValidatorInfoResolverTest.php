<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Services\SolanaValidatorInfoResolver as Resolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which published addresses are worth handing to the downloader. The Keybase
 * fallback runs over the wire in
 * {@see \BCC\Trust\Tests\Integration\SolanaValidatorLogoIntegrationTest}.
 */
#[CoversClass(Resolver::class)]
final class SolanaValidatorInfoResolverTest extends TestCase
{
    /** @return array<string, array{string, bool}> */
    public static function addresses(): array
    {
        return [
            'https'               => ['https://a.example/i.png', true],
            'upper case scheme'   => ['HTTPS://a.example/i.png', true],
            'standard port named' => ['https://a.example:443/i.png', true],
            'plain http'          => ['http://a.example/i.png', false],
            'another port'        => ['https://a.example:8443/i.png', false],
            'user in address'     => ['https://someone@a.example/i.png', false],
            'password in address' => ['https://a:b@a.example/i.png', false],
            'no host'             => ['https:///i.png', false],
            'data address'        => ['data:image/png;base64,AAAA', false],
            'file address'        => ['file:///etc/hosts', false],
            'no scheme'           => ['a.example/i.png', false],
            'empty'               => ['', false],
        ];
    }

    #[DataProvider('addresses')]
    public function testOnlyHttpsOnTheStandardPortIsFetchable(string $url, bool $fetchable): void
    {
        self::assertSame($fetchable, Resolver::isFetchableUrl($url));
    }

    public function testResolvesThePublishedIconAndNothingForAnUnknownValidator(): void
    {
        $resolver = new Resolver(['IdA' => ['icon' => 'https://a.example/i.png', 'keybase' => 'alice']]);

        self::assertSame('https://a.example/i.png', $resolver->resolveImageUrl('IdA'));
        self::assertNull($resolver->resolveImageUrl('IdB'));
    }

    public function testWhatIsRecordedAsTried(): void
    {
        $resolver = new Resolver([
            'IdA' => ['icon' => 'http://a.example/i.png', 'keybase' => 'alice'],
            'IdB' => ['icon' => '', 'keybase' => 'bob'],
        ]);

        self::assertSame('http://a.example/i.png', $resolver->sourceKey('IdA'));
        self::assertSame('keybase:bob', $resolver->sourceKey('IdB'));
    }
}
