<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Autoload {
    public static function register(): void {
        spl_autoload_register([__CLASS__, 'load']);
    }

    /**
     * @param mixed $class
     */
    public static function load($class): void {
        if (strpos($class, 'BPS_') !== 0) return;

        $file = strtolower(str_replace('_', '-', $class));
        $candidates = [
            BINARYPH_AI_SEO_PATH . 'includes/class-' . $file . '.php',
            BINARYPH_AI_SEO_PATH . 'includes/adapters/class-' . $file . '.php',
            BINARYPH_AI_SEO_PATH . 'includes/adapters/interface-' . $file . '.php',
            BINARYPH_AI_SEO_PATH . 'includes/audit/class-' . $file . '.php',
            BINARYPH_AI_SEO_PATH . 'includes/rest/class-' . $file . '.php',
            BINARYPH_AI_SEO_PATH . 'includes/sitemap/class-' . $file . '.php',
            BINARYPH_AI_SEO_PATH . 'includes/schema/class-' . $file . '.php',
            BINARYPH_AI_SEO_PATH . 'includes/redirects/class-' . $file . '.php',
            BINARYPH_AI_SEO_PATH . 'admin/pages/class-' . $file . '.php',
            BINARYPH_AI_SEO_PATH . 'admin/wizard/class-' . $file . '.php',
        ];
        foreach ($candidates as $path) {
            if (file_exists($path)) {
                require_once $path;
                return;
            }
        }
    }
}
