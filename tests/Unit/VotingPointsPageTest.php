<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Admin\VotingPointsPage;
use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Support\VotingPointsSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Changing the number of points in wp-admin: who may, what is taken, and the audit line. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class VotingPointsPageTest extends TestCase
{
    private const NONCE = 'bcc_voting_points_save';

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/voting-points-stubs.php';
        require_once __DIR__ . '/../Stubs/voting-points-page-stubs.php';
        require_once __DIR__ . '/../Stubs/onchain-admin-action-stubs.php';

        \BccAdminTestState::reset();
        \BccAdminTestState::$validNonceAction = self::NONCE;
        AuditLogger::reset();
        $_SERVER['REQUEST_METHOD']         = 'POST';
        $_POST                             = [];
        $GLOBALS['__voting_points_options'] = [];
    }

    /** @return string the notice the page comes back with */
    private function save(mixed $minimum): string
    {
        $_POST = $minimum === null ? [] : ['minimum' => $minimum];
        try {
            VotingPointsPage::handleSave();
        } catch (\BccAdminRedirect $redirect) {
            self::assertSame('bcc-voting-points', $redirect->args['page']);
            return $redirect->args['bcc_voting_points'];
        }
    }

    public function testANewNumberAppliesAtOnceAndLeavesOneAuditLine(): void
    {
        self::assertSame(3.0, VotingPointsSettings::minimum());

        self::assertSame('saved', $this->save('4.5'));

        self::assertSame(4.5, VotingPointsSettings::minimum());
        self::assertSame(7, VotingPointsSettings::lastChange()['by'] ?? null);
        self::assertCount(1, AuditLogger::$rows);
        self::assertSame('admin_voting_points_minimum_saved', AuditLogger::$rows[0]['action']);
        self::assertSame(['before' => 3.0, 'after' => 4.5], AuditLogger::$rows[0]['meta']);

        self::assertSame('unchanged', $this->save('4.5'));
        self::assertCount(1, AuditLogger::$rows, 'no line when nothing changed');
    }

    /** @return array<string, array{mixed}> */
    public static function refused(): array
    {
        return ['zero' => ['0'], 'too high' => ['16'], 'text' => ['three'], 'two decimals' => ['3.55'], 'nothing' => [null], 'a list' => [['5']]];
    }

    #[DataProvider('refused')]
    public function testAnythingElseIsRefusedAndNotMovedIntoTheRange(mixed $value): void
    {
        self::assertSame('refused', $this->save($value));
        self::assertSame([], $GLOBALS['__voting_points_options']);
        self::assertSame([], AuditLogger::$rows);
    }

    public function testAFailedSaveSaysSoAndLeavesNoAuditLine(): void
    {
        $GLOBALS['__voting_points_save_fails'] = true;

        self::assertSame('failed', $this->save('5'));
        self::assertSame(3.0, VotingPointsSettings::minimum());
        self::assertSame([], AuditLogger::$rows);
    }

    /** @return array<string, array{string, int}> */
    public static function notAllowed(): array
    {
        return ['without manage_options' => ['capability', 403], 'with another nonce' => ['nonce', 403], 'by a link' => ['method', 405]];
    }

    #[DataProvider('notAllowed')]
    public function testNobodyElseChangesIt(string $missing, int $status): void
    {
        \BccAdminTestState::$can = $missing !== 'capability';
        if ($missing === 'nonce') {
            \BccAdminTestState::$validNonceAction = 'bcc_digest_save';
        }
        if ($missing === 'method') {
            $_SERVER['REQUEST_METHOD'] = 'GET';
        }

        try {
            $this->save('5');
            self::fail('the handler must stop');
        } catch (\BccAdminDie $stop) {
            self::assertSame($status, $stop->status);
        }
        self::assertSame([], $GLOBALS['__voting_points_options']);
        self::assertSame([], AuditLogger::$rows);
    }
}
