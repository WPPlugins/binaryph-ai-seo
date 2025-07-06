<?php
/**
 * Plugin Name: BinaryPH AI SEO - Focus Keywords
 * Plugin URI: https://binary.ph/binaryph-ai-seo
 * Description: Automatically adds focus keywords to posts, pages, and products using AI for SEO optimization. Compatible with Yoast, Rank Math and WooCommerce
 * Version: 1.0.3
 * Author: BinaryPH
 * Author URI: https://binary.ph
 * Text Domain: binaryph-ai-seo
 * License: GPL2
 * Requires PHP: 8.2
 * Requires at least: 6.8
 * Tested up to: 6.8
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

// Define plugin constants
define('BINARYPH_AI_SEO_PATH', plugin_dir_path(__FILE__));
define('BINARYPH_AI_SEO_URL', plugin_dir_url(__FILE__));

/**
 * Main initialization function for the plugin.
 *
 * This function loads all necessary files and hooks into WordPress.
 * It's attached to the 'plugins_loaded' action to ensure dependencies
 * like WooCommerce are available before our plugin's code runs.
 */
function binaryph_ai_seo_init() {
    // Load core functionality files
    require_once BINARYPH_AI_SEO_PATH . 'includes/utils.php';
    require_once BINARYPH_AI_SEO_PATH . 'includes/ai-integration.php';
    require_once BINARYPH_AI_SEO_PATH . 'includes/cron.php';

    // Load all admin settings files.
    // The functions inside these files will be hooked into WordPress by the time they are needed.
    require_once BINARYPH_AI_SEO_PATH . 'admin/settings.php';
    require_once BINARYPH_AI_SEO_PATH . 'admin/settings-api.php';
    require_once BINARYPH_AI_SEO_PATH . 'admin/settings-posts.php';
    require_once BINARYPH_AI_SEO_PATH . 'admin/settings-pages.php';
    require_once BINARYPH_AI_SEO_PATH . 'admin/settings-schedule.php';

    // Conditionally load WooCommerce-specific files. This is the safe way to do it.
    if (class_exists('WooCommerce')) {
        require_once BINARYPH_AI_SEO_PATH . 'admin/settings-products.php';
    }
}
add_action('plugins_loaded', 'binaryph_ai_seo_init');


// Enqueue admin assets
add_action('admin_enqueue_scripts', 'binaryph_ai_seo_enqueue_assets');
function binaryph_ai_seo_enqueue_assets($hook) {
    // Only load assets on the plugin's pages to improve performance.
    if (strpos($hook, 'binaryph-ai-seo') === false) {
        return;
    }
    wp_enqueue_style('binaryph-ai-seo-admin-css', BINARYPH_AI_SEO_URL . 'assets/css/admin.css', [], '1.2.0');
    wp_enqueue_script('binaryph-ai-seo-admin-js', BINARYPH_AI_SEO_URL . 'assets/js/admin.js', ['jquery'], '1.2.0', true);
    // Pass data to JavaScript
    wp_localize_script('binaryph-ai-seo-admin-js', 'binaryphAiSeo', [
        'ajax_url' => admin_url('admin-ajax.php'),
        'nonce' => wp_create_nonce('binaryph_ai_seo_nonce')
    ]);
}

// Activation hook
register_activation_hook(__FILE__, 'binaryph_ai_seo_activate');
function binaryph_ai_seo_activate() {
    // Schedule cron job on activation if it's not already scheduled.
    if (!wp_next_scheduled('binaryph_ai_seo_cron_hook')) {
        // Use the frequency from settings, default to daily.
        $frequency = get_option('binaryph_ai_seo_schedule_frequency', 'daily');
        wp_schedule_event(time(), $frequency, 'binaryph_ai_seo_cron_hook');
    }
}

// Deactivation hook
register_deactivation_hook(__FILE__, 'binaryph_ai_seo_deactivate');
function binaryph_ai_seo_deactivate() {
    // Clear the scheduled cron job on deactivation.
    wp_clear_scheduled_hook('binaryph_ai_seo_cron_hook');
}
