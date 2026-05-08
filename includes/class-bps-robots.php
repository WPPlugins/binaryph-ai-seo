<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Robots {
    public static function init() {
        add_filter('robots_txt', [__CLASS__, 'filter'], 10, 2);
    }

    public static function filter($output, $public) {
        $custom = trim((string) get_option('bps_robots_txt', ''));
        if ($custom !== '') {
            // Replace placeholder if present.
            $custom = str_replace('{sitemap}', home_url('/sitemap.xml'), $custom);
            return $custom . "\n";
        }
        // No custom robots.txt set — append our sitemap line to whatever WordPress core produced.
        if (get_option('bps_sitemap_enabled', '1') === '1') {
            $output .= "\nSitemap: " . home_url('/sitemap.xml') . "\n";
        }
        return $output;
    }
}
