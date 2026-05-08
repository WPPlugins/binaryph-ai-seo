<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

interface BPS_SEO_Adapter {
    public function id();
    public function label();
    public function is_active();

    public function get_focus_kw($post_id);
    public function set_focus_kw($post_id, $value);

    public function get_meta_desc($post_id);
    public function set_meta_desc($post_id, $value);

    public function get_seo_title($post_id);
    public function set_seo_title($post_id, $value);

    public function get_canonical($post_id);
    public function set_canonical($post_id, $value);

    public function get_noindex($post_id);
    public function set_noindex($post_id, $value);

    public function handles_schema();
    public function handles_sitemap();
    public function handles_robots();
    public function handles_canonical();
    public function handles_og();
}
