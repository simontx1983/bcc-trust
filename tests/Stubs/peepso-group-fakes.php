<?php

declare(strict_types=1);

/**
 * The PeepSo classes, in their own file.
 *
 * ── WHY SEPARATE ────────────────────────────────────────────────────────
 * `class_exists('\PeepSoGroup')` is the check the provisioning service makes
 * to decide whether PeepSo Groups is installed at all, and a class cannot be
 * un-declared once it exists. The only way to test the "PeepSo is absent"
 * branch honestly is therefore to NOT declare it — which is possible only
 * because the tests run in separate processes and can skip this require.
 *
 * These are deliberately THIN. They are not a model of PeepSo; they are the
 * three call sites the provisioning and compensation paths actually use, and
 * a counter behind each so a test can assert that a group was created, that
 * it was removed again, and that its owner membership went with it.
 */

if (!function_exists('sanitize_title')) {
    /** WordPress's shape for plain text; the real one also strips accents and tags. */
    function sanitize_title(string $title): string
    {
        return trim((string) preg_replace('/[^a-z0-9%]+/', '-', strtolower($title)), '-');
    }
}

if (!class_exists('PeepSoGroup')) {
    final class PeepSoGroup
    {
        private int $id = 0;

        /** @param array<string, mixed>|null $data */
        public function __construct($id = null, ?array $data = null)
        {
            if ($id === null && is_array($data)) {
                BccPeepSoSpy::$created++;
                BccPeepSoSpy::$lastData    = $data;
                BccPeepSoSpy::$lastOwnerId = (int) ($data['owner_id'] ?? 0);

                // ⚠ A THROW, not a 0-id return. The real constructor reaches
                // `wp_insert_post()`, a `save_post` fan-out and an uploads
                // mkdir, any of which can throw — and that is the whole reason
                // the advisory lock is released in a `finally` rather than on
                // the normal return path (#368). `$createReturnsZero` models
                // the other failure shape and cannot exercise this one.
                if (BccPeepSoSpy::$throwOnCreate) {
                    throw new \RuntimeException('PeepSo group creation threw');
                }

                // A 0-id group is the shape the real constructor produces when
                // `wp_insert_post()` fails — the service treats it as a
                // creation failure rather than a usable group.
                $this->id = BccPeepSoSpy::$createReturnsZero
                    ? 0
                    : 9000 + BccPeepSoSpy::$created;

                BccPeepSoSpy::$lastGroupId = $this->id;

                // F-160: modelled on the REAL create(), which does
                // `new PeepSoGroupUser($id)` (user defaults to the CURRENT
                // user) → member_join → member_modify('member_owner').
                // `owner_id` above is only post_author. A fake that made
                // owner_id the owner hid the bug this models.
                BccPeepSoSpy::$creatorIds[] = get_current_user_id();
                if ($this->id > 0 && !BccPeepSoSpy::$createSkipsOwnerRow) {
                    BccPeepSoSpy::$memberships[get_current_user_id() . ':' . $this->id] = 'member_owner';
                }
                return;
            }

            $this->id = (int) $id;
        }

        /** @return mixed */
        public function get(string $key)
        {
            return $key === 'id' ? $this->id : null;
        }

        public function get_image_dir(): string
        {
            return '/tmp/peepso/groups/' . $this->id;
        }
    }
}

if (!class_exists('PeepSoGroupUser')) {
    final class PeepSoGroupUser
    {
        private int $userId;

        /** Like the real model, a NULL user means the CURRENT user. */
        public function __construct(private int $groupId, ?int $userId = null)
        {
            $this->userId = $userId ?? get_current_user_id();
        }

        public function member_leave(): bool
        {
            BccPeepSoSpy::$memberLeaves++;
            unset(BccPeepSoSpy::$memberships[$this->userId . ':' . $this->groupId]);
            return true;
        }
    }
}

if (!class_exists('PeepSo')) {
    final class PeepSo
    {
        /**
         * @param mixed $default
         * @return mixed
         */
        public static function get_option(string $key, $default = null)
        {
            // The admin-notification option is off in the fixture, so the
            // compensation audit records `admin_email_sent = no`. A test that
            // wanted the other branch would flip this.
            return $default;
        }
    }
}
