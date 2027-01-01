<?php
/**
 * Fraud Detection Configuration
 * Fraud thresholds, detection limits, vote rings, ML weights, suspension, automation
 */
if (!defined('ABSPATH')) exit;

// ======================================================
// FRAUD SCORE THRESHOLDS
// ======================================================
define('BCC_TRUST_FRAUD_CRITICAL', 80);
// From HIGH on a member can't review or vouch, and only staff can lower the score.
define('BCC_TRUST_FRAUD_HIGH', 60);
define('BCC_TRUST_FRAUD_MEDIUM', 40);
define('BCC_TRUST_FRAUD_LOW', 20);

// ======================================================
// THE WAY DOWN
// ======================================================

// Below HIGH: how many points a score loses per day once today's check gives
// fewer points than the stored score. Never below what that check gives.
// 0 = scores stay. Used by FraudScoreDecay.
define('BCC_TRUST_FRAUD_DECAY_POINTS_PER_DAY', 1);

// ======================================================
// SIGNS OF HONEST, LOYAL MEMBERS
// 0 = staff see the sign as an observation, and it costs the member nothing.
// ======================================================

// Few reviews on the member's own pages compared with others (trust rank).
define('BCC_TRUST_FRAUD_POINTS_VERY_LOW_RANK', 0);
define('BCC_TRUST_FRAUD_POINTS_LOW_RANK', 0);

// These four go into the behavior score (0 to 100).
// The member gives only positive reviews.
define('BCC_TRUST_BEHAVIOR_POINTS_ONLY_POSITIVE', 0);
// The member and others review each other's pages.
define('BCC_TRUST_BEHAVIOR_POINTS_MUTUAL_REVIEWS', 0);
// The member is about equally active every week.
define('BCC_TRUST_BEHAVIOR_POINTS_STEADY_WEEKS', 0);
// The number of actions hardly changes from one week to the next.
define('BCC_TRUST_BEHAVIOR_POINTS_EQUAL_WEEKS', 0);

// ======================================================
// FRAUD DISCOUNT MODEL CONSTANTS
// Used by FraudDiscountCalculator (single source of truth).
// ======================================================

// Floor for retroactive fraud factor (PHP + SQL mirror).
// Prevents complete zeroing of historical votes/endorsements.
define('BCC_TRUST_RETROACTIVE_FRAUD_FLOOR', 0.1);

// Additive penalty >= this triggers a hard block (discount = 0.0).
define('BCC_TRUST_FRAUD_BLOCK_THRESHOLD', 0.90);

// Penalty assigned when automation is confirmed.
define('BCC_TRUST_FRAUD_PENALTY_AUTOMATION', 0.90);

// (No multi-account / device-fraud weight penalties: shared devices are
// recorded, never penalised — F-184, user decision.)

// Weight applied to fraud_score on record when penalizing.
define('BCC_TRUST_FRAUD_SCORE_WEIGHT', 0.50);

// Trust rank must exceed this for the good-actor boost.
define('BCC_TRUST_FRAUD_RANK_BOOST_THRESHOLD', 0.7);

// Maximum penalty reduction from trust rank boost.
define('BCC_TRUST_FRAUD_RANK_BOOST_CAP', 0.15);

// ======================================================
// FRAUD DETECTION THRESHOLDS
// ======================================================
define('BCC_TRUST_RAPID_VOTE_LIMIT', 20);
define('BCC_TRUST_RAPID_VOTE_WINDOW', 2);
define('BCC_TRUST_IP_CLUSTER_LIMIT', 50);
define('BCC_TRUST_IP_CLUSTER_WINDOW', 10);
define('BCC_TRUST_MULTI_ACCOUNT_LIMIT', 5);
define('BCC_TRUST_MULTI_ACCOUNT_WINDOW', 1);
define('BCC_TRUST_UNIFORM_VOTE_THRESHOLD', 0.9);
define('BCC_TRUST_UNIFORM_VOTE_MIN', 10);

// Fan-in pre-gate window (F-105, user decision): a young account (< 30 days)
// is refused when the page has had the fan-in threshold (15, filterable via
// bcc_trust_fan_in_pre_gate_threshold) distinct voters within this many
// MINUTES — a burst, not ordinary popularity.
define('BCC_TRUST_FAN_IN_PRE_GATE_WINDOW_MINUTES', 5);

