<?php
/**
 * BCC Trust Engine Configuration
 *
 * The one place for every number that decides something about a score. Each
 * number stands here once; the code uses its name and never types it again.
 *
 *   What                                             File in config/
 *   -----------------------------------------------  -------------------
 *   Start score, points per day, revenge guard       scoring.php
 *   Tier borders, what Elite needs                   tiers.php
 *   Reviews: weights, fading, confidence, network    trust-weights.php
 *   Vouches and backs: worth, fading, ceilings,
 *     reliability, extra backs, labels               attestation.php
 *   Recovery points                                  contribution.php
 *   Suspicion score: levels, discounts, signs        fraud-detection.php, behavioral.php
 *   Rank, vote weight, dispute votes, review scale   rank-scoring.php
 *   Limits: how often, reports, who gets more        limits.php
 *
 * Still written in the code:
 *   - backs per tier (AttestationService), who counts as early
 *     (AttestationOutcomeClassifier, partly also BCC_RELIABILITY_PRECONSENSUS_
 *     MAX_ORDER), when opinions count as split (DivergenceStateClassifier)
 *   - the wallet and claim points, the list order, spare values in
 *     TrustScoreService
 *   - the rules for a new reviewer, the confidence shares (VoteService,
 *     RepairService)
 *   - the points for each suspicious sign
 *
 * Before a number changes: scripts/scoring-compare shows whether anything
 * moved. After moving one here, tests/Unit/ScoringNumbersInConfigTest.php
 * keeps new ones out of the code.
 *
 * @package BCC\Trust\Core
 * @version 2.1.0
 */
if (!defined('ABSPATH')) exit;

$config_dir = __DIR__ . '/config/';

require_once $config_dir . 'trust-weights.php';
require_once $config_dir . 'attestation.php';
require_once $config_dir . 'fraud-detection.php';
require_once $config_dir . 'scoring.php';
require_once $config_dir . 'contribution.php';
require_once $config_dir . 'tiers.php';
require_once $config_dir . 'ranks.php';
require_once $config_dir . 'limits.php';
require_once $config_dir . 'behavioral.php';
require_once $config_dir . 'quest-rewards.php';
require_once $config_dir . 'stoke.php';
