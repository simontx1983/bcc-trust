<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Security\WordPressSignInGate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * includes/early-preflight.php answers a CORS preflight from wp-config.php,
 * before WordPress loads.
 *
 * ── ⚠ THE THINGS THAT MUST NOT HAPPEN ───────────────────────────────────
 *  1. The early answer and CorsHandler's differ, for any origin or URI.
 *  2. A handled preflight reaches wp-settings.php, which is where WordPress
 *     opens its database connection.
 *  3. Anything other than a REST preflight is answered, or changed, early.
 *  4. A missing or broken plugin file stops wp-config.php.
 *  5. The plugin loads the early file by itself.
 *
 * ## How
 *
 * A real PHP web server in its own process (`php -S`), so the status line
 * and the headers are the ones on the wire, and `exit` is the real one. Each
 * test site is a directory with a wp-config.php of the usual shape and a
 * stand-in wp-settings.php that records that it was reached (see
 * tests/Fixtures/early-preflight/). The line under test is read out of the
 * early file's own comment, so what operators copy is what runs here.
 */
final class EarlyPreflightTest extends TestCase
{
    private const PROD    = 'https://bluecollarcrypto.io';
    private const LOCAL   = 'http://localhost:3000';
    private const PREVIEW = 'https://bcc-frontend-abc123xyz-team.vercel.app';

    /** One exact origin, a second one, and the one regex shape FrontendOrigin accepts. */
    private const ALLOWLIST = self::PROD . ',' . self::LOCAL
        . ',regex:^https://bcc-frontend-[a-z0-9]{9}-team\.vercel\.app$';

    /** An exact origin and a regex entry FrontendOrigin refuses. */
    private const ALLOWLIST_WITH_REFUSED_ENTRY = self::PROD . ',regex:^https://bcc-frontend-[a-z0-9]+-team\.vercel\.app$';

    private const EARLY_FILE = 'includes/early-preflight.php';
    private const CLASS_DIR  = 'app/Domain/Core/Support/';

    private static string $root = '';
    private static string $address = '';
    /** @var resource|null */
    private static $server = null;

