<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Native_Adapter implements BPS_SEO_Adapter {
    public function id(): string { return 'native'; }
    public function label(): string { return 'BinaryPH (Native)'; }
    public function is_active(): bool { return true; }

    /**
     * @param int $post_id
     */
    public function get_focus_kw($post_id): string   { return (string) get_post_meta($post_id, '_bps_focus_kw', true); }
    /**
     * @param int $post_id
     * @param mixed $v
     * @return bool|int
     */
    public function set_focus_kw($post_id, $v) { return update_post_meta($post_id, '_bps_focus_kw', sanitize_text_field($v)); }

    /**
     * @param int $post_id
     */
    public function get_meta_desc($post_id): string   { return (string) get_post_meta($post_id, '_bps_meta_desc', true); }
    /**
     * @param int $post_id
     * @param mixed $v
     * @return bool|int
     */
    public function set_meta_desc($post_id, $v) { return update_post_meta($post_id, '_bps_meta_desc', sanitize_text_field($v)); }

    /**
     * @param int $post_id
     */
    public function get_seo_title($post_id): string   { return (string) get_post_meta($post_id, '_bps_seo_title', true); }
    /**
     * @param int $post_id
     * @param mixed $v
     * @return bool|int
     */
    public function set_seo_title($post_id, $v) { return update_post_meta($post_id, '_bps_seo_title', sanitize_text_field($v)); }

    /**
     * @param int $post_id
     */
    public function get_canonical($post_id): string   { return (string) get_post_meta($post_id, '_bps_canonical', true); }
    /**
     * @param int $post_id
     * @param mixed $v
     * @return bool|int
     */
    public function set_canonical($post_id, $v) { return update_post_meta($post_id, '_bps_canonical', esc_url_raw($v)); }

    /**
     * @param int $post_id
     */
    public function get_noindex($post_id): bool   { return (bool) get_post_meta($post_id, '_bps_noindex', true); }
    /**
     * @param int $post_id
     * @param mixed $v
     * @return bool|int
     */
    public function set_noindex($post_id, $v) { return update_post_meta($post_id, '_bps_noindex', $v ? '1' : '0'); }

    public function handles_schema(): bool    { return true; }
    public function handles_sitemap(): bool   { return true; }
    public function handles_robots(): bool    { return true; }
    public function handles_canonical(): bool { return true; }
    public function handles_og(): bool        { return true; }
}
