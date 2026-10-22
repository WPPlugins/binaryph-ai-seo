<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

/**
 * Term-level SEO. Stores focus keyword, meta description, SEO title, canonical, noindex
 * as term meta on every public taxonomy. Outputs them on category/tag/term archive pages.
 */
class BPS_Term_SEO {

    const META_KW    = '_bps_focus_kw';
    const META_DESC  = '_bps_meta_desc';
    const META_TITLE = '_bps_seo_title';
    const META_CAN   = '_bps_canonical';
    const META_NOIDX = '_bps_noindex';

    public static function init(): void {
        // Wire taxonomy form/save hooks AFTER `init` priority 99 - custom taxonomies
        // (incl. WooCommerce product_cat, custom-CPT taxonomies) typically register on
        // `init`, so resolving them on `plugins_loaded` would miss them entirely.
        // Front-end output filters can stay on the early hook because they only matter
        // once the_query has resolved.
        add_action('init', [__CLASS__, 'wire_taxonomy_hooks'], 99);

        // Front-end output for term archives.
        add_filter('pre_get_document_title', [__CLASS__, 'filter_title'], 20);
        add_action('wp_head',                [__CLASS__, 'emit_meta'], 1);
    }

    public static function wire_taxonomy_hooks(): void {
        foreach (self::taxonomies() as $tax) {
            add_action("{$tax}_edit_form_fields", [__CLASS__, 'render_edit_fields'], 20, 2);
            add_action("{$tax}_add_form_fields",  [__CLASS__, 'render_add_fields'],  20, 1);
            add_action("edited_$tax",             [__CLASS__, 'save_fields'], 10, 2);
            add_action("created_$tax",            [__CLASS__, 'save_fields'], 10, 2);
        }
    }

    /**
     * @return mixed
     */
    public static function taxonomies() {
        $list = get_taxonomies(['public' => true], 'names');
        unset($list['post_format']);
        return apply_filters('bps_term_seo_taxonomies', array_values($list));
    }

    /**
     * @param string $taxonomy
     * @param \WP_Term $term
     */
    public static function render_edit_fields($term, $taxonomy): void {
        $kw    = get_term_meta($term->term_id, self::META_KW, true);
        $desc  = get_term_meta($term->term_id, self::META_DESC, true);
        $title = get_term_meta($term->term_id, self::META_TITLE, true);
        $can   = get_term_meta($term->term_id, self::META_CAN, true);
        $nox   = get_term_meta($term->term_id, self::META_NOIDX, true);
        wp_nonce_field('bps_term_seo', 'bps_term_seo_nonce');
        ?>
        <tr><th colspan="2"><h2 style="margin:18px 0 6px"><?php esc_html_e('SEO (BinaryPH)', 'binaryph-ai-seo'); ?></h2></th></tr>
        <tr class="form-field">
            <th><label for="bps_term_focus_kw"><?php esc_html_e('Focus keyword', 'binaryph-ai-seo'); ?></label></th>
            <td><input type="text" id="bps_term_focus_kw" name="bps_term_focus_kw" value="<?php echo esc_attr($kw); ?>" class="regular-text"></td>
        </tr>
        <tr class="form-field">
            <th><label for="bps_term_seo_title"><?php esc_html_e('SEO title', 'binaryph-ai-seo'); ?></label></th>
            <td><input type="text" id="bps_term_seo_title" name="bps_term_seo_title" value="<?php echo esc_attr($title); ?>" class="regular-text" maxlength="60"></td>
        </tr>
        <tr class="form-field">
            <th><label for="bps_term_meta_desc"><?php esc_html_e('Search snippet', 'binaryph-ai-seo'); ?></label></th>
            <td><textarea id="bps_term_meta_desc" name="bps_term_meta_desc" rows="2" class="large-text" maxlength="160"><?php echo esc_textarea($desc); ?></textarea></td>
        </tr>
        <tr class="form-field">
            <th><label for="bps_term_canonical"><?php esc_html_e('Canonical URL', 'binaryph-ai-seo'); ?></label></th>
            <td><input type="text" id="bps_term_canonical" name="bps_term_canonical" value="<?php echo esc_attr($can); ?>" class="regular-text"></td>
        </tr>
        <tr class="form-field">
            <th></th>
            <td><label><input type="checkbox" name="bps_term_noindex" value="1" <?php checked($nox, '1'); ?>> <?php esc_html_e('Hide this term from Google (noindex)', 'binaryph-ai-seo'); ?></label></td>
        </tr>
        <?php
    }

