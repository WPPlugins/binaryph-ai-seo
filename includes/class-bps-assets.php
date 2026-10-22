<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Assets {
    public static function init(): void {
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_admin']);
        add_filter('admin_body_class', [__CLASS__, 'body_class']);
    }

    /** @var array<string, string>|null */
    private static ?array $manifest = null;

    /**
     * The file that ships for a source asset path. The release build (tools/build.php) puts
     * a content hash in every CSS/JS file name and writes includes/asset-manifest.php, so a
     * changed file always has a new URL and no cache can serve a stale copy. A development
     * checkout has no manifest and serves the source names.
     */
    public static function file(string $rel): string {
        if (self::$manifest === null) {
            $m = BINARYPH_AI_SEO_PATH . 'includes/asset-manifest.php';
            $loaded = is_file($m) ? include $m : [];
            self::$manifest = is_array($loaded) ? $loaded : [];
        }
        return self::$manifest[$rel] ?? $rel;
    }

    public static function url(string $rel): string {
        return BINARYPH_AI_SEO_URL . self::file($rel);
    }

    public static function exists(string $rel): bool {
        return file_exists(BINARYPH_AI_SEO_PATH . self::file($rel));
    }

    /**
     * Version argument for wp_enqueue_*: null (no query string) when the file name already
     * carries its content hash, else the file's mtime for development checkouts.
     *
     * @param string $file
     * @return int|string|null
     */
    public static function v($file) {
        $rel = ltrim($file, '/');
        if (self::file($rel) !== $rel) return null;
        $path = BINARYPH_AI_SEO_PATH . $rel;
        return file_exists($path) ? (int) filemtime($path) : BINARYPH_AI_SEO_VERSION;
    }

    /**
     * @param string $hook
     */
    public static function enqueue_admin($hook): void {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $on_plugin_page = $screen && (strpos($screen->id, 'binaryph-seo') !== false || strpos($screen->id, 'binaryph-ai-seo') !== false);
        $on_post_edit  = in_array($hook, ['post.php', 'post-new.php'], true);

        if (!$on_plugin_page && !$on_post_edit) return;

        wp_enqueue_style('bps-tokens', self::url('assets/css/tokens.css'), [], self::v('assets/css/tokens.css'));
        wp_enqueue_style('bps-core', self::url('assets/css/core.css'), ['bps-tokens'], self::v('assets/css/core.css'));

        wp_enqueue_script('bps-core', self::url('assets/js/core.js'), ['wp-api-fetch'], self::v('assets/js/core.js'), true);
        wp_localize_script('bps-core', 'bpsCore', [
            'rest_url'  => esc_url_raw(rest_url('bps/v1/')),
            'nonce'     => wp_create_nonce('wp_rest'),
            'ajax_url'  => admin_url('admin-ajax.php'),
            'ajax_nonce'=> wp_create_nonce('binaryph_ai_seo_nonce'),
            'admin_url' => admin_url(),
            'plugin_url'=> BINARYPH_AI_SEO_URL,
            'has_provider' => function_exists('bps_has_any_provider_configured') ? bps_has_any_provider_configured() : false,
            'click_max'    => max(1, (int) get_option('bps_optimizer_click_max', 50)),
            'sched_max'    => max(1, (int) get_option('bps_max_api_calls_per_run', 10)),
            'opt_mode'     => get_option('bps_optimizer_ai_mode', 'heuristic'),
            'opt_features' => class_exists('BPS_Optimizer') ? BPS_Optimizer::resolve_features() : [
                'focus_kw' => 'heuristic', 'meta_desc' => 'heuristic', 'seo_title' => 'heuristic',
                'image_alt' => 'heuristic', 'orphans' => 'off',
            ],
            'autolink'     => [
                'enabled' => get_option('bps_orphan_autolink_enabled', '0') === '1',
                'count'   => ((int) get_option('bps_orphan_autolink_count', 1) === 3) ? 3 : 1,
            ],
            'next_cron'    => wp_next_scheduled('binaryph_ai_seo_cron_hook') ?: 0,
            'schedule_time'=> get_option('bps_schedule_time', '03:00'),
            'providers_url'=> admin_url('admin.php?page=binaryph-seo-settings&tab=ai-search'),
            'i18n'      => [
                'generic_error' => __('Something went wrong. Please try again.', 'binaryph-ai-seo'),
                'saved'         => __('Saved', 'binaryph-ai-seo'),
                'generating'    => __('Generating…', 'binaryph-ai-seo'),
                'retry'         => __('Retry', 'binaryph-ai-seo'),
                'pause'         => __('Pause', 'binaryph-ai-seo'),
                'resume'        => __('Resume', 'binaryph-ai-seo'),
                'cancel'        => __('Cancel', 'binaryph-ai-seo'),
                'add_api_key' => __('Add an API key', 'binaryph-ai-seo'),
                'add_localbusiness_locations' => __('Add LocalBusiness locations', 'binaryph-ai-seo'),
                'add_tracking_codes' => __('Add Search Console / Bing / GA4 codes', 'binaryph-ai-seo'),
                'ai_off_kept_skips' => __('AI switched off: features you set to Skip stay skipped.', 'binaryph-ai-seo'),
                'all_caught_up_body' => __('No matching content found. Try a different filter.', 'binaryph-ai-seo'),
                'all_caught_up_title' => __('You are all caught up', 'binaryph-ai-seo'),
                'all_set' => __('You\'re all set 🎉', 'binaryph-ai-seo'),
                'already_running' => __('✓ Already running on best defaults:', 'binaryph-ai-seo'),
                'applied_defaults' => __('We applied the best defaults for your site.', 'binaryph-ai-seo'),
                'apply' => __('Apply', 'binaryph-ai-seo'),
                'auto_daily_ai' => __('Daily automation (using your AI key)', 'binaryph-ai-seo'),
                'auto_daily_heuristic' => __('Daily automation (heuristic mode now: add a key to upgrade to AI)', 'binaryph-ai-seo'),
                'auto_llms' => __('<code>/llms.txt</code> for AI crawlers · attachment redirects · noindex on date/search archives', 'binaryph-ai-seo'),
                'auto_schema' => __('Article, Breadcrumb, Organization, FAQ, HowTo, Product, Recipe, Event, Course &amp; Job Posting schema', 'binaryph-ai-seo'),
                'auto_sitemap' => __('XML sitemap, robots.txt, OpenGraph &amp; Twitter cards', 'binaryph-ai-seo'),
                'autolink_off' => __('Auto-link off.', 'binaryph-ai-seo'),
                'autolink_on' => __('Auto-link on: the daily automation will wire orphan pages up.', 'binaryph-ai-seo'),
                'basics_covered' => __('Your content already has the basics covered.', 'binaryph-ai-seo'),
                'bulk_already_running' => __('A bulk action is already running', 'binaryph-ai-seo'),
                'bulk_failed_suffix' => __(' (%n% failed)', 'binaryph-ai-seo'),
                /* translators: %done%: number of rows completed before stopping; %total%: total rows selected. Keep both tokens as-is. */
                'bulk_stopped' => __('Stopped: %done% / %total% done', 'binaryph-ai-seo'),
                'cancelled' => __('Cancelled', 'binaryph-ai-seo'),
                'close' => __('Close', 'binaryph-ai-seo'),
                'could_not_resume' => __('Could not resume', 'binaryph-ai-seo'),
                'could_not_save_ai' => __('Could not save AI mode.', 'binaryph-ai-seo'),
                'defaults_restored' => __('Defaults restored', 'binaryph-ai-seo'),
                /* translators: %1: the new SEO score (0-100); %2: signed score change, e.g. "+4" */
                'done_score' => __('Done! Your SEO score is now %1 (%2).', 'binaryph-ai-seo'),
                'failed' => __('Failed', 'binaryph-ai-seo'),
                'find_orphan_pages' => __('Find orphan pages', 'binaryph-ai-seo'),
                /* translators: %s: number of items the optimizer can improve */
                'found_items' => __('We found <strong>%s</strong> items we can improve.', 'binaryph-ai-seo'),
                'fr_confirm_body' => __('This will modify your database. Run a dry-run first if you have not. Continue?', 'binaryph-ai-seo'),
                'fr_confirm_ok' => __('Apply changes', 'binaryph-ai-seo'),
                'fr_confirm_title' => __('Apply find & replace?', 'binaryph-ai-seo'),
                'generate' => __('Generate', 'binaryph-ai-seo'),
                'generated' => __('Generated', 'binaryph-ai-seo'),
                'go_to_dashboard' => __('Go to dashboard', 'binaryph-ai-seo'),
                'heuristic' => __('Heuristic', 'binaryph-ai-seo'),
                'idle' => __('Idle', 'binaryph-ai-seo'),
                'import_confirm_body' => __('This will copy SEO fields, redirects, and 404 logs into BinaryPH AI SEO. Your original plugin\'s data is left untouched. Existing BinaryPH AI SEO values for the same posts <strong>will be overwritten</strong>. Continue?', 'binaryph-ai-seo'),
                'import_confirm_ok' => __('Run import', 'binaryph-ai-seo'),
                'import_confirm_title' => __('Import from', 'binaryph-ai-seo'),
                'importing' => __('Importing…', 'binaryph-ai-seo'),
                'importing_label' => __('Importing', 'binaryph-ai-seo'),
                'keep_heuristic' => __('Keep heuristic', 'binaryph-ai-seo'),
                'link_rules_note' => __('(nofollow, new-tab, capitalize titles)', 'binaryph-ai-seo'),
                'load_failed' => __('Failed to load', 'binaryph-ai-seo'),
                'load_failed_body' => __('Check your connection and reload the page.', 'binaryph-ai-seo'),
                'load_failed_title' => __('Could not load content', 'binaryph-ai-seo'),
                'loading' => __('Loading', 'binaryph-ai-seo'),
                // Audit page (audit.js)
                'audit_empty_title' => __('No matching entries', 'binaryph-ai-seo'),
                'audit_empty_body' => __('Try a different filter, or come back after the next automation run.', 'binaryph-ai-seo'),
                'audit_pagination_label' => __('%total% entries · page %page% of %pages%', 'binaryph-ai-seo'),
                /* translators: %s: relative time, e.g. "3 hours" */
                'time_ago' => __('%s ago', 'binaryph-ai-seo'),
                'dry_run' => __('dry-run', 'binaryph-ai-seo'),
                'clear_log' => __('Clear log', 'binaryph-ai-seo'),
                'clear_log_title' => __('Clear audit log', 'binaryph-ai-seo'),
                'clear_log_body' => __('Delete audit entries permanently? AI usage statistics are kept: only the change log is cleared.', 'binaryph-ai-seo'),
                'clear_log_scope' => __('What to delete', 'binaryph-ai-seo'),
                'clear_all' => __('Everything', 'binaryph-ai-seo'),
                'clear_30' => __('Entries older than 30 days', 'binaryph-ai-seo'),
                'clear_90' => __('Entries older than 90 days', 'binaryph-ai-seo'),
                /* translators: %d: number of deleted audit entries */
                'cleared_n' => __('%d entries deleted.', 'binaryph-ai-seo'),
                /* translators: %d: number of deleted audit entries; %r: number still remaining */
                'cleared_partial' => __('%d entries deleted: %r remain. Run Clear log again to continue.', 'binaryph-ai-seo'),
                // Redirects page (redirects.js - extracted from the old inline script)
                'computing_suggestions' => __('Computing suggestions…', 'binaryph-ai-seo'),
                'no_unresolved_404s' => __('No unresolved 404s.', 'binaryph-ai-seo'),
                'suggestions_failed' => __('Could not compute suggestions', 'binaryph-ai-seo'),
                'select_all' => __('Select all', 'binaryph-ai-seo'),
                'sort_label' => __('Sort:', 'binaryph-ai-seo'),
                'sort_confidence' => __('Confidence', 'binaryph-ai-seo'),
                'sort_hits' => __('Hits', 'binaryph-ai-seo'),
                'type_label' => __('Type:', 'binaryph-ai-seo'),
                'code_301' => __('301 permanent', 'binaryph-ai-seo'),
                'code_302' => __('302 temporary', 'binaryph-ai-seo'),
                'review_legend' => __('≥85% pre-checked  ·  60-74% needs review (unchecked)  ·  ⚠ low confidence', 'binaryph-ai-seo'),
                'nothing_selected' => __('Nothing selected: pick at least one row or click Cancel.', 'binaryph-ai-seo'),
                'apply_failed' => __('Apply failed', 'binaryph-ai-seo'),
                'clean_noise_title' => __('Clear bot-scan noise from the 404 log?', 'binaryph-ai-seo'),
                'clean_noise_body' => __('This deletes 404 entries whose URL matches a known attack / scanner pattern (/.env, /wp-config.bak, /xmlrpc.php, etc.). Real 404s from missing pages are not touched.', 'binaryph-ai-seo'),
                'clean_noise_ok' => __('Clear noise', 'binaryph-ai-seo'),
                'scanning' => __('Scanning…', 'binaryph-ai-seo'),
                'cleanup_failed' => __('Cleanup failed', 'binaryph-ai-seo'),
                'selected' => __('selected', 'binaryph-ai-seo'),
                'match_one' => __('1 match', 'binaryph-ai-seo'),
                /* translators: %d: number of matching redirect rows */
                'matches_count' => __('%d matches', 'binaryph-ai-seo'),
                /* translators: %d: total number of redirect rows */
                'redirects_count' => __('%d redirects', 'binaryph-ai-seo'),
                'bulk_failed' => __('Bulk action failed', 'binaryph-ai-seo'),
                'delete_redirects_body' => __('This cannot be undone. Visitors hitting these source URLs will get a 404 again.', 'binaryph-ai-seo'),
                'delete_label' => __('Delete', 'binaryph-ai-seo'),
                'active_click_pause' => __('Active: click to pause', 'binaryph-ai-seo'),
                'paused_click_activate' => __('Paused: click to activate', 'binaryph-ai-seo'),
                'activated' => __('Activated', 'binaryph-ai-seo'),
                'deactivated' => __('Deactivated', 'binaryph-ai-seo'),
                'update_failed' => __('Could not update', 'binaryph-ai-seo'),
                'edit_redirect' => __('Edit redirect', 'binaryph-ai-seo'),
                'save_changes' => __('Save changes', 'binaryph-ai-seo'),
                'redirect_updated' => __('Redirect updated', 'binaryph-ai-seo'),
                'source_label' => __('Source', 'binaryph-ai-seo'),
                'target_label' => __('Target', 'binaryph-ai-seo'),
                'match_type_label' => __('Match type', 'binaryph-ai-seo'),
                'match_exact' => __('Exact', 'binaryph-ai-seo'),
                'match_contains' => __('Contains', 'binaryph-ai-seo'),
                'match_starts' => __('Starts with', 'binaryph-ai-seo'),
                'match_ends' => __('Ends with', 'binaryph-ai-seo'),
                'match_regex' => __('Regex', 'binaryph-ai-seo'),
                'ignore_case' => __('Ignore case', 'binaryph-ai-seo'),
                'code_label' => __('Code', 'binaryph-ai-seo'),
                'active_label' => __('Active', 'binaryph-ai-seo'),
                'activate_at' => __('Activate at', 'binaryph-ai-seo'),
                'deactivate_at' => __('Deactivate at', 'binaryph-ai-seo'),
                'next_page' => __('Next page', 'binaryph-ai-seo'),
                'no_provider_body' => __('You picked AI mode but no provider is configured, so this row was filled with the heuristic instead. Add a provider to use AI.', 'binaryph-ai-seo'),
                'no_provider_title' => __('Add an AI provider for AI mode', 'binaryph-ai-seo'),
                // AI & Search tab (settings.js)
                'pick_model' => __('Pick from the list', 'binaryph-ai-seo'),
                'free_group' => __('Free', 'binaryph-ai-seo'),
                'paid_group' => __('Paid / metered', 'binaryph-ai-seo'),
                'free_suffix' => __('(free)', 'binaryph-ai-seo'),
                'no_models' => __('No models returned: check the API key.', 'binaryph-ai-seo'),
                'models_loaded' => __('models loaded: free ones first.', 'binaryph-ai-seo'),
                'no_agents' => __('No agents found on this Mistral account.', 'binaryph-ai-seo'),
                'agents_loaded' => __('agents loaded.', 'binaryph-ai-seo'),
                'results_in' => __('results in', 'binaryph-ai-seo'),
                'fetch_failed' => __('Fetch failed', 'binaryph-ai-seo'),
                'test_failed' => __('Test failed', 'binaryph-ai-seo'),
                'no_title' => __('(no title)', 'binaryph-ai-seo'),
                'nothing_now' => __('Nothing to fix now: mode still applies to new content.', 'binaryph-ai-seo'),
                'off' => __('Off', 'binaryph-ai-seo'),
                'ok' => __('OK', 'binaryph-ai-seo'),
                'on' => __('On', 'binaryph-ai-seo'),
                'one_more_step' => __('<strong>One more step:</strong> add a free API key so we can generate content.', 'binaryph-ai-seo'),
                'open_ai_providers' => __('Open AI & Search →', 'binaryph-ai-seo'),
                'open_settings' => __('Open settings', 'binaryph-ai-seo'),
                'optimization_stopped' => __('Optimization stopped', 'binaryph-ai-seo'),
                'optimizing' => __('Optimizing...', 'binaryph-ai-seo'),
                'optional_next_steps' => __('Optional next steps that need your input', 'binaryph-ai-seo'),
                'orphan_pages_note' => __('and ask AI for internal-link ideas', 'binaryph-ai-seo'),
                'pagination_label' => __('%total% items · page %page% of %pages%', 'binaryph-ai-seo'),
                'paused' => __('Paused', 'binaryph-ai-seo'),
                'physical_address_note' => __('(if you have a physical address)', 'binaryph-ai-seo'),
                /* translators: %s: name of the applied preset (Blog / WooCommerce store / News site) */
                'preset_applied' => __('Preset applied: %s', 'binaryph-ai-seo'),
                'preset_failed' => __('Could not apply preset', 'binaryph-ai-seo'),
                'prev_page' => __('Previous page', 'binaryph-ai-seo'),
                'preview_ready' => __('Preview ready', 'binaryph-ai-seo'),
                'ready' => __('Ready', 'binaryph-ai-seo'),
                'reset_defaults_body' => __('This wipes your customised settings and re-applies every default. <strong>Your AI keys are not touched.</strong> Continue?', 'binaryph-ai-seo'),
                'reset_defaults_ok' => __('Yes, reset', 'binaryph-ai-seo'),
                'reset_defaults_title' => __('Reset to defaults?', 'binaryph-ai-seo'),
                'reset_failed' => __('Reset failed', 'binaryph-ai-seo'),
                'resumed' => __('Resumed', 'binaryph-ai-seo'),
                'retrying' => __('Connection hiccup: retrying…', 'binaryph-ai-seo'),
                'run_capped' => __('This run hit the per-run cap: click Optimize again to keep going.', 'binaryph-ai-seo'),
                'run_errors' => __('Errors:', 'binaryph-ai-seo'),
                'run_logs_copied' => __('404 log entries copied:', 'binaryph-ai-seo'),
                'run_meta_copied' => __('SEO fields copied:', 'binaryph-ai-seo'),
                'run_noindex_copied' => __('Hide-from-Google flags copied:', 'binaryph-ai-seo'),
                'run_redirects_copied' => __('Redirects copied:', 'binaryph-ai-seo'),
                'run_redirects_skipped' => __('skipped', 'binaryph-ai-seo'),
                'run_term_meta_copied' => __('Term-level SEO entries copied:', 'binaryph-ai-seo'),
                'save_failed' => __('Save failed', 'binaryph-ai-seo'),
                'saving' => __('Saving', 'binaryph-ai-seo'),
                'scan_404_logs' => __('404 log entries:', 'binaryph-ai-seo'),
                'scan_canonical' => __('canonical', 'binaryph-ai-seo'),
                'scan_failed' => __('Scan failed', 'binaryph-ai-seo'),
                'scan_keyword' => __('keyword', 'binaryph-ai-seo'),
                'scan_noindex_flags' => __('Hide-from-Google flags:', 'binaryph-ai-seo'),
                'scan_primary_categories' => __('Primary categories:', 'binaryph-ai-seo'),
                'scan_redirects' => __('Redirects:', 'binaryph-ai-seo'),
                'scan_schema_headsup' => __('Heads-up, not migrated:', 'binaryph-ai-seo'),
                'scan_schema_note' => __('These per-post schema customizations stay in the source plugin\'s data; you will need to re-enter them in the BinaryPH metabox after switching to Standalone, or leave the source plugin active in Defer mode.', 'binaryph-ai-seo'),
                'scan_seo_fields' => __('SEO fields:', 'binaryph-ai-seo'),
                'scan_snippet' => __('snippet', 'binaryph-ai-seo'),
                'scan_term_meta' => __('Term-level SEO entries:', 'binaryph-ai-seo'),
                'scan_title' => __('title', 'binaryph-ai-seo'),
                'scan_unsupported_redirects' => __('non-exact patterns will be skipped', 'binaryph-ai-seo'),
                'score' => __('Score:', 'binaryph-ai-seo'),
                'select_row' => __('Select', 'binaryph-ai-seo'),
                'select_rows_first' => __('Select rows first', 'binaryph-ai-seo'),
                'setup_complete' => __('Setup complete!', 'binaryph-ai-seo'),
                'setup_failed' => __('Setup failed', 'binaryph-ai-seo'),
                'stop' => __('Stop', 'binaryph-ai-seo'),
                'stopping' => __('Stopping…', 'binaryph-ai-seo'),
                /* translators: %s: name of the detected third-party SEO plugin (Yoast, Rank Math, AIOSEO) */
                'third_party_notice' => __('We noticed <strong>%s</strong> is active: we will work alongside it.', 'binaryph-ai-seo'),
                'tweak_link_rules' => __('Tweak link rules', 'binaryph-ai-seo'),
                'working' => __('Working…', 'binaryph-ai-seo'),
            ],
        ]);

        // Page-specific. Resolve by URL ?page= slug rather than $screen->id, because WordPress
        // derives the submenu screen-ID prefix from sanitize_title( $menu_title ) - renaming the
        // menu label silently breaks any page_map keyed on the old screen_id.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only asset routing.
        $page_slug = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $slug_map = [
            'binaryph-seo'           => 'dashboard',
            'binaryph-seo-content'   => 'content',
            'binaryph-seo-redirects' => 'redirects',
            'binaryph-seo-schema'    => 'schema',
            'binaryph-seo-sitemap'   => 'sitemap',
            'binaryph-seo-audit'     => 'audit',
            'binaryph-seo-tools'     => 'tools',
            'binaryph-seo-settings'  => 'settings',
            'binaryph-seo-setup'     => 'wizard',
            'binaryph-seo-media'     => 'media',
        ];
        $page = $slug_map[$page_slug] ?? null;
        if ($page) {
            $css = "assets/css/pages/{$page}.css";
            $js  = "assets/js/pages/{$page}.js";
            if (self::exists($css)) {
                wp_enqueue_style("bps-{$page}", self::url($css), ['bps-core'], self::v($css));
            }
            if (self::exists($js)) {
                wp_enqueue_script("bps-{$page}", self::url($js), ['bps-core'], self::v($js), true);
            }
        }

        if ($on_post_edit) {
            $css = 'assets/css/pages/metabox.css';
            $js  = 'assets/js/pages/metabox.js';
            // Same existence guard as the page assets above - the CSS file ships
            // only when the metabox needs styles beyond core.css; enqueueing it
            // blindly produced a 404 stylesheet request on every post edit.
            if (self::exists($css)) {
                wp_enqueue_style('bps-metabox', self::url($css), ['bps-core'], self::v($css));
            }
            if (self::exists($js)) {
                wp_enqueue_script('bps-metabox', self::url($js), ['bps-core'], self::v($js), true);
            }
        }
    }

    /**
     * @param mixed $classes
     */
    public static function body_class($classes): string {
        $classes .= ' bps-admin';
        return $classes;
    }
}
