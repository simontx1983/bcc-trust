<?php
/**
 * Stubs for ProfileSectionVisibilityTest (F-341).
 *
 * ⚠⚠ SUBPROCESS-ONLY. Declares `\BCC\Core\Permissions\Permissions`, which
 * exists for real; a class declaration cannot be undone and the first one
 * wins for the rest of the process. The consuming test is
 * `#[RunTestsInSeparateProcesses]` + `#[PreserveGlobalState(false)]`.
 *
 * ⛔ Never load this alongside `profile-access-stubs.php`,
 * `feed-f02-wiring-stubs.php` or `profile-group-visibility-stubs.php` —
 * they all declare `Permissions`.
 *
 * ⚠ WHAT IS DELIBERATELY NOT STUBBED, because it is what the test is
 * about: `ProfileSectionVisibility`, `ProfileAccess` and `PrivacySettings`
 * are the REAL classes. The point of F-341's accessor is that it reconciles
 * THREE storage conventions — new `bcc_show_*` meta, F-270's groups flag,
 * and the §K2 hide flags — so stubbing either collaborator would prove only
 * that a stub returns what it was told.
 *
 * ⭐ ONE `get_user_meta` SHIM SERVES ALL THREE. ProfileSectionVisibility,
 * ProfileAccess and PrivacySettings all live in `BCC\Trust\Core\Support`,
 * and PHP resolves an unqualified call to the current namespace first — so
 * a single shadow in that namespace covers every read, including
 * PrivacySettings' `bcc_privacy_*` keys. That is also why the fixture is
 * keyed by the RAW meta key rather than by a friendly name: it has to be
 * able to express all three conventions.
 *
 * Fixture ($GLOBALS['__bcc_psv']):
 *   is_admin        => bool                  Permissions::is_admin()
 *   admin_ids       => list<int>             users holding manage_options
 *   request_user    => int                   get_current_user_id(), default 0
 *   meta[<uid>][<meta_key>] => mixed         stored value (absent = unset)
 */

declare(strict_types=1);

namespace {
    /** @return array{is_admin: bool, admin_ids: list<int>, meta: array<int, array<string, mixed>>, request_user: int} */
    function bcc_psv_fixture(): array
    {
        $f = $GLOBALS['__bcc_psv'] ?? [];

        return [
            'is_admin'     => (bool) ($f['is_admin'] ?? false),
            'admin_ids'    => is_array($f['admin_ids'] ?? null) ? $f['admin_ids'] : [],
            'meta'         => is_array($f['meta'] ?? null) ? $f['meta'] : [],
            'request_user' => (int) ($f['request_user'] ?? 0),
        ];
    }
}

namespace BCC\Core\Permissions {
    final class Permissions
    {
        public static function is_admin(): bool
        {
            return \bcc_psv_fixture()['is_admin'];
        }
    }
}

namespace BCC\Trust\Core\Support {
    // The admin exemption is resolved for the VIEWER being served, not
    // for the request's user, so both helpers are reachable from here:
    // ProfileAccess::viewerIsExemptFromVisibility() (Permissions, above)
    // and ProfileAccess::userIsExemptFromVisibility() (user_can). Both
    // are shadowed so nothing in this namespace reaches WordPress.
    //
    // Modelled on feed-f02-wiring-stubs.php, which already carries this
    // pair for the same reason.
    // ⚠⚠ CONFIGURABLE, and it has to be. Hardwired to 0 this made viewer 0
    // always EQUAL the request user, so the one shape that matters for a
    // viewer-scoped exemption -- an anonymous viewer composed during a
    // signed-in admin's request -- could not be expressed: it took the
    // request-user branch and read is_admin, making viewer 0 look exempt.
    // Production does the opposite. Defaults to 0, so worlds that never set
    // it behave exactly as before.
    if (!\function_exists('BCC\Trust\Core\Support\get_current_user_id')) {
        function get_current_user_id(): int
        {
            return (int) (\bcc_psv_fixture()['request_user'] ?? 0);
        }
    }

    // ⚠ `is_admin` models the REQUEST's user; this asks about a GIVEN
    // one, which is a different question and needs its own fixture key.
    if (!\function_exists('BCC\Trust\Core\Support\user_can')) {
        function user_can($user, string $capability, ...$args): bool
        {
            if (!isset($GLOBALS['__bcc_psv'])) {
                return \function_exists('user_can') && \user_can($user, $capability, ...$args);
            }
            $id = is_object($user) ? (int) ($user->ID ?? 0) : (int) $user;

            return $capability === 'manage_options'
                && in_array($id, \bcc_psv_fixture()['admin_ids'], true);
        }
    }

    if (!\function_exists('BCC\Trust\Core\Support\get_user_meta')) {
        /** @return mixed */
        function get_user_meta($userId, $key = '', $single = false)
        {
            unset($single);

            // '' for an absent row, exactly as WordPress answers — which is
            // the "member never touched the setting" case and must read as
            // SHOWN for every `bcc_show_*` key.
            return \bcc_psv_fixture()['meta'][(int) $userId][$key] ?? '';
        }
    }
}
