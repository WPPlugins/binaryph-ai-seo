<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Page_Tools {
    public static function render() {
        if (!BPS_Capabilities::user_can()) wp_die(esc_html__('Insufficient permissions.', 'binaryph-ai-seo'));

        // Read-only tab navigation parameter; no state change.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $tab = isset($_GET['t']) ? sanitize_key(wp_unslash($_GET['t'])) : 'import';
        $tabs = [
            'import'        => __('Import from other SEO', 'binaryph-ai-seo'),
            'redirects-csv' => __('Redirects CSV', 'binaryph-ai-seo'),
            'find-replace'  => __('Find & Replace', 'binaryph-ai-seo'),
            'orphans'       => __('Orphan pages', 'binaryph-ai-seo'),
            'llms'          => __('llms.txt preview', 'binaryph-ai-seo'),
            'settings-io'   => __('Settings export/import', 'binaryph-ai-seo'),
        ];
        // These tabs drive REST endpoints that require manage_options (migrate,
        // find-replace, settings IO, CSV import) — rendering them for a user who
        // only holds bps_manage_seo would just produce 403s on every button.
        if (!current_user_can('manage_options')) {
            unset($tabs['import'], $tabs['redirects-csv'], $tabs['find-replace'], $tabs['settings-io']);
        }
        if (!isset($tabs[$tab])) $tab = isset($tabs['import']) ? 'import' : 'orphans';
        ?>
        <div class="wrap bps-page">
            <?php BPS_Admin_UI::page_header(__('Tools', 'binaryph-ai-seo')); ?>

            <div class="bps-tabs" role="tablist">
                <?php foreach ($tabs as $k => $label): ?>
                    <a class="bps-tab" role="tab" aria-selected="<?php echo $tab === $k ? 'true' : 'false'; ?>" href="<?php echo esc_url(add_query_arg('t', $k)); ?>"><?php echo esc_html($label); ?></a>
                <?php endforeach; ?>
            </div>

            <?php
            switch ($tab) {
                case 'import':        self::tab_import(); break;
                case 'redirects-csv': self::tab_redirects_csv(); break;
                case 'find-replace':  self::tab_find_replace(); break;
                case 'orphans':       self::tab_orphans(); break;
                case 'llms':          self::tab_llms(); break;
                case 'settings-io':   self::tab_settings_io(); break;
            }
            ?>
        </div>
        <?php
    }

    /* -------- Import -------- */
    private static function tab_import() {
        $sources = [
            'rankmath' => ['label' => 'Rank Math',     'logo' => '#7c3aed'],
            'yoast'    => ['label' => 'Yoast SEO',     'logo' => '#a4286a'],
            'aioseo'   => ['label' => 'All in One SEO','logo' => '#005ae0'],
        ];
        $last = get_option('bps_last_import', null);
        BPS_Admin_UI::help_card('tools_import', __('Bring your data with you', 'binaryph-ai-seo'), __('Already using Rank Math, Yoast, or All in One SEO? Copy your focus keywords, snippets, redirects, and 404 logs into BinaryPH AI SEO so nothing is lost when you switch.', 'binaryph-ai-seo'));
        ?>
        <p class="bps-card-meta"><?php esc_html_e('Click "Preview" to see exactly what will be copied. Imports never modify the source plugin\'s data — your existing data stays put as a backup.', 'binaryph-ai-seo'); ?></p>
        <div class="bps-grid" style="margin-top:16px">
            <?php foreach ($sources as $id => $info): $available = BPS_Migrator::source_has_data($id); ?>
                <div class="bps-col-4">
                    <div class="bps-card bps-import-card" data-source="<?php echo esc_attr($id); ?>">
                        <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px">
                            <span style="display:inline-block;width:12px;height:12px;border-radius:50%;background:<?php echo esc_attr($info['logo']); ?>"></span>
                            <h2 style="margin:0"><?php echo esc_html($info['label']); ?></h2>
                        </div>
                        <p class="bps-card-meta">
                            <?php if ($available): ?><span class="bps-pill" data-state="ready"><?php esc_html_e('Data found', 'binaryph-ai-seo'); ?></span>
                            <?php else: ?><span class="bps-pill"><?php esc_html_e('No data found', 'binaryph-ai-seo'); ?></span><?php endif; ?>
                        </p>
                        <div class="bps-import-scan" id="bps-import-scan-<?php echo esc_attr($id); ?>"></div>
                        <div style="display:flex;gap:8px;margin-top:12px">
                            <button type="button" class="bps-btn bps-import-preview" data-source="<?php echo esc_attr($id); ?>" <?php disabled(!$available); ?>><?php esc_html_e('Preview', 'binaryph-ai-seo'); ?></button>
                            <button type="button" class="bps-btn bps-btn-primary bps-import-run" data-source="<?php echo esc_attr($id); ?>" <?php disabled(!$available); ?>><?php esc_html_e('Import', 'binaryph-ai-seo'); ?></button>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <?php if ($last): ?>
            <div class="bps-card" style="margin-top:24px">
                <h2><?php esc_html_e('Last import', 'binaryph-ai-seo'); ?></h2>
                <?php /* translators: 1: source SEO plugin name (Rank Math, Yoast, AIOSEO); 2: timestamp of the import */ ?>
                <p class="bps-card-meta"><?php echo esc_html(sprintf(__('Source: %1$s · When: %2$s', 'binaryph-ai-seo'), ucfirst($last['source'] ?? ''), $last['time'] ?? '')); ?></p>
            </div>
        <?php endif;
    }

    /* -------- Redirects CSV -------- */
    private static function tab_redirects_csv() {
        BPS_Admin_UI::help_card('tools_csv', __('Redirects CSV import', 'binaryph-ai-seo'), __('Drop a CSV file (or paste below). Headers like <code>source,target,code</code> (or from/to/type) are auto-detected. Codes 301, 302, 307, 410, 451 are supported. Source patterns wrapped in <code>~...~</code> are treated as regex with back-reference support in the target (<code>$1</code>).', 'binaryph-ai-seo'));
        ?>
        <div class="bps-card">
            <label class="bps-dropzone" id="bps-csv-dropzone">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M12 4v12m0 0l-4-4m4 4l4-4M4 20h16" stroke-linecap="round" stroke-linejoin="round"/></svg>
                <strong><?php esc_html_e('Drop your .csv file here', 'binaryph-ai-seo'); ?></strong>
                <span><?php esc_html_e('or click to browse', 'binaryph-ai-seo'); ?></span>
                <input type="file" accept=".csv,text/csv" id="bps-csv-file">
            </label>

            <div class="bps-form-row" style="margin-top:14px">
                <label for="bps-csv-textarea"><?php esc_html_e('Or paste CSV', 'binaryph-ai-seo'); ?></label>
                <textarea id="bps-csv-textarea" rows="8" style="font-family:ui-monospace,Menlo,monospace;font-size:12px" placeholder="source,target,code&#10;/old-page/,/new-page/,301&#10;~^/blog/(\d+)/?$~,/posts/$1,301"></textarea>
            </div>
            <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end">
                <div class="bps-form-row" style="max-width:200px;margin-bottom:0">
                    <label for="bps-csv-default-code"><?php esc_html_e('Default code', 'binaryph-ai-seo'); ?></label>
                    <select id="bps-csv-default-code">
                        <option value="301">301 — Permanent</option>
                        <option value="302">302 — Temporary</option>
                        <option value="307">307 — Temporary (preserve method)</option>
                        <option value="410">410 — Gone (no redirect)</option>
                        <option value="451">451 — Unavailable for legal reasons</option>
                    </select>
                </div>
                <button type="button" class="bps-btn bps-btn-primary" id="bps-csv-import-btn"><?php esc_html_e('Import redirects', 'binaryph-ai-seo'); ?></button>
            </div>
            <div id="bps-csv-result" style="margin-top:12px"></div>
        </div>
        <?php
    }

    /* -------- Find & Replace -------- */
    private static function tab_find_replace() {
        BPS_Admin_UI::help_card('tools_findreplace', __('Find & Replace', 'binaryph-ai-seo'), __('Bulk-replace text across post titles, content, excerpts, and image alt/title/caption. Always run a Dry-run first to preview matches.', 'binaryph-ai-seo'));
        ?>
        <div class="bps-card">
            <div class="bps-form-row"><label for="bps-fr-find"><?php esc_html_e('Find', 'binaryph-ai-seo'); ?></label><input type="text" id="bps-fr-find"></div>
            <div class="bps-form-row"><label for="bps-fr-replace"><?php esc_html_e('Replace with', 'binaryph-ai-seo'); ?></label><input type="text" id="bps-fr-replace"></div>
            <div class="bps-form-row">
                <label><?php esc_html_e('Where to look', 'binaryph-ai-seo'); ?></label>
                <?php foreach ([
                    'post_title' => 'Post titles', 'post_content' => 'Post content', 'post_excerpt' => 'Excerpts',
                    'image_alt' => 'Image alt text', 'image_title' => 'Image titles', 'image_caption' => 'Image captions',
                ] as $k => $lbl): ?>
                    <label style="display:inline-flex;gap:6px;margin-right:14px"><input type="checkbox" class="bps-fr-scope" value="<?php echo esc_attr($k); ?>" <?php echo in_array($k, ['post_content','image_alt'], true) ? 'checked' : ''; ?>> <?php echo esc_html($lbl); ?></label>
                <?php endforeach; ?>
            </div>
            <div class="bps-form-row"><label><input type="checkbox" id="bps-fr-regex"> <?php esc_html_e('Treat "Find" as regex (PCRE without delimiters)', 'binaryph-ai-seo'); ?></label></div>
            <div style="display:flex;gap:8px">
                <button type="button" class="bps-btn" id="bps-fr-preview"><?php esc_html_e('Dry-run (preview)', 'binaryph-ai-seo'); ?></button>
                <button type="button" class="bps-btn bps-btn-primary" id="bps-fr-apply"><?php esc_html_e('Apply', 'binaryph-ai-seo'); ?></button>
            </div>
            <div id="bps-fr-result" style="margin-top:14px"></div>
        </div>
        <?php
    }

    /* -------- Orphans -------- */
    private static function tab_orphans() {
        BPS_Admin_UI::help_card('tools_orphans', __('Orphan pages', 'binaryph-ai-seo'), __('Pages with zero internal links from other posts/pages. Orphan pages are harder for Google (and human visitors) to find. Use <strong>Find similar pages</strong> for a free keyword-based match, or <strong>AI suggestions</strong> if you want smarter recommendations from your AI provider.', 'binaryph-ai-seo'));
        $orphans   = BPS_Orphan_Detector::find(500);
        $total     = BPS_Orphan_Detector::count();
        $shown     = count($orphans);
        $truncated = $total > $shown;
        ?>
        <div class="bps-card">
            <p class="bps-card-meta">
                <?php
                if ($truncated) {
                    /* translators: 1: number of orphans shown, 2: total orphan count */
                    echo esc_html(sprintf(__('Showing the most recent %1$d of %2$d orphan pages.', 'binaryph-ai-seo'), $shown, $total));
                } else {
                    /* translators: %d: number of orphan pages detected */
                    echo esc_html(sprintf(_n('%d orphan page found', '%d orphan pages found', $total, 'binaryph-ai-seo'), $total));
                }
                ?>
            </p>
            <?php if (empty($orphans)): ?>
                <?php BPS_Admin_UI::empty_state('<svg width="80" height="80" viewBox="0 0 80 80" fill="none" stroke="currentColor"><circle cx="40" cy="40" r="30" stroke-width="2"/><path d="M28 40l8 8 16-16" stroke-width="3" stroke-linecap="round"/></svg>', __('No orphan pages — every page is linked from somewhere', 'binaryph-ai-seo'), ''); ?>
            <?php else: ?>
                <?php $autolink_on = class_exists('BPS_Orphan_Autolink') && BPS_Orphan_Autolink::enabled(); ?>
                <div class="bps-orphan-bulk-bar" id="bps-orphan-bulk-bar" data-total="<?php echo (int) $total; ?>" data-autolink="<?php echo $autolink_on ? '1' : '0'; ?>">
                    <div class="bps-orphan-bulk-actions">
                        <?php if ($autolink_on): ?>
                            <button type="button" class="bps-btn bps-btn-primary" id="bps-orphan-bulk-wire"
                                title="<?php esc_attr_e('Find similar source posts for every orphan and write the auto-link target meta. Updates the dashboard count when done.', 'binaryph-ai-seo'); ?>">
                                <?php /* translators: %d: total orphan count to be processed */ ?>
                                <?php echo esc_html(sprintf(__('Wire up all %d orphans', 'binaryph-ai-seo'), $total)); ?>
                            </button>
                            <button type="button" class="bps-btn" id="bps-orphan-bulk-similar"><?php esc_html_e('Preview suggestions only', 'binaryph-ai-seo'); ?></button>
                        <?php else: ?>
                            <button type="button" class="bps-btn bps-btn-primary" id="bps-orphan-bulk-similar"><?php esc_html_e('Find similar pages for all', 'binaryph-ai-seo'); ?></button>
                        <?php endif; ?>
                        <button type="button" class="bps-btn" id="bps-orphan-bulk-ai"><?php esc_html_e('AI suggestions for all', 'binaryph-ai-seo'); ?></button>
                        <button type="button" class="bps-btn" id="bps-orphan-expand-all"><?php esc_html_e('Expand all', 'binaryph-ai-seo'); ?></button>
                        <button type="button" class="bps-btn" id="bps-orphan-collapse-all" hidden><?php esc_html_e('Collapse all', 'binaryph-ai-seo'); ?></button>
                        <span class="bps-spacer" style="flex:1"></span>
                        <button type="button" class="bps-btn bps-btn-danger" id="bps-orphan-bulk-stop" hidden><?php esc_html_e('Stop', 'binaryph-ai-seo'); ?></button>
                    </div>
                    <?php if (!$autolink_on): ?>
                        <p class="bps-card-meta" style="margin:8px 0 0">
                            <?php /* translators: %s: link to the dashboard where the auto-link toggle lives */ ?>
                            <?php echo wp_kses(sprintf(__('Want one click to fix every orphan? Turn on <strong>Orphan auto-link</strong> on the <a href="%s">Dashboard</a>, then come back — the bulk button will write the link metadata so search engines see them as no longer orphaned.', 'binaryph-ai-seo'), esc_url(admin_url('admin.php?page=binaryph-seo'))), ['strong'=>[],'a'=>['href'=>true]]); ?>
                        </p>
                    <?php endif; ?>
                    <div class="bps-orphan-bulk-progress" id="bps-orphan-bulk-progress" hidden>
                        <div class="bps-orphan-bulk-bar-track"><div class="bps-orphan-bulk-bar-fill" id="bps-orphan-bulk-bar-fill" style="width:0%"></div></div>
                        <div class="bps-orphan-bulk-stats">
                            <span id="bps-orphan-bulk-status"><?php esc_html_e('Ready', 'binaryph-ai-seo'); ?></span>
                            <span class="bps-card-meta">·</span>
                            <span class="bps-card-meta"><?php esc_html_e('with suggestions:', 'binaryph-ai-seo'); ?> <strong id="bps-orphan-bulk-found">0</strong></span>
                            <span class="bps-card-meta">·</span>
                            <span class="bps-card-meta"><?php esc_html_e('no matches:', 'binaryph-ai-seo'); ?> <strong id="bps-orphan-bulk-empty">0</strong></span>
                            <span class="bps-card-meta" id="bps-orphan-bulk-wired-wrap" hidden>
                                ·
                                <?php esc_html_e('wired:', 'binaryph-ai-seo'); ?> <strong id="bps-orphan-bulk-wired">0</strong>
                            </span>
                        </div>
                    </div>
                </div>
                <p class="bps-card-meta" style="margin:0 0 12px">
                    <?php esc_html_e('"Find similar pages" is heuristic — instant, no API calls. "AI suggestions" makes one API call per orphan using your configured provider.', 'binaryph-ai-seo'); ?>
                </p>
                <table class="bps-table" id="bps-orphans-table">
                    <thead><tr><th><?php esc_html_e('Title', 'binaryph-ai-seo'); ?></th><th><?php esc_html_e('Date', 'binaryph-ai-seo'); ?></th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($orphans as $o): ?>
                        <tr data-id="<?php echo (int)$o['id']; ?>">
                            <td>
                                <a href="<?php echo esc_url(get_edit_post_link($o['id'])); ?>" target="_blank"><?php echo esc_html($o['title']); ?></a>
                                <span class="bps-pill bps-orphan-row-pill" data-state="idle" hidden></span>
                            </td>
                            <td class="bps-card-meta"><?php echo esc_html(mysql2date(get_option('date_format'), $o['date'])); ?></td>
                            <td style="white-space:nowrap">
                                <button type="button" class="bps-btn bps-orphan-similar" data-id="<?php echo (int)$o['id']; ?>"><?php esc_html_e('Find similar pages', 'binaryph-ai-seo'); ?></button>
                                <button type="button" class="bps-btn bps-orphan-suggest" data-id="<?php echo (int)$o['id']; ?>"><?php esc_html_e('AI suggestions', 'binaryph-ai-seo'); ?></button>
                            </td>
                        </tr>
                        <tr class="bps-orphan-results" data-for="<?php echo (int)$o['id']; ?>" hidden><td colspan="3"></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }

    /* -------- llms.txt preview -------- */
    private static function tab_llms() {
        BPS_Admin_UI::help_card('tools_llms', __('llms.txt — for AI crawlers', 'binaryph-ai-seo'), __('A markdown index of your site for LLM crawlers. Available at <code>/llms.txt</code> when enabled in Settings → Schema. Below is a live preview.', 'binaryph-ai-seo'));
        $url = home_url('/llms.txt');
        $enabled = get_option('bps_llms_txt_enabled', '1') === '1';
        $md = BPS_LLMS_Txt::build_markdown();
        $line_count = substr_count($md, "\n") + 1;
        $byte_count = strlen($md);
        $link_count = substr_count($md, '](');
        ?>
        <div class="bps-card">
            <div style="display:flex;align-items:center;gap:14px;flex-wrap:wrap;margin-bottom:14px">
                <div style="flex:1;min-width:200px">
                    <strong><?php esc_html_e('Public URL', 'binaryph-ai-seo'); ?></strong><br>
                    <a href="<?php echo esc_url($url); ?>" target="_blank" rel="noopener"><?php echo esc_html($url); ?></a>
                </div>
                <span class="bps-pill" data-state="<?php echo $enabled ? 'ready' : 'failed'; ?>">
                    <span class="bps-dot"></span>
                    <?php echo $enabled ? esc_html__('Live', 'binaryph-ai-seo') : esc_html__('Disabled', 'binaryph-ai-seo'); ?>
                </span>
                <a href="<?php echo esc_url(admin_url('admin.php?page=binaryph-seo-settings&tab=schema')); ?>" class="bps-btn"><?php esc_html_e('Configure', 'binaryph-ai-seo'); ?></a>
            </div>
            <div class="bps-stats-banner">
                <div><div class="bps-stat-num"><?php echo esc_html(number_format_i18n($link_count)); ?></div><div class="bps-stat-name"><?php esc_html_e('Links', 'binaryph-ai-seo'); ?></div></div>
                <div><div class="bps-stat-num"><?php echo esc_html(number_format_i18n($line_count)); ?></div><div class="bps-stat-name"><?php esc_html_e('Lines', 'binaryph-ai-seo'); ?></div></div>
                <div><div class="bps-stat-num"><?php echo esc_html(size_format($byte_count)); ?></div><div class="bps-stat-name"><?php esc_html_e('Size', 'binaryph-ai-seo'); ?></div></div>
            </div>
            <pre class="bps-codeview"><?php echo esc_html($md); ?></pre>
        </div>
        <?php
    }

    /* -------- Settings IO -------- */
    private static function tab_settings_io() {
        BPS_Admin_UI::help_card('tools_settingsio', __('Settings export/import', 'binaryph-ai-seo'), __('Export your BinaryPH AI SEO configuration to JSON to back it up or copy to another site. API keys are <strong>never</strong> exported — they\'re encrypted per-site.', 'binaryph-ai-seo'));
        $rest_url = rest_url('bps/v1/tools/settings/export');
        $nonce = wp_create_nonce('wp_rest');
        ?>
        <div class="bps-grid">
            <div class="bps-col-6">
                <div class="bps-card">
                    <h2>📤 <?php esc_html_e('Export', 'binaryph-ai-seo'); ?></h2>
                    <p class="bps-card-meta"><?php esc_html_e('One-click JSON download with all current BinaryPH settings (API keys excluded).', 'binaryph-ai-seo'); ?></p>
                    <a class="bps-btn bps-btn-primary bps-btn-large" href="<?php echo esc_url(add_query_arg('_wpnonce', $nonce, $rest_url)); ?>" style="margin-top:8px"><?php esc_html_e('Download settings JSON', 'binaryph-ai-seo'); ?></a>
                </div>
            </div>
            <div class="bps-col-6">
                <div class="bps-card">
                    <h2>📥 <?php esc_html_e('Import', 'binaryph-ai-seo'); ?></h2>
                    <p class="bps-card-meta"><?php esc_html_e('Drop a JSON file or paste below.', 'binaryph-ai-seo'); ?></p>
                    <label class="bps-dropzone" id="bps-settings-dropzone" style="padding:var(--bps-s-4)">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M12 4v12m0 0l-4-4m4 4l4-4M4 20h16" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        <strong><?php esc_html_e('Drop .json file', 'binaryph-ai-seo'); ?></strong>
                        <span><?php esc_html_e('or click to browse', 'binaryph-ai-seo'); ?></span>
                        <input type="file" accept=".json,application/json" id="bps-settings-file">
                    </label>
                    <textarea id="bps-settings-json" rows="6" style="width:100%;font-family:ui-monospace,Menlo,monospace;font-size:12px;margin-top:10px" placeholder="<?php esc_attr_e('…or paste JSON here', 'binaryph-ai-seo'); ?>"></textarea>
                    <button type="button" class="bps-btn bps-btn-primary" id="bps-settings-import-btn" style="margin-top:8px"><?php esc_html_e('Import settings', 'binaryph-ai-seo'); ?></button>
                    <div id="bps-settings-import-result" style="margin-top:8px"></div>
                </div>
            </div>
        </div>
        <?php
    }
}
