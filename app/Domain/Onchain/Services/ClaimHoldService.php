<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Services;

use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Services\ClaimHoldMailer;
use BCC\Trust\Core\Services\PageReadModelSync;
use BCC\Trust\Onchain\Repositories\AdminValidatorRepository;
use BCC\Trust\Onchain\Repositories\ClaimHoldRepository as Holds;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRelationshipLogRepository as Log;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Support\ClaimKey;
use BCC\Trust\Onchain\Support\StoppedNetworks;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Staff put wallet claims with one validator key on hold, and end the hold.
 *
 * The rules, each in one place:
 *  - only with a link to a public announcement, and only for a key a wallet
 *    could claim with ({@see prepare()});
 *  - a hold changes no owner. An owner proven by a wallet stays;
 *  - one person can't both hold a key and link the owner by hand
 *    ({@see linkNeedsYes()}, {@see holdNeedsYes()}): another administrator,
 *    or the owner of BCC's recorded yes. A held owner key counts for every
 *    page of its chain, because which validators it runs is not known;
 *  - every change runs under ValidatorRelationshipLocks, spends a step-up
 *    bound to exactly what was confirmed, and is written to the log.
 *
 * @phpstan-import-type ClaimHold from Holds
 * @phpstan-type HoldFields array{source: string, named_address: string, note: string, owner_yes: string}
 * @phpstan-type HoldPlan array{validator_id: int, claim_key: string, owner_key: string|null, fields: HoldFields, digest: string}
 * @phpstan-type HoldRefusal array{ok: false, reason: string, status: int, field?: string}
 */
final class ClaimHoldService
{
    public const HOLD = 'hold_claiming';
    public const END  = 'end_claim_hold';

    public const MAX_SOURCE  = 500;
    public const MAX_ADDRESS = 128;
    public const MAX_NOTE    = 1000;

    /**
     * The key a wallet could claim this page's validator with; null when there
     * is nothing to hold.
     *
     * @param object{chain_slug: string, chain_type: string, chain_name: string, operator_address: string, vote_account: string|null} $validator
     */
    public static function keyOf(object $validator): ?string
    {
        $vote = (string) ($validator->vote_account ?? '');
        if (StoppedNetworks::isStoppedRow($validator)
            || !ValidatorClaimSupport::provable($validator->chain_type, $validator->chain_slug, $validator->chain_name, $validator->operator_address, $vote)['claimable']
        ) {
            return null;
        }

        return ClaimKey::ofValidator($validator->chain_type, $validator->operator_address, $vote);
    }

    /**
     * Every validator page with this key, from the staff directory's read.
     *
     * @param list<array<string, mixed>>|null $bindings that read, when the caller has it
     * @return list<array<string, mixed>>
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure
     */
    public static function pagesWithKey(string $key, ?array $bindings = null): array
    {
        $pages = [];
        foreach ($bindings ?? AdminValidatorRepository::bindings() as $row) {
            if (ClaimKey::ofValidator((string) $row['chain_type'], (string) $row['operator_address'], (string) ($row['vote_account'] ?? '')) === $key) {
                $pages[(int) $row['page_id']] ??= $row;
            }
        }

        return array_values($pages);
    }

    /** Is a validator of this chain type proven by a separate owner key (Solana)? */
    public static function hasOwnerKeys(string $chainType): bool
    {
        return in_array(strtolower(trim($chainType)), ValidatorClaimSupport::OWNER_KEY_CHAIN_TYPES, true);
    }

    /**
     * The holds that matter when an owner is linked by hand on a page with
     * this key: `here` on that key, `elsewhere` with an owner key that could
     * be this validator's too (Solana; whose key it is, is not known).
     *
     * @param list<ClaimHold> $holds
     * @return array{here: list<ClaimHold>, elsewhere: list<ClaimHold>}
     */
    public static function forLink(array $holds, ?string $key, string $chainType): array
    {
        $found = ['here' => [], 'elsewhere' => []];
        foreach ($holds as $hold) {
            if ($key !== null && $hold['claim_key'] === $key) {
                $found['here'][] = $hold;
            } elseif ($hold['owner_key'] !== null && self::hasOwnerKeys($chainType)) {
                $found['elsewhere'][] = $hold;
            }
        }

        return $found;
    }

    /**
     * {@see forLink()}, read afresh inside the link's own run.
     *
     * @return array{here: list<ClaimHold>, elsewhere: list<ClaimHold>}
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure
     * @throws RelationshipRefusal when the validator can't be read
     */
    public static function forLinkNow(int $pageId): array
    {
        $holds = Holds::readActive();
        if ($holds === []) {
            return ['here' => [], 'elsewhere' => []];
        }
        $validator = ValidatorRepository::findFirstByPageIdStrict($pageId)
            ?? throw new RelationshipRefusal('transient', 503);

        return self::forLink($holds, self::keyOf($validator), $validator->chain_type);
    }

