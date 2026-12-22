<?php
/**
 * OAuth link state, parked result and return ticket (GitHub and X).
 *
 * The provider redirects the browser to the WordPress callback with no
 * bearer, so the callback cannot bind a result to a member by itself. It
 * parks the exchanged result under the member the state names, and hands the
 * returning browser a one-time ticket (in a URL fragment). `complete` then
 * needs BOTH the member's bearer and that ticket.
 *
 *   state   random, stored only as sha256 with an expiry (10 min). Consumed by
 *           ONE conditional delete on a match; a state that does not match
 *           deletes nothing (an outsider guessing a member id cannot cancel
 *           that member's link in progress); only a match or the expiry removes it.
 *   parked  the exchanged result: tokens and the provider profile encrypted
 *           (fails closed when the key is missing), and sha256(ticket). 5 minutes.
 *           Claimed by ONE conditional delete that must affect exactly one row.
 *   ticket  32 random bytes as hex, minted here, never stored raw, never
 *           logged, never returned by any API.
 *
 * Shared by both providers; the provider only changes the key names.
 *
 * @package BCC\Trust\Core\Services
 */

namespace BCC\Trust\Core\Services;

use BCC\Trust\Core\Exceptions\OAuthLinkException;
use BCC\Trust\Core\Repositories\OAuthLinkRepository;
use BCC\Trust\Core\Support\Encryption;

if (!defined('ABSPATH')) {
    exit;
}

final class OAuthLinkState
{
    public const STATE_TTL   = 600;
    public const PENDING_TTL = 300;

    /** Bound for one daily purge run. */
    private const PURGE_LIMIT = 500;

    private const PROVIDERS = ['github', 'x'];

    private OAuthLinkRepository $repo;

    /** @var \Closure(): int */
    private \Closure $now;

    public function __construct(?OAuthLinkRepository $repo = null, ?\Closure $now = null)
    {
        $this->repo = $repo ?? new OAuthLinkRepository();
        $this->now  = $now ?? static fn (): int => time();
    }

    /**
     * Start a link: mint a state for $userId. Starting wipes any result
     * still parked for this member and any earlier state.
     *
     * @param string|null $origin   allowed frontend origin to return to (never a path)
     * @param string|null $verifier PKCE code verifier to carry to the callback (X)
     * @return string the raw state, `bcc_<provider>_<userId>_<32 hex>`
     */
    public function mint(string $provider, int $userId, ?string $origin = null, ?string $verifier = null): string
    {
        $this->assertProvider($provider);
        if ($userId <= 0) {
            throw new OAuthLinkException(OAuthLinkException::ERROR);
        }

        $state = "bcc_{$provider}_{$userId}_" . bin2hex(random_bytes(16));
        $this->repo->delete($userId, $this->pendingKey($provider));
        $this->repo->put($userId, $this->stateKey($provider), $this->encode([
            'h'   => hash('sha256', $state),
            'exp' => ($this->now)() + self::STATE_TTL,
            'o'   => $origin,
            'v'   => $verifier,
        ]));
        return $state;
    }

    /**
     * Consume a state at the callback.
     *
     * @return array{user_id:int, origin:?string, verifier:?string}|null null on any mismatch
     */
    public function consumeState(string $provider, string $state): ?array
    {
        $this->assertProvider($provider);
        if (!preg_match('/^bcc_' . $provider . '_(\d{1,18})_([a-f0-9]{32})$/', $state, $m)) {
            return null;
        }
        $userId = (int) $m[1];
        $row    = $this->repo->get($userId, $this->stateKey($provider));
        if ($row === null) {
            return null;
        }
        $rec = $this->decode($row['value']);
        if ($rec === null || !isset($rec['h'], $rec['exp']) || !is_string($rec['h'])) {
            return null;
        }
        if (($this->now)() > (int) $rec['exp']) {
            // Expiry is the one reason a state is removed without a match.
            $this->repo->claim($row['id'], $row['value']);
            return null;
        }
        // Both sides are 64 hex chars: equal length, so hash_equals is exact.
        if (!hash_equals($rec['h'], hash('sha256', $state))) {
            return null;
        }
        if (!$this->repo->claim($row['id'], $row['value'])) {
            return null; // a concurrent callback won
        }
        return [
            'user_id'  => $userId,
            'origin'   => isset($rec['o']) && is_string($rec['o']) && $rec['o'] !== '' ? $rec['o'] : null,
            'verifier' => isset($rec['v']) && is_string($rec['v']) && $rec['v'] !== '' ? $rec['v'] : null,
        ];
    }

    /**
     * Park an exchanged result for $userId and mint the ticket for it.
     *
     * @param array{access_token:string, refresh_token:?string, expires_in:?int, profile:array<string, mixed>} $result
     * @return string the raw ticket (64 hex), to be handed to the returning browser only
     * @throws OAuthLinkException UNAVAILABLE when the token cannot be encrypted
     */
    public function park(string $provider, int $userId, array $result): string
    {
        $this->assertProvider($provider);

        try {
            $access  = Encryption::encryptStrict($result['access_token']);
            $refresh = ($result['refresh_token'] ?? null) !== null && $result['refresh_token'] !== ''
                ? Encryption::encryptStrict($result['refresh_token'])
                : null;
            // The provider profile can hold an email and organisations: it is
            // encrypted with the tokens, never parked in clear.
            $profile = Encryption::encryptStrict($this->encode($result['profile']));
        } catch (\RuntimeException $e) {
            throw new OAuthLinkException(OAuthLinkException::UNAVAILABLE);
        }

        $ticket = bin2hex(random_bytes(32));
        $this->repo->put($userId, $this->pendingKey($provider), $this->encode([
            'h'   => hash('sha256', $ticket),
            'exp' => ($this->now)() + self::PENDING_TTL,
            'at'  => $access,
            'rt'  => $refresh,
            'ei'  => $result['expires_in'] ?? null,
            'pf'  => $profile,
        ]));
        return $ticket;
    }

