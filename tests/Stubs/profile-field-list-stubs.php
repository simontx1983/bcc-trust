<?php
/**
 * PeepSo's profile fields, as far as MyProfileFieldsEndpoint reads them: a
 * field is found by its name or its post number, and its key carries the
 * prefix. Load before suspension-gate-stubs.php and only in a separate
 * process.
 */

declare(strict_types=1);

final class WP_REST_Request
{
    /** @param array<string, mixed> $params */
    public function __construct(private array $params = [])
    {
    }

    public function get_param(string $key): mixed
    {
        return $this->params[$key] ?? null;
    }

    public function has_param(string $key): bool
    {
        return array_key_exists($key, $this->params);
    }
}

function sanitize_text_field(string $text): string
{
    return trim($text);
}

function get_option(string $name, mixed $default = false): mixed
{
    return $default;
}

class PeepSoField
{
    /** @var array<int, string> post number => name */
    public static array $catalogue = [];
    /** @var list<string> what was written */
    public static array $writes = [];

    public string $key;
    public string $title;
    public string $desc = '';
    public int $published = 1;
    public string $data_type = 'string';
    public mixed $value = '';
    public int $acc = 20;
    public object $meta;
    /** @var array<string, string> */
    public array $validation_errors = [];

    public function __construct(string $name)
    {
        $this->key   = 'peepso_user_field_' . $name;
        $this->title = $name;
        $this->meta  = (object) [];
    }

    public static function get_field_by_id(int|string $id, ?int $userId = null): self|false
    {
        $name = is_numeric($id) ? (self::$catalogue[(int) $id] ?? null) : (in_array(strtolower($id), self::$catalogue, true) ? strtolower($id) : null);

        return $name === null ? false : new self($name);
    }

    public static function user_meta_key_trim(string $key): string
    {
        return str_ireplace('peepso_user_field_', '', $key);
    }

    public function prop(string $key, ?string $key1 = null): mixed
    {
        return null;
    }

    public function save(mixed $value, bool $validateOnly = false): bool
    {
        self::$writes[] = $this->key;
        return true;
    }

    public function save_acc(int $acc): void
    {
        self::$writes[] = $this->key . '_acc';
    }
}

final class PeepSoProfileFields
{
    /** @var array<string, int> */
    public array $profile_fields_stats = ['filled_all' => 1, 'fields_all' => 3, 'completeness' => 33];

    /** @param array<mixed> $args */
    public function load_fields(array $args, string $context): void
    {
    }

    /** @return list<PeepSoField> */
    public function get_fields(): array
    {
        return array_map(static fn (string $name): PeepSoField => new PeepSoField($name), array_values(PeepSoField::$catalogue));
    }
}

final class PeepSoUser
{
    public PeepSoProfileFields $profile_fields;

    public static function get_instance(int $userId): self
    {
        $user                 = new self();
        $user->profile_fields = new PeepSoProfileFields();

        return $user;
    }
}
