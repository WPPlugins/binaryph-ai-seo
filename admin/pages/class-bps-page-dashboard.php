<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Page_Dashboard {

    /**
     * Posts the automation flagged as unfillable (see cron.php needs-manual logic).
     * Cheap COUNT over one meta key; explains why stat-card counts can stay nonzero
     * even with every automation feature on.
     */
    private static function needs_manual_count(): int {
        global $wpdb;
        // Same 30-day expiry as the candidate-query exclusion (utils.php) - an expired
        // flag is already being retried by automation, so counting it here would report
        // posts as "needs manual" that the cron is actively working on again.
        $cutoff = time() - 30 * DAY_IN_SECONDS;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_bps_needs_manual' AND meta_value <> '' AND CAST(meta_value AS UNSIGNED) > %d",
            $cutoff
        ));
    }

    public static function render(): void {
        if (!BPS_Capabilities::user_can()) wp_die(esc_html__('Insufficient permissions.', 'binaryph-ai-seo'));

        $score = BPS_Score::compute();
        $totals = BPS_Score::content_totals();
        $components = BPS_Score::components();
        $last_run = get_option('bps_last_run', null);

        $missing_kw = max(0, ($totals['posts'] ?? 0) - ($totals['with_kw'] ?? 0));
        $missing_desc = max(0, ($totals['posts'] ?? 0) - ($totals['with_desc'] ?? 0));
        $missing_title = max(0, ($totals['posts'] ?? 0) - ($totals['with_title'] ?? 0));
        $missing_alt = max(0, ($totals['imgs'] ?? 0) - ($totals['imgs_with_alt'] ?? 0));
        // Orphan count: only use the cached value here. If no cache, the dashboard renders " - "
        // and the JS lazy-loads it via REST so the first dashboard visit isn't blocked by a 2k-post scan.
        // Counting must use the full cached array (BPS_Orphan_Detector::count()) - not a sliced
        // find() - otherwise the displayed number flips between the slice cap and the real total
        // depending on which path populated the cache.
        $orphan_cache = get_transient('bps_orphan_pages');
        $orphans = is_array($orphan_cache) ? count($orphan_cache) : null;
        $needing = $missing_kw + $missing_desc + $missing_title + $missing_alt;
        ?>
        <div class="wrap bps-page">
            <?php BPS_Admin_UI::page_header(__('BinaryPH AI SEO', 'binaryph-ai-seo'), '
                <a href="' . esc_url(admin_url('admin.php?page=binaryph-seo-content')) . '" class="bps-btn">' . esc_html__('Content', 'binaryph-ai-seo') . '</a>
                <a href="' . esc_url(admin_url('admin.php?page=binaryph-seo-settings')) . '" class="bps-btn">' . esc_html__('Settings', 'binaryph-ai-seo') . '</a>
            '); ?>

            <?php BPS_Admin_UI::help_card(
                'dashboard',
                __('What this dashboard shows you', 'binaryph-ai-seo'),
                __('Your <strong>SEO Health Score</strong> is a simple 0-100 number based on whether your pages have the right info for Google. Higher is better. The big purple button fixes everything we can fix automatically.', 'binaryph-ai-seo')
            ); ?>

            <div class="bps-card" style="display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;margin-bottom:16px">
                <div style="min-width:0;flex:1 1 280px">
                    <strong style="display:block;color:var(--bps-text);font-size:var(--bps-fs-md)"><?php esc_html_e('Setup Wizard', 'binaryph-ai-seo'); ?></strong>
                    <span class="bps-card-meta"><?php
                        if (get_option('bps_quick_setup_complete', '0') === '1') {
                            esc_html_e('Re-open to switch profile (Blog / WooCommerce / News). Picking a preset only changes that preset\'s specific settings (schedule, schema): your other customisations stay.', 'binaryph-ai-seo');
                        } else {
                            esc_html_e('Apply best-practice defaults or pick a Blog / WooCommerce / News preset to get started.', 'binaryph-ai-seo');
                        }
                    ?></span>
                </div>
                <a href="<?php echo esc_url(admin_url('admin.php?page=binaryph-seo-setup')); ?>" class="bps-btn"><?php esc_html_e('Open Setup Wizard', 'binaryph-ai-seo'); ?></a>
            </div>

            <div class="bps-hero">
                <div id="bps-score-mount" style="display:flex;justify-content:center;margin-bottom:16px"></div>
                <button type="button" id="bps-optimize-btn"
                    class="bps-btn bps-btn-hero is-pulsing"
                    data-needing="<?php echo esc_attr((string) $needing); ?>"
                    data-missing-kw="<?php echo esc_attr((string) $missing_kw); ?>"
                    data-missing-desc="<?php echo esc_attr((string) $missing_desc); ?>"
                    data-missing-title="<?php echo esc_attr((string) $missing_title); ?>"
                    data-missing-alt="<?php echo esc_attr((string) $missing_alt); ?>"
                    data-missing-orphans="<?php echo esc_attr((string) (is_int($orphans) ? $orphans : 0)); ?>">
                    <span aria-hidden="true">⚡</span>
                    <span><?php echo esc_html(sprintf(__('Optimize my whole site', 'binaryph-ai-seo'))); ?></span>
                </button>
                <div class="bps-hero-cta-sub">
                    <?php /* translators: %d: total number of SEO items (missing keywords + descriptions + titles + alt texts) */ ?>
                    <?php echo esc_html(sprintf(_n('%d item needs attention', '%d items need attention', $needing, 'binaryph-ai-seo'), $needing)); ?>
                    &nbsp;·&nbsp;
                    <a href="#" id="bps-optimize-preview"><?php esc_html_e('See what will change first', 'binaryph-ai-seo'); ?></a>
                </div>
                <?php
                // Honest throughput math: automation that can never outrun the site's
                // publishing pace used to just silently leave the counts frozen - say so.
                $forecast = ($needing > 0 && class_exists('BPS_Score')) ? BPS_Score::backlog_forecast() : null;
                if (is_array($forecast) && in_array($forecast['verdict'], ['days', 'never', 'off', 'uncovered'], true)): ?>
                    <div class="bps-hero-cta-sub" style="margin-top:4px">
                        <?php if ($forecast['verdict'] === 'days'): ?>
                            <span><?php
                                /* translators: 1: AI calls available per day; 2: estimated number of days to clear the backlog */
                                echo esc_html(sprintf(_n(
                                    'At your current budget (~%1$d AI calls/day) and publishing pace, this clears in about %2$d day.',
                                    'At your current budget (~%1$d AI calls/day) and publishing pace, this clears in about %2$d days.',
                                    (int) $forecast['days'], 'binaryph-ai-seo'
                                ), (int) $forecast['budget_per_day'], (int) $forecast['days']));
                                if (!empty($forecast['uncovered'])) {
                                    /* translators: %d: number of missing items whose automation feature is turned off */
                                    echo ' ' . esc_html(sprintf(__('(%d of these belong to features turned off in automation and will not fill.)', 'binaryph-ai-seo'), (int) $forecast['uncovered']));
                                } ?></span>
                        <?php elseif ($forecast['verdict'] === 'never'): ?>
                            <span style="color:var(--bps-warning)"><?php
                                /* translators: 1: AI calls available per day; 2: new fields added per day by publishing */
                                echo esc_html(sprintf(__('At ~%1$d AI calls/day your site adds work faster than automation clears it (~%2$s new fields/day): this backlog will never finish.', 'binaryph-ai-seo'), (int) $forecast['budget_per_day'], number_format_i18n($forecast['inflow_per_day'], 1))); ?>
                                <a href="<?php echo esc_url(admin_url('admin.php?page=binaryph-seo-settings&tab=automation')); ?>"><?php esc_html_e('Raise the daily limit', 'binaryph-ai-seo'); ?></a></span>
                        <?php elseif ($forecast['verdict'] === 'uncovered'): ?>
                            <span style="color:var(--bps-warning)"><?php esc_html_e('These missing items belong to features that are turned off in automation, so runs will never fill them.', 'binaryph-ai-seo'); ?>
                                <a href="<?php echo esc_url(admin_url('admin.php?page=binaryph-seo-settings&tab=automation')); ?>"><?php esc_html_e('Enable the features in Settings → Automation', 'binaryph-ai-seo'); ?></a></span>
                        <?php else: ?>
                            <span style="color:var(--bps-warning)"><?php esc_html_e('Scheduled automation is disabled: these items will not fill themselves.', 'binaryph-ai-seo'); ?>
                                <a href="<?php echo esc_url(admin_url('admin.php?page=binaryph-seo-settings&tab=automation')); ?>"><?php esc_html_e('Enable it in Settings → Automation', 'binaryph-ai-seo'); ?></a></span>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <?php
                // AI mode quick toggle. State derived from `bps_opt_features` - "On" if every
                // feature is set to AI, "Off" if every feature is heuristic. Mixed state is
                // possible (user used the per-feature picker) and rendered as a third state
                // so flipping the toggle doesn't silently overwrite their per-feature choices.
                $opt_features = class_exists('BPS_Optimizer') ? BPS_Optimizer::resolve_features() : [];
                $ai_count = 0; $heur_count = 0; $off_count = 0;
                foreach ($opt_features as $m) {
                    if ($m === 'ai') $ai_count++;
                    elseif ($m === 'heuristic') $heur_count++;
                    else $off_count++;
                }
                $total_features = count($opt_features);
                // "On" only when every feature is AI; "Off" only when every feature is
                // heuristic (the toggle's two terminal states overwrite the whole map). Any
                // non-uniform map - including "heuristic + off" or "ai + heuristic" - is
                // "mixed", so flipping the toggle doesn't silently overwrite the user's
                // per-feature picks.
                if ($total_features > 0 && $ai_count === $total_features) {
                    $ai_state = 'on';
                } elseif ($total_features > 0 && $heur_count === $total_features) {
                    $ai_state = 'off';
                } elseif ($total_features === 0) {
                    $ai_state = 'off';
                } else {
                    $ai_state = 'mixed';
                }
                $has_provider = function_exists('bps_has_any_provider_configured') && bps_has_any_provider_configured();
                ?>
                <div class="bps-ai-toggle" data-state="<?php echo esc_attr($ai_state); ?>" data-has-provider="<?php echo $has_provider ? '1' : '0'; ?>">
                    <span class="bps-ai-toggle-label"><?php esc_html_e('AI mode', 'binaryph-ai-seo'); ?></span>
                    <button type="button" id="bps-ai-toggle-btn" class="bps-ai-toggle-switch" role="switch"
                        aria-checked="<?php echo $ai_state === 'on' ? 'true' : 'false'; ?>"
                        aria-label="<?php esc_attr_e('Toggle AI mode for all features', 'binaryph-ai-seo'); ?>">
                        <span class="bps-ai-toggle-track"><span class="bps-ai-toggle-thumb"></span></span>
                        <span class="bps-ai-toggle-text">
                            <?php
                            if ($ai_state === 'on')        { esc_html_e('On: every feature uses AI on the daily cron', 'binaryph-ai-seo'); }
                            elseif ($ai_state === 'mixed') { esc_html_e('Mixed: features set individually (use the Optimize picker)', 'binaryph-ai-seo'); }
                            else                            { esc_html_e('Off: every feature uses heuristic (free, instant)', 'binaryph-ai-seo'); }
                            ?>
                        </span>
                    </button>
                </div>

                <?php
                // Orphan auto-link quick toggle. Drives the same `bps_orphan_autolink_enabled`
                // / `bps_orphan_autolink_count` options Settings → Schema writes - so flipping
                // here immediately affects the inline optimizer (process_orphan_item),
                // the cron worker (bps_run_automation), and the front-end the_content filter.
                $autolink_on    = get_option('bps_orphan_autolink_enabled', '0') === '1';
                $autolink_count = ((int) get_option('bps_orphan_autolink_count', 1) === 3) ? 3 : 1;
                ?>
                <div class="bps-ai-toggle bps-autolink-toggle" data-state="<?php echo $autolink_on ? 'on' : 'off'; ?>">
                    <span class="bps-ai-toggle-label"><?php esc_html_e('Orphan auto-link', 'binaryph-ai-seo'); ?></span>
                    <button type="button" id="bps-autolink-toggle-btn" class="bps-ai-toggle-switch" role="switch"
                        aria-checked="<?php echo $autolink_on ? 'true' : 'false'; ?>"
                        aria-label="<?php esc_attr_e('Toggle orphan auto-link', 'binaryph-ai-seo'); ?>">
                        <span class="bps-ai-toggle-track"><span class="bps-ai-toggle-thumb"></span></span>
                        <span class="bps-ai-toggle-text">
                            <?php if ($autolink_on) {
                                /* translators: %d: number of source posts (1 or 3) that auto-link to each orphan */
                                echo esc_html(sprintf(_n(
                                    'On: each orphan gets a Related: link from %d source post',
                                    'On: each orphan gets Related: links from %d source posts',
                                    $autolink_count, 'binaryph-ai-seo'
                                ), $autolink_count));
                            } else {
                                esc_html_e('Off: Optimize only caches orphan suggestions (no live fix)', 'binaryph-ai-seo');
                            } ?>
                        </span>
                    </button>
                    <span class="bps-autolink-count" data-current="<?php echo (int) $autolink_count; ?>" <?php echo $autolink_on ? '' : 'hidden'; ?>>
                        <button type="button" class="bps-autolink-count-btn<?php echo $autolink_count === 1 ? ' is-active' : ''; ?>" data-count="1"
                            title="<?php esc_attr_e('Each orphan gets a Related: link from 1 source post. Best for large sites: covers more orphans before the per-source cap fills up.', 'binaryph-ai-seo'); ?>">1</button>
                        <button type="button" class="bps-autolink-count-btn<?php echo $autolink_count === 3 ? ' is-active' : ''; ?>" data-count="3"
                            title="<?php esc_attr_e('Each orphan gets Related: links from 3 source posts. Triple coverage but uses 3× the per-source slots, so fewer orphans wire on topic-clustered sites.', 'binaryph-ai-seo'); ?>">3</button>
                        <span class="bps-card-meta" title="<?php esc_attr_e('Each source post lists up to 5 orphans in its Related: block (anti-spam cap, separate from this picker).', 'binaryph-ai-seo'); ?>"><?php esc_html_e('source posts per orphan', 'binaryph-ai-seo'); ?></span>
                    </span>
                </div>
            </div>

            <?php // Flex row (not the 12-col grid): five cards now that Missing SEO title is
                  // visible - it was always counted in the headline but had no card, so the
                  // cards could never sum to the "N items need attention" number. ?>
            <div class="bps-stat-row" style="margin-top:24px">
                <div>
                    <?php self::stat(__('Missing keyword', 'binaryph-ai-seo'), $missing_kw, $missing_kw > 0 ? 'warn' : 'ok', admin_url('admin.php?page=binaryph-seo-content&missing=focus_kw&type=all')); ?>
                </div>
                <div>
                    <?php self::stat(__('Missing snippet', 'binaryph-ai-seo'), $missing_desc, $missing_desc > 0 ? 'warn' : 'ok', admin_url('admin.php?page=binaryph-seo-content&missing=meta_desc&type=all')); ?>
                </div>
                <div>
                    <?php self::stat(__('Missing SEO title', 'binaryph-ai-seo'), $missing_title, $missing_title > 0 ? 'warn' : 'ok', admin_url('admin.php?page=binaryph-seo-content&missing=seo_title&type=all')); ?>
                </div>
                <div>
                    <?php self::stat(__('Missing image alt', 'binaryph-ai-seo'), $missing_alt, $missing_alt > 0 ? 'warn' : 'ok', admin_url('admin.php?page=binaryph-seo-media')); ?>
                </div>
                <div id="bps-orphan-stat-host" title="<?php esc_attr_e('Orphan pages need internal links from other posts. With the Orphan auto-link toggle on, Optimize wires them automatically; Tools → Orphan pages gives per-page control.', 'binaryph-ai-seo'); ?>">
                    <?php
                    if ($orphans === null) {
                        // Render a lazy-load placeholder; dashboard.js will replace this stat.
                        echo '<div class="bps-stat" data-state="ok" data-bps-orphan-lazy="1">';
                        echo '<div class="bps-stat-value">-</div>';
                        echo '<div class="bps-stat-label">' . esc_html__('Orphan pages', 'binaryph-ai-seo') . '</div>';
                        echo '<div class="bps-stat-cta"><span class="bps-card-meta"><span class="bps-loading-dots"><span></span><span></span><span></span></span> ' . esc_html__('scanning…', 'binaryph-ai-seo') . '</span></div>';
                        echo '</div>';
                    } else {
                        self::stat(__('Orphan pages', 'binaryph-ai-seo'), $orphans, $orphans > 0 ? 'warn' : 'ok', admin_url('admin.php?page=binaryph-seo-tools&t=orphans'));
                    }
                    ?>
                </div>
            </div>

            <div class="bps-grid" style="margin-top:24px">
                <div class="bps-col-8">
                    <div class="bps-card">
                        <h2><?php esc_html_e('Score breakdown', 'binaryph-ai-seo'); ?></h2>
                        <p class="bps-card-meta"><?php esc_html_e('Each piece adds to the total. A check with nothing to look at yet is "not measured" and does not count either way. Hover for details.', 'binaryph-ai-seo'); ?></p>
                        <ul class="bps-score-components">
                            <?php foreach ($components as $key => $c) :
                                $pct = (int) round(($c['ratio']) * 100); ?>
                                <?php if (!$c['measured']) : ?>
                                <li title="<?php esc_attr_e('Nothing to measure yet, so this check is left out of the score.', 'binaryph-ai-seo'); ?>" data-measured="0">
                                    <span style="min-width:160px"><?php echo esc_html($c['label']); ?></span>
                                    <span class="bps-score-bar"><div style="width: 0%"></div></span>
                                    <span class="bps-pill" data-state="idle"><?php esc_html_e('Not measured', 'binaryph-ai-seo'); ?></span>
                                </li>
                                <?php else : ?>
                                <?php /* translators: %d: weight value of this score component (0-100) */ ?>
                                <li title="<?php echo esc_attr(sprintf(__('Weight: %d', 'binaryph-ai-seo'), $c['weight'])); ?>">
                                    <span style="min-width:160px"><?php echo esc_html($c['label']); ?></span>
                                    <span class="bps-score-bar"><div style="width: <?php echo (int) $pct; ?>%"></div></span>
                                    <span class="bps-pill" data-state="<?php echo $pct >= 80 ? 'saved' : ($pct >= 50 ? 'idle' : 'failed'); ?>"><?php echo (int) $pct; ?>%</span>
                                </li>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>

                <div class="bps-col-4">
                    <div class="bps-card">
                        <h2><?php esc_html_e('Last automation run', 'binaryph-ai-seo'); ?></h2>
                        <?php if ($last_run):
                            $run_status = $last_run['status'] ?? '';
                            $status_labels = [
                                'running'   => ['idle',   __('In progress…', 'binaryph-ai-seo')],
                                'partial'   => ['failed', __('Interrupted (host timeout suspected): the next run continues where this one stopped', 'binaryph-ai-seo')],
                                'truncated' => ['saved',  __('Stopped at the time limit: remaining items roll into the next run', 'binaryph-ai-seo')],
                            ];
                        ?>
                            <p><strong><?php echo esc_html($last_run['time'] ?? ''); ?></strong>
                                <span class="bps-card-meta"> · <?php echo esc_html($last_run['context'] ?? 'cron'); ?></span></p>
                            <?php if (isset($status_labels[$run_status])): ?>
                                <p><span class="bps-pill" data-state="<?php echo esc_attr($status_labels[$run_status][0]); ?>"><?php echo esc_html($status_labels[$run_status][1]); ?></span></p>
                            <?php endif; ?>
                            <?php /* translators: 1: number of items processed; 2: number of AI API calls made */ ?>
                            <p><?php echo esc_html(sprintf(__('Processed: %1$d · API calls: %2$d', 'binaryph-ai-seo'), $last_run['processed'] ?? 0, $last_run['calls'] ?? 0)); ?></p>
                            <?php if (!empty($last_run['fallbacks'])): ?>
                                <p style="color:var(--bps-warning)"><?php
                                    /* translators: %d: number of AI calls that returned nothing and were replaced by heuristics */
                                    echo esc_html(sprintf(_n('%d AI call returned nothing: the heuristic filled in instead. Check Settings → AI & Search.', '%d AI calls returned nothing: heuristics filled in instead. Check Settings → AI & Search.', (int) $last_run['fallbacks'], 'binaryph-ai-seo'), (int) $last_run['fallbacks']));
                                ?></p>
                            <?php endif; ?>
                            <?php // Interrupted runs never computed score_after - showing "X → 0" would read as a catastrophe. ?>
                            <?php if (!in_array($run_status, ['running', 'partial'], true)): ?>
                                <?php /* translators: 1: SEO score before this run; 2: SEO score after this run */ ?>
                                <p><?php echo esc_html(sprintf(__('Score: %1$d → %2$d', 'binaryph-ai-seo'), $last_run['score_before'] ?? 0, $last_run['score_after'] ?? 0)); ?></p>
                            <?php endif; ?>
                        <?php else: ?>
                            <p class="bps-card-meta"><?php esc_html_e('No automation has run yet.', 'binaryph-ai-seo'); ?></p>
                        <?php endif; ?>
                        <?php
                        $next_ts = wp_next_scheduled('binaryph_ai_seo_cron_hook');
                        if (get_option('bps_schedule_enabled', '0') === '1' && $next_ts):
                            if ($next_ts < time()): ?>
                                <p style="color:var(--bps-warning)"><?php
                                    /* translators: %s: how long the scheduled run is overdue, e.g. "3 hours" */
                                    echo esc_html(sprintf(__('Next run is overdue by %s: WP-Cron only fires when the site gets traffic. Low-traffic sites need a real server cron hitting wp-cron.php.', 'binaryph-ai-seo'), human_time_diff($next_ts, time())));
                                ?></p>
                            <?php else: ?>
                                <p class="bps-card-meta"><?php
                                    /* translators: %s: human-readable time until the next run, e.g. "3 hours" */
                                    echo esc_html(sprintf(__('Next run in %s.', 'binaryph-ai-seo'), human_time_diff(time(), $next_ts)));
                                ?></p>
                            <?php endif;
                        endif;
                        // Catch-up chain visibility: when a follow-up run is queued, show it
                        // with the daily-budget position so "is it still working?" has an answer.
                        $catchup_ts = wp_next_scheduled('bps_optimize_catchup');
                        if ($catchup_ts):
                            $daily = get_option('bps_auto_calls_today', []);
                            $used = (is_array($daily) && ($daily['date'] ?? '') === wp_date('Y-m-d')) ? (int) ($daily['calls'] ?? 0) : 0;
                            $cap = max(1, (int) apply_filters('bps_daily_ai_call_cap', (int) get_option('bps_daily_ai_call_cap', 50)));
                            ?>
                            <p class="bps-card-meta"><?php
                                /* translators: 1: human-readable time until the follow-up run; 2: AI calls used today; 3: daily AI call limit */
                                echo esc_html(sprintf(__('Catch-up active: next follow-up run in %1$s (%2$d of %3$d daily AI calls used).', 'binaryph-ai-seo'), human_time_diff(time(), $catchup_ts), $used, $cap));
                            ?></p>
                        <?php endif;
                        // Orphan pass truth-telling: with the orphans feature on but autolink
                        // EFFECTIVELY off (toggle off, or dry-run suppressing it), the cron can
                        // only cache suggestions - the orphan count will never drop. The toggle
                        // reads the raw option, so dry-run suppression was invisible here.
                        $orphan_feature_on = ($opt_features['orphans'] ?? 'off') !== 'off';
                        $autolink_effective = class_exists('BPS_Orphan_Autolink') && BPS_Orphan_Autolink::enabled();
                        if ($orphan_feature_on && !$autolink_effective): ?>
                            <p style="color:var(--bps-warning)"><?php
                                if (get_option('bps_dry_run_mode', '0') === '1' && get_option('bps_orphan_autolink_enabled', '0') === '1') {
                                    esc_html_e('Orphan auto-link is paused by dry-run mode: runs only cache suggestions, so the orphan count will not drop until dry-run is off.', 'binaryph-ai-seo');
                                } else {
                                    esc_html_e('Orphan fixing is on but auto-link is off: runs only cache suggestions, so the orphan count will not drop. Turn on "Orphan auto-link" above (or wire suggestions manually in Tools).', 'binaryph-ai-seo');
                                }
                            ?></p>
                        <?php endif;
                        $needs_manual = self::needs_manual_count();
                        if ($needs_manual > 0): ?>
                            <p style="color:var(--bps-warning)"><?php
                                /* translators: %d: number of posts automation could not fill (empty/stopword titles) */
                                echo esc_html(sprintf(_n('%d post needs manual attention: automation could not generate anything from its title. Edit the post to retry.', '%d posts need manual attention: automation could not generate anything from their titles. Edit them to retry.', $needs_manual, 'binaryph-ai-seo'), $needs_manual));
                            ?></p>
                        <?php endif; ?>
                        <p style="margin-top:16px"><a class="bps-btn" href="<?php echo esc_url(admin_url('admin.php?page=binaryph-seo-audit')); ?>"><?php esc_html_e('View audit log', 'binaryph-ai-seo'); ?></a></p>
                    </div>
                </div>
            </div>

            <!-- Optimizer modal mount point -->
            <div id="bps-optimize-host" hidden></div>
        </div>

        <script>
        (function () {
            // This inline script runs during page parsing - BEFORE the
            // footer-enqueued bps-core.js defines window.BPS - so defer the
            // actual render to DOMContentLoaded (footer scripts run first).
            function draw() {
                var mount = document.getElementById('bps-score-mount');
                if (mount && window.BPS) BPS.renderScoreRing(mount, <?php echo (int) $score; ?>, { size: 160, stroke: 14 });
            }
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', draw);
            } else {
                draw();
            }
        })();
        </script>
        <?php
    }

    /**
     * @param string|null $href
     * @param string $label
     * @param string $state
     * @param float|int $value
     */
    private static function stat($label, $value, $state = 'ok', $href = null): void {
        echo '<div class="bps-stat" data-state="' . esc_attr($state) . '">';
        echo '<div class="bps-stat-value">' . esc_html(number_format_i18n($value)) . '</div>';
        echo '<div class="bps-stat-label">' . esc_html($label) . '</div>';
        if ($href && $value > 0) {
            echo '<div class="bps-stat-cta"><a href="' . esc_url($href) . '">' . esc_html__('Fix now →', 'binaryph-ai-seo') . '</a></div>';
        }
        echo '</div>';
    }
}
