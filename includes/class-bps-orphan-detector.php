<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

/**
 * Detects orphan pages — published posts/pages with zero incoming internal links
 * from other published posts/pages. Caches the result.
 */
class BPS_Orphan_Detector {

    const CACHE_KEY = 'bps_orphan_pages';
    const CACHE_TTL = HOUR_IN_SECONDS;
    // How long cached per-orphan suggestions stay authoritative. Must be comfortably longer
    // than the cron period: at TTL == 24h the daily run found the head of the list stale
    // again every day and re-processed the same ~25 orphans forever, starving the tail.
    const SUGGESTION_TTL = WEEK_IN_SECONDS;
    // Shorter TTL for UNPRODUCTIVE attempts (no suggestions found, or autolink attempted
    // but zero links wired — e.g. every candidate source at its per-source cap). The full
    // week TTL parked those orphans as "done" while the dashboard count never moved; daily
    // retries give new content a chance to unblock them without regressing the
    // tail-starvation problem the week TTL was introduced to fix.
    const SUGGESTION_RETRY_TTL = DAY_IN_SECONDS;

    public static function init() {
        // Invalidate cache when a post is saved/deleted.
        add_action('save_post',     [__CLASS__, 'invalidate']);
        add_action('deleted_post',  [__CLASS__, 'invalidate']);
        add_action('trashed_post',  [__CLASS__, 'invalidate']);

        // Drop per-orphan suggestion cache when the orphan post is edited — otherwise the
        // user can manually add the recommended link, edit the orphan, and still see the
        // same stale suggestion for up to 24 h.
        add_action('save_post',    [__CLASS__, 'drop_post_suggestions']);
        add_action('deleted_post', [__CLASS__, 'drop_post_suggestions']);
    }

