<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Log\Logger;
use BCC\Core\Media\ClosedFolder;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\REST\RemovalRequestDeskEndpoint;
use BCC\Trust\Core\Repositories\BlockedFileRepository;
use BCC\Trust\Core\Repositories\RemovalRequestLogRepository;
use BCC\Trust\Core\Repositories\RemovalRequestRepository;
use BCC\Trust\Core\Services\PictureBlockService;
use BCC\Trust\Core\Services\RemovalRequestAlerts;
use BCC\Trust\Core\Services\RemovalRequestDesk;
use BCC\Trust\Core\Services\RemovalRequestWatch;
use BCC\Trust\Core\Support\RemovalRequestSettings;
use BCC\Trust\Core\Support\RequestPeople;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The people who answer removal requests, on a real database: who may open
 * them, what each step does and leaves behind, and when it rings.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(RemovalRequestDesk::class)]
#[CoversClass(RemovalRequestDeskEndpoint::class)]
#[CoversClass(RemovalRequestWatch::class)]
#[CoversClass(RemovalRequestAlerts::class)]
#[CoversClass(RemovalRequestLogRepository::class)]
#[CoversClass(RequestPeople::class)]
final class RemovalRequestDeskIntegrationTest extends TestCase
{
    private const FIRST  = 3;
    private const SECOND = 4;
    private const PLACE  = 'https://cms.bcc.test/wp-content/uploads/2027/01/cover-aaaaaaaaaaaaaaaa.jpg';

    /** Saturday, 2 January 2027, 10:00 UTC. */
    private const NOW = 1798884000;

    private string $base;

