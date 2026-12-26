<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Admin;

use BCC\Core\DB\AdvisoryLock;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\CollectionRepository;
use BCC\Trust\Onchain\Repositories\GatedGroupRepository;
use BCC\Trust\Onchain\Services\ManualCollectionIntakeService;
use BCC\Trust\Onchain\Services\NftDiscoveryControlPlaneSnapshot;
use BCC\Trust\Onchain\Services\ReviewedCollectionService;
use BCC\Trust\Onchain\Support\CollectionListRun;
use BCC\Trust\Onchain\Support\OnchainCircuitBreaker;
use BCC\Trust\Onchain\ValueObjects\CollectionMetadataRules;
use BCC\Trust\Onchain\ValueObjects\ContractValidationVerdict;
use BCC\Trust\Onchain\ValueObjects\ProvisioningState;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * NFT Discovery: several collections from one pasted list.
 *
 * ── STILL ONE CONTRACT PER FORM POST ────────────────────────────────────
 * The list is saved, and then every line is its own admin-post request: one
 * lookup through {@see ManualCollectionIntakeService::add()}, or one community
 * through {@see ReviewedCollectionService::createCommunity()}, the same two
 * steps the single box uses. Nothing runs without the page: close it and the
 * list stops after the line in progress.
 *
 * ── EVERY ROUTE ─────────────────────────────────────────────────────────
 * Administrator, POST, and a nonce bound to the route and what it acts on: the
 * list, and for a step the line. The list is read from the signed-in
 * administrator's own entry, so another administrator's list can't be named.
 * A lock per administrator keeps two tabs from working on one list together.
 *
 * @phpstan-import-type ListLine from CollectionListRun
 */
final class NftCollectionListIntake
{
    public const ACTION_START   = 'bcc_nftd_list_start';
    public const ACTION_STEP    = 'bcc_nftd_list_step';
    public const ACTION_CONFIRM = 'bcc_nftd_list_confirm';
    public const ACTION_DISCARD = 'bcc_nftd_list_discard';

    /** @var list<string> the only keys this destination may carry */
    public const REDIRECT_KEYS = ['page', 'family', 'bcc_nftlist'];

    public const NEXT        = 'next';
    public const IDLE        = 'idle';
    public const EMPTY_LIST  = 'empty';
    public const TOO_MANY    = 'too_many';
    public const UNFINISHED  = 'unfinished';
    public const GONE        = 'gone';
    public const BUSY        = 'busy';
    public const NOT_SAVED   = 'not_saved';
    public const NONE_TICKED = 'none_ticked';

    public static function register_actions(): void
    {
        add_action('admin_post_' . self::ACTION_START,   [self::class, 'handle_start']);
        add_action('admin_post_' . self::ACTION_STEP,    [self::class, 'handle_step']);
        add_action('admin_post_' . self::ACTION_CONFIRM, [self::class, 'handle_confirm']);
        add_action('admin_post_' . self::ACTION_DISCARD, [self::class, 'handle_discard']);
    }

    /** Read the pasted text and save the list. No outside call. */
    public static function handle_start(): void
    {
        self::requireAdministratorPost();
        AdminActionSupport::requireNonce(self::ACTION_START);

        $raw = $_POST['bcc_nftd_list'] ?? null;
        $raw = is_string($raw) ? sanitize_textarea_field(wp_unslash($raw)) : '';

        self::locked(static function (int $userId) use ($raw): string {
            $current = CollectionListRun::load($userId);
            if ($current !== null && !$current->isSettled()) {
                return self::UNFINISHED;
            }

            $chains = ChainRepository::getAll();
            if ($chains === []) {
                // An empty answer here is a failed read: every line would read
                // "we don't know this chain".
                return self::NOT_SAVED;
            }

            $usable = array_values(array_map(
                static fn (object $chain): int => (int) $chain->id,
                array_filter($chains, [NftDiscoveryPage::class, 'takesCollections'])
            ));
            $lines = CollectionListRun::parse($raw, $chains, $usable);
            if ($lines === null) {
                return self::TOO_MANY;
            }
            if ($lines === []) {
                return self::EMPTY_LIST;
            }

            $run = CollectionListRun::start($userId, $lines);

            return $run === null ? self::NOT_SAVED : self::after($run);
        });
    }

