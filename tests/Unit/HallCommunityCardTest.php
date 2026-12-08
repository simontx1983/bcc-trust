<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\CardViewService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A Hall's community card (topic Halls, F-597, step 2b), from the one
 * builder every producer uses (CardViewService::getCommunityCardFromGroupData):
 *
 *   - the stats row is Members · Posts (7d) · Validators, then Active and
 *     Access (Phillip, 11-25), with Validators on a CHAIN Hall only, and
 *     left out (never 0) when its count is unknown;
 *   - the dossier says the Hall's kind and its topic's label;
 *   - the card links to the Hall's canonical /communities page (F-594).
 *
 * Pure composition (no queries), so the service is built without its
 * constructor, as CommunityKickerCopyTest does.
 */
#[Group('unit')]
#[CoversClass(CardViewService::class)]
final class HallCommunityCardTest extends TestCase
{
    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function card(string $type, array $extra = []): array
    {
        $service = (new ReflectionClass(CardViewService::class))->newInstanceWithoutConstructor();

        return $service->getCommunityCardFromGroupData([...self::groupData($type), ...$extra], 0);
    }

    /**
     * @param array<string, mixed> $card
     * @return list<string>
     */
    private static function statKeys(array $card): array
    {
        return array_column($card['stats'], 'key');
    }

    /** ⭐ A chain Hall's stats: Members · Posts (7d) · Validators, then Active and Access. */
    public function testAChainHallShowsItsValidatorsRightAfterPosts(): void
    {
        $card = self::card('hall', ['hall_kind' => 'chain', 'validator_count' => 12]);

        self::assertSame(['members', 'posts_7d', 'validators', 'active', 'access'], self::statKeys($card));
        $validators = $card['stats'][2];
        self::assertSame(['key' => 'validators', 'label' => 'Validators', 'value' => '12', 'raw' => 12, 'format' => 'count'], $validators);
    }

    /** A chain with no validators is a real 0, shown. */
    public function testAChainWithNoValidatorsShowsZero(): void
    {
        $card = self::card('hall', ['hall_kind' => 'chain', 'validator_count' => 0]);

        self::assertSame('0', $card['stats'][2]['value'] ?? null);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function noValidatorsStat(): array
    {
        return [
            'the count could not be read' => [['hall_kind' => 'chain', 'validator_count' => null]],
            'no count given'              => [['hall_kind' => 'chain']],
            'a topic Hall'                => [['hall_kind' => 'topic', 'topic_label' => 'DeFi', 'validator_count' => 5]],
            'a Hall of unknown kind'      => [['hall_kind' => null, 'validator_count' => 5]],
        ];
    }

    /**
     * Never a guessed or borrowed number: the stat is left out.
     *
     * @param array<string, mixed> $extra
     */
    #[DataProvider('noValidatorsStat')]
    public function testTheValidatorsStatIsLeftOutWhenItIsNotAChainHallsKnownCount(array $extra): void
    {
        self::assertSame(['members', 'posts_7d', 'active', 'access'], self::statKeys(self::card('hall', $extra)));
    }

    /** Hall facts on another group type change nothing: no Validators stat, no Hall kind or topic. */
    public function testHallFactsOnAnotherTypeAreIgnored(): void
    {
        $card = self::card('nft', ['hall_kind' => 'chain', 'topic_label' => 'DeFi', 'validator_count' => 9]);

        self::assertNotContains('validators', self::statKeys($card));
        self::assertNull($card['community_dossier']['hall_kind']);
        self::assertNull($card['community_dossier']['topic_label']);
    }

    /** When the posts could not be read, Validators still follows Members. */
    public function testValidatorsFollowMembersWhenPostsAreUnknown(): void
    {
        $card = self::card('hall', ['hall_kind' => 'chain', 'validator_count' => 3, 'posts_last_7d' => null, 'active_members_7d' => null]);

        self::assertSame(['members', 'validators', 'access'], self::statKeys($card));
    }

    public function testTheDossierSaysTheHallsKindAndTopic(): void
    {
        $topic = self::card('hall', ['hall_kind' => 'topic', 'topic_label' => 'DeFi']);
        self::assertSame(['topic', 'DeFi'], [$topic['community_dossier']['hall_kind'], $topic['community_dossier']['topic_label']]);

        $chain = self::card('hall', ['hall_kind' => 'chain', 'topic_label' => 'stray']);
        self::assertSame(['chain', null], [$chain['community_dossier']['hall_kind'], $chain['community_dossier']['topic_label']], 'a topic label only on a topic Hall');
    }

    /** F-594: a Hall's card links to its canonical community page. */
    public function testAHallsCardLinksToItsCommunityPage(): void
    {
        self::assertSame('/communities/a-group', self::card('hall', ['hall_kind' => 'topic'])['links']['self']);
    }

    /** @return array<string, mixed> one group's data, in the shape a real caller passes */
    private static function groupData(string $type): array
    {
        return [
            'group_id'          => 12,
            'name'              => 'A Group',
            'slug'              => 'a-group',
            'type'              => $type,
            'privacy'           => 'public',
            'chain_tag'         => null,
            'description'       => null,
            'image_url'         => null,
            'verification'      => null,
            'collection_stats'  => null,
            'trust_min'         => 0,
            'member_count'      => 3,
            'posts_last_7d'     => 1,
            'active_members_7d' => 2,
            'viewer_is_member'  => false,
        ];
    }
}
