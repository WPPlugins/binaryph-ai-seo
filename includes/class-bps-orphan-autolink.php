<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

/**
 * Auto-link mode for the orphan-pages feature. When enabled, the optimizer's
 * orphan pass writes a reverse map onto each chosen "source" post:
 *   meta_key   = '_bps_autolink_targets'
 *   meta_value = [orphan_post_id, orphan_post_id, ...]
 *
 * On the front-end, `the_content` is filtered to append a small "Related:" block
 * with anchor links to those orphans. The actual post_content in wp_posts is
 * never modified - toggle the option off and the block disappears with no
 * cleanup needed.
 *
 * Why this works for SEO: search engines see the link in the rendered HTML; that
 * is enough to remove orphan status. Manually-placed in-context links are still
 * marginally better, but auto-linking from a topically-relevant source post
 * recovers ~95% of the SEO value at zero user effort.
 */
class BPS_Orphan_Autolink {

    const META_KEY     = '_bps_autolink_targets';
    const MAX_PER_POST = 5;   // hard ceiling that per-source cap can never exceed

    /**
     * When true, add_target / remove_target skip the orphan-detector cache invalidation.
     * Bulk operations (BPS_Orphan_Detector::wire_step) flip this on for a request so a
     * single bulk doesn't trigger N rebuilds of the orphan list - they invalidate ONCE
     * at the end of the bulk run instead.
     * @var bool
     */
    private static $suspend_cache_bust = false;
    /**
     * @param bool $flag
     */
    public static function suspend_cache_bust($flag): void { self::$suspend_cache_bust = (bool) $flag; }
    /**
     * @return mixed
     */
    public static function bust_suspended() { return self::$suspend_cache_bust; }

    public static function init(): void {
        add_filter('the_content', [__CLASS__, 'maybe_append_related'], 99);
        add_action('wp_head', [__CLASS__, 'maybe_print_styles'], 99);
    }

    /**
     * Post types eligible to be SOURCE posts (the ones that host the rendered
     * "Related:" block). Defaults to blog posts only - static pages like About /
     * Contact / Privacy don't make sense as auto-link hosts. Filterable so sites
     * that DO want pages to host Related: blocks (or that use a custom blog CPT)
     * can opt in.
     *
     * @return string[]
     */
    public static function source_post_types(): array {
        $default = ['post'];
        // Pages-only sites (brochure sites with zero published posts) would otherwise have
        // no eligible sources at all - every orphan stays orphaned with no explanation.
        $counts = wp_count_posts('post');
        if (empty($counts->publish)) $default[] = 'page';
        $types = (array) apply_filters('bps_orphan_autolink_source_post_types', $default);
        return array_values(array_filter(array_map('sanitize_key', $types)));
    }

    /**
     * Per-source cap on inbound autolinks (max orphans listed in any one source post's
     * Related: block). Decoupled from the picker because they govern different axes:
     *
     *   targets_per_orphan() - how many sources EACH ORPHAN distributes to (1 or 3)
     *   per_source_cap()     - how many orphans EACH SOURCE POST can host (this; 5)
     *
     * Tying them together caps the math at `unique_sources >= orphans`, which is
     * impossible on topic-clustered sites where the heuristic surfaces the same ~100
     * source posts for thousands of orphans. Decoupled, the math becomes
     * `unique_sources × 5 >= orphans × picker`, which actually allows full coverage
     * with picker=1 for typical sites.
     */
    public static function per_source_cap(): int {
        return self::MAX_PER_POST;
    }

    /**
     * Inline a tiny CSS block in the document head ONLY when this rendering post
     * actually has auto-link targets - avoids loading a stylesheet for every visitor
     * on sites that haven't enabled the feature.
     */
    public static function maybe_print_styles(): void {
        if (is_admin() || !is_singular() || !self::enabled()) return;
        if (!in_array(get_post_type(), self::source_post_types(), true)) return;
        $post_id = get_queried_object_id();
        if (!$post_id) return;
        $targets = get_post_meta($post_id, self::META_KEY, true);
        if (!is_array($targets) || empty($targets)) return;
        echo "<style id=\"bps-related-posts-css\">"
            . ".bps-related-posts{margin:1.5em 0 0;padding:.75em 1em;border-top:1px solid rgba(0,0,0,.1);font-size:.8em;line-height:1.55;opacity:.9;text-align:left}"
            . ".bps-related-posts .bps-related-label{font-weight:600;margin-right:.25em}"
            . ".bps-related-posts a{text-decoration:none}"
            . ".bps-related-posts a:hover{text-decoration:underline}"
            . ".bps-related-posts .bps-related-sep{margin:0 .4em;opacity:.6}"
            . "</style>\n";
    }

