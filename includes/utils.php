<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

/**
 * Returns posts of $post_type that are missing key SEO data, optionally only those with focus keyword set.
 * Uses the primary SEO adapter to determine what fields to check.
 *
 * In dry-run mode, staged `_bps_proposed_*` values count as present - otherwise the daily
 * cron re-generates (and re-bills) the exact same posts every run while dry-run is on.
 * Bounded to $limit rows so a 100k-post site can't blow memory hydrating full post objects.
 * @param bool $include_existing
 * @param int $limit
 * @param string $order
 * @param string $post_type
 * @param list<string>|bool $strict_all_seo
 * @return array<int, WP_Post>
 */
function binaryph_ai_seo_get_posts_without_keywords($post_type = 'post', $include_existing = false, $strict_all_seo = false, $limit = 2000, $order = 'DESC') {
    $limit = max(1, min(5000, (int) $limit));
    $order = strtoupper((string) $order) === 'ASC' ? 'ASC' : 'DESC';
    if ($include_existing) {
        return get_posts([
            'post_type'      => $post_type,
            'post_status'    => 'publish',
            'posts_per_page' => $limit,
        ]);
    }

    global $wpdb;
    $adapter = BPS_Adapter_Factory::primary();
    $dry = get_option('bps_dry_run_mode', '0') === '1';
    $kw_keys    = bps_meta_key_aliases('focus_kw',  $adapter);
    $desc_keys  = bps_meta_key_aliases('meta_desc', $adapter);
    $title_keys = bps_meta_key_aliases('seo_title', $adapter);
    $alt_keys   = ['_wp_attachment_image_alt'];
    if ($dry) {
        $kw_keys[]    = '_bps_proposed_focus_kw';
        $desc_keys[]  = '_bps_proposed_meta_desc';
        $title_keys[] = '_bps_proposed_seo_title';
        $alt_keys[]   = '_bps_proposed_image_alt';
    }

    $kw_in    = "'" . implode("','", array_map('esc_sql', $kw_keys)) . "'";
    $desc_in  = "'" . implode("','", array_map('esc_sql', $desc_keys)) . "'";
    $title_in = "'" . implode("','", array_map('esc_sql', $title_keys)) . "'";
    $alt_in   = "'" . implode("','", array_map('esc_sql', $alt_keys)) . "'";

    // $strict_all_seo: false = keyword only (legacy); true = any of the four SEO fields;
    // ARRAY = just those fields. The catch-up backlog probe passes the ENABLED features
    // - probing disabled fields would hold the chain open forever on posts the run can
    // never act on.
    $all_fields = ['focus_kw', 'meta_desc', 'seo_title', 'image_alt'];
    if (is_array($strict_all_seo)) {
        $fields = array_values(array_intersect($all_fields, $strict_all_seo));
    } else {
        $fields = $strict_all_seo ? $all_fields : ['focus_kw'];
    }
    if (empty($fields)) return [];

    $conds = [];
    if (in_array('focus_kw', $fields, true)) {
        $conds[] = "(NOT EXISTS (
            SELECT 1 FROM {$wpdb->postmeta} pm_kw
            WHERE pm_kw.post_id = p.ID AND pm_kw.meta_key IN ($kw_in) AND pm_kw.meta_value <> ''
        ))";
    }
    if (in_array('meta_desc', $fields, true)) {
        $conds[] = "(NOT EXISTS (
            SELECT 1 FROM {$wpdb->postmeta} pm_desc
            WHERE pm_desc.post_id = p.ID AND pm_desc.meta_key IN ($desc_in) AND pm_desc.meta_value <> ''
        ))";
    }
    if (in_array('seo_title', $fields, true)) {
        // seo_title became a first-class feature in v2.3.0 (BPS_Optimizer::missing_fields()
        // checks 4 fields), but this pre-filter was only checking 3. Posts missing only
        // seo_title (had keyword + snippet + alt) were silently excluded from the candidate
        // list, so the heuristic seo_title pass never reached them.
        $conds[] = "(NOT EXISTS (
            SELECT 1 FROM {$wpdb->postmeta} pm_title
            WHERE pm_title.post_id = p.ID AND pm_title.meta_key IN ($title_in) AND pm_title.meta_value <> ''
        ))";
    }
    if (in_array('image_alt', $fields, true)) {
        $conds[] = "EXISTS (
            SELECT 1 FROM {$wpdb->postmeta} pm_thumb
            WHERE pm_thumb.post_id = p.ID
              AND pm_thumb.meta_key = '_thumbnail_id'
              AND pm_thumb.meta_value REGEXP '^[0-9]+\$'
              AND NOT EXISTS (
                  SELECT 1 FROM {$wpdb->postmeta} pm_alt
                  WHERE pm_alt.post_id = CAST(pm_thumb.meta_value AS UNSIGNED)
                    AND pm_alt.meta_key IN ($alt_in)
                    AND pm_alt.meta_value <> ''
              )
        )";
    }
    $where_cond = implode(' OR ', $conds);

    // Posts the cron flagged unfillable (empty/stopword-only titles - see the
    // needs-manual logic in bps_run_automation) are excluded so they stop re-burning
    // AI calls on every run. Editing the post clears the flag and re-includes it; the
    // flag also self-expires after 30 days (the value is a timestamp) so a post can
    // never be permanently orphaned by a bad run. Legacy boolean '1' flags cast to
    // epoch-1 and expire immediately - one retry burst, re-flagged if truly unfillable.
    $nm_cutoff = time() - 30 * DAY_IN_SECONDS;
    $needs_manual = " AND NOT EXISTS (
        SELECT 1 FROM {$wpdb->postmeta} pm_nm
        WHERE pm_nm.post_id = p.ID AND pm_nm.meta_key = '_bps_needs_manual'
          AND pm_nm.meta_value <> '' AND CAST(pm_nm.meta_value AS UNSIGNED) > $nm_cutoff
    )";

    // $where_cond is built above from hard-coded SQL fragments + esc_sql'd meta key whitelists; safe-by-construction.
    // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
    $post_ids = $wpdb->get_col($wpdb->prepare(
        "SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = %s AND p.post_status = 'publish' AND ($where_cond)$needs_manual ORDER BY p.ID $order LIMIT %d",
        $post_type,
        $limit
    ));
    // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

    if (empty($post_ids)) return [];
    $posts = [];
    foreach ($post_ids as $id) {
        $p = get_post($id);
        if ($p) $posts[] = $p;
    }
    return $posts;
}