    /**
     * @param string $taxonomy
     */
    public static function render_add_fields($taxonomy): void {
        wp_nonce_field('bps_term_seo', 'bps_term_seo_nonce');
        ?>
        <h2 style="margin-top:18px"><?php esc_html_e('SEO (BinaryPH)', 'binaryph-ai-seo'); ?></h2>
        <div class="form-field"><label for="bps_term_focus_kw"><?php esc_html_e('Focus keyword', 'binaryph-ai-seo'); ?></label>
            <input type="text" id="bps_term_focus_kw" name="bps_term_focus_kw" value=""></div>
        <div class="form-field"><label for="bps_term_seo_title"><?php esc_html_e('SEO title', 'binaryph-ai-seo'); ?></label>
            <input type="text" id="bps_term_seo_title" name="bps_term_seo_title" value="" maxlength="60"></div>
        <div class="form-field"><label for="bps_term_meta_desc"><?php esc_html_e('Search snippet', 'binaryph-ai-seo'); ?></label>
            <textarea id="bps_term_meta_desc" name="bps_term_meta_desc" rows="2" maxlength="160"></textarea></div>
        <div class="form-field"><label><input type="checkbox" name="bps_term_noindex" value="1"> <?php esc_html_e('Hide this term from Google (noindex)', 'binaryph-ai-seo'); ?></label></div>
        <?php
    }

    /**
     * @param int $term_id
     * @param int $tt_id
     */
    public static function save_fields($term_id, $tt_id = 0): void {
        if (!isset($_POST['bps_term_seo_nonce']) || !wp_verify_nonce(sanitize_key($_POST['bps_term_seo_nonce']), 'bps_term_seo')) return;
        if (!current_user_can('manage_categories')) return;

        $map = [
            self::META_KW    => 'bps_term_focus_kw',
            self::META_DESC  => 'bps_term_meta_desc',
            self::META_TITLE => 'bps_term_seo_title',
            self::META_CAN   => 'bps_term_canonical',
        ];
        foreach ($map as $meta => $field) {
            if (isset($_POST[$field])) {
                $val = $meta === self::META_DESC
                    ? sanitize_textarea_field(wp_unslash($_POST[$field]))
                    : sanitize_text_field(wp_unslash($_POST[$field]));
                if ($val !== '') update_term_meta($term_id, $meta, $val);
                else delete_term_meta($term_id, $meta);
            }
        }
        update_term_meta($term_id, self::META_NOIDX, !empty($_POST['bps_term_noindex']) ? '1' : '0');
    }

    /**
     * @param string $title
     * @return mixed
     */
    public static function filter_title($title) {
        // Stay silent unless our Native adapter is the active SEO source. In defer/supplement
        // mode (or when a third-party SEO plugin is active alongside Standalone), the third
        // party owns the term-archive title - emitting ours too would duplicate/override it,
        // especially after the migrator copies their term SEO into our _bps_* term meta.
        if (!class_exists('BPS_Native_Output') || !BPS_Native_Output::active()) return $title;
        if (!is_category() && !is_tag() && !is_tax()) return $title;
        $term = get_queried_object();
        if (!$term || empty($term->term_id)) return $title;
        $custom = get_term_meta($term->term_id, self::META_TITLE, true);
        return $custom ?: $title;
    }

    public static function emit_meta(): void {
        // Same coexistence gate as BPS_Native_Output / BPS_Schema: only emit our term-archive
        // description/canonical/robots when Native is the active source, otherwise the
        // third-party SEO plugin's tags would be duplicated on category/tag/tax archives.
        if (!class_exists('BPS_Native_Output') || !BPS_Native_Output::active()) return;
        if (!is_category() && !is_tag() && !is_tax()) return;
        $term = get_queried_object();
        if (!$term || empty($term->term_id)) return;

        $desc = (string) get_term_meta($term->term_id, self::META_DESC, true);
        if ($desc === '') $desc = BPS_Native_Output::trim_text(term_description($term->term_id), 155);
        $can  = (string) get_term_meta($term->term_id, self::META_CAN, true);
        if ($can === '') {
            // Self-referencing, page-aware canonical (page 2 canonicalises to page 2, not page 1).
            $link = get_term_link($term);
            if (!is_wp_error($link)) $can = BPS_Native_Output::with_query_loop_page((string) BPS_Native_Output::paged_url($link, max(1, (int) get_query_var('paged'))));
        }
        $title = (string) get_term_meta($term->term_id, self::META_TITLE, true);
        if ($title === '') $title = $term->name;
        // Robots (term noindex) is applied via wp_robots in BPS_Native_Output::robots().

        echo "\n<!-- BinaryPH AI SEO -->\n";
        if ($desc) printf('<meta name="description" content="%s">' . "\n", esc_attr($desc));
        if ($can)  printf('<link rel="canonical" href="%s">' . "\n", esc_url($can));
        if (get_option('bps_og_tags_enabled', '1') === '1' && $can) {
            BPS_Native_Output::og_common('website', $title, $desc, $can, BPS_Native_Output::share_image());
        }
        echo "<!-- /BinaryPH AI SEO -->\n";
    }
}
