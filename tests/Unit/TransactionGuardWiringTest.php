<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * F-599 ratchet: every direct transaction start in bcc-trust asks the
 * connection first, through TransactionGuard.
 *
 *   - No START TRANSACTION / BEGIN / autocommit-off statement is written
 *     anywhere in app/, includes/ or the plugin root except
 *     TransactionGuard (after asking) and TransactionManager (its own run()).
 *   - Each listed start is guarded: begin() where nothing rolls back around
 *     it; otherwise mayStart() BEFORE the try whose catch rolls back, its
 *     null ("cannot say") handled there too, and start($startToken) inside
 *     it. A refusal or a "cannot say" handled inside that try would reach its
 *     ROLLBACK, which must never reach a transaction the site did not start.
 *   - The list is complete: a new guarded start must be added here, and
 *     TransactionGuard::start() is called only at the listed split sites
 *     (start() also refuses any token mayStart() did not just hand out).
 *   - The other direction: every method that must run inside a transaction
 *     asks the connection (TransactionGuard::inside()), not
 *     TransactionManager's counter. The counter is read only by the two
 *     listed conditionals, which are not guards, and that list is complete.
 *
 * Source pins, so a removed guard fails here at once; what each kind of site
 * does on a real server is TransactionGuardIntegrationTest's.
 */
#[CoversNothing]
final class TransactionGuardWiringTest extends TestCase
{
    /** The only files that may send a transaction start themselves. */
    private const ALLOWED = [
        'app/Domain/Core/Security/TransactionGuard.php',
        'app/Domain/Core/Security/TransactionManager.php',
    ];

    /**
     * Every direct start: file => [function => 'begin' | 'split'].
     * 'split' = mayStart() before the try, start() inside it.
     */
    private const SITES = [
        'app/Domain/Disputes/Repositories/DisputeRepository.php'        => ['cleanupForDeletedUser' => 'split'],
        'app/Domain/Disputes/Repositories/DisputeRepositorySupport.php' => ['beginTx' => 'begin'],
        'app/Domain/Onchain/Repositories/ChainCheckpointRepository.php' => ['addCuUsage' => 'split'],
        'app/Domain/Onchain/Repositories/ClaimRepository.php'           => ['purgeDisconnectedWallet' => 'split', 'revoke' => 'split'],
        'app/Domain/Onchain/Repositories/CollectionRepository.php'      => ['bulkUpsert' => 'split'],
        'app/Domain/Onchain/Repositories/DelegationRepository.php'      => ['replaceForWalletLink' => 'split'],
        'app/Domain/Onchain/Repositories/NftHoldingsRepository.php'     => ['ingestBatch' => 'split'],
        'app/Domain/Onchain/Repositories/ValidatorRepository.php'       => ['bulkUpsert' => 'split'],
        'app/Domain/Onchain/Repositories/WalletRepository.php'          => ['setPrimary' => 'begin'],
        'includes/database/retire-stargaze-chain.php'                   => ['bcc_trust_retire_stargaze_chain' => 'begin'],
    ];

    /** Every method that must run inside a transaction: file => functions. */
    private const REQUIRED = [
        'app/Domain/Core/Repositories/AttestationRepository.php'            => ['findActiveOneByAttestorTargetKind', 'nextOrderInTarget', 'insert', 'softRevoke', 'markReaffirmed'],
        'app/Domain/Core/Repositories/ScoreRepository.php'                  => ['save', 'applyVelocityCap'],
        'app/Domain/Core/Repositories/VoteRepository.php'                   => ['lockActiveForDispute', 'upsertRaw', 'deleteByDispute', 'deleteOneByDispute'],
        'app/Domain/Disputes/Repositories/DisputeDecisionRepository.php'    => ['insert'],
        'app/Domain/Disputes/Repositories/DisputeRepository.php'            => ['createDisputeInTransaction', 'aboutReviewOf', 'lockOpenAboutReviewOf', 'lockForDecision', 'lockUnfinishedWithoutDecision'],
        'app/Domain/Onchain/Repositories/ClaimRepository.php'               => ['revokeInTransaction', 'writeRelationshipClaim', 'teamRoleOnPageForUpdate', 'assertInRunTransaction'],
        'app/Domain/Onchain/Repositories/GateIdentityRepairRepository.php'  => ['requireTransaction'],
        'app/Domain/Onchain/Repositories/HallOwnershipRepairRepository.php' => ['assertInTransaction'],
        'app/Domain/Onchain/Repositories/WalletRepository.php'              => ['lockVerifiedLinkOrThrow'],
    ];

