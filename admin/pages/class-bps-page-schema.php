<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Page_Schema {
    public static function render() {
        if (!BPS_Capabilities::user_can()) wp_die(esc_html__('Insufficient permissions.', 'binaryph-ai-seo'));
        ?>
        <div class="wrap bps-page">
            <?php BPS_Admin_UI::page_header(__('Schema', 'binaryph-ai-seo')); ?>
            <?php BPS_Admin_UI::help_card('schema', __('Make your search results stand out', 'binaryph-ai-seo'), __('Schema (also called rich result info) tells Google extra details about your pages so they can show with stars, prices, FAQs, and more.', 'binaryph-ai-seo')); ?>

            <div class="bps-grid">
                <div class="bps-col-6">
                    <div class="bps-card">
                        <h2><?php esc_html_e('Article', 'binaryph-ai-seo'); ?></h2>
                        <p class="bps-card-meta"><?php esc_html_e('For blog posts. Adds author and publish-date info to search results.', 'binaryph-ai-seo'); ?></p>
                        <p><span class="bps-pill" data-state="<?php echo get_option('bps_schema_article_enabled', '1') === '1' ? 'saved' : 'idle'; ?>"><?php echo get_option('bps_schema_article_enabled', '1') === '1' ? 'On' : 'Off'; ?></span></p>
                    </div>
                </div>
                <div class="bps-col-6">
                    <div class="bps-card">
                        <h2><?php esc_html_e('Breadcrumb', 'binaryph-ai-seo'); ?></h2>
                        <p class="bps-card-meta"><?php esc_html_e('Shows clickable trail in search results.', 'binaryph-ai-seo'); ?></p>
                        <p><span class="bps-pill" data-state="<?php echo get_option('bps_schema_breadcrumb_enabled', '1') === '1' ? 'saved' : 'idle'; ?>"><?php echo get_option('bps_schema_breadcrumb_enabled', '1') === '1' ? 'On' : 'Off'; ?></span></p>
                    </div>
                </div>
                <div class="bps-col-12">
                    <div class="bps-card">
                        <h2><?php esc_html_e('Organization', 'binaryph-ai-seo'); ?></h2>
                        <p class="bps-card-meta"><?php esc_html_e('Tells Google your business name, logo, contact info.', 'binaryph-ai-seo'); ?></p>
                        <p><strong><?php echo esc_html(get_option('bps_org_name', '—')); ?></strong></p>
                        <a class="bps-btn" href="<?php echo esc_url(admin_url('admin.php?page=binaryph-seo-settings&tab=general')); ?>"><?php esc_html_e('Edit organization info', 'binaryph-ai-seo'); ?></a>
                    </div>
                </div>
            </div>

            <p style="margin-top:24px"><a class="bps-btn" href="https://search.google.com/test/rich-results" target="_blank"><?php esc_html_e('Test your pages with Google Rich Results', 'binaryph-ai-seo'); ?></a></p>
        </div>
        <?php
    }
}
