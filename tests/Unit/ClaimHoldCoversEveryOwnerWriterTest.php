<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Tests\Support\GateOrder;
use PHPUnit\Framework\TestCase;

/**
 * Every place that writes the owner of a page, by name, and what a hold on
 * claiming means there. A new writer fails this test until somebody has
 * decided how it treats a held key and added it here.
 *
 * Source scan (comments removed). What a hold does is proved on a database in
 * ClaimHoldServiceIntegrationTest.
 */
final class ClaimHoldCoversEveryOwnerWriterTest extends TestCase
{
    private const SERVICE = 'app/Domain/Onchain/Services/ValidatorRelationshipService.php';

    /** writer => file => how many calls */
    private const WRITERS = [
        // claimByWallet(): the claim and its page row, after ClaimHolds::onProof().
        // bringOwnPageRowsAlong(): only the claiming member's own rows, in that same run.
        // Inside ClaimRepository: createExclusiveClaim(), listed next.
        'upsert' => ['app/Domain/Onchain/Repositories/ClaimRepository.php' => 1, self::SERVICE => 3],
        // Collections and their page rows; a hold is for validators.
        'createExclusiveClaim' => ['app/Domain/Core/REST/PagesEndpoint.php' => 1, 'app/Domain/Onchain/Services/ClaimService.php' => 1],
        // linkOwnerByStaff(): staff by hand, with the second-person rule.
        'writeRelationshipClaim' => [self::SERVICE => 1],
        // A page made later gets the row of a claim that already stands.
        'copyValidatorClaimToPage' => [self::SERVICE => 1],
        // A claim ended: the member's own page row moves to another claim of theirs that already stands.
        'pointMirrorAt' => ['app/Domain/Onchain/Repositories/ClaimRepository.php' => 1],
    ];

    /** @return array<string, string> file => code without comments */
    private static function app(): array
    {
        $root  = dirname(__DIR__, 2);
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/app', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $path         = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                $files[$path] = GateOrder::code($path);
            }
        }
        ksort($files);

        return $files;
    }

    public function testEveryWriterOfAnOwnerIsListed(): void
    {
        $app = self::app();
        self::assertGreaterThan(300, count($app), 'the scan reads the plugin');

        foreach (self::WRITERS as $writer => $expected) {
            $found = [];
            foreach ($app as $path => $code) {
                $calls = preg_match_all('/\b(?:ClaimRepository|self|static)::' . $writer . '\((?!\))/', $code);
                if ($calls > 0) {
                    $found[$path] = $calls;
                }
            }
            self::assertSame($expected, $found, $writer . '(): decide what a hold on claiming means at the new call, then list it here');
        }
    }

    /** The one way a wallet becomes the owner of a validator asks for a hold first, inside its locked run. */
    public function testTheWalletClaimAsksBeforeItWrites(): void
    {
        GateOrder::assertOrder(
            GateOrder::body(GateOrder::code(self::SERVICE), 'claimByWallet'),
            ['ClaimHolds::onProof(', 'ClaimRepository::revokeInTransaction(', 'ClaimRepository::upsert('],
            'claimByWallet()'
        );
    }

    /**
     * A Solana validator is held by its vote account and by a named owner
     * key. Its node key is not held, because nothing can claim with one: the
     * only relationship claim written is staff's. Whoever builds a node-key
     * proof has to hold that key too, and fails here until then.
     */
    public function testNothingClaimsWithANodeKey(): void
    {
        $app    = self::app();
        $caller = GateOrder::body($app[self::SERVICE], 'linkOwnerByStaff');
        self::assertStringContainsString("\$userId, 'validator', \$validatorId, 'operator', 'staff', \$staffId, '', 0,", $caller);

        $named = [];
        foreach ($app as $path => $code) {
            if (str_contains($code, "'solana_identity'")) {
                $named[] = $path;
            }
        }
        self::assertSame([
            'app/Domain/Core/Services/AdminValidatorReadService.php',   // reads: what staff see
            'app/Domain/Core/ValueObjects/OwnerVerification.php',       // reads: the page's mark
            'app/Domain/Onchain/Repositories/ClaimRepository.php',      // the method writeRelationshipClaim() would accept
            'app/Domain/Onchain/Services/ClaimReverifySweepService.php', // reads: never ended by the weekly check
            'app/Domain/Onchain/Services/ClaimService.php',             // reads: may be replaced by the owner key
        ], $named, 'a claim with a node key needs a hold on that key (ClaimKey, ClaimHolds, ClaimHoldService)');
    }
}
