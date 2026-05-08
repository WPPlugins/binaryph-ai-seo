<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Page_Sitemap {
    public static function render() {
        if (!BPS_Capabilities::user_can()) wp_die(esc_html__('Insufficient permissions.', 'binaryph-ai-seo'));
        $enabled = get_option('bps_sitemap_enabled', '1') === '1';
        $url = home_url('/sitemap.xml');
        ?>
        <div class="wrap bps-page">
            <?php BPS_Admin_UI::page_header(__('Sitemap', 'binaryph-ai-seo')); ?>
            <?php BPS_Admin_UI::help_card('sitemap', __('Help Google find every page', 'binaryph-ai-seo'), __('A sitemap lists all the pages on your site so Google can find and index them. Submit the URL below to Google Search Console for best results.', 'binaryph-ai-seo')); ?>

            <div class="bps-card">
                <h2><?php esc_html_e('Status', 'binaryph-ai-seo'); ?></h2>
                <p>
                    <span class="bps-pill" data-state="<?php echo $enabled ? 'saved' : 'idle'; ?>"><?php echo $enabled ? esc_html__('Enabled', 'binaryph-ai-seo') : esc_html__('Disabled', 'binaryph-ai-seo'); ?></span>
                </p>
                <?php if ($enabled): ?>
                    <p><?php esc_html_e('Your sitemap is live at:', 'binaryph-ai-seo'); ?></p>
                    <p><a href="<?php echo esc_url($url); ?>" target="_blank"><code><?php echo esc_html($url); ?></code></a></p>
                    <p><a class="bps-btn" href="https://search.google.com/search-console/sitemaps" target="_blank"><?php esc_html_e('Submit to Google Search Console', 'binaryph-ai-seo'); ?></a></p>
                <?php else: ?>
                    <p><?php esc_html_e('Enable the sitemap in Settings → General.', 'binaryph-ai-seo'); ?></p>
                    <a class="bps-btn bps-btn-primary" href="<?php echo esc_url(admin_url('admin.php?page=binaryph-seo-settings#bps_sitemap_enabled')); ?>"><?php esc_html_e('Open settings', 'binaryph-ai-seo'); ?></a>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }
}
