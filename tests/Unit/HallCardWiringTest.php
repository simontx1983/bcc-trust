<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Tests\Support\GateOrder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Topic Halls 2b (F-597): every producer of a Hall's community card feeds it
 * the same Hall facts (HallCardFacts), and GET /halls builds its cards the
 * way GET /groups does. Source-level, comments removed.
 * HallCommunityCardTest pins the card itself; HallCardFactsIntegrationTest
 * pins the facts on a real server.
 */
final class HallCardWiringTest extends TestCase
{
    /** @return array<string, array{string, string}> producer file, method */
    public static function producers(): array
    {
        return [
            'GET /groups (list)'        => ['app/Domain/Core/REST/GroupsDiscoveryEndpoint.php', 'getList'],
            'GET /groups/:slug (detail)' => ['app/Domain/Core/Services/GroupsService.php', 'getGroup'],
            'GET /halls'                => ['app/Domain/Core/Services/HallsService.php', 'hallCards'],
        ];
    }

    #[DataProvider('producers')]
    public function testEachProducerFeedsTheCardTheHallFacts(string $file, string $method): void
    {
        $body = GateOrder::body(GateOrder::code($file), $method);

        self::assertStringContainsString('HallCardFacts::forHalls(', $body);
        foreach (['hall_kind', 'topic_label', 'validator_count'] as $key) {
            self::assertMatchesRegularExpression("/'{$key}'\s+=>/", $body, "{$key} is passed to the card");
        }
        GateOrder::assertOrder($body, ['HallCardFacts::forHalls(', '->getCommunityCardFromGroupData('], 'the facts are read before the card is built');
    }

    /** The /halls card's join verdict: the viewer's RAW statuses, a failed read is `unavailable`, through listJoinFields. */
    public function testTheHallsCardUsesTheListJoinVerdict(): void
    {
        $body = GateOrder::body(GateOrder::code('app/Domain/Core/Services/HallsService.php'), 'hallCards');

        self::assertStringContainsString('PeepSoGroupRepository::findUserMembershipStatuses($viewerId, $groupIds)', $body);
        self::assertStringContainsString('$statuses === null ? false :', $body);
        self::assertStringContainsString('->listJoinFields($ctx, $viewerId, $rawStatus)', $body);
        self::assertStringContainsString("'posts_last_7d'     => \$activity[\$groupId]['posts_last_7d'] ?? null,", $body, 'uncast: null means the stat is left out');
    }

    /**
     * The /halls card's description is the same stripped, collapsed,
     * bounded snippet as the detail card's (GroupsService::getGroup), never
     * the raw post_content with its markup. The snippet's behaviour is
     * driven in GroupDescriptionSnippetTest.
     */
    public function testTheHallsCardDescriptionIsTheSharedSnippet(): void
    {
        $halls  = GateOrder::body(GateOrder::code('app/Domain/Core/Services/HallsService.php'), 'hallCards');
        $detail = GateOrder::body(GateOrder::code('app/Domain/Core/Services/GroupsService.php'), 'getGroup');

        self::assertStringContainsString("'description'       => GroupsService::truncateDescription((string) \$group->post_content),", $halls);
        self::assertStringNotContainsString("=> (string) \$group->post_content", $halls, 'never the raw content');
        self::assertStringContainsString('self::truncateDescription((string) $row->post_content)', $detail, 'the detail card uses the same helper');
    }

    public function testEveryHallsItemCarriesItsCard(): void
    {
        $body = GateOrder::body(GateOrder::code('app/Domain/Core/Services/HallsService.php'), 'getHalls');

        self::assertStringContainsString('$cards          = $this->hallCards($groupIds, $viewerId, $chainSlugs);', $body);
        self::assertStringContainsString("'card'              => \$cards[\$groupId] ?? null,", $body);
    }
}
