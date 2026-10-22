<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Metabox {
    public static function init(): void {
        add_action('add_meta_boxes', [__CLASS__, 'register']);
        add_action('save_post', [__CLASS__, 'save'], 10, 2);
    }

    /**
     * Post types that get the SEO metabox (and the post-list SEO column, and the REST-
     * registered meta): every public type except attachments. Must be called on/after
     * `init` - CPTs (WooCommerce products included) don't exist before then.
     *
     * @return string[]
     */
    public static function post_types(): array {
        $types = get_post_types(['public' => true], 'names');
        unset($types['attachment']);
        $types = apply_filters('bps_metabox_post_types', array_values($types));
        return array_values(array_filter((array) $types, 'post_type_exists'));
    }

    public static function register(): void {
        foreach (self::post_types() as $t) {
            add_meta_box('bps_metabox', __('BinaryPH AI SEO', 'binaryph-ai-seo'), [__CLASS__, 'render'], $t, 'normal', 'high');
        }
    }

    /**
     * Registers the metabox's simple meta keys for the REST API so the block editor
     * (and any REST client) can read/write them. Protected (_-prefixed) keys need an
     * explicit auth_callback to be writable over REST. Hooked on `init` from utils.php
     * (this class only autoloads in wp-admin, but block-editor saves are REST requests).
     */
    public static function register_meta(): void {
        $keys = [
            '_bps_focus_kw'   => 'sanitize_text_field',
            '_bps_seo_title'  => 'sanitize_text_field',
            '_bps_meta_desc'  => 'sanitize_text_field',
            '_bps_canonical'  => 'esc_url_raw',
            '_bps_noindex'    => [__CLASS__, 'sanitize_flag'],
        ];
        $auth = function ($allowed, $meta_key, $object_id) {
            return current_user_can('edit_post', (int) $object_id);
        };
        foreach (self::post_types() as $type) {
            foreach ($keys as $key => $sanitize) {
                register_post_meta($type, $key, [
                    'type'              => 'string',
                    'single'            => true,
                    'show_in_rest'      => true,
                    'sanitize_callback' => $sanitize,
                    'auth_callback'     => $auth,
                ]);
            }
            register_post_meta($type, '_bps_primary_category', [
                'type'              => 'integer',
                'single'            => true,
                'show_in_rest'      => true,
                'sanitize_callback' => 'absint',
                'auth_callback'     => $auth,
            ]);
        }
    }

    /**
     * '1'/'0' string flag, matching what the native adapter stores for noindex.
     * @param mixed $value
     */
    public static function sanitize_flag($value): string {
        return !empty($value) ? '1' : '0'; // empty() is also true for '0'
    }

    /**
     * @param \WP_Post $post
     */
    public static function render($post): void {
        $a = BPS_Adapter_Factory::primary();
        $kw = $a->get_focus_kw($post->ID);
        $desc = $a->get_meta_desc($post->ID);
        $title = $a->get_seo_title($post->ID);
        $canonical = $a->get_canonical($post->ID);
        $noindex = $a->get_noindex($post->ID);

        $faq_items   = get_post_meta($post->ID, '_bps_faq_items', true) ?: [];
        $custom_json = get_post_meta($post->ID, '_bps_custom_jsonld', true);
        $primary_cat = (int) get_post_meta($post->ID, '_bps_primary_category', true);

        // The Regenerate / AI helper REST routes are gated on the plugin capability
        // (bps_manage_seo or manage_options), not on edit_post - Editors and Authors can
        // edit this box but every AI click would 403. Hide the buttons for them instead.
        $can_ai = BPS_Capabilities::user_can();

        // Set by save() when the pasted JSON-LD did not parse (the previous value was kept).
        $jsonld_invalid_key = 'bps_jsonld_invalid_' . get_current_user_id();
        $jsonld_invalid = (int) get_transient($jsonld_invalid_key) === (int) $post->ID;
        if ($jsonld_invalid) delete_transient($jsonld_invalid_key);
        $jsonld_warn_key = 'bps_jsonld_warn_' . get_current_user_id();
        $jsonld_warn = get_transient($jsonld_warn_key);
        $jsonld_warnings = (is_array($jsonld_warn) && (int) ($jsonld_warn['post'] ?? 0) === (int) $post->ID) ? (array) $jsonld_warn['warnings'] : [];
        if ($jsonld_warnings) delete_transient($jsonld_warn_key);

        wp_nonce_field('bps_metabox', 'bps_metabox_nonce');
        ?>
        <div class="bps-metabox" data-post-id="<?php echo esc_attr((string) $post->ID); ?>" data-can-ai="<?php echo $can_ai ? '1' : '0'; ?>">
            <div class="bps-form-row">
                <label for="bps_focus_kw"><?php esc_html_e('Focus keyword', 'binaryph-ai-seo'); ?> <?php BPS_Admin_UI::tip(__('The main word people search for to find this page.', 'binaryph-ai-seo')); ?></label>
                <div style="display:flex;gap:8px">
                    <input type="text" id="bps_focus_kw" name="bps_focus_kw" value="<?php echo esc_attr($kw); ?>" style="flex:1">
                    <?php if ($can_ai): ?>
                    <button type="button" class="bps-btn bps-regen" data-field="focus_kw"><?php esc_html_e('Regenerate', 'binaryph-ai-seo'); ?></button>
                    <?php endif; ?>
                </div>
            </div>

            <div class="bps-form-row">
                <label for="bps_seo_title"><?php esc_html_e('SEO title', 'binaryph-ai-seo'); ?> <?php BPS_Admin_UI::tip(__('The title shown in Google search results. Often shorter and punchier than the page title.', 'binaryph-ai-seo')); ?></label>
                <div style="display:flex;gap:8px">
                    <input type="text" id="bps_seo_title" name="bps_seo_title" value="<?php echo esc_attr($title); ?>" maxlength="60" style="flex:1">
                    <?php if ($can_ai): ?>
                    <button type="button" class="bps-btn bps-regen" data-field="seo_title"><?php esc_html_e('Regenerate', 'binaryph-ai-seo'); ?></button>
                    <?php endif; ?>
                </div>
                <div class="bps-counter" id="bps_seo_title_count">0/60</div>
            </div>

            <div class="bps-form-row">
                <label for="bps_meta_desc"><?php esc_html_e('Search snippet', 'binaryph-ai-seo'); ?> <?php BPS_Admin_UI::tip(__('The short text that shows under your title in Google. Aim for 120-155 characters.', 'binaryph-ai-seo')); ?></label>
                <div style="display:flex;gap:8px">
                    <textarea id="bps_meta_desc" name="bps_meta_desc" rows="2" maxlength="160" style="flex:1"><?php echo esc_textarea($desc); ?></textarea>
                    <?php if ($can_ai): ?>
                    <button type="button" class="bps-btn bps-regen" data-field="meta_desc"><?php esc_html_e('Regenerate', 'binaryph-ai-seo'); ?></button>
                    <?php endif; ?>
                </div>
                <div class="bps-counter" id="bps_meta_desc_count">0/160</div>
            </div>

            <div class="bps-form-row">
                <label><?php esc_html_e('SERP preview', 'binaryph-ai-seo'); ?></label>
                <div class="bps-serp" id="bps-serp">
                    <div class="bps-serp-url"><?php
                        $permalink = get_permalink($post->ID);
                        echo esc_html((string) wp_parse_url($permalink, PHP_URL_HOST) . (string) wp_parse_url($permalink, PHP_URL_PATH));
                    ?></div>
                    <div class="bps-serp-title" id="bps-serp-title"><?php echo esc_html($title ?: $post->post_title); ?></div>
                    <div class="bps-serp-desc" id="bps-serp-desc"><?php echo esc_html($desc); ?></div>
                </div>
            </div>

            <!-- AI assistance - runs on user's own provider account -->
            <div class="bps-ai-panel">
                <div class="bps-ai-panel-head">
                    <span class="bps-ai-badge">🤖 <?php esc_html_e('AI', 'binaryph-ai-seo'); ?></span>
                    <span class="bps-ai-panel-title"><?php esc_html_e('Helpers powered by your own AI provider', 'binaryph-ai-seo'); ?></span>
                    <span class="bps-ai-panel-note"><?php esc_html_e('Calls go from your server to the API key you configured. We never see your prompts or content.', 'binaryph-ai-seo'); ?></span>
                </div>
                <?php if ($can_ai): ?>
                <div class="bps-ai-buttons">
                    <button type="button" class="bps-btn bps-ai-faq"         data-id="<?php echo (int) $post->ID; ?>">❓ <?php esc_html_e('Generate FAQs', 'binaryph-ai-seo'); ?></button>
                    <button type="button" class="bps-btn bps-ai-slug"        data-id="<?php echo (int) $post->ID; ?>">🔗 <?php esc_html_e('Suggest slug', 'binaryph-ai-seo'); ?></button>
                    <button type="button" class="bps-btn bps-ai-readability" data-id="<?php echo (int) $post->ID; ?>">📖 <?php esc_html_e('Readability score', 'binaryph-ai-seo'); ?></button>
                    <button type="button" class="bps-btn bps-ai-internal"    data-id="<?php echo (int) $post->ID; ?>">🕸️ <?php esc_html_e('Internal-link ideas', 'binaryph-ai-seo'); ?></button>
                </div>
                <div class="bps-ai-result" id="bps-ai-result"></div>
                <?php else: ?>
                <p class="description bps-ai-no-access"><?php esc_html_e('AI suggestions (Regenerate, FAQs, slug, readability, internal links) are available to SEO managers only. You can still edit every field here by hand; ask an administrator for access if you need the AI helpers.', 'binaryph-ai-seo'); ?></p>
                <?php endif; ?>
            </div>

            <!-- FAQ items (also writable by AI generate) -->
            <details<?php echo !empty($faq_items) ? ' open' : ''; ?>>
                <summary><?php esc_html_e('FAQ schema (Q&A list)', 'binaryph-ai-seo'); ?></summary>
                <div id="bps-faq-list">
                    <?php
                    $faq_items = is_array($faq_items) ? $faq_items : [];
                    if (empty($faq_items)) $faq_items = [['q' => '', 'a' => '']];
                    foreach ($faq_items as $i => $f): ?>
                        <div class="bps-faq-row" style="border:1px solid var(--bps-border);border-radius:8px;padding:10px;margin-bottom:8px">
                            <input type="text" name="bps_faq_q[]" placeholder="<?php esc_attr_e('Question', 'binaryph-ai-seo'); ?>" value="<?php echo esc_attr($f['q'] ?? ''); ?>" style="width:100%;margin-bottom:6px">
                            <textarea name="bps_faq_a[]" rows="2" placeholder="<?php esc_attr_e('Answer', 'binaryph-ai-seo'); ?>" style="width:100%"><?php echo esc_textarea($f['a'] ?? ''); ?></textarea>
                            <button type="button" class="bps-btn bps-faq-remove" style="margin-top:6px"><?php esc_html_e('Remove', 'binaryph-ai-seo'); ?></button>
                        </div>
                    <?php endforeach; ?>
                </div>
                <button type="button" class="bps-btn" id="bps-faq-add"><?php esc_html_e('+ Add FAQ', 'binaryph-ai-seo'); ?></button>
            </details>

            <details>
                <summary><?php esc_html_e('Advanced', 'binaryph-ai-seo'); ?></summary>

                <?php
                // Primary category - shown when the post has 2+ terms in its primary taxonomy.
                // `wp_get_post_categories()` is hard-coded to the `category` taxonomy, so it
                // returned [] for products and the field never rendered. Branch by post type.
                $primary_tax = $post->post_type === 'product' ? 'product_cat' : 'category';
                if (in_array($post->post_type, ['post', 'product'], true) && taxonomy_exists($primary_tax)) {
                    $term_ids = wp_get_object_terms($post->ID, $primary_tax, ['fields' => 'ids']);
                    if (!is_wp_error($term_ids) && count($term_ids) >= 2) {
                        $term_list = get_terms(['taxonomy' => $primary_tax, 'include' => $term_ids, 'hide_empty' => false]);
                        ?>
                        <div class="bps-form-row">
                            <label for="bps_primary_category"><?php esc_html_e('Primary category', 'binaryph-ai-seo'); ?></label>
                            <select id="bps_primary_category" name="bps_primary_category">
                                <option value="0"><?php esc_html_e('Auto', 'binaryph-ai-seo'); ?></option>
                                <?php foreach ($term_list as $t): ?>
                                    <option value="<?php echo (int) $t->term_id; ?>" <?php selected($primary_cat, $t->term_id); ?>><?php echo esc_html($t->name); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php
                    }
                }
                ?>

                <div class="bps-form-row">
                    <label for="bps_canonical"><?php esc_html_e('Preferred URL for duplicates', 'binaryph-ai-seo'); ?> <?php BPS_Admin_UI::tip(__('Tells search engines which version to index when content is duplicated. Leave blank in most cases.', 'binaryph-ai-seo')); ?></label>
                    <input type="text" id="bps_canonical" name="bps_canonical" value="<?php echo esc_attr($canonical); ?>" placeholder="https://...">
                </div>

                <div class="bps-form-row">
                    <label><input type="checkbox" name="bps_noindex" value="1" <?php checked($noindex); ?>> <?php esc_html_e('Hide from Google (noindex)', 'binaryph-ai-seo'); ?></label>
                    <p class="description"><?php esc_html_e('When checked, Google will not show this page in search results.', 'binaryph-ai-seo'); ?></p>
                </div>

                <div class="bps-form-row">
                    <label for="bps_custom_jsonld">
                        <?php esc_html_e('Custom JSON-LD schema', 'binaryph-ai-seo'); ?>
                        <span class="bps-validate-badge" id="bps-jsonld-badge" data-state="empty"><?php esc_html_e('empty', 'binaryph-ai-seo'); ?></span>
                        <?php BPS_Admin_UI::tip(__('Paste a valid JSON-LD object: it will be emitted in <head>.', 'binaryph-ai-seo')); ?>
                    </label>
                    <textarea id="bps_custom_jsonld" name="bps_custom_jsonld" rows="6" style="font-family:ui-monospace,Menlo,monospace;font-size:12px" placeholder='{"@context":"https://schema.org","@type":"...","name":"..."}'><?php echo esc_textarea($custom_json); ?></textarea>
                    <?php if ($jsonld_invalid): ?>
                        <p class="description" style="color:var(--bps-error)"><?php esc_html_e('The custom JSON-LD you last saved was not valid JSON, so it was not saved: the previous value is shown above.', 'binaryph-ai-seo'); ?></p>
                    <?php endif; ?>
                    <?php if ($jsonld_warnings): ?>
                        <div class="description" style="color:var(--bps-warning)" role="status">
                            <p><?php esc_html_e('Saved, with these problems to fix:', 'binaryph-ai-seo'); ?></p>
                            <ul style="list-style:disc;margin-left:18px">
                                <?php foreach ($jsonld_warnings as $w): ?><li><?php echo esc_html((string) $w); ?></li><?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>
                </div>
            </details>
        </div>
        <?php
    }

    /**
     * @param \WP_Post $post
     * @param int $post_id
     */
    public static function save($post_id, $post): void {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (defined('REST_REQUEST') && REST_REQUEST) return;
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) return;
        if (!isset($_POST['bps_metabox_nonce']) || !wp_verify_nonce(sanitize_key($_POST['bps_metabox_nonce']), 'bps_metabox')) return;
        if (!current_user_can('edit_post', $post_id)) return;

        if (isset($_POST['bps_focus_kw']))  bps_set_field($post_id, 'focus_kw',  sanitize_text_field(wp_unslash($_POST['bps_focus_kw'])),  'metabox');
        if (isset($_POST['bps_seo_title'])) bps_set_field($post_id, 'seo_title', sanitize_text_field(wp_unslash($_POST['bps_seo_title'])), 'metabox');
        if (isset($_POST['bps_meta_desc'])) bps_set_field($post_id, 'meta_desc', sanitize_textarea_field(wp_unslash($_POST['bps_meta_desc'])), 'metabox');
        if (isset($_POST['bps_canonical'])) bps_set_field($post_id, 'canonical', esc_url_raw(wp_unslash($_POST['bps_canonical'])), 'metabox');
        BPS_Adapter_Factory::primary()->set_noindex($post_id, !empty($_POST['bps_noindex']));

        // FAQ items
        if (isset($_POST['bps_faq_q'], $_POST['bps_faq_a']) && is_array($_POST['bps_faq_q']) && is_array($_POST['bps_faq_a'])) {
            $items = [];
            $qs = array_map('sanitize_text_field', wp_unslash($_POST['bps_faq_q']));
            $as = array_map('sanitize_textarea_field', wp_unslash($_POST['bps_faq_a']));
            $n = max(count($qs), count($as));
            for ($i = 0; $i < $n; $i++) {
                $q = trim((string) ($qs[$i] ?? ''));
                $ans = trim((string) ($as[$i] ?? ''));
                if ($q !== '' && $ans !== '') $items[] = ['q' => $q, 'a' => $ans];
            }
            if (!empty($items)) {
                update_post_meta($post_id, '_bps_faq_items', $items);
            } else {
                delete_post_meta($post_id, '_bps_faq_items');
            }
        }

        // Custom JSON-LD - validate before saving. Text sanitizers are the wrong tool here:
        // sanitize_textarea_field strips percent-encoded octets (%20 in URLs) and anything
        // tag-shaped inside JSON strings, silently corrupting valid schema. Instead the
        // raw input must decode to an object/array and is stored re-encoded, so only
        // well-formed JSON (never markup) reaches the meta.
        if (isset($_POST['bps_custom_jsonld'])) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated by json_decode and re-serialized by wp_json_encode below.
            $raw = trim((string) wp_unslash($_POST['bps_custom_jsonld']));
            if ($raw === '') {
                delete_post_meta($post_id, '_bps_custom_jsonld');
            } else {
                $decoded = json_decode($raw, true);
                $encoded = is_array($decoded) ? wp_json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : false;
                if (is_string($encoded)) {
                    // update_post_meta() unslashes - slash first or every \" / \\ escape
                    // inside the JSON is lost.
                    update_post_meta($post_id, '_bps_custom_jsonld', wp_slash($encoded));
                    $warnings = BPS_Schema_Lint::check($decoded);
                    if ($warnings) set_transient('bps_jsonld_warn_' . get_current_user_id(), ['post' => (int) $post_id, 'warnings' => $warnings], 10 * MINUTE_IN_SECONDS);
                } else {
                    // Keep the previous value; tell the user on the next render.
                    set_transient('bps_jsonld_invalid_' . get_current_user_id(), (int) $post_id, 10 * MINUTE_IN_SECONDS);
                }
            }
        }

        // Primary category
        if (isset($_POST['bps_primary_category'])) {
            $pc = (int) $_POST['bps_primary_category'];
            if ($pc > 0) update_post_meta($post_id, '_bps_primary_category', $pc);
            else delete_post_meta($post_id, '_bps_primary_category');
        }
    }
}
