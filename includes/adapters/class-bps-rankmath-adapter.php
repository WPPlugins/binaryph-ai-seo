<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_RankMath_Adapter implements BPS_SEO_Adapter {
    public function id(): string { return 'rankmath'; }
    public function label(): string { return 'Rank Math'; }
    public function is_active(): bool { return defined('RANK_MATH_VERSION') || class_exists('RankMath'); }

    /**
     * rank_math_focus_keyword is a comma-separated list: the first entry is the focus
     * keyword, the rest are secondary keywords (Rank Math PRO). Only the first is ours.
     * @param int $post_id
     */
    public function get_focus_kw($post_id): string {
        $parts = explode(',', (string) get_post_meta($post_id, 'rank_math_focus_keyword', true));
        return trim($parts[0]);
    }
    /**
     * @param int $post_id
     * @param mixed $v
     * @return bool|int
     */
    public function set_focus_kw($post_id, $v) {
        $parts = array_map('trim', explode(',', (string) get_post_meta($post_id, 'rank_math_focus_keyword', true)));
        $secondary = array_values(array_filter(array_slice($parts, 1), static fn($s) => $s !== ''));
        // A comma inside the new keyword would split it into focus + a bogus secondary.
        // Clearing the focus promotes the first secondary (Rank Math has no empty slot).
        $focus = trim(preg_replace('/\s+/', ' ', str_replace(',', ' ', sanitize_text_field($v))));
        $list = $focus !== '' ? array_merge([$focus], $secondary) : $secondary;
        return update_post_meta($post_id, 'rank_math_focus_keyword', implode(',', $list));
    }

    /**
     * @param int $post_id
     */
    public function get_meta_desc($post_id): string   { return (string) get_post_meta($post_id, 'rank_math_description', true); }
    /**
     * @param int $post_id
     * @param mixed $v
     * @return bool|int
     */
    public function set_meta_desc($post_id, $v) { return update_post_meta($post_id, 'rank_math_description', sanitize_text_field($v)); }

    /**
     * @param int $post_id
     */
    public function get_seo_title($post_id): string   { return (string) get_post_meta($post_id, 'rank_math_title', true); }
    /**
     * @param int $post_id
     * @param mixed $v
     * @return bool|int
     */
    public function set_seo_title($post_id, $v) { return update_post_meta($post_id, 'rank_math_title', sanitize_text_field($v)); }

    /**
     * @param int $post_id
     */
    public function get_canonical($post_id): string   { return (string) get_post_meta($post_id, 'rank_math_canonical_url', true); }
    /**
     * @param int $post_id
     * @param mixed $v
     * @return bool|int
     */
    public function set_canonical($post_id, $v) { return update_post_meta($post_id, 'rank_math_canonical_url', esc_url_raw($v)); }

    /**
     * @param int $post_id
     */
    public function get_noindex($post_id): bool {
        $robots = get_post_meta($post_id, 'rank_math_robots', true);
        return is_array($robots) && in_array('noindex', $robots, true);
    }
    /**
     * @param int $post_id
     * @param mixed $v
     * @return bool|int
     */
    public function set_noindex($post_id, $v) {
        $robots = get_post_meta($post_id, 'rank_math_robots', true);
        if (!is_array($robots)) $robots = [];
        $is_noindex = in_array('noindex', $robots, true);
        // No-op when the desired state already matches - earlier we'd rewrite the array
        // every time, which reordered other tokens (`nofollow`, etc.) and promoted the
        // implicit-index default to an explicit `index` token.
        if ((bool) $v === $is_noindex) return false;
        $robots = array_values(array_diff($robots, ['noindex', 'index']));
        if ($v) $robots[] = 'noindex';
        return update_post_meta($post_id, 'rank_math_robots', $robots);
    }

    public function handles_schema(): bool    { return true; }
    public function handles_sitemap(): bool   { return true; }
    public function handles_robots(): bool    { return false; }
    public function handles_canonical(): bool { return true; }
    public function handles_og(): bool        { return true; }
}
