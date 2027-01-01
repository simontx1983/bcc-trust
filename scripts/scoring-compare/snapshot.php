<?php

/**
 * Prints what ONE copy of the plugin calculates for a fixed set of made-up
 * members and pages, as JSON: label => result. Run by run.php, never alone.
 *
 *   php snapshot.php <plugin folder> [<config name>[<list key>]=<php literal>]
 *
 * The second argument sets one config number to another value first. That is
 * how run.php proves that the number is really read from config.
 */

declare(strict_types=1);

use BCC\Trust\Core\Repositories as Repo;
use BCC\Trust\Core\Services as Svc;
use BCC\Trust\Core\Security\RateLimiter;
use BCC\Trust\ScoringCompare\Answers;
use const BCC\Trust\ScoringCompare\NOW;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

error_reporting(E_ALL);
ini_set('display_errors', 'stderr');
ini_set('serialize_precision', '17');
date_default_timezone_set('UTC');

$root = rtrim($argv[1] ?? '', '/\\');
if (!is_file($root . '/includes/config.php')) {
    fwrite(STDERR, "no plugin in '{$root}'\n");
    exit(2);
}

define('ABSPATH', $root . '/');
define('DAY_IN_SECONDS', 86400);
define('HOUR_IN_SECONDS', 3600);
define('MINUTE_IN_SECONDS', 60);

require __DIR__ . '/doubles.php';

// The numbers bcc-trust.php sets before it loads the config folder.
foreach (['BCC_ONCHAIN_MAX_TOTAL_BONUS'] as $name) {
    if (preg_match("/define\('{$name}',\s*([0-9.]+)\)/", (string) file_get_contents($root . '/bcc-trust.php'), $m)) {
        define($name, str_contains($m[1], '.') ? (float) $m[1] : (int) $m[1]);
    }
}

// Changed number: set it first; the config file's own define() of the same
// name then does nothing except warn, and only that warning is silenced.
if (isset($argv[2])) {
    [$name, $literal] = explode('=', $argv[2], 2);
    define($name, json_decode($literal, true, 16, JSON_THROW_ON_ERROR));
    set_error_handler(static fn (int $no, string $text): bool => str_contains($text, "Constant {$name} already defined"));
}
require $root . '/includes/config.php';
restore_error_handler();
require $root . '/vendor/autoload.php';

/** @var array<string, string> $out */
$out = [];
$put = static function (string $label, mixed $value) use (&$out): void {
    if (isset($out[$label])) {
        throw new LogicException("label used twice: {$label}");
    }
    // var_export keeps 5 and 5.0 apart; json_encode would not. Line ends only
    // say how the folder was checked out.
    $out[$label] = str_replace("\r", '', var_export($value, true));
};
$with = static function (array $answers): void {
    Answers::$values = $answers;
};
$ago = static fn (int $days, int $seconds = 0): string => gmdate('Y-m-d H:i:s', NOW - $days * 86400 - $seconds);
$now = (new DateTimeImmutable('@' . NOW))->setTimezone(new DateTimeZone('UTC'));

// Every day up to six years: each border is in here with both neighbours.
$days = range(0, 2200);

// ── The score and its tier ────────────────────────────────────────────────
foreach ([0.0, 0.1, 1.0, 7.5, 12.25, 25.0, 60.0] as $up) {
    foreach ([0.0, 0.3, 5.0, 40.0] as $down) {
        foreach ([[0.0, 0.0, 0.0, 0.0], [20.0, 0.0, 0.0, 20.0], [4.8, 6.4, -5.0, 3.33]] as $i => [$chain, $help, $penalty, $vouch]) {
            $put("score {$up}/{$down}/{$i}", Svc\TrustScoreService::compute($up, $down, $chain, $help, $penalty, $vouch));
            $put("score without wallets {$up}/{$down}/{$i}", Svc\TrustScoreService::computeNative($up, $down, $help, $penalty, $vouch));
        }
    }
}
for ($s = 0; $s <= 1000; $s++) {
    foreach ([true, false] as $eligible) {
        $put('tier ' . $s / 10 . ($eligible ? '' : ' not elite'), Svc\TrustScoreService::tierFor($s / 10, $s / 10, $eligible));
    }
    $put('tier, wallets carry it ' . $s / 10, Svc\TrustScoreService::tierFor(95.0, $s / 10, true));
}
$put('score as SQL', Svc\TrustScoreService::formulaSql());
$put('score without wallets as SQL', Svc\TrustScoreService::nativeFormulaSql());
$put('tier as SQL', Svc\TrustScoreService::tierSql('total_score'));

