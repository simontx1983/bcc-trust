<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\AnnouncementWriteService;
use BCC\Trust\Core\Support\PlainTextFields;
use BCC\Trust\Onchain\Services\ValidatorPageOperatorAuthority as Authority;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * An announcement's title, summary and body are stored so that the text its
 * author typed can be read back, in the one stored form articles have
 * ({@see PlainTextFields}). Written through the real create() and edit().
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AnnouncementTextAsTypedTest extends TestCase
{
    private const PAGE  = 500;
    private const ACTOR = 42;
    private const NOW   = '2026-12-24 12:00:00';

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/announcement-text-as-typed-stubs.php';
        require_once __DIR__ . '/../Stubs/peepso-add-post-guard-real.php';
        $GLOBALS['__bcc_rows'] = [];
        $GLOBALS['__bcc_meta'] = [];
        $GLOBALS['wpdb']       = new \AnnouncementTextWpdb();
    }

    /** @return iterable<string, array{string}> the texts articles are tested with */
    public static function texts(): iterable
    {
        require_once __DIR__ . '/ArticleTextAsTypedTest.php';

        return ArticleTextAsTypedTest::texts();
    }

    /** @return iterable<string, array{string}> */
    public static function percentSigns(): iterable
    {
        require_once __DIR__ . '/ArticleTextAsTypedTest.php';

        return ArticleTextAsTypedTest::titlesWithAPercentSign();
    }

    #[DataProvider('texts')]
    public function testTheTextCanBeReadBackAsTypedAndASecondSaveChangesNothing(string $typed): void
    {
        $id    = $this->create($typed);
        $asSet = ['title' => self::oneLine($typed), 'summary' => self::oneLine($typed), 'body' => $typed];
        self::assertSame($asSet, self::read($id), 'after creating');
        $first = self::stored($id);

        self::assertOk($this->edit($id, self::read($id)));
        self::assertSame($first, self::stored($id), 'opened and saved again');

        self::assertOk($this->edit($id, array_map(static fn (string $text): string => $text . ' More.', self::read($id))));
        self::assertSame(array_map(static fn (string $text): string => $text . ' More.', $asSet), self::read($id), 'after an edit');
    }

    /** Nothing in the database can be read as a tag, also not by a reader that decodes once. */
    #[DataProvider('texts')]
    public function testWhatIsStoredHoldsNoTagAlsoAfterOneDecode(string $typed): void
    {
        $id = $this->create($typed);
        self::assertStoredHoldsNoTag($id);

        self::assertOk($this->edit($id, ['title' => $typed . '!', 'summary' => $typed . '!', 'body' => $typed . '!']));
        self::assertStoredHoldsNoTag($id);
    }

    #[DataProvider('percentSigns')]
    public function testTheTitleAndTheSummaryKeepTheirPercentSigns(string $typed): void
    {
        $id = $this->create($typed);
        self::assertSame(['title' => $typed, 'summary' => $typed, 'body' => $typed], self::read($id));

        self::assertOk($this->edit($id, ['title' => $typed . '!', 'summary' => $typed . '!']));
        self::assertSame(['title' => $typed . '!', 'summary' => $typed . '!', 'body' => $typed], self::read($id));
    }

    /** Publishing a draft saves the row again, and WordPress cleans it again. */
    #[DataProvider('texts')]
    public function testALaterSaveByWordPressLeavesTheTextAlone(string $typed): void
    {
        $id     = $this->create($typed);
        $stored = self::stored($id);

        wp_update_post(wp_slash(['ID' => $id] + self::columns($id)));

        self::assertSame($stored, self::stored($id));
    }

    /** @return iterable<string, array{string, int}> */
    public static function limits(): iterable
    {
        yield 'title' => ['title', AnnouncementWriteService::MAX_TITLE_LEN];
        yield 'summary' => ['summary', AnnouncementWriteService::MAX_SUMMARY_LEN];
        yield 'body' => ['body', AnnouncementWriteService::MAX_BODY_LEN];
    }

    /** The limit counts what was typed, not the longer form that is stored. */
    #[DataProvider('limits')]
    public function testTheLimitCountsWhatWasTyped(string $field, int $max): void
    {
        $full = str_repeat('<', $max - 1) . 'é';
        $id   = $this->create('x');
        self::assertOk($this->edit($id, [$field => $full]));
        self::assertSame($full, self::read($id)[$field]);
        self::assertOk($this->make([$field => $full]));

        foreach ([$this->edit($id, [$field => $full . '<']), $this->make([$field => $full . '<'])] as $refused) {
            self::assertFalse($refused['ok'] ?? true);
            self::assertSame(400, $refused['status'] ?? null);
            self::assertStringContainsString((string) $max, (string) ($refused['message'] ?? ''));
        }
    }

    public function testATitleAndASummaryOfSpacesAreStillRefused(): void
    {
        self::assertSame(400, $this->make(['title' => " \n\t "])['status'] ?? null);
        self::assertSame(
            AnnouncementWriteService::REASON_SUMMARY_REQUIRED,
            $this->make(['summary' => " \n\t "])['reason'] ?? null
        );
        self::assertSame([], $GLOBALS['__bcc_rows'], 'nothing was written');
    }

    /** An edit writes the fields it was sent, so one saved before keeps the rest as it stands. */
    public function testAnEditOfOneFieldSendsOnlyThatField(): void
    {
        $before = ['title' => 'Fees Q&amp;A', 'summary' => 'Saved before', 'body' => 'AT&amp;T &lt; 5'];
        $id     = $this->create('x');
        $row    = $GLOBALS['__bcc_rows'][$id];
        [$row->post_title, $row->post_excerpt, $row->post_content] = array_values($before);

        self::assertOk($this->edit($id, ['summary' => 'Now < before']));

        self::assertSame(array_replace($before, ['summary' => 'Now &amp;lt; before']), self::stored($id));
    }

    /** @return array{title: string, summary: string, body: string} */
    private static function stored(int $id): array
    {
        $row = $GLOBALS['__bcc_rows'][$id];

        return ['title' => $row->post_title, 'summary' => $row->post_excerpt, 'body' => $row->post_content];
    }

    /** @return array<string, string> */
    private static function columns(int $id): array
    {
        $stored = self::stored($id);

        return ['post_title' => $stored['title'], 'post_excerpt' => $stored['summary'], 'post_content' => $stored['body']];
    }

    /** @return array<string, string> */
    private static function read(int $id): array
    {
        return array_map(PlainTextFields::textFromStored(...), self::stored($id));
    }

    /** A title and a summary are one line. */
    private static function oneLine(string $typed): string
    {
        return trim((string) preg_replace('/[\r\n\t ]+/', ' ', $typed));
    }

    private static function assertStoredHoldsNoTag(int $id): void
    {
        foreach (self::stored($id) as $field => $stored) {
            self::assertDoesNotMatchRegularExpression('/[<>]/', $stored, $field);
            self::assertDoesNotMatchRegularExpression('/[<>]/', html_entity_decode($stored, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $field);
        }
    }

    /** @param array<string, mixed> $result */
    private static function assertOk(array $result): void
    {
        self::assertTrue($result['ok'] ?? false, json_encode($result) ?: '');
    }

    private function create(string $typed): int
    {
        $made = $this->make(['title' => $typed, 'summary' => $typed, 'body' => $typed]);
        self::assertOk($made);

        return (int) $made['id'];
    }

    /**
     * @param array<string, string> $input
     * @return array<string, mixed>
     */
    private function make(array $input): array
    {
        return (new AnnouncementWriteService())->create(
            self::PAGE,
            self::operator(),
            self::ACTOR,
            'draft',
            $input + ['title' => 'Title', 'summary' => 'Summary', 'body' => 'Body'],
            self::NOW
        );
    }

    /**
     * @param array<string, string> $input
     * @return array<string, mixed>
     */
    private function edit(int $id, array $input): array
    {
        return (new AnnouncementWriteService())->edit(self::PAGE, $id, self::operator(), $input, self::NOW);
    }

    /** @return array{decision: string, reason: string|null, operator_user_id: int|null} */
    private static function operator(): array
    {
        return ['decision' => Authority::DECISION_OPERATOR, 'reason' => null, 'operator_user_id' => self::ACTOR];
    }
}
