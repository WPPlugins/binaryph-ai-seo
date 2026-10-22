<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Plugin {
    /**
     * @var mixed
     */
    private static $instance = null;
    /**
     * @return mixed
     */
    public static function instance() {
        if (self::$instance === null) self::$instance = new self();
        return self::$instance;
    }

    public function boot(): void {
        // Translations are auto-loaded by WordPress 4.6+ when the plugin is hosted on WordPress.org.

        BPS_Capabilities::register();
        BPS_Installer::maybe_upgrade();

        BPS_Crypto::init();
        BPS_Adapter_Factory::init();
        BPS_Audit_Logger::init();
        BPS_REST::init();
        BPS_Assets::init();

        BPS_Native_Output::init();
        BPS_Sitemap::init();
        BPS_Robots::init();
        BPS_Schema::init();
        BPS_Redirects::init();
        BPS_IndexNow::init();
        BPS_Markdown::init();
        BPS_User_Profile::init();

        // Deferred rewrite flush: settings saves run on admin_init, before the new option
        // value has registered its rules, so they queue a flush for the next request's init.
        add_action('init', [__CLASS__, 'maybe_flush_rewrites'], 99);

        BPS_Score::init();
        BPS_Optimizer::init();
        BPS_Media_Alt::init();
        BPS_Migrator::init();

        // v2.1+ feature modules
        BPS_Feature_Modules::init();
        BPS_Schema_Extra::init();
        BPS_Term_SEO::init();
        BPS_LLMS_Txt::init();
        BPS_Orphan_Detector::init();
        BPS_Orphan_Autolink::init();

        if (is_admin()) {
            BPS_Admin_Menu::init();
            BPS_Metabox::init();
            BPS_Setup_Wizard::init();
            BPS_Dashboard_Widget::init();
            BPS_Post_List::init();
            // Install-and-forget: repair the recurring automation event if it vanished.
            add_action('admin_init', ['BPS_Installer', 'ensure_cron_scheduled']);
            // Settings POST handling must run before output so post/redirect/get works.
            add_action('admin_init', ['BPS_Page_Settings', 'handle_post']);
            // Same PRG contract for the Redirects page. Registered HERE (boot runs on
            // plugins_loaded) - an add_action at the bottom of the lazily-autoloaded
            // page class would only register after admin_init had already fired.
            add_action('admin_init', ['BPS_Page_Redirects', 'handle_post']);
        }
    }

    public static function maybe_flush_rewrites(): void {
        if (get_transient('bps_flush_rewrites')) {
            delete_transient('bps_flush_rewrites');
            flush_rewrite_rules(false);
        }
    }
}