    /**
     * Claim the parked result for $userId with $ticket.
     *
     * A wrong or malformed ticket fails and deletes NOTHING (a 256-bit ticket
     * cannot be guessed, and deleting on a mismatch would let a stray request
     * destroy the member's own pending result). Expiry removes the record.
     * The claim itself is one conditional delete that must affect one row.
     *
     * @return array{access_token:string, refresh_token:?string, expires_in:?int, profile:array<string, mixed>}
     * @throws OAuthLinkException
     */
    public function claim(string $provider, int $userId, string $ticket): array
    {
        $this->assertProvider($provider);

        $row = $this->repo->get($userId, $this->pendingKey($provider));
        if ($row === null) {
            throw new OAuthLinkException(OAuthLinkException::NO_PENDING);
        }
        $rec = $this->decode($row['value']);
        if ($rec === null || !isset($rec['h'], $rec['exp'], $rec['at'], $rec['pf']) || !is_string($rec['h']) || !is_string($rec['pf'])) {
            $this->repo->claim($row['id'], $row['value']);
            throw new OAuthLinkException(OAuthLinkException::NO_PENDING);
        }
        if (($this->now)() > (int) $rec['exp']) {
            $this->repo->claim($row['id'], $row['value']);
            throw new OAuthLinkException(OAuthLinkException::NO_PENDING);
        }
        if (!preg_match('/^[a-f0-9]{64}$/', $ticket) || !hash_equals($rec['h'], hash('sha256', $ticket))) {
            throw new OAuthLinkException(OAuthLinkException::INVALID_TICKET);
        }
        if (!$this->repo->claim($row['id'], $row['value'])) {
            throw new OAuthLinkException(OAuthLinkException::NO_PENDING);
        }

        $access = Encryption::decrypt((string) $rec['at']);
        if ($access === '') {
            throw new OAuthLinkException(OAuthLinkException::UNAVAILABLE);
        }
        $refresh = isset($rec['rt']) && is_string($rec['rt']) && $rec['rt'] !== ''
            ? Encryption::decrypt($rec['rt'])
            : '';

        $profile = json_decode(Encryption::decrypt($rec['pf']), true);
        if (!is_array($profile)) {
            throw new OAuthLinkException(OAuthLinkException::UNAVAILABLE);
        }
        /** @var array<string, mixed> $profile */
        return [
            'access_token'  => $access,
            'refresh_token' => $refresh !== '' ? $refresh : null,
            'expires_in'    => isset($rec['ei']) && is_numeric($rec['ei']) ? (int) $rec['ei'] : null,
            'profile'       => $profile,
        ];
    }

    /** Drop whatever is parked for this member (refused or abandoned). */
    public function discard(string $provider, int $userId): void
    {
        $this->assertProvider($provider);
        $this->repo->delete($userId, $this->pendingKey($provider));
    }

    /**
     * Lazy cleanup for one member: remove an expired state or parked result.
     * Called from the status read so an abandoned flow does not leave an
     * encrypted token in user meta for weeks.
     */
    public function discardExpired(string $provider, int $userId): void
    {
        $this->assertProvider($provider);
        foreach ([$this->stateKey($provider), $this->pendingKey($provider)] as $key) {
            $row = $this->repo->get($userId, $key);
            if ($row === null) {
                continue;
            }
            $rec = $this->decode($row['value']);
            if ($rec === null || ($this->now)() > (int) ($rec['exp'] ?? 0)) {
                $this->repo->claim($row['id'], $row['value']);
            }
        }
    }

    /**
     * Daily purge: bounded sweep of expired or unreadable records, both providers.
     *
     * @return int rows removed
     */
    public function purgeExpired(): int
    {
        $keys = [];
        foreach (self::PROVIDERS as $provider) {
            $keys[] = $this->stateKey($provider);
            $keys[] = $this->pendingKey($provider);
        }
        $removed = 0;
        foreach ($this->repo->listByKeys($keys, self::PURGE_LIMIT) as $row) {
            $rec = $this->decode($row['value']);
            if ($rec === null || ($this->now)() > (int) ($rec['exp'] ?? 0)) {
                if ($this->repo->claim($row['id'], $row['value'])) {
                    $removed++;
                }
            }
        }
        return $removed;
    }

    public static function stateKeyFor(string $provider): string
    {
        return "_bcc_{$provider}_link_state";
    }

    private function stateKey(string $provider): string
    {
        return self::stateKeyFor($provider);
    }

    private function pendingKey(string $provider): string
    {
        return "_bcc_{$provider}_link_pending";
    }

    private function assertProvider(string $provider): void
    {
        if (!in_array($provider, self::PROVIDERS, true)) {
            throw new OAuthLinkException(OAuthLinkException::ERROR);
        }
    }

    /** @param array<string, mixed> $record */
    private function encode(array $record): string
    {
        $json = json_encode($record);
        if ($json === false) {
            throw new OAuthLinkException(OAuthLinkException::ERROR);
        }
        return $json;
    }

    /** @return array<string, mixed>|null */
    private function decode(string $json): ?array
    {
        $rec = json_decode($json, true);
        return is_array($rec) ? $rec : null;
    }
}