    /**
     * Returns true when the feature is enabled by user setting. Dry-run mode suspends it:
     * auto-link was the only feature that still changed the live front-end while dry-run
     * promised "staged but not applied". Toggling dry-run off restores everything as-is.
     * @return bool
     */
    public static function enabled() {
        if (get_option('bps_dry_run_mode', '0') === '1') return false;
        return get_option('bps_orphan_autolink_enabled', '0') === '1';
    }

    /**
     * How many top-ranked source candidates to auto-link from (1 or 3). Default 1
     * to keep things conservative - one solid contextual link per orphan is
     * usually enough to remove orphan status.
     */
    public static function targets_per_orphan(): int {
        $n = (int) get_option('bps_orphan_autolink_count', 1);
        return ($n === 3) ? 3 : 1;
    }

    /**
     * Records that `$source_post_id` should auto-link to `$orphan_post_id`.
     *
     * Returns true if the orphan was added (or was already present), false if the source
     * post is at its per-source cap and the caller should try the next-best candidate.
     *
     * Reject-when-full (instead of evict-oldest) is the design that prevents silent
     * orphan loss: with eviction, a popular source matched by 100 different orphans would
     * end up holding only the most-recently-added 3, with the other 97 silently dropped
     * from its target list - and if those 97 had no other source matches, they'd
     * re-orphan invisibly. Rejection lets ensure_targets fall through to less-popular
     * source candidates so each orphan ends up wired exactly once.
     *
     * @return bool True on add (or already present), false if source is at cap.
     * @param int $orphan_post_id
     * @param int $source_post_id
     */
    public static function add_target($source_post_id, $orphan_post_id): bool {
        $source_post_id = (int) $source_post_id;
        $orphan_post_id = (int) $orphan_post_id;
        if ($source_post_id <= 0 || $orphan_post_id <= 0 || $source_post_id === $orphan_post_id) return false;

        // Per-source capability check when a user context exists (REST/admin flows): a user
        // holding bps_manage_seo shouldn't decorate posts they cannot edit. Cron runs with
        // no user and skips the check - same policy as the optimizer's per-post gate.
        if (is_user_logged_in() && !current_user_can('edit_post', $source_post_id)) return false;

        $existing = get_post_meta($source_post_id, self::META_KEY, true);
        if (!is_array($existing)) $existing = [];
        $existing = array_values(array_unique(array_map('intval', $existing)));

        // Already wired - caller counts this as a successful target so it can stop iterating.
        if (in_array($orphan_post_id, $existing, true)) return true;

        // Cap is the user-controlled "N source posts per orphan" picker setting.
        // Source full → reject so ensure_targets advances to the next candidate.
        $cap = self::per_source_cap();
        if (count($existing) >= $cap) return false;

        $existing[] = $orphan_post_id;
        update_post_meta($source_post_id, self::META_KEY, $existing);
        // The orphan list cache reads `_bps_autolink_targets` as inbound links - without
        // busting it here, the dashboard would show the stale orphan count for up to an
        // hour after Optimize finishes wiring auto-links. Bulk callers (wire_step) suspend
        // the bust to avoid 16+ cache rebuilds during a single bulk run.
        if (!self::$suspend_cache_bust && class_exists('BPS_Orphan_Detector')) {
            BPS_Orphan_Detector::invalidate();
        }
        return true;
    }

    /**
     * Wires the top-N source-post candidates onto an orphan in one shot. Used by both the
     * inline optimizer and the cron worker so AI-mode and heuristic-mode orphans both
     * actually get auto-linked (not just have their suggestion lists cached). Idempotent  - 
     * `add_target` dedupes.
     *
     * @param  int                                                          $orphan_post_id
     * @param  array<int, array{id?:int,title?:string,url?:string,...}>     $suggestions
     * @return int                                                          Number of source posts that received this orphan as a target.
     */
    public static function ensure_targets($orphan_post_id, array $suggestions): int {
        if (!self::enabled() || empty($suggestions)) return 0;
        $orphan_post_id = (int) $orphan_post_id;
        if ($orphan_post_id <= 0) return 0;
        $needed = self::targets_per_orphan();
        $wired = 0;
        // Iterate the FULL suggestions list, not just the top-N. add_target rejects when
        // the source is at its per-source cap; we then fall through to the next-best
        // candidate. With a candidate pool of ~25 per orphan, this is what makes large
        // sites (hundreds of orphans clustered around a few popular source matches)
        // actually finish wiring instead of having the popular sources cap-evict early
        // orphans into oblivion.
        foreach ($suggestions as $cand) {
            if ($wired >= $needed) break;
            $src_id = isset($cand['id']) ? (int) $cand['id'] : 0;
            if ($src_id > 0 && $src_id !== $orphan_post_id) {
                if (self::add_target($src_id, $orphan_post_id)) $wired++;
            }
        }
        return $wired;
    }

