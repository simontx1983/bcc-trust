<?php
/**
 * Rate Limits, Cache TTLs, Cleanup Retention, Admin UI Settings
 */
if (!defined('ABSPATH')) exit;

// ======================================================
// RATE LIMITING - DEFAULTS
// ======================================================
define('BCC_TRUST_RATE_LIMIT_DEFAULT', 20);
define('BCC_TRUST_RATE_WINDOW_DEFAULT', 60);

// ======================================================
// RATE LIMITING - SPECIFIC ACTIONS
// ======================================================
// Giving and taking back a vouch or a back, per member. Both routes share it.
// (MeAttestationsEndpoint, TrustRestController)
define('BCC_TRUST_RATE_LIMIT_VOUCH', 10);
define('BCC_TRUST_RATE_WINDOW_VOUCH', 60);

define('BCC_TRUST_RATE_LIMIT_FLAG', 5);
define('BCC_TRUST_RATE_WINDOW_FLAG', 300);

define('BCC_TRUST_RATE_LIMIT_COMMENT', 20);
define('BCC_TRUST_RATE_WINDOW_COMMENT', 300);

// F-345 review replies (ReviewReplyService): create + edit share one
// per-user bucket. One reply per review bounds volume already; this only
// clips scripted bursts across many reviews.
define('BCC_TRUST_RATE_LIMIT_REVIEW_REPLY', 10);
define('BCC_TRUST_RATE_WINDOW_REVIEW_REPLY', 300);

// Posts on other members' profiles (ProfilePostService). Owner decisions,
// 2026-12-24: three on one profile and ten in all within 24 hours, counted
// from the stored posts, so deleting one doesn't give another. The burst
// limit counts every attempt, refused ones included.
define('BCC_TRUST_PROFILE_POSTS_ON_ONE_PROFILE_DAILY', 3);
define('BCC_TRUST_PROFILE_POSTS_DAILY', 10);
define('BCC_TRUST_PROFILE_POST_MAX_LENGTH', 1000);
define('BCC_TRUST_RATE_LIMIT_PROFILE_POST', 10);
define('BCC_TRUST_RATE_WINDOW_PROFILE_POST', 300);

define('BCC_TRUST_RATE_LIMIT_API', 60);
define('BCC_TRUST_RATE_WINDOW_API', 60);

// Status-post burst seatbelt (PostsService::createStatus).
// Tight enough to clip accidental floods + scripted bursts; loose
// enough that humans never hit it. NOT a primary defense — when this
// fires repeatedly in production logs ('status burst seatbelt fired'),
// it's the signal to layer in §K1 fingerprint/IP/fraud-score gates.
define('BCC_TRUST_RATE_LIMIT_STATUS_POST', 5);
define('BCC_TRUST_RATE_WINDOW_STATUS_POST', 120);

// Post deletion seatbelt (PostsService::deletePost). Own-post deletes
// are rare human actions — 10/10min never touches a real user but
// clips a scripted mass-trash (incl. a compromised admin session).
define('BCC_TRUST_RATE_LIMIT_POST_DELETE', 10);
define('BCC_TRUST_RATE_WINDOW_POST_DELETE', 600);

// §D6 PR-B — blog cover-image upload throttle (BlogCoverImageEndpoint).
//
// Sized for the composer's "pick a cover, change my mind, pick another"
// flow. Each upload is an attachment write + image-meta generation —
// cheaper than a photo-post but still a real disk/DB hit, and
// attachments stick to the user's media library. 5/60s is generous for
// composer interactivity (one retry every ~12 seconds) and clips
// scripted abuse hard (60/min would let a script fill the uploads
// directory).
//
// Throttled BEFORE wp_handle_upload to keep the disk write off the
// hot abuse path. NOT a primary defense — author-ownership on
// PostsService::createBlog is the security gate.
define('BCC_TRUST_RATE_LIMIT_BLOG_COVER_UPLOAD', 5);
define('BCC_TRUST_RATE_WINDOW_BLOG_COVER_UPLOAD', 60);

