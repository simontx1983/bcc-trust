<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\SolanaVoteRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Services\KeybaseLogoResolver;
use BCC\Trust\Onchain\Services\ValidatorLogoService;
use BCC\Trust\Onchain\Support\SolanaRowDecision;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Solana logos from what operators publish, and the staff take-down.
 *
 * Real validators table and the real service, resolver, retry wrapper and
 * repository; the network and the media library are fakes.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SolanaValidatorLogoIntegrationTest extends TestCase
{
    private const PREFIX = 'sollogo';

    private int $chainId = 0;

    /** @var array<string, array{icon: string, keybase: string}> */
    private array $published = [];

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/solana-logo-integration-stubs.php';
        $GLOBALS['__logo_media']    = [];
        $GLOBALS['__logo_deleted']  = [];
        $GLOBALS['__logo_requests'] = [];
        $GLOBALS['__logo_wire']     = [];
        $GLOBALS['__logo_dir']      = sys_get_temp_dir() . '/bcc-logos-' . bin2hex(random_bytes(4));
        mkdir($GLOBALS['__logo_dir']);

        $chainId = ChainRepository::resolveIdAnyState('solana');
        self::assertIsInt($chainId);
        $this->chainId = $chainId;
        self::assertContains(
            $chainId,
            array_map(static fn (object $c): int => (int) $c->id, ChainRepository::getActive()),
            'fixture: solana is an active chain'
        );
        $this->clear();
    }

    protected function tearDown(): void
    {
        $this->clear();
        array_map('unlink', (array) glob($GLOBALS['__logo_dir'] . '/*'));
        rmdir($GLOBALS['__logo_dir']);
        parent::tearDown();
    }

    public function testAPublishedIconIsDownloadedOnceAndStoredLocally(): void
    {
        $id = $this->validator('a', 'https://cdn.example/a.png');
        $this->serve('https://cdn.example/a.png', self::png());

        ValidatorLogoService::fetchPublished();

        $row = $this->row($id);
        self::assertStringStartsWith('https://site.test/u/validator-' . $id . '-logo', (string) $row->logo_url);
        self::assertSame('https://cdn.example/a.png', $row->logo_source_ref);
        [, $args] = $GLOBALS['__logo_requests'][0];
        self::assertSame(1_048_576, $args['limit_response_size']);
        self::assertSame('bcc-logo-fetch', $args['user-agent'], 'the request names no site');
        self::assertSame("Validator {$id} logo", array_values($GLOBALS['__logo_media'])[0]['title']);

        ValidatorLogoService::fetchPublished();
        self::assertCount(1, $GLOBALS['__logo_requests'], 'not due again for a week');
    }

    /** Rows were check-stamped before Solana had any logo source. */
    public function testARowStampedButNeverTriedIsStillFetched(): void
    {
        $id = $this->validator('a', 'https://cdn.example/a.png');
        $this->set($id, ['logo_checked_at' => gmdate('Y-m-d H:i:s')]);
        $this->serve('https://cdn.example/a.png', self::png());

        ValidatorLogoService::fetchPublished();

        self::assertNotNull($this->row($id)->logo_url);
    }

    public function testARefusedAnswerStoresNothingAndWaitsAWeek(): void
    {
        $cases = [
            'redirect'    => ['https://cdn.example/redirect.png', 302, ''],
            'svg'         => ['https://cdn.example/x.svg', 200, '<svg xmlns="http://www.w3.org/2000/svg"></svg>'],
            'too large'   => ['https://cdn.example/big.png', 200, self::png() . str_repeat('0', 1_048_576)],
            'too wide'    => ['https://cdn.example/wide.png', 200, self::png(4097, 10)],
            'too tall'    => ['https://cdn.example/tall.png', 200, self::png(10, 4097)],
            'undecodable' => ['https://cdn.example/bad.png', 200, self::png() . 'UNDECODABLE'],
        ];
        $ids = [];
        foreach ($cases as $name => [$url, $code, $body]) {
            $ids[$name] = $this->validator((string) count($ids), $url);
            $GLOBALS['__logo_wire'][$url] = ['code' => $code, 'body' => $body];
        }

        ValidatorLogoService::fetchPublished();

        foreach ($cases as $name => [$url]) {
            self::assertNull($this->row($ids[$name])->logo_url, $name);
            self::assertSame($url, $this->row($ids[$name])->logo_source_ref, "{$name}: what was tried");
        }
        self::assertSame([], $GLOBALS['__logo_media']);
        self::assertCount(count($cases), $GLOBALS['__logo_requests'], 'one request each, no retry');

        ValidatorLogoService::fetchPublished();
        self::assertCount(count($cases), $GLOBALS['__logo_requests']);

        $this->set($ids['redirect'], ['logo_checked_at' => gmdate('Y-m-d H:i:s', time() - 8 * 86400)]);
        ValidatorLogoService::fetchPublished();
        self::assertCount(count($cases) + 1, $GLOBALS['__logo_requests']);
    }

    public function testAnAddressThatIsNotHttpsFallsBackToTheKeybaseName(): void
    {
        $plain = $this->validator('a', 'http://cdn.example/a.png', 'alice');
        $none  = $this->validator('b', 'https://cdn.example:8443/b.png');
        $this->serve(
            'https://keybase.io/_/api/1.0/user/lookup.json?usernames=alice&fields=pictures',
            (string) json_encode(['them' => [['pictures' => ['primary' => ['url' => 'https://s3.example/alice.png']]]]])
        );
        $this->serve('https://s3.example/alice.png', self::png());

        ValidatorLogoService::fetchPublished();

        self::assertSame('https://s3.example/alice.png', $this->row($plain)->logo_source_ref);
        self::assertNotNull($this->row($plain)->logo_url);
        self::assertNull($this->row($none)->logo_url);
        self::assertSame('https://cdn.example:8443/b.png', $this->row($none)->logo_source_ref);
        self::assertCount(2, $GLOBALS['__logo_requests'], 'neither refused address was requested');
    }

    public function testAChangedIconReplacesTheFileAndAFailedOneKeepsIt(): void
    {
        $id = $this->validator('a', 'https://cdn.example/1.png');
        $this->serve('https://cdn.example/1.png', self::png());
        ValidatorLogoService::fetchPublished();
        $first = (string) $this->row($id)->logo_url;
        $week  = gmdate('Y-m-d H:i:s', time() - 8 * 86400);

        $this->publish('a', 'https://cdn.example/gone.png');
        $this->set($id, ['logo_checked_at' => $week]);
        ValidatorLogoService::fetchPublished();
        self::assertSame($first, $this->row($id)->logo_url, 'a failed download keeps the picture');
        self::assertSame('https://cdn.example/1.png', $this->row($id)->logo_source_ref);

        $this->publish('a', 'https://cdn.example/2.png');
        $this->serve('https://cdn.example/2.png', self::png());
        $this->set($id, ['logo_checked_at' => $week]);
        ValidatorLogoService::fetchPublished();
        self::assertNotSame($first, $this->row($id)->logo_url);
        self::assertCount(1, $GLOBALS['__logo_media'], 'the replaced file is deleted');
        self::assertCount(1, (array) glob($GLOBALS['__logo_dir'] . '/*'));
    }

    public function testOneRunFetchesNoMoreThanTwentyNeverTriedFirst(): void
    {
        $ids = [];
        for ($i = 0; $i < 22; $i++) {
            $ids[$i] = $this->validator((string) $i, "https://cdn.example/{$i}.png");
        }
        // Already tried and due again: behind every row never tried.
        $this->set($ids[0], [
            'logo_source_ref' => 'https://cdn.example/0.png',
            'logo_checked_at' => gmdate('Y-m-d H:i:s', time() - 30 * 86400),
        ]);

        ValidatorLogoService::fetchPublished();

        self::assertCount(20, $GLOBALS['__logo_requests']);
        self::assertNotContains('https://cdn.example/0.png', array_column($GLOBALS['__logo_requests'], 0));
    }

    public function testARemovedLogoStaysRemovedUntilAllowed(): void
    {
        $id = $this->validator('a', 'https://cdn.example/a.png');
        $this->serve('https://cdn.example/a.png', self::png());
        ValidatorLogoService::fetchPublished();

        self::assertSame('removed', ValidatorLogoService::remove($id));
        self::assertNull($this->row($id)->logo_url);
        self::assertSame(ValidatorRepository::LOGO_REMOVED_REF, $this->row($id)->logo_source_ref);
        self::assertSame([], (array) glob($GLOBALS['__logo_dir'] . '/*'), 'the file is gone');

        $this->set($id, ['logo_checked_at' => gmdate('Y-m-d H:i:s', time() - 30 * 86400)]);
        ValidatorLogoService::fetchPublished();
        ValidatorLogoService::maybeRefresh($id);
        self::assertCount(1, $GLOBALS['__logo_requests'], 'nothing fetches it');
        self::assertNull($this->row($id)->logo_url);
        self::assertSame(
            [$id],
            array_map(static fn (object $r): int => (int) $r->id, ValidatorRepository::removedLogos(10))
        );

        // A download that finishes after the removal does not put it back.
        self::assertFalse(ValidatorRepository::setLogo($id, 'https://site.test/u/late.png', 'https://cdn.example/a.png'));
        self::assertTrue(ValidatorRepository::markLogoTried($id, 'https://cdn.example/a.png'));
        self::assertSame(ValidatorRepository::LOGO_REMOVED_REF, $this->row($id)->logo_source_ref);

        self::assertSame('restored', ValidatorLogoService::allow($id));
        self::assertNotNull($this->row($id)->logo_url);
        self::assertSame('not_found', ValidatorLogoService::allow($id), 'it is not removed any more');
    }

    /** With an open case the stored identity may not be this validator's any more: no logo for it, not from the button either. */
    public function testWithAnOpenCaseTheButtonFetchesNothing(): void
    {
        $id = $this->validator('a', 'https://cdn.example/a.png');
        $this->serve('https://cdn.example/a.png', self::png());
        self::assertSame('removed', ValidatorLogoService::remove($id));
        SolanaVoteRepository::save([$id => ['case_kind' => SolanaRowDecision::HISTORY, 'case_state' => SolanaRowDecision::HELD] + SolanaRowDecision::EMPTY_STATE]);

        try {
            self::assertSame('allowed', ValidatorLogoService::allow($id));
            self::assertSame([], $GLOBALS['__logo_requests']);
            self::assertNull($this->row($id)->logo_url);
        } finally {
            $GLOBALS['wpdb']->query('DELETE FROM `' . SolanaVoteRepository::table() . '` WHERE validator_id = ' . $id);
        }
    }

    /** The take-down is for every chain's automatic logo, not only Solana's. */
    public function testACosmosLogoCanBeRemovedAndBroughtBack(): void
    {
        $cosmos = ChainRepository::resolveIdAnyState('cosmos');
        self::assertIsInt($cosmos);
        $lookup = 'https://keybase.io/_/api/1.0/user/lookup.json?key_suffix=0123456789ABCDEF&fields=pictures';
        $this->serve($lookup, (string) json_encode(['them' => [['pictures' => ['primary' => ['url' => 'https://s3.example/c.png']]]]]));
        $this->serve('https://s3.example/c.png', self::png());
        $id = $this->validator('a', '');
        $this->set($id, ['chain_id' => (string) $cosmos, 'identity' => '0123456789ABCDEF']);
        ValidatorLogoService::maybeRefresh($id);
        self::assertNotNull($this->row($id)->logo_url);

        self::assertSame('removed', ValidatorLogoService::remove($id));
        $this->set($id, ['logo_checked_at' => gmdate('Y-m-d H:i:s', time() - 30 * 86400)]);
        $asked = count($GLOBALS['__logo_requests']);
        ValidatorLogoService::maybeRefresh($id);
        self::assertCount($asked, $GLOBALS['__logo_requests'], 'a removed logo is not looked up');

        self::assertSame('restored', ValidatorLogoService::allow($id));
        self::assertSame('https://s3.example/c.png', $this->row($id)->logo_source_ref);
    }

    // ── A logo server that does not answer ─────────────────────────────

    /** @return iterable<string, array{array{code: int, body: string}|null}> what Keybase sends */
    public static function noAnswers(): iterable
    {
        yield 'nothing' => [null];
        yield 'a server error' => [['code' => 503, 'body' => '']];
        yield 'too many requests' => [['code' => 429, 'body' => '']];
    }

    /** The first one finds out; the others neither wait for it nor count as checked. */
    #[DataProvider('noAnswers')]
    public function testWhenKeybaseDoesNotAnswerItIsAskedOnceAndNobodyCountsAsChecked(?array $answer): void
    {
        $ids = [$this->cosmosValidator('a', '0123456789ABCDEF'), $this->cosmosValidator('b', '0123456789ABCDE0')];
        $GLOBALS['__logo_wire'] = array_filter([self::lookup('0123456789ABCDEF') => $answer, self::lookup('0123456789ABCDE0') => $answer]);

        array_map(ValidatorLogoService::maybeRefresh(...), $ids);

        self::assertSame([self::lookup('0123456789ABCDEF')], array_values(array_unique(array_column($GLOBALS['__logo_requests'], 0))));
        foreach ($ids as $id) {
            self::assertNull($this->row($id)->logo_checked_at, 'due again at its next read');
        }
    }

    /** The picture itself comes from another server of theirs. */
    public function testWhenThePictureServerDoesNotAnswerItIsTheSame(): void
    {
        $ids = [$this->cosmosValidator('a', '0123456789ABCDEF'), $this->cosmosValidator('b', '0123456789ABCDE0')];
        foreach (['0123456789ABCDEF', '0123456789ABCDE0'] as $identity) {
            $this->serve(self::lookup($identity), self::pictureAt('https://s3.example/' . $identity . '.png'));
        }

        array_map(ValidatorLogoService::maybeRefresh(...), $ids);

        self::assertSame(
            [self::lookup('0123456789ABCDEF'), 'https://s3.example/0123456789ABCDEF.png'],
            array_column($GLOBALS['__logo_requests'], 0)
        );
        self::assertNull($this->row($ids[0])->logo_checked_at);
        self::assertNull($this->row($ids[1])->logo_checked_at);
    }

    /** Control: "nobody has that key" and "not a picture" are answers, and wait a week as before. */
    public function testAnAnswerWithoutAUsablePictureStillCountsAsChecked(): void
    {
        $unknown = $this->cosmosValidator('a', '0123456789ABCDEF');
        $broken  = $this->cosmosValidator('b', '0123456789ABCDE0');
        $gone    = $this->cosmosValidator('c', '0123456789ABCDE1');
        $this->serve(self::lookup('0123456789ABCDEF'), '{"them":[]}');
        $this->serve(self::lookup('0123456789ABCDE0'), self::pictureAt('https://s3.example/x.png'));
        $this->serve('https://s3.example/x.png', 'not a picture');
        $GLOBALS['__logo_wire'][self::lookup('0123456789ABCDE1')] = ['code' => 404, 'body' => ''];

        foreach ([$unknown, $broken, $gone] as $id) {
            ValidatorLogoService::maybeRefresh($id);
            self::assertNotNull($this->row($id)->logo_checked_at);
        }
    }

    /** Solana: names wait for Keybase, but an operator's own address is still fetched. */
    public function testWhenKeybaseDoesNotAnswerSolanasOwnAddressesAreStillFetched(): void
    {
        $alice = $this->validator('a', '', 'alice');
        $bob   = $this->validator('b', '', 'bob');
        $own   = $this->validator('c', 'https://cdn.example/c.png');
        $gone  = $this->validator('d', 'https://gone.example/d.png');
        $this->serve('https://cdn.example/c.png', self::png());

        ValidatorLogoService::fetchPublished();

        self::assertSame(
            ['https://keybase.io/_/api/1.0/user/lookup.json?usernames=alice&fields=pictures', 'https://cdn.example/c.png', 'https://gone.example/d.png'],
            array_values(array_unique(array_column($GLOBALS['__logo_requests'], 0)))
        );
        self::assertNotNull($this->row($own)->logo_url);
        self::assertSame('https://gone.example/d.png', $this->row($gone)->logo_source_ref, "an operator's own server that is gone waits a week");
    }

    /** Keybase answers for everyone but one name, which would be first in line every time. */
    public function testOneNameKeybaseNeverAnswersDoesNotHoldUpTheOthers(): void
    {
        $bad  = $this->validator('a', '', 'bad');
        $good = [$this->validator('b', '', 'good1'), $this->validator('c', '', 'good2')];
        foreach (['good1', 'good2'] as $name) {
            $this->serve(self::lookupName($name), self::pictureAt("https://s3.example/{$name}.png"));
            $this->serve("https://s3.example/{$name}.png", self::png());
        }

        $this->anHourLater();
        $this->anHourLater();

        self::assertNotNull($this->row($good[0])->logo_url);
        self::assertNotNull($this->row($good[1])->logo_url);
        self::assertSame(2, $this->timesAsked('bad'), 'one lookup, tried twice, then a day of rest');

        // The day is over: it is asked again, and not only after a week.
        $this->letTimePass(86400);
        $this->anHourLater();
        self::assertSame(4, $this->timesAsked('bad'));
        self::assertNull($this->row($bad)->logo_url);
    }

    /** More waiting names than a run has places. */
    public function testWhileKeybaseIsDownWaitingNamesLeavePlacesForOwnAddresses(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $this->validator(sprintf('k%02d', $i), '', "name{$i}");
        }
        $own = $this->validator('z', 'https://cdn.example/z.png');
        $this->serve('https://cdn.example/z.png', self::png());

        $this->anHourLater();
        self::assertNull($this->row($own)->logo_url, 'fixture: the names fill the first run');
        $this->anHourLater();

        self::assertNotNull($this->row($own)->logo_url);
    }

    public function testAllowingWithoutAPictureToFetchLeavesItDue(): void
    {
        $id = $this->validator('a', 'https://cdn.example/a.png');
        ValidatorLogoService::remove($id);

        self::assertSame('allowed', ValidatorLogoService::allow($id));
        self::assertNull($this->row($id)->logo_url);
    }

    public function testRemovingAnUnknownValidatorChangesNothing(): void
    {
        self::assertSame('not_found', ValidatorLogoService::remove(999_999_999));
    }

    public function testSearchMatchesPartOfANameOrTheWholeAddress(): void
    {
        $id = $this->validator('a', 'https://cdn.example/a.png');
        $this->set($id, ['moniker' => 'Harbor 100% Nodes']);
        $ids = static fn (string $term): array => array_map(
            static fn (object $r): int => (int) $r->id,
            ValidatorRepository::searchForLogoStaff($term, 20)
        );

        self::assertSame([$id], $ids('bor 100%'));
        self::assertSame([$id], $ids(self::PREFIX . 'a'));
        self::assertSame([], $ids(self::PREFIX), 'an address matches whole or not at all');
        self::assertSame([], $ids('  '));
    }

    // ── fixtures ────────────────────────────────────────────────────

    private function clear(): void
    {
        $GLOBALS['wpdb']->query(
            'DELETE FROM `' . ValidatorRepository::table() . "` WHERE operator_address LIKE '" . self::PREFIX . "%'"
        );
    }

    private function validator(string $key, string $icon, string $keybase = ''): int
    {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->query($wpdb->prepare(
            'INSERT INTO `' . ValidatorRepository::table() . '` (operator_address, chain_id, expires_at) VALUES (%s, %d, UTC_TIMESTAMP())',
            self::PREFIX . $key,
            $this->chainId
        ));
        self::assertSame('', $wpdb->last_error, 'fixture: validator');
        $id = (int) $wpdb->insert_id;
        $this->publish($key, $icon, $keybase);

        return $id;
    }

    /** A run in a process of its own, an hour after the last one. */
    private function anHourLater(): void
    {
        $this->letTimePass(3600);
        (new \ReflectionClass(KeybaseLogoResolver::class))->setStaticPropertyValue('down', false);
        ValidatorLogoService::fetchPublished();
    }

    private function letTimePass(int $seconds): void
    {
        $GLOBALS['wpdb']->query($GLOBALS['wpdb']->prepare(
            'UPDATE `' . ValidatorRepository::table() . "` SET logo_checked_at = logo_checked_at - INTERVAL %d SECOND WHERE operator_address LIKE '" . self::PREFIX . "%%'",
            $seconds
        ));
        self::assertSame('', $GLOBALS['wpdb']->last_error);
    }

    private static function lookupName(string $name): string
    {
        return "https://keybase.io/_/api/1.0/user/lookup.json?usernames={$name}&fields=pictures";
    }

    private function timesAsked(string $name): int
    {
        return count(array_keys(array_column($GLOBALS['__logo_requests'], 0), self::lookupName($name), true));
    }

    private function cosmosValidator(string $key, string $identity): int
    {
        $id = $this->validator($key, '');
        $this->set($id, ['chain_id' => (string) ChainRepository::resolveIdAnyState('cosmos'), 'identity' => $identity]);

        return $id;
    }

    private static function lookup(string $identity): string
    {
        return "https://keybase.io/_/api/1.0/user/lookup.json?key_suffix={$identity}&fields=pictures";
    }

    private static function pictureAt(string $url): string
    {
        return (string) json_encode(['them' => [['pictures' => ['primary' => ['url' => $url]]]]]);
    }

    private function publish(string $key, string $icon, string $keybase = ''): void
    {
        $this->published[self::PREFIX . $key] = ['icon' => $icon, 'keybase' => $keybase];
        set_transient('bcc_sol_names_' . $this->chainId, ['raw' => [], 'logos' => $this->published], 3600);
    }

    private function serve(string $url, string $body): void
    {
        $GLOBALS['__logo_wire'][$url] = ['code' => 200, 'body' => $body];
    }

    /** A 1×1 PNG, with the header's size rewritten when asked. */
    private static function png(int $width = 1, int $height = 1): string
    {
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

        return substr($png, 0, 16) . pack('NN', $width, $height) . substr($png, 24);
    }

    private function row(int $id): object
    {
        $wpdb = $GLOBALS['wpdb'];
        $row  = $wpdb->get_row($wpdb->prepare(
            'SELECT logo_url, logo_source_ref, logo_checked_at FROM `' . ValidatorRepository::table() . '` WHERE id = %d',
            $id
        ));
        self::assertNotNull($row);

        return $row;
    }

    /** @param array<string, string> $values */
    private function set(int $id, array $values): void
    {
        $GLOBALS['wpdb']->update(ValidatorRepository::table(), $values, ['id' => $id]);
        self::assertSame('', $GLOBALS['wpdb']->last_error);
    }
}
