<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Page_Sitemap {
    public static function render(): void {
        if (!BPS_Capabilities::user_can()) wp_die(esc_html__('Insufficient permissions.', 'binaryph-ai-seo'));
        $enabled = get_option('bps_sitemap_enabled', '1') === '1';
        $ours    = BPS_Sitemap::serving();
        $url     = BPS_Sitemap::url();
        ?>
        <div class="wrap bps-page">
            <?php BPS_Admin_UI::page_header(__('Sitemap', 'binaryph-ai-seo')); ?>
            <?php BPS_Admin_UI::help_card('sitemap', __('Help Google find every page', 'binaryph-ai-seo'), __('A sitemap lists all the pages on your site so Google can find and index them. Submit the URL below to Google Search Console and Bing Webmaster Tools. Search Console may show "0 discovered pages" for a few hours after submitting while it reads each part of the sitemap.', 'binaryph-ai-seo')); ?>

            <div class="bps-card">
                <h2><?php esc_html_e('Status', 'binaryph-ai-seo'); ?></h2>
                <p>
                    <span class="bps-pill" data-state="<?php echo $ours ? 'saved' : 'idle'; ?>"><?php
                        if ($ours) esc_html_e('Enabled', 'binaryph-ai-seo');
                        elseif ($enabled) esc_html_e('Handled by another SEO plugin', 'binaryph-ai-seo');
                        else esc_html_e('Disabled', 'binaryph-ai-seo');
                    ?></span>
                </p>
                <?php if ($url): ?>
                    <p><?php esc_html_e('Your sitemap is live at:', 'binaryph-ai-seo'); ?></p>
                    <p><a href="<?php echo esc_url($url); ?>" target="_blank" rel="noopener"><code><?php echo esc_html($url); ?></code></a></p>
                    <p>
                        <a class="bps-btn" href="https://search.google.com/search-console/sitemaps" target="_blank" rel="noopener"><?php esc_html_e('Submit to Google Search Console', 'binaryph-ai-seo'); ?></a>
                        <a class="bps-btn" href="https://www.bing.com/webmasters/sitemaps" target="_blank" rel="noopener"><?php esc_html_e('Submit to Bing Webmaster Tools', 'binaryph-ai-seo'); ?></a>
                    </p>
                <?php endif; ?>
                <?php if ($ours): ?>
                    <h3><?php esc_html_e('What it contains', 'binaryph-ai-seo'); ?></h3>
                    <ul>
                        <?php foreach (BPS_Sitemap::types() as $type):
                            $obj = get_post_type_object($type);
                            $n = (int) (wp_count_posts($type)->publish ?? 0);
                            if (!$obj || !$n) continue; ?>
                            <li><?php echo esc_html($obj->labels->name); ?>: <?php
                                /* translators: %d: number of published items */
                                echo esc_html(sprintf(_n('%d published', '%d published', $n, 'binaryph-ai-seo'), $n)); ?></li>
                        <?php endforeach; ?>
                        <?php foreach (BPS_Sitemap::taxonomies() as $tax):
                            $obj = get_taxonomy($tax); ?>
                            <li><?php echo esc_html($obj ? $obj->labels->name : $tax); ?> <?php esc_html_e('(archive pages with posts)', 'binaryph-ai-seo'); ?></li>
                        <?php endforeach; ?>
                    </ul>
                    <p class="description"><?php esc_html_e('Posts marked "Hide from Google", password-protected posts and empty or hidden categories are left out automatically. Featured images are included as image sitemap entries.', 'binaryph-ai-seo'); ?></p>
                <?php elseif (!$enabled): ?>
                    <p><?php esc_html_e('Enable the sitemap in Settings → General.', 'binaryph-ai-seo'); ?></p>
                    <a class="bps-btn bps-btn-primary" href="<?php echo esc_url(admin_url('admin.php?page=binaryph-seo-settings#bps_sitemap_enabled')); ?>"><?php esc_html_e('Open settings', 'binaryph-ai-seo'); ?></a>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }
}