// ── Elite requirements ────────────────────────────────────────────────────
$elite = new Svc\EliteEligibilityService(new Repo\ScoreRepository(), new Repo\AttestationRepository());
foreach (range(0, 12) as $supporters) {
    $with(['supporters' => $supporters, 'created' => $ago(500)]);
    $elite->recomputeFor(9);
    $put("elite, supporters {$supporters}", Answers::get('elite'));
}
foreach (range(0, 400) as $d) {
    $with(['supporters' => 50, 'created' => $ago($d)]);
    $elite->recomputeFor(9);
    $put("elite, page age {$d}", Answers::get('elite'));
    $with(['supporters' => 50, 'created' => $ago(900), 'upheld' => $ago($d, -5)]);
    $elite->recomputeFor(9);
    $put("elite, lost dispute {$d} days ago", Answers::get('elite'));
}

// ── Vouches and backs ─────────────────────────────────────────────────────
$vouches = new Repo\AttestationRepository();
$fading  = new Svc\DecayResolver();
$wallets = new Svc\WalletAgeWeighter();
$newPage = new Svc\NewEntityReputationVelocityCap();
foreach ($days as $d) {
    $put("fading {$d}", Svc\DecayResolver::factorForAgeDays($d));
    // One second before and after the full day: which side a border is on.
    foreach ([-1, 0, 1] as $s) {
        $with(['wallet' => $ago($d, $s), 'created' => $ago($d, $s)]);
        $put("wallet age {$d}/{$s}", $wallets->weightFor(5));
        $put("fading from a date {$d}/{$s}", $fading->decayedWeight(1.5, new DateTimeImmutable($ago($d, $s)), $now));
        if ($d <= 200) {
            foreach ([30, 49, 50, 51, 52, 90] as $score) {
                $put("new page {$d}/{$s}/{$score}", $newPage->cap(9, $score));
            }
        }
    }
}
$put('fading below zero', Svc\DecayResolver::factorForAgeDays(-3));
$put('fading as SQL', Svc\DecayResolver::decayedWeightSqlExpression());
$with(['wallet' => null]);
$put('no wallet', $wallets->weightFor(5));
$put('no member', $wallets->weightFor(0));
$with(['wallet' => 'nonsense']);
$put('unreadable wallet date', $wallets->weightFor(5));

$mutual = new Svc\ReciprocityPenaltyResolver($vouches);
$circle = new Svc\CohortOverlapDampener($vouches);
$filer  = new Svc\MetaDisputeFilerEligibility($vouches);
foreach ([true, false] as $yes) {
    $with(['mutual' => $yes]);
    $put('mutual ' . (int) $yes, $mutual->weightFor(5, 'user_profile', 6));
    $put('mutual, stored ' . (int) $yes, Svc\ReciprocityPenaltyResolver::multiplierFor($yes));
}
foreach (range(0, 100) as $shared) {
    $with(['cohort' => 100, 'overlap' => $shared]);
    $put("circle {$shared}", [$circle->weightFor(5, 'user_profile', 6), Svc\CohortOverlapDampener::isHighOverlap($shared / 100), $filer->canFile(5, 6)]);
}

$quiet = new Svc\DormancyDetector($vouches, new \BCC\Trust\Rank\Repositories\LoginDaysRepository());
foreach (range(0, 200) as $d) {
    $with(['last_login' => substr($ago($d), 0, 10)]);
    $put("inactive, last seen {$d}", $quiet->isDormant(5));
    $with(['last_login' => substr($ago(900), 0, 10), 'last_act' => $ago($d)]);
    $put("inactive, last vouch {$d}", $quiet->isDormant(5));
}

