<?php
/**
 * PeepSoField's write path, as in PeepSo's classes/fields/field.php: save()
 * turns the text of an 'array' field into its array (as fieldlocation.php
 * does), validates, hands the value to set_user_field() and announces it;
 * set_user_field() treats an unchanged value as saved, and a core field goes
 * to wp_update_user(), which takes one level of backslashes off.
 *
 * Needs wp-user-meta-stubs.php first. Load only in a separate process.
 */

declare(strict_types=1);

function do_action(string $hook, mixed ...$args): void
{
    if ($hook === 'peepso_action_profile_field_save') {
        PeepSoField::$announced++;
    }
}

function is_wp_error(mixed $thing): bool
{
    return $thing instanceof WP_Error;
}

if (!class_exists('WP_Error')) {
    final class WP_Error
    {
    }
}

final class PeepSoField
{
    public static int $announced = 0;
    /** @var list<array{mixed, bool}> */
    public static array $saves = [];
    /** @var array<string, mixed> */
    public static array $userUpdate = [];
    public static bool $userUpdateFails = false;

    public ?string $data_type = null;
    public mixed $value;
    public mixed $old_value = null;
    /** @var array<string, string> */
    public array $validation_errors = [];

    public function __construct(public string $key, private int $userId, private bool $core, private int $max)
    {
        $this->key   = self::user_meta_key_add($key);
        $this->value = get_user_meta($userId, $this->key, true);
    }

    public static function user_meta_key_add(string $key): string
    {
        return str_starts_with($key, 'peepso_user_field_') ? $key : 'peepso_user_field_' . $key;
    }

    public function prop(string $key, ?string $key1 = null): mixed
    {
        return $key === 'meta' && $key1 === 'is_core' ? (int) $this->core : null;
    }

    public function save(mixed $value, bool $validate_only = false): bool
    {
        self::$saves[] = [$value, $validate_only];
        if ($this->data_type === 'array' && !is_array($value)) {
            $value = json_decode(html_entity_decode($value), true) ?: [];
        }
        $this->old_value = $this->value;
        $this->value     = $value;

        if ($this->max > 0 && is_string($value) && mb_strlen($value) > $this->max) {
            $this->validation_errors['lengthmax'] = 'Maximum length: ' . $this->max;
            return false;
        }
        if ($validate_only) {
            return true;
        }
        if ($this->set_user_field($this->key, $value)) {
            do_action('peepso_action_profile_field_save', $this);
            return true;
        }
        return false;
    }

    public function set_user_field(string $key, mixed $value): mixed
    {
        if ($this->core) {
            if (self::$userUpdateFails) {
                return new WP_Error();
            }
            self::$userUpdate = [
                'ID' => $this->userId,
                str_replace('peepso_user_field_', '', $key) => stripslashes((string) $value),
            ];
            return $this->userId;
        }
        if ($value == get_user_meta($this->userId, $key, true)) {
            return true;
        }
        return update_user_meta($this->userId, $key, $value);
    }
}
