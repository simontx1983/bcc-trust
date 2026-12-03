<?php
/**
 * PublicExclusionUserField — the staff control that marks an account as
 * not-for-public-surfaces, on the wp-admin user screen.
 *
 * A flag nobody can set is dead code, so the toggle ships with the flag it
 * sets ({@see \BCC\Trust\Core\Repositories\PublicExclusionRepository}).
 *
 * ## Three gates, and none of them is the screen's own
 *
 *   1. `manage_options` — the capability every other BCC admin surface
 *      requires. Checked on BOTH render and save: a capability checked only
 *      on render is not a gate, it is a hidden field.
 *   2. A nonce, verified on save.
 *   3. ⛔ **Never on your own account.** Registered on `edit_user_profile`
 *      only, never `show_user_profile`, so it does not render on your own
 *      profile — and the save path refuses `$userId === current user`
 *      outright, so a hand-made POST cannot do what the absent field
 *      cannot. The flag says "this is a test account", which is a judgement
 *      staff make about an account other than the one they are using; a
 *      member must never be able to drop their own posts off public
 *      surfaces through a control that was built for test data.
 *
 * ## Why an absent checkbox cannot clear the flag
 *
 * ⚠ An unchecked checkbox sends NOTHING, so "unchecked" and "this form
 * never had the field" are the same request. A hidden companion field marks
 * the form as one that carried the control, and the flag is only ever
 * cleared when that marker is present — otherwise any other code POSTing to
 * `edit_user_profile_update` would silently clear it.
 *
 * @package BCC\Trust\Core\Admin
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Admin;

use BCC\Trust\Core\Repositories\DbWriteCheck;
use BCC\Trust\Core\Repositories\PublicExclusionRepository;
use BCC\Trust\Core\Security\AuditLogger;
use WP_User;

if (!defined('ABSPATH')) {
    exit;
}

final class PublicExclusionUserField
{
    private const CAPABILITY  = 'manage_options';
    private const FIELD       = 'bcc_excluded_from_public';
    private const FORM_MARKER = 'bcc_excluded_from_public_present';
    private const NONCE       = 'bcc_excluded_from_public_nonce';
    private const NONCE_ACTION = 'bcc_excluded_from_public';

    public static function register(): void
    {
        // ⛔ `edit_user_profile` ONLY — see the class docblock. Adding
        // `show_user_profile` here would put the control on the editor's own
        // profile, which is the one account it must never cover.
        add_action('edit_user_profile', [self::class, 'render']);
        add_action('edit_user_profile_update', [self::class, 'save']);
    }

    public static function render(WP_User $user): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            return;
        }
        if ((int) $user->ID === get_current_user_id()) {
            return;
        }

        $excluded = PublicExclusionRepository::isExcluded((int) $user->ID);

        ?>
        <h2>Blue Collar Crypto</h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row">Public surfaces</th>
                <td>
                    <?php wp_nonce_field(self::NONCE_ACTION, self::NONCE); ?>
                    <input type="hidden" name="<?php echo esc_attr(self::FORM_MARKER); ?>" value="1" />
                    <label for="<?php echo esc_attr(self::FIELD); ?>">
                        <input type="checkbox"
                               id="<?php echo esc_attr(self::FIELD); ?>"
                               name="<?php echo esc_attr(self::FIELD); ?>"
                               value="1"
                               <?php checked($excluded === true); ?> />
                        Keep this account off public and signed-out surfaces
                    </label>
                    <p class="description">
                        <?php if ($excluded === null) { ?>
                            <strong>The current setting could not be read.</strong>
                            Saving this form will still apply what you choose,
                            but the box above may not show the stored value.
                        <?php } ?>
                        For test and demo accounts. Nothing is deleted and
                        nothing is hidden from signed-in members browsing the
                        account itself &mdash; the account's posts simply stop
                        appearing on the signed-out landing page and the public
                        hot feed.
                    </p>
                </td>
            </tr>
        </table>
        <?php
    }

    public static function save(int $userId): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            return;
        }
        // ⛔ The self-set refusal, enforced on the WRITE and not only by the
        // absent field.
        if ($userId === get_current_user_id()) {
            return;
        }

        // The form did not carry this control — do not touch the flag. An
        // unchecked box and an unrelated POST are otherwise identical.
        if (!isset($_POST[self::FORM_MARKER])) {
            return;
        }

        $nonce = $_POST[self::NONCE] ?? '';
        if (!is_string($nonce) || !wp_verify_nonce(sanitize_text_field(wp_unslash($nonce)), self::NONCE_ACTION)) {
            return;
        }

        $wanted = isset($_POST[self::FIELD]);

        // ⚠ THE RETURN VALUE OF THESE TWO IS NOT A SIGNAL.
        // `update_user_meta()` answers false for an UNCHANGED value exactly
        // as for a failed write, and `delete_user_meta()` answers false when
        // there was nothing to delete — so "did the database accept this?"
        // cannot be read off either. {@see DbWriteCheck} exists for this
        // ambiguity and uses `$wpdb->last_error` instead; it is a
        // last-resort check and its own docblock says what it cannot see.
        $accepted = DbWriteCheck::run(static function () use ($userId, $wanted) {
            return $wanted
                ? update_user_meta($userId, PublicExclusionRepository::META_KEY, PublicExclusionRepository::META_ON)
                : delete_user_meta($userId, PublicExclusionRepository::META_KEY);
        });

        // A staff decision that changes where ANOTHER member's posts appear,
        // so it is a state transition and belongs in the audit log — who
        // changed it, for whom, and to what. (`pattern-registry.md` forbids
        // auditing READ paths; this is a write.)
        //
        // ⚠ `accepted` is recorded rather than assumed. A row claiming a
        // change the database refused would be worse than no row, because the
        // log is what someone reads when they cannot work out why an account
        // is still visible.
        AuditLogger::log(
            'public_exclusion_changed',
            $userId,
            ['excluded' => $wanted, 'accepted' => $accepted],
            'user'
        );

        if (!$accepted) {
            // Visible to operators now; the admin screen itself still says
            // nothing, which is the follow-up noted on the PR — the
            // user-profile screen has no per-save notice mechanism in this
            // plugin, and a transient-based one for a single field is more
            // machinery than this warrants.
            \BCC\Core\Log\Logger::error(
                '[bcc-trust] the not-for-public-surfaces flag was not saved',
                ['target' => $userId, 'wanted' => $wanted]
            );
        }

        // ⚠⚠ The shared hot-feed pages have to go, or the flagged
        // account's posts sit on the signed-out landing page while the warm
        // cron keeps writing them back.
        // FeedRankingService::registerIdentityHooks() listens for this and
        // drops every cached anon page, which is what it already does for an
        // account deletion, a handle change and a profile made private.
        //
        // ⚠ NOT INSTANT, and nothing here should be described as if it
        // were. Two windows survive this, both pre-existing and shared with
        // those five events: a build already in flight can write the old
        // page back after the drop, and the anonymous response carries
        // `public, max-age=60, stale-while-revalidate=120`, so a browser or
        // intermediary may hold a page beyond the server's reach. Acceptable
        // for test accounts; it would not be for a real privacy control.
        //
        // ⚠ Fired UNCONDITIONALLY, not only when the value changed:
        // update_user_meta() answers false for an unchanged value exactly as
        // for a failed write, so "nothing changed" is not something this can
        // read off the return value. One extra cache drop on a no-op save is
        // the cheaper mistake.
        do_action('bcc_public_exclusion_changed', $userId);
    }
}
