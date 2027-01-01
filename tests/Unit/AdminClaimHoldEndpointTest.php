<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\REST\AdminClaimHoldEndpoint;
use BCC\Trust\Core\Support\BearerAuth;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** The transport only: who gets in, what is refused before a service is asked, and how each answer reads. */
#[CoversClass(AdminClaimHoldEndpoint::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AdminClaimHoldEndpointTest extends TestCase
{
    private const STEP   = '0123456789abcdef0123456789abcdef';
    private const FIELDS = ['source' => 'https://project.example/news', 'named_address' => '', 'note' => 'A note.', 'owner_yes' => ''];

    private AdminClaimHoldEndpoint $endpoint;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/admin-claim-hold-stubs.php';
        require_once __DIR__ . '/../../app/Domain/Core/REST/AdminValidatorWriteEndpoint.php';
        require_once __DIR__ . '/../../app/Domain/Core/REST/AdminClaimHoldEndpoint.php';
        $GLOBALS['validator_write'] = [
            'actor' => 7, 'admin' => true, 'routes' => [], 'starts' => [], 'resends' => [], 'step' => null,
            'step_result' => ['ok' => true, 'step_up_id' => self::STEP, 'expires_in' => 600, 'resend_after' => 60],
        ];
        $GLOBALS['claim_hold'] = [
            'fails' => false, 'asked' => [], 'state' => ['page_id' => 10], 'all' => ['items' => []],
            'prepare' => ['ok' => true, 'plan' => ['digest' => 'digest-of-the-fields']], 'endable' => ['id' => 5],
            'set' => ['ok' => true, 'hold_id' => 5, 'mail_sent' => false], 'end' => ['ok' => true, 'mail_sent' => true],
        ];
        $this->endpoint = new AdminClaimHoldEndpoint();
    }

    private static function request(mixed $body = [], string $pageId = '10'): \WP_REST_Request
    {
        $request       = new \WP_REST_Request('POST');
        $request->json = $body;
        $request->url  = ['pageId' => $pageId];

        return $request;
    }

    private static function proof(): array
    {
        return ['step_up_id' => self::STEP, 'code' => '123456'];
    }

    /** @return array<string, mixed> */
    private function error(\WP_REST_Response $response, int $status, string $code): array
    {
        self::assertSame([$status, $code, 'no-store'], [$response->get_status(), $response->get_data()['error']['code'] ?? null, $response->get_headers()['Cache-Control'] ?? null]);

        return $response->get_data()['error']['data'];
    }

    public function testFiveRoutesForAdministratorsOnly(): void
    {
        AdminClaimHoldEndpoint::register();
        $routes = $GLOBALS['validator_write']['routes'];
        self::assertSame(['GET', 'GET', 'POST', 'POST', 'POST'], array_column($routes, 'methods'));
        foreach ($routes as $route) {
            self::assertSame([BearerAuth::class, 'requireAdmin'], $route['permission_callback']);
        }

        foreach (['index', 'show', 'start', 'set', 'end'] as $handler) {
            foreach ([[0, true, 401, 'bcc_unauthorized'], [7, false, 403, 'bcc_forbidden']] as [$actor, $admin, $status, $code]) {
                $GLOBALS['validator_write']['actor'] = $actor;
                $GLOBALS['validator_write']['admin'] = $admin;
                $this->error($handler === 'index' ? $this->endpoint->index() : $this->endpoint->$handler(self::request()), $status, $code);
            }
        }
        self::assertSame([], $GLOBALS['claim_hold']['asked']);
    }

    public function testReads(): void
    {
        self::assertSame(['items' => []], $this->endpoint->index()->get_data()['data']);
        $shown = $this->endpoint->show(self::request());
        self::assertSame([200, ['page_id' => 10], 'no-store'], [$shown->get_status(), $shown->get_data()['data'], $shown->get_headers()['Cache-Control']]);
        self::assertSame([['state', 10, 7]], $GLOBALS['claim_hold']['asked']);

        self::assertSame('pageId', $this->error($this->endpoint->show(self::request([], '010')), 422, 'bcc_invalid_request')['field']);
        $GLOBALS['claim_hold']['state'] = null;
        $this->error($this->endpoint->show(self::request()), 404, 'bcc_not_found');
    }

    public function testTheCodeIsBoundToExactlyWhatWasWritten(): void
    {
        $response = $this->endpoint->start(self::request(['action' => 'hold_claiming', 'current_password' => 'secret'] + self::FIELDS));
        self::assertSame(['step_up_id' => self::STEP, 'expires_in' => 600, 'resend_after' => 60], $response->get_data()['data']);

        $this->endpoint->start(self::request(['action' => 'end_claim_hold', 'current_password' => 'secret', 'hold_id' => 5, 'reason' => 'Moved.']));

        self::assertSame([['prepare', 7, 10, self::FIELDS], ['endable', 10, 5]], $GLOBALS['claim_hold']['asked']);
        self::assertSame([
            ['secret', null, 7, 'hold_claiming', 10, 0, 'digest-of-the-fields'],
            ['secret', null, 7, 'end_claim_hold', 10, 0, 'end:5:Moved.'],
        ], $GLOBALS['validator_write']['starts']);
    }

    /** No code is sent for something that would be refused afterwards. */
    public function testNoCodeForWhatWouldBeRefused(): void
    {
        $hold = ['action' => 'hold_claiming', 'current_password' => 'secret'] + self::FIELDS;
        self::assertSame('action', $this->error($this->endpoint->start(self::request(['action' => 'link_owner'] + $hold)), 422, 'bcc_invalid_request')['field']);
        self::assertSame('password', $this->error($this->endpoint->start(self::request(['current_password' => ''] + $hold)), 403, 'bcc_step_up_failed')['reason']);

        $GLOBALS['claim_hold']['prepare'] = ['ok' => false, 'reason' => 'not_this_validator', 'status' => 422, 'field' => 'named_address'];
        self::assertSame(['field' => 'named_address', 'reason' => 'not_this_validator'], $this->error($this->endpoint->start(self::request($hold)), 422, 'bcc_invalid_request'));
        foreach (['second_person_needed', 'already_on_hold', 'nothing_to_hold'] as $reason) {
            $GLOBALS['claim_hold']['prepare'] = ['ok' => false, 'reason' => $reason, 'status' => 409];
            self::assertSame(['reason' => $reason], $this->error($this->endpoint->start(self::request($hold)), 409, 'bcc_conflict'));
        }
        $GLOBALS['claim_hold']['prepare'] = ['ok' => false, 'reason' => 'not_a_validator_page', 'status' => 404];
        $this->error($this->endpoint->start(self::request($hold)), 404, 'bcc_not_found');

        $GLOBALS['claim_hold']['endable'] = null;
        self::assertSame(['reason' => 'hold_ended'], $this->error($this->endpoint->start(self::request(['action' => 'end_claim_hold', 'current_password' => 'secret', 'hold_id' => 5, 'reason' => 'Moved.'])), 409, 'bcc_conflict'));
        self::assertSame([], $GLOBALS['validator_write']['starts']);
    }

    public function testAMailThatCouldNotBeSentIsSaid(): void
    {
        $GLOBALS['validator_write']['step_result'] = ['ok' => false, 'error' => 'mail_unavailable', 'status' => 503];

        self::assertSame(['reason' => 'mail_unavailable'], $this->error($this->endpoint->start(self::request(['action' => 'hold_claiming', 'current_password' => 'secret'] + self::FIELDS)), 503, 'bcc_unavailable'));
    }

    public function testSetAndEndHandOverWhatWasWritten(): void
    {
        $set = $this->endpoint->set(self::request(self::proof() + ['source' => 'https://project.example/news', 'note' => 'A note.']));
        $end = $this->endpoint->end(self::request(self::proof() + ['hold_id' => 5, 'reason' => 'Moved.']));

        self::assertSame([[200, ['mail_sent' => false]], [200, ['mail_sent' => true]]], [[$set->get_status(), $set->get_data()['data']], [$end->get_status(), $end->get_data()['data']]]);
        self::assertSame([['set', 7, 10, self::FIELDS, self::STEP, '123456'], ['end', 7, 10, 5, 'Moved.', self::STEP, '123456']], $GLOBALS['claim_hold']['asked']);
    }

    public function testWritesNeedACodeAndPlainText(): void
    {
        foreach (['set' => self::FIELDS, 'end' => ['hold_id' => 5, 'reason' => 'Moved.']] as $handler => $body) {
            $this->error($this->endpoint->$handler(self::request($body)), 403, 'bcc_step_up_required');
            self::assertSame('mismatch', $this->error($this->endpoint->$handler(self::request(['step_up_id' => 'x', 'code' => '123456'] + $body)), 403, 'bcc_step_up_failed')['reason']);
            self::assertSame('code', $this->error($this->endpoint->$handler(self::request(['step_up_id' => self::STEP, 'code' => 123456] + $body)), 403, 'bcc_step_up_failed')['reason']);
            $this->error($this->endpoint->$handler(self::request(self::proof() + $body, '0')), 422, 'bcc_invalid_request');
            $this->error($this->endpoint->$handler(self::request('text')), 422, 'bcc_invalid_request');
        }
        foreach (array_keys(self::FIELDS) as $name) {
            self::assertSame($name, $this->error($this->endpoint->set(self::request([$name => ['a']] + self::proof() + self::FIELDS)), 422, 'bcc_invalid_request')['field']);
        }
        foreach ([['hold_id' => '5'], ['hold_id' => 0], ['reason' => 5], ['reason' => str_repeat('r', 1001)]] as $wrong) {
            self::assertSame(key($wrong), $this->error($this->endpoint->end(self::request($wrong + self::proof() + ['hold_id' => 5, 'reason' => 'Moved.'])), 422, 'bcc_invalid_request')['field']);
        }
        self::assertSame([], $GLOBALS['claim_hold']['asked']);
    }

    public function testRefusedWrites(): void
    {
        $GLOBALS['claim_hold']['set'] = ['ok' => false, 'reason' => 'second_person_needed', 'status' => 409];
        self::assertSame(['reason' => 'second_person_needed'], $this->error($this->endpoint->set(self::request(self::proof() + self::FIELDS)), 409, 'bcc_conflict'));
        $GLOBALS['claim_hold']['end'] = ['ok' => false, 'reason' => 'code_invalid', 'status' => 403];
        self::assertSame(['reason' => 'code'], $this->error($this->endpoint->end(self::request(self::proof() + ['hold_id' => 5, 'reason' => 'Moved.'])), 403, 'bcc_step_up_failed'));
    }

    public function testAFailureSaysTryAgainAndNothingElse(): void
    {
        $GLOBALS['claim_hold']['fails'] = true;
        $start = ['action' => 'hold_claiming', 'current_password' => 'secret'] + self::FIELDS;
        foreach ([
            $this->endpoint->index(), $this->endpoint->show(self::request()), $this->endpoint->start(self::request($start)),
            $this->endpoint->set(self::request(self::proof() + self::FIELDS)), $this->endpoint->end(self::request(self::proof() + ['hold_id' => 5, 'reason' => 'Moved.'])),
        ] as $response) {
            $this->error($response, 503, 'bcc_unavailable');
            self::assertStringNotContainsString('private detail', (string) json_encode($response->get_data()));
        }
    }
}
