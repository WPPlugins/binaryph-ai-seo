<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Page_Redirects {
    public static function render() {
        if (!BPS_Capabilities::user_can()) wp_die(esc_html__('Insufficient permissions.', 'binaryph-ai-seo'));
        self::render_notice_from_query();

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
        <?php // Page behavior lives in assets/js/pages/redirects.js (auto-enqueued by slug). ?>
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

    /**
     * POST handler, hooked on admin_init (POST → redirect → GET): processing inside
     * render() meant F5 after "Add redirect"/"Dismiss" re-submitted the form. The
     * outcome travels as a ?bps_notice= code that render() maps back to a notice.
     */
    public static function handle_post() {
        if (empty($_POST['bps_redirect_nonce'])) return;
        if (!BPS_Capabilities::user_can()) return;
        $notice = '';

        $action = isset($_POST['bps_action']) ? sanitize_key(wp_unslash($_POST['bps_action'])) : '';
        if ($action === 'add' && wp_verify_nonce(sanitize_key(wp_unslash($_POST['bps_redirect_nonce'])), 'bps_redirect_add')) {
            $code = isset($_POST['code']) ? absint(wp_unslash($_POST['code'])) : 301;
            $match_type = sanitize_key(wp_unslash($_POST['match_type'] ?? 'exact'));
            if (!in_array($match_type, BPS_Redirects::MATCH_TYPES, true)) $match_type = 'exact';
            // Shared redirect sanitizer: sanitize_text_field() stripped %XX octets (breaking
            // percent-encoded paths) and mangled regex syntax like (?<name>…).
            $src = BPS_Redirects::sanitize_path_or_url(wp_unslash($_POST['source'] ?? ''), $match_type); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by BPS_Redirects::sanitize_path_or_url().
            $tgt = BPS_Redirects::sanitize_path_or_url(wp_unslash($_POST['target'] ?? '')); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by BPS_Redirects::sanitize_path_or_url().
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
                // The failure branch's most common causes: homepage/system-path source
                // guard, or a duplicate source (the DB enforces unique sources across
                // all match types — two rules with the same source would be ambiguous
                // since only one could ever fire).
                $notice = $ok ? 'added' : 'add_failed';
            }
        }
        if ($action === 'delete' && wp_verify_nonce(sanitize_key(wp_unslash($_POST['bps_redirect_nonce'])), 'bps_redirect_delete')) {
            $id = isset($_POST['id']) ? absint(wp_unslash($_POST['id'])) : 0;
            if ($id) {
                BPS_Redirects::delete($id);
                $notice = 'deleted';
            }
        }
        if ($action === 'delete_404' && wp_verify_nonce(sanitize_key(wp_unslash($_POST['bps_redirect_nonce'])), 'bps_redirect_delete_404')) {
            $id = isset($_POST['id']) ? absint(wp_unslash($_POST['id'])) : 0;
            if ($id) {
                BPS_Redirects::delete_404($id);
                $notice = 'dismissed';
            }
        }
        if ($action === 'clear_404s' && wp_verify_nonce(sanitize_key(wp_unslash($_POST['bps_redirect_nonce'])), 'bps_redirect_clear404')) {
            BPS_Redirects::clear_404s();
            $notice = 'cleared404';
        }

        // Only redirect when one of OUR actions actually ran. This hook fires on every
        // admin_init; a foreign form that happens to carry a bps_redirect_nonce field
        // (or a failed nonce) must fall through untouched, not get hijacked to our page.
        if ($notice === '') return;
        wp_safe_redirect(add_query_arg('bps_notice', $notice, admin_url('admin.php?page=binaryph-seo-redirects')));
        exit;
    }

    /** Maps the post-redirect ?bps_notice= code back to a rendered notice. */
    private static function render_notice_from_query() {
        $code = isset($_GET['bps_notice']) ? sanitize_key(wp_unslash($_GET['bps_notice'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only notice code from our own PRG redirect.
        if ($code === '') return;
        $map = [
            'added'      => [__('Redirect added.', 'binaryph-ai-seo'), 'updated'],
            'add_failed' => [__('Could not add redirect. Each source must be unique, and the homepage or WordPress system paths cannot be redirected.', 'binaryph-ai-seo'), 'error'],
            'deleted'    => [__('Redirect deleted.', 'binaryph-ai-seo'), 'updated'],
            'dismissed'  => [__('404 entry dismissed.', 'binaryph-ai-seo'), 'updated'],
            'cleared404' => [__('404 log cleared.', 'binaryph-ai-seo'), 'updated'],
        ];
        if (isset($map[$code])) {
            add_settings_error('bps', 'bps_redirect_' . $code, $map[$code][0], $map[$code][1]);
        }
    }
}
