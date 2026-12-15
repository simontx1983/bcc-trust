<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Support\ValidatorContentAttribution;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorContentAttributionRepository as Repository;
use BCC\Trust\Onchain\Services\PagePowerContext;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Actual stored-body and metadata SQL; disposable CI databases only. */
#[Group('integration')]
#[Group('mariadb')]
final class ValidatorContentAttributionIntegrationTest extends TestCase
{
    private const POST = 1303101;

    protected function setUp(): void
    {
        global $wpdb;
        $this->purge();
        self::assertNotFalse($wpdb->insert($wpdb->posts, [
            'ID' => self::POST, 'post_author' => 1303201, 'post_type' => 'peepso-post',
            'post_status' => 'publish', 'post_content' => "Saved 'body' https://example.test/initial",
        ]));
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $this->purge();
    }

    public function testTheRealStoredBodyStampAndRestampKeepTheOriginalAttribution(): void
    {
        global $wpdb;
        $initial = new PagePowerContext(1303201, 1303301, 1303202, 'representative', true, []);
        Repository::store(self::POST, $initial);
        $before = Repository::forPosts([self::POST])[self::POST];
        self::assertSame(hash('sha256', "Saved 'body' https://example.test/initial"), $before['body_hash']);
        $body = "Normalized 'body' https://example.test/edited";
        self::assertNotFalse($wpdb->update($wpdb->posts, ['post_content' => $body], ['ID' => self::POST]));
        $current = new PagePowerContext(1303201, 1303301, 1303202, 'administrator', true, ['administrator' => ['links_unrestricted' => true]]);
        Repository::restampBody(self::POST, $current);
        $after = Repository::forPosts([self::POST])[self::POST];
        self::assertSame('representative', $after['role']);
        foreach (['actor_user_id', 'page_id', 'owner_user_id', 'role'] as $key) {
            self::assertSame($before[$key], $after[$key]);
        }
        self::assertFalse(ValidatorContentAttribution::bodyLinks($body, $after, $current)[0]['interstitial']);
        self::assertTrue(ValidatorContentAttribution::bodyLinks($body . ' changed', $after, $current)[0]['interstitial']);
    }

    public function testASilentBodyReadFailureCannotStampAPreviousResult(): void
    {
        global $wpdb;
        $wpdb->get_results($wpdb->prepare('SELECT ID, post_author, post_content FROM ' . $wpdb->posts . ' WHERE ID = %d', self::POST));
        $wpdb->failSilentlyMatching = '/SELECT ID, post_author, post_content/';
        try {
            Repository::store(self::POST, new PagePowerContext(1303201, 1303301, 1303202, 'representative', true, []));
            self::fail('A failed body read cannot produce an authorization stamp.');
        } catch (RepositoryReadFailure) {
            self::assertSame(1, $wpdb->silentFailures);
        }
        $wpdb->clearFaultInjection();
        self::assertNull(Repository::forPosts([self::POST])[self::POST]);
    }

    private function purge(): void
    {
        global $wpdb;
        $wpdb->delete($wpdb->postmeta, ['post_id' => self::POST]);
        $wpdb->delete($wpdb->posts, ['ID' => self::POST]);
    }
}
