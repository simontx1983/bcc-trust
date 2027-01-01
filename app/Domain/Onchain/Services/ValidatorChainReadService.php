<?php

namespace BCC\Trust\Onchain\Services;

use BCC\Core\Contracts\ValidatorChainReadInterface;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Implementation of ValidatorChainReadInterface: the chain of each validator
 * page, from the batch its card reads, so a search result and the card name
 * the same chain.
 */
final class ValidatorChainReadService implements ValidatorChainReadInterface
{
    /**
     * @param list<int> $pageIds
     * @return array<int, string>
     */
    public function chainNamesForPages(array $pageIds): array
    {
        $rows  = ValidatorRepository::findCardRowsByPageIds($pageIds);
        $names = [];
        foreach ($pageIds as $pageId) {
            $name = trim((string) ($rows[$pageId][0]->chain_name ?? ''));
            if ($name !== '') {
                $names[$pageId] = $name;
            }
        }

        return $names;
    }
}
