<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Page_Media {
    public static function render(): void {
        if (!BPS_Capabilities::user_can()) wp_die(esc_html__('Insufficient permissions.', 'binaryph-ai-seo'));

        global $wpdb;
        // Per-render aggregates over attachments + image-alt postmeta. There is no core caching API
        // for these aggregates, and they need to reflect the live state when the page is loaded.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $missing_alt = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->posts} p WHERE p.post_type='attachment' AND p.post_mime_type LIKE 'image/%'
             AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} pm WHERE pm.post_id = p.ID AND pm.meta_key='_wp_attachment_image_alt' AND pm.meta_value <> '')"
        );
        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='attachment' AND post_mime_type LIKE 'image/%'");
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        ?>
        <div class="wrap bps-page">
            <?php BPS_Admin_UI::page_header(__('Media', 'binaryph-ai-seo')); ?>
            <?php BPS_Admin_UI::help_card('media', __('Image alt text helps SEO and accessibility', 'binaryph-ai-seo'), __('Alt text describes images for screen readers and Google. We can fill in missing alt text using AI vision.', 'binaryph-ai-seo')); ?>

            <div class="bps-grid">
                <div class="bps-col-4">
                    <div class="bps-stat" data-state="<?php echo $missing_alt > 0 ? 'warn' : 'ok'; ?>">
                        <div class="bps-stat-value"><?php echo esc_html(number_format_i18n($missing_alt)); ?></div>
                        <div class="bps-stat-label"><?php esc_html_e('Images missing alt text', 'binaryph-ai-seo'); ?></div>
                    </div>
                </div>
                <div class="bps-col-4">
                    <div class="bps-stat"><div class="bps-stat-value"><?php echo esc_html(number_format_i18n($total)); ?></div><div class="bps-stat-label"><?php esc_html_e('Total images', 'binaryph-ai-seo'); ?></div></div>
                </div>
            </div>

            <div class="bps-card" style="margin-top:24px">
                <h2><?php esc_html_e('Bulk fill missing alt text', 'binaryph-ai-seo'); ?></h2>

                <?php if ($missing_alt === 0): ?>
                    <?php BPS_Admin_UI::empty_state(
                        '<svg width="80" height="80" viewBox="0 0 80 80" fill="none" stroke="currentColor"><circle cx="40" cy="40" r="30" stroke-width="2"/><path d="M28 40l8 8 16-16" stroke-width="3" stroke-linecap="round"/></svg>',
                        __('Every image has alt text', 'binaryph-ai-seo'),
                        __('Great work: your images are all described.', 'binaryph-ai-seo')
                    ); ?>
                <?php else: ?>
                    <?php
                    $saved_mode = get_option('bps_media_alt_ai_mode', 'heuristic');
                    $has_provider = function_exists('bps_has_any_provider_configured') ? bps_has_any_provider_configured() : false;
                    $providers_url = admin_url('admin.php?page=binaryph-seo-settings&tab=ai-search');
                    ?>
                    <div class="bps-form-row" style="margin-top:0">
                        <label style="display:flex;gap:10px;align-items:flex-start;cursor:pointer;margin-bottom:8px">
                            <input type="radio" name="bps-media-mode" value="heuristic"<?php checked($saved_mode, 'heuristic'); ?> style="margin-top:4px">
                            <span><strong><?php esc_html_e('Without AI', 'binaryph-ai-seo'); ?></strong> <span class="bps-pill" data-state="ready"><?php esc_html_e('recommended', 'binaryph-ai-seo'); ?></span><br>
                                <span class="bps-card-meta"><?php esc_html_e('Builds alt text from the image title or filename. Instant, free, no API calls.', 'binaryph-ai-seo'); ?></span></span>
                        </label>
                        <label style="display:flex;gap:10px;align-items:flex-start;cursor:<?php echo $has_provider ? 'pointer' : 'not-allowed'; ?>;opacity:<?php echo $has_provider ? '1' : '.55'; ?>">
                            <input type="radio" name="bps-media-mode" value="ai"<?php checked($saved_mode, 'ai'); echo $has_provider ? '' : ' disabled'; ?> style="margin-top:4px">
                            <span><strong><?php esc_html_e('With AI', 'binaryph-ai-seo'); ?></strong><br>
                                <span class="bps-card-meta"><?php esc_html_e('Uses your AI provider. Vision-capable providers (Gemini, OpenRouter, Pollinations, Ollama llava) actually look at the image; others fall back to filename. One AI call per image.', 'binaryph-ai-seo'); ?>
                                <?php if (!$has_provider): ?> <a href="<?php echo esc_url($providers_url); ?>"><?php esc_html_e('Add a provider →', 'binaryph-ai-seo'); ?></a><?php endif; ?></span></span>
                        </label>
                    </div>
                    <button type="button" id="bps-media-bulk" class="bps-btn bps-btn-primary" style="margin-top:8px"><?php esc_html_e('Generate alt text for all', 'binaryph-ai-seo'); ?></button>
                    <div id="bps-media-progress" style="margin-top:16px"></div>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }
}
