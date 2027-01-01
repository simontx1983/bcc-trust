<?php
/**
 * PostViewAudienceIntegrationTest only, in its separate processes: the
 * request's user and the two REST classes the endpoint names.
 *
 * ⚠ Load it before moderation-integration-stubs.php, whose
 * get_current_user_id() is always 0.
 *
 * Fixture: $GLOBALS['__bcc_test_viewer'] = int, the request's user.
 */

declare(strict_types=1);

function get_current_user_id(): int
{
    return (int) ($GLOBALS['__bcc_test_viewer'] ?? 0);
}

final class WP_REST_Request
{
    /** @param array<string, mixed> $params */
    public function __construct(private array $params)
    {
    }

    public function get_param(string $key): mixed
    {
        return $this->params[$key] ?? null;
    }
}

final class WP_REST_Response
{
    public function __construct(public mixed $data = null, public int $status = 200)
    {
    }

    public function header(string $key, string $value): void
    {
    }
}