// Editing an article (PostsEndpoint::updateBlog), per account.
//
// The editor sends one request per save and keeps its drafts in the
// browser, so a writer who saves every few seconds stays below both. An
// edit that takes pictures out of the text can cost one search through
// all texts per picture, so the shared `me_write` budget is too wide.
define('BCC_TRUST_RATE_LIMIT_BLOG_EDIT', 20);
define('BCC_TRUST_RATE_WINDOW_BLOG_EDIT', 60);
define('BCC_TRUST_RATE_LIMIT_BLOG_EDIT_HOURLY', 120);
define('BCC_TRUST_RATE_WINDOW_BLOG_EDIT_HOURLY', 3600);

// New articles a member can publish in a day (PostsEndpoint, both article
// routes). Only an article's first publication counts: see
// BlogService::isFirstPublication(). Owner decision, 2026-12-22.
define('BCC_TRUST_RATE_LIMIT_BLOG_PUBLISH_DAILY', 5);
define('BCC_TRUST_RATE_WINDOW_BLOG_PUBLISH_DAILY', 86400);

// Profile avatar + cover uploads (MyProfileEndpoint, F-58). One per-user
// budget shared by both routes: each upload is a file write plus PeepSo's
// multi-size resize, and they were unthrottled, so a script could fill the
// uploads directory. A burst limit matching the blog-cover writer keeps the
// "try another crop" loop comfortable; the hourly ceiling stops a sustained
// script at the burst rate (5/min would otherwise be 7,200 files a day).
// Checked BEFORE the file is read or written.
define('BCC_TRUST_RATE_LIMIT_PROFILE_IMAGE_UPLOAD', 5);
define('BCC_TRUST_RATE_WINDOW_PROFILE_IMAGE_UPLOAD', 60);
define('BCC_TRUST_RATE_LIMIT_PROFILE_IMAGE_UPLOAD_HOURLY', 20);
define('BCC_TRUST_RATE_WINDOW_PROFILE_IMAGE_UPLOAD_HOURLY', 3600);

// Card-watch / unwatch throttle (WatchingEndpoint watch / unwatch).
//
// Scale-hardening pass (2026-05-13): the watch-graph was previously
// gated by bcc-core's Throttle::allow primitive with hardcoded class
// constants at the endpoint. Promoted to bcc-trust RateLimiter so it
// inherits (a) trust-tier multipliers — Elite at 1.5×, Trusted at
// 1.3× — so legitimate batch curation by high-rep operators isn't
// punished, and (b) per-IP+per-user dual-bucket sliding window so
// subnet-coordinated watch-farming can't multiply via sock-puppets
// on one /24.
//
// 30/60s baseline is intentionally generous — a curator browsing 30
// cards per minute is one every two seconds, which is comfortable
// human cadence. A Trusted reviewer doing batch follow-up gets ~39/60s;
// an Elite gets ~45/60s. Anonymous callers can't watch (auth check
// fires first in the endpoint).
//
// Anti-watch-farming rationale: the floor on bulk-watch is set by
// these constants. At 30/60s = max 43,200 watches/24h for a baseline
// user — well above any legitimate use, well below a scripted attack
// generating mass first_watcher events on the recipient side.
//
define('BCC_TRUST_RATE_LIMIT_WATCH', 30);
define('BCC_TRUST_RATE_WINDOW_WATCH', 60);

define('BCC_TRUST_RATE_LIMIT_UNWATCH', 30);
define('BCC_TRUST_RATE_WINDOW_UNWATCH', 60);

// ======================================================
// WHO GETS TIGHTER OR WIDER LIMITS (RateLimiter)
// ======================================================
// The factor on a limit. By suspicion score, using the BCC_TRUST_FRAUD_* levels:
// a member with one of these gets no wider limit from anything below.
define('BCC_TRUST_RATE_FACTORS_SUSPICION', [
    'critical' => 0.2,
    'high'     => 0.4,
    'medium'   => 0.6,
    'low'      => 0.8,
]);
// For good standing, multiplied with each other. Only for the actions
// RateLimiter::BOOSTABLE_ACTIONS names. The shared limit of a network rests on
// these three together staying well below BCC_TRUST_RATE_NETWORK_TIMES: see
// RateLimiter::allow().
define('BCC_TRUST_RATE_FACTOR_VERIFIED', 1.2);
define('BCC_TRUST_RATE_FACTORS_TIER', ['trusted' => 1.3, 'elite' => 1.5]);
define('BCC_TRUST_RATE_FACTOR_NETWORK', 1.2);
// ... from this standing in the trust network on (more than, not equal).
define('BCC_TRUST_RATE_NETWORK_ABOVE', 0.8);
// Signed out: at most this many, whatever the action allows.
define('BCC_TRUST_RATE_LIMIT_SIGNED_OUT', 5);
// All signed-in members behind one network together: this many times the limit
// of one of them, and never fewer than MIN.
define('BCC_TRUST_RATE_NETWORK_TIMES', 4);
define('BCC_TRUST_RATE_NETWORK_MIN', 10);

