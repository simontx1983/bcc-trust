<?php
/**
 * PHPUnit bootstrap for bcc-trust unit tests.
 *
 * Deliberately minimal:
 *   - Defines ABSPATH so production files' "if (!defined('ABSPATH')) exit;"
 *     guard lets them parse when required in-process.
 *   - Loads the REAL plugin configuration (includes/config.php) so tests
 *     exercise the same constants production runs with — stubbed values let
 *     threshold changes ship untested.
 *   - Registers Composer's autoloader so PHPUnit itself can be loaded.
 *
 * No WordPress core is required. DB-dependent code is tested via in-namespace
 * stubs defined in individual test files (see DisputeResolverTest).
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/');
}

// S2: JwtToken mints and trusts tokens only while AUTH_KEY and AUTH_SALT are
// proper wp-config constants (SessionKeys). Throwaway test values, distinct
// from each other and from WordPress's placeholder; guarded, so a suite that
// defines its own first keeps them. SessionKeysTest covers the rule itself.
foreach (['AUTH_KEY' => 'bcc-unit-test-auth-key-throwaway', 'AUTH_SALT' => 'bcc-unit-test-auth-salt-throwaway'] as $name => $value) {
    if (!defined($name)) {
        define($name, $value);
    }
}

// The real configuration modules (trust-weights, scoring, tiers, ranks,
// limits, stoke, attestation, ...) — pure defines, WP-free, the same file
// production requires from bcc-trust.php. Loaded before any test file so a
// per-test `require_once` of an individual module dedupes and guarded
// per-test mirrors become no-ops against the real values.
require_once dirname(__DIR__) . '/includes/config.php';

require_once __DIR__ . '/../vendor/autoload.php';

// F-94: the single resolver for files in the bcc-core checkout beside this
// plugin — fails in CI, skips locally. No autoload-dev, so required here.
require_once __DIR__ . '/Support/CoreSibling.php';

// How wpdb answers a failed statement, shared by the $wpdb doubles.
require_once __DIR__ . '/Support/WpdbFailedStatement.php';

// F-461: bcc-core files loaded on demand. PostGroupFactsRepository needs two:
// the ProbesReads trait it reads through and GroupSyndicationGate, which owns
// the privacy-at-post meta key it selects. Every group gate (reports,
// comments, reactions, stoke, helpful-mark) reads through that repository, so
// dozens of suites load it. The third is Crypto\Bech32, the strict decoder
// every Cosmos address caller (CosmosFetcher, ClaimService, the tx-inclusion
// fetcher, NftCollectionIdentifier) now uses. The fourth and fifth are
// Wallet\ChallengeRepository, whose transactionState() TransactionManager::
// run() asks before starting or nesting a transaction, and DB\
// TransactionState, the connection probe it answers through. TransactionGuard
// (F-599) asks the same probe before every direct START TRANSACTION; a suite
// reaching a guarded start drives it through its $wpdb double
// (tests/Support/TxProbeAnswers.php). Resolved through CoreSibling, so a
// missing sibling FAILS the test in CI and SKIPS it locally, exactly like a
// per-test require. Narrow on purpose: only these eight (stubbed by no suite);
// every other bcc-core file is still required explicitly.
spl_autoload_register(static function (string $class): void {
    $files = [
        'BCC\\Core\\Repositories\\ProbesReads'   => 'src/Repositories/ProbesReads.php',
        'BCC\\Core\\Feed\\GroupSyndicationGate'  => 'src/Feed/GroupSyndicationGate.php',
        'BCC\\Core\\Crypto\\Bech32'              => 'src/Crypto/Bech32.php',
        'BCC\\Core\\Wallet\\ChallengeRepository' => 'src/Wallet/ChallengeRepository.php',
        'BCC\\Core\\DB\\TransactionState'        => 'src/DB/TransactionState.php',
        'BCC\\Core\\Media\\ImageNormaliser'      => 'src/Media/ImageNormaliser.php',
        'BCC\\Core\\Media\\MemberFileRemover'    => 'src/Media/MemberFileRemover.php',
        'BCC\\Core\\Media\\MemberFolders'        => 'src/Media/MemberFolders.php',
    ];
    if (isset($files[$class])) {
        require_once \BCC\Trust\Tests\Support\CoreSibling::require($files[$class]);
    }
});

require_once __DIR__ . '/Support/PostGroupFactsWpdb.php';
require_once __DIR__ . '/Support/GateOrder.php';
require_once __DIR__ . '/Support/EngagementWriteRoutes.php';
require_once __DIR__ . '/Support/BootFileScope.php';
require_once __DIR__ . '/Support/TxProbeAnswers.php';
// A trait a suite `use`s in its CLASS body, so it must exist before the
// class is declared - a per-test require in setUp() runs too late.
require_once __DIR__ . '/Support/PageListCardHarness.php';

// F-460 / F-463: group privacy comes from bcc-core's PeepSoGroupPrivacy, and
// a group's kind, trust weighting and trust minimum from its
// PostMetaRepository. This unit suite does not autoload bcc-core, so doubles
// answer from each test's meta stubs (or explicit answers); see the files.
// An autoloader, not a declaration: a suite that wants core's REAL class
// requires it through CoreSibling before first use and gets it. The
// integration suite loads the real classes.
spl_autoload_register(static function (string $class): void {
    $doubles = [
        'BCC\\Core\\Repositories\\PeepSoGroupPrivacy' => '/Stubs/core-group-privacy-double.php',
        'BCC\\Core\\Repositories\\PostMetaRepository' => '/Stubs/core-post-meta-double.php',
    ];
    if (isset($doubles[$class])) {
        require_once __DIR__ . $doubles[$class];
    }
});

// Namespace-scoped WP shims for CronService's schedule self-healing, plus the
// bcc-core collaborators it calls by fully-qualified name.
//
// Loaded here rather than from the test file on purpose: PHPUnit loads every
// test into one process, so a shim declared in a test file only wins if that
// file loads first. `apply_filters` in BCC\Trust\Core\Services and
// `AdvisoryLock` are each already declared by several suites, and alphabetical
// load order is not a contract. The defaults match what those suites already
// assume, so this makes the harness deterministic without changing behaviour.
require_once __DIR__ . '/Stubs/cron-schedule-stubs.php';

// PrivacySettings reads through bcc-core's UserMetaRepository, which
// queries `$wpdb` directly, and unit suites drive privacy flags with
// get_user_meta() shims. So every unit process can autoload a double that
// reads through those same shims (see the file). An autoloader, not a
// declaration: a suite that wants core's real class requires it through
// CoreSibling before first use and gets it.
spl_autoload_register(static function (string $class): void {
    if ($class === 'BCC\\Core\\Repositories\\UserMetaRepository') {
        require_once __DIR__ . '/Stubs/user-meta-repository-double.php';
    }
});

// Global `wp_json_encode`, declared here for the same load-order reason as
// the shims above — and with WordPress's real signature.
//
// Three Stubs/ files already declare a guarded mirror, but one of them is
// `wp_json_encode($data): string`, which coerces a json_encode() FAILURE into
// the empty string. Any suite that happened to load that file first would make
// an encoding failure look like a successful encode of "" — which is precisely
// the distinction AuditMeta exists to preserve. Declaring the faithful version
// first makes all three guarded mirrors no-ops and removes the load-order
// dependency, exactly as the cron-schedule shims above do.
//
// Faithful to core in the way that matters here: json_encode's `false` on an
// unencodable value is returned as `false`, not swallowed. Core additionally
// retries once after repairing invalid UTF-8; production callers therefore see
// FEWER failures than this shim, never more, so a test that passes here cannot
// be hiding a production failure.
if (!function_exists('wp_json_encode')) {
    /**
     * @param  mixed $data
     * @return string|false
     */
    function wp_json_encode($data, int $options = 0, int $depth = 512)
    {
        return json_encode($data, $options, $depth);
    }
}
