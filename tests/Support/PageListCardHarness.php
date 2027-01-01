<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Support;

use BCC\Trust\Core\Services\Capability\CapabilityResolver;
use BCC\Trust\Core\Services\CardViewService;
use BCC\Trust\Core\Services\PageOwnerResolver;
use BCC\Trust\Core\ValueObjects\CapabilityDecision;
use ReflectionClass;
use ReflectionObject;

/**
 * Builds ONE entity card through the real list entry point,
 * `CardViewService::getPageCardForList()`, with the eleven-dependency
 * constructor skipped and a prefetch bundle supplied.
 *
 * ## Why a trait and not a copy
 *
 * A field can be perfectly resolved and never emitted - the defect
 * `CardCoverWiringTest` was written for, where `'cover_photo_url' => null`
 * survived all 28 CardViewService suites. Any suite asserting on an EMITTED
 * card field needs this harness, and a second hand-rolled copy would drift
 * from the builder's prefetch keys one suite at a time. Extracted when the
 * second such suite (`CardHandleProvenanceTest`) arrived; the body below is
 * `CardCoverWiringTest`'s, moved verbatim with the page id parameterised.
 *
 * ## What a user of this trait must do
 *
 * `require_once` `tests/Stubs/card-cover-wiring-stubs.php` in `setUp()` - it
 * declares WordPress and collaborator doubles under their real names, so it
 * cannot be loaded at file scope - and set `$GLOBALS['__bcc_ccw']`. The
 * stubs' `get_post_meta()` answers `_bcc_page_type` as `validator` and reads
 * everything else from `bcc_ccw_fixture()['meta'][$postId][$key]`, which is
 * how a test drives the page's meta.
 *
 * @see \BCC\Trust\Tests\Unit\CardCoverWiringTest
 * @see \BCC\Trust\Tests\Unit\CardHandleProvenanceTest
 */
trait PageListCardHarness
{

    /**
     * One page card, through the list entry point.
     *
     * ⭐ The PREFETCH BUNDLE is what makes this reachable: with one
     * supplied the builder skips `PageAccess::viewerMaySee()` — a list
     * caller's ids already came from a query that applied the privacy SQL
     * — and takes the read model from the map rather than the repository.
     * So this needs no `$wpdb` and no read-model double.
     *
     * @param list<object> $validatorRows the page's rows, as
     *        ValidatorRepository::findCardRowsByPageIds() answers them
     * @param array<string, mixed> $prefetch bundle keys this case answers itself
     * @return array<string, mixed>
     */
    protected function pageListCard(int $pageId, array $validatorRows = [], int $viewerId = 0, array $prefetch = []): array
    {
        $service = (new ReflectionClass(CardViewService::class))->newInstanceWithoutConstructor();

        // The same declared doubles the member path uses.
        $this->inject($service, 'attestationService', new \BCC\Trust\Core\Services\AttestationService());
        $this->inject(
            $service,
            'divergenceClassifier',
            (new ReflectionClass(\BCC\Trust\Core\Services\DivergenceStateClassifier::class))->newInstanceWithoutConstructor()
        );

        // Final, no constructor: built without one, like the classifier.
        $this->inject(
            $service,
            'newEntityVelocityCap',
            (new ReflectionClass(\BCC\Trust\Core\Services\NewEntityReputationVelocityCap::class))
                ->newInstanceWithoutConstructor()
        );

        if ($viewerId > 0) {
            require_once dirname(__DIR__) . '/Stubs/card-signed-in-viewer-stubs.php';

            // The card asks the real resolver who owns the page: whoever the
            // case made its author, and nobody when that is 0.
            require_once CoreSibling::require('src/Contracts/PageOwnerResolverInterface.php');
            $author = (int) get_post($pageId)->post_author;
            (new \ReflectionProperty(PageOwnerResolver::class, 'ownerCache'))->setValue(null, [$pageId => $author > 0 ? [$author] : []]);
        }

        // Only a signed-in viewer's card asks it (may this member review?).
        $this->inject($service, 'capabilityResolver', new class extends CapabilityResolver {
            public function can(int $userId, string $key, array $context = []): CapabilityDecision
            {
                return CapabilityDecision::allowed('feature_access');
            }
        });

        /** @var array<string, mixed>|null $card */
        $card = $service->getPageCardForList('validator', $pageId, $viewerId, $prefetch + [
            'read_models'                => [],
            'claimed_pages'              => [],
            'viewer_claims'              => [],
            'viewer_team_roles'          => [],
            'viewer_votes'               => [],
            'viewer_watches'             => [],
            // Populated for THIS page, because the prefetch branch falls
            // back to the endorsement service when the id is absent. The
            // shape is the service's own anonymous answer
            // (EndorsementService::getEndorseEligibility, viewerId <= 0).
            'endorse_eligibility'        => [
                $pageId => [
                    'allowed'     => false,
                    'unlock_hint' => 'Sign in to vouch.',
                    'reason_code' => 'auth_required',
                ],
            ],
            'viewer_attestations'        => [],
            'validator_rows'             => $validatorRows === [] ? [] : [$pageId => $validatorRows],
            'validator_logos'            => [],
            'operator_profiles'          => [],
            // ⭐ EVERY key the service reads, enumerated from the source
            // rather than discovered one error at a time. A key that is
            // PRESENT sends the builder down its prefetch branch, which is
            // what keeps the repositories (and their core DB and $wpdb
            // doubles) out of this harness entirely.
            'page_entities'              => [],
            'page_operators'             => [],
            'withheld_operators'         => [],
            'page_activations'           => [],
            'message_eligibility'        => [],
            'delegator_groups'           => [],
            'dispute_active_counts'      => [],
            'attestation_active_counts'  => [],
            'attestation_revoked_counts' => [],
            'caution_review_pages'       => [],
        ]);

        self::assertIsArray($card, 'the harness did not produce a page card at all');

        return $card;
    }

    protected function inject(object $service, string $property, object $double): void
    {
        $prop = (new ReflectionObject($service))->getProperty($property);
        $prop->setValue($service, $double);
    }
}