    public static function invalidate($post_id = 0) {
        // Autosaves/revisions fire save_post constantly while someone types in the editor —
        // each one used to throw away the whole scan, forcing a 5000-post rebuild on the
        // next dashboard load. Only a real save should invalidate.
        if ($post_id && (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id))) return;
        delete_transient(self::CACHE_KEY);
    }

    public static function drop_post_suggestions($post_id) {
        if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) return;
        delete_post_meta((int) $post_id, '_bps_orphan_suggestions');
    }

    /**
     * Single writer for the per-orphan suggestion cache. Every producer (cron pass,
     * inline optimizer, Tools bulk wire, REST per-row clicks) must go through this so
     * the wired count is recorded uniformly — the freshness check keys off it.
     *
     * @param int    $post_id   Orphan post.
     * @param string $mode      'ai'|'heuristic' — which engine produced the list.
     * @param array  $sugs      Suggestion rows (may be empty).
     * @param bool   $attempted Autolink wiring was attempted (toggle was on).
     * @param int    $wired     Links actually wired by ensure_targets this attempt.
     */
    public static function cache_suggestions($post_id, $mode, array $sugs, $attempted, $wired = 0) {
        // Consecutive-unproductive counter drives the retry backoff in
        // suggestions_fresh(): a permanently-unwireable orphan (every candidate source
        // at its per-source cap) doubles its retry interval each failed attempt until
        // it settles at the weekly cadence, instead of re-burning an AI call at the
        // head of the list every single day and starving the tail.
        $productive = !empty($sugs) && (!$attempted || (int) $wired > 0);
        $attempts = 0;
        if (!$productive) {
            $prior = get_post_meta((int) $post_id, '_bps_orphan_suggestions', true);
            if (is_array($prior) && ($prior['mode'] ?? '') === $mode) {
                // CONSECUTIVE failures only: a productive prior entry resets the lineage,
                // so the first failure after a success gets the base 1-day retry again.
                $prior_productive = !empty($prior['suggestions'])
                    && (empty($prior['autolink_attempted']) || (int) ($prior['wired'] ?? 0) > 0);
                $attempts = $prior_productive ? 0 : (int) ($prior['attempts'] ?? 0) + 1;
            }
        }
        update_post_meta((int) $post_id, '_bps_orphan_suggestions', [
            'ts'                 => time(),
            'mode'               => $mode,
            'suggestions'        => array_values($sugs),
            'autolink_attempted' => (bool) $attempted,
            'wired'              => (int) $wired,
            'attempts'           => $attempts,
        ]);
    }

    /**
     * Is a cached suggestion entry still authoritative for $mode? Productive entries
     * (found suggestions, and — when wiring was attempted — wired at least one link)
     * hold for SUGGESTION_TTL; unproductive ones retry after SUGGESTION_RETRY_TTL,
     * doubling per consecutive failure up to the full TTL (see cache_suggestions).
     * Legacy entries without a 'wired' key count as unwired, which is safe: an orphan
     * that was successfully wired stops being an orphan and never reaches this check.
     */
    public static function suggestions_fresh($cached, $mode) {
        if (!is_array($cached) || ($cached['mode'] ?? '') !== $mode || empty($cached['ts'])) return false;
        $age = time() - (int) $cached['ts'];
        $productive = !empty($cached['suggestions'])
            && (empty($cached['autolink_attempted']) || (int) ($cached['wired'] ?? 0) > 0);
        if ($productive) return $age < self::SUGGESTION_TTL;
        $attempts = max(0, (int) ($cached['attempts'] ?? 0));
        $ttl = min(self::SUGGESTION_TTL, self::SUGGESTION_RETRY_TTL * (1 << min(6, $attempts)));
        return $age < $ttl;
    }

    /**
     * Total orphan count. Reads from cache when available; otherwise computes once
     * (which also primes the cache). Use this for displays that show a count without
     * needing the list itself — avoids the dashboard-vs-tools-page count mismatch where
     * one path counted a sliced list and the other counted the full cached array.
     */
    public static function count() {
        $cached = get_transient(self::CACHE_KEY);
        if (is_array($cached)) return count($cached);
        // Compute (and cache) the full list, then return its size.
        return count(self::find_all());
    }

    /**
     * Internal: full unsliced list. Always populates the cache. Public callers should
     * use find() (sliced) or count() (just the integer).
     *
     * @return array<int, array{id:int,title:string,url:string,date:string}>
     */
    private static function find_all() {
        $cached = get_transient(self::CACHE_KEY);
        if (is_array($cached)) return $cached;

        global $wpdb;
        // 1) All published posts/pages — direct query is needed for the bulk scan;
        // result is cached in a transient (see CACHE_KEY/CACHE_TTL above). Cap is
        // filterable so larger sites can opt in to scanning more (cost: more memory
        // + a longer first-paint scan; result still ends up in the same cache row).
        $cap = (int) apply_filters('bps_orphan_scan_cap', 5000);
        if ($cap < 100) $cap = 100;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $posts = $wpdb->get_results($wpdb->prepare(
            "SELECT ID, post_title, post_content, post_date FROM {$wpdb->posts}
             WHERE post_status='publish' AND post_type IN ('post','page')
             ORDER BY post_date DESC LIMIT %d",
            $cap
        ));

        if (!$posts) {
            // Cache the empty result too — otherwise the dashboard re-runs this scan on
            // every pageview for sites with zero published posts.
            set_transient(self::CACHE_KEY, [], self::CACHE_TTL);
            return [];
        }

        $home = home_url();
        $home_host = wp_parse_url($home, PHP_URL_HOST);
        $linked = [];
        // url_to_postid() re-parses rewrite rules per call and dominates scan time. Persist
        // the URL→ID map across scans — hrefs rarely change, so subsequent rebuilds resolve
        // almost entirely from this cache.
        $url_cache = get_transient('bps_url_postid_map');
        if (!is_array($url_cache)) $url_cache = [];
        $url_cache_dirty = false;

        // 2) Scan content for outbound internal links
        foreach ($posts as $p) {
            $content = $p->post_content;
            if (!$content) continue;
            // Cheap regex scan of href="..." values
            if (!preg_match_all('/href=[\'"]([^\'"]+)[\'"]/i', $content, $m)) continue;
            foreach ($m[1] as $url) {
                $host = wp_parse_url($url, PHP_URL_HOST);
                if ($host && $host !== $home_host) continue;

                $clean_url = explode('#', $url)[0]; // Strip anchor tags for better caching
                if (!$clean_url) continue;

                // Resolve to post ID
                if (isset($url_cache[$clean_url])) {
                    $target_id = $url_cache[$clean_url];
                } else {
                    $target_id = url_to_postid($clean_url);
                    $url_cache[$clean_url] = $target_id;
                    $url_cache_dirty = true;
                }
                // A post linking to itself is not an inbound link — counting it hid
                // self-linking orphans forever.
                if ($target_id && $target_id !== (int) $p->ID) $linked[$target_id] = true;
            }
        }
        if ($url_cache_dirty) {
            if (count($url_cache) > 10000) $url_cache = array_slice($url_cache, -10000, null, true);
            set_transient('bps_url_postid_map', $url_cache, DAY_IN_SECONDS);
        }

        // 2.4) Navigation menus count as inbound links — a page in the site's main menu is
        // reachable from every page, so flagging it as an orphan was a false positive that
        // made users distrust the whole feature.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $menu_targets = $wpdb->get_col(
            "SELECT pm.meta_value FROM {$wpdb->postmeta} pm
             JOIN {$wpdb->posts} mi ON mi.ID = pm.post_id
             WHERE pm.meta_key = '_menu_item_object_id' AND mi.post_type = 'nav_menu_item' AND mi.post_status = 'publish'"
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        foreach ($menu_targets as $mid) {
            $mid = (int) $mid;
            if ($mid > 0) $linked[$mid] = true;
        }

        // 2.5) Auto-link targets count as inbound links too. The "Related:" block is rendered by
        // BPS_Orphan_Autolink::maybe_append_related on the_content — it never lands in
        // wp_posts.post_content, so the href=... regex above misses it. Without merging these
        // IDs in, every successfully auto-linked orphan would keep showing up as an orphan
        // forever and the Optimize → Orphans count would never drop.
        if (class_exists('BPS_Orphan_Autolink') && BPS_Orphan_Autolink::enabled()) {
            $autolink_key = BPS_Orphan_Autolink::META_KEY;
            // Only count targets stored on posts whose type is currently configured as a
            // source — an autolink meta left over on a page (from before the post-only
            // default) doesn't render anymore, so it shouldn't count as inbound either.
            $source_types = BPS_Orphan_Autolink::source_post_types();
            if (empty($source_types)) $source_types = ['post'];
            $types_in = "'" . implode("','", array_map('esc_sql', $source_types)) . "'";
            // Render-time clamp matches per_source_cap, so the detector counts the same
            // entries the front-end actually shows.
            $cap = BPS_Orphan_Autolink::per_source_cap();
            // $types_in is built from sanitize_key + esc_sql whitelist (see source_types
            // resolution above) so the interpolation is safe-by-construction. The
            // single-line phpcs:ignore can't reach the interpolated line inside this
            // multi-line prepare(), so disable across the call.
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
            $autolink_rows = $wpdb->get_col($wpdb->prepare(
                "SELECT pm.meta_value FROM {$wpdb->postmeta} pm
                 JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                 WHERE pm.meta_key = %s AND p.post_status = 'publish' AND p.post_type IN ($types_in)",
                $autolink_key
            ));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
            foreach ($autolink_rows as $serialized) {
                $ids = maybe_unserialize($serialized);
                if (!is_array($ids)) continue;
                if (count($ids) > $cap) $ids = array_slice($ids, -$cap);
                foreach ($ids as $id) {
                    $id = (int) $id;
                    if ($id > 0) $linked[$id] = true;
                }
            }
        }

        // 3) Anything that's NOT linked is an orphan
        $orphans = [];
        foreach ($posts as $p) {
            if (!isset($linked[$p->ID])) {
                $orphans[] = [
                    'id'    => (int) $p->ID,
                    'title' => $p->post_title,
                    'url'   => get_permalink($p->ID),
                    'date'  => $p->post_date,
                ];
            }
        }

        set_transient(self::CACHE_KEY, $orphans, self::CACHE_TTL);
        return $orphans;
    }

    /**
     * Public: returns up to $limit orphans. Counts displayed in the UI must come from
     * count() instead — slicing here would misrepresent the total.
     *
     * @return array<int, array{id:int,title:string,url:string,date:string}>
     */
    public static function find($limit = 200) {
        return array_slice(self::find_all(), 0, max(1, (int) $limit));
    }

    /**
     * Heuristic counterpart to AI link suggestions. For an orphan post, returns up to 5 published
     * posts/pages whose content mentions any of the orphan's significant title words. Ranks by
     * match count, then recency. Cheap multi-LIKE query — no external calls.
     *
     * @return array<int, array{id:int,title:string,url:string,anchor:string,reason:string,matches:int}>
     */
    public static function similar_pages($orphan_id, $limit = 5) {
        $orphan = get_post((int) $orphan_id);
        if (!$orphan || $orphan->post_status !== 'publish') return [];

        $title = (string) $orphan->post_title;
        $stop = ['the','a','an','and','or','of','to','in','on','for','with','by','at','from','as','is','are','be','this','that','your','our','my','how','what','when','why','vs','via','i','it','its'];
        $words = preg_split('/[\s\-_:|,.\/]+/u', $title) ?: [];
        $keywords = [];
        foreach ($words as $w) {
            $w = trim($w);
            if (mb_strlen($w) < 3) continue;
            if (in_array(mb_strtolower($w), $stop, true)) continue;
            $keywords[] = $w;
            if (count($keywords) >= 5) break;
        }
        if (empty($keywords)) return [];

        global $wpdb;
        $where_or = [];
        $like_params = [];
        foreach ($keywords as $kw) {
            $where_or[] = 'post_content LIKE %s';
            $like_params[] = '%' . $wpdb->esc_like($kw) . '%';
        }
        $where_clause = implode(' OR ', $where_or);
        // scan_limit ceiling raised from 50 → 200 so the SQL surfaces a wider pool of
        // matching candidates. With $limit up to 50 (autolink path), we now scan up to
        // 250 candidate rows. The cost is small — LIKE '%kw%' is already a non-indexed
        // scan of the posts table, so the bottleneck is the WHERE clause, not LIMIT.
        // What changes is how many rows survive into PHP-side ranking, giving more
        // diversity for ensure_targets to fall through when popular sources are at cap.
        $scan_limit   = max(1, min(200, (int) $limit * 5));

        // Source candidates restricted to the configured source post types. Static pages
        // shouldn't host "Related:" blocks pointing at random orphans by default, so this
        // defaults to ['post'] via BPS_Orphan_Autolink::source_post_types().
        $source_types = class_exists('BPS_Orphan_Autolink')
            ? BPS_Orphan_Autolink::source_post_types()
            : ['post'];
        if (empty($source_types)) $source_types = ['post'];
        $types_in = "'" . implode("','", array_map('esc_sql', $source_types)) . "'";

        // Placeholder order in SQL: %d (ID <>), then N×%s (LIKEs), then %d (LIMIT).
        $args = array_merge([(int) $orphan_id], $like_params, [$scan_limit]);

        // Custom multi-LIKE scan; safe-by-construction (column whitelist + prepared values).
        // $types_in is built from a sanitize_key + esc_sql whitelist. The sniffer can't
        // count placeholders behind `...$args` (variadic spread) and flags $where_clause
        // interpolation on the SQL line, so we disable the relevant rules across the whole
        // prepare() block rather than relying on next-line phpcs:ignore.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT ID, post_title, post_content, post_date FROM {$wpdb->posts}
             WHERE post_status='publish' AND post_type IN ($types_in)
               AND ID <> %d AND ($where_clause)
             ORDER BY post_date DESC LIMIT %d",
            ...$args
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

        if (!$rows) return [];

        $suggestions = [];
        foreach ($rows as $row) {
            $hay = mb_strtolower($row->post_content);
            $matches = 0;
            foreach ($keywords as $kw) {
                if (mb_strpos($hay, mb_strtolower($kw)) !== false) $matches++;
            }
            if ($matches === 0) continue;
            $suggestions[] = [
                'id'      => (int) $row->ID,
                'title'   => (string) $row->post_title,
                // Public permalink, matching the AI path's shape — the metabox
                // "Copy link" feature pastes this URL into post content, so an
                // edit_post_link here would publish a wp-admin URL to visitors.
                'url'      => (string) get_permalink($row->ID),
                'edit_url' => (string) get_edit_post_link($row->ID, 'raw'),
                'anchor'  => $title,
                'reason'  => sprintf(
                    /* translators: %d: number of matching keywords from the orphan's title */
                    _n('mentions %d keyword from the orphan\'s title', 'mentions %d keywords from the orphan\'s title', $matches, 'binaryph-ai-seo'),
                    $matches
                ),
                'matches'   => $matches,
                'post_date' => (string) $row->post_date,
            ];
        }

        // Primary: more matches first. Tiebreaker: more recent first. usort is not stable —
        // without an explicit tiebreaker, equal-match candidates would shuffle between calls.
        usort($suggestions, function ($a, $b) {
            if ($a['matches'] !== $b['matches']) return $b['matches'] - $a['matches'];
            return strcmp($b['post_date'], $a['post_date']);
        });

        // Strip the internal-only post_date field before returning.
        $suggestions = array_map(function ($s) {
            unset($s['post_date']);
            return $s;
        }, $suggestions);

        return array_slice($suggestions, 0, $limit);
    }

    /**
     * Batch wrapper: process up to ~25 orphans per request. Returning a map keyed by
     * orphan id keeps the JS one-fetch-per-batch instead of one-per-orphan, which is the
     * difference between a 3-minute spinning UI and ~5 seconds for a 500-orphan run.
     *
     * @param  array<int> $ids
     * @return array<int, array<int, array{id:int,title:string,url:string,anchor:string,reason:string,matches:int}>>
     */
    public static function similar_pages_bulk(array $ids, $per_orphan_limit = 5) {
        $out = [];
        $count = 0;
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id <= 0) continue;
            $out[$id] = self::similar_pages($id, $per_orphan_limit);
            if (++$count >= 25) break;
        }
        return $out;
    }

    /**
     * Process one batch of the "wire up all orphans" Tools-page action. Operates on the
     * full orphan list (not just the visible 500 in the table), iterating offset / size
     * windows server-side so the JS just polls until done.
     *
     * For each orphan in the slice:
     *  - compute heuristic similar_pages suggestions
     *  - cache them on `_bps_orphan_suggestions`
     *  - if BPS_Orphan_Autolink::enabled(), write the reverse map onto top-N source posts
     *
     * Cache invalidation is suspended during the slice and busted ONCE when the final
     * batch completes — without that, every add_target inside the loop would trigger a
     * full orphan-list rebuild (5000-post scan), turning a fast bulk into minutes of work.
     *
     * @return array{done:int,total:int,processed:int,with_suggestions:int,no_matches:int,newly_wired:int,autolink_on:bool}
     */
    public static function wire_step($offset = 0, $size = 25) {
        $orphans = self::find(5000); // returns up to 5000 from the cached list
        $total = count($orphans);
        $offset = max(0, (int) $offset);
        $size = max(1, min(50, (int) $size));
        $slice = array_slice($orphans, $offset, $size);

        $autolink_on = class_exists('BPS_Orphan_Autolink') && BPS_Orphan_Autolink::enabled();
        if ($autolink_on) BPS_Orphan_Autolink::suspend_cache_bust(true);

        $with = 0; $without = 0; $wired = 0;
        foreach ($slice as $o) {
            $id = (int) ($o['id'] ?? 0);
            if ($id <= 0) continue;
            // Larger pool when autolink is on so ensure_targets has fallback candidates
            // when popular source posts hit the per-source cap. The candidate scan is
            // capped server-side at min(200, limit*5) inside similar_pages.
            $pool_limit = $autolink_on ? 50 : 5;
            $sugs = self::similar_pages($id, $pool_limit);
            $sugs = is_array($sugs) ? array_values($sugs) : [];
            if (!empty($sugs)) $with++; else $without++;
            $n = 0;
            if ($autolink_on && !empty($sugs)) {
                $n = (int) BPS_Orphan_Autolink::ensure_targets($id, $sugs);
                if ($n > 0) $wired++;
            }
            self::cache_suggestions($id, 'heuristic', $sugs, $autolink_on, $n);
        }

        if ($autolink_on) BPS_Orphan_Autolink::suspend_cache_bust(false);

        $done = $offset + count($slice);
        // Bust the orphan-list cache once the last batch finishes so the next dashboard
        // load reflects the new (smaller) orphan count.
        if ($done >= $total) self::invalidate();

        return [
            'done'             => $done,
            'total'            => $total,
            'processed'        => count($slice),
            'with_suggestions' => $with,
            'no_matches'       => $without,
            'newly_wired'      => $wired,
            'autolink_on'      => $autolink_on,
        ];
    }
}
