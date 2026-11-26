<?php
/**
 * Plugin Name: BinaryPH AI SEO
 * Plugin URI: https://binary.ph/binaryph-ai-seo
 * Description: A complete WordPress SEO plugin for search engines and AI answer engines - AI-powered keywords, meta descriptions, alt text, schema, sitemaps, llms.txt, IndexNow, redirects, and 1-click optimization.
 * Version: 3.1.2
 * Author: BinaryPH
 * Author URI: https://binary.ph
 * Text Domain: binaryph-ai-seo
 * Domain Path: /languages
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires PHP: 8.0
 * Requires at least: 6.5
 * Tested up to: 7.1
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

define('BINARYPH_AI_SEO_VERSION', '3.1.2');
define('BINARYPH_AI_SEO_PATH', plugin_dir_path(__FILE__));
define('BINARYPH_AI_SEO_URL', plugin_dir_url(__FILE__));
define('BINARYPH_AI_SEO_FILE', __FILE__);
define('BPS_PREFIX', 'bps_');
define('BPS_ALT_MAX_CHARS', 125);
define('BPS_TEXT_DOMAIN', 'binaryph-ai-seo'); // Kept for backward compatibility; all i18n calls use the literal 'binaryph-ai-seo'.

require_once BINARYPH_AI_SEO_PATH . 'includes/class-bps-autoload.php';
BPS_Autoload::register();

require_once BINARYPH_AI_SEO_PATH . 'includes/utils.php';
require_once BINARYPH_AI_SEO_PATH . 'includes/ai-integration.php';
require_once BINARYPH_AI_SEO_PATH . 'includes/cron.php';

add_action('plugins_loaded', 'binaryph_ai_seo_init');
function binaryph_ai_seo_init(): void {
    BPS_Plugin::instance()->boot();
    // The legacy admin/settings*.php stubs were removed in 2.9.0 - their slugs are
    // handled by BPS_Admin_Menu::redirect_legacy_pages(), and nothing referenced the
    // stub functions.
}

register_activation_hook(__FILE__, 'binaryph_ai_seo_activate');
function binaryph_ai_seo_activate(): void {
    BPS_Installer::activate();
}

register_deactivation_hook(__FILE__, 'binaryph_ai_seo_deactivate');
function binaryph_ai_seo_deactivate(): void {
    wp_clear_scheduled_hook('binaryph_ai_seo_cron_hook');
    wp_clear_scheduled_hook('bps_digest_hook');
    wp_clear_scheduled_hook('bps_link_scan_hook');
    wp_clear_scheduled_hook('bps_optimize_first_run');
    wp_clear_scheduled_hook('bps_optimize_catchup');
    wp_clear_scheduled_hook('bps_maintenance_hook');
    wp_clear_scheduled_hook('bps_indexnow_flush');
}
