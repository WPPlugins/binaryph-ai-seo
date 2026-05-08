<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

/**
 * Legacy stub. Schedule settings now live under Settings → Automation.
 * Cron rescheduling is handled by BPS_Page_Settings::handle_post() and BPS_Installer::schedule_cron().
 */
if (!function_exists('binaryph_ai_seo_schedule_page')) {
    function binaryph_ai_seo_schedule_page() {
        wp_safe_redirect(admin_url('admin.php?page=binaryph-seo-settings&tab=automation'));
        exit;
    }
}

// Compatibility shim for code that may still call this name.
if (!function_exists('binaryph_ai_seo_get_next_daily_timestamp')) {
    function binaryph_ai_seo_get_next_daily_timestamp($time_str) {
        return BPS_Installer::next_daily_timestamp($time_str);
    }
}
