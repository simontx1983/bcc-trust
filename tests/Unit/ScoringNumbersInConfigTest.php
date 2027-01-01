<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every number that decides something about a score stands in includes/config/
 * once. This test reads the scoring files as PHP and fails on a number typed
 * into the code, also inside a string (SQL).
 *
 * A number that is no score number keeps its place with a comment on its line
 * or the line above: "Not a score number: <reason>". For a function that is
 * only arithmetic, its doc block can say "Not score numbers: <reason>". 0, 1
 * and 100 are never reported, so a reviewer still has to look at those.
 *
 * FILES grows with every group of numbers that moves to config.
 */
final class ScoringNumbersInConfigTest extends TestCase
{
    private const FILES = [
        'app/Domain/Core/Controllers/TrustRestController.php',
        'app/Domain/Core/REST/MeAttestationsEndpoint.php',
        'app/Domain/Core/Security/RateLimiter.php',
        'app/Domain/Core/Services/AutoHideService.php',
        'app/Domain/Core/Services/CohortOverlapDampener.php',
        'app/Domain/Core/Services/ContributionScoreService.php',
        'app/Domain/Core/Services/DecayResolver.php',
        'app/Domain/Core/Services/DormancyDetector.php',
        'app/Domain/Core/Services/EliteEligibilityService.php',
        'app/Domain/Core/Services/FlagService.php',
        'app/Domain/Core/Services/MetaDisputeFilerEligibility.php',
        'app/Domain/Core/Services/NewEntityReputationVelocityCap.php',
        'app/Domain/Core/Services/ReciprocityPenaltyResolver.php',
        'app/Domain/Core/Services/ReliabilityStandingComputer.php',
        'app/Domain/Core/Services/WalletAgeWeighter.php',
    ];

    /** Seconds in a day, and the answers a route gives. */
    private const DAY    = 86400.0;
    private const STATUS = [200.0, 201.0, 400.0, 401.0, 403.0, 404.0, 409.0, 429.0, 500.0, 503.0];

    /** @return array<string, array{string}> */
    public static function files(): array
    {
        return array_combine(self::FILES, array_map(static fn (string $file): array => [$file], self::FILES));
    }

    #[DataProvider('files')]
    public function testNoScoreNumberIsTypedIntoTheCode(string $file): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/' . $file);
        self::assertIsString($source, "{$file} is gone: take it out of FILES, or put its new name in");

