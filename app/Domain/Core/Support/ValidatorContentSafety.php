<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

use BCC\Core\Repositories\PeepSoBlockRepository;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Onchain\Services\ValidatorLinkTargetCheck;

if (!defined('ABSPATH')) {
    exit;
}

/** Required page-content actor safety, independent of an optional byline. */
final class ValidatorContentSafety
{
    /**
     * Profile level may hide the person while page text remains generic.
     * Account restrictions, suspension, blocks and caution still exclude
     * the content. Page visibility/moderation are separate required gates.
     *
     * @param list<int> $actorIds
     * @return array<int,true>|null null means required facts are unreadable
     */
    public static function admittedActors(array $actorIds, int $actualViewer): ?array
    {
        if ($actualViewer < 0 || count($actorIds) > 100
            || array_filter($actorIds, static fn(mixed $id): bool => filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== $id) !== []) {
            return null;
        }
        $ids = array_values(array_unique($actorIds));
        if ($ids === []) {
            return [];
        }
        $eligible = ValidatorLinkTargetCheck::eligibleManyStrict($ids);
        if ($eligible === null) {
            return null;
        }
        $tiers = Plugin::instance()->reputationRepository()->getTiersForUsersStrictOrUnknown($ids);
        if ($tiers === null) {
            return null;
        }
        // The Core strict-read ABI is a deployment prerequisite. A failed
        // read-only call cannot establish safety, including during a partial
        // plugin update; it grants no fallback authority.
        try {
            $blocked = $actualViewer > 0
                ? PeepSoBlockRepository::getMutuallyBlockedSetStrictOrUnknown($actualViewer, $ids)
                : [];
        } catch (\Error) {
            return null;
        }
        if ($blocked === null) {
            return null;
        }
        $out = [];
        foreach ($ids as $id) {
            if (($eligible[$id] ?? false) === true && !isset($blocked[$id])
                && ($id === $actualViewer || !in_array($tiers[$id] ?? 'neutral', ['caution', 'risky'], true))) {
                $out[$id] = true;
            }
        }
        return $out;
    }
}