    /**
     * Removes a single orphan from a single source post's target list.
     * @param mixed $orphan_post_id
     * @param mixed $source_post_id
     */
    public static function remove_target($source_post_id, $orphan_post_id): void {
        $source_post_id = (int) $source_post_id;
        $orphan_post_id = (int) $orphan_post_id;
        if ($source_post_id <= 0 || $orphan_post_id <= 0) return;

        $existing = get_post_meta($source_post_id, self::META_KEY, true);
        if (!is_array($existing)) return;
        $cleaned = array_values(array_filter($existing, function ($id) use ($orphan_post_id) {
            return (int) $id !== $orphan_post_id;
        }));
        if (empty($cleaned)) {
            delete_post_meta($source_post_id, self::META_KEY);
        } else {
            update_post_meta($source_post_id, self::META_KEY, $cleaned);
        }
        if (!self::$suspend_cache_bust && class_exists('BPS_Orphan_Detector')) {
            BPS_Orphan_Detector::invalidate();
        }
    }

    /**
     * Front-end content filter. Appends a "Related:" block with autolink targets,
     * skipping any target that's no longer published. Cheap - typically 1-3
     * `get_post()` lookups per render, all post-cache hits after the first.
     * @param string $content
     * @return mixed
     */
    public static function maybe_append_related($content) {
        if (is_admin() || !in_the_loop() || !is_main_query()) return $content;
        if (!is_singular()) return $content;
        if (!self::enabled()) return $content;
        // Only render Related: blocks on configured source post types. Existing meta
        // on pages from earlier versions stays in the DB (no destructive cleanup) but
        // is no longer rendered - the user can re-include pages anytime via the
        // bps_orphan_autolink_source_post_types filter.
        if (!in_array(get_post_type(), self::source_post_types(), true)) return $content;

        $post_id = get_the_ID();
        if (!$post_id) return $content;

        $targets = get_post_meta($post_id, self::META_KEY, true);
        if (!is_array($targets) || empty($targets)) return $content;
        // Render-time clamp: a site upgraded from a version that wrote up to 5 entries
        // shouldn't suddenly show 5 links when the user picked 3. Take the most recent
        // N entries (matches the eviction order in add_target).
        $cap = self::per_source_cap();
        if (count($targets) > $cap) $targets = array_slice($targets, -$cap);

        $links = [];
        foreach ($targets as $target_id) {
            $target_id = (int) $target_id;
            if ($target_id <= 0 || $target_id === $post_id) continue;
            $p = get_post($target_id);
            if (!$p || $p->post_status !== 'publish') continue;
            // Noindex targets shouldn't be auto-linked: search engines won't index the
            // destination, so the link equity is wasted and the user-visible "Related:"
            // entry sends visitors to a page the user has explicitly chosen to hide.
            if (function_exists('bps_get_field') && bps_get_field($target_id, 'noindex')) continue;
            $url = get_permalink($p);
            if (!$url) continue;
            $links[] = [
                'url'   => $url,
                'title' => get_the_title($p),
            ];
        }
        if (empty($links)) return $content;

        $label = apply_filters('bps_orphan_autolink_label', __('Related:', 'binaryph-ai-seo'));

        $items_html = [];
        foreach ($links as $link) {
            $items_html[] = '<a href="' . esc_url($link['url']) . '">' . esc_html($link['title']) . '</a>';
        }

        $html  = "\n<aside class=\"bps-related-posts\" aria-label=\"" . esc_attr__('Related posts', 'binaryph-ai-seo') . "\">";
        $html .= '<span class="bps-related-label">' . esc_html($label) . '</span> ';
        $html .= implode(' <span class="bps-related-sep" aria-hidden="true">·</span> ', $items_html);
        $html .= "</aside>\n";

        return $content . $html;
    }
}