        $route = str_contains($file, '/REST/') || str_contains($file, '/Controllers/');
        self::assertSame([], self::numbersIn($source, $route), "{$file}: a score number belongs in includes/config/. For any other number, say why: // Not a score number: <reason>");
    }

    /** @return array<string, array{string, list<string>}> */
    public static function samples(): array
    {
        return [
            'a number'                  => ['return $a * 0.6;', ['1: 0.6']],
            'a class constant'          => ["\n" . 'final class A { const LIMIT = 3; }', ['2: 3']],
            'a number in SQL'           => ['$sql = "score * 2.5 + %d";', ['1: 2.5']],
            'SQL around a variable'     => ['$sql = "LEAST(20, {$a} * 5.0)";', ['1: 20', '1: 5.0']],
            'written another way'       => ['return 1_000 + 0x10 + 2e1;', ['1: 1_000', '1: 0x10', '1: 2e1']],
            'with a reason, same line'  => ['$ttl = 300; // Not a score number: cache time', []],
            'with a reason, line above' => ["// Not a score number: cache time\n" . '$ttl = 300;', []],
            'the reason is missing'     => ['$ttl = 300; // Not a score number:', ['1: 300']],
            'a reason behind code is for its own line' => ['$ttl = 300; // Not a score number: cache time' . "\n" . '$weight = 3;', ['2: 3']],
            'a line further is not covered' => ["// Not a score number: cache time\n\n" . '$weight = 3;', ['3: 3']],
            'a reason for a function'   => ["/** Not score numbers: bytes */\nfunction a() { if (2) { return \"{\$b}\"; }\n return 3; }\nfunction c() { return 4; }", ['4: 4']],
            'not for a whole class'     => ["/** Not score numbers: bytes */\nfinal class A { function b() { return 4; } }", ['2: 4']],
            'only a comment'            => ['/* 45 */ // 80', []],
            'part of a name'            => ['$a1 = "sha256 v2 F-219 p-3x"; $b = f2();', []],
            'zero, one, a hundred'      => ['return max(0, min(100, 1.0));', []],
            'a time in words'           => ['$since = strtotime("-30 days") + strtotime("+7 days");', ['1: 30', '1: 7']],
            'SQL without a leading 0'   => ['$sql = "score * .6 + 1.5e0 - 5 AND score > -3";', ['1: .6', '1: 1.5e0', '1: 5', '1: 3']],
            'a share in words'          => ['$text = "at least 30%, or 5.";', ['1: 30', '1: 5']],
            'a date, a time, a format'  => ['$a = "2026-08-05 10:30 %02d %.2f %5$s 1.2.3 20px";', []],
            'a day in seconds'          => ['return $t / 86400;', []],
            'a status, not in a route'  => ['return 429;', ['1: 429']],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('samples')]
    public function testWhatTheReaderFinds(string $code, array $expected): void
    {
        self::assertSame($expected, self::numbersIn('<?php ' . $code, false));
    }

    public function testARouteMayNameItsStatus(): void
    {
        self::assertSame(['1: 80'], self::numbersIn('<?php return [429, 80];', true));
    }

    /** Relations between the numbers that have to hold, whatever their values. */
    public function testTheNumbersFitTogether(): void
    {
        self::assertGreaterThan(BCC_TRUST_TIER_TRUSTED, BCC_TRUST_TIER_ELITE);
        self::assertGreaterThan(BCC_TRUST_TIER_NEUTRAL, BCC_TRUST_TIER_TRUSTED);
        self::assertGreaterThan(BCC_TRUST_TIER_CAUTION, BCC_TRUST_TIER_NEUTRAL);
        self::assertGreaterThanOrEqual(BCC_TRUST_TIER_NEUTRAL, BCC_TRUST_NEUTRAL_SCORE, 'a new page starts at least Neutral');
        self::assertLessThan(BCC_TRUST_ELITE_NATIVE_FLOOR, BCC_TRUST_NEUTRAL_SCORE + BCC_ATTEST_CEILING, 'vouches alone never make Elite');
        self::assertLessThan(BCC_TRUST_TIER_TRUSTED, BCC_CONTRIB_CEILING, 'recovery points alone never make Trusted');
        self::assertEqualsWithDelta(1.0, BCC_CONSIST_AGE_SHARE + BCC_CONSIST_WINDOWS_SHARE, 1e-9);
        self::assertLessThan(BCC_TRUST_RATE_NETWORK_TIMES - 1.5, BCC_TRUST_RATE_FACTOR_VERIFIED * max(BCC_TRUST_RATE_FACTORS_TIER) * BCC_TRUST_RATE_FACTOR_NETWORK, 'the network limit in RateLimiter::allow() rests on this');
        self::assertGreaterThanOrEqual(BCC_TRUST_RATE_LIMIT_SIGNED_OUT, BCC_TRUST_RATE_NETWORK_MIN, 'the members behind one network together get no less than one signed-out visitor');
    }

    /** The code that walks these lists needs them to start at day 0 and to rise. */
    public function testTheStepsStartAtDayZeroAndRise(): void
    {
        foreach ([BCC_ATTEST_FADING, BCC_ATTEST_WALLET_AGE_FACTORS] as $steps) {
            $days = array_keys($steps);
            self::assertSame(0, $days[0]);
            self::assertGreaterThan(1, count($days));
            $sorted = $days;
            sort($sorted);
            self::assertSame($sorted, $days);
        }
    }

    /**
     * Not seen: a number glued to the word before it ("score-5").
     *
     * @return list<string> "line: number"
     */
    private static function numbersIn(string $source, bool $route): array
    {
        $found   = $excused = [];
        $reading = null; // the function whose doc block gave a reason: null, 'doc', or its open braces
        $codeOn  = 0;    // the last line with code on it
        foreach (\PhpToken::tokenize($source) as $token) {
            if ($token->is([T_CLASS, T_TRAIT, T_ENUM]) || ($reading === 'doc' && $token->text === ';')) {
                $reading = null;
            } elseif ($reading !== null && ($token->text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]))) {
                $reading = (int) $reading + 1;
            } elseif (is_int($reading) && $token->text === '}') {
                $reading = $reading === 1 ? null : $reading - 1;
            }
            if ($token->is(T_DOC_COMMENT) && preg_match('/Not score numbers: *\S/', $token->text) === 1) {
                $reading = 'doc';
            }
            if ($token->is([T_COMMENT, T_DOC_COMMENT])) {
                if (preg_match('/Not a score number: *\S/', $token->text) === 1) {
                    // Alone on its line it is for the next one, behind code only for its own.
                    $excused[$token->line + ($codeOn === $token->line ? 0 : substr_count($token->text, "\n") + 1)] = true;
                }
                continue;
            }
            if (!$token->is([T_WHITESPACE, T_OPEN_TAG])) {
                $codeOn = $token->line + substr_count(rtrim($token->text), "\n");
            }
            if ($reading !== null) {
                continue;
            }
            if ($token->is([T_LNUMBER, T_DNUMBER])) {
                $found[] = [$token->line, $token->text];
            } elseif ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])) {
                preg_match_all('/(?<![\w.:%#§])(?<!\w-)(?:\d+(?:\.\d+)?|\.\d+)(?:e[+\-]?\d+)?(?!\w|[\-.:]\w)/iu', $token->text, $matches, PREG_OFFSET_CAPTURE);
                foreach ($matches[0] as [$number, $at]) {
                    $found[] = [$token->line + substr_count(substr($token->text, 0, $at), "\n"), $number];
                }
            }
        }

        $numbers = [];
        foreach ($found as [$line, $text]) {
            $plain = str_replace('_', '', $text);
            $value = preg_match('/^0[xbo0-7]/i', $plain) === 1 ? (float) intval($plain, 0) : (float) $plain;
            $known = in_array($value, [0.0, 1.0, 100.0, self::DAY], true) || ($route && in_array($value, self::STATUS, true));
            if (!$known && !isset($excused[$line])) {
                $numbers[] = "{$line}: {$text}";
            }
        }

        return $numbers;
    }
}
