<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Repositories\PushSubscriptionRepository;
use BCC\Trust\Core\Services\NotificationDispatcher;
use BCC\Trust\Core\Services\PageOwnerResolver;
use BCC\Trust\Core\Services\PushDispatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * PeepSo keeps 200 bytes of a bell's text. Whatever name goes into a bell, its
 * whole sentence arrives: only the name gets shorter.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class BellKeepsItsSentenceTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/bell-sentence-stubs.php';
        (new \ReflectionProperty(PageOwnerResolver::class, 'ownerCache'))->setValue(null, [501 => [11]]);
        $GLOBALS['__bcc_rung'] = $GLOBALS['__bcc_refused'] = $GLOBALS['__bcc_told'] = [];
        $GLOBALS['__bcc_mna']  = ['meta' => [7 => ['bcc_handle' => 'author']], 'transients' => [], 'bells' => [], 'pushes' => [], 'logs' => []];
        foreach ([11, 12] as $id) {
            $GLOBALS['__bcc_mna']['meta'][$id] = array_fill_keys(
                ['bcc_notif_pref_push_master', 'bcc_notif_pref_push_event_review', 'bcc_notif_pref_push_event_hall_post', 'bcc_notif_pref_push_event_holder_community_live'],
                '1'
            );
        }
    }

    /** Stand for the page, group, collection or announcement, and for the person, in a sentence. */
    private const NAME   = '(the name)';
    private const PERSON = '(the person)';

    /** @return iterable<string, array{string, list<mixed>, list<string>}> every bell whose text holds a name: builder, arguments, the sentences it rings */
    public static function bells(): iterable
    {
        yield 'review of a page' => ['onReviewPublished', [7, 501, 1, ''], ['@author reviewed (the name).']];
        yield 'reply in the voice of a page' => ['onReviewReplyPublished', [7, 11, 501, 1, 0], ['(the name) replied to your review.']];
        yield 'hall post' => ['onPostInPrimaryHall', [7, 11, 500, 900, 300, 'author', self::NAME, 'the-hall'], ['@author posted in (the name).']];
        yield 'holders community live' => ['onHolderCommunityProvisioned', [300, 5, 1, '0xabc'], ["The (the name) holders community is live — you're on its waitlist and you qualify to join."]];
        yield 'delegator group removal' => ['onDelegatorGroupMemberRemoved', [11, 300], ["You're no longer in (the name). It requires a minimum delegation we couldn't confirm. You can rejoin once you meet it."]];
        yield 'join requested' => ['onGroupJoinRequested', [7, 300, [11]], ['@author asked to join (the name).']];
        yield 'join approved' => ['onGroupJoinApproved', [7, 11, 300], ["You're now a member of (the name)."]];
        yield 'group invite' => ['onGroupInvited', [7, 11, 300], ['@author invited you to join (the name).']];
        yield 'community owner appointed' => ['onCommunityOwnerAppointed', [11, 300], ['You are now the owner of (the name).']];
        yield 'team invite, member' => ['onValidatorTeamInvited', [501, 11, 7, 'member', 'administrator', 9], ['(the person) invited you to join the team of (the name) as an administrator.']];
        yield 'team invite, staff' => ['onValidatorTeamInvited', [501, 11, 7, 'staff', 'representative', 9], ['BCC staff invited you to join the team of (the name) as a representative.']];

        $noLonger = 'You are no longer the verified owner of (the name).';
        foreach ([
            'owner_linked'                  => ['(the person) linked an owner to (the name).', 'You are now the verified owner of (the name).'],
            'owner_revoked'                 => ['(the person) revoked the owner of (the name).', $noLonger],
            'owner_link_cancelled'          => ['(the person) cancelled the owner link on (the name).', $noLonger],
            'owner_superseded'              => ['A wallet proof replaced the staff-approved owner of (the name).', $noLonger],
            'owner_superseded_by_owner_key' => ["The validator's owner key replaced the node-key owner of (the name).", $noLonger],
        ] as $action => $sentences) {
            yield "validator, {$action}" => ['onValidatorRelationshipChanged', [$action, 501, 11, 7, 77], $sentences];
        }
        foreach ([
            'owner_key_changed'         => 'a different wallet now holds its owner key.',
            'validator_row_gone'        => 'the validator is no longer in our records.',
            'operator_address_mismatch' => "the owner's wallet no longer matches the validator's address.",
        ] as $reason => $end) {
            yield "chain re-check, {$reason}" => ['onValidatorRelationshipChanged', ['owner_revoked', 501, 11, null, 77, [], 'system', $reason], ["The chain re-check ended the verified owner of (the name): {$end}"]];
        }
        foreach ([
            'wallet_link_gone'   => "We couldn't confirm you still control the wallet behind your (the name) claim, so the verified badge was removed. Reconnect the wallet and claim again to restore it.",
            'no_longer_holder'   => "We couldn't confirm your linked wallets still hold (the name), so the holder badge was removed. Claim again once a linked wallet holds it.",
            'no_longer_owner'    => 'A different wallet now owns the (the name) contract, so the creator badge was removed. Claim again from the wallet that owns it.',
            'owner_key_changed'  => 'A different wallet now holds the owner key of (the name), so the verified badge was removed. Claim again from the wallet that holds it.',
            'validator_row_gone' => "We can no longer find the validator behind your (the name) claim, so the verified badge was removed. If it's still running, claim it again to restore the badge.",
        ] as $reason => $sentence) {
            yield "badge removed, {$reason}" => ['onClaimBadgeRemoved', [11, 5, self::NAME, $reason], [$sentence]];
        }
        yield 'announcement hidden' => ['onAnnouncementModerated', [501, true], ['A moderator hid your announcement "(the name)" because it breaks a site rule. It is no longer visible to others.']];
        yield 'announcement restored' => ['onAnnouncementModerated', [501, false], ['Your announcement "(the name)" was reviewed and restored.']];
    }

    /**
     * @param list<mixed>  $arguments
     * @param list<string> $sentences
     */
    #[DataProvider('bells')]
    public function testEveryBellKeepsItsWholeSentenceInEveryScript(string $builder, array $arguments, array $sentences): void
    {
        foreach (['a', 'é', '🚀', '验', 'ก'] as $letter) {
            foreach (['', 'a', 'ab', 'abc'] as $lead) {
                foreach ([80, 200] as $letters) {
                    $name  = $lead . str_repeat($letter, $letters - strlen($lead));
                    $texts = $this->ring($builder, $arguments, $name, $name);

                    self::assertSame([], $GLOBALS['__bcc_refused'], 'a bell the database refused');
                    self::assertCount(count($sentences), $texts);
                    foreach ($sentences as $i => $sentence) {
                        $this->assertWholeSentence($sentence, $texts[$i], $name);
                    }
                }
            }
        }
    }

    /**
     * @param list<mixed>  $arguments
     * @param list<string> $sentences
     */
    #[DataProvider('bells')]
    public function testANameThatFitsIsNotChanged(string $builder, array $arguments, array $sentences): void
    {
        foreach (['Iqlusion', 'Rock & Roll 100%s', 'Café 验证 🚀', str_repeat('n', 45)] as $name) {
            foreach (['Ana', str_repeat('p', 80)] as $person) {
                $expected = array_map(static fn (string $s): string => str_replace([self::NAME, self::PERSON], [$name, $person], $s), $sentences);

                self::assertSame($expected, $this->ring($builder, $arguments, $name, $person));
            }
        }
    }

    /** A bell that never had a limit of its own for the name still has none: only the 200 bytes count. */
    public function testANameIsShortenedFromTheFirstByteTooMany(): void
    {
        $hall = [7, 11, 500, 900, 300, 'author', self::NAME, 'the-hall']; // 19 bytes of sentence

        self::assertSame(['@author posted in ' . str_repeat('n', 181) . '.'], $this->ring('onPostInPrimaryHall', $hall, str_repeat('n', 181), ''));
        self::assertSame(['@author posted in ' . str_repeat('n', 178) . '….'], $this->ring('onPostInPrimaryHall', $hall, str_repeat('n', 182), ''));
    }

    /** @return iterable<string, array{string, string, string, string}> person, page, person shown, page shown (146 bytes for both) */
    public static function twoNames(): iterable
    {
        $long = str_repeat('验', 80);

        yield 'both long: half each' => [$long, $long, str_repeat('验', 23) . '…', str_repeat('验', 23) . '…'];
        yield 'a short person leaves the room to the page' => ['Ana', $long, 'Ana', str_repeat('验', 46) . '…'];
        yield 'a short page leaves the room to the person' => [$long, 'Iqlusion', str_repeat('验', 45) . '…', 'Iqlusion'];
    }

    #[DataProvider('twoNames')]
    public function testTwoNamesShareTheRoom(string $person, string $page, string $personShown, string $pageShown): void
    {
        self::assertSame(
            ["{$personShown} invited you to join the team of {$pageShown} as an administrator."],
            $this->ring('onValidatorTeamInvited', [501, 11, 7, 'member', 'administrator', 9], $page, $person)
        );
    }

    /** The push has no 200-byte limit, so its name stays whole. */
    public function testThePushKeepsTheWholeName(): void
    {
        $name = str_repeat('验', 80);
        foreach ([
            'review'                => ['onReviewPublished', [7, 501, 1, ''], 'page_name'],
            'hall_post'             => ['onPostInPrimaryHall', [7, 11, 500, 900, 300, 'author', self::NAME, 'the-hall'], 'hall_name'],
            'holder_community_live' => ['onHolderCommunityProvisioned', [300, 5, 1, '0xabc'], 'collection_name'],
        ] as $event => [$builder, $arguments, $field]) {
            $this->ring($builder, $arguments, $name, '');

            self::assertSame($name, $GLOBALS['__bcc_mna']['transients']["bcc_push_q_11_{$event}"]['value']['first_payload'][$field] ?? null, $event);
        }
    }

    /** Marked as told: a bell that was written, and one the member switched off or blocked. A failed one stays open. */
    public function testAWaitlistedMemberIsToldOnlyWhenNoBellIsOwedAnyMore(): void
    {
        $GLOBALS['__bcc_waitlist'] = [11, 12, 13, 14, 15];
        $GLOBALS['__bcc_broken']   = [12];
        $GLOBALS['__bcc_blocked']  = [14];
        $GLOBALS['__bcc_mna']['meta'][13]['peepso_notifications'] = [['bcc_holder_community_live_notification']];
        $GLOBALS['__bcc_mna']['meta'][15]['bcc_notif_pref_bell_bcc_holder_community_live'] = '0';
        $GLOBALS['__bcc_title'] = 'Bad Kids';

        self::dispatcher()->onHolderCommunityProvisioned(300, 5, 1, '0xabc');

        self::assertSame([[1, '0xabc', [11, 13, 14, 15]]], $GLOBALS['__bcc_told']);
        self::assertCount(1, $GLOBALS['__bcc_rung'], 'written for 11 only');
        self::assertArrayHasKey('bcc_push_q_12_holder_community_live', $GLOBALS['__bcc_mna']['transients'], 'the push goes out whether or not the bell was written');
    }

    public function testNobodyIsMarkedWhenEveryBellFails(): void
    {
        $GLOBALS['__bcc_waitlist'] = $GLOBALS['__bcc_broken'] = [11, 12];
        $GLOBALS['__bcc_title']    = 'Bad Kids';

        self::dispatcher()->onHolderCommunityProvisioned(300, 5, 1, '0xabc');

        self::assertSame([], $GLOBALS['__bcc_told']);
    }

    /**
     * @param  list<mixed>  $arguments
     * @return list<string> the messages stored
     */
    private function ring(string $builder, array $arguments, string $name, string $person): array
    {
        $GLOBALS['__bcc_title'] = $name;
        $GLOBALS['__bcc_name']  = $person;
        $GLOBALS['__bcc_rung']  = $GLOBALS['__bcc_mna']['transients'] = [];

        self::dispatcher()->$builder(...array_replace($arguments, array_fill_keys(array_keys($arguments, self::NAME, true), $name)));

        return $GLOBALS['__bcc_rung'];
    }

    /** Every word of $sentence is in $text, and a name is only as short as it has to be. */
    private function assertWholeSentence(string $sentence, string $text, string $name): void
    {
        $pattern = str_replace([preg_quote(self::NAME, '/'), preg_quote(self::PERSON, '/')], '(.+)', preg_quote($sentence, '/'));
        self::assertLessThanOrEqual(200, strlen($text), $text);
        self::assertSame(1, preg_match('/^' . $pattern . '$/u', $text, $shown), $text);

        foreach (array_slice($shown, 1) as $part) {
            $kept = str_ends_with($part, '…') ? substr($part, 0, -strlen('…')) : $part;
            self::assertStringStartsWith($kept, $name, $text);
            self::assertTrue($part !== $kept || $part === $name || mb_strlen($part) === 80, "shortened without a sign: {$text}");
            self::assertTrue(mb_strwidth($part) >= 78 || strlen($text) >= 200 - 3 * (count($shown) - 1), "shorter than it has to be: {$text}");
        }
    }

    private static function dispatcher(): NotificationDispatcher
    {
        $bare = static fn (string $class): object => (new \ReflectionClass($class))->newInstanceWithoutConstructor();

        return new NotificationDispatcher(
            $bare(PageOwnerResolver::class),
            new PushDispatcher($bare(PushSubscriptionRepository::class)),
            $bare(CommentRepository::class),
            static fn (int $actId, int $viewerId): bool => true
        );
    }
}
