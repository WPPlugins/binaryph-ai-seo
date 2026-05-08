<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Yoast_Adapter implements BPS_SEO_Adapter {
    public function id() { return 'yoast'; }
    public function label() { return 'Yoast SEO'; }
    public function is_active() { return defined('WPSEO_VERSION') || class_exists('WPSEO_Meta'); }

    public function get_focus_kw($post_id)   { return (string) get_post_meta($post_id, '_yoast_wpseo_focuskw', true); }
    public function set_focus_kw($post_id, $v) { return update_post_meta($post_id, '_yoast_wpseo_focuskw', sanitize_text_field($v)); }

    public function get_meta_desc($post_id)   { return (string) get_post_meta($post_id, '_yoast_wpseo_metadesc', true); }
    public function set_meta_desc($post_id, $v) { return update_post_meta($post_id, '_yoast_wpseo_metadesc', sanitize_text_field($v)); }

    public function get_seo_title($post_id)   { return (string) get_post_meta($post_id, '_yoast_wpseo_title', true); }
    public function set_seo_title($post_id, $v) { return update_post_meta($post_id, '_yoast_wpseo_title', sanitize_text_field($v)); }

    public function get_canonical($post_id)   { return (string) get_post_meta($post_id, '_yoast_wpseo_canonical', true); }
    public function set_canonical($post_id, $v) { return update_post_meta($post_id, '_yoast_wpseo_canonical', esc_url_raw($v)); }

    public function get_noindex($post_id) {
        $v = get_post_meta($post_id, '_yoast_wpseo_meta-robots-noindex', true);
        return $v === '1';
    }
    public function set_noindex($post_id, $v) {
        return update_post_meta($post_id, '_yoast_wpseo_meta-robots-noindex', $v ? '1' : '0');
    }

    public function handles_schema()    { return true; }
    public function handles_sitemap()   { return true; }
    public function handles_robots()    { return false; }
    public function handles_canonical() { return true; }
    public function handles_og()        { return true; }
}
