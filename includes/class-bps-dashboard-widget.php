<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Dashboard_Widget {
    public static function init() {
        add_action('wp_dashboard_setup', [__CLASS__, 'register']);
    }

    public static function register() {
        if (!BPS_Capabilities::user_can()) return;
        wp_add_dashboard_widget('bps_health_widget', __('SEO Health (BinaryPH AI SEO)', 'binaryph-ai-seo'), [__CLASS__, 'render']);
    }

    public static function render() {
        $score = BPS_Score::compute();
        $totals = BPS_Score::content_totals();
        $missing_kw = max(0, ($totals['posts'] ?? 0) - ($totals['with_kw'] ?? 0));
        $missing_alt = max(0, ($totals['imgs'] ?? 0) - ($totals['imgs_with_alt'] ?? 0));
        // Token-aligned hexes (tokens.css isn't enqueued on the WP dashboard).
        // CSS named 'orange' on the white postbox is 1.97:1 — unreadable.
        $color = $score >= 80 ? '#166534' : ($score >= 60 ? '#b45309' : '#b91c1c');
        ?>
        <p style="font-size:32px;margin:0;color:<?php echo esc_attr($color); ?>"><strong><?php echo (int) $score; ?>/100</strong></p>
        <p>
            <?php /* translators: %d: number of posts that are missing a focus keyword */ ?>
            <?php echo esc_html(sprintf(_n('%d post missing keyword', '%d posts missing keyword', $missing_kw, 'binaryph-ai-seo'), $missing_kw)); ?><br>
            <?php /* translators: %d: number of images that are missing alt text */ ?>
            <?php echo esc_html(sprintf(_n('%d image missing alt text', '%d images missing alt text', $missing_alt, 'binaryph-ai-seo'), $missing_alt)); ?>
        </p>
        <p>
            <a class="button button-primary" href="<?php echo esc_url(admin_url('admin.php?page=binaryph-seo')); ?>">
                <?php esc_html_e('Open BinaryPH AI SEO', 'binaryph-ai-seo'); ?>
            </a>
        </p>
        <?php
    }
}
