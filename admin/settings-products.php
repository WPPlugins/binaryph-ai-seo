<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

/**
 * Legacy stub. Products content management is now in the consolidated Content page.
 */
if (!function_exists('binaryph_ai_seo_products_page')) {
    function binaryph_ai_seo_products_page() {
        wp_safe_redirect(admin_url('admin.php?page=binaryph-seo-content&type=product'));
        exit;
    }
}
