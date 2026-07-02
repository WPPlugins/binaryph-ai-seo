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
            'woocommerce' => __('Daily schedule, Article schema, Product schema.', 'binaryph-ai-seo'),
            'news'        => __('Hourly schedule, Article schema.', 'binaryph-ai-seo'),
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

                <?php
                // Everything else runs on safe defaults with zero input. These two are the only
                // decisions the plugin won't make for the user: auto-link renders content on the
                // PUBLIC site (needs consent), and AI needs the user's own API key.
                $autolink_on    = get_option('bps_orphan_autolink_enabled', '0') === '1';
                $autolink_count = ((int) get_option('bps_orphan_autolink_count', 1) === 3) ? 3 : 1;
                $has_provider   = function_exists('bps_has_any_provider_configured') && bps_has_any_provider_configured();
                ?>
                <div class="bps-card" style="margin-top:24px">
                    <h2><?php esc_html_e('Two choices only you can make', 'binaryph-ai-seo'); ?></h2>
                    <p class="bps-card-meta"><?php esc_html_e('Everything else already runs on safe defaults. These two change what visitors see or need your own account, so we ask instead of assuming.', 'binaryph-ai-seo'); ?></p>

                    <div style="display:flex;align-items:flex-start;gap:16px;flex-wrap:wrap;margin-top:16px;padding:14px 16px;border:1px solid var(--bps-border);border-radius:10px">
                        <div style="flex:1 1 320px;min-width:0">
                            <strong><?php esc_html_e('1. Fix orphan pages automatically?', 'binaryph-ai-seo'); ?></strong>
                            <p class="bps-card-meta" style="margin:4px 0 0"><?php esc_html_e('Orphan pages have no internal links pointing at them, so search engines struggle to find them. When on, a small "Related:" link block is appended to relevant posts on your public site. Your stored content is never modified — toggle off and the blocks disappear instantly.', 'binaryph-ai-seo'); ?></p>
                        </div>
                        <div class="bps-ai-toggle bps-autolink-toggle" data-state="<?php echo $autolink_on ? 'on' : 'off'; ?>" style="margin:0">
                            <button type="button" id="bps-wizard-autolink-btn" class="bps-ai-toggle-switch" role="switch"
                                aria-checked="<?php echo $autolink_on ? 'true' : 'false'; ?>"
                                aria-label="<?php esc_attr_e('Toggle orphan auto-link', 'binaryph-ai-seo'); ?>">
                                <span class="bps-ai-toggle-track"><span class="bps-ai-toggle-thumb"></span></span>
                                <span class="bps-ai-toggle-text"><?php echo $autolink_on ? esc_html__('On', 'binaryph-ai-seo') : esc_html__('Off', 'binaryph-ai-seo'); ?></span>
                            </button>
                        </div>
                    </div>

                    <div style="display:flex;align-items:flex-start;gap:16px;flex-wrap:wrap;margin-top:12px;padding:14px 16px;border:1px solid var(--bps-border);border-radius:10px">
                        <div style="flex:1 1 320px;min-width:0">
                            <strong><?php esc_html_e('2. Use AI for higher-quality suggestions?', 'binaryph-ai-seo'); ?></strong>
                            <p class="bps-card-meta" style="margin:4px 0 0"><?php esc_html_e('Without a key, every feature still works using built-in heuristics (free, instant). Add a free-tier API key and the daily automation upgrades to AI-written keywords, snippets, and alt text — with automatic heuristic fallback whenever the AI is unavailable.', 'binaryph-ai-seo'); ?></p>
                        </div>
                        <?php if ($has_provider): ?>
                            <span class="bps-pill" data-state="ready" style="margin-top:4px"><?php esc_html_e('✓ Provider configured', 'binaryph-ai-seo'); ?></span>
                        <?php else: ?>
                            <a class="bps-btn" style="margin-top:4px" href="<?php echo esc_url(admin_url('admin.php?page=binaryph-seo-settings&tab=providers')); ?>"><?php esc_html_e('Add a free API key →', 'binaryph-ai-seo'); ?></a>
                        <?php endif; ?>
                    </div>
                </div>

                <div id="bps-wizard-result" hidden style="margin-top:24px"></div>
            </div>
        </div>
        <?php
    }
}
