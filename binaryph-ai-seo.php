<?php
/**
 * Plugin Name: BinaryPH AI SEO
 * Plugin URI: https://binary.ph/binaryph-ai-seo
 * Description: A complete WordPress SEO plugin with AI-powered keyword, meta description, alt text, schema, sitemap, redirects, and 1-click optimization.
 * Version: 2.8.1
 * Author: BinaryPH
 * Author URI: https://binary.ph
 * Text Domain: binaryph-ai-seo
 * License: GPL2
 * Requires PHP: 8.0
 * Requires at least: 6.5
 * Tested up to: 7.0
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

define('BINARYPH_AI_SEO_VERSION', '2.8.1');
define('BINARYPH_AI_SEO_PATH', plugin_dir_path(__FILE__));
define('BINARYPH_AI_SEO_URL', plugin_dir_url(__FILE__));
define('BINARYPH_AI_SEO_FILE', __FILE__);
define('BPS_PREFIX', 'bps_');
define('BPS_TEXT_DOMAIN', 'binaryph-ai-seo'); // Kept for backward compatibility; all i18n calls use the literal 'binaryph-ai-seo'.

require_once BINARYPH_AI_SEO_PATH . 'includes/class-bps-autoload.php';
BPS_Autoload::register();

require_once BINARYPH_AI_SEO_PATH . 'includes/utils.php';
require_once BINARYPH_AI_SEO_PATH . 'includes/ai-integration.php';
require_once BINARYPH_AI_SEO_PATH . 'includes/cron.php';

add_action('plugins_loaded', 'binaryph_ai_seo_init');
function binaryph_ai_seo_init() {
    BPS_Plugin::instance()->boot();

    if (is_admin()) {
        require_once BINARYPH_AI_SEO_PATH . 'admin/settings.php';
        require_once BINARYPH_AI_SEO_PATH . 'admin/settings-api.php';
        require_once BINARYPH_AI_SEO_PATH . 'admin/settings-posts.php';
        require_once BINARYPH_AI_SEO_PATH . 'admin/settings-pages.php';
        require_once BINARYPH_AI_SEO_PATH . 'admin/settings-schedule.php';
        if (class_exists('WooCommerce')) {
            require_once BINARYPH_AI_SEO_PATH . 'admin/settings-products.php';
        }
    }
}

register_activation_hook(__FILE__, 'binaryph_ai_seo_activate');
function binaryph_ai_seo_activate() {
    BPS_Installer::activate();
}

register_deactivation_hook(__FILE__, 'binaryph_ai_seo_deactivate');
function binaryph_ai_seo_deactivate() {
    wp_clear_scheduled_hook('binaryph_ai_seo_cron_hook');
    wp_clear_scheduled_hook('bps_digest_hook');
    wp_clear_scheduled_hook('bps_link_scan_hook');
    wp_clear_scheduled_hook('bps_optimize_first_run');
}