    /** Work on exactly one line. */
    public static function handle_step(): void
    {
        self::requireAdministratorPost();
        $listId = self::requireListIdShape();
        $rawLine = $_POST['line'] ?? null;
        if (!is_string($rawLine) || preg_match('/^(?:0|[1-9][0-9]?)\z/', $rawLine) !== 1) {
            wp_die('A line is required.', '', ['response' => 400]);
        }
        $index = (int) $rawLine;
        AdminActionSupport::requireNonce(self::stepNonce($listId, $index));

        self::locked(static function (int $userId) use ($listId, $index): string {
            $run = self::ownList($userId, $listId);
            if ($run === null || $run->line($index) === null) {
                return self::GONE;
            }

            $before = $run->lines()[$index]['state'];
            $run->recover();
            $state = $run->lines()[$index]['state'];

            if ($before === CollectionListRun::WAITING && $state === CollectionListRun::NOT_CHECKED) {
                // The line before it never came back, and that stopped its chain.
                $saved = $run->save();
            } elseif ($state === CollectionListRun::WAITING || in_array($state, CollectionListRun::RETRY_LOOKUP, true)) {
                $saved = self::lookUp($run, $index, $userId);
            } elseif ($state === CollectionListRun::CHOSEN || in_array($state, CollectionListRun::RETRY_CREATE, true)) {
                $saved = self::create($run, $index, $userId);
            } else {
                // Pressed twice, or already done in another tab.
                $saved = $run->save();
            }

            return $saved ? self::after($run) : self::NOT_SAVED;
        });
    }

    /** Record which lines the administrator ticked. Creates nothing. */
    public static function handle_confirm(): void
    {
        self::requireAdministratorPost();
        $listId = self::requireListIdShape();
        AdminActionSupport::requireNonce(self::confirmNonce($listId));

        $ticked = is_array($_POST['lines'] ?? null) ? $_POST['lines'] : [];
        $names  = is_array($_POST['names'] ?? null) ? $_POST['names'] : [];

        self::locked(static function (int $userId) use ($listId, $ticked, $names): string {
            $run = self::ownList($userId, $listId);
            if ($run === null) {
                return self::GONE;
            }

            $chosen = 0;
            foreach ($run->lines() as $index => $line) {
                $changes = [
                    'picked' => false,
                    'left'   => in_array($line['state'], [CollectionListRun::READY, CollectionListRun::NEEDS_NAME], true),
                ];

                if (isset($ticked[$index]) && $ticked[$index] === $run->mark($index)) {
                    $rawName = $names[$index] ?? null;
                    $typed   = $line['state'] === CollectionListRun::NEEDS_NAME
                        ? CollectionMetadataRules::sanitizeName(is_string($rawName) ? wp_unslash($rawName) : null)
                        : null;

                    if ($line['state'] === CollectionListRun::READY || $typed !== null) {
                        $changes = ['picked' => true, 'left' => false, 'state' => CollectionListRun::CHOSEN, 'typed' => $typed ?? ''];
                        $chosen++;
                    }
                }
                $run->change($index, $changes);
            }

            if (!$run->save()) {
                return self::NOT_SAVED;
            }

            return $chosen === 0 ? self::NONE_TICKED : self::after($run);
        });
    }

    /** Forget the list. The collections it looked up stay as they are. */
    public static function handle_discard(): void
    {
        self::requireAdministratorPost();
        $listId = self::requireListIdShape();
        AdminActionSupport::requireNonce(self::discardNonce($listId));

        self::locked(static function (int $userId) use ($listId): string {
            if (self::ownList($userId, $listId) !== null) {
                CollectionListRun::discard($userId);
            }

            return self::IDLE;
        });
    }

    public static function stepNonce(string $listId, int $index): string
    {
        return self::ACTION_STEP . '_' . $listId . '_' . $index;
    }

    public static function confirmNonce(string $listId): string
    {
        return self::ACTION_CONFIRM . '_' . $listId;
    }

    public static function discardNonce(string $listId): string
    {
        return self::ACTION_DISCARD . '_' . $listId;
    }