    public static function setUpBeforeClass(): void
    {
        self::$root = sys_get_temp_dir() . '/bcc-early-preflight-' . bin2hex(random_bytes(6));

        $origin  = "define('BCC_FRONTEND_ORIGIN', " . var_export(self::ALLOWLIST, true) . ");\n";
        $refused = "define('BCC_FRONTEND_ORIGIN', " . var_export(self::ALLOWLIST_WITH_REFUSED_ENTRY, true) . ");\n";
        $empty   = "define('BCC_FRONTEND_ORIGIN', '');\n";
        $abspath = "define('ABSPATH', __DIR__ . '/');\n";
        $line    = self::documentedLine() . "\n";
        $both    = ['CorsPolicy.php', 'FrontendOrigin.php'];

        // The same site with and without the line.
        self::site('early', $origin . $abspath . $line, $both);
        self::site('plain', $origin . $abspath, $both);
        self::site('early-refused', $refused . $abspath . $line, $both);
        self::site('early-undefined', $abspath . $line, $both);
        self::site('plain-undefined', $abspath, $both);
        self::site('early-empty', $empty . $abspath . $line, $both);
        self::site('plain-empty', $empty . $abspath, $both);

        // Files missing or broken, as during a deploy or after a removal.
        self::site('no-plugin', $origin . $abspath . $line, null);
        self::site('no-policy', $origin . $abspath . $line, ['FrontendOrigin.php']);
        self::site('no-origin-class', $origin . $abspath . $line, ['CorsPolicy.php']);
        self::site('broken-policy', $origin . $abspath . $line, $both);
        // The same without the line's own try/catch: the early file has to
        // catch this itself.
        self::site(
            'broken-policy-bare',
            $origin . $abspath . "include ABSPATH . 'wp-content/plugins/bcc-trust/" . self::EARLY_FILE . "';\n",
            $both
        );
        foreach (['broken-policy', 'broken-policy-bare'] as $name) {
            file_put_contents(
                self::$root . '/' . $name . '/wp-content/plugins/bcc-trust/' . self::CLASS_DIR . 'CorsPolicy.php',
                '<?php final class {'
            );
        }

        // The early file itself, cut short: PHP cannot parse it.
        self::site('cut-short', $origin . $abspath . $line, $both);
        $early = self::$root . '/cut-short/wp-content/plugins/bcc-trust/' . self::EARLY_FILE;
        file_put_contents($early, substr((string) file_get_contents($early), 0, -20));

        // The file loaded too early, before ABSPATH.
        self::site(
            'before-abspath',
            $origin . "include __DIR__ . '/wp-content/plugins/bcc-trust/" . self::EARLY_FILE . "';\n" . $abspath,
            $both
        );

        // Output before the line: still buffered, and already sent.
        self::site('buffered-output', $origin . $abspath . "ob_start(); echo 'stray';\n" . $line, $both);
        self::site('sent-output', $origin . $abspath . "echo 'stray'; flush();\n" . $line, $both);

        self::startServer();
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        self::$server = null;

        if (self::$root !== '' && is_dir(self::$root)) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(self::$root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir(self::$root);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (glob(self::$root . '/*/*.log') ?: [] as $log) {
            unlink($log);
        }
    }

    // ─────────────────────────────────────────────────────────────────
    // 1. The answer
    // ─────────────────────────────────────────────────────────────────

    public function testAnAllowedPreflightIsAnsweredInFullWithoutReachingWordPress(): void
    {
        $response = self::preflight('early', self::PROD);

        self::assertSame(204, $response['status']);
        self::assertSame('', $response['body']);
        self::assertSame(
            [
                'access-control-allow-headers: Authorization, Content-Type, X-WP-Nonce, X-Requested-With, Sentry-Trace, Baggage',
                'access-control-allow-methods: GET, POST, PATCH, PUT, DELETE, OPTIONS',
                'access-control-allow-origin: ' . self::PROD,
                'access-control-expose-headers: X-Request-Id',
                'access-control-max-age: 7200',
                'cache-control: no-store, no-cache, must-revalidate',
                'vary: Origin',
            ],
            self::policyHeaders($response)
        );
        self::assertSame([], self::reached('early'), 'wp-settings.php must not run');
    }

    public function testADeniedPreflightGetsNoCorsHeaderAndDoesNotReachWordPress(): void
    {
        $response = self::preflight('early', 'https://other.example.com');

        self::assertSame(204, $response['status']);
        self::assertSame('', $response['body']);
        self::assertSame(
            ['cache-control: no-store, no-cache, must-revalidate', 'vary: Origin'],
            self::policyHeaders($response)
        );
        self::assertSame([], self::reached('early'));
    }

    /** @return array<string, bool> origin => allowed */
    private static function origins(): array
    {
        return [
            self::PROD                                          => true,
            self::LOCAL                                         => true,
            self::PREVIEW                                       => true,
            '  ' . self::PROD . '  '                            => true,
            'null'                                              => false,
            'https://other.example.com'                         => false,
            'https://staging.bluecollarcrypto.io'               => false,
            'http://bluecollarcrypto.io'                        => false,
            'https://BlueCollarCrypto.io'                       => false,
            self::PROD . '/'                                    => false,
            self::PROD . '/path?q=1#f'                          => false,
            self::PROD . '.example.com'                         => false,
            self::PROD . ',' . self::LOCAL                      => false,
            'not an origin'                                     => false,
            'https://bcc-frontend-git-main-team.vercel.app'     => false,
            'https://bcc-frontend-abc123xyz-x-team.vercel.app'  => false,
            self::PREVIEW . '.example.com'                      => false,
        ];
    }

    /** @return array<string, bool> URI => is a REST route */
    private static function uris(): array
    {
        return [
            '/wp-json/'                                  => true,
            '/wp-json/bcc/v1/users'                      => true,
            '/wp-json/bcc/v1/users/?page=2&at=10:80'     => true,
            '/wp-json/bcc-trust/v1/example'              => true,
            '/wp-json/bcc/v1/item/x:80'                  => true, // plain parse_url() refuses this one
            '/wp-json/wp/v2/types'                       => true,
            '/site/wp-json/bcc/v1/users'                 => true,
            '/?rest_route=/bcc/v1/users'                 => true,
            '/index.php?rest_route=%2Fbcc%2Fv1%2Fusers'  => true,
            '/'                                          => false,
            '/some-page/'                                => false,
            '/wp-json'                                   => false,
            '/?rest_route='                              => false,
            '/?rest_route[]=/bcc/v1/users'               => false,
            '/wp-jsonx/bcc/v1/users'                     => false,
        ];
    }

    /**
     * Every origin against every URI, on the site with the line and on the
     * one without it: same status, same headers, same body.
     */
    public function testTheEarlyAnswerIsTheOneCorsHandlerGives(): void
    {
        $answeredEarly = 0;
        foreach (self::origins() as $origin => $allowed) {
            foreach (self::uris() as $uri => $isRest) {
                $case  = "Origin '{$origin}' on {$uri}";
                $early = self::preflight('early', $origin, $uri);
                $plain = self::preflight('plain', $origin, $uri);

                self::assertSame($plain, $early, $case);
                self::assertSame($isRest ? 204 : 200, $early['status'], $case);
                self::assertSame(
                    $allowed && $isRest,
                    self::hasHeader($early, 'access-control-allow-origin'),
                    $case
                );
                self::assertFalse(self::hasHeader($early, 'access-control-allow-credentials'), $case);
                $answeredEarly += $isRest ? 1 : 0;
            }
        }

        $total = count(self::origins()) * count(self::uris());
        self::assertCount($total, self::reached('plain'), 'without the line, every request reaches WordPress');
        self::assertCount($total - $answeredEarly, self::reached('early'), 'with it, only the non-REST ones do');
    }

    // ─────────────────────────────────────────────────────────────────
    // 2. Everything else is WordPress's, unchanged
    // ─────────────────────────────────────────────────────────────────

    /** @return iterable<string, array{string, string, array<string, string>}> */
    public static function notPreflights(): iterable
    {
        $origin = ['Origin' => self::PROD];
        $asks   = ['Access-Control-Request-Method' => 'GET'];
        $rest   = '/wp-json/bcc/v1/users';

        yield 'GET'                         => ['GET', $rest, $origin];
        yield 'GET with preflight headers'  => ['GET', $rest, $origin + $asks];
        yield 'POST with preflight headers' => ['POST', $rest, $origin + $asks];
        yield 'HEAD with preflight headers' => ['HEAD', $rest, $origin + $asks];
        yield 'OPTIONS without Origin'      => ['OPTIONS', $rest, $asks];
        yield 'OPTIONS with empty Origin'   => ['OPTIONS', $rest, ['Origin' => ''] + $asks];
        yield 'OPTIONS not asking a method' => ['OPTIONS', $rest, $origin];
        yield 'OPTIONS asking empty method' => ['OPTIONS', $rest, $origin + ['Access-Control-Request-Method' => '']];
        yield 'OPTIONS on a page'           => ['OPTIONS', '/some-page/', $origin + $asks];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('notPreflights')]
    public function testAnythingElseReachesWordPressAndIsAnsweredTheSame(string $method, string $uri, array $headers): void
    {
        $early = self::request('early', $method, $uri, $headers);

        self::assertCount(1, self::reached('early'), 'wp-settings.php must run');
        // The body lists the variables, functions and constants in scope, so
        // this also says the early file left nothing behind.
        self::assertSame(self::request('plain', $method, $uri, $headers), $early);
    }

    /** An ordinary request must not even load the two classes early. */
    public function testOrdinaryRequestsLoadNoClassEarly(): void
    {
        self::request('early', 'GET', '/wp-json/bcc/v1/users', ['Origin' => self::PROD]);

        self::assertSame(['GET /wp-json/bcc/v1/users classes='], self::reached('early'));
    }

    /**
     * The classes were loaded early, from another path than the one
     * Composer's classmap holds, and then the request went on to WordPress.
     * The plugin must still load and answer.
     */
    public function testThePluginStillLoadsAfterTheClassesWereLoadedEarly(): void
    {
        $response = self::preflight('early', self::PROD, '/some-page/');

        self::assertSame(
            ['OPTIONS /some-page/ classes=BCC\Trust\Core\Support\FrontendOrigin,BCC\Trust\Core\Support\CorsPolicy'],
            self::reached('early'),
            'this test needs the classes to have been loaded early'
        );
        self::assertSame(200, $response['status']);
        self::assertIsArray(json_decode($response['body'], true), $response['body']);
    }

    /** @return iterable<string, array{string}> */
    public static function unconfigured(): iterable
    {
        yield 'constant not defined' => ['undefined'];
        yield 'constant empty'       => ['empty'];
    }

    #[DataProvider('unconfigured')]
    public function testWithoutAnAllowlistNoOriginIsAllowed(string $which): void
    {
        $early = self::preflight('early-' . $which, self::PROD);

        self::assertSame(self::preflight('plain-' . $which, self::PROD), $early);
        self::assertFalse(self::hasHeader($early, 'access-control-allow-origin'));
        if ($which === 'undefined') {
            self::assertCount(1, self::reached('early-undefined'), 'undefined: WordPress answers');
        }
    }

    // ─────────────────────────────────────────────────────────────────
    // 3. The line can never take the site down
    // ─────────────────────────────────────────────────────────────────

    /** @return iterable<string, array{string}> */
    public static function damagedSites(): iterable
    {
        yield 'the plugin directory is gone'     => ['no-plugin'];
        yield 'the early file is cut short'      => ['cut-short'];
        yield 'CorsPolicy.php is missing'        => ['no-policy'];
        yield 'FrontendOrigin.php is missing'    => ['no-origin-class'];
        yield 'CorsPolicy.php does not parse'    => ['broken-policy'];
        yield 'the same, included without a try' => ['broken-policy-bare'];
        yield 'the line sits above ABSPATH'      => ['before-abspath'];
        yield 'the headers have already been sent' => ['sent-output'];
    }

    #[DataProvider('damagedSites')]
    public function testADamagedSetupFallsBackToWordPress(string $site): void
    {
        self::preflight($site, self::PROD);
        self::request($site, 'GET', '/wp-json/bcc/v1/users', ['Origin' => self::PROD]);

        self::assertCount(2, self::reached($site), 'both requests must reach WordPress');
        if ($site !== 'sent-output') {
            // The fallback is a full answer, not just an absence of errors,
            // and the GET's body shows that nothing was left in scope.
            self::assertSame(
                self::preflight('plain', self::PROD),
                self::preflight($site, self::PROD)
            );
            $get = ['GET', '/wp-json/bcc/v1/users', ['Origin' => self::PROD]];
            self::assertSame(self::request('plain', ...$get), self::request($site, ...$get));
        }
    }

    public function testBufferedOutputDoesNotEndUpInTheAnswer(): void
    {
        $response = self::preflight('buffered-output', self::PROD);

        self::assertSame(204, $response['status']);
        self::assertSame('', $response['body']);
        self::assertSame([], self::reached('buffered-output'));
    }

    /**
     * The check the early file documents for operators. Both sides answer a
     * preflight alike, except on a PeepSo ajax path, where
     * WordPressSignInGate refuses before CorsHandler runs.
     */
    public function testOperatorsCanSeeWhichSideAnswered(): void
    {
        $uri = '/peepsoajax/check?rest_route=/bcc/v1/ranks';
        self::assertStringContainsString(
            "https://<wordpress-host>{$uri}'",
            (string) file_get_contents(dirname(__DIR__, 2) . '/' . self::EARLY_FILE)
        );
        self::assertLessThan(1, WordPressSignInGate::AJAX_PRIORITY, 'the gate must run before CorsHandler, at init 1');

        self::assertSame(204, self::preflight('early', 'https://example.com', $uri)['status']);
        self::assertSame(403, self::preflight('plain', 'https://example.com', $uri)['status'], 'no line');
        self::assertSame(403, self::preflight('cut-short', 'https://example.com', $uri)['status'], 'a silent fallback');
    }

    // ─────────────────────────────────────────────────────────────────
    // 4. The refused-entry log line
    // ─────────────────────────────────────────────────────────────────

    /**
     * FrontendOrigin reports a refused regex entry through bcc-core's Logger,
     * which does not exist this early. WordPress still reports it, on an
     * ordinary request whose Origin is not an exact entry. That is the only
     * time the regex entries are read, with or without the early file.
     */
    public function testARefusedEntryIsStillLoggedByWordPress(): void
    {
        $preview = ['Origin' => self::PREVIEW];
        $log     = self::$root . '/early-refused/logger.log';

        $early = self::preflight('early-refused', self::PREVIEW);
        self::assertSame(204, $early['status']);
        self::assertFalse(self::hasHeader($early, 'access-control-allow-origin'), 'a refused entry matches nothing');
        self::assertFileDoesNotExist($log, 'no Logger yet, so no line');

        self::request('early-refused', 'GET', '/wp-json/bcc/v1/users', ['Origin' => self::PROD]);
        self::assertFileDoesNotExist($log, 'an exact match never reads the regex entries');

        self::request('early-refused', 'GET', '/wp-json/bcc/v1/users', $preview);
        self::assertStringContainsString('regex entry REFUSED', (string) file_get_contents($log));
    }

    // ─────────────────────────────────────────────────────────────────
    // 5. Source checks
    // ─────────────────────────────────────────────────────────────────

    /**
     * Drift guard: no shipped PHP file names the early file in code
     * (comments are fine), so nothing in the plugin loads it.
     */
    public function testNothingInThePluginLoadsTheEarlyFile(): void
    {
        $plugin  = dirname(__DIR__, 2);
        $files   = [$plugin . '/bcc-trust.php', $plugin . '/uninstall.php'];
        foreach (['app', 'includes', 'scripts', 'vendor/composer'] as $dir) {
            $tree = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($plugin . '/' . $dir, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($tree as $file) {
                if ($file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }
        self::assertGreaterThan(500, count($files), 'the scan must cover the plugin');

        $named = [];
        foreach ($files as $path) {
            $source = (string) file_get_contents($path);
            if (stripos($source, 'early-preflight') === false) {
                continue;
            }
            foreach (token_get_all($source) as $token) {
                if (is_array($token)
                    && !in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)
                    && stripos($token[1], 'early-preflight') !== false
                ) {
                    $named[] = $path . ':' . $token[2];
                }
            }
        }
        self::assertSame([], $named);
    }

    /**
     * A WordPress function in one of the early files would not fail loudly:
     * the error is caught and every preflight goes back to a full WordPress
     * boot. So every function they call must be PHP's own.
     */
    public function testTheEarlyFilesCallOnlyPhpFunctions(): void
    {
        $seen = [];
        foreach ([self::EARLY_FILE, self::CLASS_DIR . 'CorsPolicy.php', self::CLASS_DIR . 'FrontendOrigin.php'] as $file) {
            $tokens = array_values(array_filter(
                token_get_all((string) file_get_contents(dirname(__DIR__, 2) . '/' . $file)),
                static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
            ));
            foreach ($tokens as $i => $token) {
                if (!is_array($token)
                    || !in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED], true)
                    || ($tokens[$i + 1] ?? null) !== '('
                ) {
                    continue;
                }
                $before = $tokens[$i - 1] ?? null;
                if (is_array($before) && in_array(
                    $before[0],
                    [T_FUNCTION, T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_NEW],
                    true
                )) {
                    continue;
                }
                $name        = ltrim($token[1], '\\');
                $seen[$name] = true;
                self::assertTrue(
                    function_exists($name) && (new \ReflectionFunction($name))->isInternal(),
                    "{$file} calls {$name}(), which is not a PHP function"
                );
            }
        }
        self::assertArrayHasKey('parse_url', $seen, 'the scan must see the calls');
        self::assertArrayHasKey('http_response_code', $seen, 'the scan must see the calls');
    }

    // ─────────────────────────────────────────────────────────────────
    // Harness
    // ─────────────────────────────────────────────────────────────────

    /** The wp-config.php line, as documented in the early file. */
    private static function documentedLine(): string
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/' . self::EARLY_FILE);
        $found  = preg_match_all('/^ \*     (try \{ if \(is_file\(.+\})\r?$/m', $source, $m);
        self::assertSame(1, $found, 'the early file must document exactly one wp-config.php line');

        return $m[1][0];
    }