// ======================================================
// VOTE RING DETECTION
// ======================================================
define('BCC_TRUST_RING_MIN_SIZE', 3);
define('BCC_TRUST_RING_MIN_MUTUAL', 3);
define('BCC_TRUST_RING_STRENGTH_THRESHOLD', 5.0);

// Slow-ring endorsement detection window (in days). Catches paced
// reciprocal-endorse rings that evade the burst gates
// (3-in-300s in EndorsementService::assertNoCoordinationBurst,
//  6-in-1h     in EndorsementService::assertNoHourlyCoordination,
//  3-pages-24h in EndorsementService::assertNoCrossPageCluster)
// by spreading endorsements over multiple days — patience-evasion.
//
// Detector runs on a weekly cron (bcc_trust_weekly_slow_ring_scan
// in CronService::scheduleAll); lower-cadence + wider-window is the
// entire point of this detector. 14d default catches the realistic
// slow-ring shape (1 endorsement per pair per week × ≥2 weeks) while
// keeping the rolling-window JOIN bounded by status=1 + the time
// filter on bcc_trust_endorsements.created_at.
define('BCC_TRUST_SLOW_RING_WINDOW_DAYS', 14);

// ======================================================
// DEVICE FINGERPRINTING / AUTOMATION
// ======================================================
define('BCC_TRUST_AUTOMATION_HIGH', 70);
define('BCC_TRUST_AUTOMATION_MEDIUM', 40);
define('BCC_TRUST_AUTOMATION_LOW', 20);

// ======================================================
// SUSPENSION THRESHOLDS
// ======================================================
define('BCC_TRUST_SUSPEND_SCORE', 85);
define('BCC_TRUST_SUSPEND_CONFIDENCE', 0.8);

// ======================================================
// ML FRAUD DETECTION WEIGHTS
// ======================================================
define('BCC_TRUST_ML_WEIGHT_AUTOMATION', 0.12);
define('BCC_TRUST_ML_WEIGHT_FRAUD', 0.10);
define('BCC_TRUST_ML_WEIGHT_BEHAVIOR', 0.10);
define('BCC_TRUST_ML_WEIGHT_TRUST', 0.08);
define('BCC_TRUST_ML_WEIGHT_VPN', 0.08);
define('BCC_TRUST_ML_WEIGHT_HEADLESS', 0.08);
define('BCC_TRUST_ML_WEIGHT_VOTE_RING', 0.08);
define('BCC_TRUST_ML_WEIGHT_VOTE_VARIANCE', 0.05);
define('BCC_TRUST_ML_WEIGHT_BURSTINESS', 0.05);
define('BCC_TRUST_ML_WEIGHT_UNIQUE_IPS', 0.05);
define('BCC_TRUST_ML_WEIGHT_MUTUAL', 0.03);
define('BCC_TRUST_ML_WEIGHT_UPRATIO', 0.03);
define('BCC_TRUST_ML_WEIGHT_NIGHT', 0.03);
define('BCC_TRUST_ML_WEIGHT_SESSION', 0.03);
define('BCC_TRUST_ML_WEIGHT_AGE', 0.03);
define('BCC_TRUST_ML_WEIGHT_EMAIL', 0.02);
define('BCC_TRUST_ML_WEIGHT_PROFILE', 0.02);
define('BCC_TRUST_ML_WEIGHT_FOLLOWERS', 0.02);

// ML risk thresholds
define('BCC_TRUST_ML_RISK_LOW', 0.3);
define('BCC_TRUST_ML_RISK_MEDIUM', 0.6);
define('BCC_TRUST_ML_RISK_HIGH', 0.8);
define('BCC_TRUST_ML_RISK_CRITICAL', 0.9);
define('BCC_TRUST_ML_PREDICTION_EXPIRY_DAYS', 90);

// ======================================================
// TRANSACTION MANAGER
// ======================================================
define('BCC_TRUST_TX_RETRY_ATTEMPTS', 3);
define('BCC_TRUST_TX_BACKOFF_MS', 100);
define('BCC_TRUST_TX_MAX_BACKOFF_MS', 5000);
define('BCC_TRUST_LOG_DEADLOCKS', true);
