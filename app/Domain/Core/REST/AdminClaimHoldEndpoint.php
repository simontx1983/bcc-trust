<?php

declare(strict_types=1);

namespace BCC\Trust\Core\REST;

use BCC\Trust\Core\REST\AdminValidatorWriteEndpoint as Answers;
use BCC\Trust\Core\Services\AdminClaimHoldReadService;
use BCC\Trust\Core\Support\BearerAuth;
use BCC\Trust\Onchain\Services\ClaimHoldService;
use BCC\Trust\Onchain\Services\ValidatorStepUpService;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Admin-only transport for {@see ClaimHoldService}: the state of one page,
 * every running hold, and setting or ending one behind password and code.
 * Answers and step-up rules are those of {@see AdminValidatorWriteEndpoint}.
 *
 * @phpstan-import-type HoldFields from ClaimHoldService
 */
final class AdminClaimHoldEndpoint
{
    public static function register(): void
    {
        $instance = new self();

        register_rest_route('bcc/v1', '/admin/claim-holds', [
            'methods' => WP_REST_Server::READABLE,
            'callback' => [$instance, 'index'],
            'permission_callback' => [BearerAuth::class, 'requireAdmin'],
        ]);

        register_rest_route('bcc/v1', '/admin/validator-pages/(?P<pageId>\d+)/claim-hold', [
            'methods' => WP_REST_Server::READABLE,
            'callback' => [$instance, 'show'],
            'permission_callback' => [BearerAuth::class, 'requireAdmin'],
        ]);

        register_rest_route('bcc/v1', '/admin/validator-pages/(?P<pageId>\d+)/claim-hold', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => [$instance, 'set'],
            'permission_callback' => [BearerAuth::class, 'requireAdmin'],
        ]);

