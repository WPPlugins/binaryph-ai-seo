<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Page_Redirects {
    public static function render() {
        if (!BPS_Capabilities::user_can()) wp_die(esc_html__('Insufficient permissions.', 'binaryph-ai-seo'));
        self::handle_post();

        $redirects = BPS_Redirects::all();
        $err404s   = BPS_Redirects::recent_404s();
        $bulk_404  = BPS_Redirects::bulk_404_summary();
        ?>
        <div class="wrap bps-page">
            <?php BPS_Admin_UI::page_header(__('Redirects', 'binaryph-ai-seo')); ?>
            <?php BPS_Admin_UI::help_card('redirects', __('Send visitors from old URLs to new ones', 'binaryph-ai-seo'), __('When a page moves, add a redirect so visitors and Google end up on the new URL instead of a 404 error.', 'binaryph-ai-seo')); ?>

            <div class="bps-grid">
                <div class="bps-col-6">
                    <div class="bps-card">
                        <h2><?php esc_html_e('Add a redirect', 'binaryph-ai-seo'); ?></h2>
                        <form method="post" class="bps-redirect-form">
                            <?php wp_nonce_field('bps_redirect_add', 'bps_redirect_nonce'); ?>
                            <div class="bps-form-row">
                                <label for="bps_red_source"><?php esc_html_e('Old URL', 'binaryph-ai-seo'); ?></label>
                                <input type="text" id="bps_red_source" name="source" placeholder="/old-page/" required>
                                <p class="bps-card-meta"><?php esc_html_e('For Exact match, type the path (e.g. /old-page/). For Contains / Starts with / Ends with, type the keyword (e.g. oranges). For Regex, type the pattern body.', 'binaryph-ai-seo'); ?></p>
                            </div>
                            <div class="bps-form-row bps-form-row-split">
                                <div>
                                    <label for="bps_red_match_type"><?php esc_html_e('Match type', 'binaryph-ai-seo'); ?></label>
                                    <select id="bps_red_match_type" name="match_type">
                                        <option value="exact"><?php esc_html_e('Exact', 'binaryph-ai-seo'); ?></option>
                                        <option value="contains"><?php esc_html_e('Contains', 'binaryph-ai-seo'); ?></option>
                                        <option value="starts"><?php esc_html_e('Starts with', 'binaryph-ai-seo'); ?></option>
                                        <option value="ends"><?php esc_html_e('Ends with', 'binaryph-ai-seo'); ?></option>
                                        <option value="regex"><?php esc_html_e('Regex', 'binaryph-ai-seo'); ?></option>
                                    </select>
                                </div>
                                <div>
                                    <label class="bps-checkbox-row">
                                        <input type="checkbox" id="bps_red_ignore_case" name="ignore_case" value="1">
                                        <span><?php esc_html_e('Ignore case', 'binaryph-ai-seo'); ?></span>
                                    </label>
                                </div>
                            </div>
                            <div class="bps-form-row">
                                <label for="bps_red_target"><?php esc_html_e('New URL', 'binaryph-ai-seo'); ?></label>
                                <input type="text" id="bps_red_target" name="target" placeholder="/new-page/ or https://...">
                            </div>
                            <div class="bps-form-row">
                                <label for="bps_red_code"><?php esc_html_e('Code', 'binaryph-ai-seo'); ?></label>
                                <select id="bps_red_code" name="code">
                                    <optgroup label="<?php esc_attr_e('Redirect', 'binaryph-ai-seo'); ?>">
                                        <option value="301"><?php esc_html_e('301 — permanent', 'binaryph-ai-seo'); ?></option>
                                        <option value="302"><?php esc_html_e('302 — temporary', 'binaryph-ai-seo'); ?></option>
                                        <option value="307"><?php esc_html_e('307 — temporary (preserves method)', 'binaryph-ai-seo'); ?></option>
                                    </optgroup>
                                    <optgroup label="<?php esc_attr_e('Maintenance code (no redirect)', 'binaryph-ai-seo'); ?>">
                                        <option value="410"><?php esc_html_e('410 — content deleted', 'binaryph-ai-seo'); ?></option>
                                        <option value="451"><?php esc_html_e('451 — unavailable for legal reasons', 'binaryph-ai-seo'); ?></option>
                                    </optgroup>
                                </select>
                                <p class="bps-card-meta" id="bps_red_target_hint" style="display:none"><?php esc_html_e('410/451 only emit a status code — no destination URL is needed.', 'binaryph-ai-seo'); ?></p>
                            </div>
                            <details class="bps-form-row bps-form-advanced">
                                <summary><?php esc_html_e('Advanced (status & schedule)', 'binaryph-ai-seo'); ?></summary>
                                <div class="bps-form-row">
                                    <label class="bps-checkbox-row">
                                        <input type="checkbox" name="active" value="1" checked>
                                        <span><?php esc_html_e('Active immediately', 'binaryph-ai-seo'); ?></span>
                                    </label>
                                    <p class="bps-card-meta"><?php esc_html_e('Uncheck to create the redirect in a paused state — useful for product launches and seasonal campaigns.', 'binaryph-ai-seo'); ?></p>
                                </div>
                                <div class="bps-form-row bps-form-row-split">
                                    <div>
                                        <label for="bps_red_activate_at"><?php esc_html_e('Activate at (optional)', 'binaryph-ai-seo'); ?></label>
                                        <input type="datetime-local" id="bps_red_activate_at" name="activate_at">
                                    </div>
                                    <div>
                                        <label for="bps_red_deactivate_at"><?php esc_html_e('Deactivate at (optional)', 'binaryph-ai-seo'); ?></label>
                                        <input type="datetime-local" id="bps_red_deactivate_at" name="deactivate_at">
                                    </div>
                                </div>
                                <p class="bps-card-meta"><?php esc_html_e('Times are interpreted in your site timezone. Leave blank to skip scheduling.', 'binaryph-ai-seo'); ?></p>
                            </details>
                            <button type="submit" name="bps_action" value="add" class="bps-btn bps-btn-primary"><?php esc_html_e('Add redirect', 'binaryph-ai-seo'); ?></button>
                        </form>
                    </div>
                </div>
                <div class="bps-col-6">
                    <div class="bps-card">
                        <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px">
                            <h2 style="margin:0"><?php esc_html_e('Recent 404s', 'binaryph-ai-seo'); ?></h2>
                            <?php if (!empty($err404s)): ?>
                                <form method="post" onsubmit="return confirm('<?php echo esc_js(__('Clear the entire 404 log? This cannot be undone.', 'binaryph-ai-seo')); ?>');" style="margin:0">
                                    <?php wp_nonce_field('bps_redirect_clear404', 'bps_redirect_nonce'); ?>
                                    <button type="submit" name="bps_action" value="clear_404s" class="bps-btn"><?php esc_html_e('Clear all', 'binaryph-ai-seo'); ?></button>
                                </form>
                            <?php endif; ?>
                        </div>
                        <p class="bps-card-meta"><?php esc_html_e('Pages visitors tried to reach but did not exist. Bot-scan noise (e.g. /.env probes) is filtered automatically.', 'binaryph-ai-seo'); ?></p>
                        <?php if (!empty($err404s)): ?>
                            <div class="bps-404-bulk" data-noise="<?php echo (int) $bulk_404['noise']; ?>"
                                style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:8px 0 12px;padding:10px;background:var(--bps-surface-2,#f6f7fb);border-radius:var(--bps-radius-md,6px)">
                                <button type="button" id="bps-404-review" class="bps-btn bps-btn-primary"
                                    title="<?php esc_attr_e('Open a review modal listing every 404 with a suggested target. Tick the redirects you want to create — none are applied automatically.', 'binaryph-ai-seo'); ?>">
                                    <?php /* translators: %d: total number of 404 entries currently in the log (the modal scans up to 1000 of these per pass) */ ?>
                                    <?php echo esc_html(sprintf(__('Review redirects (%d 404s)', 'binaryph-ai-seo'), (int) $bulk_404['total'])); ?>
                                </button>
                                <?php if ($bulk_404['noise'] > 0): ?>
                                    <button type="button" id="bps-404-clean-noise" class="bps-btn"
                                        title="<?php esc_attr_e('Sweep the existing log for bot-scan / attack-probe URLs (/.env, /wp-config.bak, etc.) and delete them. These were ingested before the noise filter caught them.', 'binaryph-ai-seo'); ?>">
                                        <?php /* translators: %d: number of bot-scan noise entries detected in the existing 404 log */ ?>
                                        <?php echo esc_html(sprintf(__('Clear %d noise entries', 'binaryph-ai-seo'), (int) $bulk_404['noise'])); ?>
                                    </button>
                                <?php endif; ?>
                                <span class="bps-card-meta" id="bps-404-bulk-status" style="margin-left:auto"></span>
                            </div>
                        <?php endif; ?>
                        <?php if (empty($err404s)): ?>
                            <p><?php esc_html_e('No 404s logged yet.', 'binaryph-ai-seo'); ?></p>
                        <?php else:
                            // Show up to 25 most-recent 404s inline (was 10). Anything beyond
                            // that is best handled via "Review redirects" — we surface the
                            // overflow count below the list so users know it's there.
                            $visible = array_slice($err404s, 0, 25);
                            $hidden_count = max(0, ((int) $bulk_404['total']) - count($visible)); ?>
                            <ul style="list-style:none;padding:0;margin:0">
                                <?php foreach ($visible as $r):
                                    $suggested = BPS_Redirects::suggest_target($r->url);
                                    $cat = BPS_Redirects::categorize_url($r->url); ?>
                                    <li style="padding:10px 0;border-bottom:1px solid var(--bps-border)">
                                        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                                            <span class="bps-pill bps-pill-type" data-type="<?php echo esc_attr($cat['type']); ?>"><?php echo esc_html($cat['label']); ?></span>
                                            <code style="word-break:break-all"><?php echo esc_html($r->url); ?></code>
                                            <span class="bps-pill"><?php echo (int) $r->hits; ?>×</span>
                                        </div>
                                        <?php if ($suggested):
                                            $tcat = BPS_Redirects::categorize_url($suggested); ?>
                                            <div class="bps-card-meta" style="margin-top:4px;display:flex;align-items:center;gap:6px;flex-wrap:wrap">
                                                <span><?php esc_html_e('Suggested:', 'binaryph-ai-seo'); ?></span>
                                                <span class="bps-pill bps-pill-type" data-type="<?php echo esc_attr($tcat['type']); ?>"><?php echo esc_html($tcat['label']); ?></span>
                                                <code style="word-break:break-all"><?php echo esc_html($suggested); ?></code>
                                            </div>
                                        <?php endif; ?>
                                        <div style="margin-top:6px;display:flex;gap:6px;flex-wrap:wrap">
                                            <button type="button" class="bps-btn bps-btn-primary bps-redirect-quick"
                                                data-source="<?php echo esc_attr($r->url); ?>"
                                                data-suggested="<?php echo esc_attr($suggested); ?>">
                                                <?php echo $suggested
                                                    ? esc_html__('Redirect to suggestion', 'binaryph-ai-seo')
                                                    : esc_html__('Redirect this', 'binaryph-ai-seo'); ?>
                                            </button>
                                            <form method="post" style="display:inline">
                                                <?php wp_nonce_field('bps_redirect_delete_404', 'bps_redirect_nonce'); ?>
                                                <input type="hidden" name="id" value="<?php echo (int) $r->id; ?>">
                                                <button type="submit" name="bps_action" value="delete_404" class="bps-btn"><?php esc_html_e('Dismiss', 'binaryph-ai-seo'); ?></button>
                                            </form>
                                        </div>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                            <?php if ($hidden_count > 0): ?>
                                <p class="bps-card-meta" style="margin-top:10px">
                                    <?php
                                    /* translators: 1: number of 404s visible in the inline list, 2: total 404s in the log */
                                    $bps_overflow = __('Showing %1$d of %2$d. Use Review redirects above to handle the rest in one pass.', 'binaryph-ai-seo');
                                    echo esc_html(sprintf($bps_overflow, count($visible), (int) $bulk_404['total']));
                                    ?>
                                </p>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="bps-card" style="margin-top:24px">
                <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;margin-bottom:8px">
                    <h2 style="margin:0"><?php esc_html_e('Active redirects', 'binaryph-ai-seo'); ?></h2>
                    <?php if (!empty($redirects)): ?>
                        <button type="button" id="bps-redirects-export" class="bps-btn"
                            title="<?php esc_attr_e('Download every redirect (active + inactive) as a CSV file. Re-importable via Tools → Redirects CSV.', 'binaryph-ai-seo'); ?>">
                            <?php esc_html_e('Export CSV', 'binaryph-ai-seo'); ?>
                        </button>
                    <?php endif; ?>
                </div>
                <?php if (empty($redirects)): ?>
                    <?php BPS_Admin_UI::empty_state(
                        '<svg width="80" height="80" viewBox="0 0 80 80" fill="none" stroke="currentColor"><path d="M20 40h40M50 30l10 10-10 10" stroke-width="2"/></svg>',
                        __('No redirects yet', 'binaryph-ai-seo'),
                        __('Add your first redirect when you move or rename a page.', 'binaryph-ai-seo')
                    ); ?>
                <?php else: ?>
                    <div class="bps-redirects-toolbar">
                        <div class="bps-redirects-search">
                            <input type="search" id="bps-redirects-search" placeholder="<?php esc_attr_e('Search by source or target URL…', 'binaryph-ai-seo'); ?>"
                                aria-label="<?php esc_attr_e('Search redirects', 'binaryph-ai-seo'); ?>">
                            <span class="bps-card-meta" id="bps-redirects-count"><?php
                                /* translators: %d: total number of redirects in the table */
                                echo esc_html(sprintf(_n('%d redirect', '%d redirects', count($redirects), 'binaryph-ai-seo'), count($redirects)));
                            ?></span>
                        </div>
                        <div class="bps-redirects-bulk">
                            <select id="bps-redirects-bulk-action" aria-label="<?php esc_attr_e('Bulk action', 'binaryph-ai-seo'); ?>">
                                <option value=""><?php esc_html_e('Bulk action…', 'binaryph-ai-seo'); ?></option>
                                <option value="activate"><?php esc_html_e('Activate', 'binaryph-ai-seo'); ?></option>
                                <option value="deactivate"><?php esc_html_e('Deactivate', 'binaryph-ai-seo'); ?></option>
                                <option value="delete"><?php esc_html_e('Delete', 'binaryph-ai-seo'); ?></option>
                            </select>
                            <button type="button" id="bps-redirects-bulk-apply" class="bps-btn" disabled><?php esc_html_e('Apply', 'binaryph-ai-seo'); ?></button>
                            <span class="bps-card-meta" id="bps-redirects-selected">0 <?php esc_html_e('selected', 'binaryph-ai-seo'); ?></span>
                        </div>
                    </div>
                    <div class="bps-table-wrap">
                        <table class="bps-table bps-redirects-table">
                            <thead><tr>
                                <th class="bps-col-cb"><input type="checkbox" id="bps-redirects-selectall" aria-label="<?php esc_attr_e('Select all', 'binaryph-ai-seo'); ?>"></th>
                                <th><?php esc_html_e('Category', 'binaryph-ai-seo'); ?></th>
                                <th><?php esc_html_e('From', 'binaryph-ai-seo'); ?></th>
                                <th><?php esc_html_e('To', 'binaryph-ai-seo'); ?></th>
                                <th><?php esc_html_e('Code', 'binaryph-ai-seo'); ?></th>
                                <th><?php esc_html_e('Hits', 'binaryph-ai-seo'); ?></th>
                                <th><?php esc_html_e('Last hit', 'binaryph-ai-seo'); ?></th>
                                <th><?php esc_html_e('Status', 'binaryph-ai-seo'); ?></th>
                                <th></th>
                            </tr></thead>
                            <tbody>
                            <?php foreach ($redirects as $r):
                                $match_type = isset($r->match_type) && in_array($r->match_type, ['exact','contains','starts','ends','regex'], true) ? $r->match_type : 'exact';
                                $scat = ($match_type !== 'exact')
                                    ? ['type' => $match_type, 'label' => self::match_type_label($match_type)]
                                    : BPS_Redirects::categorize_url($r->source);
                                $tcat = BPS_Redirects::categorize_url($r->target);
                                $active = isset($r->active) ? (int) $r->active : 1;
                                $activate_at   = isset($r->activate_at)   ? (string) $r->activate_at   : '';
                                $deactivate_at = isset($r->deactivate_at) ? (string) $r->deactivate_at : '';
                                $ignore_case   = !empty($r->ignore_case) ? 1 : 0;
                                $last_hit      = !empty($r->last_hit) ? mysql2date(get_option('date_format'), $r->last_hit) : '';
                                // Search-haystack so the JS filter can match without re-walking each cell.
                                $haystack = strtolower($r->source . ' ' . $r->target . ' ' . $match_type);
                                ?>
                                <tr class="bps-redirect-row"
                                    data-id="<?php echo (int) $r->id; ?>"
                                    data-source="<?php echo esc_attr($r->source); ?>"
                                    data-target="<?php echo esc_attr($r->target); ?>"
                                    data-match-type="<?php echo esc_attr($match_type); ?>"
                                    data-ignore-case="<?php echo (int) $ignore_case; ?>"
                                    data-active="<?php echo (int) $active; ?>"
                                    data-activate-at="<?php echo esc_attr($activate_at); ?>"
                                    data-deactivate-at="<?php echo esc_attr($deactivate_at); ?>"
                                    data-code="<?php echo (int) $r->code; ?>"
                                    data-haystack="<?php echo esc_attr($haystack); ?>">
                                    <td class="bps-col-cb"><input type="checkbox" class="bps-redirect-cb" value="<?php echo (int) $r->id; ?>" aria-label="<?php esc_attr_e('Select redirect', 'binaryph-ai-seo'); ?>"></td>
                                    <td>
                                        <span class="bps-pill bps-pill-type" data-type="<?php echo esc_attr($scat['type']); ?>"><?php echo esc_html($scat['label']); ?></span>
                                        <?php if ($match_type === 'exact'): ?>
                                            <span class="bps-card-meta" aria-hidden="true">→</span>
                                            <span class="bps-pill bps-pill-type" data-type="<?php echo esc_attr($tcat['type']); ?>"><?php echo esc_html($tcat['label']); ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <code style="word-break:break-all"><?php echo esc_html($r->source); ?></code>
                                        <?php if ($ignore_case): ?>
                                            <span class="bps-card-meta" title="<?php esc_attr_e('Case-insensitive match', 'binaryph-ai-seo'); ?>">·&nbsp;<?php esc_html_e('Aa', 'binaryph-ai-seo'); ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td><code style="word-break:break-all"><?php echo esc_html($r->target); ?></code></td>
                                    <td><?php echo (int) $r->code; ?></td>
                                    <td><?php echo (int) $r->hits; ?></td>
                                    <td><span class="bps-card-meta"><?php echo $last_hit ? esc_html($last_hit) : esc_html__('—', 'binaryph-ai-seo'); ?></span></td>
                                    <td>
                                        <label class="bps-switch" title="<?php echo $active ? esc_attr__('Active — click to pause', 'binaryph-ai-seo') : esc_attr__('Paused — click to activate', 'binaryph-ai-seo'); ?>">
                                            <input type="checkbox" class="bps-redirect-active-toggle" data-id="<?php echo (int) $r->id; ?>" <?php checked($active, 1); ?>>
                                            <span class="bps-switch-slider"></span>
                                        </label>
                                        <?php if ($activate_at || $deactivate_at):
                                            $sched_bits = [];
                                            if ($activate_at)   $sched_bits[] = sprintf('%s %s', esc_html__('On:', 'binaryph-ai-seo'), esc_html(mysql2date('Y-m-d H:i', $activate_at)));
                                            if ($deactivate_at) $sched_bits[] = sprintf('%s %s', esc_html__('Off:', 'binaryph-ai-seo'), esc_html(mysql2date('Y-m-d H:i', $deactivate_at)));
                                            ?>
                                            <div class="bps-card-meta" style="font-size:11px;margin-top:2px">
                                                <?php echo wp_kses_post(implode('<br>', $sched_bits)); ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <button type="button" class="bps-btn bps-redirect-edit" data-id="<?php echo (int) $r->id; ?>"><?php esc_html_e('Edit', 'binaryph-ai-seo'); ?></button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <script>
        document.addEventListener('click', function(e){
            var btn = e.target.closest('.bps-redirect-quick');
            if (!btn) return;
            var src = document.getElementById('bps_red_source');
            var tgt = document.getElementById('bps_red_target');
            var mt  = document.getElementById('bps_red_match_type');
            var ic  = document.getElementById('bps_red_ignore_case');
            src.value = btn.dataset.source || '';
            // 404 fixes are always exact-match. If the user previously set match_type to
            // 'contains' or similar and didn't reset it, clicking "Redirect to suggestion"
            // would store a contains rule with the 404 URL as a substring — almost certainly
            // not what they intended. Force exact + no ignore_case for the safe default.
            if (mt) {
                mt.value = 'exact';
                mt.dispatchEvent(new Event('change', { bubbles: true })); // refresh placeholder
            }
            if (ic) ic.checked = false;
            // Pre-fill the suggested target when the suggester found a confident match;
            // user can still edit before submitting. Otherwise focus the target field.
            if (btn.dataset.suggested) {
                tgt.value = btn.dataset.suggested;
                tgt.focus();
                tgt.select();
            } else {
                tgt.focus();
            }
            src.scrollIntoView({ block: 'center', behavior: 'smooth' });
        });

        // 404 review-and-redirect: server computes suggestions for every 404 with a
        // confident slug match (≥60% similar_text). Modal lists them all with checkboxes,
        // sorted by confidence; user reviews, ticks the ones to apply, picks 301/302,
        // clicks Apply. Server validates each item again (defensive) and creates only
        // the checked rows. Every redirect is an explicit user decision.
        //
        // 404 noise cleanup: deletes existing log rows whose URL matches a bot-scan
        // pattern. Never creates redirects — pure cleanup.
        //
        // NOTE: this inline script runs during page parsing — BEFORE the footer-enqueued
        // bps-core.js defines window.BPS. So we attach click handlers immediately (the
        // button elements exist above this script) but only DEREFERENCE window.BPS inside
        // the click callbacks, which fire long after the footer scripts have loaded.
        // A top-level `if (!window.BPS) return;` would silently skip attaching the
        // handlers and the buttons would do nothing.
        (function () {
            var statusEl = document.getElementById('bps-404-bulk-status');
            function setStatus(msg) { if (statusEl) statusEl.textContent = msg; }
            function escHtml(s) {
                return String(s).replace(/[&<>"']/g, function (c) {
                    return { '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' }[c];
                });
            }
            function confidenceClass(score) {
                if (score >= 85) return 'bps-conf-high';
                if (score >= 75) return 'bps-conf-mid';
                return 'bps-conf-low';
            }

            // ---------- Review redirects modal ----------
            var reviewBtn = document.getElementById('bps-404-review');
            if (reviewBtn) reviewBtn.addEventListener('click', function () {
                reviewBtn.disabled = true;
                setStatus('Computing suggestions…');
                BPS.rest('/redirects/preview-suggestions').then(function (res) {
                    setStatus('');
                    reviewBtn.disabled = false;
                    res = res || {};
                    var sugs = res.suggestions || [];
                    var meta = {
                        scanned: parseInt(res.scanned || 0, 10),
                        total: parseInt(res.total_unresolved || 0, 10),
                        cap: parseInt(res.cap || 0, 10),
                    };
                    if (!sugs.length) {
                        if (meta.total === 0) {
                            BPS.toast('No unresolved 404s.', 'info', 4000);
                        } else if (meta.scanned < meta.total) {
                            BPS.toast('Scanned the top ' + meta.scanned + ' of ' + meta.total + ' 404s — none had a confident slug match. Use the per-row buttons for manual review.', 'info', 7000);
                        } else {
                            BPS.toast('No high-confidence suggestions found across all ' + meta.total + ' unresolved 404s. Use the per-row buttons for manual review.', 'info', 7000);
                        }
                        return;
                    }
                    openReviewModal(sugs, meta);
                }).catch(function (err) {
                    setStatus('');
                    reviewBtn.disabled = false;
                    BPS.toast((err && err.message) || 'Could not compute suggestions', 'error');
                });
            });

            function openReviewModal(suggestions, meta) {
                // Build modal body. Compact layout: sticky controls header + scrollable
                // checkbox list + footer with running count and apply button.
                var bodyEl = document.createElement('div');
                bodyEl.className = 'bps-review-modal';

                // Single source-of-truth row renderer so the initial render and the
                // sort-toggle re-render produce identical markup. Avoids drift between
                // the two when columns get added/changed.
                function renderRow(s, i, isChecked) {
                    var conf = confidenceClass(s.similarity);
                    var icon = s.similarity >= 85 ? '✓' : (s.similarity >= 75 ? '·' : '⚠');
                    var typeLabel = s.type_label || '';
                    var typeKey = s.type || '';
                    return ''
                        + '<label class="bps-review-row" data-i="' + i + '">'
                        +   '<input type="checkbox" class="bps-review-cb"' + (isChecked ? ' checked' : '') + ' data-i="' + i + '">'
                        +   '<span class="bps-pill bps-pill-type bps-review-type" data-type="' + escHtml(typeKey) + '">' + escHtml(typeLabel) + '</span>'
                        +   '<span class="bps-review-source" title="' + escHtml(s.url) + '">' + escHtml(s.url) + '</span>'
                        +   '<span class="bps-review-arrow" aria-hidden="true">→</span>'
                        +   '<span class="bps-review-target" title="' + escHtml(s.target) + '">' + escHtml(s.target) + '</span>'
                        +   '<span class="bps-review-conf ' + conf + '">' + icon + ' ' + s.similarity + '%</span>'
                        +   (s.hits > 1 ? '<span class="bps-review-hits">' + s.hits + '×</span>' : '<span class="bps-review-hits"></span>')
                        + '</label>';
                }

                var rows = suggestions.map(function (s, i) {
                    return renderRow(s, i, s.similarity >= 75);
                }).join('');

                var preCheckedCount = suggestions.filter(function (s) { return s.similarity >= 75; }).length;

                // Coverage banner: when the cap was hit AND there are more unresolved
                // 404s than we scanned, tell the user explicitly. Otherwise stay quiet.
                var coverageBanner = '';
                if (meta && meta.scanned < meta.total) {
                    var noSugs = meta.scanned - suggestions.length;
                    coverageBanner = '<div class="bps-review-coverage">'
                        + '<strong>Showing ' + suggestions.length + ' suggestions</strong> from the top '
                        + meta.scanned + ' (of ' + meta.total + ' unresolved 404s, sorted by hits). '
                        + (noSugs > 0 ? noSugs + ' scanned URLs had no confident slug match. ' : '')
                        + 'After applying, run <em>Review redirects</em> again to scan the next ' + (meta.total - meta.scanned) + '.'
                        + '</div>';
                } else if (meta && suggestions.length < meta.total) {
                    coverageBanner = '<div class="bps-review-coverage">'
                        + '<strong>' + suggestions.length + ' suggestions</strong> across all ' + meta.total + ' unresolved 404s. '
                        + 'The remaining ' + (meta.total - suggestions.length) + ' had no confident slug match — use the per-row buttons for manual review.'
                        + '</div>';
                }

                bodyEl.innerHTML = ''
                    + coverageBanner
                    + '<div class="bps-review-controls">'
                    +   '<label class="bps-review-selectall"><input type="checkbox" id="bps-review-selectall"> Select all</label>'
                    +   '<div class="bps-review-sort">'
                    +     '<span class="bps-card-meta">Sort:</span>'
                    +     '<label><input type="radio" name="bps-review-sort" value="confidence" checked> Confidence</label>'
                    +     '<label><input type="radio" name="bps-review-sort" value="hits"> Hits</label>'
                    +   '</div>'
                    +   '<div class="bps-review-code">'
                    +     '<span class="bps-card-meta" title="301 = permanent (cached by browsers ~1 year). 302 = temporary (re-checked daily, easy to roll back if a redirect turns out wrong).">Type:</span>'
                    +     '<label><input type="radio" name="bps-review-code" value="301" checked> 301 permanent</label>'
                    +     '<label><input type="radio" name="bps-review-code" value="302"> 302 temporary</label>'
                    +   '</div>'
                    + '</div>'
                    + '<div class="bps-review-legend">'
                    +   '<span class="bps-card-meta">≥85% pre-checked  ·  60–74% needs review (unchecked)  ·  ⚠ low confidence</span>'
                    + '</div>'
                    + '<div class="bps-review-list" id="bps-review-list">' + rows + '</div>'
                    + '<div class="bps-review-footer">'
                    +   '<span id="bps-review-count" class="bps-card-meta">' + preCheckedCount + ' of ' + suggestions.length + ' selected</span>'
                    + '</div>';

                var modalRef = BPS.modal({
                    title: 'Review ' + suggestions.length + ' suggested redirects',
                    body: bodyEl,
                    okLabel: 'Apply ' + preCheckedCount + ' redirects',
                    cancelLabel: 'Cancel',
                    onOk: function (close) {
                        var code = parseInt(bodyEl.querySelector('input[name="bps-review-code"]:checked').value, 10);
                        if (![301, 302].includes(code)) code = 301;
                        var picked = [];
                        bodyEl.querySelectorAll('.bps-review-cb:checked').forEach(function (cb) {
                            var s = suggestions[parseInt(cb.dataset.i, 10)];
                            if (s) picked.push({ source: s.url, target: s.target });
                        });
                        if (picked.length === 0) {
                            BPS.toast('Nothing selected — pick at least one row or click Cancel.', 'info');
                            return;
                        }
                        close(true);
                        applySelection(picked, code);
                    },
                });

                // Wire interactions.
                var listEl = bodyEl.querySelector('#bps-review-list');
                var countEl = bodyEl.querySelector('#bps-review-count');
                var selectAllCb = bodyEl.querySelector('#bps-review-selectall');
                var okBtn = modalRef.el.querySelector('.bps-modal-ok');

                function refreshCount() {
                    var checked = bodyEl.querySelectorAll('.bps-review-cb:checked').length;
                    var total = suggestions.length;
                    countEl.textContent = checked + ' of ' + total + ' selected';
                    if (okBtn) okBtn.textContent = checked === 0 ? 'Apply' : ('Apply ' + checked + ' redirect' + (checked === 1 ? '' : 's'));
                    if (selectAllCb) {
                        selectAllCb.checked = checked === total && total > 0;
                        selectAllCb.indeterminate = checked > 0 && checked < total;
                    }
                }

                listEl.addEventListener('change', function (e) {
                    if (e.target.classList.contains('bps-review-cb')) refreshCount();
                });

                if (selectAllCb) selectAllCb.addEventListener('change', function () {
                    var on = selectAllCb.checked;
                    bodyEl.querySelectorAll('.bps-review-cb').forEach(function (cb) { cb.checked = on; });
                    refreshCount();
                });

                bodyEl.querySelectorAll('input[name="bps-review-sort"]').forEach(function (radio) {
                    radio.addEventListener('change', function () {
                        var by = radio.value;
                        // Capture currently-checked indices BEFORE re-rendering so we
                        // can restore checks after the rows shuffle.
                        var checkedIdx = {};
                        bodyEl.querySelectorAll('.bps-review-cb:checked').forEach(function (cb) {
                            checkedIdx[parseInt(cb.dataset.i, 10)] = true;
                        });
                        var ordered = suggestions.map(function (s, i) { return { s: s, i: i }; });
                        ordered.sort(function (a, b) {
                            if (by === 'hits') {
                                if (a.s.hits !== b.s.hits) return b.s.hits - a.s.hits;
                                return b.s.similarity - a.s.similarity;
                            }
                            if (a.s.similarity !== b.s.similarity) return b.s.similarity - a.s.similarity;
                            return b.s.hits - a.s.hits;
                        });
                        listEl.innerHTML = ordered.map(function (item) {
                            return renderRow(item.s, item.i, !!checkedIdx[item.i]);
                        }).join('');
                    });
                });

                refreshCount();
            }

            function applySelection(items, code) {
                setStatus('Applying ' + items.length + ' redirects…');
                BPS.rest('/redirects/apply-selected', { method: 'POST', data: { items: items, code: code } })
                    .then(function (res) {
                        var created = (res && res.created) || 0;
                        var skipped = (res && res.skipped) || 0;
                        var msg = 'Created ' + created + ' redirect' + (created === 1 ? '' : 's') + ' (' + code + ')';
                        if (skipped > 0) msg += ', ' + skipped + ' skipped (already redirected or self-loop)';
                        BPS.toast(msg, 'success', 6000);
                        setTimeout(function () { window.location.reload(); }, 1500);
                    })
                    .catch(function (err) {
                        setStatus('');
                        BPS.toast((err && err.message) || 'Apply failed', 'error');
                    });
            }

            // ---------- Noise cleanup ----------
            var noiseBtn = document.getElementById('bps-404-clean-noise');
            if (noiseBtn) noiseBtn.addEventListener('click', function () {
                BPS.modal({
                    title: 'Clear bot-scan noise from the 404 log?',
                    body: '<p>This deletes 404 entries whose URL matches a known attack / scanner pattern (/.env, /wp-config.bak, /xmlrpc.php, etc.). Real 404s from missing pages are not touched.</p>',
                    okLabel: 'Clear noise',
                    cancelLabel: 'Cancel',
                    onOk: function (close) {
                        close(true);
                        noiseBtn.disabled = true;
                        setStatus('Scanning…');
                        BPS.rest('/redirects/clean-noise', { method: 'POST' })
                            .then(function (res) {
                                BPS.toast('Removed ' + (res.deleted || 0) + ' noise entries from ' + (res.scanned || 0) + ' scanned.', 'success', 5000);
                                setTimeout(function () { window.location.reload(); }, 1200);
                            })
                            .catch(function (err) {
                                BPS.toast((err && err.message) || 'Cleanup failed', 'error');
                                noiseBtn.disabled = false;
                            });
                    },
                });
            });

            // ---------- Add-form: 410/451 hide target requirement ----------
            // Maintenance codes don't need a destination URL. Toggle the `required`
            // attribute and the visual hint so the form's HTML5 validation matches.
            var codeSel = document.getElementById('bps_red_code');
            var tgtInput = document.getElementById('bps_red_target');
            var tgtHint = document.getElementById('bps_red_target_hint');
            function syncTargetRequired() {
                if (!codeSel || !tgtInput) return;
                var c = parseInt(codeSel.value, 10);
                var maintenance = (c === 410 || c === 451);
                tgtInput.required = !maintenance;
                tgtInput.disabled = maintenance;
                if (tgtHint) tgtHint.style.display = maintenance ? 'block' : 'none';
            }
            if (codeSel) {
                codeSel.addEventListener('change', syncTargetRequired);
                syncTargetRequired();
            }

            // ---------- Add-form: dynamic source placeholder ----------
            // The same input means different things per match type. A static placeholder
            // pegged to "exact" misleads users on Contains / Starts / Ends / Regex. Update
            // the placeholder live so users see the right hint inline.
            var matchSel = document.getElementById('bps_red_match_type');
            var srcInput = document.getElementById('bps_red_source');
            var placeholders = {
                exact:    '/old-page/',
                contains: 'oranges',
                starts:   '/category/old/',
                ends:     '.html',
                regex:    '^/blog/(.+)$'
            };
            function syncSourcePlaceholder() {
                if (!matchSel || !srcInput) return;
                srcInput.placeholder = placeholders[matchSel.value] || '/old-page/';
            }
            if (matchSel) {
                matchSel.addEventListener('change', syncSourcePlaceholder);
                syncSourcePlaceholder();
            }

            // ---------- Active redirects: search, bulk actions, edit modal, toggle, export ----------
            var tableBody = document.querySelector('.bps-redirects-table tbody');
            var searchInput = document.getElementById('bps-redirects-search');
            var countLabel = document.getElementById('bps-redirects-count');
            var bulkSel = document.getElementById('bps-redirects-bulk-action');
            var bulkApply = document.getElementById('bps-redirects-bulk-apply');
            var selectAll = document.getElementById('bps-redirects-selectall');
            var selectedLabel = document.getElementById('bps-redirects-selected');
            var exportBtn = document.getElementById('bps-redirects-export');

            function getRows() { return tableBody ? Array.prototype.slice.call(tableBody.querySelectorAll('tr.bps-redirect-row')) : []; }

            function refreshSelected() {
                var rows = getRows();
                var checked = rows.filter(function (r) {
                    var cb = r.querySelector('.bps-redirect-cb');
                    return cb && cb.checked && r.style.display !== 'none';
                });
                if (selectedLabel) selectedLabel.textContent = checked.length + ' <?php echo esc_js(__('selected', 'binaryph-ai-seo')); ?>';
                if (bulkApply) bulkApply.disabled = !(checked.length > 0 && bulkSel && bulkSel.value);
                if (selectAll) {
                    var visible = rows.filter(function (r) { return r.style.display !== 'none'; });
                    selectAll.checked = visible.length > 0 && checked.length === visible.length;
                    selectAll.indeterminate = checked.length > 0 && checked.length < visible.length;
                }
            }

            // Client-side search filter — instant, no REST round-trip. Hides rows whose
            // pre-rendered `data-haystack` (lowercased "source target match_type") doesn't
            // include the search term. Selected-but-hidden rows stay checked so the count
            // doesn't lie, but they're excluded from bulk actions.
            if (searchInput) {
                searchInput.addEventListener('input', function () {
                    var q = (searchInput.value || '').trim().toLowerCase();
                    var rows = getRows();
                    var visible = 0;
                    rows.forEach(function (r) {
                        var hay = r.dataset.haystack || '';
                        var match = !q || hay.indexOf(q) !== -1;
                        r.style.display = match ? '' : 'none';
                        if (match) visible++;
                    });
                    if (countLabel) countLabel.textContent = q
                        ? (visible + ' <?php echo esc_js(__('match', 'binaryph-ai-seo')); ?>' + (visible === 1 ? '' : 'es'))
                        : (rows.length + ' <?php echo esc_js(__('redirects', 'binaryph-ai-seo')); ?>');
                    refreshSelected();
                });
            }

            if (selectAll) {
                selectAll.addEventListener('change', function () {
                    var on = selectAll.checked;
                    getRows().forEach(function (r) {
                        if (r.style.display === 'none') return;
                        var cb = r.querySelector('.bps-redirect-cb');
                        if (cb) cb.checked = on;
                    });
                    refreshSelected();
                });
            }

            if (tableBody) {
                tableBody.addEventListener('change', function (e) {
                    if (e.target.classList.contains('bps-redirect-cb')) refreshSelected();
                });
            }
            if (bulkSel) bulkSel.addEventListener('change', refreshSelected);

            // Bulk apply: collect checked-and-visible row ids, confirm destructive actions,
            // hit /redirects/bulk-action, reload on success. We avoid optimistic DOM removal
            // because the row markup carries a lot of derived state (status switch, schedule
            // text, etc.) — easier to just reload than reconstruct.
            if (bulkApply) {
                bulkApply.addEventListener('click', function () {
                    var action = bulkSel && bulkSel.value;
                    if (!action) return;
                    var ids = getRows().filter(function (r) {
                        if (r.style.display === 'none') return false;
                        var cb = r.querySelector('.bps-redirect-cb');
                        return cb && cb.checked;
                    }).map(function (r) { return parseInt(r.dataset.id, 10); }).filter(Boolean);
                    if (!ids.length) return;
                    var doIt = function () {
                        bulkApply.disabled = true;
                        BPS.rest('/redirects/bulk-action', { method: 'POST', data: { action: action, ids: ids } })
                            .then(function (res) {
                                BPS.toast(action + ': ' + (res.count || 0) + ' redirect(s)', 'success', 4000);
                                setTimeout(function () { window.location.reload(); }, 800);
                            })
                            .catch(function (err) {
                                bulkApply.disabled = false;
                                BPS.toast((err && err.message) || 'Bulk action failed', 'error');
                            });
                    };
                    if (action === 'delete') {
                        BPS.modal({
                            title: 'Delete ' + ids.length + ' redirect(s)?',
                            body: '<p>This cannot be undone. Visitors hitting these source URLs will get a 404 again.</p>',
                            okLabel: 'Delete',
                            cancelLabel: 'Cancel',
                            onOk: function (close) { close(true); doIt(); },
                        });
                    } else {
                        doIt();
                    }
                });
            }

            // Per-row Active switch — single-click toggle, persists immediately.
            if (tableBody) {
                tableBody.addEventListener('change', function (e) {
                    if (!e.target.classList.contains('bps-redirect-active-toggle')) return;
                    var input = e.target;
                    var id = parseInt(input.dataset.id, 10);
                    if (!id) return;
                    var newActive = input.checked ? 1 : 0;
                    input.disabled = true;
                    BPS.rest('/redirects/update', { method: 'POST', data: { id: id, data: { active: newActive } } })
                        .then(function () {
                            input.disabled = false;
                            var row = input.closest('tr.bps-redirect-row');
                            // Update row's data-active so next bulk filter sees fresh state,
                            // and refresh the switch tooltip — it was server-rendered with
                            // the old state and would stay stale forever otherwise.
                            if (row) row.dataset.active = String(newActive);
                            var lab = input.closest('.bps-switch');
                            if (lab) {
                                lab.title = newActive
                                    ? '<?php echo esc_js(__('Active — click to pause', 'binaryph-ai-seo')); ?>'
                                    : '<?php echo esc_js(__('Paused — click to activate', 'binaryph-ai-seo')); ?>';
                            }
                            BPS.toast(newActive ? 'Activated' : 'Deactivated', 'success', 2500);
                        })
                        .catch(function (err) {
                            input.checked = !newActive;
                            input.disabled = false;
                            BPS.toast((err && err.message) || 'Could not update', 'error');
                        });
                });
            }

            // Edit modal — pre-fills from row dataset so we don't need an extra REST call.
            // The match-type select drives whether ignore_case is meaningful; for now we
            // expose all fields and let the user see what they're editing.
            function openEditModal(row) {
                var bodyEl = document.createElement('div');
                bodyEl.className = 'bps-edit-modal';
                bodyEl.innerHTML = ''
                    + '<div class="bps-form-row">'
                    +   '<label>Source</label>'
                    +   '<input type="text" id="bps-edit-source" class="bps-input" value="">'
                    + '</div>'
                    + '<div class="bps-form-row bps-form-row-split">'
                    +   '<div>'
                    +     '<label>Match type</label>'
                    +     '<select id="bps-edit-match-type" class="bps-input">'
                    +       '<option value="exact">Exact</option>'
                    +       '<option value="contains">Contains</option>'
                    +       '<option value="starts">Starts with</option>'
                    +       '<option value="ends">Ends with</option>'
                    +       '<option value="regex">Regex</option>'
                    +     '</select>'
                    +   '</div>'
                    +   '<div>'
                    +     '<label class="bps-checkbox-row"><input type="checkbox" id="bps-edit-ignore-case"> Ignore case</label>'
                    +   '</div>'
                    + '</div>'
                    + '<div class="bps-form-row">'
                    +   '<label>Target</label>'
                    +   '<input type="text" id="bps-edit-target" class="bps-input" value="">'
                    + '</div>'
                    + '<div class="bps-form-row bps-form-row-split">'
                    +   '<div>'
                    +     '<label>Code</label>'
                    +     '<select id="bps-edit-code" class="bps-input">'
                    +       '<option value="301">301 — permanent</option>'
                    +       '<option value="302">302 — temporary</option>'
                    +       '<option value="307">307 — temporary (preserves method)</option>'
                    +       '<option value="410">410 — content deleted</option>'
                    +       '<option value="451">451 — unavailable for legal reasons</option>'
                    +     '</select>'
                    +   '</div>'
                    +   '<div>'
                    +     '<label class="bps-checkbox-row"><input type="checkbox" id="bps-edit-active"> Active</label>'
                    +   '</div>'
                    + '</div>'
                    + '<div class="bps-form-row bps-form-row-split">'
                    +   '<div><label>Activate at</label><input type="datetime-local" id="bps-edit-activate-at" class="bps-input"></div>'
                    +   '<div><label>Deactivate at</label><input type="datetime-local" id="bps-edit-deactivate-at" class="bps-input"></div>'
                    + '</div>';

                // Convert UTC mysql datetime back to a datetime-local-friendly string in
                // site time so the input shows what the user expects.
                function utcToLocalInput(utcStr) {
                    if (!utcStr) return '';
                    // The server already passed it through mysql2date in a wider format for
                    // the schedule-meta line, but the data attribute is raw UTC. We treat
                    // it as UTC and shift to the local timezone for display.
                    var safe = utcStr.replace(' ', 'T') + 'Z';
                    var d = new Date(safe);
                    if (isNaN(d.getTime())) return '';
                    var pad = function (n) { return n < 10 ? '0' + n : '' + n; };
                    return d.getFullYear() + '-' + pad(d.getMonth()+1) + '-' + pad(d.getDate())
                        + 'T' + pad(d.getHours()) + ':' + pad(d.getMinutes());
                }
                function localInputToUtcMysql(local) {
                    if (!local) return null;
                    var d = new Date(local);
                    if (isNaN(d.getTime())) return null;
                    var pad = function (n) { return n < 10 ? '0' + n : '' + n; };
                    return d.getUTCFullYear() + '-' + pad(d.getUTCMonth()+1) + '-' + pad(d.getUTCDate())
                        + ' ' + pad(d.getUTCHours()) + ':' + pad(d.getUTCMinutes()) + ':' + pad(d.getUTCSeconds());
                }

                bodyEl.querySelector('#bps-edit-source').value = row.dataset.source || '';
                bodyEl.querySelector('#bps-edit-target').value = row.dataset.target || '';
                bodyEl.querySelector('#bps-edit-match-type').value = row.dataset.matchType || 'exact';
                bodyEl.querySelector('#bps-edit-ignore-case').checked = row.dataset.ignoreCase === '1';
                bodyEl.querySelector('#bps-edit-active').checked = row.dataset.active === '1';
                bodyEl.querySelector('#bps-edit-code').value = row.dataset.code || '301';
                bodyEl.querySelector('#bps-edit-activate-at').value = utcToLocalInput(row.dataset.activateAt);
                bodyEl.querySelector('#bps-edit-deactivate-at').value = utcToLocalInput(row.dataset.deactivateAt);

                BPS.modal({
                    title: 'Edit redirect',
                    body: bodyEl,
                    okLabel: 'Save changes',
                    cancelLabel: 'Cancel',
                    onOk: function (close) {
                        var data = {
                            source: bodyEl.querySelector('#bps-edit-source').value,
                            target: bodyEl.querySelector('#bps-edit-target').value,
                            match_type: bodyEl.querySelector('#bps-edit-match-type').value,
                            ignore_case: bodyEl.querySelector('#bps-edit-ignore-case').checked ? 1 : 0,
                            active: bodyEl.querySelector('#bps-edit-active').checked ? 1 : 0,
                            code: parseInt(bodyEl.querySelector('#bps-edit-code').value, 10),
                            activate_at: localInputToUtcMysql(bodyEl.querySelector('#bps-edit-activate-at').value),
                            deactivate_at: localInputToUtcMysql(bodyEl.querySelector('#bps-edit-deactivate-at').value),
                        };
                        var id = parseInt(row.dataset.id, 10);
                        BPS.rest('/redirects/update', { method: 'POST', data: { id: id, data: data } })
                            .then(function () {
                                close(true);
                                BPS.toast('Redirect updated', 'success', 3000);
                                setTimeout(function () { window.location.reload(); }, 800);
                            })
                            .catch(function (err) {
                                BPS.toast((err && err.message) || 'Could not save', 'error');
                            });
                    },
                });
            }

            if (tableBody) {
                tableBody.addEventListener('click', function (e) {
                    var btn = e.target.closest('.bps-redirect-edit');
                    if (!btn) return;
                    var row = btn.closest('tr.bps-redirect-row');
                    if (row) openEditModal(row);
                });
            }

            // CSV export — direct navigation to the GET endpoint with the WP-Nonce param.
            // wp_rest expects either an X-WP-Nonce header or the `_wpnonce` query arg; the
            // latter is what works for a direct download click.
            if (exportBtn) {
                exportBtn.addEventListener('click', function () {
                    var url = (window.bpsCore && window.bpsCore.rest_url ? window.bpsCore.rest_url : '/wp-json/bps/v1/')
                        + 'redirects/export-csv?_wpnonce=' + encodeURIComponent(window.bpsCore.nonce);
                    window.location.href = url;
                });
            }
        })();
        </script>
        <?php
    }

    /**
     * Translates a match_type machine key to its display label. Used when rendering rows
     * in the active-redirects table — non-exact rows get a match-type pill instead of a
     * URL category pill (the URL pattern doesn't apply to a substring/regex needle).
     */
    private static function match_type_label($type) {
        switch ($type) {
            case 'contains': return __('Contains', 'binaryph-ai-seo');
            case 'starts':   return __('Starts with', 'binaryph-ai-seo');
            case 'ends':     return __('Ends with', 'binaryph-ai-seo');
            case 'regex':    return __('Regex', 'binaryph-ai-seo');
        }
        return __('Exact', 'binaryph-ai-seo');
    }

    /**
     * Converts a `datetime-local`-style form value (e.g. "2026-12-31T18:30") into a
     * UTC MySQL DATETIME string, treating the input as site-timezone-local. Returns null
     * when the input is empty or unparseable. We store activate_at / deactivate_at in UTC
     * because effective_active_sql() compares against UTC_TIMESTAMP() — keeps the gating
     * timezone-shift-proof.
     */
    private static function form_datetime_to_utc_mysql($value) {
        $value = trim((string) $value);
        if ($value === '') return null;
        // Accept both "2026-12-31T18:30" (datetime-local) and "2026-12-31 18:30" (paste).
        $value = str_replace('T', ' ', $value);
        try {
            $tz = wp_timezone();
            $dt = new DateTime($value, $tz);
            $dt->setTimezone(new DateTimeZone('UTC'));
            return $dt->format('Y-m-d H:i:s');
        } catch (Exception $e) {
            return null;
        }
    }

    private static function handle_post() {
        if (empty($_POST['bps_redirect_nonce'])) return;
        if (!BPS_Capabilities::user_can()) return;

        $action = isset($_POST['bps_action']) ? sanitize_key(wp_unslash($_POST['bps_action'])) : '';
        if ($action === 'add' && wp_verify_nonce(sanitize_key(wp_unslash($_POST['bps_redirect_nonce'])), 'bps_redirect_add')) {
            $src = sanitize_text_field(wp_unslash($_POST['source'] ?? ''));
            $tgt = sanitize_text_field(wp_unslash($_POST['target'] ?? ''));
            $code = isset($_POST['code']) ? absint(wp_unslash($_POST['code'])) : 301;
            $match_type = sanitize_key(wp_unslash($_POST['match_type'] ?? 'exact'));
            if (!in_array($match_type, BPS_Redirects::MATCH_TYPES, true)) $match_type = 'exact';
            $ignore_case = !empty($_POST['ignore_case']) ? 1 : 0;
            $active      = !empty($_POST['active']) ? 1 : 0;
            // Schedule fields. Empty means "no schedule". sanitize_text_field happens at
            // the boundary even though form_datetime_to_utc_mysql() ultimately validates via
            // DateTime — keeping the sniffer happy and the input layer defensive.
            $activate_at   = self::form_datetime_to_utc_mysql(sanitize_text_field(wp_unslash($_POST['activate_at']   ?? '')));
            $deactivate_at = self::form_datetime_to_utc_mysql(sanitize_text_field(wp_unslash($_POST['deactivate_at'] ?? '')));
            // Target is required for redirect codes (301/302/307); not for maintenance codes (410/451).
            $is_maintenance = in_array($code, [410, 451], true);
            if ($src && ($tgt || $is_maintenance)) {
                $ok = BPS_Redirects::add($src, $tgt, [
                    'code'          => $code,
                    'match_type'    => $match_type,
                    'ignore_case'   => $ignore_case,
                    'active'        => $active,
                    'activate_at'   => $activate_at,
                    'deactivate_at' => $deactivate_at,
                ]);
                if ($ok) {
                    add_settings_error('bps', 'bps_redirect', __('Redirect added.', 'binaryph-ai-seo'), 'updated');
                } else {
                    // The most common reasons add() returns false: homepage/system-path
                    // source guard, or a duplicate source (the DB enforces unique sources
                    // across all match types — two rules with the same source would be
                    // ambiguous since only one could ever fire).
                    add_settings_error('bps', 'bps_redirect_failed', __('Could not add redirect. Each source must be unique, and the homepage or WordPress system paths cannot be redirected.', 'binaryph-ai-seo'), 'error');
                }
            }
        }
        if ($action === 'delete' && wp_verify_nonce(sanitize_key(wp_unslash($_POST['bps_redirect_nonce'])), 'bps_redirect_delete')) {
            $id = isset($_POST['id']) ? absint(wp_unslash($_POST['id'])) : 0;
            if ($id) BPS_Redirects::delete($id);
        }
        if ($action === 'delete_404' && wp_verify_nonce(sanitize_key(wp_unslash($_POST['bps_redirect_nonce'])), 'bps_redirect_delete_404')) {
            $id = isset($_POST['id']) ? absint(wp_unslash($_POST['id'])) : 0;
            if ($id) BPS_Redirects::delete_404($id);
        }
        if ($action === 'clear_404s' && wp_verify_nonce(sanitize_key(wp_unslash($_POST['bps_redirect_nonce'])), 'bps_redirect_clear404')) {
            BPS_Redirects::clear_404s();
            add_settings_error('bps', 'bps_404_cleared', __('404 log cleared.', 'binaryph-ai-seo'), 'updated');
        }
    }
}
