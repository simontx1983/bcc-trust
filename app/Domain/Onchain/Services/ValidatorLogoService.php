<?php
/**
 * ValidatorLogoService — auto-import a validator's logo into WP media.
 *
 * Two callers, both on the hourly enrichment cron. A chain that answers one
 * request per validator (Cosmos) refreshes a logo right after that read
 * ({@see maybeRefresh()}). Solana has its sources from the daily name read,
 * so it is filled in small batches after the queue
 * ({@see fetchPublished()}). For each it:
 *
 *   1. Resolves a remote image URL via the chain's LogoResolver
 *      (KeybaseLogoResolver for Cosmos `description.identity`,
 *      SolanaValidatorInfoResolver for Solana validator info).
 *   2. Downloads it through the SSRF-hardened transport (ApiRetry →
 *      SafeHttpClient: no redirects, private-IP/metadata blocks, DNS
 *      pinning, size cap) and re-validates the bytes are a real image.
 *   3. Sideloads it into the WP media library and stores the LOCAL url on
 *      the validator row (CardViewService reads it as the lowest-precedence
 *      crest source, so a claimer/manual upload always wins).
 *
 * Design rules:
 *   - Best-effort + non-fatal: a logo miss is cosmetic and must never fail
 *     enrichment. Every failure path swallows + stamps the throttle, except
 *     that a logo server that does not answer does not cost the row a week.
 *   - Throttled: re-resolution at most every RECHECK_INTERVAL so we don't
 *     hammer Keybase. An identity change is picked up within that window.
 *   - Low-trust: validator-info on some chains is unauthenticated-writable;
 *     the auto logo is cosmetic and the claimer override is the trust anchor.
 *     The address and the picture come from strangers: see sideload().
 *   - Staff can remove one ({@see remove()}); it then stays removed until
 *     allowed again.
 *
 * @package BCC\Trust\Onchain\Services
 */

namespace BCC\Trust\Onchain\Services;

use BCC\Core\Log\Logger;
use BCC\Trust\Onchain\Contracts\LogoResolver;
use BCC\Trust\Onchain\Fetchers\SolanaFetcher;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Support\ApiRetry;
use BCC\Core\PeepSo\PeepSoAddPostGuard;

if (!defined('ABSPATH')) {
    exit;
}

final class ValidatorLogoService
{
    /** Re-resolve a logo at most this often once it has been checked. */
    private const RECHECK_INTERVAL = 7 * DAY_IN_SECONDS;

    /**
     * Hard cap on the downloaded image (bytes). Keybase processed uploads
     * are ~360×360 and well under 100 KiB; 1 MiB is generous headroom while
     * keeping a hostile endpoint from OOMing a worker. Hitting the cap is
     * treated as "abnormal → reject" rather than storing a truncated image.
     */
    private const MAX_IMAGE_BYTES = 1_048_576; // 1 MiB

    /**
     * Longest side accepted. The byte cap does not bound this: a small file
     * can unpack to a picture too big to hold in memory.
     */
    private const MAX_SIDE_PIXELS = 4096;

    /** Solana logos fetched per scheduler run, and the time they may take. */
    private const FETCHES_PER_RUN    = 20;
    private const FETCH_TIME_BUDGET  = 60;

    /** @var list<string> Image MIME allowlist (no SVG — XSS surface). */
    private const ALLOWED_MIMES = ['image/png', 'image/jpeg', 'image/webp'];

    /**
     * Resolve + sideload the logo for one validator, subject to the
     * throttle. Never throws.
     *
     * @param int $validatorId wp_bcc_onchain_validators.id
     */
    public static function maybeRefresh(int $validatorId): void
    {
        try {
            self::run($validatorId);
        } catch (LogoServerDown $e) {
            // Not stamped: nothing was checked, so it is due at its next read.
            // The picture's own server is Keybase's too.
            KeybaseLogoResolver::stopAsking($e->getMessage());
        } catch (\Throwable $e) {
            // Defensive backstop — run() already swallows its own failures,
            // but enrichment must never die on a cosmetic logo error.
            Logger::warning('[ValidatorLogoService] unexpected failure', [
                'validator_id' => $validatorId,
                'error'        => $e->getMessage(),
            ]);
        }
    }