        register_rest_route('bcc/v1', '/admin/validator-pages/(?P<pageId>\d+)/claim-hold/step-up', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => [$instance, 'start'],
            'permission_callback' => [BearerAuth::class, 'requireAdmin'],
        ]);

        register_rest_route('bcc/v1', '/admin/validator-pages/(?P<pageId>\d+)/claim-hold/end', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => [$instance, 'end'],
            'permission_callback' => [BearerAuth::class, 'requireAdmin'],
        ]);
    }

    public function index(): WP_REST_Response
    {
        if (($gate = Answers::adminGate()) !== null) {
            return $gate;
        }
        try {
            return Answers::ok(AdminClaimHoldReadService::all());
        } catch (\Throwable) {
            return Answers::unavailable();
        }
    }

    public function show(WP_REST_Request $request): WP_REST_Response
    {
        if (($gate = Answers::adminGate()) !== null) {
            return $gate;
        }
        $pageId = Answers::routeId($request, 'pageId');
        if ($pageId === null) {
            return Answers::invalid('pageId');
        }
        try {
            $state = AdminClaimHoldReadService::state($pageId, get_current_user_id());

            return $state === null ? Answers::notFound() : Answers::ok($state);
        } catch (\Throwable) {
            return Answers::unavailable();
        }
    }

    /** Password checked and code sent, bound to exactly these fields. */
    public function start(WP_REST_Request $request): WP_REST_Response
    {
        [$pageId, $body, $refused] = self::opened($request);
        if ($refused !== null) {
            return $refused;
        }
        $action = $body['action'] ?? null;
        if ($action !== ClaimHoldService::HOLD && $action !== ClaimHoldService::END) {
            return Answers::invalid('action');
        }
        $credential = Answers::credentialRequest($body);
        if ($credential instanceof WP_REST_Response) {
            return $credential;
        }
        $staffId = get_current_user_id();
        try {
            if ($action === ClaimHoldService::HOLD) {
                $fields = self::fields($body);
                if ($fields instanceof WP_REST_Response) {
                    return $fields;
                }
                $prepared = ClaimHoldService::prepare($staffId, $pageId, $fields);
                if (!$prepared['ok']) {
                    return Answers::failure($prepared);
                }
                $digest = $prepared['plan']['digest'];
            } else {
                $ending = self::ending($body);
                if ($ending instanceof WP_REST_Response) {
                    return $ending;
                }
                if (ClaimHoldService::endable($pageId, $ending['hold_id']) === null) {
                    return Answers::failure(['reason' => 'hold_ended']);
                }
                $digest = ClaimHoldService::endDigest($ending['hold_id'], $ending['reason']);
            }
            $result = ValidatorStepUpService::start($credential, $staffId, $action, $pageId, 0, $digest);

            return $result['ok']
                ? Answers::ok(['step_up_id' => $result['step_up_id'], 'expires_in' => $result['expires_in'], 'resend_after' => $result['resend_after']])
                : Answers::failure($result);
        } catch (\Throwable) {
            return Answers::unavailable();
        }
    }

    public function set(WP_REST_Request $request): WP_REST_Response
    {
        [$pageId, $body, $refused] = self::opened($request);
        if ($refused !== null) {
            return $refused;
        }
        $proof = Answers::proof($body);
        if ($proof instanceof WP_REST_Response) {
            return $proof;
        }
        $fields = self::fields($body);
        if ($fields instanceof WP_REST_Response) {
            return $fields;
        }

        return self::written($proof, static fn (): array => ClaimHoldService::set(get_current_user_id(), $pageId, $fields, $proof['step_up_id'], $proof['code']));
    }

    public function end(WP_REST_Request $request): WP_REST_Response
    {
        [$pageId, $body, $refused] = self::opened($request);
        if ($refused !== null) {
            return $refused;
        }
        $proof = Answers::proof($body);
        if ($proof instanceof WP_REST_Response) {
            return $proof;
        }
        $ending = self::ending($body);
        if ($ending instanceof WP_REST_Response) {
            return $ending;
        }

        return self::written($proof, static fn (): array => ClaimHoldService::end(get_current_user_id(), $pageId, $ending['hold_id'], $ending['reason'], $proof['step_up_id'], $proof['code']));
    }

    /**
     * @param array{step_up_id: string, code: string} $proof
     * @param callable(): array<string, mixed> $write
     */
    private static function written(array $proof, callable $write): WP_REST_Response
    {
        try {
            $result = $write();

            return $result['ok'] === true
                ? Answers::ok(['mail_sent' => $result['mail_sent']])
                : Answers::failure($result, $proof['step_up_id']);
        } catch (\Throwable) {
            return Answers::unavailable();
        }
    }

    /**
     * The gate, the page and the JSON body; or the refusal.
     *
     * @return array{0: int, 1: array<mixed>, 2: WP_REST_Response|null}
     */
    private static function opened(WP_REST_Request $request): array
    {
        $gate   = Answers::adminGate();
        $pageId = Answers::routeId($request, 'pageId');
        $body   = $request->get_json_params();
        if ($gate !== null || $pageId === null || !is_array($body)) {
            return [0, [], $gate ?? Answers::invalid('pageId')];
        }

        return [$pageId, $body, null];
    }

    /**
     * Only the types are checked here; the service checks what they say.
     *
     * @param array<mixed> $body
     * @return HoldFields|WP_REST_Response
     */
    private static function fields(array $body): array|WP_REST_Response
    {
        $fields = ['source' => '', 'named_address' => '', 'note' => '', 'owner_yes' => ''];
        foreach (array_keys($fields) as $name) {
            $value = $body[$name] ?? '';
            if (!is_string($value)) {
                return Answers::invalid($name);
            }
            $fields[$name] = $value;
        }

        return $fields;
    }

    /**
     * @param array<mixed> $body
     * @return array{hold_id: int, reason: string}|WP_REST_Response
     */
    private static function ending(array $body): array|WP_REST_Response
    {
        $holdId = $body['hold_id'] ?? null;
        if (!is_int($holdId) || $holdId <= 0) {
            return Answers::invalid('hold_id');
        }
        $reason = $body['reason'] ?? null;
        if (!Answers::text($reason, ClaimHoldService::MAX_NOTE)) {
            return Answers::invalid('reason');
        }

        return ['hold_id' => $holdId, 'reason' => (string) $reason];
    }
}