    protected function setUp(): void
    {
        require_once __DIR__ . '/removal-request-stubs.php';
        define('BCC_ENCRYPTION_KEY', 'a key for this test');
        define('BCC_FRONTEND_ORIGIN', 'https://app.bcc.test');
        define('BCC_REQUEST_PEOPLE', '3, 4,x,9');
        define('BCC_REQUEST_WATCH_URL', 'https://monitor.test/secret-key');
        global $wpdb;
        $wpdb->clearFaultInjection();
        self::emptyTables();
        $GLOBALS['__rr'] = ['used' => [], 'asked' => [], 'jobs' => [], 'mail' => true, 'sent' => [], 'pushed' => [], 'told' => []];
        $GLOBALS['__bcc_test_options'][RemovalRequestSettings::OPTION] = '1';
        Logger::reset();
        $this->base = str_replace('\\', '/', (string) realpath(sys_get_temp_dir())) . '/bcc-desk-' . bin2hex(random_bytes(6));
        mkdir($this->base . '/closed', 0777, true);
        mkdir($this->base . '/web/uploads/2027/01', 0777, true);
        file_put_contents($this->picture(), 'the picture');
        $wpdb->query("INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES (500, '_wp_attached_file', '2027/01/cover-aaaaaaaaaaaaaaaa.jpg')");
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        self::emptyTables();
        unset($GLOBALS['__bcc_test_options'][RemovalRequestSettings::OPTION]);
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->base, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->base);
    }

    private static function emptyTables(): void
    {
        global $wpdb;
        foreach ([TableRegistry::blockedFiles(), TableRegistry::removalRequests(), TableRegistry::removalRequestLog()] as $table) {
            $wpdb->query("DELETE FROM {$table}");
        }
        $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE post_id = 500");
    }

    private function picture(): string
    {
        return $this->base . '/web/uploads/2027/01/cover-aaaaaaaaaaaaaaaa.jpg';
    }

    private static function request(int $age = 0, string $place = self::PLACE, int $now = self::NOW): int
    {
        return (new RemovalRequestRepository())->add([
            'client_key'  => wp_generate_uuid4(),
            'number'      => 'AAAA-' . random_int(2222, 9999),
            'kind'        => 'intimate_picture',
            'details'     => ['place' => $place, 'words' => 'My words', 'contact' => 'Person@example.test', 'name' => 'Typed Name'],
            'good_faith'  => true,
            'received_at' => gmdate('Y-m-d H:i:s', $now - $age),
        ])['id'];
    }

    private function desk(?string $uploads = 'uploads'): RemovalRequestDesk
    {
        $files = new BlockedFileRepository();
        $web   = $this->base . '/web';
        $areas = ['users' => $web . '/users', 'groups' => $web . '/groups', 'uploads' => $uploads === null ? null : $web . '/' . $uploads];

        return new RemovalRequestDesk(
            new RemovalRequestRepository(),
            new RemovalRequestLogRepository(),
            $files,
            new PictureBlockService($files, ClosedFolder::at($this->base . '/closed', $web), $areas)
        );
    }

    private static function look(int $now): bool
    {
        return (new RemovalRequestWatch(new RemovalRequestRepository(), new RemovalRequestAlerts()))->look($now);
    }

    private static function column(string $name): mixed
    {
        global $wpdb;

        return $wpdb->get_var('SELECT ' . $name . ' FROM ' . TableRegistry::removalRequests() . ' ORDER BY id LIMIT 1');
    }

    /** @return list<string> the steps of every request, oldest first */
    private static function steps(): array
    {
        global $wpdb;

        return array_map(static fn (object $row): string => $row->user_id . ' ' . $row->step, $wpdb->get_results('SELECT user_id, step FROM ' . TableRegistry::removalRequestLog() . ' ORDER BY id'));
    }

    // ── who ──────────────────────────────────────────────────────────

    public function testOnlyTheNamedAdministratorsMayOpenIt(): void
    {
        self::assertSame([3, 4], RequestPeople::ids(), 'number 9 is named and is no administrator');
        foreach ([3 => true, 4 => true, 5 => false, 9 => false, 0 => false] as $who => $may) {
            $GLOBALS['__rr']['me'] = $who;
            $answer = RemovalRequestDeskEndpoint::mayOpen();
            self::assertSame($may, $answer === true, "number {$who}");
            if ($answer !== true) {
                self::assertSame('bcc_not_found', $answer->get_error_code());
            }
        }
    }

    public function testTheRoutesAnswerAndKeepNothingInACache(): void
    {
        $id = self::request();
        $GLOBALS['__rr']['me'] = self::FIRST;

        $list = RemovalRequestDeskEndpoint::page(new \WP_REST_Request(['state' => 'open', 'page' => 1]));
        $one  = RemovalRequestDeskEndpoint::one(new \WP_REST_Request(['id' => $id]));
        $took = RemovalRequestDeskEndpoint::act(new \WP_REST_Request(['id' => $id, 'action' => 'take']));
        $none = RemovalRequestDeskEndpoint::one(new \WP_REST_Request(['id' => $id + 1]));

        self::assertSame([200, 200, 200, 404], [$list->status, $one->status, $took->status, $none->status]);
        self::assertSame(['no-store'], array_values(array_unique([$list->headers['Cache-Control'], $one->headers['Cache-Control'], $took->headers['Cache-Control'], $none->headers['Cache-Control']])));
        self::assertSame($id, $list->data['data']['items'][0]['id']);
        self::assertSame(self::PLACE, $one->data['data']['details']['place']);
        self::assertSame('Person 3', $took->data['data']['request']['taken_by']);
    }

    // ── reading ──────────────────────────────────────────────────────

    public function testTheListShowsNothingThatWasTyped(): void
    {
        $over = self::request(48 * 3600 + 60, now: time());
        $old  = self::request(3 * 3600 + 60, now: time());
        $new  = self::request(60, now: time());

        $page = $this->desk()->page(true, 1);

        self::assertSame([$over, $old, $new], array_column($page['items'], 'id'), 'the oldest first');
        self::assertFalse($page['has_more']);
        self::assertSame([-1, 44, 47], array_column($page['items'], 'hours_left'), 'below 0 from the first minute over its time');
        foreach (['bcc.test', 'My words', 'example.test', 'Typed'] as $part) {
            self::assertStringNotContainsString($part, (string) json_encode($page, JSON_UNESCAPED_SLASHES));
        }
        self::assertSame([], self::steps());
    }

    public function testALongListHasPages(): void
    {
        for ($i = 0; $i < RemovalRequestDesk::PER_PAGE + 1; $i++) {
            self::request($i);
        }

        $first = $this->desk()->page(true, 1);
        $last  = $this->desk()->page(true, 2);

        self::assertSame([RemovalRequestDesk::PER_PAGE, true, 1, false], [count($first['items']), $first['has_more'], count($last['items']), $last['has_more']]);
    }

    public function testEveryOpeningIsWrittenDownOrDoesNotHappen(): void
    {
        global $wpdb;
        $id = self::request();

        $seen = $this->desk()->open($id, self::SECOND);

        self::assertSame(['place' => self::PLACE, 'words' => 'My words', 'contact' => 'Person@example.test', 'name' => 'Typed Name'], $seen['details']);
        self::assertSame([['Person 4', 'opened']], array_map(static fn (array $step): array => [$step['by'], $step['step']], $seen['steps']));
        self::assertNull($seen['taken_by'], 'looking is not taking');

        $wpdb->failQueriesMatching = '/INSERT INTO \S*bcc_removal_request_log/';
        self::assertSame('bcc_unavailable', $this->desk()->open($id, self::SECOND)['error']);
    }

    // ── steps ────────────────────────────────────────────────────────

    public function testWhoeverTookItFirstKeepsIt(): void
    {
        $id = self::request();

        $this->desk()->act($id, self::FIRST, 'take', []);
        $again = $this->desk()->act($id, self::SECOND, 'take', []);

        self::assertSame('Person 3', $again['request']['taken_by']);
        self::assertSame(['3 took', '4 took'], self::steps());
    }

    public function testBlockUndoAndCloseWithTheNamedPlace(): void
    {
        $id = self::request();

        $blocked = $this->desk()->act($id, self::FIRST, 'block', []);
        self::assertSame([PictureBlockService::BLOCKED, 1], [$blocked['result']['status'], $blocked['result']['files']]);
        self::assertFileDoesNotExist($this->picture());
        self::assertSame('Person 3', $blocked['request']['taken_by'], 'a step takes it too');
        $block = $blocked['request']['blocks'][0];
        self::assertSame([1, 1, 'Person 3'], [$block['files'], $block['closed'], $block['by']]);

        copy($this->base . '/closed/' . $block['block'] . '/0', $this->base . '/web/uploads/2027/01/cover-bbbbbbbbbbbbbbbb.jpg');
        $same = $this->desk()->act($id, self::FIRST, 'same_elsewhere', ['block' => $block['block']]);
        self::assertSame(['/wp-content/uploads/2027/01/cover-bbbbbbbbbbbbbbbb.jpg'], $same['result']['addresses']);

        self::assertSame('closed', $this->desk()->act($id, self::FIRST, 'close', ['outcome' => 'removed'])['result']['status']);
        self::assertSame('bcc_conflict', $this->desk()->act($id, self::FIRST, 'block', [])['error']);
        self::assertSame([], $this->desk()->page(true, 1)['items']);
        self::assertSame('removed', $this->desk()->page(false, 1)['items'][0]['outcome']);

        self::assertSame('bcc_conflict', $this->desk()->act($id, self::FIRST, 'undo', ['block' => $block['block']])['error'], 'not the person who closed it');
        $undone = $this->desk()->act($id, self::SECOND, 'undo', ['block' => $block['block']]);
        self::assertSame([PictureBlockService::RESTORED, 0], [$undone['result']['status'], $undone['request']['blocks'][0]['closed']]);
        self::assertSame([null, null, null], [$undone['request']['closed_at'], $undone['request']['closed_by'], $undone['request']['outcome']], 'it is open again');
        self::assertFileExists($this->picture());
        self::assertSame(['3 asked_to_block', '3 result', '3 searched', '3 removed', '4 asked_to_bring_back', '4 opened_again', '4 result'], self::steps());
        self::assertStringNotContainsString('bcc.test', (string) json_encode($GLOBALS['wpdb']->get_col('SELECT note FROM ' . TableRegistry::removalRequestLog())), 'notes are encrypted');
        self::assertSame(self::PLACE, $this->desk()->open($id, self::FIRST)['steps'][7]['note']);
    }

    public function testAnotherAddressCanBeBlocked(): void
    {
        $id = self::request(place: 'On somebody\'s profile');

        self::assertSame(PictureBlockService::NOT_CLEAR, $this->desk()->act($id, self::FIRST, 'block', [])['result']['status']);
        self::assertSame(PictureBlockService::BLOCKED, $this->desk()->act($id, self::FIRST, 'block', ['address' => self::PLACE])['result']['status']);
        $results = array_filter($this->desk()->open($id, self::FIRST)['steps'], static fn (array $step): bool => $step['step'] === 'result');
        self::assertSame([PictureBlockService::BLOCKED, PictureBlockService::NOT_CLEAR], array_column($results, 'note'), 'what came of each, newest first');
    }

    public function testAnAddressThatIsNoTextBlocksNothing(): void
    {
        $id = self::request();
        foreach ([['a'], "\xFF", 5] as $address) {
            self::assertSame('bcc_invalid_request', $this->desk()->act($id, self::FIRST, 'block', ['address' => $address])['error']);
        }
        self::assertFileExists($this->picture());
    }

    public function testAPictureThatWasFoundAndIsOnlineAgainCanOnlyBeRefused(): void
    {
        $id    = self::request();
        $block = $this->desk()->act($id, self::FIRST, 'block', [])['request']['blocks'][0]['block'];
        $close = fn (string $outcome): array => $this->desk()->act($id, self::FIRST, 'close', ['outcome' => $outcome, 'reason' => 'A reason']);
        self::assertSame('bcc_conflict', $close('not_found')['error'], 'it was found');

        $this->desk()->act($id, self::FIRST, 'undo', ['block' => $block]);
        self::assertSame('bcc_conflict', $close('not_found')['error']);
        self::assertSame('bcc_conflict', $close('removed')['error']);
        self::assertSame('waits_for_second', $close('refused')['result']['status']);
    }

    public function testOncePartOfItWasBroughtBackEveryEndingNeedsBoth(): void
    {
        file_put_contents($this->base . '/web/uploads/2027/01/cover-bbbbbbbbbbbbbbbb.jpg', 'another picture');
        $id    = self::request();
        $block = $this->desk()->act($id, self::FIRST, 'block', [])['request']['blocks'][0]['block'];
        $this->desk()->act($id, self::FIRST, 'undo', ['block' => $block]);
        $this->desk()->act($id, self::FIRST, 'block', ['address' => str_replace('aaaaaaaaaaaaaaaa', 'bbbbbbbbbbbbbbbb', self::PLACE)]);
        $close = fn (int $who, string $outcome, string $reason = 'The first was the wrong one'): array => $this->desk()->act($id, $who, 'close', ['outcome' => $outcome, 'reason' => $reason]);

        self::assertSame('bcc_invalid_request', $close(self::FIRST, 'removed', '')['error']);
        $asked = $close(self::FIRST, 'removed');
        self::assertSame(['waits_for_second', 'Person 3', 'removed', null], [$asked['result']['status'], $asked['request']['asked_by'], $asked['request']['asked_for'], $asked['request']['outcome']]);
        self::assertSame('bcc_conflict', $close(self::FIRST, 'removed')['error']);
        self::assertSame('removed: The first was the wrong one', $this->desk()->open($id, self::SECOND)['steps'][1]['note']);

        self::assertSame('removed', $close(self::SECOND, 'removed')['request']['outcome']);

        // Open again, and nobody has asked.
        $other = $this->desk()->page(false, 1)['items'][0]['blocks'][1]['block'];
        $again = $this->desk()->act($id, self::FIRST, 'undo', ['block' => $other])['request'];
        self::assertSame([null, null, null], [$again['closed_at'], $again['asked_by'], $again['asked_for']]);
    }

    public function testAnotherAnswerIsNoAgreement(): void
    {
        $id    = self::request();
        $block = $this->desk()->act($id, self::FIRST, 'block', [])['request']['blocks'][0]['block'];
        $this->desk()->act($id, self::FIRST, 'undo', ['block' => $block]);
        $close = fn (int $who, string $outcome): array => $this->desk()->act($id, $who, 'close', ['outcome' => $outcome, 'reason' => 'A reason'])['result'];
        self::assertSame('waits_for_second', $close(self::FIRST, 'refused')['status']);

        // The other person finds that it has to go.
        $this->desk()->act($id, self::SECOND, 'block', []);
        self::assertSame('waits_for_second', $close(self::SECOND, 'removed')['status']);
        self::assertSame('closed', $close(self::FIRST, 'removed')['status']);
        self::assertFileDoesNotExist($this->picture());
    }

    public function testBroughtBackAfterClosingItRingsAgainAndNeedsBoth(): void
    {
        $id    = self::request();
        $block = $this->desk()->act($id, self::FIRST, 'block', [])['request']['blocks'][0]['block'];
        $this->desk()->act($id, self::FIRST, 'close', ['outcome' => 'removed']);
        $this->desk()->act($id, self::SECOND, 'undo', ['block' => $block]);

        self::look(self::NOW + 25 * 3600);
        self::assertCount(2, $GLOBALS['__rr']['sent']);
        self::assertSame('waits_for_second', $this->desk()->act($id, self::SECOND, 'close', ['outcome' => 'refused', 'reason' => 'It shows a house'])['result']['status']);
        self::assertSame('closed', $this->desk()->act($id, self::FIRST, 'close', ['outcome' => 'refused', 'reason' => 'It shows a house'])['result']['status']);
    }

    public function testOneThatIsClosedWhileItsPictureComesBackIsOpenAgain(): void
    {
        global $wpdb;
        $id    = self::request();
        $block = $this->desk()->act($id, self::FIRST, 'block', [])['request']['blocks'][0]['block'];
        // At the moment the file is back, somebody closes the request.
        self::assertNotFalse($wpdb->query('CREATE TRIGGER rr_closes AFTER UPDATE ON ' . TableRegistry::blockedFiles() . ' FOR EACH ROW
            UPDATE ' . TableRegistry::removalRequests() . " SET outcome = 'removed', closed_by = 4, closed_at = '2027-01-02 10:00:00'"), $wpdb->last_error);
        try {
            $undone = $this->desk()->act($id, self::FIRST, 'undo', ['block' => $block]);
        } finally {
            $wpdb->query('DROP TRIGGER rr_closes');
        }

        self::assertSame(PictureBlockService::RESTORED, $undone['result']['status']);
        self::assertSame([null, 'Person 3'], [$undone['request']['closed_at'], $undone['request']['taken_by']]);
        self::assertContains('3 opened_again', self::steps());
    }

    public function testItIsOpenAgainBeforeAnythingMoves(): void
    {
        $id    = self::request();
        $block = $this->desk()->act($id, self::FIRST, 'block', [])['request']['blocks'][0]['block'];
        $this->desk()->act($id, self::FIRST, 'close', ['outcome' => 'removed']);

        try {
            // A folder that is no text stops the server in the middle.
            $this->desk(null)->act($id, self::SECOND, 'undo', ['block' => $block]);
            self::fail('precondition: it stops');
        } catch (\TypeError) {
            self::assertNull(self::column('closed_at'));
        }
    }

    public function testBringingBackLeavesAnOpenQuestionToTheOtherPerson(): void
    {
        $id = self::request();
        $this->desk()->act($id, self::FIRST, 'undo', ['block' => $this->desk()->act($id, self::FIRST, 'block', [])['request']['blocks'][0]['block']]);
        $blocks = $this->desk()->act($id, self::FIRST, 'block', [])['request']['blocks'];
        $closed = array_values(array_filter($blocks, static fn (array $block): bool => $block['closed'] > 0))[0];
        self::assertSame('waits_for_second', $this->desk()->act($id, self::FIRST, 'close', ['outcome' => 'removed', 'reason' => 'It is the one'])['result']['status']);

        self::assertSame(PictureBlockService::RESTORED, $this->desk()->act($id, self::SECOND, 'undo', ['block' => $closed['block']])['result']['status']);

        self::assertSame((string) self::FIRST, self::column('asked_by'), 'so it keeps ringing');
        $this->desk()->act($id, self::SECOND, 'block', []);
        self::assertSame('waits_for_second', $this->desk()->act($id, self::SECOND, 'close', ['outcome' => 'removed', 'reason' => 'It is the one'])['result']['status'], 'the first yes was for what was offline then');
    }

    public function testTwoRequestsForOnePictureShareItsBlock(): void
    {
        $first  = self::request();
        $second = self::request();
        $third  = self::request();
        $block  = $this->desk()->act($first, self::FIRST, 'block', [])['request']['blocks'][0];
        self::assertSame(0, $block['others']);

        $also = $this->desk()->act($second, self::FIRST, 'block', []);
        self::assertSame(PictureBlockService::ALREADY, $also['result']['status']);
        self::assertSame([$block['block'], 1, 1], [$also['request']['blocks'][0]['block'], $also['request']['blocks'][0]['closed'], $also['request']['blocks'][0]['others']]);
        self::assertSame('bcc_conflict', $this->desk()->act($second, self::FIRST, 'close', ['outcome' => 'not_found', 'reason' => 'x'])['error']);
        self::assertSame('closed', $this->desk()->act($second, self::FIRST, 'close', ['outcome' => 'removed'])['result']['status'], 'it is offline, so no reason');
        $this->desk()->act($third, self::FIRST, 'close', ['outcome' => 'not_found', 'reason' => 'Another one']);

        $undone = $this->desk()->act($first, self::FIRST, 'undo', ['block' => $block['block']]);
        self::assertSame([PictureBlockService::RESTORED, 1], [$undone['result']['status'], $undone['request']['blocks'][0]['others']]);
        self::assertSame([$first, $second], array_column($this->desk()->page(true, 1)['items'], 'id'), 'the second one is open again, the third is not');
        self::assertSame(['Person 3', null], array_column($this->desk()->page(true, 1)['items'], 'taken_by'), 'so it rings');
        self::assertSame('opened_again', $this->desk()->open($second, self::SECOND)['steps'][1]['step']);
        self::assertSame('waits_for_second', $this->desk()->act($second, self::FIRST, 'close', ['outcome' => 'refused', 'reason' => 'It shows a house'])['result']['status']);
    }

    public function testBlockingTwiceIsNoSecondBlock(): void
    {
        $id = self::request();
        $this->desk()->act($id, self::FIRST, 'block', []);
        $again = $this->desk()->act($id, self::FIRST, 'block', []);

        self::assertSame([PictureBlockService::ALREADY, 1, 0], [$again['result']['status'], count($again['request']['blocks']), $again['request']['blocks'][0]['others']]);
        self::assertSame('', self::column('also_block'));
    }

    public function testWithNothingOfflineItTakesAReason(): void
    {
        foreach (['removed', 'not_found'] as $outcome) {
            $id = self::request();
            self::assertSame('bcc_invalid_request', $this->desk()->act($id, self::FIRST, 'close', ['outcome' => $outcome])['error']);
            self::assertSame('closed', $this->desk()->act($id, self::FIRST, 'close', ['outcome' => $outcome, 'reason' => 'Its member deleted it'])['result']['status']);
        }
    }

    public function testAPictureThatWasDeletedMeanwhileStopsNoEnding(): void
    {
        global $wpdb;
        foreach (['removed', 'refused'] as $outcome) {
            file_put_contents($this->picture(), 'the picture');
            $id    = self::request();
            $block = $this->desk()->act($id, self::FIRST, 'block', [])['request']['blocks'][0]['block'];
            $wpdb->query("UPDATE {$wpdb->postmeta} SET meta_key = 'x' WHERE post_id = 500");
            $undone = $this->desk()->act($id, self::FIRST, 'undo', ['block' => $block]);
            self::assertSame([PictureBlockService::GONE, 0, 1], [$undone['result']['status'], $undone['request']['blocks'][0]['closed'], $undone['request']['blocks'][0]['gone']]);

            $ended = $this->desk()->act($id, self::SECOND, 'close', ['outcome' => $outcome, 'reason' => 'Its member deleted it']);
            self::assertSame($outcome === 'refused' ? 'waits_for_second' : 'closed', $ended['result']['status']);
            self::assertFileDoesNotExist($this->picture());
            self::assertFileExists($this->base . '/closed/' . $block . '/0');
            $wpdb->query("UPDATE {$wpdb->postmeta} SET meta_key = '_wp_attached_file' WHERE post_id = 500");
        }
    }

    public function testABlockOfAnotherRequestIsNotFound(): void
    {
        $block = $this->desk()->act(self::request(), self::FIRST, 'block', [])['request']['blocks'][0]['block'];
        // The other request has a block of its own.
        file_put_contents($this->base . '/web/uploads/2027/01/cover-bbbbbbbbbbbbbbbb.jpg', 'another picture');
        $other = self::request(0, str_replace('aaaaaaaaaaaaaaaa', 'bbbbbbbbbbbbbbbb', self::PLACE));
        self::assertSame('blocked', $this->desk()->act($other, self::FIRST, 'block', [])['result']['status']);

        foreach (['undo', 'same_elsewhere'] as $action) {
            self::assertSame('bcc_not_found', $this->desk()->act($other, self::FIRST, $action, ['block' => $block])['error']);
        }
        self::assertFileDoesNotExist($this->picture());
    }

    public function testAStepThatIsNotWrittenDownDoesNotHappen(): void
    {
        global $wpdb;
        $id = self::request();
        $wpdb->failQueriesMatching = '/INSERT INTO \S*bcc_removal_request_log/';

        foreach ([['take', []], ['block', []], ['close', ['outcome' => 'not_found', 'reason' => 'Nothing there']]] as [$action, $input]) {
            self::assertSame('bcc_unavailable', $this->desk()->act($id, self::FIRST, $action, $input)['error'], $action);
        }
        self::assertFileExists($this->picture());
        self::assertSame('0', self::column('taken_by'));
        self::assertNull(self::column('closed_at'));
    }

    public function testARefusalNeedsAReasonBothPeopleAndThePicturesBack(): void
    {
        $id    = self::request();
        $block = $this->desk()->act($id, self::FIRST, 'block', [])['request']['blocks'][0]['block'];
        $close = fn (int $who, string $reason = 'It shows a house'): array => $this->desk()->act($id, $who, 'close', ['outcome' => 'refused', 'reason' => $reason]);

        self::assertSame('bcc_conflict', $close(self::FIRST)['error'], 'the picture is still away');
        $this->desk()->act($id, self::FIRST, 'undo', ['block' => $block]);
        self::assertSame('bcc_invalid_request', $close(self::FIRST, '')['error']);

        $first = $close(self::FIRST);
        self::assertSame(['waits_for_second', 'Person 3', null], [$first['result']['status'], $first['request']['asked_by'], $first['request']['closed_at']]);
        self::assertSame('bcc_conflict', $close(self::FIRST)['error'], 'not twice the same person');

        $second = $close(self::SECOND);
        self::assertSame(['closed', 'refused', 'Person 4'], [$second['result']['status'], $second['request']['outcome'], $second['request']['closed_by']]);
        self::assertSame(['3 asked_to_block', '3 result', '3 asked_to_bring_back', '3 result', '3 asked_to_close', '4 refused'], self::steps());
    }

    public function testWhatIsNoStepIsRefused(): void
    {
        $id = self::request();
        foreach ([['forget', []], ['close', []], ['close', ['outcome' => 'test']], ['close', ['outcome' => 'removed', 'reason' => str_repeat('a', 2001)]], ['block', ['address' => str_repeat('a', 2001)]]] as [$action, $input]) {
            self::assertSame('bcc_invalid_request', $this->desk()->act($id, self::FIRST, $action, $input)['error']);
        }
        self::assertSame([], self::steps());
    }

    // ── the alerts ───────────────────────────────────────────────────

    public function testItRingsBothAtOnceAndAgainUntilSomebodyHasIt(): void
    {
        self::request();
        $id = self::request();

        self::assertTrue(self::look(self::NOW));
        self::assertSame(['person3@example.test', 'person4@example.test'], array_column($GLOBALS['__rr']['sent'], 'to'), 'two requests ring as one');
        self::assertSame([3, 4], array_column($GLOBALS['__rr']['pushed'], 0));
        foreach (['bcc.test/wp-content', 'AAAA-', 'picture', 'Typed', 'words'] as $part) {
            self::assertStringNotContainsStringIgnoringCase($part, (string) json_encode([$GLOBALS['__rr']['sent'], $GLOBALS['__rr']['pushed']], JSON_UNESCAPED_SLASHES));
        }
        self::assertStringContainsString('https://app.bcc.test/admin/requests', $GLOBALS['__rr']['sent'][0]['body']);

        self::look(self::NOW + RemovalRequestWatch::AGAIN - 1);
        self::assertCount(2, $GLOBALS['__rr']['sent']);
        self::look(self::NOW + RemovalRequestWatch::AGAIN);
        self::assertCount(4, $GLOBALS['__rr']['sent']);

        $this->desk()->act($id, self::FIRST, 'take', []);
        self::look(self::NOW + 2 * RemovalRequestWatch::AGAIN);
        self::assertCount(6, $GLOBALS['__rr']['sent'], 'the other one still waits');
        $this->desk()->act($id - 1, self::FIRST, 'take', []);
        self::look(self::NOW + 3 * RemovalRequestWatch::AGAIN);
        self::assertCount(6, $GLOBALS['__rr']['sent']);
    }

    public function testNewRequestsRingAtMostEveryHalfHour(): void
    {
        $this->desk()->act(self::request(), self::FIRST, 'take', []);
        self::request();
        self::look(self::NOW);
        self::assertCount(2, $GLOBALS['__rr']['sent']);

        self::request();
        self::look(self::NOW + RemovalRequestWatch::PAUSE - 1);
        self::assertCount(2, $GLOBALS['__rr']['sent']);
        self::look(self::NOW + RemovalRequestWatch::PAUSE);
        self::assertCount(4, $GLOBALS['__rr']['sent']);
    }

    public function testWhenTheServerHasBlockedAllItMayEverybodyHearsItAtOnceAndOnlyOnce(): void
    {
        $files   = new BlockedFileRepository();
        $web     = $this->base . '/web';
        $blocker = new PictureBlockService($files, ClosedFolder::at($this->base . '/closed', $web), ['users' => $web . '/users', 'groups' => $web . '/groups', 'uploads' => $web . '/uploads']);

        // A block that works is no alert.
        $id = self::request();
        $blocker->blockForRequest($id, self::PLACE);
        self::assertFileDoesNotExist($this->picture());
        self::assertSame([], $GLOBALS['__rr']['jobs']);
        $blocker->undo((string) $files->blockOf(['uploads/2027/01/cover-aaaaaaaaaaaaaaaa']), self::FIRST);

        $GLOBALS['__rr']['used']['picture_block:server'] = PictureBlockService::AUTOMATIC_PER_HOUR;
        $blocker->blockForRequest($id, self::PLACE);
        $blocker->blockForRequest(self::request(), self::PLACE);

        self::assertFileExists($this->picture());
        self::assertSame([[RemovalRequestAlerts::HOOK, []]], $GLOBALS['__rr']['jobs']);
        RemovalRequestAlerts::ringLimit();
        self::assertSame(['person3@example.test', 'person4@example.test'], array_column($GLOBALS['__rr']['sent'], 'to'));
        self::assertStringContainsString('no more pictures by itself', $GLOBALS['__rr']['sent'][0]['body']);
        // The waiting requests ring all the same.
        self::look(self::NOW);
        self::assertCount(4, $GLOBALS['__rr']['sent']);
    }

    public function testFrom24HoursLeftItRingsEveryFourHoursUntilItIsClosed(): void
    {
        $id = self::request(24 * 3600 - 1);
        self::look(self::NOW - 3600);
        $this->desk()->act($id, self::FIRST, 'take', []);
        self::look(self::NOW);
        self::assertCount(2, $GLOBALS['__rr']['sent'], 'only the alert about a new one');
        self::assertStringNotContainsString('less than 24 hours', $GLOBALS['__rr']['sent'][0]['body']);

        self::assertTrue(self::look(self::NOW + 1));
        self::look(self::NOW + 301);
        self::look(self::NOW + RemovalRequestWatch::AGAIN);
        self::assertCount(4, $GLOBALS['__rr']['sent'], 'at once, although the last alert was an hour ago');
        self::assertStringContainsString('less than 24 hours', $GLOBALS['__rr']['sent'][2]['body']);
        self::assertTrue(self::look(self::NOW + 1 + RemovalRequestWatch::AGAIN));
        self::assertCount(6, $GLOBALS['__rr']['sent']);

        $this->desk()->act($id, self::FIRST, 'close', ['outcome' => 'not_found', 'reason' => 'Nothing there']);
        self::look(self::NOW + 1 + 2 * RemovalRequestWatch::AGAIN);
        self::assertCount(6, $GLOBALS['__rr']['sent']);
    }

    public function testAnAlertThatDidNotGoOutIsTriedAgainAndIsNotWell(): void
    {
        self::request(25 * 3600);
        $GLOBALS['__rr']['mail'] = false;
        self::assertFalse(self::look(self::NOW));
        self::assertNull(self::column('rung_at'));

        $GLOBALS['__rr']['mail'] = true;
        self::look(self::NOW + 300);
        self::assertCount(2, $GLOBALS['__rr']['sent']);
    }

    public function testOneThatIsOverItsTimeIsNotWellAlthoughSomebodyHasIt(): void
    {
        $id = self::request(48 * 3600 - 1);
        $this->desk()->act($id, self::FIRST, 'take', []);
        self::assertTrue(self::look(self::NOW));

        self::assertFalse(self::look(self::NOW + 1));
        self::assertFalse(self::look(self::NOW + RemovalRequestWatch::AGAIN));
        self::assertCount(4, $GLOBALS['__rr']['sent'], 'and it rings on');
    }

    public function testARefusalRingsUntilTheOtherPersonAnswers(): void
    {
        $id = self::request();
        self::look(self::NOW);
        $this->desk()->act($id, self::FIRST, 'close', ['outcome' => 'refused', 'reason' => 'It shows a house']);

        self::assertTrue(self::look(self::NOW + 300));
        self::assertCount(4, $GLOBALS['__rr']['sent']);
        self::assertTrue(self::look(self::NOW + 300 + RemovalRequestWatch::AGAIN));
        self::assertCount(6, $GLOBALS['__rr']['sent']);

        $this->desk()->act($id, self::SECOND, 'close', ['outcome' => 'refused', 'reason' => 'It shows a house']);
        self::look(self::NOW + 300 + 2 * RemovalRequestWatch::AGAIN);
        self::assertCount(6, $GLOBALS['__rr']['sent']);
    }

    public function testOneThatComesInWhileTheAlertGoesOutIsRungForToo(): void
    {
        self::request();
        $pushed = [];
        $GLOBALS['__rr']['during'] = static function () use (&$pushed): void {
            $pushed[] = count($GLOBALS['__rr']['pushed']);
            if (count($pushed) === 1) {
                self::request();
            }
        };

        self::look(self::NOW);
        self::assertSame([0, 0], $pushed, 'every mail goes out before the first push');
        unset($GLOBALS['__rr']['during']);
        self::look(self::NOW + RemovalRequestWatch::PAUSE);

        self::assertCount(4, $GLOBALS['__rr']['sent']);
    }

    public function testWhileNoMailGoesOutThePushComesEveryHalfHourOnly(): void
    {
        self::request();
        $GLOBALS['__rr']['mail'] = false;
        self::look(self::NOW);
        self::look(self::NOW + 300);

        self::assertSame([3, 4], array_column($GLOBALS['__rr']['pushed'], 0));
        RemovalRequestAlerts::ringLimit();
        self::assertCount(4, $GLOBALS['__rr']['pushed'], 'another sentence is another alert');
    }

    public function testATestThatCannotBeSavedStopsNoAlert(): void
    {
        global $wpdb;
        $monday = self::NOW + 2 * 86400 + 5 * 3600;
        self::request(0, now: $monday);
        $wpdb->failQueriesMatching = '/INSERT INTO \S*bcc_removal_requests/';

        self::assertFalse(self::look($monday));
        self::assertCount(2, $GLOBALS['__rr']['sent']);
    }

    public function testTheFormIsClosedWhileOnlyOnePersonCanAnswer(): void
    {
        self::assertTrue(RemovalRequestSettings::isOpen());
        $GLOBALS['__rr']['admins'] = [3];
        self::assertSame([3], RequestPeople::ids());
        self::assertFalse(RemovalRequestSettings::isOpen());
        self::assertFalse(self::look(self::NOW), 'the monitor hears it');
        $GLOBALS['__bcc_test_options'][RemovalRequestSettings::OPTION] = '0';
        self::assertTrue(self::look(self::NOW));
    }

    public function testEachAlertThatDidNotGoOutIsNotWellByItself(): void
    {
        $GLOBALS['__rr']['mail'] = false;
        $new = self::request();
        self::assertFalse(self::look(self::NOW), 'the alert about a new one');
        $this->desk()->act($new, self::FIRST, 'take', []);
        self::assertTrue(self::look(self::NOW));

        $this->desk()->act(self::request(25 * 3600), self::FIRST, 'take', []);
        self::assertFalse(self::look(self::NOW), 'the alert about 24 hours left');
    }

    public function testItIsNotWellWhenOneWaitsTooLongOrNothingCanBeRead(): void
    {
        global $wpdb;
        $id = self::request();
        self::assertTrue(self::look(self::NOW + RemovalRequestWatch::AGAIN - 1));
        self::assertFalse(self::look(self::NOW + RemovalRequestWatch::AGAIN));
        $this->desk()->act($id, self::FIRST, 'take', []);
        self::assertTrue(self::look(self::NOW + RemovalRequestWatch::AGAIN));

        $wpdb->failQueriesMatching = '/FROM \S*bcc_removal_requests/';
        self::assertFalse(self::look(self::NOW));
    }

    public function testTheMonitorHearsOnlyWhetherAllIsWell(): void
    {
        RemovalRequestWatch::run();
        self::request(5 * 3600, now: time());
        RemovalRequestWatch::run();
        $GLOBALS['__rr']['monitor'] = 500;
        RemovalRequestWatch::run();
        $GLOBALS['__rr']['admins'] = [];
        RemovalRequestWatch::run();

        self::assertSame(['ok', 'error', 'error'], array_map(static fn (string $url): string => str_replace('https://monitor.test/secret-key?status=', '', $url), $GLOBALS['__rr']['told']));
        self::assertStringContainsString('was not reached', (string) json_encode(Logger::$lines));
        self::assertStringNotContainsString('secret-key', (string) json_encode(Logger::$lines));
    }

    public function testEveryMondayATestRingsAndIsTaken(): void
    {
        $monday = self::NOW + 2 * 86400 + 5 * 3600; // 4 January, 15:00 UTC
        self::look($monday - 1);
        self::assertSame([], $this->desk()->page(true, 1)['items']);

        self::look($monday);
        self::look($monday + 300);

        $items = $this->desk()->page(true, 1)['items'];
        self::assertSame([['TEST-0104', 'test']], array_map(static fn (array $item): array => [$item['number'], $item['kind']], $items));
        self::assertCount(2, $GLOBALS['__rr']['sent']);
        self::look($monday + 25 * 3600);
        self::assertCount(4, $GLOBALS['__rr']['sent'], 'rings on, and has no deadline');
        self::assertStringNotContainsString('less than 24 hours', $GLOBALS['__rr']['sent'][2]['body']);

        $this->desk()->act($items[0]['id'], self::SECOND, 'take', []);
        self::assertSame('test', $this->desk()->page(false, 1)['items'][0]['outcome']);
        self::look($monday + 600);
        self::assertSame([], $this->desk()->page(true, 1)['items'], 'one a week');
    }

    public function testWithTheFormSwitchedOffNoTestComesButARequestStillRings(): void
    {
        $GLOBALS['__bcc_test_options'][RemovalRequestSettings::OPTION] = '0';
        self::request();

        self::look(self::NOW + 2 * 86400 + 6 * 3600);

        self::assertCount(1, $this->desk()->page(true, 1)['items']);
        self::assertNotSame([], $GLOBALS['__rr']['sent']);
    }
}