// What a page or member gets from all its vouches.
$total = new Svc\AttestationScoreSynthesis(
    $vouches,
    new Repo\ReputationRepository(),
    new Repo\ScoreRepository(),
    (new ReflectionClass(Svc\MemberSelfPageService::class))->newInstanceWithoutConstructor(),
    new Svc\Vote\VoteWeightCalculator(\BCC\Trust\Core\Plugin::instance()->rankScoringConfig())
);
foreach ([1, 2, 3, 4, 5, 8, 20, 40, 120] as $count) {
    foreach ([0, 3, $count] as $elites) {
        foreach ([1, 30, 60, 61, 62, 400] as $age) {
            foreach (['user_profile', 'validator_card'] as $kind) {
                $rows = $tiers = [];
                for ($i = 1; $i <= $count; $i++) {
                    $rows[] = (object) [
                        'attestor_user_id' => $i,
                        'weight_at_time'   => [1.0, 0.75, 0.5][$i % 3],
                        'giver_joined_at'  => $ago(20 * $i),
                        'created_at'       => $ago(13 * $i),
                        'reaffirmed_at'    => $i % 4 === 0 ? $ago($i) : null,
                    ];
                    $tiers[$i] = $i <= $elites ? 'elite' : 'neutral';
                }
                $with(['vouches' => $rows, 'tiers' => $tiers, 'created' => $ago($age)]);
                $out["vouches {$count}, elite {$elites}, {$kind} {$age} days old"] = var_export($total->synthesize($kind, 9, $now), true);
            }
        }
    }
}

// Reliability: the label and what it is built from.
$label   = new Svc\ReliabilityStandingComputer($vouches, new Repo\AttestorReliabilityCacheRepository());
foreach (range(0, 40) as $casts) {
    foreach ([30, 89, 90, 91, 92, 364, 365, 366, 367, 2000] as $d) {
        $with(['casts' => $casts, 'wallet' => $ago($d)]);
        $put("reliability label {$casts} vouches, wallet {$d} days", $label->compute(5));
    }
}
$judge = new Svc\AttestationOutcomeClassifier($vouches);
foreach (['REJECTED', 'ACCEPTED', null] as $verdict) {
    foreach ([0, 1] as $others) {
        foreach ([1, 4, 5, 6, 20, 21, 40] as $place) {
            foreach ([2, 5, 6, 9, 30] as $backs) {
                $rows = [];
                for ($i = 1; $i <= $backs; $i++) {
                    $rows[] = (object) [
                        'kind'                        => $i % 3 === 0 ? 'vouch' : 'stand_behind',
                        'target_kind'                 => 'validator_card',
                        'target_id'                   => 100 + $i,
                        'created_at'                  => $ago(300 - $i),
                        'attestation_order_in_target' => $i > 7 ? $place : $i + 3,
                    ];
                }
                $status = $verdict === null ? null : constant('BCC\Trust\Disputes\Domain\DisputeStatus::' . $verdict);
                $with([
                    'vouches'  => $rows,
                    'others'   => $others,
                    'disputes' => $status === null ? [] : [102 => [(object) ['status' => $status, 'resolved_at' => $ago(5)]]],
                ]);
                $put("reliability {$verdict}/{$others}/{$place}/{$backs}", $judge->classifyForAttestor(5));
            }
        }
    }
}

