<?php

/**
 * Config numbers run.php --control leaves out: name pattern => why.
 * An entry that matches nothing fails the run.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

$notAScore = 'decides nothing about a score';
$suspicion = 'suspicion score: comes with the part that moves its numbers';
$reviews   = 'reviews: come with the part that moves their numbers';
$accounts  = 'GitHub and X points: come with the part that moves tiers and claims';

return [
    // No score, vouch or suspicion depends on these.
    'BCC_TRUST_CACHE_*'         => $notAScore,
    'BCC_TRUST_CLEANUP_*'       => $notAScore,
    'BCC_TRUST_ADMIN_*'         => $notAScore,
    'BCC_TRUST_TX_*'            => $notAScore,
    'BCC_NOTIFICATION_*'        => $notAScore,
    'BCC_QUEST_*'               => $notAScore,
    'BCC_STOKE_*'               => $notAScore,
    'BCC_TRUST_MIN_POINTS_TO_VOTE' => 'who may vote, not what a vote counts',
    'BCC_TRUST_RATE_*_FLAG'     => 'how often one can report: each route hands its limit to RateLimiter as it is',
    'BCC_TRUST_RATE_*_COMMENT'  => 'how often one can write: each route hands its limit to RateLimiter as it is',
    'BCC_TRUST_RATE_*_REVIEW_REPLY'    => 'the same',
    'BCC_TRUST_RATE_*_STATUS_POST'     => 'the same',
    'BCC_TRUST_RATE_*_POST_DELETE'     => 'the same',
    'BCC_TRUST_RATE_*_BLOG_*'          => 'the same',
    'BCC_TRUST_RATE_*_PROFILE_IMAGE_*' => 'the same',
    'BCC_TRUST_RATE_*_PROFILE_POST'    => 'the same',
    'BCC_TRUST_PROFILE_POST*'          => 'how many posts on other profiles, and how long: no score',

    // About a score, but only the database or a nightly job reads them.
    'BCC_ATTEST_GIVER_JOB_MAX_TARGETS'          => 'how many targets one run of the job takes',
    'BCC_CONTRIB_ENGAGEMENT_MAX_CONTENT_ROWS'   => 'how many rows one query reads',
    'BCC_RELIABILITY_TREND_EPSILON'             => 'the nightly job compares two stored results',
    'BCC_ATTEST_NEW_ENTITY_VELOCITY_CAP'        => 'not compared in this part',

    // Later parts.
    'BCC_TRUST_BEHAVIOR_*'      => $suspicion,
    'BCC_TRUST_FRAUD_[BPSRD]*'  => $suspicion,
    'BCC_TRUST_RETROACTIVE_*'   => $suspicion,
    'BCC_TRUST_RAPID_*'         => $suspicion,
    'BCC_TRUST_IP_CLUSTER_*'    => $suspicion,
    'BCC_TRUST_MULTI_ACCOUNT_*' => $suspicion,
    'BCC_TRUST_UNIFORM_*'       => $suspicion,
    'BCC_TRUST_FAN_IN_*'        => $suspicion,
    'BCC_TRUST_RING_*'          => $suspicion,
    'BCC_TRUST_SLOW_RING_*'     => $suspicion,
    'BCC_TRUST_AUTOMATION_*'    => $suspicion,
    'BCC_TRUST_SUSPEND_*'       => $suspicion,
    'BCC_TRUST_ML_*'            => $suspicion,
    'BCC_TRUST_AGE_NEW'         => $suspicion,
    'BCC_TRUST_GRAPH_*'         => $reviews,
    'BCC_TRUST_M??_VOTE_WEIGHT' => $reviews,
    'BCC_TRUST_DECAY_*'         => $reviews,
    'BCC_TRUST_MAX_CONFIDENCE_VOTES'   => $reviews,
    'BCC_TRUST_MIN_VOTES_RELIABLE'     => $reviews,
    'BCC_TRUST_RETALIATION_*'          => $reviews,
    'BCC_TRUST_MAX_SCORE_CHANGE_*'     => $reviews,
    'BCC_TRUST_GITHUB_*'        => $accounts,
    'BCC_TRUST_X_*'             => $accounts,
    'BCC_RANK_CLAIM_*'          => 'claims: come with the part that moves tiers and claims',
];
