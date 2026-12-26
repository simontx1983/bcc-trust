<?php
/**
 * A SERVER problem must never be reported as a WALLET problem.
 *
 * `mapClaimFailure()` special-cased only `needs_wallet` and
 * `already_claimed`; everything else fell through to 403 "Your connected
 * wallet does not match the operator for this entity." So an advisory-lock
 * timeout (two quick clicks on Claim), a failed write, or a transient DB
 * error told a legitimate operator their wallet was wrong — and the
 * plausible reaction to that is to unlink a correct wallet or give up.
 *
 * These cases pin the mapping, in both directions: the transient and
 * not-found cases must NOT be 403, and a genuine mismatch must STILL be 403.
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(\BCC\Trust\Core\REST\PagesEndpoint::class)]
final class ClaimFailureMappingTest extends TestCase
{
    private const SRC = 'app/Domain/Core/REST/PagesEndpoint.php';

    private static function source(string $rel): string
    {
        $path = dirname(__DIR__, 2) . '/' . $rel;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /**
     * mapClaimFailure()'s body: from its signature to the next method.
     * (A fixed-length slice silently cut off the 403 default once a branch
     * was added — F-303.)
     */
    private static function mapperBody(string $src): string
    {
        $at = strpos($src, 'private static function mapClaimFailure(');
        self::assertNotFalse($at, 'mapClaimFailure is gone');
        $end = strpos($src, 'private static function ', $at + 10);
        self::assertNotFalse($end, 'mapClaimFailure is the last method; bound the slice another way');

        return substr($src, $at, $end - $at);
    }

    /**
     * The mapping table, asserted against the real method body.
     *
     * `mapClaimFailure()` is private static and builds a WP_REST_Response,
     * so a reflective invoke would need the whole REST stack. The method is
     * a pure match on one array key, so the branch set is what matters: each
     * sentinel must appear with its own status, and the four must be distinct.
     */
    public function testEachFailureKindMapsToItsOwnStatus(): void
    {
        $body = self::mapperBody(self::source(self::SRC));

        // Pre-existing branches, unchanged.
        self::assertStringContainsString("'needs_wallet'", $body);
        self::assertStringContainsString('412', $body);
        self::assertStringContainsString("=== 'already_claimed'", $body);
        self::assertStringContainsString('409', $body);

        // The branches this fix adds.
        self::assertStringContainsString("=== 'transient'", $body, 'a transient failure has no branch');
        self::assertStringContainsString('503', $body, 'a transient failure must be retryable');
        self::assertStringContainsString("=== 'entity_not_found'", $body, 'a missing entity has no branch');
        self::assertStringContainsString('404', $body);

        // F-303: a holder is refused with its OWN message, never "does not match".
        self::assertStringContainsString("=== 'holder_not_owner'", $body, 'a holder refusal has no branch');
        self::assertStringContainsString("Holding an NFT doesn't make you this collection's creator.", $body);

        // And the mismatch default survives — this fix must not swallow it.
        self::assertStringContainsString('403', $body);
        self::assertStringContainsString('does not match the operator', $body);
    }

    /**
     * ⚠ The ordering that makes it work: both new branches must sit BEFORE
     * the 403 default, or they are unreachable and the bug is unchanged.
     */
    /**
     * The Solana owner-key match (rev 3.13 §3): its own rate limits are a 429,
     * and an owner key the chain could not settle is the same retryable 503
     * and reason as a collection creator's, in its own words. Neither is
     * ever "your wallet does not match".
     */
    public function testTheOwnerKeyRefusalsMapBeforeTheMismatchDefault(): void
    {
        $body    = self::mapperBody(self::source(self::SRC));
        $limited = strpos($body, '=== ClaimService::ERROR_RATE_LIMITED');
        $ownerKey = strpos($body, '=== ClaimService::ERROR_OWNER_KEY_UNAVAILABLE');
        $default = strpos($body, 'does not match the operator');

        self::assertNotFalse($limited, 'the owner-key rate limit has no branch');
        self::assertNotFalse($default);
        self::assertLessThan($default, $limited, 'the rate-limit branch is unreachable');
        self::assertNotFalse($ownerKey, 'the owner-key outage has no branch');
        self::assertLessThan($default, $ownerKey, 'the owner-key outage branch is unreachable');
        self::assertStringContainsString("'bcc_rate_limited'", $body);
        self::assertStringContainsString('429', $body);
        self::assertStringContainsString("We couldn't check this validator's owner key on-chain right now. Try again in a few minutes.", $body, 'the endpoint words the owner-key 503 itself');

        $service = self::source('app/Domain/Onchain/Services/ClaimService.php');
        self::assertStringContainsString("We couldn't check this validator's owner key on-chain right now. Try again in a few minutes.", $service);
    }

    public function testTheNewBranchesPrecedeTheMismatchDefault(): void
    {
        $body = self::mapperBody(self::source(self::SRC));

        $transient = strpos($body, "=== 'transient'");
        $notFound  = strpos($body, "=== 'entity_not_found'");
        $holder    = strpos($body, "=== 'holder_not_owner'");
        $default   = strpos($body, 'does not match the operator');

        self::assertNotFalse($transient);
        self::assertNotFalse($notFound);
        self::assertNotFalse($holder);
        self::assertNotFalse($default);
        self::assertLessThan($default, $transient, 'the transient branch is unreachable');
        self::assertLessThan($default, $notFound, 'the not-found branch is unreachable');
        self::assertLessThan($default, $holder, 'the holder branch is unreachable');

        // v1.127: the service's suspension refusal maps to reason `suspended`,
        // never to the wallet-mismatch default.
        $suspended = strpos($body, "=== 'suspended'");
        self::assertNotFalse($suspended, 'the service suspension refusal has no branch');
        self::assertLessThan($default, $suspended, 'the suspension branch is unreachable');
        self::assertStringContainsString("['reason' => 'not_operator']", $body, 'the default names its cause');

        // F-339: a Solana creator the chain could not settle is never
        // "your wallet does not match" — an outage is 503, an unprovable
        // creator 403, each with its own reason, both before the default.
        $unavailable = strpos($body, "=== 'verification_unavailable'");
        $unverifiable = strpos($body, "=== 'creator_unverifiable'");
        self::assertNotFalse($unavailable, 'the verification-unavailable outcome has no branch');
        self::assertNotFalse($unverifiable, 'the creator-unverifiable outcome has no branch');
        self::assertLessThan($default, $unavailable);
        self::assertLessThan($default, $unverifiable);
        self::assertStringContainsString("['reason' => 'verification_unavailable']", $body);
        self::assertStringContainsString("['reason' => 'creator_unverifiable']", $body);
    }

    /**
     * The sentinels are only useful if the producers actually set them.
     * Each transient failure site must carry `'error' => 'transient'`.
     */
    public function testTheProducersTagTheirTransientFailures(): void
    {
        $repo    = self::source('app/Domain/Onchain/Repositories/ClaimRepository.php');
        $service = self::source('app/Domain/Onchain/Services/ClaimService.php');

        // Lock timeout, write failure and caught DB error — all server-side.
        self::assertStringContainsString("'error' => 'transient', 'message' => 'Could not acquire claim lock", $repo);
        // The write that fails is run by ClaimNeedsItsWalletIntegrationTest.
        self::assertStringContainsString("throw new \RuntimeException('claim write failed: '", $repo);
        self::assertStringContainsString("'error'   => 'transient',", $repo);

        // F-303: the holder upsert (and its transient producer) is gone from
        // the service; a holder result now carries its own refusal sentinel.
        self::assertStringContainsString("'error'   => 'holder_not_owner',", $service);

        // A missing entity is NOT transient — it gets its own sentinel.
        self::assertStringContainsString("'error' => 'entity_not_found'", $service);
        self::assertStringNotContainsString("'error' => 'transient', 'message' => 'Entity not found.'", $service);
    }

    /**
     * ⚠ Anti-vacuity: prove the slice this test reads is really the method
     * body and not an empty string or the whole file, either of which would
     * make every assertion above pass or fail for the wrong reason.
     */
    public function testTheSliceUnderTestIsTheMethodBody(): void
    {
        $src  = self::source(self::SRC);
        $body = self::mapperBody($src);

        self::assertNotSame('', trim($body));
        self::assertLessThan(strlen($src), strlen($body), 'the slice is the whole file');
        self::assertStringContainsString('ApiResponse::error', $body, 'the slice is not the mapper');
    }
}