    /**
     * @param list<string>|null $classes the class files present, or null for
     *                                   a site without the plugin
     */
    private static function site(string $name, string $config, ?array $classes): void
    {
        $dir = self::$root . '/' . $name;
        mkdir($dir, 0777, true);
        file_put_contents(
            $dir . '/wp-config.php',
            "<?php\n" . $config . "require_once ABSPATH . 'wp-settings.php';\n"
        );
        file_put_contents(
            $dir . '/wp-settings.php',
            '<?php require ' . var_export(dirname(__DIR__) . '/Fixtures/early-preflight/wp-settings.php', true) . ";\n"
        );
        if ($classes === null) {
            return;
        }

        $source = dirname(__DIR__, 2) . '/';
        $plugin = $dir . '/wp-content/plugins/bcc-trust/';
        mkdir($plugin . 'includes', 0777, true);
        mkdir($plugin . self::CLASS_DIR, 0777, true);
        copy($source . self::EARLY_FILE, $plugin . self::EARLY_FILE);
        foreach ($classes as $class) {
            copy($source . self::CLASS_DIR . $class, $plugin . self::CLASS_DIR . $class);
        }
    }

    private static function startServer(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($probe);
        self::$address = (string) stream_socket_get_name($probe, false);
        fclose($probe);

        $log    = ['file', self::$root . '/server.txt', 'a'];
        $server = proc_open(
            [
                PHP_BINARY, '-d', 'output_buffering=0', '-d', 'display_errors=1',
                '-S', self::$address, '-t', self::$root,
                dirname(__DIR__) . '/Fixtures/early-preflight/router.php',
            ],
            [0 => ['pipe', 'r'], 1 => $log, 2 => $log],
            $pipes
        );
        self::assertIsResource($server);
        self::$server = $server;

        for ($i = 0; $i < 100; $i++) {
            $socket = @stream_socket_client('tcp://' . self::$address, $code, $error, 1);
            if (is_resource($socket)) {
                fclose($socket);
                return;
            }
            usleep(100000);
        }
        self::fail('the PHP server did not start: ' . file_get_contents(self::$root . '/server.txt'));
    }