/**
 * Dry-run staging: count / apply / discard `_bps_proposed_*` values. Dry-run stages every
 * generated value into shadow meta; these are the reader side that earlier versions lacked
 * (staged values piled up with no way to review, apply, or discard them).
 */
function bps_staged_changes_count(): int {
    global $wpdb;
    $like = $wpdb->esc_like('_bps_proposed_') . '%';
    // Bulk maintenance count over shadow meta; no core API exists for this aggregate and the
    // result is rendered once per admin page, so caching would only go stale on Apply/Discard.
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $count = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
        $like
    ));
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    return $count;
}

/**
 * @param int $limit
 */
function bps_apply_staged_changes($limit = 2000): int {
    global $wpdb;
    $limit = max(1, min(5000, (int) $limit));
    $like = $wpdb->esc_like('_bps_proposed_') . '%';
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key LIKE %s LIMIT %d",
        $like,
        $limit
    ));
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $applied = 0;
    // Read dry-run as OFF for the duration so bps_set_field writes the real fields
    // instead of re-staging the value we're trying to apply.
    $force_off = function () { return '0'; };
    add_filter('pre_option_bps_dry_run_mode', $force_off);
    foreach ($rows as $r) {
        $field = substr($r->meta_key, strlen('_bps_proposed_'));
        if ($field === 'image_alt') {
            $val = bps_clamp_alt($r->meta_value);
            if ($val !== '') {
                update_post_meta((int) $r->post_id, '_wp_attachment_image_alt', $val);
                BPS_Audit_Logger::log((int) $r->post_id, 'image_alt', '', $val, 'staged-apply');
                $applied++;
            }
        } elseif (in_array($field, ['focus_kw', 'meta_desc', 'seo_title', 'canonical'], true)) {
            bps_set_field((int) $r->post_id, $field, maybe_unserialize($r->meta_value), 'staged-apply');
            $applied++;
        }
        // Unknown staged fields are dropped rather than applied blindly.
        delete_post_meta((int) $r->post_id, $r->meta_key);
    }
    remove_filter('pre_option_bps_dry_run_mode', $force_off);
    if (class_exists('BPS_Score')) BPS_Score::bust_cache();
    return $applied;
}

