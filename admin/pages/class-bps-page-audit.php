<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Page_Audit {
    /** Whitelists for the filter dropdowns - must match every BPS_Audit_Logger::log() caller. */
    const FIELDS  = ['focus_kw', 'meta_desc', 'seo_title', 'canonical', 'noindex', 'slug', 'image_alt'];
    const SOURCES = ['manual', 'metabox', 'optimizer', 'cron', 'catchup', 'first_run', 'bulk', 'bulk-edit', 'media-bulk', 'staged-apply'];

    public static function render(): void {
        if (!BPS_Capabilities::user_can()) wp_die(esc_html__('Insufficient permissions.', 'binaryph-ai-seo'));
        $total = BPS_Audit_Logger::count();
        $usage = self::ai_usage_summary();
        $providers = self::provider_breakdown();
        $failures = self::recent_failures();
        $can_clear = current_user_can('manage_options');
        ?>
        <div class="wrap bps-page">
            <?php BPS_Admin_UI::page_header(__('Audit Log', 'binaryph-ai-seo')); ?>
            <?php BPS_Admin_UI::help_card('audit', __('A history of every change', 'binaryph-ai-seo'), __('Each AI suggestion that made it to your site shows up here. Useful if you want to undo something or just see what changed.', 'binaryph-ai-seo')); ?>

            <div class="bps-grid" style="margin-bottom:24px">
                <div class="bps-col-3">
                    <div class="bps-stat">
                        <div class="bps-stat-value"><?php echo esc_html(number_format_i18n($usage['calls_30d'])); ?></div>
                        <div class="bps-stat-label"><?php esc_html_e('AI calls (30 days)', 'binaryph-ai-seo'); ?></div>
                    </div>
                </div>
                <div class="bps-col-3">
                    <div class="bps-stat">
                        <div class="bps-stat-value">$<?php echo esc_html(number_format($usage['cost_30d'] / 100, 2)); ?></div>
                        <div class="bps-stat-label"><?php esc_html_e('Estimated cost (30 days)', 'binaryph-ai-seo'); ?></div>
                    </div>
                </div>
                <div class="bps-col-3">
                    <div class="bps-stat">
                        <div class="bps-stat-value">$<?php echo esc_html(number_format($usage['cost_month'] / 100, 2)); ?></div>
                        <div class="bps-stat-label"><?php esc_html_e('This month', 'binaryph-ai-seo'); ?></div>
                    </div>
                </div>
                <div class="bps-col-3">
                    <div class="bps-stat" data-state="<?php echo $usage['fail_rate'] > 0.2 ? 'warn' : 'ok'; ?>">
                        <div class="bps-stat-value"><?php echo esc_html(number_format($usage['fail_rate'] * 100, 1)); ?>%</div>
                        <div class="bps-stat-label"><?php esc_html_e('Failed attempts (30 days)', 'binaryph-ai-seo'); ?></div>
                    </div>
                </div>
            </div>

            <?php if (!empty($providers)): ?>
                <div class="bps-card" style="margin-bottom:24px">
                    <h2><?php esc_html_e('By provider (30 days)', 'binaryph-ai-seo'); ?></h2>
                    <div class="bps-table-wrap">
                        <table class="bps-table">
                            <thead>
                            <tr>
                                <th><?php esc_html_e('Provider', 'binaryph-ai-seo'); ?></th>
                                <th><?php esc_html_e('Calls', 'binaryph-ai-seo'); ?></th>
                                <th><?php esc_html_e('Est. cost', 'binaryph-ai-seo'); ?></th>
                                <th><?php esc_html_e('Failed attempts', 'binaryph-ai-seo'); ?></th>
                                <th><?php esc_html_e('Last used', 'binaryph-ai-seo'); ?></th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($providers as $p):
                                $rate = $p->calls > 0 ? $p->failures / $p->calls : 0; ?>
                                <tr>
                                    <td><span class="bps-pill"><?php echo esc_html(class_exists('BPS_Providers') ? BPS_Providers::label($p->provider) : $p->provider); ?></span></td>
                                    <td><?php echo esc_html(number_format_i18n((int) $p->calls)); ?></td>
                                    <td>$<?php echo esc_html(number_format((float) $p->cost / 100, 2)); ?></td>
                                    <td><span class="bps-pill" data-state="<?php echo $rate > 0.2 ? 'failed' : 'saved'; ?>"><?php echo esc_html(number_format($rate * 100, 1)); ?>%</span></td>
                                    <td><span title="<?php echo esc_attr($p->last_used); ?>"><?php echo esc_html(human_time_diff(strtotime($p->last_used), (int) current_time('timestamp'))); ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>

            <?php if (!empty($failures)): ?>
                <div class="bps-card" style="margin-bottom:24px">
                    <h2><?php esc_html_e('Recent failed AI calls', 'binaryph-ai-seo'); ?></h2>
                    <p class="bps-card-meta"><?php esc_html_e('Each row is one attempt at one provider. When an attempt fails the next provider in your list takes over, so a failed attempt does not mean the content was left empty. A provider that fails every time (no credit, no allowance, wrong key) is best switched off or fixed in Settings → AI & Search.', 'binaryph-ai-seo'); ?></p>
                    <div class="bps-table-wrap">
                        <table class="bps-table" id="bps-ai-failures">
                            <thead>
                            <tr>
                                <th style="width:110px"><?php esc_html_e('When', 'binaryph-ai-seo'); ?></th>
                                <th><?php esc_html_e('Provider', 'binaryph-ai-seo'); ?></th>
                                <th><?php esc_html_e('Model', 'binaryph-ai-seo'); ?></th>
                                <th><?php esc_html_e('Reason', 'binaryph-ai-seo'); ?></th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($failures as $f): ?>
                                <tr>
                                    <td><span title="<?php echo esc_attr($f->created_at); ?>"><?php echo esc_html(human_time_diff(strtotime($f->created_at), (int) current_time('timestamp'))); ?></span></td>
                                    <td><span class="bps-pill"><?php echo esc_html(class_exists('BPS_Providers') ? BPS_Providers::label($f->provider) : $f->provider); ?></span></td>
                                    <td><?php echo esc_html($f->model); ?></td>
                                    <td><?php echo esc_html((string) ($f->error ?? '') !== '' ? $f->error : __('Not recorded (the call was made before version 3.1.2)', 'binaryph-ai-seo')); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($total === 0): ?>
                <div class="bps-card">
                    <?php BPS_Admin_UI::empty_state(
                        '<svg width="80" height="80" viewBox="0 0 80 80" fill="none" stroke="currentColor"><circle cx="40" cy="40" r="30" stroke-width="2"/><path d="M30 40h20M40 30v20" stroke-width="2"/></svg>',
                        __('No changes recorded yet', 'binaryph-ai-seo'),
                        get_option('bps_audit_log_enabled', '1') === '1'
                            ? __('Run the optimizer or apply a suggestion to see entries here.', 'binaryph-ai-seo')
                            : __('The audit log is turned off: enable it in Settings → Advanced to start recording changes.', 'binaryph-ai-seo'),
                        '<a class="bps-btn bps-btn-primary" href="' . esc_url(admin_url('admin.php?page=binaryph-seo')) . '">' . esc_html__('Go to dashboard', 'binaryph-ai-seo') . '</a>'
                    ); ?>
                </div>
            <?php else: ?>
                <div class="bps-card">
                    <h2><?php esc_html_e('Change log', 'binaryph-ai-seo'); ?></h2>
                    <div class="bps-toolbar" style="margin-top:8px">
                        <label class="bps-sr" for="bps-audit-field"><?php esc_html_e('Filter by field', 'binaryph-ai-seo'); ?></label>
                        <select id="bps-audit-field">
                            <option value=""><?php esc_html_e('All fields', 'binaryph-ai-seo'); ?></option>
                            <?php foreach (self::FIELDS as $f): ?>
                                <option value="<?php echo esc_attr($f); ?>"><?php echo esc_html($f); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <label class="bps-sr" for="bps-audit-source"><?php esc_html_e('Filter by source', 'binaryph-ai-seo'); ?></label>
                        <select id="bps-audit-source">
                            <option value=""><?php esc_html_e('All sources', 'binaryph-ai-seo'); ?></option>
                            <?php foreach (self::SOURCES as $s): ?>
                                <option value="<?php echo esc_attr($s); ?>"><?php echo esc_html($s); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input type="search" id="bps-audit-search" placeholder="<?php esc_attr_e('Search by post title…', 'binaryph-ai-seo'); ?>">
                        <span class="bps-spacer"></span>
                        <?php if ($can_clear): ?>
                            <button type="button" class="bps-btn bps-btn-danger" id="bps-audit-clear"><?php esc_html_e('Clear log…', 'binaryph-ai-seo'); ?></button>
                        <?php endif; ?>
                    </div>
                    <div class="bps-table-wrap">
                        <table class="bps-table" id="bps-audit-table" aria-busy="false">
                            <thead>
                            <tr>
                                <th style="width:110px"><?php esc_html_e('When', 'binaryph-ai-seo'); ?></th>
                                <th><?php esc_html_e('Item', 'binaryph-ai-seo'); ?></th>
                                <th><?php esc_html_e('Field', 'binaryph-ai-seo'); ?></th>
                                <th><?php esc_html_e('From', 'binaryph-ai-seo'); ?></th>
                                <th><?php esc_html_e('To', 'binaryph-ai-seo'); ?></th>
                                <th><?php esc_html_e('Source', 'binaryph-ai-seo'); ?></th>
                            </tr>
                            </thead>
                            <tbody id="bps-audit-rows">
                            <tr><td colspan="6" class="bps-card-meta" style="text-align:center;padding:24px">
                                <span class="bps-loading-dots" aria-label="<?php esc_attr_e('Loading', 'binaryph-ai-seo'); ?>"><span></span><span></span><span></span></span>
                                <span style="margin-left:10px;vertical-align:middle"><?php esc_html_e('Loading entries…', 'binaryph-ai-seo'); ?></span>
                            </td></tr>
                            </tbody>
                        </table>
                    </div>
                    <div class="bps-toolbar" style="margin-top:12px">
                        <span id="bps-audit-pagination" class="bps-card-meta"></span>
                        <span class="bps-spacer"></span>
                        <label class="bps-sr" for="bps-audit-per-page"><?php esc_html_e('Entries per page', 'binaryph-ai-seo'); ?></label>
                        <select id="bps-audit-per-page">
                            <option>10</option><option selected>20</option><option>50</option><option>100</option>
                        </select>
                    </div>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * The latest failed provider attempts, newest first, with the reason each one gave.
     * @return array<mixed>
     */
    private static function recent_failures(): array {
        global $wpdb;
        // The error column arrives with the 3.1.2 table upgrade; do not name it before then.
        if (version_compare((string) get_option('bps_db_version', '0'), '3.1.2', '<')) return [];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        return (array) $wpdb->get_results($wpdb->prepare(
            'SELECT provider, model, error, created_at FROM %i WHERE success = 0 ORDER BY id DESC LIMIT %d',
            $wpdb->prefix . 'bps_ai_calls',
            25
        ));
    }

    /**
     * Per-provider AI usage over the last 30 days (calls / cost / failures / last used).
     * @return array<mixed>
     */
    private static function provider_breakdown(): array {
        global $wpdb;
        $table = $wpdb->prefix . 'bps_ai_calls';
        $thirty_days = wp_date('Y-m-d 00:00:00', strtotime('-30 days'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        return (array) $wpdb->get_results($wpdb->prepare(
            "SELECT provider,
                    COUNT(*) AS calls,
                    COALESCE(SUM(est_cost_cents),0) AS cost,
                    COALESCE(SUM(CASE WHEN success = 0 THEN 1 ELSE 0 END), 0) AS failures,
                    MAX(created_at) AS last_used
             FROM %i WHERE created_at >= %s
             GROUP BY provider ORDER BY calls DESC",
            $table,
            $thirty_days
        ));
    }

    /**
     * @return array<mixed>
     */
    private static function ai_usage_summary(): array {
        global $wpdb;
        // $table is $wpdb->prefix + 'bps_ai_calls' (custom table, hard-coded suffix); safe-by-construction.
        $table = $wpdb->prefix . 'bps_ai_calls';
        $thirty_days = wp_date('Y-m-d 00:00:00', strtotime('-30 days'));
        $month_start = wp_date('Y-m-01 00:00:00');

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT
                COUNT(*) AS calls,
                COALESCE(SUM(est_cost_cents),0) AS cost,
                COALESCE(SUM(CASE WHEN success = 0 THEN 1 ELSE 0 END), 0) AS failures
             FROM $table WHERE created_at >= %s",
            $thirty_days
        ));
        $month_cost = (float) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(est_cost_cents),0) FROM $table WHERE created_at >= %s",
            $month_start
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

        $calls = (int) ($row->calls ?? 0);
        return [
            'calls_30d'  => $calls,
            'cost_30d'   => (float) ($row->cost ?? 0),
            'cost_month' => $month_cost,
            'fail_rate'  => $calls > 0 ? ((int) ($row->failures ?? 0) / $calls) : 0.0,
        ];
    }
}

