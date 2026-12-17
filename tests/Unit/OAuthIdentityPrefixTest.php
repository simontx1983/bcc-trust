<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Repositories\OAuthIdentityRepository;
use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\Services\OAuthIdentity;
use PHPUnit\Framework\TestCase;

/**
 * The two user-meta key families of a sign-in identity must stay apart:
 * AuthSupport::META_OAUTH_PREFIX means "signed up or linked by an OAuth
 * sign-in" to its readers (the pending-signup reclaim, the wallet-signup
 * email release), and the bound marker of a Connect is a different fact.
 */
final class OAuthIdentityPrefixTest extends TestCase
{
    public function testTheIdentityServiceReadsTheSameSignInPrefixAuthSupportWrites(): void
    {
        self::assertSame(AuthSupport::META_OAUTH_PREFIX, OAuthIdentity::META_PREFIX);
    }

    public function testTheBoundMarkerIsNotUnderTheSignInPrefix(): void
    {
        self::assertFalse(str_starts_with(OAuthIdentityRepository::BOUND_PREFIX, AuthSupport::META_OAUTH_PREFIX));
        self::assertNotSame('', OAuthIdentityRepository::BOUND_PREFIX);
    }

    public function testNoSignInLinkKeyIsUnderTheBoundMarker(): void
    {
        foreach (['google', 'github', 'twitter'] as $provider) {
            self::assertFalse(str_starts_with(AuthSupport::META_OAUTH_PREFIX . $provider, OAuthIdentityRepository::BOUND_PREFIX));
            self::assertFalse(str_starts_with(OAuthIdentityRepository::BOUND_PREFIX . $provider, AuthSupport::META_OAUTH_PREFIX));
        }
    }
}
