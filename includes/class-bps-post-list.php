<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

/**
 * Adds the SEO Score column to post-list tables and a Bulk Edit "Hide from Google" toggle.
 */
class BPS_Post_List {
    public static function init(): void {
        // Column hooks are per post type, and init() runs on plugins_loaded - before any
        // CPT (WooCommerce's product included) is registered on `init`, so a type check
        // here was always false for them. Defer to admin_init, when all types exist.
        add_action('admin_init', [__CLASS__, 'register_columns']);
        // Register bulk-edit and save hooks ONCE - they're not post-type-scoped.
        add_action('bulk_edit_custom_box', [__CLASS__, 'bulk_edit_field'], 10, 2);
        add_action('save_post', [__CLASS__, 'save_bulk_edit'], 10, 2);
    }

    public static function register_columns(): void {
        foreach (self::supported_types() as $type) {
            add_filter("manage_{$type}_posts_columns", [__CLASS__, 'add_column']);
            add_action("manage_{$type}_posts_custom_column", [__CLASS__, 'render_column'], 10, 2);
        }
    }

    /**
     * Same population as the metabox: public post types except attachments (filterable).
     * @return array<string>
     */
    public static function supported_types() {
        return BPS_Metabox::post_types();
    }

    /**
     * @return mixed[]
     * @param mixed $columns
     */
    public static function add_column($columns): array {
        $new = [];
        foreach ($columns as $key => $label) {
            $new[$key] = $label;
            if ($key === 'title') {
                $new['bps_score'] = __('SEO', 'binaryph-ai-seo');
            }
        }
        return $new;
    }

    /**
     * @param mixed $column
     * @param int $post_id
     */
    public static function render_column($column, $post_id): void {
        if ($column !== 'bps_score') return;
        $score = self::per_post_score($post_id);
        // Darker greens/ambers than WP's palette: white 11px text on #00a32a is
        // 3.35:1 and on #dba617 only 2.22:1 - both fail WCAG for normal text.
        $color = $score >= 80 ? '#166534' : ($score >= 50 ? '#b45309' : '#d63638');
        echo '<span title="' . esc_attr__('Click to edit and improve', 'binaryph-ai-seo') . '" style="display:inline-block;min-width:36px;padding:2px 6px;border-radius:999px;background:' . esc_attr($color) . ';color:#fff;font-weight:600;font-size:11px;text-align:center">' . (int) $score . '</span>';
    }

    /**
     * Lightweight per-post score: 0-100 based on the four core fields.
     * Cached in post meta to avoid recomputing on every list render.
     * @param mixed $post_id
     */
    public static function per_post_score($post_id): int {
        $cached = get_post_meta($post_id, '_bps_post_score', true);
        $cached_at = (int) get_post_meta($post_id, '_bps_post_score_at', true);
        $modified = get_post_modified_time('U', true, $post_id);
        if ($cached !== '' && $cached_at >= $modified) return (int) $cached;

        $a = BPS_Adapter_Factory::primary();
        $score = 0;
        if ($a->get_focus_kw($post_id) !== '')  $score += 30;
        if ($a->get_meta_desc($post_id) !== '') $score += 30;
        if ($a->get_seo_title($post_id) !== '') $score += 20;
        $thumb = get_post_thumbnail_id($post_id);
        if (!$thumb || get_post_meta($thumb, '_wp_attachment_image_alt', true) !== '') $score += 10;
        $word_count = str_word_count(wp_strip_all_tags(get_post_field('post_content', $post_id)));
        if ($word_count >= 300) $score += 10;

        update_post_meta($post_id, '_bps_post_score', $score);
        update_post_meta($post_id, '_bps_post_score_at', time());
        return $score;
    }

    /**
     * @param mixed $column
     * @param string $post_type
     */
    public static function bulk_edit_field($column, $post_type): void {
        if ($column !== 'bps_score') return;
        if (!in_array($post_type, self::supported_types(), true)) return;
        ?>
        <fieldset class="inline-edit-col-right">
            <div class="inline-edit-col">
                <label class="inline-edit-group">
                    <span class="title"><?php esc_html_e('SEO', 'binaryph-ai-seo'); ?></span>
                    <select name="bps_bulk_noindex">
                        <option value=""><?php esc_html_e('(no change)', 'binaryph-ai-seo'); ?></option>
                        <option value="1"><?php esc_html_e('Hide from Google', 'binaryph-ai-seo'); ?></option>
                        <option value="0"><?php esc_html_e('Show in Google', 'binaryph-ai-seo'); ?></option>
                    </select>
                </label>
            </div>
        </fieldset>
        <?php wp_nonce_field('bps_bulk_edit', 'bps_bulk_edit_nonce', false);
    }

    /**
     * @param \WP_Post $post
     * @param int $post_id
     */
    public static function save_bulk_edit($post_id, $post): void {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (defined('REST_REQUEST') && REST_REQUEST) return;
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) return;
        if (!isset($_REQUEST['bps_bulk_edit_nonce'])) return;
        if (!wp_verify_nonce(sanitize_key($_REQUEST['bps_bulk_edit_nonce']), 'bps_bulk_edit')) return;
        if (!current_user_can('edit_post', $post_id)) return;

        if (isset($_REQUEST['bps_bulk_noindex'])) {
            $raw = sanitize_key(wp_unslash($_REQUEST['bps_bulk_noindex']));
            if ($raw === '0' || $raw === '1') {
                $val = $raw === '1';
                $primary = BPS_Adapter_Factory::primary();
                $old = $primary->get_noindex($post_id) ? '1' : '0';
                $primary->set_noindex($post_id, $val);
                BPS_Audit_Logger::log($post_id, 'noindex', $old, $val ? '1' : '0', 'bulk-edit');
            }
        }
    }

    /**
     * @param mixed $post_id
     */
    public static function bust_score_cache($post_id): void {
        delete_post_meta($post_id, '_bps_post_score');
        delete_post_meta($post_id, '_bps_post_score_at');
    }
}

add_action('save_post', function ($post_id) {
    if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) return;
    BPS_Post_List::bust_score_cache($post_id);
});
