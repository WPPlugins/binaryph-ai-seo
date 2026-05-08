<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Page_Audit {
    public static function render() {
        if (!BPS_Capabilities::user_can()) wp_die(esc_html__('Insufficient permissions.', 'binaryph-ai-seo'));
        $rows = BPS_Audit_Logger::recent(100);
        $total = BPS_Audit_Logger::count();
        $usage = self::ai_usage_summary();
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
                        <div class="bps-stat-label"><?php esc_html_e('Failure rate (30 days)', 'binaryph-ai-seo'); ?></div>
                    </div>
                </div>
            </div>

            <?php if (empty($rows)): ?>
                <div class="bps-card">
                    <?php BPS_Admin_UI::empty_state(
                        '<svg width="80" height="80" viewBox="0 0 80 80" fill="none" stroke="currentColor"><circle cx="40" cy="40" r="30" stroke-width="2"/><path d="M30 40h20M40 30v20" stroke-width="2"/></svg>',
                        __('No changes recorded yet', 'binaryph-ai-seo'),
                        __('Run the optimizer or apply a suggestion to see entries here.', 'binaryph-ai-seo'),
                        '<a class="bps-btn bps-btn-primary" href="' . esc_url(admin_url('admin.php?page=binaryph-seo')) . '">' . esc_html__('Go to dashboard', 'binaryph-ai-seo') . '</a>'
                    ); ?>
                </div>
            <?php else: ?>
                <?php /* translators: %d: total number of audit log entries */ ?>
                <p class="bps-card-meta"><?php echo esc_html(sprintf(_n('%d entry', '%d entries', $total, 'binaryph-ai-seo'), $total)); ?></p>
                <div class="bps-table-wrap">
                    <table class="bps-table">
                        <thead>
                        <tr>
                            <th><?php esc_html_e('When', 'binaryph-ai-seo'); ?></th>
                            <th><?php esc_html_e('Item', 'binaryph-ai-seo'); ?></th>
                            <th><?php esc_html_e('Field', 'binaryph-ai-seo'); ?></th>
                            <th><?php esc_html_e('From', 'binaryph-ai-seo'); ?></th>
                            <th><?php esc_html_e('To', 'binaryph-ai-seo'); ?></th>
                            <th><?php esc_html_e('Source', 'binaryph-ai-seo'); ?></th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($rows as $r):
                            $title = $r->post_id ? get_the_title($r->post_id) : '#' . $r->post_id; ?>
                            <tr>
                                <td><?php echo esc_html($r->created_at); ?></td>
                                <td><a href="<?php echo esc_url(get_edit_post_link($r->post_id)); ?>"><?php echo esc_html($title ?: '#' . $r->post_id); ?></a></td>
                                <td><?php echo esc_html($r->field); ?></td>
                                <td><code><?php echo esc_html(wp_trim_words((string) $r->old_value, 12)); ?></code></td>
                                <td><code><?php echo esc_html(wp_trim_words((string) $r->new_value, 12)); ?></code></td>
                                <td><span class="bps-pill"><?php echo esc_html($r->source); ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

    private static function ai_usage_summary() {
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
        // phpcs:enable

        $calls = (int) ($row->calls ?? 0);
        return [
            'calls_30d'  => $calls,
            'cost_30d'   => (float) ($row->cost ?? 0),
            'cost_month' => $month_cost,
            'fail_rate'  => $calls > 0 ? ((int)($row->failures ?? 0) / $calls) : 0.0,
        ];
    }
}