function bps_discard_staged_changes(): int {
    global $wpdb;
    $like = $wpdb->esc_like('_bps_proposed_') . '%';
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $deleted = (int) $wpdb->query($wpdb->prepare(
        "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
        $like
    ));
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    wp_cache_flush_group('post_meta');
    return $deleted;
}

/**
 * @return mixed[]
 * @param mixed $adapter
 * @param mixed $field
 */
function bps_meta_key_aliases($field, $adapter = null): array {
    $native = ['focus_kw' => '_bps_focus_kw', 'meta_desc' => '_bps_meta_desc', 'seo_title' => '_bps_seo_title', 'canonical' => '_bps_canonical'];
    $yoast  = ['focus_kw' => '_yoast_wpseo_focuskw', 'meta_desc' => '_yoast_wpseo_metadesc', 'seo_title' => '_yoast_wpseo_title', 'canonical' => '_yoast_wpseo_canonical'];
    $rm     = ['focus_kw' => 'rank_math_focus_keyword', 'meta_desc' => 'rank_math_description', 'seo_title' => 'rank_math_title', 'canonical' => 'rank_math_canonical_url'];
    // AIOSEO keeps its primary data in custom tables but mirrors title/description into
    // postmeta. Without these aliases, an AIOSEO site's existing titles/snippets read as
    // "missing" to the score and dashboard cards. (Focus keyphrases have no postmeta
    // mirror, so keyword counts remain approximate on AIOSEO sites.)
    $aioseo = ['meta_desc' => '_aioseo_description', 'seo_title' => '_aioseo_title'];
    $aliases = array_unique(array_filter([$native[$field] ?? null, $yoast[$field] ?? null, $rm[$field] ?? null, $aioseo[$field] ?? null]));
    return $aliases;
}

/**
 * @internal Caller MUST verify capabilities. Cron context bypasses cap checks intentionally.
 * @param mixed $post_id
 * @return mixed
 */
function binaryph_ai_seo_get_existing_keyword($post_id) {
    return BPS_Adapter_Factory::primary()->get_focus_kw($post_id);
}

/**
 * @param mixed $post_id
 * @return mixed
 */
function binaryph_ai_seo_get_existing_description($post_id) {
    return BPS_Adapter_Factory::primary()->get_meta_desc($post_id);
}

/**
 * @param string $keyword
 * @param int $post_id
 */
function binaryph_ai_seo_set_focus_keywords($post_id, $keyword): void {
    bps_set_field($post_id, 'focus_kw', $keyword, 'manual');
}

/**
 * @param string $description
 * @param int $post_id
 */
function binaryph_ai_seo_set_meta_description($post_id, $description): void {
    bps_set_field($post_id, 'meta_desc', $description, 'manual');
}

/**
 * Sets a SEO field on a post via the active adapter, honoring coexistence mode.
 * Logs the change to the audit table.
 *
 * @param int    $post_id
 * @param string $field   focus_kw|meta_desc|seo_title|canonical|noindex
 * @param mixed  $value
 * @param string $source  manual|metabox|cron|ai|optimizer|bulk|staged-apply
 */
