<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

interface BPS_SEO_Adapter {
    /**
     * @return mixed
     */
    public function id();
    /**
     * @return mixed
     */
    public function label();
    /**
     * @return mixed
     */
    public function is_active();

    /**
     * @param int $post_id
     * @return mixed
     */
    public function get_focus_kw($post_id);
    /**
     * @param int $post_id
     * @param mixed $value
     * @return mixed
     */
    public function set_focus_kw($post_id, $value);

    /**
     * @param int $post_id
     * @return mixed
     */
    public function get_meta_desc($post_id);
    /**
     * @param int $post_id
     * @param mixed $value
     * @return mixed
     */
    public function set_meta_desc($post_id, $value);

    /**
     * @param int $post_id
     * @return mixed
     */
    public function get_seo_title($post_id);
    /**
     * @param int $post_id
     * @param mixed $value
     * @return mixed
     */
    public function set_seo_title($post_id, $value);

    /**
     * @param int $post_id
     * @return mixed
     */
    public function get_canonical($post_id);
    /**
     * @param int $post_id
     * @param mixed $value
     * @return mixed
     */
    public function set_canonical($post_id, $value);

    /**
     * @param int $post_id
     * @return mixed
     */
    public function get_noindex($post_id);
    /**
     * @param int $post_id
     * @param mixed $value
     * @return mixed
     */
    public function set_noindex($post_id, $value);

    /**
     * @return mixed
     */
    public function handles_schema();
    /**
     * @return mixed
     */
    public function handles_sitemap();
    /**
     * @return mixed
     */
    public function handles_robots();
    /**
     * @return mixed
     */
    public function handles_canonical();
    /**
     * @return mixed
     */
    public function handles_og();
}
