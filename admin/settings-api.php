<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

/**
 * Legacy stub. Settings UI moved to admin/pages/class-bps-page-settings.php (Providers tab).
 * The previous register_setting() calls + page renderer have been removed because they
 * registered against the old menu slugs which no longer exist. v2.0+ uses bps_* options
 * stored encrypted via BPS_Crypto.
 */

if (!function_exists('binaryph_ai_seo_api_settings_page')) {
    function binaryph_ai_seo_api_settings_page() {
        wp_safe_redirect(admin_url('admin.php?page=binaryph-seo-settings&tab=ai-search'));
        exit;
    }
}