// ======================================================
// REPORTS
// ======================================================
// Pages one member can flag as suspicious in a day. (FlagService)
define('BCC_TRUST_PAGE_FLAGS_PER_DAY', 3);
// A post is hidden on its own from this many credible reports on. The site
// option bcc_autohide_threshold overrides it, 0 switches it off. After staff
// restored a post, it isn't hidden on its own again for this many days.
// (AutoHideService)
define('BCC_TRUST_AUTOHIDE_REPORTS', 3);
define('BCC_TRUST_AUTOHIDE_REST_DAYS', 7);

// ======================================================
// NOTIFICATIONS (§I1)
// ======================================================
// PeepSo's notifications API takes an integer module_id. Each native
// PeepSo module owns a sequential constant (PeepSoGdpr = 10, etc.).
// 9000 puts BCC well clear of the native range without cliff-ing into
// magic-number territory — high enough to spot in queries, low enough
// to stay an INT.
//
// All BCC-emitted notifications carry this module_id. Per-event
// distinction goes on `not_type` (string) — see NotificationType.
define('BCC_NOTIFICATION_MODULE_ID', 9000);

// Default page size for /me/notifications. Tight enough that the
// dropdown surface stays scannable; the Load-more button paginates
// past it. Hard ceiling per request stays at 50 (set in the endpoint).
define('BCC_NOTIFICATION_PAGE_SIZE', 20);

// ======================================================
// CACHE SETTINGS
// ======================================================
define('BCC_TRUST_CACHE_SCORE', 3600);
define('BCC_TRUST_CACHE_USER', 300);
define('BCC_TRUST_CACHE_FRAUD', 300);
define('BCC_TRUST_CACHE_BEHAVIOR', 3600);
define('BCC_TRUST_CACHE_GRAPH', 3600);

// ======================================================
// CLEANUP / RETENTION
// ======================================================
define('BCC_TRUST_CLEANUP_FINGERPRINTS', 90);
define('BCC_TRUST_CLEANUP_PATTERNS', 30);
define('BCC_TRUST_CLEANUP_FRAUD_ANALYSIS', 90);
define('BCC_TRUST_CLEANUP_ACTIVITY', 90);
// The security log leaves the live table after 90 days (archive). After this many
// months its rows are deleted for good; records of staff, page owners, votes and
// disputes stay without their IP address (AuditLogRepository::KEPT_ACTIONS).
// Where the Privacy page names this number, change the two together.
define('BCC_TRUST_CLEANUP_ACTIVITY_MONTHS', 12);
define('BCC_TRUST_CLEANUP_VOTES', 30);
define('BCC_TRUST_CLEANUP_SUSPENSIONS', 30);
// Append-only trust ledgers. score_events both feeds the user view-model's
// "last few changes" (self-page rows) AND serves as audit/debug; resolved
// content_reports are audit/debug. Days. (The legacy reputation_events
// ledger + its horizon were removed in the reputation cutover.)
define('BCC_TRUST_CLEANUP_SCORE_EVENTS', 90);
define('BCC_TRUST_CLEANUP_CONTENT_REPORTS', 90);

// ======================================================
// ADMIN UI SETTINGS
// ======================================================
define('BCC_TRUST_ADMIN_USERS_PER_PAGE', 50);
define('BCC_TRUST_ADMIN_VERIFIED_PER_PAGE', 50);
define('BCC_TRUST_ADMIN_PAGES_LIMIT', 100);
define('BCC_TRUST_ADMIN_ALL_PAGES_LIMIT', 200);
define('BCC_TRUST_ADMIN_USERS_LIMIT', 200);
define('BCC_TRUST_ADMIN_ACTIVITY_LIMIT', 100);
define('BCC_TRUST_ADMIN_FRAUD_LIMIT', 100);
define('BCC_TRUST_ADMIN_DEVICES_LIMIT', 100);
define('BCC_TRUST_ADMIN_ML_LIMIT', 100);
