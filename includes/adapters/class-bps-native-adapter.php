<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Native_Adapter implements BPS_SEO_Adapter {
    public function id() { return 'native'; }
    public function label() { return 'BinaryPH (Native)'; }
    public function is_active() { return true; }

    public function get_focus_kw($post_id)   { return (string) get_post_meta($post_id, '_bps_focus_kw', true); }
    public function set_focus_kw($post_id, $v) { return update_post_meta($post_id, '_bps_focus_kw', sanitize_text_field($v)); }

    public function get_meta_desc($post_id)   { return (string) get_post_meta($post_id, '_bps_meta_desc', true); }
    public function set_meta_desc($post_id, $v) { return update_post_meta($post_id, '_bps_meta_desc', sanitize_text_field($v)); }

    public function get_seo_title($post_id)   { return (string) get_post_meta($post_id, '_bps_seo_title', true); }
    public function set_seo_title($post_id, $v) { return update_post_meta($post_id, '_bps_seo_title', sanitize_text_field($v)); }

    public function get_canonical($post_id)   { return (string) get_post_meta($post_id, '_bps_canonical', true); }
    public function set_canonical($post_id, $v) { return update_post_meta($post_id, '_bps_canonical', esc_url_raw($v)); }

    public function get_noindex($post_id)   { return (bool) get_post_meta($post_id, '_bps_noindex', true); }
    public function set_noindex($post_id, $v) { return update_post_meta($post_id, '_bps_noindex', $v ? '1' : '0'); }

    public function handles_schema()    { return true; }
    public function handles_sitemap()   { return true; }
    public function handles_robots()    { return true; }
    public function handles_canonical() { return true; }
    public function handles_og()        { return true; }
}
