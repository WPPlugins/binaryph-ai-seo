<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Admin_Menu {
    public static function init(): void {
        add_action('admin_menu', [__CLASS__, 'register'], 9);
        add_action('admin_init', [__CLASS__, 'maybe_redirect_to_setup']);
        add_action('admin_init', [__CLASS__, 'redirect_legacy_pages']);
    }

    public static function register(): void {
        $cap = 'bps_manage_seo';
        if (!current_user_can($cap)) $cap = 'manage_options';

        add_menu_page(
            __('BinaryPH AI SEO', 'binaryph-ai-seo'),
            __('BinaryPH AI SEO', 'binaryph-ai-seo'),
            $cap,
            'binaryph-seo',
            ['BPS_Page_Dashboard', 'render'],
            'dashicons-chart-line',
            80
        );
        add_submenu_page('binaryph-seo', __('Dashboard', 'binaryph-ai-seo'), __('Dashboard', 'binaryph-ai-seo'), $cap, 'binaryph-seo', ['BPS_Page_Dashboard', 'render']);
        add_submenu_page('binaryph-seo', __('Content', 'binaryph-ai-seo'), __('Content', 'binaryph-ai-seo'), $cap, 'binaryph-seo-content', ['BPS_Page_Content', 'render']);
        add_submenu_page('binaryph-seo', __('Media', 'binaryph-ai-seo'), __('Media', 'binaryph-ai-seo'), $cap, 'binaryph-seo-media', ['BPS_Page_Media', 'render']);
        add_submenu_page('binaryph-seo', __('Schema', 'binaryph-ai-seo'), __('Schema', 'binaryph-ai-seo'), $cap, 'binaryph-seo-schema', ['BPS_Page_Schema', 'render']);
        add_submenu_page('binaryph-seo', __('Sitemap', 'binaryph-ai-seo'), __('Sitemap', 'binaryph-ai-seo'), $cap, 'binaryph-seo-sitemap', ['BPS_Page_Sitemap', 'render']);
        add_submenu_page('binaryph-seo', __('Redirects', 'binaryph-ai-seo'), __('Redirects', 'binaryph-ai-seo'), $cap, 'binaryph-seo-redirects', ['BPS_Page_Redirects', 'render']);
        add_submenu_page('binaryph-seo', __('Audit Log', 'binaryph-ai-seo'), __('Audit Log', 'binaryph-ai-seo'), $cap, 'binaryph-seo-audit', ['BPS_Page_Audit', 'render']);
        add_submenu_page('binaryph-seo', __('Tools', 'binaryph-ai-seo'), __('Tools', 'binaryph-ai-seo'), $cap, 'binaryph-seo-tools', ['BPS_Page_Tools', 'render']);
        add_submenu_page('binaryph-seo', __('Settings', 'binaryph-ai-seo'), __('Settings', 'binaryph-ai-seo'), $cap, 'binaryph-seo-settings', ['BPS_Page_Settings', 'render']);

        // Hidden: setup wizard. Empty-string parent (not null) registers the page without a
        // visible menu entry while avoiding the PHP 8.1+ "passing null to non-nullable" notices
        // WordPress core emits when it runs plugin_basename()/string ops on a null parent slug.
        // get_plugin_page_hookname() treats '' and null identically (both yield
        // "admin_page_binaryph-seo-setup"), so the admin.php?page= route is unchanged.
        $setup_hook = add_submenu_page('', __('Setup', 'binaryph-ai-seo'), __('Setup', 'binaryph-ai-seo'), $cap, 'binaryph-seo-setup', ['BPS_Setup_Wizard', 'render']);
        // A page outside any menu never gets its admin title looked up, so admin-header.php
        // ran strip_tags(null) on it (a PHP 8.1+ deprecation in every visit's log).
        if ($setup_hook) {
            add_action('load-' . $setup_hook, static function (): void {
                global $title;
                // Reviewed (code check): setting the admin page title global is the documented way for a menu-less page; core reads it in admin-header.php.
                $title = __('Setup', 'binaryph-ai-seo'); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
            });
        }

        // Backward-compat hidden routes that redirect to new pages.
        foreach (['binaryph-ai-seo', 'binaryph-ai-seo-api', 'binaryph-ai-seo-posts', 'binaryph-ai-seo-pages', 'binaryph-ai-seo-products', 'binaryph-ai-seo-schedule'] as $legacy) {
            add_submenu_page('', '', '', $cap, $legacy, function () {});
        }
    }

    public static function maybe_redirect_to_setup(): void {
        if (!is_admin()) return;
        if (wp_doing_ajax() || wp_doing_cron()) return;
        if (!get_transient('bps_setup_redirect')) return;
        // Read-only navigation parameters; no nonce needed.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (isset($_GET['activate-multi'])) return;
        // Already on the wizard (opened from a notice or a link): the redirect has done its job.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (isset($_GET['page']) && sanitize_key(wp_unslash($_GET['page'])) === 'binaryph-seo-setup') {
            delete_transient('bps_setup_redirect');
            return;
        }
        if (!current_user_can('manage_options')) return;
        delete_transient('bps_setup_redirect');
        wp_safe_redirect(admin_url('admin.php?page=binaryph-seo-setup'));
        exit;
    }

    public static function redirect_legacy_pages(): void {
        // Read-only legacy URL → new URL routing; no state change.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (!isset($_GET['page'])) return;
        $map = [
            'binaryph-ai-seo'           => 'binaryph-seo',
            'binaryph-ai-seo-api'       => 'binaryph-seo-settings',
            'binaryph-ai-seo-posts'     => 'binaryph-seo-content',
            'binaryph-ai-seo-pages'     => 'binaryph-seo-content&type=page',
            'binaryph-ai-seo-products'  => 'binaryph-seo-content&type=product',
            'binaryph-ai-seo-schedule'  => 'binaryph-seo-settings&tab=automation',
        ];
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $page = sanitize_key(wp_unslash($_GET['page']));
        if (isset($map[$page])) {
            wp_safe_redirect(admin_url('admin.php?page=' . $map[$page] . '&legacy=1'));
            exit;
        }
    }
}
