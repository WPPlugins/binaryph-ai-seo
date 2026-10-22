<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Yoast_Adapter implements BPS_SEO_Adapter {
    public function id(): string { return 'yoast'; }
    public function label(): string { return 'Yoast SEO'; }
    public function is_active(): bool { return defined('WPSEO_VERSION') || class_exists('WPSEO_Meta'); }

    /**
     * @param int $post_id
     */
    public function get_focus_kw($post_id): string   { return (string) get_post_meta($post_id, '_yoast_wpseo_focuskw', true); }
    /**
     * @param int $post_id
     * @param mixed $v
     * @return bool|int
     */
    public function set_focus_kw($post_id, $v) { return update_post_meta($post_id, '_yoast_wpseo_focuskw', sanitize_text_field($v)); }

    /**
     * @param int $post_id
     */
    public function get_meta_desc($post_id): string   { return (string) get_post_meta($post_id, '_yoast_wpseo_metadesc', true); }
    /**
     * @param int $post_id
     * @param mixed $v
     * @return bool|int
     */
    public function set_meta_desc($post_id, $v) { return update_post_meta($post_id, '_yoast_wpseo_metadesc', sanitize_text_field($v)); }

    /**
     * @param int $post_id
     */
    public function get_seo_title($post_id): string   { return (string) get_post_meta($post_id, '_yoast_wpseo_title', true); }
    /**
     * @param int $post_id
     * @param mixed $v
     * @return bool|int
     */
    public function set_seo_title($post_id, $v) { return update_post_meta($post_id, '_yoast_wpseo_title', sanitize_text_field($v)); }

    /**
     * @param int $post_id
     */
    public function get_canonical($post_id): string   { return (string) get_post_meta($post_id, '_yoast_wpseo_canonical', true); }
    /**
     * @param int $post_id
     * @param mixed $v
     * @return bool|int
     */
    public function set_canonical($post_id, $v) { return update_post_meta($post_id, '_yoast_wpseo_canonical', esc_url_raw($v)); }

    /**
     * @param int $post_id
     */
    public function get_noindex($post_id): bool {
        $v = get_post_meta($post_id, '_yoast_wpseo_meta-robots-noindex', true);
        return $v === '1';
    }
    /**
     * @param int $post_id
     * @param mixed $v
     * @return bool|int
     */
    public function set_noindex($post_id, $v) {
        return update_post_meta($post_id, '_yoast_wpseo_meta-robots-noindex', $v ? '1' : '0');
    }

    public function handles_schema(): bool    { return true; }
    public function handles_sitemap(): bool   { return true; }
    public function handles_robots(): bool    { return false; }
    public function handles_canonical(): bool { return true; }
    public function handles_og(): bool        { return true; }
}