    /** Look one line up, through the same service as the single box. */
    private static function lookUp(CollectionListRun $run, int $index, int $userId): bool
    {
        // Marked before the call: if the request never comes back, the line
        // says so instead of silently asking again.
        $run->change($index, ['state' => CollectionListRun::ASKING]);
        if (!$run->save()) {
            return false;
        }
        $line = $run->lines()[$index];

        try {
            $result = (new ManualCollectionIntakeService())->add(
                $line['family'],
                $line['chain'],
                $line['contract'],
                $userId
            );
            $collectionId = (int) ($result['collection_id'] ?? $result['duplicate_of'] ?? 0);

            if ($collectionId > 0) {
                $changes = self::describe($run, $index, $collectionId);
                $run->answered($line['chain']);
            } else {
                $changes = ['state' => self::refused($run, $line, $result)];
            }
        } catch (\Throwable $e) {
            AdminActionSupport::failure($e, 'admin_nftd_list_line_failed', 'chain', $line['chain']);
            $changes = ['state' => CollectionListRun::SAVE_FAILED];
        }

        $run->change($index, $changes);

        return $run->save();
    }

    /**
     * What a line shows once its collection is stored.
     *
     * @return array<string, mixed>
     */
    private static function describe(CollectionListRun $run, int $index, int $collectionId): array
    {
        $line = $run->lines()[$index];
        $seen = (new ReviewedCollectionService())->snapshot($collectionId, $line['family']);
        $read = CollectionRepository::readProvisioningRow($collectionId);
        if ($seen === null || $read['row'] === null) {
            return ['state' => CollectionListRun::SAVE_FAILED];
        }

        $changes = ['seen' => $seen, 'same' => false, 'typed' => '', 'picked' => false];
        if ((int) $read['row']->is_hidden === 1) {
            // Creating would mark it verified first and then be refused.
            return ['state' => CollectionListRun::HIDDEN] + $changes;
        }
        if ((string) $read['row']->provisioning_state === ProvisioningState::PROVISIONED
            || GatedGroupRepository::findGroupForCollection($line['chain'], $seen['identifier']) !== null) {
            return ['state' => CollectionListRun::EXISTS] + $changes;
        }
        if (trim($seen['name']) === '') {
            return ['state' => CollectionListRun::NEEDS_NAME] + $changes;
        }

        $changes['same'] = CollectionRepository::hasOtherVerifiedNamed($seen['name'], $collectionId);

        return ['state' => CollectionListRun::READY] + $changes;
    }

    /**
     * The line's state when nothing was stored.
     *
     * ⚠ "No answer" says nothing about the collection and must never read as a
     * refusal. Only an answer from the chain may end in "this isn't one".
     *
     * @param ListLine             $line
     * @param array<string, mixed> $result
     */
    private static function refused(CollectionListRun $run, array $line, array $result): string
    {
        $reason   = (string) ($result['reason'] ?? '');
        $evidence = is_array($result['evidence'] ?? null) ? $result['evidence'] : [];

        switch ($reason) {
            case ManualCollectionIntakeService::REFUSED_NOT_CW721:
                $run->answered($line['chain']);
                return CollectionListRun::NOT_NFT;

            case ManualCollectionIntakeService::REFUSED_NOT_DECLARED:
                $run->answered($line['chain']);
                return CollectionListRun::NOT_DECLARED;

            case ManualCollectionIntakeService::REFUSED_UNSUPPORTED_STANDARD:
                $run->answered($line['chain']);
                return CollectionListRun::UNSUPPORTED;

            case ManualCollectionIntakeService::REFUSED_NO_CONTRACT:
                $run->answered($line['chain']);
                return CollectionListRun::NO_CONTRACT;

            case ManualCollectionIntakeService::REFUSED_UNAVAILABLE:
                if ($line['family'] === 'evm' && $evidence === [ContractValidationVerdict::EV_MALFORMED_RESPONSE]) {
                    // An EVM node answers an address without a contract like
                    // this, so the node is fine and the chain is the question.
                    return CollectionListRun::NO_ANSWER_CHAIN;
                }
                // A resting chain was not asked at all, and a missing key
                // won't appear between two lines.
                $run->missed(
                    $line['chain'],
                    $line['family'],
                    OnchainCircuitBreaker::isResting($line['chain'])
                        || in_array(ContractValidationVerdict::EV_CREDENTIALS_MISSING, $evidence, true)
                );
                return CollectionListRun::NO_ANSWER;

            case ManualCollectionIntakeService::REFUSED_KEY_COLLISION:
                return CollectionListRun::COLLISION;

            case ManualCollectionIntakeService::REFUSED_BAD_IDENTIFIER:
                return CollectionListRun::BAD_ADDRESS;

            case ManualCollectionIntakeService::REFUSED_WRITE_FAILED:
                return CollectionListRun::SAVE_FAILED;
        }

        // The chain was switched off, or left the list, since it was pasted.
        return CollectionListRun::CHAIN_OFF;
    }

