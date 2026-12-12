<?php

declare(strict_types=1);

// Required only by the separate-process provisioning suites, from setUp().
// Other users of the shared group fixture do not gain a native account API.
if (!class_exists('PeepSoUser', false)) {
    final class PeepSoUser
    {
        private function __construct(private int $id) {}
        public static function get_instance(int $id): self { return new self($id); }
        public function get_user_role(): string
        {
            // Unknown native account state must not become a member.
            return $GLOBALS['__bcc_peepso_roles'][$this->id] ?? '';
        }
    }
}