// The label a member sees about themselves, and the backs they can give.
$members = new Svc\AttestationService($vouches, new Repo\ReputationRepository(), new Repo\UserInfoRepository(), $wallets, $mutual, $quiet, $circle, new Svc\DivergenceStateClassifier(), new Svc\ContestedStateExplainer(), $judge, new Repo\AttestorReliabilityCacheRepository());
$row     = static fn (int $i): object => (object) ['kind' => 'vouch', 'target_kind' => 'validator_card', 'target_id' => $i, 'created_at' => $ago(300), 'attestation_order_in_target' => 10];
foreach ([[100, 60], [19, 1], [20, 1], [21, 1], [22, 1]] as [$given, $mostWrong]) {
    for ($wrong = 0; $wrong <= $mostWrong; $wrong++) {
        $upheld = array_fill_keys(range(1, max(1, $wrong)), [(object) ['status' => \BCC\Trust\Disputes\Domain\DisputeStatus::REJECTED, 'resolved_at' => $ago(5)]]);
        $with(['vouches' => array_map($row, range(1, $given)), 'others' => 1, 'disputes' => $wrong > 0 ? $upheld : []]);
        $put("own reliability, {$wrong} of {$given} wrong", $members->getReliabilityFor(5));
    }
}
foreach (['highly_reliable', 'consistent', 'newly_active'] as $standing) {
    foreach (range(0, 600) as $right) {
        $with(['judged' => (object) ['reliability_standing' => $standing, 'targets_clean_and_active' => $right], 'tier' => 'elite']);
        $put("backs to give, {$standing}, {$right} right", $members->getReliabilityFor(5)['stand_behind_allocation']);
    }
}

// ── Recovery points ───────────────────────────────────────────────────────
$recovery = new Svc\ContributionScoreService(
    new Repo\CommentRepository(),
    new Repo\ContentReportRepository(),
    new Repo\PeepSoReactionRepository(),
    new Repo\ReputationRepository(),
    new Repo\UserInfoRepository()
);
foreach ([0, 1, 60, 179, 180, 181, 900] as $joined) {
    foreach ([0, 19, 20, 21, 80] as $suspicion) {
        foreach ([true, false] as $liked) {
            $with([
                'joined'   => $ago($joined),
                'member'   => (object) ['fraud_score' => $suspicion],
                'reactors' => $liked,
                'tiers'    => [1 => 'elite', 2 => 'trusted', 3 => 'caution', 4 => 'risky'],
            ]);
            $put("recovery {$joined}/{$suspicion}/" . (int) $liked, $recovery->computeBonus(5));
        }
    }
}
foreach (range(0, 200) as $old) {
    $with(['joined' => $ago(10), 'only_post' => $old]);
    $put("recovery, a post {$old} days old", $recovery->computeBonus(5));
}
foreach (range(0, 100) as $genuine) {
    foreach ([0.0, 3.5, 16.0, 60.0] as $bonus) {
        $put("recovery on top of {$genuine}/{$bonus}", Svc\ReputationCalculatorService::blendContribution((float) $genuine, $bonus));
    }
}
foreach ([0, 1, 3, 10, 100, 1000] as $n) {
    $put("recovery points {$n}", [
        Svc\ContributionScoreService::rawWindowPoints($n, 0, 0, 0),
        Svc\ContributionScoreService::rawWindowPoints(0, $n, 0, 0),
        Svc\ContributionScoreService::rawWindowPoints(0, 0, $n, 0),
        Svc\ContributionScoreService::rawWindowPoints(0, 0, 0, $n),
        Svc\ContributionScoreService::usefulnessFromWeightedEngagement($n / 10),
    ]);
}
foreach ([0.0, 0.5, 5.9, 6.0, 6.1, 40.0] as $points) {
    foreach ([1.0, 1.4, 2.0] as $useful) {
        foreach ([true, false] as $suspect) {
            $put("recovery total {$points}/{$useful}/" . (int) $suspect, [
                Svc\ContributionScoreService::composeContribution($points, 0.0, 0.0, $useful, $suspect),
                Svc\ContributionScoreService::composeContribution($points, $points, $points, $useful, $suspect),
            ]);
        }
    }
}
foreach (range(0, 365) as $d) {
    foreach (range(0, 4) as $periods) {
        $put("regularity {$d}/{$periods}", Svc\ContributionScoreService::composeConsistency($d, $periods, false));
    }
}
foreach (['elite', 'trusted', 'neutral', 'caution', 'risky', 'unknown'] as $tier) {
    $put("reaction weight {$tier}", Svc\ContributionScoreService::tierWeight($tier));
}

