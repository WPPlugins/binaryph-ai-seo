<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Page_Settings {

    public static function render(): void {
        if (!BPS_Capabilities::user_can()) wp_die(esc_html__('Insufficient permissions.', 'binaryph-ai-seo'));
        // POST handling runs on admin_init (see BPS_Plugin::boot) - by render time the
        // admin header is already sent, so the post/redirect/get redirect must have
        // happened earlier. Nothing to do here.

        // Read-only tab navigation parameter; no state change, no nonce required.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'general';
        // v2.8: the old AI Providers tab merged into AI & Search - keep old links working.
        if ($tab === 'providers') $tab = 'ai-search';
        $tabs = [
            'general'    => __('General', 'binaryph-ai-seo'),
            'ai-search'  => __('AI & Search', 'binaryph-ai-seo'),
            'schema'     => __('Schema', 'binaryph-ai-seo'),
            'ai-visibility' => __('AI Visibility', 'binaryph-ai-seo'),
            'tracking'   => __('Tracking & Verification', 'binaryph-ai-seo'),
            'links'      => __('Links & Archives', 'binaryph-ai-seo'),
            'automation' => __('Automation', 'binaryph-ai-seo'),
            'advanced'   => __('Advanced', 'binaryph-ai-seo'),
        ];
        if (!isset($tabs[$tab])) $tab = 'general';
        ?>
        <div class="wrap bps-page">
            <?php BPS_Admin_UI::page_header(__('Settings', 'binaryph-ai-seo')); ?>

            <div class="bps-tabs">
                <?php foreach ($tabs as $key => $label): ?>
                    <a class="bps-tab" <?php echo $tab === $key ? 'aria-current="page" ' : ''; ?>href="<?php echo esc_url(add_query_arg('tab', $key)); ?>"><?php echo esc_html($label); ?></a>
                <?php endforeach; ?>
            </div>

            <?php // Reviewed (code check): add_query_arg() output is passed through esc_url(), and $tab is whitelisted against $tabs above. ?>
            <form method="post" action="<?php echo esc_url(add_query_arg('tab', $tab)); // nosemgrep: php.lang.security.injection.echoed-request.echoed-request ?>" class="bps-card">
                <?php wp_nonce_field('bps_settings_save', 'bps_settings_nonce'); ?>
                <input type="hidden" name="bps_save_tab" value="<?php echo esc_attr($tab); ?>">
                <?php // Unnamed default submit: Enter-key implicit submission activates the FIRST
                      // submit button in tree order - without this, pressing Enter in any field on a
                      // tab whose first submit is a "Remove key" button would delete that key. ?>
                <button type="submit" tabindex="-1" aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden"></button>

                <?php if ($tab === 'general')    self::tab_general(); ?>
                <?php if ($tab === 'ai-search')  self::tab_ai_search(); ?>
                <?php if ($tab === 'schema')     self::tab_schema(); ?>
                <?php if ($tab === 'ai-visibility') self::tab_ai_visibility(); ?>
                <?php if ($tab === 'tracking')   self::tab_tracking(); ?>
                <?php if ($tab === 'links')      self::tab_links(); ?>
                <?php if ($tab === 'automation') self::tab_automation(); ?>
                <?php if ($tab === 'advanced')   self::tab_advanced(); ?>

                <p style="margin-top:16px"><button type="submit" class="bps-btn bps-btn-primary"><?php esc_html_e('Save changes', 'binaryph-ai-seo'); ?></button></p>
            </form>

            <?php if ($tab === 'automation') self::automation_status_panel(); ?>
        </div>
        <?php
    }

    /**
     * Runs on admin_init (BEFORE any output) so redirect_with_notice() can send headers.
     * Hooked from BPS_Plugin::boot; bails unless the request targets this settings page.
     */
    public static function handle_post(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing check only.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if ($page !== 'binaryph-seo-settings') return;
        if (!BPS_Capabilities::user_can()) return;

        // Notices carried across the post/redirect/get round-trip (see redirect below).
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only notice flags.
        if (isset($_GET['bps_notice'])) {
            $notice = sanitize_key(wp_unslash($_GET['bps_notice']));
            $count  = isset($_GET['bps_count']) ? (int) $_GET['bps_count'] : 0;
            $messages = [
                'saved'            => __('Saved.', 'binaryph-ai-seo'),
                'run_started'      => __('Automation run started in the background: refresh this page in a minute to see the result under "Last automation run".', 'binaryph-ai-seo'),
                /* translators: %d: number of staged dry-run values applied */
                'staged_applied'   => sprintf(_n('Applied %d staged change.', 'Applied %d staged changes.', $count, 'binaryph-ai-seo'), $count),
                /* translators: %d: number of staged dry-run values discarded */
                'staged_discarded' => sprintf(_n('Discarded %d staged change.', 'Discarded %d staged changes.', $count, 'binaryph-ai-seo'), $count),
                'key_removed'      => __('API key removed.', 'binaryph-ai-seo'),
            ];
            if (isset($messages[$notice])) {
                add_settings_error('bps', 'bps_' . $notice, $messages[$notice], 'updated');
            }
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if (!empty($_POST['bps_run_now']) && wp_verify_nonce(sanitize_key($_POST['bps_run_now_nonce'] ?? ''), 'bps_run_now')) {
            // Run in the background: a synchronous run (AI calls + sleep(5) pacing) routinely
            // outlives PHP/proxy limits in an admin request. The one-shot event uses the same
            // worker; the transient lock serialises it against the recurring cron.
            if (!wp_next_scheduled('bps_optimize_first_run')) {
                wp_schedule_single_event(time() + 1, 'bps_optimize_first_run');
            }
            spawn_cron();
            self::redirect_with_notice('run_started');
        }

        if (empty($_POST['bps_settings_nonce'])) return;
        if (!wp_verify_nonce(sanitize_key($_POST['bps_settings_nonce']), 'bps_settings_save')) return;

        $tab = sanitize_key($_POST['bps_save_tab'] ?? 'general');

        // Dry-run staged-changes actions (buttons inside the Advanced tab form).
        $staged_action = sanitize_key($_POST['bps_staged_action'] ?? '');
        if ($staged_action === 'apply') {
            $n = bps_apply_staged_changes(2000);
            self::redirect_with_notice('staged_applied', $n);
        } elseif ($staged_action === 'discard') {
            $n = bps_discard_staged_changes();
            self::redirect_with_notice('staged_discarded', $n);
        }

        if ($tab === 'general') {
            self::save_string('bps_org_name');
            self::save_url('bps_org_logo');
            self::save_string('bps_org_address');
            self::save_string('bps_org_phone');
            self::save_select('bps_org_type', ['Organization','LocalBusiness','Person','Restaurant','Store']);
            self::save_checkbox('bps_sitemap_enabled');
            self::save_checkbox('bps_schema_article_enabled');
            self::save_checkbox('bps_schema_breadcrumb_enabled');
            self::save_checkbox('bps_schema_org_enabled');
            self::save_checkbox('bps_og_tags_enabled');
            self::save_url('bps_default_og_image');
            // One profile URL per line → sameAs on the Organization node, twitter:site.
            $lines = preg_split('/[\r\n]+/', (string) wp_unslash($_POST['bps_social_profiles'] ?? '')); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each line esc_url_raw()'d below.
            $urls  = array_unique(array_filter(array_map(['BPS_User_Profile', 'profile_url'], $lines)));
            update_option('bps_social_profiles', implode("\n", $urls));
        }

        if ($tab === 'ai-search') {
            $provider_ids = BPS_Providers::ids();
            $key_owners = array_merge($provider_ids, ['brave', 'google_pse']);

            // Explicit key removal - blank input means "keep", so without this button a
            // saved key could never be deleted from the UI.
            $remove = isset($_POST['bps_remove_key']) ? sanitize_key(wp_unslash($_POST['bps_remove_key'])) : '';
            if ($remove && in_array($remove, $key_owners, true)) {
                delete_option('bps_' . $remove . '_api_key');
                delete_option('binaryph_ai_seo_' . $remove . '_api_key');
                self::redirect_with_notice('key_removed');
            }

            // API keys (AI providers + search engines), encrypted at rest.
            foreach ($key_owners as $p) {
                if (isset($_POST['bps_' . $p . '_api_key'])) {
                    $val = sanitize_text_field(wp_unslash($_POST['bps_' . $p . '_api_key']));
                    if ($val !== '') update_option('bps_' . $p . '_api_key', BPS_Crypto::encrypt($val));
                }
            }
            self::save_url('bps_openwebui_instance_url');

            // Per-provider models (fetched pick or manual entry - same field).
            foreach ($provider_ids as $p) {
                if (isset($_POST['bps_' . $p . '_model'])) {
                    update_option('bps_' . $p . '_model', sanitize_text_field(wp_unslash($_POST['bps_' . $p . '_model'])));
                }
            }

            // AI load balancer: order comes from the hidden CSV the reorder buttons
            // maintain; enable + search mode are per-provider fields. save_config()
            // whitelists ids/modes and syncs the legacy default/chain options.
            $strategy = sanitize_key(wp_unslash($_POST['bps_lb_strategy'] ?? 'free_first'));
            $order_csv = sanitize_text_field(wp_unslash($_POST['bps_lb_ai_order'] ?? ''));
            $enabled_map = array_map('sanitize_key', array_keys((array) wp_unslash($_POST['bps_lb_enabled'] ?? []))); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- keys sanitized here, values unused.
            $mode_map = (array) wp_unslash($_POST['bps_lb_search_mode'] ?? []); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized per-entry below.
            $order = array_values(array_filter(array_map('sanitize_key', explode(',', $order_csv))));
            foreach ($provider_ids as $p) {
                if (!in_array($p, $order, true)) $order[] = $p;
            }
            $rows = [];
            foreach ($order as $id) {
                if (!in_array($id, $provider_ids, true)) continue;
                $rows[] = [
                    'id'      => $id,
                    'enabled' => in_array($id, $enabled_map, true),
                    'search'  => sanitize_key($mode_map[$id] ?? 'off'),
                ];
            }
            BPS_AI_Router::save_config($strategy, $rows);

            // Search-engine pool.
            $se_strategy = sanitize_key(wp_unslash($_POST['bps_lb_search_strategy'] ?? 'priority'));
            $se_order_csv = sanitize_text_field(wp_unslash($_POST['bps_lb_search_order'] ?? ''));
            $se_enabled = array_map('sanitize_key', array_keys((array) wp_unslash($_POST['bps_se_enabled'] ?? []))); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- keys sanitized here, values unused.
            $se_order = array_values(array_filter(array_map('sanitize_key', explode(',', $se_order_csv))));
            foreach (BPS_Search::ENGINES as $e) {
                if (!in_array($e, $se_order, true)) $se_order[] = $e;
            }
            $engines = [];
            foreach ($se_order as $e) {
                $engines[] = ['id' => $e, 'enabled' => in_array($e, $se_enabled, true)];
            }
            $results = isset($_POST['bps_search_results']) ? absint(wp_unslash($_POST['bps_search_results'])) : 5;
            BPS_Search::save_config($se_strategy, $engines, $results);

            self::save_string('bps_google_pse_cx');
            self::save_string('bps_mistral_search_agent_id');
            // Advanced-only fields render conditionally - saving while they're hidden
            // must not reset them to defaults (that silently disabled the budget cap).
            if (isset($_POST['bps_monthly_budget_cents'])) self::save_int('bps_monthly_budget_cents');
            if (isset($_POST['bps_lb_cooldown_secs'])) self::save_int('bps_lb_cooldown_secs', 30, 3600, 300);
            if (isset($_POST['bps_ai_call_delay'])) self::save_int('bps_ai_call_delay', 0, 30, 2);
        }

        if ($tab === 'automation') {
            self::save_checkbox('bps_schedule_enabled');
            self::save_select('bps_schedule_frequency', ['hourly','daily','weekly']);
            // Only accept a real HH:MM - garbage here would silently schedule midnight.
            $time_raw = isset($_POST['bps_schedule_time']) ? sanitize_text_field(wp_unslash($_POST['bps_schedule_time'])) : '';
            if (preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', $time_raw)) {
                update_option('bps_schedule_time', $time_raw);
            }
            self::save_int('bps_max_api_calls_per_run', 1, 200, 10);
            self::save_checkbox('bps_catchup_enabled');
            self::save_int('bps_daily_ai_call_cap', 1, 1000, 50);
            self::save_int('bps_optimizer_click_max', 1, 2000, 50);
            self::save_select('bps_optimizer_ai_mode', ['heuristic','ai']);

            // The cron worker reads `bps_opt_features` (per-feature map) since v2.2.6.
            // Apply the automation toggles to the feature map, while respecting the blanket AI mode.
            $blanket_mode = sanitize_key($_POST['bps_optimizer_ai_mode'] ?? '');
            if (!in_array($blanket_mode, ['heuristic', 'ai'], true)) {
                $blanket_mode = get_option('bps_optimizer_ai_mode', 'heuristic');
            }

            if (class_exists('BPS_Optimizer')) {
                $old_features = BPS_Optimizer::resolve_features();
                $features = [];
                $features['focus_kw']  = !empty($_POST['bps_auto_focus_kw'])  ? ($old_features['focus_kw'] !== 'off'  ? $old_features['focus_kw']  : $blanket_mode) : 'off';
                $features['meta_desc'] = !empty($_POST['bps_auto_meta_desc']) ? ($old_features['meta_desc'] !== 'off' ? $old_features['meta_desc'] : $blanket_mode) : 'off';
                $features['seo_title'] = !empty($_POST['bps_auto_seo_title']) ? ($old_features['seo_title'] !== 'off' ? $old_features['seo_title'] : $blanket_mode) : 'off';
                $features['image_alt'] = !empty($_POST['bps_auto_image_alt']) ? ($old_features['image_alt'] !== 'off' ? $old_features['image_alt'] : $blanket_mode) : 'off';
                $features['orphans']   = !empty($_POST['bps_auto_orphans'])   ? ($old_features['orphans'] !== 'off'   ? $old_features['orphans']   : $blanket_mode) : 'off';

                // If the global AI mode dropdown was changed, sync all enabled features to that new mode
                $old_blanket = get_option('bps_optimizer_ai_mode', 'heuristic');
                if (isset($_POST['bps_optimizer_ai_mode']) && $_POST['bps_optimizer_ai_mode'] !== $old_blanket) {
                    foreach ($features as $k => $v) {
                        if ($v !== 'off') $features[$k] = $blanket_mode;
                    }
                }

                update_option('bps_opt_features', $features);
            }

            // Reschedule cron
            wp_clear_scheduled_hook('binaryph_ai_seo_cron_hook');
            if (get_option('bps_schedule_enabled', '0') === '1') {
                BPS_Installer::schedule_cron();
            }
            // A queued catch-up one-shot must die with either toggle - the handler
            // re-checks the options anyway, but leaving the event queued shows a
            // misleading "catch-up active" line on the dashboard.
            if (get_option('bps_schedule_enabled', '0') !== '1' || get_option('bps_catchup_enabled', '1') !== '1') {
                wp_clear_scheduled_hook('bps_optimize_catchup');
            }
            // Automation settings feed the dashboard's throughput forecast - refresh it.
            delete_transient('bps_backlog_forecast');
        }

        if ($tab === 'advanced') {
            self::save_select('bps_coexistence_mode', ['native','defer','supplement','override']);
            self::save_select('bps_seo_target', ['auto','native','yoast','rankmath','aioseo']);
            self::save_textarea('bps_robots_txt');
            self::save_checkbox('bps_audit_log_enabled');
            if (isset($_POST['bps_audit_max_rows'])) self::save_int('bps_audit_max_rows', 0, 1000000, 5000);
            self::save_checkbox('bps_redirect_404_logging');
            self::save_checkbox('bps_404_filter_noise');
            self::save_checkbox('bps_dry_run_mode');
            self::save_checkbox('bps_show_advanced_settings');
            self::save_checkbox('bps_locale_aware_prompts');
            BPS_Adapter_Factory::reset_cache();
        }

        if ($tab === 'schema') {
            foreach (['faq','howto','product','recipe','event','course','jobposting'] as $k) {
                self::save_checkbox('bps_schema_' . $k . '_enabled');
            }
            if (isset($_POST['bps_schema_localbusiness_locations'])) {
                // Body is JSON: decode the raw value and store a re-encoded copy.
                // sanitize_textarea_field() stripped %XX sequences out of URLs inside it.
                $raw = trim((string) wp_unslash($_POST['bps_schema_localbusiness_locations'])); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- decoded, sanitized per field and re-encoded below.
                $decoded = $raw === '' ? null : json_decode($raw, true);
                if ($raw === '') {
                    update_option('bps_schema_localbusiness_locations', '');
                } elseif (is_array($decoded)) {
                    array_walk_recursive($decoded, function (&$v) { if (is_string($v)) $v = sanitize_text_field($v); });
                    update_option('bps_schema_localbusiness_locations', wp_json_encode($decoded));
                }
            }
            self::save_checkbox('bps_faq_display');
            $autolink_was = get_option('bps_orphan_autolink_enabled', '0');
            self::save_checkbox('bps_orphan_autolink_enabled');
            // Validated select: only 1 or 3 are allowed.
            $autolink_count = isset($_POST['bps_orphan_autolink_count']) ? (int) $_POST['bps_orphan_autolink_count'] : 1;
            update_option('bps_orphan_autolink_count', in_array($autolink_count, [1, 3], true) ? $autolink_count : 1);
            // Toggling auto-link changes whether autolink meta counts as inbound links in
            // the orphan detector - bust its cache so counts update immediately (the REST
            // toggle already does this; the Settings path was missing it).
            if ($autolink_was !== get_option('bps_orphan_autolink_enabled', '0') && class_exists('BPS_Orphan_Detector')) {
                BPS_Orphan_Detector::invalidate();
            }
        }

        if ($tab === 'ai-visibility') {
            self::save_checkbox('bps_llms_txt_enabled');
            self::save_textarea('bps_llms_txt_intro');
            self::save_checkbox('bps_markdown_enabled');
            self::save_select('bps_ai_crawler_policy', BPS_Robots::POLICIES);
            $indexnow_was = get_option('bps_indexnow_enabled', '0');
            self::save_checkbox('bps_indexnow_enabled');
            if (get_option('bps_indexnow_enabled') === '1') {
                BPS_IndexNow::key(); // generate the key now so its URL can be shown
                if ($indexnow_was !== '1' || !empty($_POST['bps_indexnow_submit_all'])) {
                    self::indexnow_submit_all();
                }
            }
            // llms.txt rewrite rule must register on the next request (new option value).
            set_transient('bps_flush_rewrites', 1, MINUTE_IN_SECONDS);
            delete_transient('bps_llms_txt');
        }

        if ($tab === 'tracking') {
            foreach (['google','bing','yandex','pinterest','baidu','norton','alexa'] as $k) {
                // Extract content="…" from a pasted <meta> tag BEFORE sanitizing - tag
                // stripping would otherwise reduce the whole tag to an empty string.
                $raw = isset($_POST['bps_verify_' . $k]) ? (string) wp_unslash($_POST['bps_verify_' . $k]) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized below.
                if (preg_match('/content=[\'"]([^\'"]+)[\'"]/i', $raw, $m)) $raw = $m[1];
                update_option('bps_verify_' . $k, trim(sanitize_text_field($raw)));
            }
            self::save_string('bps_ga4_id');
            self::save_checkbox('bps_ga4_exclude_admins');
            self::save_checkbox('bps_ga4_anon_ip');
        }

        if ($tab === 'links') {
            self::save_checkbox('bps_external_nofollow');
            self::save_checkbox('bps_external_newtab');
            self::save_checkbox('bps_redirect_attachments');
            self::save_checkbox('bps_capitalize_titles');
            self::save_checkbox('bps_strip_category_base');
            self::save_checkbox('bps_noindex_author');
            self::save_checkbox('bps_noindex_date');
            self::save_checkbox('bps_noindex_search');
            self::save_checkbox('bps_noindex_paged');
            // One switch per public taxonomy, posted as bps_noindex_taxonomies[<name>]=1; only
            // names WordPress knows are stored.
            $posted = isset($_POST['bps_noindex_taxonomies']) ? array_map('sanitize_key', (array) wp_unslash($_POST['bps_noindex_taxonomies'])) : [];
            $hidden = array_map('sanitize_key', array_map('strval', array_keys(array_filter($posted))));
            update_option('bps_noindex_taxonomies', array_values(array_intersect(self::archive_taxonomies(), $hidden)));
            // strip_category_base needs a rewrite-flush to take effect. Deferred to the next
            // request's init: the rules for the NEW value are only registered there (this
            // handler runs on admin_init with the old value's hooks already in place).
            set_transient('bps_flush_rewrites', 1, MINUTE_IN_SECONDS);
        }

        // Post/redirect/get: without this, refreshing after Save re-submits the form
        // (and F5 after "Run now" used to re-run the whole automation).
        self::redirect_with_notice('saved');
    }

    /**
     * Redirects back to the current settings tab with a notice flag and exits.
     * The flag is turned back into an admin notice at the top of handle_post().
     * @param int $count
     * @param string $notice
     */
    private static function redirect_with_notice($notice, $count = 0): void {
        // phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- reading tab for redirect only; caller verified the nonce.
        $tab = sanitize_key($_POST['bps_save_tab'] ?? ($_GET['tab'] ?? 'general'));
        // phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
        $url = add_query_arg([
            'page'       => 'binaryph-seo-settings',
            'tab'        => $tab,
            'bps_notice' => $notice,
            'bps_count'  => (int) $count,
        ], admin_url('admin.php'));
        wp_safe_redirect($url);
        exit;
    }

    // Nonce verification happens once in handle_post() before any of these save_* helpers run.
    // phpcs:disable WordPress.Security.NonceVerification.Missing
    /**
     * @param string $k
     */
    private static function save_string($k): void { update_option($k, sanitize_text_field(wp_unslash($_POST[$k] ?? ''))); }
    /**
     * @param string $k
     */
    private static function save_url($k): void { update_option($k, esc_url_raw(wp_unslash($_POST[$k] ?? ''))); }
    /**
     * @param string $k
     */
    private static function save_textarea($k): void { update_option($k, sanitize_textarea_field(wp_unslash($_POST[$k] ?? ''))); }
    /**
     * @param list<string> $allowed
     * @param string $k
     */
    private static function save_select($k, $allowed): void { $v = isset($_POST[$k]) ? sanitize_key(wp_unslash($_POST[$k])) : ''; if (in_array($v, $allowed, true)) update_option($k, $v); }
    /**
     * @param string $k
     */
    private static function save_checkbox($k): void { update_option($k, !empty($_POST[$k]) ? '1' : '0'); }
    /**
     * @param int $default
     * @param string $k
     * @param int $max
     * @param int $min
     */
    private static function save_int($k, $min = 0, $max = PHP_INT_MAX, $default = 0): void {
        $raw = isset($_POST[$k]) ? absint(wp_unslash($_POST[$k])) : $default;
        if ($raw < $min || $raw > $max) $raw = $default;
        update_option($k, $raw);
    }
    // phpcs:enable WordPress.Security.NonceVerification.Missing

    private static function tab_general(): void {
        BPS_Admin_UI::help_card(
            'settings_general',
            __('Tell Google about your business', 'binaryph-ai-seo'),
            __('Filling these out helps Google show your name, logo, and contact info in search results.', 'binaryph-ai-seo')
        );
        ?>
        <div class="bps-form-row">
            <label for="bps_org_name"><?php esc_html_e('Business name', 'binaryph-ai-seo'); ?></label>
            <input type="text" id="bps_org_name" name="bps_org_name" value="<?php echo esc_attr(get_option('bps_org_name', '')); ?>">
        </div>
        <div class="bps-form-row">
            <label for="bps_org_logo"><?php esc_html_e('Logo URL', 'binaryph-ai-seo'); ?></label>
            <input type="text" id="bps_org_logo" name="bps_org_logo" value="<?php echo esc_attr(get_option('bps_org_logo', '')); ?>" placeholder="https://...">
        </div>
        <div class="bps-form-row">
            <label for="bps_org_type"><?php esc_html_e('Business type', 'binaryph-ai-seo'); ?></label>
            <select id="bps_org_type" name="bps_org_type">
                <?php foreach (['Organization','LocalBusiness','Person','Restaurant','Store'] as $t): ?>
                    <option value="<?php echo esc_attr($t); ?>" <?php selected(get_option('bps_org_type', 'Organization'), $t); ?>><?php echo esc_html($t); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="bps-form-row">
            <label for="bps_org_address"><?php esc_html_e('Address (optional)', 'binaryph-ai-seo'); ?></label>
            <input type="text" id="bps_org_address" name="bps_org_address" value="<?php echo esc_attr(get_option('bps_org_address', '')); ?>">
        </div>
        <div class="bps-form-row">
            <label for="bps_org_phone"><?php esc_html_e('Phone (optional)', 'binaryph-ai-seo'); ?></label>
            <input type="text" id="bps_org_phone" name="bps_org_phone" value="<?php echo esc_attr(get_option('bps_org_phone', '')); ?>">
        </div>

        <div class="bps-form-row">
            <label for="bps_social_profiles"><?php esc_html_e('Social profiles (optional)', 'binaryph-ai-seo'); ?></label>
            <textarea id="bps_social_profiles" name="bps_social_profiles" rows="3" placeholder="https://www.facebook.com/…&#10;https://x.com/…&#10;https://www.linkedin.com/company/…"><?php echo esc_textarea(get_option('bps_social_profiles', '')); ?></textarea>
            <p class="description"><?php esc_html_e('One URL per line. Tells Google and AI assistants these accounts belong to you (schema "sameAs"). An X/Twitter profile also sets the twitter:site tag.', 'binaryph-ai-seo'); ?></p>
        </div>
        <div class="bps-form-row">
            <label for="bps_default_og_image"><?php esc_html_e('Default share image URL (optional)', 'binaryph-ai-seo'); ?></label>
            <input type="text" id="bps_default_og_image" name="bps_default_og_image" value="<?php echo esc_attr(get_option('bps_default_og_image', '')); ?>" placeholder="https://...">
            <p class="description"><?php esc_html_e('Used for link previews when a page has no featured image (1200×630 works best). Falls back to your logo, then the site icon.', 'binaryph-ai-seo'); ?></p>
        </div>

        <h3><?php esc_html_e('Features', 'binaryph-ai-seo'); ?></h3>
        <?php
        $sitemap_url = class_exists('BPS_Sitemap') ? BPS_Sitemap::url() : '';
        if ($sitemap_url): ?>
            <p class="description"><?php esc_html_e('Your sitemap:', 'binaryph-ai-seo'); ?> <a href="<?php echo esc_url($sitemap_url); ?>" target="_blank" rel="noopener"><?php echo esc_html($sitemap_url); ?></a>: <?php esc_html_e('submit this URL in Google Search Console and Bing Webmaster Tools.', 'binaryph-ai-seo'); ?></p>
        <?php endif; ?>
        <?php self::checkbox_row('bps_sitemap_enabled', __('Enable XML sitemap', 'binaryph-ai-seo'), __('A map Google uses to find all your pages.', 'binaryph-ai-seo')); ?>
        <?php self::checkbox_row('bps_schema_article_enabled', __('Add article info for Google', 'binaryph-ai-seo'), __('Helps your blog posts show with author and date in search results.', 'binaryph-ai-seo')); ?>
        <?php self::checkbox_row('bps_schema_breadcrumb_enabled', __('Add breadcrumb info for Google', 'binaryph-ai-seo'), __('Shows clickable trail in search results.', 'binaryph-ai-seo')); ?>
        <?php self::checkbox_row('bps_schema_org_enabled', __('Add organization info for Google', 'binaryph-ai-seo'), __('Tells Google your business name and logo.', 'binaryph-ai-seo')); ?>
        <?php self::checkbox_row('bps_og_tags_enabled', __('Add social sharing tags', 'binaryph-ai-seo'), __('Makes your links look nice on Facebook, Twitter, LinkedIn.', 'binaryph-ai-seo')); ?>
        <?php
    }

    private static function tab_ai_search(): void {
        BPS_Admin_UI::help_card(
            'settings_ai_search',
            __('AI runs on YOUR account: now with load balancing', 'binaryph-ai-seo'),
            __('Enable several providers and BinaryPH spreads AI calls across them, failing over automatically when one errors or rate-limits. You bring your own API keys: requests go directly from your server to <strong>your</strong> providers; we never see, store, or proxy your prompts or data. Most providers offer a generous free tier.', 'binaryph-ai-seo')
        );

        $lb = BPS_AI_Router::config();
        $registry = BPS_Providers::all();
        ?>
        <div class="bps-form-row">
            <label for="bps_lb_strategy"><?php esc_html_e('Routing strategy', 'binaryph-ai-seo'); ?></label>
            <select id="bps_lb_strategy" name="bps_lb_strategy">
                <option value="free_first" <?php selected($lb['strategy'], 'free_first'); ?>><?php esc_html_e('Prefer free first: free providers/models before paid, rotating within each group', 'binaryph-ai-seo'); ?></option>
                <option value="round_robin" <?php selected($lb['strategy'], 'round_robin'); ?>><?php esc_html_e('Round-robin: rotate through all enabled providers evenly', 'binaryph-ai-seo'); ?></option>
                <option value="priority" <?php selected($lb['strategy'], 'priority'); ?>><?php esc_html_e('Fixed priority: always use the top provider, fail over down the list', 'binaryph-ai-seo'); ?></option>
            </select>
            <p class="description"><?php esc_html_e('Every strategy fails over to the next provider on errors. Providers that just failed are put on a short cooldown and tried last.', 'binaryph-ai-seo'); ?></p>
        </div>

        <h3 style="margin-top:24px"><?php esc_html_e('AI providers', 'binaryph-ai-seo'); ?></h3>
        <p class="bps-card-meta"><?php esc_html_e('Toggle a provider into the pool, order it with the arrows, pick a model (fetched lists show free models first), and optionally give it web search. Keys are stored encrypted.', 'binaryph-ai-seo'); ?></p>

        <input type="hidden" id="bps_lb_ai_order" name="bps_lb_ai_order" value="<?php echo esc_attr(implode(',', array_column($lb['providers'], 'id'))); ?>">
        <div class="bps-provider-stack" id="bps-provider-stack">
        <?php foreach ($lb['providers'] as $row):
            $p = $row['id'];
            $def = $registry[$p] ?? null;
            if (!$def) continue;
            $has_key = get_option('bps_' . $p . '_api_key', '') !== '';
            $configured = BPS_Providers::is_configured($p);
            $cooling = BPS_AI_Router::in_cooldown($p);
            $native = BPS_Providers::supports_native_search($p);
            $model_val = get_option('bps_' . $p . '_model', '');
            $free_badge = $def['free'] === 'all' ? __('free tier', 'binaryph-ai-seo') : ($def['free'] === 'model' ? __('free models', 'binaryph-ai-seo') : __('paid', 'binaryph-ai-seo'));
            $state = $cooling ? 'failed' : ($configured ? 'ready' : 'idle');
            $state_label = $cooling ? __('Cooling down', 'binaryph-ai-seo') : ($configured ? __('Ready', 'binaryph-ai-seo') : __('Needs setup', 'binaryph-ai-seo'));
        ?>
            <div class="bps-provider-card" data-provider="<?php echo esc_attr($p); ?>">
                <div class="bps-provider-head">
                    <label class="bps-switch">
                        <input type="checkbox" name="bps_lb_enabled[<?php echo esc_attr($p); ?>]" value="1" <?php checked($row['enabled']); ?> aria-label="<?php echo esc_attr(sprintf(/* translators: %s: provider name */ __('Include %s in the load balancer', 'binaryph-ai-seo'), $def['label'])); ?>">
                        <span class="bps-switch-track" aria-hidden="true"></span>
                    </label>
                    <strong class="bps-provider-name"><?php echo esc_html($def['label']); ?></strong>
                    <span class="bps-chip bps-chip-<?php echo $def['free'] === 'none' ? 'paid' : 'free'; ?>"><?php echo esc_html($free_badge); ?></span>
                    <span class="bps-pill" data-state="<?php echo esc_attr($state); ?>"><?php echo esc_html($state_label); ?></span>
                    <span class="bps-provider-reorder">
                        <button type="button" class="bps-btn bps-order-up" aria-label="<?php esc_attr_e('Move up', 'binaryph-ai-seo'); ?>">▲</button>
                        <button type="button" class="bps-btn bps-order-down" aria-label="<?php esc_attr_e('Move down', 'binaryph-ai-seo'); ?>">▼</button>
                    </span>
                </div>
                <div class="bps-provider-body">
                    <?php if ($def['needs_key']): ?>
                    <div class="bps-form-row">
                        <label for="bps_<?php echo esc_attr($p); ?>_api_key">
                            <?php esc_html_e('API key', 'binaryph-ai-seo'); ?>
                            <?php if (!empty($def['key_url'])): ?>
                               : <a href="<?php echo esc_url($def['key_url']); ?>" target="_blank" rel="noopener"><?php esc_html_e('Get a key', 'binaryph-ai-seo'); ?></a>
                            <?php endif; ?>
                        </label>
                        <div class="bps-inline-fields">
                            <span class="bps-secret-field"><input type="password" id="bps_<?php echo esc_attr($p); ?>_api_key" name="bps_<?php echo esc_attr($p); ?>_api_key" value="" autocomplete="new-password" placeholder="<?php echo $has_key ? esc_attr__('•••••••• (saved: leave blank to keep)', 'binaryph-ai-seo') : ''; ?>"><?php BPS_Admin_UI::secret_toggle('bps_' . $p . '_api_key'); ?></span>
                            <?php if ($has_key): ?>
                                <button type="button" class="bps-btn bps-test-provider" data-provider="<?php echo esc_attr($p); ?>"><?php esc_html_e('Test', 'binaryph-ai-seo'); ?></button>
                                <button type="submit" class="bps-btn bps-btn-danger" name="bps_remove_key" value="<?php echo esc_attr($p); ?>" title="<?php esc_attr_e('Deletes the saved key for this provider. You can paste a new one any time.', 'binaryph-ai-seo'); ?>"><?php esc_html_e('Remove', 'binaryph-ai-seo'); ?></button>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                    <?php if ($p === 'openwebui'): ?>
                    <div class="bps-form-row">
                        <label for="bps_openwebui_instance_url"><?php esc_html_e('Instance URL', 'binaryph-ai-seo'); ?></label>
                        <input type="text" id="bps_openwebui_instance_url" name="bps_openwebui_instance_url" value="<?php echo esc_attr(get_option('bps_openwebui_instance_url', '')); ?>" placeholder="https://your-openwebui.example.com">
                    </div>
                    <?php endif; ?>
                    <div class="bps-form-row">
                        <label for="bps_<?php echo esc_attr($p); ?>_model"><?php esc_html_e('Model', 'binaryph-ai-seo'); ?></label>
                        <div class="bps-inline-fields">
                            <input type="text" id="bps_<?php echo esc_attr($p); ?>_model" name="bps_<?php echo esc_attr($p); ?>_model" value="<?php echo esc_attr($model_val); ?>" placeholder="<?php echo esc_attr(sprintf(/* translators: %s: default model id */ __('default: %s', 'binaryph-ai-seo'), $def['default_model'])); ?>">
                            <button type="button" class="bps-btn bps-fetch-models" data-provider="<?php echo esc_attr($p); ?>" data-target="bps_<?php echo esc_attr($p); ?>_model"><?php esc_html_e('Fetch models', 'binaryph-ai-seo'); ?></button>
                        </div>
                        <select class="bps-model-select" data-target="bps_<?php echo esc_attr($p); ?>_model" hidden aria-label="<?php echo esc_attr(sprintf(/* translators: %s: provider name */ __('Fetched models for %s', 'binaryph-ai-seo'), $def['label'])); ?>"></select>
                        <p class="description"><?php esc_html_e('Pick from the fetched list (free models first) or type any model id manually.', 'binaryph-ai-seo'); ?></p>
                    </div>
                    <div class="bps-form-row">
                        <label for="bps_lb_search_mode_<?php echo esc_attr($p); ?>"><?php esc_html_e('Web search for this provider', 'binaryph-ai-seo'); ?></label>
                        <select id="bps_lb_search_mode_<?php echo esc_attr($p); ?>" name="bps_lb_search_mode[<?php echo esc_attr($p); ?>]">
                            <option value="off" <?php selected($row['search'], 'off'); ?>><?php esc_html_e('Off', 'binaryph-ai-seo'); ?></option>
                            <option value="native" <?php selected($row['search'], 'native'); ?> <?php disabled($native === ''); ?>><?php echo esc_html($native !== '' ? __('Native: the provider searches the web itself', 'binaryph-ai-seo') : __('Native (not supported by this provider)', 'binaryph-ai-seo')); ?></option>
                            <option value="external" <?php selected($row['search'], 'external'); ?>><?php esc_html_e('External: inject results from your search engines below', 'binaryph-ai-seo'); ?></option>
                        </select>
                        <?php if ($p === 'openrouter'): ?>
                            <p class="description"><?php esc_html_e('Heads-up: OpenRouter\'s native web plugin bills ~$0.005 per request to your credits even on ":free" models.', 'binaryph-ai-seo'); ?></p>
                        <?php elseif ($p === 'groq'): ?>
                            <p class="description"><?php esc_html_e('Native search routes the call through groq/compound-mini (built-in web search, free-tier eligible).', 'binaryph-ai-seo'); ?></p>
                        <?php elseif ($p === 'gemini'): ?>
                            <p class="description"><?php esc_html_e('Native Google Search grounding includes a free daily quota on Flash models; beyond it Google bills per grounded request (counted toward your budget cap).', 'binaryph-ai-seo'); ?></p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
        </div>

        <h3 style="margin-top:24px"><?php esc_html_e('Search engines', 'binaryph-ai-seo'); ?></h3>
        <p class="bps-card-meta"><?php esc_html_e('Used when a provider\'s search mode is "External" (and as fallback when native search fails). The first working engine wins; others are failover.', 'binaryph-ai-seo'); ?></p>

        <?php $se = BPS_Search::config(); ?>
        <div class="bps-form-row">
            <label for="bps_lb_search_strategy"><?php esc_html_e('Search routing', 'binaryph-ai-seo'); ?></label>
            <select id="bps_lb_search_strategy" name="bps_lb_search_strategy">
                <option value="priority" <?php selected($se['strategy'], 'priority'); ?>><?php esc_html_e('Priority: always try the top engine first', 'binaryph-ai-seo'); ?></option>
                <option value="round_robin" <?php selected($se['strategy'], 'round_robin'); ?>><?php esc_html_e('Round-robin: spread queries across engines', 'binaryph-ai-seo'); ?></option>
            </select>
        </div>
        <div class="bps-form-row">
            <label for="bps_search_results"><?php esc_html_e('Results per query', 'binaryph-ai-seo'); ?></label>
            <input type="number" id="bps_search_results" name="bps_search_results" min="1" max="10" value="<?php echo esc_attr($se['results']); ?>">
        </div>

        <input type="hidden" id="bps_lb_search_order" name="bps_lb_search_order" value="<?php echo esc_attr(implode(',', array_column($se['engines'], 'id'))); ?>">
        <div class="bps-provider-stack" id="bps-engine-stack">
        <?php foreach ($se['engines'] as $erow):
            $e = $erow['id'];
            $configured = BPS_Search::engine_configured($e);
            $uses = BPS_Search::uses_today($e);
        ?>
            <div class="bps-provider-card" data-engine="<?php echo esc_attr($e); ?>">
                <div class="bps-provider-head">
                    <label class="bps-switch">
                        <input type="checkbox" name="bps_se_enabled[<?php echo esc_attr($e); ?>]" value="1" <?php checked($erow['enabled']); ?> aria-label="<?php echo esc_attr(sprintf(/* translators: %s: search engine name */ __('Include %s in search failover', 'binaryph-ai-seo'), BPS_Search::engine_label($e))); ?>">
                        <span class="bps-switch-track" aria-hidden="true"></span>
                    </label>
                    <strong class="bps-provider-name"><?php echo esc_html(BPS_Search::engine_label($e)); ?></strong>
                    <span class="bps-pill" data-state="<?php echo $configured ? 'ready' : 'idle'; ?>"><?php echo $configured ? esc_html__('Ready', 'binaryph-ai-seo') : esc_html__('Needs setup', 'binaryph-ai-seo'); ?></span>
                    <?php if ($uses > 0): ?>
                        <span class="bps-card-meta"><?php /* translators: %d: number of search queries today */ echo esc_html(sprintf(__('%d queries today', 'binaryph-ai-seo'), $uses)); ?></span>
                    <?php endif; ?>
                    <span class="bps-provider-reorder">
                        <button type="button" class="bps-btn bps-order-up" aria-label="<?php esc_attr_e('Move up', 'binaryph-ai-seo'); ?>">▲</button>
                        <button type="button" class="bps-btn bps-order-down" aria-label="<?php esc_attr_e('Move down', 'binaryph-ai-seo'); ?>">▼</button>
                    </span>
                </div>
                <div class="bps-provider-body">
                    <?php if ($e === 'brave'):
                        $has_key = get_option('bps_brave_api_key', '') !== ''; ?>
                    <div class="bps-form-row">
                        <label for="bps_brave_api_key"><?php esc_html_e('Brave Search API key', 'binaryph-ai-seo'); ?>: <a href="https://api-dashboard.search.brave.com/" target="_blank" rel="noopener"><?php esc_html_e('Get a key', 'binaryph-ai-seo'); ?></a></label>
                        <div class="bps-inline-fields">
                            <span class="bps-secret-field"><input type="password" id="bps_brave_api_key" name="bps_brave_api_key" value="" autocomplete="new-password" placeholder="<?php echo $has_key ? esc_attr__('•••••••• (saved: leave blank to keep)', 'binaryph-ai-seo') : ''; ?>"><?php BPS_Admin_UI::secret_toggle('bps_brave_api_key'); ?></span>
                            <button type="button" class="bps-btn bps-test-search" data-engine="brave"><?php esc_html_e('Test', 'binaryph-ai-seo'); ?></button>
                            <?php if ($has_key): ?>
                                <button type="submit" class="bps-btn bps-btn-danger" name="bps_remove_key" value="brave"><?php esc_html_e('Remove', 'binaryph-ai-seo'); ?></button>
                            <?php endif; ?>
                        </div>
                        <p class="description"><?php esc_html_e('The Search plan includes ~$5 of free credits monthly (≈1,000 queries).', 'binaryph-ai-seo'); ?></p>
                    </div>
                    <?php elseif ($e === 'google_pse'):
                        $has_key = get_option('bps_google_pse_api_key', '') !== ''; ?>
                    <div class="bps-notice-inline" role="note">
                        <?php esc_html_e('Google closed the Custom Search JSON API to new customers and retires it on Jan 1, 2027. Use it only if you already have a working key + engine; otherwise prefer Brave or a Mistral agent.', 'binaryph-ai-seo'); ?>
                    </div>
                    <div class="bps-form-row">
                        <label for="bps_google_pse_api_key"><?php esc_html_e('Google API key', 'binaryph-ai-seo'); ?></label>
                        <div class="bps-inline-fields">
                            <span class="bps-secret-field"><input type="password" id="bps_google_pse_api_key" name="bps_google_pse_api_key" value="" autocomplete="new-password" placeholder="<?php echo $has_key ? esc_attr__('•••••••• (saved: leave blank to keep)', 'binaryph-ai-seo') : ''; ?>"><?php BPS_Admin_UI::secret_toggle('bps_google_pse_api_key'); ?></span>
                            <button type="button" class="bps-btn bps-test-search" data-engine="google_pse"><?php esc_html_e('Test', 'binaryph-ai-seo'); ?></button>
                            <?php if ($has_key): ?>
                                <button type="submit" class="bps-btn bps-btn-danger" name="bps_remove_key" value="google_pse"><?php esc_html_e('Remove', 'binaryph-ai-seo'); ?></button>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="bps-form-row">
                        <label for="bps_google_pse_cx"><?php esc_html_e('Search engine ID (cx)', 'binaryph-ai-seo'); ?></label>
                        <input type="text" id="bps_google_pse_cx" name="bps_google_pse_cx" value="<?php echo esc_attr(get_option('bps_google_pse_cx', '')); ?>">
                    </div>
                    <?php elseif ($e === 'mistral_agent'): ?>
                    <div class="bps-form-row">
                        <label for="bps_mistral_search_agent_id"><?php esc_html_e('Your search agent', 'binaryph-ai-seo'); ?></label>
                        <div class="bps-inline-fields">
                            <input type="text" id="bps_mistral_search_agent_id" name="bps_mistral_search_agent_id" value="<?php echo esc_attr(get_option('bps_mistral_search_agent_id', '')); ?>" placeholder="ag_...">
                            <button type="button" class="bps-btn bps-fetch-agents" data-target="bps_mistral_search_agent_id"><?php esc_html_e('Fetch agents', 'binaryph-ai-seo'); ?></button>
                            <button type="button" class="bps-btn bps-test-search" data-engine="mistral_agent"><?php esc_html_e('Test', 'binaryph-ai-seo'); ?></button>
                        </div>
                        <select class="bps-model-select" data-target="bps_mistral_search_agent_id" hidden aria-label="<?php esc_attr_e('Fetched Mistral agents', 'binaryph-ai-seo'); ?>"></select>
                        <p class="description"><?php esc_html_e('Uses your Mistral API key (set on the Mistral provider card above). Build the agent in Mistral Studio with the web-search capability; agents that answer with Google-CSE-style JSON work best, but citation output works too. Note: agent web searches use connector tokens: a searched answer can cost far more tokens than it looks.', 'binaryph-ai-seo'); ?></p>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
        </div>

        <?php if (BPS_Admin_UI::show_advanced()): ?>
            <h3 style="margin-top:24px"><?php esc_html_e('Advanced', 'binaryph-ai-seo'); ?></h3>
            <div class="bps-form-row">
                <label for="bps_monthly_budget_cents"><?php esc_html_e('Monthly budget (cents, 0 = unlimited)', 'binaryph-ai-seo'); ?> <span class="bps-advanced-chip">Advanced</span></label>
                <input type="text" id="bps_monthly_budget_cents" name="bps_monthly_budget_cents" value="<?php echo esc_attr(get_option('bps_monthly_budget_cents', 0)); ?>">
            </div>
            <div class="bps-form-row">
                <label for="bps_lb_cooldown_secs"><?php esc_html_e('Failure cooldown (seconds)', 'binaryph-ai-seo'); ?> <span class="bps-advanced-chip">Advanced</span></label>
                <input type="number" id="bps_lb_cooldown_secs" name="bps_lb_cooldown_secs" min="30" max="3600" value="<?php echo esc_attr((string) (int) get_option('bps_lb_cooldown_secs', 300)); ?>">
                <p class="description"><?php esc_html_e('How long a failing provider is tried last before rejoining the rotation. Rate-limit responses can extend this automatically.', 'binaryph-ai-seo'); ?></p>
            </div>
            <div class="bps-form-row">
                <label for="bps_ai_call_delay"><?php esc_html_e('Pause between scheduled AI calls (seconds)', 'binaryph-ai-seo'); ?> <span class="bps-advanced-chip">Advanced</span></label>
                <input type="number" id="bps_ai_call_delay" name="bps_ai_call_delay" min="0" max="30" value="<?php echo esc_attr((string) (int) get_option('bps_ai_call_delay', 2)); ?>">
            </div>
        <?php endif;
    }

    private static function tab_automation(): void {
        BPS_Admin_UI::help_card(
            'settings_automation',
            __('Automatic SEO updates', 'binaryph-ai-seo'),
            __('We can quietly fill in missing keywords and snippets on a schedule. Each run is capped to keep your hosting safe.', 'binaryph-ai-seo')
        );
        ?>
        <?php self::checkbox_row('bps_schedule_enabled', __('Run automation on a schedule', 'binaryph-ai-seo'), __('When on, BinaryPH AI SEO updates missing fields automatically.', 'binaryph-ai-seo')); ?>
        <div class="bps-form-row">
            <label for="bps_optimizer_ai_mode"><?php esc_html_e('How to fill missing fields', 'binaryph-ai-seo'); ?></label>
            <select id="bps_optimizer_ai_mode" name="bps_optimizer_ai_mode">
                <option value="heuristic" <?php selected(get_option('bps_optimizer_ai_mode', 'heuristic'), 'heuristic'); ?>><?php esc_html_e('Without AI: use post titles & content (free, instant)', 'binaryph-ai-seo'); ?></option>
                <option value="ai" <?php selected(get_option('bps_optimizer_ai_mode'), 'ai'); ?>><?php esc_html_e('With AI: higher quality, uses your API key', 'binaryph-ai-seo'); ?></option>
            </select>
            <p class="description"><?php esc_html_e('Applies to both 1-Click Optimize and the daily schedule.', 'binaryph-ai-seo'); ?></p>
        </div>
        <div class="bps-form-row">
            <label for="bps_schedule_frequency"><?php esc_html_e('Frequency', 'binaryph-ai-seo'); ?></label>
            <select id="bps_schedule_frequency" name="bps_schedule_frequency">
                <?php foreach (['hourly' => __('Hourly', 'binaryph-ai-seo'), 'daily' => __('Daily', 'binaryph-ai-seo'), 'weekly' => __('Weekly', 'binaryph-ai-seo')] as $k => $label): ?>
                    <option value="<?php echo esc_attr($k); ?>" <?php selected(get_option('bps_schedule_frequency', 'daily'), $k); ?>><?php echo esc_html($label); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="bps-form-row">
            <label for="bps_schedule_time"><?php esc_html_e('Daily run time', 'binaryph-ai-seo'); ?></label>
            <input type="time" id="bps_schedule_time" name="bps_schedule_time" value="<?php echo esc_attr(get_option('bps_schedule_time', '03:00')); ?>">
            <p class="description"><?php esc_html_e('Used only when frequency is Daily.', 'binaryph-ai-seo'); ?></p>
        </div>
        <?php
        // Defensive read: a stored 0/invalid value would otherwise render an unusable empty/zero
        // input. Coercing here means even a corrupted option still shows a workable default.
        $items_per_run = (int) get_option('bps_max_api_calls_per_run', 10);
        if ($items_per_run < 1 || $items_per_run > 200) $items_per_run = 10;
        $click_cap = (int) get_option('bps_optimizer_click_max', 50);
        if ($click_cap < 1 || $click_cap > 2000) $click_cap = 50;
        ?>
        <div class="bps-form-row">
            <label for="bps_max_api_calls_per_run"><?php esc_html_e('AI calls per scheduled run', 'binaryph-ai-seo'); ?></label>
            <input type="number" id="bps_max_api_calls_per_run" name="bps_max_api_calls_per_run" min="1" max="200" value="<?php echo esc_attr((string) $items_per_run); ?>">
            <p class="description"><?php esc_html_e('The AI-call budget per run. A post missing keyword, snippet, title, and alt uses up to 4 calls, and part of the budget is reserved for the media-library alt sweep and the orphan pass: so with the default 10, one run fully fills roughly 1-2 posts. Catch-up mode below schedules extra runs until the backlog is gone. Without AI, heuristic fills are capped separately at 200 items per run.', 'binaryph-ai-seo'); ?></p>
        </div>
        <?php
        $daily_cap = (int) get_option('bps_daily_ai_call_cap', 50);
        if ($daily_cap < 1 || $daily_cap > 1000) $daily_cap = 50;
        ?>
        <?php self::checkbox_row('bps_catchup_enabled', __('Keep running until caught up', 'binaryph-ai-seo'), __('When a run finishes with work left over, schedule another run ~20 minutes later (same per-run caps) until the backlog is gone: bounded by the daily AI-call limit below. Without this, a site that publishes faster than one run per day can fill will fall behind forever.', 'binaryph-ai-seo')); ?>
        <div class="bps-form-row">
            <label for="bps_daily_ai_call_cap"><?php esc_html_e('Daily AI-call limit (catch-up)', 'binaryph-ai-seo'); ?></label>
            <input type="number" id="bps_daily_ai_call_cap" name="bps_daily_ai_call_cap" min="1" max="1000" value="<?php echo esc_attr((string) $daily_cap); ?>">
            <p class="description"><?php esc_html_e('Hard ceiling on automation AI calls per day across the scheduled run and all catch-up runs. The monthly budget (AI & Search → Advanced) still applies on top.', 'binaryph-ai-seo'); ?></p>
        </div>
        <div class="bps-form-row">
            <label for="bps_optimizer_click_max"><?php esc_html_e('Default cap for 1-Click Optimize', 'binaryph-ai-seo'); ?></label>
            <input type="number" id="bps_optimizer_click_max" name="bps_optimizer_click_max" min="1" max="2000" value="<?php echo esc_attr((string) $click_cap); ?>">
            <p class="description"><?php esc_html_e('Default limit when you click Optimize on the dashboard. You can override per-run in the picker. In AI mode each post can use up to 4 API calls (keyword, snippet, title, alt).', 'binaryph-ai-seo'); ?></p>
        </div>
        
        <h3 style="margin-top:24px"><?php esc_html_e('Features to automate', 'binaryph-ai-seo'); ?></h3>
        <?php
        $features = class_exists('BPS_Optimizer') ? BPS_Optimizer::resolve_features() : [];
        self::checkbox_row_custom('bps_auto_focus_kw', __('Missing keyword', 'binaryph-ai-seo'), '', ($features['focus_kw'] ?? 'heuristic') !== 'off');
        self::checkbox_row_custom('bps_auto_meta_desc', __('Missing snippet', 'binaryph-ai-seo'), '', ($features['meta_desc'] ?? 'heuristic') !== 'off');
        self::checkbox_row_custom('bps_auto_seo_title', __('Missing SEO title', 'binaryph-ai-seo'), '', ($features['seo_title'] ?? 'heuristic') !== 'off');
        self::checkbox_row_custom('bps_auto_image_alt', __('Missing image alt text', 'binaryph-ai-seo'), '', ($features['image_alt'] ?? 'heuristic') !== 'off');
        self::checkbox_row_custom('bps_auto_orphans', __('Orphan pages', 'binaryph-ai-seo'), '', ($features['orphans'] ?? 'off') !== 'off');
        ?>
        <?php
    }

    /**
     * Renders below the Automation form. Shows the live cron state - whether the WP-cron
     * event is registered, when it's next due, and what the last run did. The plugin's
     * cron handler (`bps_cron_handler`) bails when `bps_schedule_enabled !== '1'`, and
     * `BPS_Installer::schedule_cron()` is only called on save / activation, so users on
     * fresh installs who never opened Automation often think the schedule is "set up"
     * when nothing is actually scheduled. This panel makes that state visible.
     */
    private static function automation_status_panel(): void {
        $enabled    = get_option('bps_schedule_enabled', '0') === '1';
        $next_ts    = wp_next_scheduled('binaryph_ai_seo_cron_hook');
        $frequency  = get_option('bps_schedule_frequency', 'daily');
        $last_run   = get_option('bps_last_run', null);
        $cron_off   = defined('DISABLE_WP_CRON') && DISABLE_WP_CRON;
        $cap_per_run = max(1, (int) get_option('bps_max_api_calls_per_run', 10));

        $state_class = 'idle'; $state_label = __('Disabled', 'binaryph-ai-seo');
        if ($enabled && $next_ts) { $state_class = 'ready'; $state_label = __('Scheduled', 'binaryph-ai-seo'); }
        elseif ($enabled && !$next_ts) { $state_class = 'failed'; $state_label = __('Enabled but not scheduled', 'binaryph-ai-seo'); }

        ?>
        <div class="bps-card" style="margin-top:16px">
            <h2><?php esc_html_e('Schedule status', 'binaryph-ai-seo'); ?>
                <span class="bps-pill" data-state="<?php echo esc_attr($state_class); ?>" style="margin-left:8px;font-weight:500"><?php echo esc_html($state_label); ?></span>
            </h2>
            <table class="bps-table" style="margin-top:8px">
                <tbody>
                    <tr>
                        <td style="width:40%"><?php esc_html_e('Schedule enabled', 'binaryph-ai-seo'); ?></td>
                        <td><?php echo $enabled ? esc_html__('Yes', 'binaryph-ai-seo') : esc_html__('No: toggle the checkbox above and Save changes', 'binaryph-ai-seo'); ?></td>
                    </tr>
                    <tr>
                        <td><?php esc_html_e('Next scheduled run', 'binaryph-ai-seo'); ?></td>
                        <td>
                            <?php if ($next_ts): ?>
                                <strong><?php echo esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $next_ts)); ?></strong>
                                <?php if ($next_ts < time()): ?>
                                    <span style="color:var(--bps-warning)">
                                        <?php /* translators: %s: how long the scheduled run is overdue, e.g. "3 hours" */ ?>
                                        <?php echo esc_html(sprintf(__('(overdue by %s: WP-Cron may not be firing on this host)', 'binaryph-ai-seo'), human_time_diff($next_ts, time()))); ?>
                                    </span>
                                <?php else: ?>
                                    <span class="bps-card-meta">
                                        <?php /* translators: %s: human-readable time-until-next-run, e.g. "in 3 hours" */ ?>
                                        <?php echo esc_html(sprintf(__('(in %s)', 'binaryph-ai-seo'), human_time_diff(time(), $next_ts))); ?>
                                    </span>
                                <?php endif; ?>
                            <?php elseif ($enabled): ?>
                                <span style="color:var(--bps-error)"><?php esc_html_e('Not scheduled: click Save changes above to register the cron event.', 'binaryph-ai-seo'); ?></span>
                            <?php else: ?>
                                <span class="bps-card-meta"><?php esc_html_e('Not scheduled', 'binaryph-ai-seo'); ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <td><?php esc_html_e('Frequency', 'binaryph-ai-seo'); ?></td>
                        <td><?php echo esc_html(ucfirst($frequency)); ?></td>
                    </tr>
                    <tr>
                        <td><?php esc_html_e('WP-Cron status', 'binaryph-ai-seo'); ?></td>
                        <td>
                            <?php if ($cron_off): ?>
                                <span style="color:var(--bps-warning)"><?php esc_html_e('DISABLE_WP_CRON is on: set up a real cron job that hits wp-cron.php on your schedule, or scheduled runs will not fire.', 'binaryph-ai-seo'); ?></span>
                            <?php else: ?>
                                <?php esc_html_e('OK: runs on visitor traffic', 'binaryph-ai-seo'); ?>
                                <span class="bps-card-meta"><?php esc_html_e('(low-traffic sites may need a real server cron)', 'binaryph-ai-seo'); ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <td><?php esc_html_e('Last automation run', 'binaryph-ai-seo'); ?></td>
                        <td>
                            <?php if ($last_run): ?>
                                <strong><?php echo esc_html($last_run['time'] ?? ''); ?></strong>
                                <span class="bps-card-meta">
                                    <?php
                                    /* translators: 1: source (cron|manual|optimizer), 2: items processed, 3: AI calls */
                                    echo esc_html(sprintf(__('(%1$s · %2$d processed · %3$d AI calls)', 'binaryph-ai-seo'),
                                        $last_run['context'] ?? 'cron',
                                        (int) ($last_run['processed'] ?? 0),
                                        (int) ($last_run['calls'] ?? 0)
                                    ));
                                    ?>
                                </span>
                                <?php if (($last_run['status'] ?? '') === 'partial'): ?>
                                    <span style="color:var(--bps-warning)"><?php esc_html_e('(interrupted mid-run, host timeout suspected; the next run continues automatically)', 'binaryph-ai-seo'); ?></span>
                                <?php elseif (($last_run['status'] ?? '') === 'running'): ?>
                                    <span class="bps-card-meta"><?php esc_html_e('(in progress)', 'binaryph-ai-seo'); ?></span>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="bps-card-meta"><?php esc_html_e('Never run yet', 'binaryph-ai-seo'); ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                </tbody>
            </table>
            <h3 style="margin-top:16px"><?php esc_html_e('Run automation now', 'binaryph-ai-seo'); ?></h3>
            <p class="bps-card-meta">
                <?php
                /* translators: %d: cap on items processed per run */
                echo esc_html(sprintf(__('Triggers the same automation that runs on your schedule. In AI mode it is limited to %d AI calls per run (a post can use up to 4); heuristic fills are capped separately at 200 items.', 'binaryph-ai-seo'), $cap_per_run));
                ?>
            </p>
            <form method="post" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                <?php wp_nonce_field('bps_run_now', 'bps_run_now_nonce'); ?>
                <button type="submit" name="bps_run_now" value="1" class="bps-btn bps-btn-primary"><?php esc_html_e('Run now', 'binaryph-ai-seo'); ?></button>
                <span class="bps-card-meta"><?php esc_html_e('Verifies the same code path that the cron job uses.', 'binaryph-ai-seo'); ?></span>
            </form>
        </div>
        <?php
    }

    private static function tab_advanced(): void {
        BPS_Admin_UI::help_card(
            'settings_advanced',
            __('For power users', 'binaryph-ai-seo'),
            __('Settings here change how BinaryPH AI SEO interacts with other plugins. Defaults are fine for most sites.', 'binaryph-ai-seo')
        );
        ?>
        <?php self::checkbox_row('bps_show_advanced_settings', __('Show advanced fields everywhere', 'binaryph-ai-seo'), __('Reveals hidden power-user fields across all settings tabs.', 'binaryph-ai-seo')); ?>
        <div class="bps-form-row">
            <label for="bps_coexistence_mode"><?php esc_html_e('How to behave with other SEO plugins', 'binaryph-ai-seo'); ?></label>
            <select id="bps_coexistence_mode" name="bps_coexistence_mode">
                <option value="native"     <?php selected(get_option('bps_coexistence_mode', 'native'), 'native'); ?>><?php esc_html_e('Standalone: own everything', 'binaryph-ai-seo'); ?></option>
                <option value="defer"      <?php selected(get_option('bps_coexistence_mode'), 'defer'); ?>><?php esc_html_e('Defer to Yoast/Rank Math/AIOSEO', 'binaryph-ai-seo'); ?></option>
                <option value="supplement" <?php selected(get_option('bps_coexistence_mode'), 'supplement'); ?>><?php esc_html_e('Fill empty fields on both', 'binaryph-ai-seo'); ?></option>
                <option value="override"   <?php selected(get_option('bps_coexistence_mode'), 'override'); ?>><?php esc_html_e('Override: write everywhere', 'binaryph-ai-seo'); ?></option>
            </select>
        </div>
        <div class="bps-form-row">
            <label for="bps_seo_target"><?php esc_html_e('Force SEO data target', 'binaryph-ai-seo'); ?></label>
            <select id="bps_seo_target" name="bps_seo_target">
                <option value="auto"     <?php selected(get_option('bps_seo_target', 'auto'), 'auto'); ?>>Auto-detect</option>
                <option value="native"   <?php selected(get_option('bps_seo_target'), 'native'); ?>>BinaryPH (Native)</option>
                <option value="yoast"    <?php selected(get_option('bps_seo_target'), 'yoast'); ?>>Yoast</option>
                <option value="rankmath" <?php selected(get_option('bps_seo_target'), 'rankmath'); ?>>Rank Math</option>
                <option value="aioseo"   <?php selected(get_option('bps_seo_target'), 'aioseo'); ?>>All in One SEO</option>
            </select>
        </div>
        <div class="bps-form-row">
            <label for="bps_robots_txt">robots.txt</label>
            <textarea id="bps_robots_txt" name="bps_robots_txt" rows="6"><?php echo esc_textarea(get_option('bps_robots_txt', BPS_Presets::default_robots_txt())); ?></textarea>
            <p class="description"><?php esc_html_e('Use {sitemap} as a placeholder for your sitemap URL.', 'binaryph-ai-seo'); ?></p>
        </div>
        <?php self::checkbox_row('bps_audit_log_enabled', __('Keep an audit log of every change', 'binaryph-ai-seo'), ''); ?>
        <?php
        $audit_max = (int) get_option('bps_audit_max_rows', 5000);
        if ($audit_max < 0 || $audit_max > 1000000) $audit_max = 5000;
        ?>
        <div class="bps-form-row">
            <label for="bps_audit_max_rows"><?php esc_html_e('Audit log retention (entries)', 'binaryph-ai-seo'); ?></label>
            <input type="number" id="bps_audit_max_rows" name="bps_audit_max_rows" min="0" max="1000000" value="<?php echo esc_attr((string) $audit_max); ?>">
            <p class="description"><?php esc_html_e('Oldest entries beyond this count are pruned automatically once a day. 0 = keep everything. You can also clear entries manually on the Audit Log page.', 'binaryph-ai-seo'); ?></p>
        </div>
        <?php self::checkbox_row('bps_404_filter_noise', __('Filter bot-scan noise from the 404 log', 'binaryph-ai-seo'), __('Skips known attacker probes (/.env, /wp-config.bak, /xmlrpc.php, etc.) so the log only contains real broken URLs.', 'binaryph-ai-seo')); ?>
        <?php self::checkbox_row('bps_redirect_404_logging', __('Log 404s for redirect suggestions', 'binaryph-ai-seo'), ''); ?>
        <?php self::checkbox_row('bps_dry_run_mode', __('Dry-run mode (preview only: no real saves)', 'binaryph-ai-seo'), __('Generated values are staged instead of applied. Review them below, then apply or discard.', 'binaryph-ai-seo')); ?>
        <?php
        $staged = function_exists('bps_staged_changes_count') ? bps_staged_changes_count() : 0;
        if ($staged > 0):
        ?>
        <div class="bps-form-row" style="border:1px solid var(--bps-border);border-radius:10px;padding:12px 14px">
            <strong><?php
                /* translators: %d: number of staged dry-run values waiting for review */
                echo esc_html(sprintf(_n('%d staged change from dry-run mode', '%d staged changes from dry-run mode', $staged, 'binaryph-ai-seo'), $staged));
            ?></strong>
            <p class="description" style="margin:4px 0 10px"><?php esc_html_e('Values generated while dry-run was on. Apply writes them to your live SEO fields (logged in the audit log); Discard deletes them.', 'binaryph-ai-seo'); ?></p>
            <button type="submit" class="bps-btn bps-btn-primary" name="bps_staged_action" value="apply"><?php esc_html_e('Apply staged changes', 'binaryph-ai-seo'); ?></button>
            <button type="submit" class="bps-btn bps-btn-danger" name="bps_staged_action" value="discard"><?php esc_html_e('Discard staged changes', 'binaryph-ai-seo'); ?></button>
        </div>
        <?php endif; ?>
        <?php self::checkbox_row('bps_locale_aware_prompts', __('Generate in site language', 'binaryph-ai-seo'), ''); ?>
        <?php
    }

    /**
     * Renders a checkbox row. The default arg MUST match the runtime default for the
     * same option, otherwise a fresh-install user (whose option row hasn't been seeded
     * yet) sees the box unchecked and a Save click writes '0' over a feature that's
     * actually on at runtime. `BPS_Presets::checkbox_default()` is the source of truth.
     * @param string $desc
     * @param string $key
     * @param string $label
     */
    private static function checkbox_row($key, $label, $desc): void {
        $default = BPS_Presets::checkbox_default($key);
        ?>
        <div class="bps-form-row">
            <label><input type="checkbox" id="<?php echo esc_attr($key); ?>" name="<?php echo esc_attr($key); ?>" value="1" <?php checked(get_option($key, $default), '1'); ?>> <?php echo esc_html($label); ?></label>
            <?php if ($desc): ?><p class="description"><?php echo esc_html($desc); ?></p><?php endif; ?>
        </div>
        <?php
    }

    /**
     * @param bool $checked
     * @param string $desc
     * @param string $key
     * @param string $label
     */
    private static function checkbox_row_custom($key, $label, $desc, $checked): void {
        ?>
        <div class="bps-form-row">
            <label><input type="checkbox" name="<?php echo esc_attr($key); ?>" value="1" <?php checked($checked, true); ?>> <?php echo esc_html($label); ?></label>
            <?php if ($desc): ?><p class="description"><?php echo esc_html($desc); ?></p><?php endif; ?>
        </div>
        <?php
    }

    /* -------- New tabs -------- */

    private static function tab_schema(): void {
        BPS_Admin_UI::help_card(
            'settings_schema',
            __('Schema markup', 'binaryph-ai-seo'),
            __('Toggle which structured-data types BinaryPH emits. Each type only renders when its data is filled on a post (or auto-detected for WooCommerce products).', 'binaryph-ai-seo')
        );

        $types = [
            'faq'        => ['❓', __('FAQ',         'binaryph-ai-seo'), __('Question & answer pairs. Google retired FAQ rich results in 2026, but AI assistants (ChatGPT, Perplexity, Copilot) still read them. Only emitted when the questions are visible on the page.', 'binaryph-ai-seo')],
            'howto'      => ['📋', __('HowTo',       'binaryph-ai-seo'), __('Step-by-step instructions. No longer shown as a Google rich result; still read by Bing and AI assistants. Only emitted when the steps appear in the post.', 'binaryph-ai-seo')],
            'product'    => ['🛒', __('Product',     'binaryph-ai-seo'), __('Auto-detected on WooCommerce products. Manual fields supported on any post type.', 'binaryph-ai-seo')],
            'recipe'     => ['🍽️', __('Recipe',      'binaryph-ai-seo'), __('Ingredients, prep time, instructions. Fill the recipe fields on a post.', 'binaryph-ai-seo')],
            'event'      => ['📅', __('Event',       'binaryph-ai-seo'), __('Live or virtual events with date, location, and offers.', 'binaryph-ai-seo')],
            'course'     => ['🎓', __('Course',      'binaryph-ai-seo'), __('Educational courses with provider and description. Google dropped the Course Info rich result in 2025.', 'binaryph-ai-seo')],
            'jobposting' => ['💼', __('Job Posting', 'binaryph-ai-seo'), __('Job openings with title, description, salary, and location.', 'binaryph-ai-seo')],
        ];

        echo '<h3 style="margin-top:8px">' . esc_html__('Per-post schema types', 'binaryph-ai-seo') . '</h3>';
        echo '<div class="bps-feature-grid">';
        foreach ($types as $key => $info) {
            BPS_Admin_UI::feature_card(
                $info[0],
                $info[1] . ' ' . __('schema', 'binaryph-ai-seo'),
                $info[2],
                'bps_schema_' . $key . '_enabled',
                get_option('bps_schema_' . $key . '_enabled', BPS_Presets::checkbox_default('bps_schema_' . $key . '_enabled')) === '1'
            );
        }
        echo '</div>';

        // ---- Locations editor (structured) ----
        $stored_json = get_option('bps_schema_localbusiness_locations', '');
        $locations = $stored_json ? json_decode($stored_json, true) : [];
        if (!is_array($locations)) $locations = [];

        ?>
        <h3 style="margin-top:32px"><?php esc_html_e('LocalBusiness: locations', 'binaryph-ai-seo'); ?></h3>
        <p class="description" style="margin-bottom:12px"><?php esc_html_e('Add one row per physical location. Output as LocalBusiness schema on your homepage.', 'binaryph-ai-seo'); ?></p>

        <div class="bps-repeater" id="bps-locations-list">
            <?php
            if (empty($locations)) {
                self::render_location_row([], 0, true);
            } else {
                foreach ($locations as $i => $loc) self::render_location_row($loc, $i, false);
            }
            ?>
        </div>
        <button type="button" class="bps-btn bps-repeater-add" id="bps-locations-add" style="margin-top:12px"><?php esc_html_e('+ Add location', 'binaryph-ai-seo'); ?></button>

        <!-- The structured rows are serialised into this hidden field on submit. -->
        <input type="hidden" name="bps_schema_localbusiness_locations" id="bps_schema_localbusiness_locations" value="<?php echo esc_attr($stored_json); ?>">

        <h3 style="margin-top:32px"><?php esc_html_e('FAQ display', 'binaryph-ai-seo'); ?></h3>
        <div class="bps-form-row">
            <?php BPS_Admin_UI::switch_input(
                'bps_faq_display',
                get_option('bps_faq_display', '0') === '1',
                __('Show the FAQ from the SEO box at the end of each post', 'binaryph-ai-seo'),
                __('Question headings with the answer right below: the answer-first format AI Overviews and assistants quote. Or place [bps_faq] where you want it. FAQ schema is only output when the FAQ is visible.', 'binaryph-ai-seo')
            ); ?>
        </div>

        <h3 style="margin-top:24px"><?php esc_html_e('Orphan auto-link', 'binaryph-ai-seo'); ?></h3>
        <p class="bps-card-meta" style="margin-top:0">
            <?php esc_html_e('Turns the "Orphan pages" feature on the Optimize button into a real fix. When the optimizer finds a relevant source post for an orphan, it appends a small "Related:" link block at the bottom of that source post. Search engines see the link, the orphan is no longer an orphan. Your post content in the database is never modified: toggle off and the block disappears.', 'binaryph-ai-seo'); ?>
        </p>
        <div class="bps-form-row">
            <?php BPS_Admin_UI::switch_input(
                'bps_orphan_autolink_enabled',
                get_option('bps_orphan_autolink_enabled', '0') === '1',
                __('Auto-fix orphans by rendering "Related:" links', 'binaryph-ai-seo'),
                __('Off by default. Turn on, then run Optimize → Orphan pages to populate the links.', 'binaryph-ai-seo')
            ); ?>
        </div>
        <div class="bps-form-row">
            <label for="bps_orphan_autolink_count"><?php esc_html_e('Source posts per orphan', 'binaryph-ai-seo'); ?></label>
            <select id="bps_orphan_autolink_count" name="bps_orphan_autolink_count">
                <?php $count_opt = (int) get_option('bps_orphan_autolink_count', 1); ?>
                <option value="1" <?php selected($count_opt, 1); ?>><?php esc_html_e('1 (recommended: single contextual link per orphan)', 'binaryph-ai-seo'); ?></option>
                <option value="3" <?php selected($count_opt, 3); ?>><?php esc_html_e('3 (more robust; some orphans get linked from 3 source posts)', 'binaryph-ai-seo'); ?></option>
            </select>
            <p class="description"><?php esc_html_e('Each source post is capped at 5 outbound auto-links to keep the block compact.', 'binaryph-ai-seo'); ?></p>
        </div>
        <?php
    }

    /**
     * @param bool $hidden_remove
     * @param int|(int|string) $i
     * @param mixed $loc
     */
    private static function render_location_row($loc, $i, $hidden_remove = false): void {
        $types = ['LocalBusiness','Restaurant','Store','Hotel','MedicalBusiness','AutomotiveBusiness','HealthAndBeautyBusiness','HomeAndConstructionBusiness','LegalService','Plumber','RealEstateAgent','TravelAgency'];
        $name    = $loc['name'] ?? '';
        $type    = $loc['type'] ?? 'LocalBusiness';
        $url     = $loc['url'] ?? '';
        $phone   = $loc['phone'] ?? '';
        $price   = $loc['priceRange'] ?? '';
        $image   = $loc['image'] ?? '';
        $addr    = $loc['address'] ?? [];
        $geo     = $loc['geo'] ?? [];
        ?>
        <div class="bps-repeater-row" data-location-row>
            <button type="button" class="bps-repeater-remove" aria-label="<?php esc_attr_e('Remove location', 'binaryph-ai-seo'); ?>"<?php echo $hidden_remove ? ' style="display:none"' : ''; ?>>×</button>
            <div class="bps-grid-fields">
                <label><?php esc_html_e('Name', 'binaryph-ai-seo'); ?>
                    <input type="text" data-loc-field="name" value="<?php echo esc_attr($name); ?>"></label>
                <label><?php esc_html_e('Type', 'binaryph-ai-seo'); ?>
                    <select data-loc-field="type">
                        <?php foreach ($types as $t): ?><option value="<?php echo esc_attr($t); ?>" <?php selected($type, $t); ?>><?php echo esc_html($t); ?></option><?php endforeach; ?>
                    </select></label>
                <label><?php esc_html_e('URL', 'binaryph-ai-seo'); ?>
                    <input type="url" data-loc-field="url" value="<?php echo esc_attr($url); ?>" placeholder="https://..."></label>
                <label><?php esc_html_e('Phone', 'binaryph-ai-seo'); ?>
                    <input type="text" data-loc-field="phone" value="<?php echo esc_attr($phone); ?>"></label>
                <label><?php esc_html_e('Price range', 'binaryph-ai-seo'); ?>
                    <input type="text" data-loc-field="priceRange" value="<?php echo esc_attr($price); ?>" placeholder="$$"></label>
                <label><?php esc_html_e('Image URL', 'binaryph-ai-seo'); ?>
                    <input type="url" data-loc-field="image" value="<?php echo esc_attr($image); ?>"></label>
                <label><?php esc_html_e('Street address', 'binaryph-ai-seo'); ?>
                    <input type="text" data-addr-field="streetAddress" value="<?php echo esc_attr($addr['streetAddress'] ?? ''); ?>"></label>
                <label><?php esc_html_e('City', 'binaryph-ai-seo'); ?>
                    <input type="text" data-addr-field="city" value="<?php echo esc_attr($addr['city'] ?? ''); ?>"></label>
                <label><?php esc_html_e('Region / State', 'binaryph-ai-seo'); ?>
                    <input type="text" data-addr-field="region" value="<?php echo esc_attr($addr['region'] ?? ''); ?>"></label>
                <label><?php esc_html_e('Postal code', 'binaryph-ai-seo'); ?>
                    <input type="text" data-addr-field="postalCode" value="<?php echo esc_attr($addr['postalCode'] ?? ''); ?>"></label>
                <label><?php esc_html_e('Country', 'binaryph-ai-seo'); ?>
                    <input type="text" data-addr-field="country" value="<?php echo esc_attr($addr['country'] ?? ''); ?>" placeholder="US"></label>
                <label><?php esc_html_e('Latitude / Longitude', 'binaryph-ai-seo'); ?>
                    <span style="display:flex;gap:6px">
                        <input type="text" data-geo-field="lat" value="<?php echo esc_attr($geo['lat'] ?? ''); ?>" placeholder="lat" style="flex:1">
                        <input type="text" data-geo-field="lng" value="<?php echo esc_attr($geo['lng'] ?? ''); ?>" placeholder="lng" style="flex:1">
                    </span></label>
            </div>
        </div>
        <?php
    }

    private static function tab_ai_visibility(): void {
        BPS_Admin_UI::help_card(
            'settings_ai_visibility',
            __('Get found (and quoted) by AI assistants', 'binaryph-ai-seo'),
            __('ChatGPT, Claude, Perplexity, Copilot and Google AI Overviews answer questions by reading and citing web pages. These settings make your content easy for them to find, read and attribute: or keep it out of AI model training if you prefer.', 'binaryph-ai-seo')
        );
        $policy = BPS_Robots::policy();
        ?>
        <h3 style="margin-top:8px"><?php esc_html_e('AI crawlers', 'binaryph-ai-seo'); ?></h3>
        <div class="bps-form-row">
            <label for="bps_ai_crawler_policy"><?php esc_html_e('Which AI bots may read your site?', 'binaryph-ai-seo'); ?></label>
            <select id="bps_ai_crawler_policy" name="bps_ai_crawler_policy">
                <option value="allow" <?php selected($policy, 'allow'); ?>><?php esc_html_e('All AI bots (best visibility)', 'binaryph-ai-seo'); ?></option>
                <option value="no_training" <?php selected($policy, 'no_training'); ?>><?php esc_html_e('AI search & assistants only: block model training', 'binaryph-ai-seo'); ?></option>
                <option value="block_all" <?php selected($policy, 'block_all'); ?>><?php esc_html_e('Block all AI bots', 'binaryph-ai-seo'); ?></option>
            </select>
            <p class="description"><?php
                /* translators: %s: comma-separated list of crawler names */
                printf(esc_html__('Training bots: %s.', 'binaryph-ai-seo'), esc_html(implode(', ', BPS_Robots::AI_BOTS['training'])));
                echo ' ';
                /* translators: %s: comma-separated list of crawler names */
                printf(esc_html__('AI search bots: %s.', 'binaryph-ai-seo'), esc_html(implode(', ', array_merge(BPS_Robots::AI_BOTS['search'], BPS_Robots::AI_BOTS['user']))));
                echo ' ';
                esc_html_e('Blocking AI search bots removes you from ChatGPT/Claude/Perplexity answers. Google Search and Bing are never affected. Written to robots.txt along with a Content-Signal line.', 'binaryph-ai-seo');
            ?></p>
            <p class="description"><a href="<?php echo esc_url(home_url('/robots.txt')); ?>" target="_blank" rel="noopener"><?php esc_html_e('View robots.txt', 'binaryph-ai-seo'); ?></a></p>
        </div>

        <h3 style="margin-top:24px"><?php esc_html_e('IndexNow: instant indexing', 'binaryph-ai-seo'); ?></h3>
        <div class="bps-form-row">
            <?php BPS_Admin_UI::switch_input(
                'bps_indexnow_enabled',
                BPS_IndexNow::enabled(),
                __('Notify search engines the moment you publish, update or delete', 'binaryph-ai-seo'),
                __('Sends changed URLs to IndexNow (Bing, Yandex, Seznam, Naver, Yep). Bing powers ChatGPT search and Copilot, so new posts can show up there within hours. Google does not use IndexNow: it reads your sitemap.', 'binaryph-ai-seo')
            ); ?>
        </div>
        <?php if (BPS_IndexNow::enabled()):
            $last = get_option('bps_indexnow_last', []);
            ?>
            <p class="description">
                <?php esc_html_e('Key file:', 'binaryph-ai-seo'); ?> <a href="<?php echo esc_url(BPS_IndexNow::key_url()); ?>" target="_blank" rel="noopener"><?php echo esc_html(BPS_IndexNow::key_url()); ?></a><br>
                <?php if (!BPS_IndexNow::can_submit()): ?>
                    <strong><?php esc_html_e('Paused: this site is not public or not a production environment, so nothing is sent.', 'binaryph-ai-seo'); ?></strong>
                <?php elseif (!empty($last['time'])): ?>
                    <?php
                    /* translators: 1: human time difference, 2: number of URLs, 3: result description */
                    printf(esc_html__('Last submission %1$s ago: %2$d URL(s): %3$s', 'binaryph-ai-seo'), esc_html(human_time_diff((int) $last['time'])), (int) $last['count'], esc_html(BPS_IndexNow::describe_code((int) $last['code']) . (!empty($last['error']) ? ' ' . $last['error'] : '')));
                    ?>
                <?php else: ?>
                    <?php esc_html_e('No submissions yet: they start with your next publish or update.', 'binaryph-ai-seo'); ?>
                <?php endif; ?>
            </p>
            <p><button type="submit" name="bps_indexnow_submit_all" value="1" class="bps-btn"><?php esc_html_e('Submit my latest URLs now', 'binaryph-ai-seo'); ?></button></p>
        <?php endif; ?>

        <h3 style="margin-top:24px"><?php esc_html_e('Markdown for AI agents', 'binaryph-ai-seo'); ?></h3>
        <div class="bps-form-row">
            <?php BPS_Admin_UI::switch_input(
                'bps_markdown_enabled',
                BPS_Markdown::enabled(),
                __('Serve a clean Markdown copy of every post and page', 'binaryph-ai-seo'),
                __('Add .md to any post URL (e.g. /my-post.md) to get the text without theme clutter: cheaper and more accurate for AI agents to read. Marked noindex with a canonical link to the real page, so it never competes in search.', 'binaryph-ai-seo')
            ); ?>
        </div>

        <h3 style="margin-top:24px"><?php esc_html_e('llms.txt (AI site map)', 'binaryph-ai-seo'); ?></h3>
        <div class="bps-form-row">
            <?php BPS_Admin_UI::switch_input(
                'bps_llms_txt_enabled',
                get_option('bps_llms_txt_enabled', '1') === '1',
                __('Serve /llms.txt for AI crawlers', 'binaryph-ai-seo'),
                __('A Markdown guide to your site at /llms.txt (llmstxt.org) listing your key pages, posts and topics with short descriptions. Noindexed and password-protected content is left out. Google Search ignores this file and it does not affect rankings; some AI agents and coding tools read it. Harmless either way.', 'binaryph-ai-seo')
            ); ?>
            <?php echo wp_kses_post(BPS_LLMS_Txt::static_file_notice()); ?>
        </div>
        <div class="bps-form-row">
            <label for="bps_llms_txt_intro"><?php esc_html_e('Intro paragraph', 'binaryph-ai-seo'); ?></label>
            <textarea id="bps_llms_txt_intro" name="bps_llms_txt_intro" rows="3"><?php echo esc_textarea(get_option('bps_llms_txt_intro', '')); ?></textarea>
            <p class="description"><?php esc_html_e('One or two sentences on who you are and what the site covers. Leave blank to use your tagline.', 'binaryph-ai-seo'); ?>
                <?php if (get_option('bps_llms_txt_enabled', '1') === '1'): ?>
                    <a href="<?php echo esc_url(home_url('/llms.txt')); ?>" target="_blank" rel="noopener"><?php esc_html_e('View llms.txt', 'binaryph-ai-seo'); ?></a>
                <?php endif; ?>
            </p>
        </div>
        <p class="description"><?php esc_html_e('Also help AI answers: fill in author job titles and social profiles under Users → Profile, add your social profiles on the General tab, and keep the "last updated" date fresh by revising important posts.', 'binaryph-ai-seo'); ?></p>
        <?php
    }

    /** One IndexNow request with the homepage and the most recently modified public URLs. */
    private static function indexnow_submit_all(): void {
        if (!BPS_IndexNow::can_submit()) return;
        $types = class_exists('BPS_Sitemap') ? BPS_Sitemap::types() : ['post', 'page'];
        $ids = get_posts([
            'post_type'      => $types,
            'post_status'    => 'publish',
            'has_password'   => false,
            'posts_per_page' => 500,
            'orderby'        => 'modified',
            'order'          => 'DESC',
            'fields'         => 'ids',
        ]);
        $urls = array_merge([home_url('/')], array_map('get_permalink', $ids));
        BPS_IndexNow::submit(array_values(array_filter($urls)));
    }

    private static function tab_tracking(): void {
        BPS_Admin_UI::help_card(
            'settings_tracking',
            __('Verifications & tracking', 'binaryph-ai-seo'),
            __('Drop in your verification codes and Google Analytics ID. These insert the right meta tags / scripts on the front end. Tracking data goes directly from visitors to Google / Bing / etc: BinaryPH never sees it.', 'binaryph-ai-seo')
        );

        $verifies = [
            'google'    => ['G',  'Google',          'https://search.google.com/search-console'],
            'bing'      => ['B',  'Bing',            'https://www.bing.com/webmasters'],
            'yandex'    => ['Я',  'Yandex',          'https://webmaster.yandex.com'],
            'pinterest' => ['P',  'Pinterest',       'https://www.pinterest.com/settings/claim/'],
            'baidu'     => ['百', 'Baidu',           'https://ziyuan.baidu.com'],
            'norton'    => ['N',  'Norton',          'https://safeweb.norton.com'],
            'alexa'     => ['A',  'Alexa',           'https://www.alexa.com'],
        ];
        ?>
        <h3 style="margin-top:8px"><?php esc_html_e('Search engine verification', 'binaryph-ai-seo'); ?></h3>
        <p class="description" style="margin-bottom:12px"><?php esc_html_e('Paste either the verification code OR the full <meta> tag: we strip the wrapper automatically.', 'binaryph-ai-seo'); ?></p>

        <?php foreach ($verifies as $key => $info):
            $val   = get_option('bps_verify_' . $key, '');
            $saved = !empty(trim($val));
            ?>
            <div class="bps-verify-row">
                <span class="bps-verify-logo" aria-hidden="true"><?php echo esc_html($info[0]); ?></span>
                <span class="bps-verify-meta">
                    <span class="bps-verify-name">
                        <?php if ($saved): ?><span class="bps-saved-dot" title="<?php esc_attr_e('Saved', 'binaryph-ai-seo'); ?>"></span><?php endif; ?>
                        <?php echo esc_html($info[1]); ?>
                    </span><br>
                    <a class="bps-verify-link" href="<?php echo esc_url($info[2]); ?>" target="_blank" rel="noopener"><?php esc_html_e('Get code →', 'binaryph-ai-seo'); ?></a>
                </span>
                <input type="text" id="bps_verify_<?php echo esc_attr($key); ?>" name="bps_verify_<?php echo esc_attr($key); ?>" value="<?php echo esc_attr($val); ?>" placeholder="<?php esc_attr_e('Verification code or full <meta> tag', 'binaryph-ai-seo'); ?>" data-bps-verify-input>
            </div>
        <?php endforeach; ?>

        <h3 style="margin-top:32px"><?php esc_html_e('Google Analytics 4', 'binaryph-ai-seo'); ?></h3>
        <div class="bps-form-row" style="max-width:340px">
            <label for="bps_ga4_id"><?php esc_html_e('Measurement ID', 'binaryph-ai-seo'); ?></label>
            <input type="text" id="bps_ga4_id" name="bps_ga4_id" value="<?php echo esc_attr(get_option('bps_ga4_id', '')); ?>" placeholder="G-XXXXXXXXXX">
            <p class="description"><?php esc_html_e('Loads gtag.js and a GA4 config script on every page. Leave blank to disable.', 'binaryph-ai-seo'); ?></p>
        </div>
        <div class="bps-form-row">
            <?php BPS_Admin_UI::switch_input('bps_ga4_exclude_admins', get_option('bps_ga4_exclude_admins', '1') === '1', __('Exclude logged-in administrators', 'binaryph-ai-seo'), __('Your own page-views are not counted in GA reports.', 'binaryph-ai-seo')); ?>
        </div>
        <div class="bps-form-row">
            <?php BPS_Admin_UI::switch_input('bps_ga4_anon_ip', get_option('bps_ga4_anon_ip', '1') === '1', __('Anonymize IP addresses', 'binaryph-ai-seo'), __('Recommended for GDPR compliance.', 'binaryph-ai-seo')); ?>
        </div>
        <?php
    }

    private static function tab_links(): void {
        BPS_Admin_UI::help_card(
            'settings_links',
            __('Links, titles, archives', 'binaryph-ai-seo'),
            __('Small but powerful tweaks: nofollow external links, smart title casing, strip category base, and noindex thin archive pages.', 'binaryph-ai-seo')
        );

        $features = [
            ['🔗', __('Nofollow external links', 'binaryph-ai-seo'), __('Add rel="nofollow" to outbound links so they don\'t pass PageRank.', 'binaryph-ai-seo'), 'bps_external_nofollow', '0'],
            ['↗️', __('Open external links in new tab', 'binaryph-ai-seo'), __('Adds target="_blank" and noreferrer to external links.', 'binaryph-ai-seo'), 'bps_external_newtab', '0'],
            ['Aa', __('Smart-capitalize titles', 'binaryph-ai-seo'), __('Title-case post titles automatically (skips small words like "the", "and", "of").', 'binaryph-ai-seo'), 'bps_capitalize_titles', '0'],
            ['📁', __('Strip /category/ base', 'binaryph-ai-seo'), __('Turns /category/news/ into /news/. Add 301 redirects for old URLs.', 'binaryph-ai-seo'), 'bps_strip_category_base', '0'],
            ['📎', __('Redirect attachments to parent', 'binaryph-ai-seo'), __('301 redirect from thin attachment pages to the post they belong to.', 'binaryph-ai-seo'), 'bps_redirect_attachments', '0'],
        ];

        echo '<h3 style="margin-top:8px">' . esc_html__('Links & titles', 'binaryph-ai-seo') . '</h3>';
        echo '<div class="bps-feature-grid">';
        foreach ($features as $f) {
            BPS_Admin_UI::feature_card($f[0], $f[1], $f[2], $f[3], get_option($f[3], $f[4]) === '1');
        }
        echo '</div>';

        $archives = [
            ['👤', __('Noindex author archives', 'binaryph-ai-seo'),     __('Hide /author/joe/ pages from search engines.', 'binaryph-ai-seo'), 'bps_noindex_author', '0'],
            ['🗓️', __('Noindex date archives', 'binaryph-ai-seo'),       __('Hide /2024/01/ and similar pages from search engines.', 'binaryph-ai-seo'), 'bps_noindex_date', '1'],
            ['🔎', __('Noindex search result pages', 'binaryph-ai-seo'), __('Hide /?s=foo internal search results from Google.', 'binaryph-ai-seo'), 'bps_noindex_search', '1'],
            ['📄', __('Noindex paginated archives', 'binaryph-ai-seo'),  __('Hide /page/2/, /page/3/, etc. from search engines.', 'binaryph-ai-seo'), 'bps_noindex_paged', '0'],
        ];
        echo '<h3 style="margin-top:32px">' . esc_html__('Archive pages', 'binaryph-ai-seo') . '</h3>';
        echo '<div class="bps-feature-grid">';
        foreach ($archives as $f) {
            BPS_Admin_UI::feature_card($f[0], $f[1], $f[2], $f[3], get_option($f[3], $f[4]) === '1');
        }
        echo '</div>';

        $taxes = self::archive_taxonomies();
        if ($taxes) {
            $hidden = BPS_Native_Output::noindex_taxonomies();
            echo '<h3 style="margin-top:32px">' . esc_html__('Category, tag and other term pages', 'binaryph-ai-seo') . '</h3>';
            echo '<p class="description" style="max-width:720px">' . esc_html__('Tick a group to hide all of its pages from search engines and leave them out of the sitemap. Useful for tags when most tag pages list only one or two posts. To hide a single term instead, use the SEO box on that term\'s edit screen.', 'binaryph-ai-seo') . '</p>';
            echo '<div class="bps-feature-grid" id="bps_noindex_taxonomies">';
            foreach ($taxes as $tax) {
                $obj = get_taxonomy($tax);
                if (!$obj) continue;
                BPS_Admin_UI::feature_card(
                    '🏷️',
                    /* translators: %s: taxonomy name, for example "Tags" or "Product categories". */
                    sprintf(__('Noindex %s', 'binaryph-ai-seo'), $obj->labels->name),
                    /* translators: %s: taxonomy name, for example "Tags" or "Product categories". */
                    sprintf(__('Hide every page under "%s" from search engines and the sitemap.', 'binaryph-ai-seo'), $obj->labels->name),
                    'bps_noindex_taxonomies[' . $tax . ']',
                    in_array($tax, $hidden, true)
                );
            }
            echo '</div>';
        }
    }

    /**
     * Public taxonomies with their own archive pages, the ones a site can keep out of search.
     *
     * @return list<string>
     */
    private static function archive_taxonomies(): array {
        return array_values(array_diff(get_taxonomies(['public' => true, 'rewrite' => true], 'names'), ['post_format']));
    }
}
