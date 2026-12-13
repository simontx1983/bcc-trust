<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\AnnouncementWriteService;
use BCC\Trust\Onchain\Services\PagePowerContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Private authority composition; these controls execute no persistence. */
final class AnnouncementWriterAuthorityBoundaryTest extends TestCase
{
    #[DataProvider('invalidAuthorityInputs')]
    public function testPrivateActionsRefuseAmbiguousOrMissingAuthorityBeforeReadingOrWriting(string $method, array $arguments): void
    {
        // Deliberately uninitialized persistence: reaching a repository would
        // fail this test. Reflection exercises only the private composition
        // boundary; no REST caller can supply a PagePowerContext.
        $writer = (new \ReflectionClass(AnnouncementWriteService::class))->newInstanceWithoutConstructor();
        $result = (new \ReflectionMethod(AnnouncementWriteService::class, $method))->invokeArgs($writer, $arguments);
        self::assertFalse($result['ok']);
        self::assertSame('bcc_forbidden', $result['code']);
        self::assertSame(403, $result['status']);
        self::assertSame('not_claimer', $result['reason']);
    }

    public static function invalidAuthorityInputs(): iterable
    {
        $owner = ['decision' => 'operator', 'reason' => null, 'operator_user_id' => 602];
        $context = new PagePowerContext(602, 610, 602, 'operator', true, []);
        foreach (['both' => [$owner, $context], 'neither' => [null, null]] as $name => [$decision, $current]) {
            yield $name . ' create' => ['createAction', [610, $decision, 602, 'invalid', [], null, $current]];
            yield $name . ' edit' => ['editAction', [610, 710, $decision, 602, [], null, $current]];
            yield $name . ' publish' => ['publishAction', [610, 710, $decision, 602, null, $current]];
            yield $name . ' archive' => ['archiveAction', [610, 710, $decision, null, false, 602, $current]];
            yield $name . ' pin' => ['pinAction', [610, 710, $decision, 602, true, null, $current]];
        }
        yield 'different actual actor' => ['createAction', [610, null, 603, 'invalid', [], null, $context]];
        yield 'different actual page' => ['createAction', [611, null, 602, 'invalid', [], null, $context]];
        yield 'inconsistent owner context' => ['createAction', [610, null, 602, 'invalid', [], null,
            new PagePowerContext(602, 610, 603, 'operator', true, [])]];
    }

    #[DataProvider('memberMethods')]
    public function testMemberEntrypointsRequireTheActualActorAndExposeNoContextInput(string $method, int $actorPosition): void
    {
        $parameters = (new \ReflectionMethod(AnnouncementWriteService::class, $method))->getParameters();
        self::assertSame('actorId', $parameters[$actorPosition]->getName());
        self::assertFalse($parameters[$actorPosition]->isOptional());
        foreach ($parameters as $parameter) {
            self::assertNotSame('context', $parameter->getName());
            self::assertStringNotContainsString(PagePowerContext::class, (string) $parameter->getType());
        }
    }

    public static function memberMethods(): array
    {
        return [['createForMember', 1], ['editForMember', 2], ['publishForMember', 2], ['archiveForMember', 2], ['pinForMember', 2]];
    }
}