    /** Create one ticked line's community, through the same service as the single box. */
    private static function create(CollectionListRun $run, int $index, int $userId): bool
    {
        $line = $run->lines()[$index];
        $seen = $line['seen'];
        if ($seen === null) {
            return false;
        }

        $run->change($index, ['state' => CollectionListRun::CREATING]);
        if (!$run->save()) {
            return false;
        }

        try {
            $read = CollectionRepository::readProvisioningRow($seen['id']);
            if ($read['row'] === null) {
                $state = CollectionListRun::CREATE_FAILED;
            } elseif ((int) $read['row']->is_hidden === 1) {
                $state = CollectionListRun::HIDDEN;
            } else {
                $service = new ReviewedCollectionService();
                $outcome = $service->createCommunity(
                    $seen,
                    $line['family'],
                    $line['typed'],
                    $userId,
                    static function () use ($service, $run, $index, $seen, $line): bool {
                        $named = $service->snapshot($seen['id'], $line['family']);
                        if ($named === null) {
                            return false;
                        }
                        $run->change($index, ['seen' => $named]);

                        return $run->save();
                    }
                );
                $state = match ($outcome) {
                    ReviewedCollectionService::CREATED       => CollectionListRun::CREATED,
                    ReviewedCollectionService::EXISTS        => CollectionListRun::EXISTS,
                    ReviewedCollectionService::PENDING       => CollectionListRun::PENDING,
                    ReviewedCollectionService::EXPIRED       => CollectionListRun::CHANGED,
                    ReviewedCollectionService::NAME_REQUIRED => CollectionListRun::NEEDS_NAME,
                    default                                  => CollectionListRun::CREATE_FAILED,
                };
            }
        } catch (\Throwable $e) {
            AdminActionSupport::failure($e, 'admin_nftd_community_failed', 'collection', $seen['id']);
            $state = CollectionListRun::CREATE_FAILED;
        }

        $run->change($index, ['state' => $state]);

        return $run->save();
    }

    private static function requireAdministratorPost(): void
    {
        AdminActionSupport::requireCapability();
        AdminActionSupport::requirePost();
    }

    private static function requireListIdShape(): string
    {
        $raw = $_POST['list'] ?? null;
        if (!is_string($raw) || preg_match('/^[0-9a-f]{16}\z/', $raw) !== 1) {
            wp_die('A list is required.', '', ['response' => 400]);
        }

        return $raw;
    }

    /** The administrator's own list, and only while it is the one the page showed. */
    private static function ownList(int $userId, string $listId): ?CollectionListRun
    {
        $run = CollectionListRun::load($userId);

        return $run !== null && hash_equals($run->id(), $listId) ? $run : null;
    }

    private static function after(CollectionListRun $run): string
    {
        return $run->next() === null ? self::IDLE : self::NEXT;
    }

    /**
     * Run one request's work under the administrator's list lock, then redirect.
     *
     * @param callable(int): string $work
     */
    private static function locked(callable $work): never
    {
        $userId = get_current_user_id();
        $lock   = 'bcc_nftd_list:' . $userId;
        $result = self::BUSY;

        if ($userId > 0 && AdvisoryLock::acquire($lock)) {
            try {
                $result = $work($userId);
            } catch (\Throwable $e) {
                AdminActionSupport::failure($e, 'admin_nftd_list_failed', 'user', $userId);
                $result = self::NOT_SAVED;
            } finally {
                AdvisoryLock::release($lock);
            }
        }

        self::redirect($result);
    }

    private static function redirect(string $result): never
    {
        $family = $_POST['family'] ?? null;
        $family = is_string($family) ? sanitize_key($family) : '';

        AdminActionSupport::redirect([
            'page'        => NftDiscoveryPage::PAGE_SLUG,
            'family'      => NftDiscoveryControlPlaneSnapshot::isFamily($family)
                ? $family
                : NftDiscoveryControlPlaneSnapshot::DEFAULT_FAMILY,
            'bcc_nftlist' => $result,
        ]);
    }
}