    /**
     * Must a second person be involved before $staffId links an owner here?
     * Yes when they set one of these holds themselves.
     *
     * @param array{here: list<ClaimHold>, elsewhere: list<ClaimHold>} $holds {@see forLink()}
     */
    public static function linkNeedsYes(array $holds, int $staffId): bool
    {
        return in_array($staffId, array_column([...$holds['here'], ...$holds['elsewhere']], 'set_by'), true);
    }

    /**
     * The pages whose hand-linked owners matter when $key is held: every page
     * with it, and with an owner key every page of the chains that have them.
     *
     * @param list<array<string, mixed>>|null $bindings the staff directory's read, when the caller has it
     * @return list<array<string, mixed>>
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure
     */
    public static function pagesForHold(string $key, bool $withOwnerKey, ?array $bindings = null): array
    {
        $bindings ??= AdminValidatorRepository::bindings();

        if (!$withOwnerKey) {
            return self::pagesWithKey($key, $bindings);
        }
        $pages = [];
        foreach ($bindings as $row) {
            if (self::hasOwnerKeys((string) $row['chain_type'])) {
                $pages[(int) $row['page_id']] ??= $row;
            }
        }

        return array_values($pages);
    }

    /**
     * Must a second person be involved before $staffId holds this key? Yes
     * when they linked the owner of one of these pages by hand, or when it is
     * not known who did.
     *
     * @param list<array<string, mixed>> $pages {@see pagesForHold()}
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure
     */
    public static function holdNeedsYes(array $pages, int $staffId): bool
    {
        $owners = ClaimRepository::ownerClaimsForPagesStrict(array_map(static fn (array $page): int => (int) $page['page_id'], $pages));
        foreach ($pages as $page) {
            foreach ($owners[(int) $page['page_id']] ?? [] as $claim) {
                if (ValidatorRelationshipService::lockedForStaff($claim['verification_method'])) {
                    continue;
                }
                $linked = Log::latestOwnerLink($claim['user_id'], (int) $page['validator_id']);
                if ($linked === null || (int) ($linked['actor_user_id'] ?? 0) === $staffId) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Check a hold before it is confirmed, and again inside its write.
     *
     * @param HoldFields $fields
     * @return array{ok: true, plan: HoldPlan}|HoldRefusal
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure
     */
    public static function prepare(int $staffId, int $pageId, array $fields): array
    {
        $validator = ValidatorRepository::findFirstByPageIdStrict($pageId);
        if ($validator === null) {
            return self::refused('not_a_validator_page', 404);
        }
        $key = self::keyOf($validator);
        if ($key === null) {
            return self::refused('nothing_to_hold', 409);
        }
        if (ClaimHolds::covering(Holds::readActive(), $key) !== null) {
            return self::refused('already_on_hold', 409);
        }

        $fields = array_map(trim(...), $fields);
        if (!self::isPublicLink($fields['source'])) {
            return self::refused('invalid', 422, 'source');
        }
        foreach (['named_address' => self::MAX_ADDRESS, 'note' => self::MAX_NOTE, 'owner_yes' => self::MAX_NOTE] as $name => $max) {
            if (!self::isText($fields[$name], $max)) {
                return self::refused('invalid', 422, $name);
            }
        }
        if ($fields['named_address'] === '' && $fields['note'] === '') {
            return self::refused('required', 422, 'note');
        }
        $ownerKey = self::ownerKeyIn($fields['named_address'], $validator, $key);
        if (is_array($ownerKey)) {
            return $ownerKey;
        }

        if ($fields['owner_yes'] === '' && self::holdNeedsYes(self::pagesForHold($key, $ownerKey !== null), $staffId)) {
            return self::refused('second_person_needed', 409);
        }

        return ['ok' => true, 'plan' => [
            'validator_id' => (int) $validator->validator_id,
            'claim_key'    => $key,
            'owner_key'    => $ownerKey,
            'fields'       => $fields,
            'digest'       => self::digest([self::HOLD, $key, $ownerKey, $fields['source'], $fields['named_address'], $fields['note'], $fields['owner_yes']]),
        ]];
    }

    /**
     * Put the key of this page's validator on hold.
     *
     * @param HoldFields $fields
     * @return array{ok: true, hold_id: int, mail_sent: bool}|HoldRefusal
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure
     */
    public static function set(int $staffId, int $pageId, array $fields, string $stepUpId, ?string $code): array
    {
        $first = self::prepare($staffId, $pageId, $fields);
        if (!$first['ok']) {
            return $first;
        }
        $stepUpError = ValidatorStepUpService::checkCode($staffId, $stepUpId, $code);
        if ($stepUpError !== null) {
            return self::refused($stepUpError, 403);
        }

        $refusal = null;
        $result  = ValidatorRelationshipLocks::underLocks($first['plan']['validator_id'], static function () use ($staffId, $pageId, $fields, $stepUpId, &$refusal): array {
            // Decided again, under the lock every claim and link takes.
            $now = self::prepare($staffId, $pageId, $fields);
            if (!$now['ok']) {
                $refusal = $now;
                throw new RelationshipRefusal($now['reason'], $now['status']);
            }
            $plan = $now['plan'];
            if (!ValidatorStepUpService::consumeInTransaction($staffId, $stepUpId, self::HOLD, $pageId, 0, $plan['digest'])) {
                throw new RelationshipRefusal('step_up_invalid', 403);
            }
            $id = Holds::insert([
                'page_id'       => $pageId,
                'validator_id'  => $plan['validator_id'],
                'claim_key'     => $plan['claim_key'],
                'owner_key'     => $plan['owner_key'],
                'source'        => $plan['fields']['source'],
                'named_address' => $plan['fields']['named_address'],
                'note'          => $plan['fields']['note'],
                'owner_yes'     => $plan['fields']['owner_yes'],
                'set_by'        => $staffId,
                'set_at'        => gmdate('Y-m-d H:i:s'),
            ]);

            return ['hold_id' => $id, 'claim_key' => $plan['claim_key'], 'appended' => Log::append([
                'action'          => 'claim_hold_set',
                'page_id'         => $pageId,
                'subject_user_id' => null,
                'actor_kind'      => 'staff',
                'actor_user_id'   => $staffId,
                'payload'         => [
                    'hold_id'       => $id,
                    'validator_id'  => $plan['validator_id'],
                    'claim_key'     => $plan['claim_key'],
                    'owner_key'     => $plan['owner_key'],
                    'named_address' => $plan['fields']['named_address'],
                    'owner_yes'     => $plan['fields']['owner_yes'],
                    'step_up'       => 'password+code',
                ],
                'evidence_note'   => $plan['fields']['note'] === '' ? null : $plan['fields']['note'],
                'evidence_ref'    => $plan['fields']['source'],
            ])];
        }, static fn (array $done): array => self::after($done, 'admin_claim_hold_set', $pageId, $staffId)
            + ['mail_sent' => ClaimHoldMailer::set(
                $pageId,
                $staffId,
                $first['plan']['fields']['source'],
                $first['plan']['owner_key'] === null ? '' : $first['plan']['fields']['named_address'],
                $first['plan']['fields']['owner_yes']
            )]);

        if (($result['ok'] ?? false) !== true) {
            return $refusal ?? self::refused((string) ($result['reason'] ?? 'unavailable'), (int) ($result['status'] ?? 503));
        }

        return ['ok' => true, 'hold_id' => (int) $result['hold_id'], 'mail_sent' => ($result['mail_sent'] ?? false) === true];
    }

    /**
     * The hold $holdId, when it still runs and is the one this page shows.
     *
     * @return ClaimHold|null
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure
     */
    public static function endable(int $pageId, int $holdId): ?array
    {
        $validator = ValidatorRepository::findFirstByPageIdStrict($pageId);
        $key       = $validator === null ? null : self::keyOf($validator);
        foreach (Holds::readActive() as $hold) {
            if ($hold['id'] === $holdId && ($hold['page_id'] === $pageId || $hold['claim_key'] === $key)) {
                return $hold;
            }
        }

        return null;
    }

    /** What a confirmation to end a hold is bound to. */
    public static function endDigest(int $holdId, string $reason): string
    {
        return self::digest([self::END, $holdId, trim($reason)]);
    }

    /**
     * End a hold: wallet claims with its key open again.
     *
     * @return array{ok: true, hold_id: int, mail_sent: bool}|HoldRefusal
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure
     */
    public static function end(int $staffId, int $pageId, int $holdId, string $reason, string $stepUpId, ?string $code): array
    {
        $reason = trim($reason);
        if ($reason === '' || !self::isText($reason, self::MAX_NOTE)) {
            return self::refused('invalid', 422, 'reason');
        }
        $hold = self::endable($pageId, $holdId);
        if ($hold === null) {
            return self::refused('hold_ended', 409);
        }
        $stepUpError = ValidatorStepUpService::checkCode($staffId, $stepUpId, $code);
        if ($stepUpError !== null) {
            return self::refused($stepUpError, 403);
        }

        $result = ValidatorRelationshipLocks::underLocks($hold['validator_id'], static function () use ($staffId, $pageId, $hold, $reason, $stepUpId): array {
            if (!ValidatorStepUpService::consumeInTransaction($staffId, $stepUpId, self::END, $pageId, 0, self::endDigest($hold['id'], $reason))) {
                throw new RelationshipRefusal('step_up_invalid', 403);
            }
            if (!Holds::end($hold['id'], $staffId, $reason, gmdate('Y-m-d H:i:s'))) {
                throw new RelationshipRefusal('hold_ended', 409);
            }

            return ['hold_id' => $hold['id'], 'claim_key' => $hold['claim_key'], 'appended' => Log::append([
                'action'          => 'claim_hold_ended',
                'page_id'         => $pageId,
                'subject_user_id' => null,
                'actor_kind'      => 'staff',
                'actor_user_id'   => $staffId,
                'payload'         => ['hold_id' => $hold['id'], 'validator_id' => $hold['validator_id'], 'step_up' => 'password+code'],
                'evidence_note'   => $reason,
            ])];
        }, static fn (array $done): array => self::after($done, 'admin_claim_hold_ended', $pageId, $staffId)
            + ['mail_sent' => ClaimHoldMailer::ended($pageId, $staffId, $reason)]);

        if (($result['ok'] ?? false) !== true) {
            return self::refused((string) ($result['reason'] ?? 'unavailable'), (int) ($result['status'] ?? 503));
        }

        return ['ok' => true, 'hold_id' => (int) $result['hold_id'], 'mail_sent' => ($result['mail_sent'] ?? false) === true];
    }

    /**
     * After the commit: the audit log, and every page with the key shows the
     * new answer. A failure here changes nothing about the hold.
     *
     * @param array<string, mixed> $done
     * @return array<string, mixed>
     */
    private static function after(array $done, string $action, int $pageId, int $staffId): array
    {
        try {
            AuditLogger::log($action, $pageId, ['hold_id' => (int) $done['hold_id']], 'page', $staffId);
            foreach (self::pagesWithKey((string) $done['claim_key']) as $page) {
                PageReadModelSync::markDirty((int) $page['page_id']);
            }
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::error('[bcc-trust] claiming hold: a step after the change failed', ['action' => $action, 'error' => $e->getMessage()]);
        }

        return ['ok' => true, 'hold_id' => $done['hold_id']];
    }

    /**
     * What the address in the announcement says: null when it is this
     * validator's (or none is named), the owner key to hold with it (Solana),
     * or a refusal.
     *
     * @param object{validator_id: numeric-string, chain_type: string, operator_address: string, vote_account: string|null} $validator
     * @return string|HoldRefusal|null
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure
     */
    private static function ownerKeyIn(string $named, object $validator, string $key): string|array|null
    {
        if ($named === '') {
            return null;
        }
        $walletKey = ClaimKey::ofWallet($validator->chain_type, $named);
        if ($walletKey === null) {
            return self::refused('unreadable', 422, 'named_address');
        }
        if (!self::hasOwnerKeys($validator->chain_type)) {
            return $walletKey === $key ? null : self::refused('not_this_validator', 422, 'named_address');
        }
        if ($named === trim($validator->operator_address) || $named === trim((string) $validator->vote_account)) {
            return null;
        }

        return ValidatorRepository::isAnotherValidatorsAddress($named, (int) $validator->validator_id)
            ? self::refused('not_this_validator', 422, 'named_address')
            : $walletKey;
    }

    /** A complete https link. It is stored and shown as text; nothing opens it. */
    private static function isPublicLink(string $source): bool
    {
        $parts = self::isText($source, self::MAX_SOURCE) && preg_match('/[\s\p{C}]/u', $source) !== 1 ? parse_url($source) : false;

        return is_array($parts) && strtolower($parts['scheme'] ?? '') === 'https' && ($parts['host'] ?? '') !== '' && !isset($parts['user']);
    }

    private static function isText(string $text, int $max): bool
    {
        return mb_check_encoding($text, 'UTF-8') && mb_strlen($text, 'UTF-8') <= $max;
    }

    /**
     * What a step-up is bound to, short enough for its `role` column.
     *
     * @param list<int|string|null> $parts
     */
    private static function digest(array $parts): string
    {
        return substr(hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR)), 0, 20);
    }

    /** @return HoldRefusal */
    private static function refused(string $reason, int $status, ?string $field = null): array
    {
        return ['ok' => false, 'reason' => $reason, 'status' => $status] + ($field === null ? [] : ['field' => $field]);
    }
}
