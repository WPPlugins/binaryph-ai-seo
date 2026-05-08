<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Setup_Wizard {
    public static function init() {
        // Rendering wired through hidden submenu in BPS_Admin_Menu.
    }

    public static function render() {
        if (!BPS_Capabilities::user_can()) wp_die(esc_html__('Insufficient permissions.', 'binaryph-ai-seo'));
        $is_rerun = get_option('bps_quick_setup_complete', '0') === '1';
        $active_preset = get_option('bps_active_preset', '');
        $preset_summaries = [
            'blog'        => __('Sets schedule to daily and turns on Article schema.', 'binaryph-ai-seo'),
            'woocommerce' => __('Daily schedule, Article schema, image-vision alt-text, product-schema augment.', 'binaryph-ai-seo'),
            'news'        => __('Hourly schedule, daily digest, Article schema.', 'binaryph-ai-seo'),
        ];
        ?>
        <div class="wrap bps-page">
            <div class="bps-wizard">
                <h1 style="text-align:center"><?php
                    echo esc_html($is_rerun
                        ? __('Re-open Setup', 'binaryph-ai-seo')
                        : __('Welcome to BinaryPH AI SEO', 'binaryph-ai-seo'));
                ?></h1>
                <p style="text-align:center;color:var(--bps-text-muted);max-width:600px;margin:0 auto 24px">
                    <?php echo esc_html($is_rerun
                        ? __('Switch profile any time. Picking a preset overwrites that preset\'s specific settings only — your other customisations stay.', 'binaryph-ai-seo')
                        : __('Set up your SEO in 60 seconds. Pick the fast lane or the manual path.', 'binaryph-ai-seo'));
                    ?>
                </p>

                <?php if (!$is_rerun): ?>
                <div style="background:#eff5ff;border:1px solid rgba(29,78,216,.25);border-left:4px solid #1d4ed8;border-radius:10px;padding:14px 16px;margin:0 auto 24px;max-width:600px">
                    <strong style="color:#1d4ed8">🔑 <?php esc_html_e('Your AI runs on your own account', 'binaryph-ai-seo'); ?></strong><br>
                    <span style="color:var(--bps-text)"><?php esc_html_e('You bring your own API key from a provider you choose. AI calls go straight from your server to your provider — BinaryPH never proxies, stores, or resells your usage. Most providers offer a free tier to start.', 'binaryph-ai-seo'); ?></span>
                </div>
                <?php endif; ?>

                <div class="bps-card">
                    <h2><?php echo esc_html($is_rerun
                        ? __('Pick a profile or reset to defaults', 'binaryph-ai-seo')
                        : __('How would you like to start?', 'binaryph-ai-seo'));
                    ?></h2>
                    <p class="bps-card-meta"><?php echo esc_html($is_rerun
                        ? __('You\'ve already run setup once. Quick Setup now only fills options that are missing — to wipe customisations and start fresh, use Reset to defaults below.', 'binaryph-ai-seo')
                        : __('We recommend Quick Setup. You can change anything later.', 'binaryph-ai-seo'));
                    ?></p>

                    <div style="margin-top:16px">
                        <?php if ($is_rerun): ?>
                            <button type="button" id="bps-quick-setup" class="bps-quick-setup-rerun">
                                <span class="bps-quick-setup-icon" aria-hidden="true">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a9 9 0 1 1-3-6.7"/><polyline points="21 4 21 10 15 10"/></svg>
                                </span>
                                <span class="bps-quick-setup-text">
                                    <strong><?php esc_html_e('Fill missing options', 'binaryph-ai-seo'); ?></strong>
                                    <span class="bps-card-meta"><?php esc_html_e('Safe re-run — only writes options you haven\'t set. Your customisations stay.', 'binaryph-ai-seo'); ?></span>
                                </span>
                                <span class="bps-quick-setup-cta" aria-hidden="true">→</span>
                            </button>
                        <?php else: ?>
                            <button type="button" id="bps-quick-setup" class="bps-btn bps-btn-hero is-pulsing" style="width:100%">
                                <span aria-hidden="true">⚡</span>
                                <span><?php esc_html_e('Quick Setup — apply best defaults', 'binaryph-ai-seo'); ?></span>
                            </button>
                            <p class="bps-card-meta" style="text-align:center;margin-top:8px">
                                <?php esc_html_e('Turns on sitemap, schema, social tags, and daily automation. You will need a free API key from a provider — we will guide you to one after.', 'binaryph-ai-seo'); ?>
                            </p>
                        <?php endif; ?>
                    </div>

                    <h3 style="margin-top:32px"><?php esc_html_e('Or pick a profile that matches your site', 'binaryph-ai-seo'); ?></h3>
                    <div class="bps-wizard-cards">
                        <?php foreach (BPS_Presets::presets() as $id => $p): ?>
                            <button type="button" class="bps-preset-card<?php echo $active_preset === $id ? ' is-active' : ''; ?>" data-preset="<?php echo esc_attr($id); ?>">
                                <h3><?php echo esc_html($p['label']); ?><?php if ($active_preset === $id): ?> <span class="bps-pill" data-state="ready"><?php esc_html_e('current', 'binaryph-ai-seo'); ?></span><?php endif; ?></h3>
                                <p><?php echo esc_html($p['description']); ?></p>
                                <?php if (!empty($preset_summaries[$id])): ?>
                                    <p class="bps-card-meta" style="margin-top:8px"><strong><?php esc_html_e('Overwrites:', 'binaryph-ai-seo'); ?></strong> <?php echo esc_html($preset_summaries[$id]); ?></p>
                                <?php endif; ?>
                            </button>
                        <?php endforeach; ?>
                    </div>

                    <?php if ($is_rerun): ?>
                        <h3 style="margin-top:32px"><?php esc_html_e('Reset to defaults', 'binaryph-ai-seo'); ?></h3>
                        <p class="bps-card-meta"><?php esc_html_e('Wipes your customisations and re-applies every default. Your AI keys are not touched.', 'binaryph-ai-seo'); ?></p>
                        <p>
                            <button type="button" id="bps-reset-defaults" class="bps-btn bps-btn-danger">
                                <?php esc_html_e('Reset to defaults', 'binaryph-ai-seo'); ?>
                            </button>
                        </p>
                    <?php endif; ?>

                    <h3 style="margin-top:32px"><?php esc_html_e('Or set up manually', 'binaryph-ai-seo'); ?></h3>
                    <p>
                        <a class="bps-btn" href="<?php echo esc_url(admin_url('admin.php?page=binaryph-seo-settings')); ?>">
                            <?php esc_html_e('Go to manual setup', 'binaryph-ai-seo'); ?>
                        </a>
                    </p>
                </div>

                <div id="bps-wizard-result" hidden style="margin-top:24px"></div>
            </div>
        </div>
        <?php
    }
}