    /**
     * Fetch the published logos that are due, a bounded batch per chain, never
     * tried first. Never throws.
     */
    public static function fetchPublished(): void
    {
        try {
            $startedAt = microtime(true);

            foreach (ChainRepository::getActive() as $chain) {
                if ($chain->chain_type !== 'solana') {
                    continue;
                }
                self::fetchForChain((int) $chain->id, $startedAt);
            }
        } catch (\Throwable $e) {
            Logger::warning('[ValidatorLogoService] published logo batch failed', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    private static function fetchForChain(int $chainId, float $startedAt): void
    {
        $sources = SolanaFetcher::publishedLogoSources($chainId);
        if ($sources === []) {
            return;
        }

        $rows = ValidatorRepository::logoFetchCandidates(
            $chainId,
            array_map('strval', array_keys($sources)),
            gmdate('Y-m-d H:i:s', time() - self::RECHECK_INTERVAL),
            self::FETCHES_PER_RUN
        );
        if ($rows === []) {
            return;
        }

        $resolver = new SolanaValidatorInfoResolver($sources);
        $tried    = 0;
        $stored   = 0;

        foreach ($rows as $row) {
            if ((microtime(true) - $startedAt) >= self::FETCH_TIME_BUDGET) {
                break;
            }
            $tried++;
            if (self::fetchRow($row, $resolver)) {
                $stored++;
            }
        }

        Logger::info(sprintf(
            '[Validator logos] chain %d: %d picked, %d tried, %d stored',
            $chainId,
            count($rows),
            $tried,
            $stored
        ));
    }

    /**
     * @param object{id: string, operator_address: string, logo_url: string|null, logo_source_ref: string|null} $row
     * @return bool Whether a new picture was stored.
     */
    private static function fetchRow(object $row, SolanaValidatorInfoResolver $resolver): bool
    {
        $validatorId = (int) $row->id;
        try {
            $remoteUrl = $resolver->resolveImageUrl($row->operator_address);
            if ($remoteUrl === null) {
                ValidatorRepository::markLogoTried($validatorId, $resolver->sourceKey($row->operator_address));
                return false;
            }

            if (!self::needsResideload($row->logo_url, $row->logo_source_ref, $remoteUrl)) {
                ValidatorRepository::markLogoChecked($validatorId);
                return false;
            }

            try {
                $new = self::sideload($remoteUrl, $validatorId);
            } catch (LogoServerDown) {
                // The operator's own server: it waits a week like any failed
                // download, or one that is gone would stay first in line.
                $new = null;
            }
            if ($new === null) {
                // A failed download keeps whatever picture is there.
                ValidatorRepository::markLogoTried($validatorId, $remoteUrl);
                return false;
            }

            self::commitLogo($validatorId, $new, $remoteUrl, $row->logo_url);
            return true;
        } catch (LogoServerDown $e) {
            // Keybase, asked for the name. The name that got no answer rests for
            // a day, so that one Keybase never answers cannot hold up the rest.
            // The names not asked are due again next run, behind the others.
            $restsFor = $e->asked ? DAY_IN_SECONDS : 0;
            ValidatorRepository::markLogoTried(
                $validatorId,
                $resolver->sourceKey($row->operator_address),
                gmdate('Y-m-d H:i:s', time() - self::RECHECK_INTERVAL + $restsFor)
            );
            return false;
        } catch (\Throwable $e) {
            Logger::warning('[ValidatorLogoService] unexpected failure', [
                'validator_id' => $validatorId,
                'error'        => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Staff take-down of one validator's automatic logo: the row stops showing
     * it at once, the file is deleted, and nothing fetches it again.
     *
     * @return string 'removed', 'removed_file_kept' or 'not_found'
     */
    public static function remove(int $validatorId): string
    {
        $state = ValidatorRepository::getLogoState($validatorId);
        if ($state === null || !ValidatorRepository::removeLogo($validatorId)) {
            return 'not_found';
        }

        $previous = is_string($state->logo_url ?? null) ? (string) $state->logo_url : '';
        if ($previous === '') {
            return 'removed';
        }

        $local = (string) \BCC\Trust\Onchain\Support\LocalUploadUrl::rebase($previous);

        return self::deleteReplacedLogo($validatorId, $local) ? 'removed' : 'removed_file_kept';
    }

    /**
     * Undo a take-down and try to fetch the logo again straight away.
     *
     * @return string 'restored', 'allowed' (nothing could be fetched now; a
     *                later run tries again) or 'not_found'
     */
    public static function allow(int $validatorId): string
    {
        if (!ValidatorRepository::allowLogo($validatorId)) {
            return 'not_found';
        }

        $state = ValidatorRepository::getLogoState($validatorId);
        if ($state === null) {
            return 'not_found';
        }

        $chain = ChainRepository::getById((int) $state->chain_id);
        if ($chain !== null && $chain->chain_type === 'solana') {
            // Without the published sources there is nothing to try yet, and
            // nothing to record: the row stays first in line.
            $sources = SolanaFetcher::publishedLogoSources((int) $chain->id);
            if ($sources !== []) {
                self::fetchRow((object) [
                    'id'               => (string) $validatorId,
                    'operator_address' => $state->operator_address,
                    'logo_url'         => null,
                    'logo_source_ref'  => null,
                ], new SolanaValidatorInfoResolver($sources));
            }
        } else {
            self::maybeRefresh($validatorId);
        }

        $after = ValidatorRepository::getLogoState($validatorId);

        return $after !== null && is_string($after->logo_url ?? null) && $after->logo_url !== ''
            ? 'restored'
            : 'allowed';
    }

    private static function run(int $validatorId): void
    {
        $state = ValidatorRepository::getLogoState($validatorId);
        if ($state === null) {
            return;
        }

        // Removed by staff: nothing to do until it is allowed again.
        if (($state->logo_source_ref ?? null) === ValidatorRepository::LOGO_REMOVED_REF) {
            return;
        }

        // ── Throttle ─────────────────────────────────────────────────────
        if (!self::isDue($state->logo_checked_at ?? null)) {
            return;
        }

        $identity = is_string($state->identity ?? null) ? trim((string) $state->identity) : '';
        if ($identity === '') {
            // Nothing to resolve from — stamp so we don't re-check hot.
            ValidatorRepository::markLogoChecked($validatorId);
            return;
        }

        $resolver = self::resolverFor();
        $remoteUrl = $resolver->resolveImageUrl($identity);
        if ($remoteUrl === null) {
            ValidatorRepository::markLogoChecked($validatorId);
            return;
        }

        // Source unchanged AND we already have a WORKING local copy → just
        // re-stamp. See needsResideload(): a stored logo on another host or
        // with its file gone is re-downloaded even when the source is the same.
        $storedUrl = is_string($state->logo_url ?? null) ? (string) $state->logo_url : null;
        $sourceRef = is_string($state->logo_source_ref ?? null) ? (string) $state->logo_source_ref : null;
        if (!self::needsResideload($storedUrl, $sourceRef, $remoteUrl)) {
            ValidatorRepository::markLogoChecked($validatorId);
            return;
        }

        $new = self::sideload($remoteUrl, $validatorId);
        if ($new === null) {
            Logger::warning('[ValidatorLogoService] sideload produced no local URL', [
                'validator_id' => $validatorId,
            ]);
            ValidatorRepository::markLogoChecked($validatorId);
            return;
        }

        $previous = is_string($state->logo_url ?? null) ? (string) $state->logo_url : null;
        self::commitLogo($validatorId, $new, $remoteUrl, $previous);
    }

    /**
     * Point the validator at the newly sideloaded logo, then drop the media
     * it replaced (F-42).
     *
     * A logo change used to sideload a NEW attachment and leave the old one
     * in the media library forever: every Keybase avatar change on every
     * validator accumulated another orphaned image. And a failed row update
     * left the new upload orphaned instead. Now:
     *   - row update fails → delete the NEW attachment (nothing points at it);
     *   - row update succeeds → delete the PREVIOUS auto-logo attachment,
     *     only if it is provably one this service created for this
     *     validator (see deleteReplacedLogo()).
     *
     * @param array{id: int, url: string} $new
     */
    private static function commitLogo(int $validatorId, array $new, string $remoteUrl, ?string $previousUrl): void
    {
        if (!ValidatorRepository::setLogo($validatorId, $new['url'], $remoteUrl)) {
            wp_delete_attachment($new['id'], true);
            Logger::warning('[ValidatorLogoService] logo row update failed; new upload removed', [
                'validator_id' => $validatorId,
            ]);
            return;
        }

        if ($previousUrl !== null && $previousUrl !== '' && $previousUrl !== $new['url']) {
            self::deleteReplacedLogo($validatorId, $previousUrl);
        }
    }

    /**
     * Delete the attachment behind a replaced auto-logo URL — but ONLY when
     * it is one this service sideloaded for THIS validator: its file is
     * `validator-{id}-logo.<ext>` (WP may append `-N` on a name clash) and
     * it has no parent post. A URL that resolves to anything else — a
     * claimer's own upload, a page thumbnail, a foreign or external URL —
     * is left alone.
     */
    private static function deleteReplacedLogo(int $validatorId, string $previousUrl): bool
    {
        $attachmentId = (int) attachment_url_to_postid($previousUrl);
        if ($attachmentId <= 0) {
            return false;
        }

        $file = (string) get_attached_file($attachmentId);
        $post = get_post($attachmentId);
        // WordPress renames a large or rotated upload `-scaled` / `-rotated`.
        $ours = preg_match('/^validator-' . $validatorId . '-logo(-\d+)?(-scaled|-rotated)?\.(png|jpe?g|webp)$/i', basename($file)) === 1
            && $post instanceof \WP_Post
            && $post->post_type === 'attachment'
            && (int) $post->post_parent === 0;

        if (!$ours) {
            return false;
        }

        wp_delete_attachment($attachmentId, true);
        return true;
    }

    /**
     * Whether a validator's logo must be (re-)downloaded.
     *
     * Skipped ONLY when the Keybase source is unchanged AND the stored URL is
     * on this site's upload baseurl AND its file exists. The old check skipped
     * whenever any logo_url existed, so a URL carried in from another host
     * (the 2026-11-12 staging-restore incident: broken logos) or a file
     * that had gone missing never healed itself.
     *
     * @param array{baseurl?: string, basedir?: string}|null $uploadDir test seam; defaults to wp_upload_dir()
     */
    public static function needsResideload(?string $storedUrl, ?string $sourceRef, string $remoteUrl, ?array $uploadDir = null): bool
    {
        if ($storedUrl === null || $storedUrl === '' || $remoteUrl !== $sourceRef) {
            return true;
        }
        return !\BCC\Trust\Onchain\Support\LocalUploadUrl::isCurrentAndPresent($storedUrl, $uploadDir);
    }

    /**
     * Select the logo resolver. Phase 1 has a single Keybase resolver
     * gated by the 16-hex identity format, so Cosmos identities resolve
     * and everything else returns null. Phase 2 (Solana validator-info)
     * introduces chain-keyed selection here.
     */
    private static function resolverFor(): LogoResolver
    {
        return new KeybaseLogoResolver();
    }

    /**
     * Download + validate + sideload a remote image into WP media. Returns
     * the new attachment's id and local URL, or null on any failure. SSRF defence is
     * inherited from ApiRetry → SafeHttpClient (no redirects, private-IP
     * + metadata blocks, DNS pinning, size cap); on top we re-validate the
     * bytes are a real, allowlisted, fully-decodable image no larger than
     * MAX_SIDE_PIXELS a side. The request names no site: the address may be
     * anybody's server.
     *
     * @return array{id: int, url: string}|null
     * @throws LogoServerDown When the download got no answer.
     */
    private static function sideload(string $remoteUrl, int $validatorId): ?array
    {
        // No retry: a failed download is tried again at the next check.
        $resp = ApiRetry::get(
            $remoteUrl,
            [
                'timeout'             => 8,
                'limit_response_size' => self::MAX_IMAGE_BYTES,
                'user-agent'          => 'bcc-logo-fetch',
            ],
            ['label' => 'Validator logo download', 'max_retries' => 0]
        );

        $resp = LogoServerDown::unlessAnswered($resp);
        if ((int) wp_remote_retrieve_response_code($resp) !== 200) {
            return null;
        }

        $body = wp_remote_retrieve_body($resp);
        if (!is_string($body) || $body === '') {
            return null;
        }
        // At/over the cap means the transfer was clipped → possibly a
        // truncated image. Reject rather than store a corrupt file.
        if (strlen($body) >= self::MAX_IMAGE_BYTES) {
            return null;
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $tmp = wp_tempnam('bcc-validator-logo');
        if (!is_string($tmp) || $tmp === '') {
            return null;
        }

        $written = file_put_contents($tmp, $body);
        if ($written === false) {
            @unlink($tmp);
            return null;
        }

        // Primary validation: the real MIME from image content (rejects
        // non-images, polyglots, and truncations that aren't decodable).
        // Reads the header only, so the size is known before anything decodes.
        $dims = @getimagesize($tmp);
        if ($dims === false || $dims[0] <= 0 || $dims[1] <= 0
            || $dims[0] > self::MAX_SIDE_PIXELS || $dims[1] > self::MAX_SIDE_PIXELS
        ) {
            @unlink($tmp);
            return null;
        }
        $mime = $dims['mime'];
        if (!in_array($mime, self::ALLOWED_MIMES, true)) {
            @unlink($tmp);
            return null;
        }

        // A good header does not make a picture: it has to decode.
        if (is_wp_error(wp_get_image_editor($tmp, ['mime_type' => $mime]))) {
            @unlink($tmp);
            return null;
        }

        // The extension is derived from the content MIME, never the URL.
        $ext = self::extensionForMime($mime);

        // Defense-in-depth: WP's own finfo+extension check must agree. It
        // needs a filename WITH an extension — an extension-less name makes
        // wp_check_filetype_and_ext return type=false and rejects every file.
        $check  = wp_check_filetype_and_ext($tmp, "logo.{$ext}");
        $wpMime = isset($check['type']) && is_string($check['type']) ? $check['type'] : '';
        if ($wpMime !== $mime) {
            @unlink($tmp);
            return null;
        }

        $fileArray = [
            'name'     => "validator-{$validatorId}-logo.{$ext}",
            'tmp_name' => $tmp,
        ];

        // post_parent 0 — the attachment isn't a child of the validator page;
        // its URL is stored on the validator row, not pinned as a thumbnail
        // (a claimer's set_post_thumbnail would otherwise outrank the auto
        // logo at view time, which is exactly the precedence we want).
        // ⚠ F-361 — `media_handle_sideload()` calls `wp_insert_attachment()`
        // (wp-admin/includes/media.php:64), which returns `wp_insert_post()`,
        // so it reaches the action two hops down. Wrapped for the INVARIANT:
        // this runs from cron / an admin action, so no member's request is in
        // flight, but a reachability judgment is exactly what the guard
        // exists to replace.
        // The title is ours: WordPress would otherwise take it from the text
        // embedded in the stranger's file.
        $attachmentId = PeepSoAddPostGuard::pinOnly(
            [],
            static fn () => media_handle_sideload($fileArray, 0, null, [
                'post_title'   => "Validator {$validatorId} logo",
                'post_content' => '',
                'post_excerpt' => '',
            ])
        );

        if (is_wp_error($attachmentId)) {
            @unlink($tmp);
            return null;
        }

        $url = wp_get_attachment_url((int) $attachmentId);
        if (!is_string($url) || $url === '') {
            wp_delete_attachment((int) $attachmentId, true); // unusable without a URL
            return null;
        }
        return ['id' => (int) $attachmentId, 'url' => $url];
    }

    private static function extensionForMime(string $mime): string
    {
        return match ($mime) {
            'image/png'  => 'png',
            'image/webp' => 'webp',
            default      => 'jpg',
        };
    }

    /**
     * Due when never checked, or last check older than RECHECK_INTERVAL.
     * Stored timestamps are UTC `Y-m-d H:i:s`.
     */
    private static function isDue(?string $logoCheckedAt): bool
    {
        if ($logoCheckedAt === null || $logoCheckedAt === '') {
            return true;
        }
        $checked = strtotime($logoCheckedAt . ' UTC');
        if ($checked === false) {
            return true;
        }
        return (time() - $checked) >= self::RECHECK_INTERVAL;
    }
}