    /**
     * The only readers of TransactionManager's counter outside it, and why
     * they are not guards: file => function.
     *   - notifyUnlessInTransaction: TransactionManager's own "notify after
     *     commit" contract (run() callers notify after it returns).
     *   - readProvisioningRow: takes FOR UPDATE only inside a run(); a choice
     *     of lock, not a refusal.
     *   - deleteUnlinkedRow: calls run() itself and must be its outermost
     *     call. A transaction somebody else opened is refused by run().
     */
    private const COUNTER_READERS = [
        'app/Domain/Core/Repositories/UserInfoRepository.php'      => 'notifyUnlessInTransaction',
        'app/Domain/Onchain/Repositories/CollectionRepository.php' => 'readProvisioningRow',
        'app/Domain/Onchain/Repositories/SignalRepository.php'     => 'deleteUnlinkedRow',
    ];

    private static function root(): string
    {
        return dirname(__DIR__, 2) . '/';
    }

    /** @return list<string> plugin-relative paths of every PHP file in scope */
    private static function scope(): array
    {
        $files = [];
        foreach (['app', 'includes'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::root() . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f instanceof \SplFileInfo && $f->getExtension() === 'php') {
                    $files[] = str_replace('\\', '/', substr($f->getPathname(), strlen(self::root())));
                }
            }
        }
        foreach (glob(self::root() . '*.php') ?: [] as $f) {
            $files[] = basename($f);
        }
        sort($files);
        return $files;
    }

    /** Is this string literal (quotes stripped) a transaction start? */
    private static function isTransactionStart(string $literal): bool
    {
        $mod = '(READ\s+ONLY|READ\s+WRITE|WITH\s+CONSISTENT\s+SNAPSHOT)';
        return preg_match('/\A\s*START\s+TRANSACTION(\s+' . $mod . '(\s*,\s*' . $mod . ')*)?\s*;?\s*\z/i', $literal) === 1
            || preg_match('/\A\s*BEGIN(\s+WORK)?\s*;?\s*\z/i', $literal) === 1
            || preg_match('/\A\s*SET\s+(@@|SESSION\s+)?autocommit\s*=\s*(0|OFF)\b/i', $literal) === 1;
    }

    public function testNoTransactionIsStartedOutsideTheGuard(): void
    {
        $found = [];
        foreach (self::scope() as $rel) {
            $tokens = self::codeTokens($rel);
            foreach ($tokens as $i => $t) {
                if (!is_array($t) || !in_array($t[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                    continue;
                }
                $literal = $t[0] === T_CONSTANT_ENCAPSED_STRING ? substr($t[1], 1, -1) : $t[1];
                // Sent to the database: the first argument of a $wpdb call
                // (a log label like 'start transaction' is not a statement).
                $open = $tokens[$i - 1] ?? null;
                if ($t[0] === T_ENCAPSED_AND_WHITESPACE && $open === '"') {
                    $open = $tokens[$i - 2] ?? null;
                }
                $call = $tokens[$i - ($t[0] === T_ENCAPSED_AND_WHITESPACE ? 3 : 2)] ?? null;
                $sent = $open === '(' && is_array($call) && $call[0] === T_STRING
                    && in_array(strtolower($call[1]), ['query', 'get_var', 'get_row', 'get_col', 'get_results', 'prepare'], true);
                if ($sent && self::isTransactionStart($literal)) {
                    $found[$rel] = true;
                }
            }
        }

        self::assertSame(self::ALLOWED, array_values(array_intersect(self::ALLOWED, array_keys($found))), 'anti-vacuity: the scan sees the two allowed starts');
        self::assertSame([], array_values(array_diff(array_keys($found), self::ALLOWED)), 'a transaction start outside TransactionGuard: route it through TransactionGuard (and list it in SITES)');
    }

    /**
     * The file's tokens without comments or whitespace, re-indexed, so a
     * comment that names a call never counts as one.
     *
     * @return list<array{0: int, 1: string, 2: int}|string>
     */
    private static function codeTokens(string $rel): array
    {
        return array_values(array_filter(
            token_get_all((string) file_get_contents(self::root() . $rel)),
            static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)
        ));
    }

    /** The function's code (no comments, single-spaced), from `function name(` to its closing brace. */
    private static function body(string $rel, string $name): string
    {
        $tokens = self::codeTokens($rel);
        $n      = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) {
                continue;
            }
            $j = $i + 1;
            while ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                $j++;
            }
            if (!is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING || $tokens[$j][1] !== $name) {
                continue;
            }
            $k = $j;
            while ($k < $n && $tokens[$k] !== '{') {
                $k++;
            }
            $depth = 0;
            $out   = '';
            for (; $k < $n; $k++) {
                $t    = $tokens[$k];
                $out .= is_array($t) ? $t[1] : $t;
                if ($t === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                    $depth++;
                } elseif ($t === '}') {
                    $depth--;
                    if ($depth === 0) {
                        return $out;
                    }
                }
            }
        }
        self::fail("{$rel}: function {$name} not found");
    }

    public function testEveryListedStartIsGuarded(): void
    {
        foreach (self::SITES as $rel => $functions) {
            foreach ($functions as $name => $kind) {
                $body = self::body($rel, $name);
                $at   = "{$rel} {$name}()";

                // $body is compact code: no comments, no whitespace.
                $guard = '\\BCC\\Trust\\Core\\Security\\TransactionGuard';
                if ($kind === 'begin') {
                    self::assertStringContainsString($guard . '::begin(', $body, "{$at}: starts through TransactionGuard::begin()");
                    continue;
                }

                $may   = strpos($body, '$startToken=' . $guard . '::mayStart(__METHOD__);');
                $start = strpos($body, '!' . $guard . '::start($startToken)');
                self::assertNotFalse($may, "{$at}: keeps TransactionGuard::mayStart()'s token in \$startToken");
                self::assertNotFalse($start, "{$at}: starts through TransactionGuard::start(\$startToken)");
                self::assertLessThan($start, $may, "{$at}: asks before it starts");
                $null = strpos($body, 'if($startToken===null){', $may);
                self::assertNotFalse($null, "{$at}: handles a cannot-say answer (null) on its own");
                self::assertLessThan($start, $null, "{$at}: handles a cannot-say answer before it starts");

                $try = strrpos(substr($body, 0, $start), 'try{');
                if ($try !== false) {
                    self::assertLessThan($try, $may, "{$at}: mayStart() is asked BEFORE the try whose catch rolls back");
                    self::assertLessThan($try, $null, "{$at}: a cannot-say answer takes the failed path BEFORE that try, so nothing is rolled back");
                }
            }
        }
    }

    public function testTheListOfStartsIsComplete(): void
    {
        $expected = [];
        $starts   = [];
        foreach (self::SITES as $rel => $functions) {
            $expected[$rel] = count($functions);
            $split          = count(array_filter($functions, static fn (string $kind): bool => $kind === 'split'));
            if ($split > 0) {
                $starts[$rel] = $split;
            }
        }

        $actual       = [];
        $actualStarts = [];
        foreach (self::scope() as $rel) {
            if (in_array($rel, self::ALLOWED, true)) {
                continue;
            }
            $src = implode('', array_map(static fn ($t): string => is_array($t) ? $t[1] : $t, self::codeTokens($rel)));
            $n   = substr_count($src, 'TransactionGuard::begin(') + substr_count($src, 'TransactionGuard::mayStart(');
            if ($n > 0) {
                $actual[$rel] = $n;
            }
            $s = substr_count($src, 'TransactionGuard::start(');
            if ($s > 0) {
                $actualStarts[$rel] = $s;
            }
        }
        ksort($expected);
        ksort($actual);
        ksort($starts);
        ksort($actualStarts);

        self::assertSame($expected, $actual, 'every guarded start is listed in SITES, once');
        self::assertSame($starts, $actualStarts, 'TransactionGuard::start() is called once per split site and nowhere else');
    }

    /** The file's code (no comments, no whitespace) as one string. */
    private static function code(string $rel): string
    {
        return implode('', array_map(static fn ($t): string => is_array($t) ? $t[1] : $t, self::codeTokens($rel)));
    }

    public function testEveryTransactionRequiredMethodAsksTheConnection(): void
    {
        foreach (self::REQUIRED as $rel => $functions) {
            foreach ($functions as $name) {
                $body = self::body($rel, $name);
                self::assertStringContainsString('\\BCC\\Trust\\Core\\Security\\TransactionGuard::inside(', $body, "{$rel} {$name}(): asks TransactionGuard::inside()");
                self::assertStringNotContainsString('isInRunTransaction(', $body, "{$rel} {$name}(): not TransactionManager's counter");
            }
        }
    }

    public function testTheCounterIsReadOnlyByTheListedConditionals(): void
    {
        $readers = [];
        foreach (self::scope() as $rel) {
            if ($rel === 'app/Domain/Core/Security/TransactionManager.php') {
                continue;
            }
            $n = substr_count(self::code($rel), 'isInRunTransaction(');
            if ($n > 0) {
                $readers[$rel] = $n;
            }
        }
        ksort($readers);
        $expected = array_map(static fn (): int => 1, self::COUNTER_READERS);
        ksort($expected);
        self::assertSame($expected, $readers, 'a method that must run inside a transaction asks TransactionGuard::inside(), not the counter');

        foreach (self::COUNTER_READERS as $rel => $name) {
            self::assertStringContainsString('isInRunTransaction(', self::body($rel, $name), "{$rel}: the counter is read in {$name}()");
        }
    }

    public function testTheListOfTransactionRequiredMethodsIsComplete(): void
    {
        $expected = array_map('count', self::REQUIRED);
        ksort($expected);

        $actual = [];
        foreach (self::scope() as $rel) {
            if (in_array($rel, self::ALLOWED, true)) {
                continue;
            }
            $n = substr_count(self::code($rel), 'TransactionGuard::inside(');
            if ($n > 0) {
                $actual[$rel] = $n;
            }
        }
        ksort($actual);

        self::assertSame($expected, $actual, 'every TransactionGuard::inside() caller is listed in REQUIRED, once per method');
    }
}