    /** @return array{status: int, headers: list<string>, body: string} */
    private static function preflight(string $site, string $origin, string $uri = '/wp-json/bcc/v1/users'): array
    {
        return self::request($site, 'OPTIONS', $uri, [
            'Origin'                         => $origin,
            'Access-Control-Request-Method'  => 'GET',
            'Access-Control-Request-Headers' => 'authorization',
        ]);
    }

    /**
     * @param  array<string, string> $headers
     * @return array{status: int, headers: list<string>, body: string} header
     *         lines sorted, names lower-cased, without the server's own
     */
    private static function request(string $site, string $method, string $uri, array $headers): array
    {
        $lines = ["{$method} {$uri} HTTP/1.1", 'Host: ' . self::$address, 'Connection: close', 'X-Test-Site: ' . $site];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        $socket = stream_socket_client('tcp://' . self::$address, $code, $error, 10);
        self::assertIsResource($socket, (string) $error);
        stream_set_timeout($socket, 30);
        fwrite($socket, implode("\r\n", $lines) . "\r\n\r\n");
        $raw = (string) stream_get_contents($socket);
        fclose($socket);

        $parts = explode("\r\n\r\n", $raw, 2);
        $head  = explode("\r\n", $parts[0]);
        self::assertSame(1, preg_match('#^HTTP/1\.\d (\d{3})#', (string) array_shift($head), $m), "no response: {$raw}");

        $kept = [];
        foreach ($head as $line) {
            [$name, $value] = explode(':', $line, 2) + [1 => ''];
            $name = strtolower($name);
            if (!in_array($name, ['host', 'date', 'connection', 'x-powered-by'], true)) {
                $kept[] = $name . ': ' . trim($value);
            }
        }
        sort($kept);

        return ['status' => (int) $m[1], 'headers' => $kept, 'body' => $parts[1] ?? ''];
    }

    /**
     * @param  array{status: int, headers: list<string>, body: string} $response
     * @return list<string>
     */
    private static function policyHeaders(array $response): array
    {
        return array_values(array_filter(
            $response['headers'],
            static fn (string $line): bool => !str_starts_with($line, 'content-type:')
        ));
    }

    /** @param array{status: int, headers: list<string>, body: string} $response */
    private static function hasHeader(array $response, string $name): bool
    {
        foreach ($response['headers'] as $line) {
            if (str_starts_with($line, $name . ':')) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> one line per request that reached wp-settings.php */
    private static function reached(string $site): array
    {
        $log = self::$root . '/' . $site . '/reached.log';

        return is_file($log) ? file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] : [];
    }
}
