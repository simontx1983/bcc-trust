<?php
/**
 * Stubs for ValidatorPageOperatorAuthorityTest (subprocess-only).
 *
 * The authority under test is a pure decision ladder over three
 * collaborators: the claim resolver, `get_post()` and the validator
 * lookup. Doubling all three lets every rung be reached in isolation
 * with no database — which is the point, because the rung that matters
 * most (AMBIGUOUS denies) is unreachable in an integration fixture once
 * the verified-operator uniqueness constraint is in place.
 *
 * ⚠ The repository doubles keep their REAL fully-qualified names. The
 * authority resolves them by FQCN, so a `*Double` name would simply let
 * the autoloader pull in the production classes and reach the real
 * `$wpdb`. Declaring them here first is what keeps the unit isolated,
 * and it is why these tests MUST run with
 * #[RunTestsInSeparateProcesses] + #[PreserveGlobalState(false)].
 *
 * Fixtures:
 *   $GLOBALS['__bcc_a0_resolution']      array returned by the resolver
 *   $GLOBALS['__bcc_a0_resolve_calls']   int, incremented per resolve
 *   $GLOBALS['__bcc_a0_posts']           array<int, object|null> page posts
 *   $GLOBALS['__bcc_a0_validator_rows']  array<int, object|null> validator legs
 *   $GLOBALS['__bcc_a0_validator_lookups'] int, incremented per validator lookup
 *   $GLOBALS['__bcc_a0_batch']           array<int, array{state: string, user_id: int|null}>
 *                                        the batch resolver's map (unclaimed pages absent)
 *   $GLOBALS['__bcc_a0_batch_methods']   array<int, list<string>> the batch's methods
 *   $GLOBALS['__bcc_a0_batch_calls']     list<list<int>> the ids of each batch call
 */

declare(strict_types=1);

namespace BCC\Trust\Onchain\Repositories {

    class ClaimRepository
    {
        public const OPERATOR_UNCLAIMED = 'UNCLAIMED';
        public const OPERATOR_RESOLVED  = 'RESOLVED';
        public const OPERATOR_AMBIGUOUS = 'AMBIGUOUS';

        /**
         * @return array{state: string, user_id: int|null}
         */
        public static function resolveVerifiedOperatorForPage(int $pageId): array
        {
            $GLOBALS['__bcc_a0_resolve_calls'] = ($GLOBALS['__bcc_a0_resolve_calls'] ?? 0) + 1;

            /** @var array{state: string, user_id: int|null} $r */
            $r = $GLOBALS['__bcc_a0_resolution']
                ?? ['state' => self::OPERATOR_UNCLAIMED, 'user_id' => null];
            return $r;
        }

        /**
         * The batch form, as the real one answers: a page absent from the
         * map is unclaimed, and only the first 100 ids are read.
         *
         * @param array<int|string> $pageIds
         * @return array{operators: array<int, array{state: string, user_id: int|null}>, methods: array<int, list<string>>}
         */
        public static function resolveVerifiedOperatorsWithMethodsForPages(array $pageIds): array
        {
            $ids = array_slice(array_map('intval', array_values($pageIds)), 0, 100);
            $GLOBALS['__bcc_a0_batch_calls'][] = $ids;

            $operators = [];
            $methods   = [];
            foreach ($ids as $id) {
                if (isset($GLOBALS['__bcc_a0_batch'][$id])) {
                    $operators[$id] = $GLOBALS['__bcc_a0_batch'][$id];
                }
                if (isset($GLOBALS['__bcc_a0_batch_methods'][$id])) {
                    $methods[$id] = $GLOBALS['__bcc_a0_batch_methods'][$id];
                }
            }
            return ['operators' => $operators, 'methods' => $methods];
        }
    }

    class ValidatorRepository
    {
        public static function findFirstByPageId(int $pageId): ?object
        {
            $GLOBALS['__bcc_a0_validator_lookups'] = ($GLOBALS['__bcc_a0_validator_lookups'] ?? 0) + 1;
            $rows = $GLOBALS['__bcc_a0_validator_rows'] ?? [];
            return $rows[$pageId] ?? null;
        }
    }
}

namespace {

    if (!class_exists('WP_Post')) {
        class WP_Post
        {
            public int $ID = 0;
            public string $post_type = '';
            public string $post_status = '';

            /**
             * Declared, not dynamic, because one test deliberately SETS it
             * to the wrong user to prove authorship plays no part in the
             * decision. A dynamic property there is a PHP 8.2 deprecation,
             * and the real WP_Post declares this field anyway.
             */
            public int $post_author = 0;
        }
    }

    if (!function_exists('get_post')) {
        function get_post($pageId = null)
        {
            $posts = $GLOBALS['__bcc_a0_posts'] ?? [];
            return $posts[(int) $pageId] ?? null;
        }
    }
}