// ── Limits ────────────────────────────────────────────────────────────────
$init = new ReflectionMethod(RateLimiter::class, 'initRepositories');
$init->invoke(null);
$adjust = new ReflectionMethod(RateLimiter::class, 'getAdjustedLimit');
foreach (range(0, 100) as $suspicion) {
    $with(['member' => (object) ['fraud_score' => $suspicion, 'is_verified' => 1, 'trust_rank' => 0.9], 'tier' => 'elite']);
    $put("limit at suspicion {$suspicion}", [$adjust->invoke(null, 5, 1000, 'watch'), $adjust->invoke(null, 5, 1000, 'downvote_daily')]);
}
foreach (['elite', 'trusted', 'neutral', 'caution', 'risky'] as $tier) {
    foreach ([0, 1] as $verified) {
        foreach ([0.0, 0.79, 0.8, 0.81, 1.0] as $standing) {
            $with(['member' => (object) ['fraud_score' => 0, 'is_verified' => $verified, 'trust_rank' => $standing], 'tier' => $tier]);
            $put("limit {$tier}/{$verified}/{$standing}", $adjust->invoke(null, 5, 1000, 'watch'));
        }
    }
}
$limits = RateLimiter::getLimits();
foreach (['api', 'watch', 'unwatch'] as $action) {
    $put("limit of {$action}", $limits[$action]);
}
// The highest count that still passes: signed out, a member, and everybody
// behind that member's network together.
$passes = static function (array $answers, callable $counts, int $limit) use ($with): int {
    for ($n = 1; ; $n++) {
        $with($answers + ['counts' => $counts($n)]);
        if (!RateLimiter::allow('watch', $limit, 60)) {
            return $n - 1;
        }
    }
};
foreach ([1, 2, 3, 5, 20] as $limit) {
    foreach (['elite' => 0, 'trusted' => 0, 'neutral' => 0, 'risky' => 85] as $tier => $suspicion) {
        $member = ['tier' => $tier, 'member' => (object) ['fraud_score' => $suspicion, 'is_verified' => 1, 'trust_rank' => 0.9]];
        $put("passes, {$tier}, limit {$limit}", $passes($member, static fn (int $n): array => [$n, 1], $limit));
        $put("passes, network of {$tier}, limit {$limit}", $passes($member, static fn (int $n): array => [1, $n], $limit));
    }
    $put("passes, signed out, limit {$limit}", $passes(['signed out' => true], static fn (int $n): array => [$n], $limit));
}
foreach ([19, 20, 21, 22] as $n) {
    $with(['counts' => [$n, 1]]);
    $passed = RateLimiter::allow('something');
    $put("an action without a limit of its own, {$n} times", [$passed, $passed ? null : RateLimiter::lastDenial()]);
}
foreach (range(0, 8) as $flags) {
    $with(['flags' => $flags]);
    $put("page flags today {$flags}", Svc\FlagService::flagPage(9, 5)['message']);
}
$put('reports that hide a post', (new ReflectionMethod(Svc\AutoHideService::class, 'resolveThreshold'))->invoke(null));
$with([]);
Svc\AutoHideService::startRehideCooldown(9);
$put('hide again after', (int) Answers::get('meta') - NOW);

foreach ([
    'vouch'                 => fn () => (new \BCC\Trust\Core\REST\MeAttestationsEndpoint())->postCast(new WP_REST_Request()),
    'vouch, older route'    => fn () => \BCC\Trust\Core\Controllers\TrustRestController::endorse(new WP_REST_Request()),
    'take back, older route' => fn () => \BCC\Trust\Core\Controllers\TrustRestController::revoke_endorsement(new WP_REST_Request()),
] as $what => $call) {
    $with([]);
    try {
        $call();
    } catch (LogicException) {
        // The stand-in stops the route at its throttle.
    }
    $put("limit of {$what}", Answers::get('throttle') ?? throw new LogicException("{$what}: no throttle asked"));
}

echo json_encode($out, JSON_THROW_ON_ERROR);
