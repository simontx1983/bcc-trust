<?php

declare(strict_types=1);

/**
 * WordPress's request and response, for SendOnceIntegrationTest. Loaded
 * before member-ban-integration-stubs.php, whose response keeps no headers,
 * from setUp() of a separate-process class, never at file scope.
 */

/** A new request: everything cached about members is gone, kept answers stay. */
$GLOBALS['bcc_itest_cache_new_request'] = static function (): void {
    $GLOBALS['__bcc_test_object_cache'] = array_intersect_key($GLOBALS['__bcc_test_object_cache'], ['bcc_trust:send_once' => true]);
};

function get_current_user_id(): int
{
    return (int) $GLOBALS['bcc_itest_user'];
}

class WP_REST_Response
{
    /** @param array<string, string> $headers */
    public function __construct(private mixed $data = null, private int $status = 200, private array $headers = [])
    {
    }

    public function get_data(): mixed
    {
        return $this->data;
    }

    public function get_status(): int
    {
        return $this->status;
    }

    /** @return array<string, string> */
    public function get_headers(): array
    {
        return $this->headers;
    }

    public function header(string $key, string $value): void
    {
        $this->headers[$key] = $value;
    }
}

function rest_ensure_response(mixed $response): mixed
{
    return $response instanceof WP_Error || $response instanceof WP_REST_Response ? $response : new WP_REST_Response($response);
}

final class WP_REST_Request
{
    /** @param array<string, mixed> $params */
    public function __construct(private string $method, private string $route, private array $params = [])
    {
    }

    public function get_method(): string
    {
        return $this->method;
    }

    public function get_route(): string
    {
        return $this->route;
    }

    public function get_param(string $key): mixed
    {
        return $this->params[$key] ?? null;
    }

    /** @return array<string, mixed> */
    public function get_params(): array
    {
        return $this->params;
    }

    /** @return array<string, mixed> */
    public function get_file_params(): array
    {
        return [];
    }
}
