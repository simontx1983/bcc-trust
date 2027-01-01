<?php
/**
 * PeepSo, present. Records profile-row writes for MyProfilePrefsEndpointAtomicityTest.
 *
 * Like the real class, one object per member lives for the whole request and
 * keeps the row as it was read then. The database's row is the two globals:
 * `__bcc_prefs_profile_acc` and `__bcc_prefs_role`.
 * Required from setUp()/a test of a separate-process class only.
 */

declare(strict_types=1);

if (!class_exists('PeepSoUser', false)) {
    class PeepSoUser
    {
        /** @var array<int, self> */
        private static array $instances = [];

        /** @var array<string, mixed> */
        public $peepso_user;

        private function __construct(int $userId)
        {
            $this->peepso_user = [
                'usr_id'          => $userId,
                'usr_profile_acc' => $GLOBALS['__bcc_prefs_profile_acc'] ?? 10,
                'usr_role'        => $GLOBALS['__bcc_prefs_role'] ?? 'member',
            ];
        }

        public static function get_instance(int $userId): self
        {
            return self::$instances[$userId] ??= new self($userId);
        }

        /** @return array<string, mixed> */
        public function get_peepso_user(): array
        {
            return $this->peepso_user;
        }

        /**
         * Writes every column as this object holds it, whatever is passed.
         *
         * @param array<string, mixed> $data
         */
        public function update_peepso_user(array $data): int|false
        {
            $this->peepso_user = array_merge($this->peepso_user, array_intersect_key($data, $this->peepso_user));

            return $GLOBALS['wpdb']->update('wp_peepso_users', $this->peepso_user, ['usr_id' => $this->peepso_user['usr_id']]);
        }

        /** @return int */
        public function get_profile_accessibility()
        {
            return $this->peepso_user['usr_profile_acc'];
        }

        /** @return int */
        public function get_profile_post_accessibility()
        {
            return 20;
        }
    }
}
