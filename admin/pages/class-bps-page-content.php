<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Page_Content {
    public static function render() {
        if (!BPS_Capabilities::user_can()) wp_die(esc_html__('Insufficient permissions.', 'binaryph-ai-seo'));

        // Read-only filter parameters; no state change.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $type    = isset($_GET['type'])    ? sanitize_key(wp_unslash($_GET['type']))    : 'post';
        $missing = isset($_GET['missing']) ? sanitize_key(wp_unslash($_GET['missing'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $types = ['all' => __('All content', 'binaryph-ai-seo'), 'post' => __('Posts', 'binaryph-ai-seo'), 'page' => __('Pages', 'binaryph-ai-seo')];
        if (class_exists('WooCommerce')) $types['product'] = __('Products', 'binaryph-ai-seo');
        ?>
        <div class="wrap bps-page">
            <?php BPS_Admin_UI::page_header(__('Content', 'binaryph-ai-seo')); ?>

            <?php BPS_Admin_UI::help_card(
                'content',
                __('What this page does', 'binaryph-ai-seo'),
                __('Pick the type of content, find what is missing, and use <strong>Generate</strong> to let AI suggest a focus keyword and search snippet. Click <strong>Apply</strong> to save.', 'binaryph-ai-seo')
            ); ?>

            <div class="bps-toolbar">
                <label class="bps-sr" for="bps-type"><?php esc_html_e('Content type', 'binaryph-ai-seo'); ?></label>
                <select id="bps-type">
                    <?php foreach ($types as $k => $label): ?>
                        <option value="<?php echo esc_attr($k); ?>" <?php selected($type, $k); ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select>

                <label class="bps-sr" for="bps-missing"><?php esc_html_e('Filter by missing field', 'binaryph-ai-seo'); ?></label>
                <select id="bps-missing">
                    <option value=""><?php esc_html_e('All', 'binaryph-ai-seo'); ?></option>
                    <option value="focus_kw" <?php selected($missing, 'focus_kw'); ?>><?php esc_html_e('Missing keyword', 'binaryph-ai-seo'); ?></option>
                    <option value="meta_desc" <?php selected($missing, 'meta_desc'); ?>><?php esc_html_e('Missing snippet', 'binaryph-ai-seo'); ?></option>
                    <option value="seo_title" <?php selected($missing, 'seo_title'); ?>><?php esc_html_e('Missing SEO title', 'binaryph-ai-seo'); ?></option>
                </select>

                <input type="search" id="bps-search" placeholder="<?php esc_attr_e('Search by title…', 'binaryph-ai-seo'); ?>">

                <span class="bps-spacer"></span>

                <button type="button" class="bps-btn" id="bps-bulk-generate"><?php esc_html_e('Generate selected', 'binaryph-ai-seo'); ?></button>
                <button type="button" class="bps-btn bps-btn-primary" id="bps-bulk-apply"><?php esc_html_e('Apply selected', 'binaryph-ai-seo'); ?></button>
            </div>

            <div id="bps-bulk-progress" hidden style="margin:12px 0">
                <div class="bps-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
                    <div class="bps-progress-bar" style="width:0%"></div>
                </div>
                <div style="display:flex;align-items:center;gap:12px;margin-top:8px;flex-wrap:wrap">
                    <span class="bps-card-meta" id="bps-bulk-progress-label"><?php esc_html_e('Working…', 'binaryph-ai-seo'); ?></span>
                    <span class="bps-spacer" style="flex:1"></span>
                    <button type="button" class="bps-btn bps-btn-danger" id="bps-bulk-cancel"><?php esc_html_e('Stop', 'binaryph-ai-seo'); ?></button>
                </div>
            </div>

            <div class="bps-table-wrap">
                <table class="bps-table" id="bps-content-table" aria-busy="false">
                    <thead>
                        <tr>
                            <th style="width:24px"><input type="checkbox" id="bps-select-all" aria-label="<?php esc_attr_e('Select all', 'binaryph-ai-seo'); ?>"></th>
                            <th><?php esc_html_e('Title', 'binaryph-ai-seo'); ?></th>
                            <th><?php esc_html_e('Focus keyword', 'binaryph-ai-seo'); ?> <?php BPS_Admin_UI::tip(__('The main word people search for to find this page.', 'binaryph-ai-seo')); ?></th>
                            <th><?php esc_html_e('Search snippet', 'binaryph-ai-seo'); ?> <?php BPS_Admin_UI::tip(__('The short text that shows under your title in Google search results.', 'binaryph-ai-seo')); ?></th>
                            <th style="width:120px"><?php esc_html_e('Status', 'binaryph-ai-seo'); ?></th>
                            <th style="width:120px"><?php esc_html_e('Actions', 'binaryph-ai-seo'); ?></th>
                        </tr>
                    </thead>
                    <tbody id="bps-content-rows">
                        <tr><td colspan="6" class="bps-card-meta" style="text-align:center;padding:24px">
                            <span class="bps-loading-dots" aria-label="<?php esc_attr_e('Loading', 'binaryph-ai-seo'); ?>"><span></span><span></span><span></span></span>
                            <span style="margin-left:10px;vertical-align:middle"><?php esc_html_e('Loading content…', 'binaryph-ai-seo'); ?></span>
                        </td></tr>
                    </tbody>
                </table>
            </div>

            <div class="bps-toolbar" style="margin-top:12px">
                <span id="bps-pagination" class="bps-card-meta"></span>
                <span class="bps-spacer"></span>
                <label class="bps-sr" for="bps-per-page"><?php esc_html_e('Items per page', 'binaryph-ai-seo'); ?></label>
                <select id="bps-per-page">
                    <option>10</option><option selected>20</option><option>50</option><option>100</option>
                </select>
            </div>
        </div>
        <?php
    }
}