function bps_set_field($post_id, $field, $value, $source = 'manual'): void {
    $value = is_string($value) ? trim($value) : $value;
    $mode = get_option('bps_coexistence_mode', 'native');

    // Any field write can change the post-list SEO score; save_post alone missed
    // writes from the Content tab, REST, cron and staged-apply.
    if (class_exists('BPS_Post_List')) BPS_Post_List::bust_score_cache($post_id);

    // Dry-run mode short-circuits GENERATED values to a proposed-meta key. A human
    // typing into the metabox / Content tab is not a generated value - staging it
    // made the edit vanish on reload while the old value stayed live.
    if (get_option('bps_dry_run_mode', '0') === '1' && !in_array($source, ['metabox', 'manual'], true)) {
        update_post_meta($post_id, '_bps_proposed_' . $field, is_array($value) ? maybe_serialize($value) : $value);
        BPS_Audit_Logger::log($post_id, $field, '', $value, $source . ':dryrun');
        return;
    }
    // A manual edit supersedes any staged proposal for the same field - otherwise a
    // later "Apply staged changes" would silently overwrite what the user typed.
    if (in_array($source, ['metabox', 'manual'], true)) {
        delete_post_meta($post_id, '_bps_proposed_' . $field);
    }

    $primary = BPS_Adapter_Factory::primary();
    $old = bps_get_field($post_id, $field, $primary);

    // Any real field write means the post is no longer "unfillable" - the save_post hook
    // only covers the WP editor, so a fill via the Content tab / REST / bulk apply used
    // to leave the needs-manual exclusion in place while the field was already fixed.
    if ($value !== '' && $value !== null) {
        delete_post_meta($post_id, '_bps_needs_manual');
        delete_post_meta($post_id, '_bps_fill_attempts');
    }

    $setter = 'set_' . $field;
    if (method_exists($primary, $setter)) $primary->$setter($post_id, $value);

    if ($mode === 'override') {
        // Also write to all other adapters so we own the field.
        foreach (BPS_Adapter_Factory::all() as $a) {
            if ($a === $primary) continue;
            if ($a->is_active() && method_exists($a, $setter)) $a->$setter($post_id, $value);
        }
    } elseif ($mode === 'supplement') {
        // Supplement: only fill empty fields on third-parties so users who switch SEO plugins keep our work.
        foreach (BPS_Adapter_Factory::all() as $a) {
            if ($a === $primary || !$a->is_active()) continue;
            $existing = method_exists($a, 'get_' . $field) ? $a->{'get_' . $field}($post_id) : '';
            if (empty($existing) && method_exists($a, $setter)) $a->$setter($post_id, $value);
        }
    }

    BPS_Audit_Logger::log($post_id, $field, $old, $value, $source);
}

// Register the metabox's _bps_* post meta for the REST API (block editor). Lives here,
// not in BPS_Metabox::init(), because that only boots in wp-admin while block-editor
// saves are REST requests. Late priority so CPTs registered on init (WooCommerce
// products, etc.) exist when BPS_Metabox::post_types() enumerates them.
add_action('init', function () {
    if (class_exists('BPS_Metabox')) BPS_Metabox::register_meta();
}, 99);

/**
 * @param mixed $adapter
 * @param string $field
 * @param mixed $post_id
 * @return mixed
 */
function bps_get_field($post_id, $field, $adapter = null) {
    $adapter = $adapter ?: BPS_Adapter_Factory::primary();
    $getter = 'get_' . $field;
    return method_exists($adapter, $getter) ? $adapter->$getter($post_id) : '';
}

/**
 * @param int $max
 * @param mixed $text
 */
function bps_strip_for_prompt($text, $max = 200): string {
    $text = wp_strip_all_tags((string) $text);
    $text = preg_replace('/\s+/u', ' ', $text);
    $text = trim($text);
    $max = max(1, (int) $max);
    if (function_exists('mb_substr')) return mb_substr($text, 0, $max);
    return substr($text, 0, $max);
}

/**
 * @param mixed $text
 */
function bps_clean_ai_response($text): string {
    if (!is_string($text)) return '';
    // Reasoning models (DeepSeek-R1, Qwen3, gpt-oss via some gateways) inline their
    // chain of thought as <think>…</think> before the answer. Strip it BEFORE taking the
    // first line, or the "answer" becomes the opening line of the reasoning. An
    // unterminated leading <think> (output cut off mid-thought) holds no answer at all.
    // Some chat templates put the opening tag in the prompt, so only an orphan closing
    // tag comes back - the answer is whatever follows it.
    $text = preg_replace('#<think(?:ing)?\b[^>]*>.*?</think(?:ing)?>#is', '', $text);
    $text = preg_replace('#^.*</think(?:ing)?>#is', '', (string) $text);
    $text = preg_replace('#^\s*<think(?:ing)?\b[^>]*>.*$#is', '', (string) $text);
    $text = trim((string) $text);
    // Take first non-empty line (focus keywords / titles should be one-liners).
    $lines = preg_split('/\r\n|\r|\n/', $text);
    foreach ($lines as $l) {
        $l = trim($l);
        if ($l !== '') { $text = $l; break; }
    }
    // Strip surrounding markdown emphasis / quotes / backticks.
    $text = preg_replace('/^(\*{1,3}|`+|["\'“”‘’«»])+|(\*{1,3}|`+|["\'“”‘’«»])+$/u', '', $text);
    // Strip leading "Focus keyword:", "Keyword:", "SEO keyword:" etc.
    $text = preg_replace('/^(focus\s+keyword|seo\s+keyword|keyword|focus|title|seo\s+title|meta\s+description|description)\s*[:\-]\s*/i', '', $text);
    return trim($text);
}
