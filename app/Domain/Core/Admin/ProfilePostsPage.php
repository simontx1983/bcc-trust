<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Admin;

use BCC\Trust\Core\Support\ProfilePostSettings;
use BCC\Trust\Onchain\Admin\AdminActionSupport;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * One checkbox: may members post on each other's profiles? Off until an
 * administrator turns it on.
 */
final class ProfilePostsPage
{
    public const PAGE_SLUG = 'bcc-profile-posts';

    private const ACTION = 'bcc_profile_posts_save';

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'registerMenu']);
        add_action('admin_post_' . self::ACTION, [self::class, 'handleSave']);
    }

    public static function registerMenu(): void
    {
        add_submenu_page(
            AdminMenus::parentFor(self::PAGE_SLUG),
            'Posts on profiles',
            'Posts on profiles',
            'manage_options',
            self::PAGE_SLUG,
            [self::class, 'render']
        );
    }

    public static function handleSave(): void
    {
        AdminActionSupport::requireCapability();
        AdminActionSupport::requirePost();
        check_admin_referer(self::ACTION);

        $before = ProfilePostSettings::isOn();
        ProfilePostSettings::save(!empty($_POST['enabled']));

        AdminActionSupport::audit('admin_profile_posts_setting_saved', 'profile_posts', null, [
            'before' => $before,
            'after'  => ProfilePostSettings::isOn(),
        ]);

        AdminActionSupport::redirect(['page' => self::PAGE_SLUG, 'saved' => '1']);
    }

    public static function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        echo '<div class="wrap bcc-admin-wrap bcc-trust-admin"><h1>Posts on profiles</h1>';
        if (isset($_GET['saved'])) {
            echo '<div class="notice notice-success is-dismissible"><p>Setting saved.</p></div>';
        }
        echo '<p>Members can write on each other\'s profiles, in the section "Posts from others". '
            . 'Each member can switch it off for their own profile.</p>'
            . '<p>When this is off, nobody can write a new post there. '
            . 'Posts that are already there stay, and can still be deleted.</p>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
        wp_nonce_field(self::ACTION);
        printf(
            '<p><label><input type="checkbox" name="enabled" value="1"%s> Members can post on each other\'s profiles</label></p>',
            ProfilePostSettings::isOn() ? ' checked' : ''
        );
        echo '<p><button type="submit" class="button button-primary">Save</button></p></form></div>';
    }
}
