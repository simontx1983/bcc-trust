<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\REST\Envelope;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Every /bcc/v1 success answer reads a member's text back as typed, and nothing
 * else about the answer changes. The decoding itself is PlainTextFieldsTest's.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class EnvelopePlainTextTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/envelope-meta-stubs.php';
        $GLOBALS['__bcc_envelope_meta_throttle'] = ['allow' => true];
    }

    /** @param mixed $body */
    private static function wrap($body, int $status = 200, string $route = '/bcc/v1/members', string $method = 'GET'): \WP_REST_Response
    {
        $out = Envelope::wrap(new \WP_REST_Response($body, $status), new \WP_REST_Server(), new \WP_REST_Request($route, $method));
        self::assertInstanceOf(\WP_REST_Response::class, $out);

        return $out;
    }

    public function testAnEnvelopedAnswerReadsBackAsTyped(): void
    {
        $r = self::wrap([
            'data'  => ['items' => [['name' => 'Tom &amp; Jerry&#039;s &quot;Lab&quot;', 'bio' => 'A &amp; B &lt;3', 'handle' => 'member-2']]],
            '_meta' => ['version' => 'v1'],
        ]);

        $data = $r->get_data();
        self::assertIsArray($data);
        self::assertSame(
            ['name' => 'Tom & Jerry\'s "Lab"', 'bio' => 'A & B <3', 'handle' => 'member-2'],
            $data['data']['items'][0]
        );
        self::assertSame(['version' => 'v1'], $data['_meta']);
    }

    public function testAnUnenvelopedAnswerIsDecodedAndThenWrapped(): void
    {
        $r = self::wrap(['display_name' => 'Tom &amp; Jerry']);

        $data = $r->get_data();
        self::assertIsArray($data);
        self::assertSame(['display_name' => 'Tom & Jerry'], $data['data']);
    }

    public function testAnErrorIsNeverRewritten(): void
    {
        $r = self::wrap(
            ['error' => ['code' => 'bcc_invalid_request', 'message' => 'Name "A &amp; B" is taken', 'status' => 422, 'name' => 'A &amp; B'], '_meta' => ['version' => 'v1']],
            422
        );

        $data = $r->get_data();
        self::assertIsArray($data);
        self::assertSame('Name "A &amp; B" is taken', $data['error']['message']);
        self::assertSame('A &amp; B', $data['error']['name']);
    }

    public function testAnAnswerFromAnotherNamespaceIsNotTouched(): void
    {
        $r = self::wrap(['data' => ['name' => 'A &amp; B']], 200, '/wp/v2/users/1');

        self::assertSame(['data' => ['name' => 'A &amp; B']], $r->get_data());
    }

    public function testTheEtagIsOfWhatIsSent(): void
    {
        $in = new \WP_REST_Response(['data' => ['name' => 'A &amp; B'], '_meta' => ['version' => 'v1']], 200);
        $in->header('Cache-Control', 'public, max-age=60');

        $out = Envelope::wrap($in, new \WP_REST_Server(), new \WP_REST_Request('/bcc/v1/members', 'GET'));
        self::assertInstanceOf(\WP_REST_Response::class, $out);

        self::assertSame(
            '"' . md5((string) json_encode(['name' => 'A & B'])) . '"',
            $out->get_headers()['ETag'] ?? null,
            'the tag is of the text that is sent'
        );
    }
}
