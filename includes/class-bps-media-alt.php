<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Media_Alt {
    const CANCEL_TRANSIENT  = 'bps_media_alt_cancel';
    const INITIAL_TRANSIENT = 'bps_media_alt_initial'; // missing-count locked at run start

    public static function init() {
        add_action('wp_ajax_bps_media_alt_step',   [__CLASS__, 'ajax_step']);
        add_action('wp_ajax_bps_media_alt_cancel', [__CLASS__, 'ajax_cancel']);
        // Alt text stored on the attachment never reaches images whose <img> markup is
        // hard-coded in post_content with an empty/missing alt. Patch them at render time
        // from the attachment meta the fixers fill — no post_content rewrite needed.
        add_filter('the_content', [__CLASS__, 'fill_content_img_alt'], 20);
    }

    /**
     * the_content filter: for <img> tags that reference a library attachment (wp-image-N
     * class) and have an empty or missing alt attribute, inject the attachment's stored
     * alt text. Cheap — get_post_meta is warm from the post-cache on rendered pages.
     */
    public static function fill_content_img_alt($content) {
        if (is_admin() || $content === '' || strpos($content, '<img') === false) return $content;
        return preg_replace_callback(
            '/<img\b[^>]*>/i',
            function ($m) {
                $tag = $m[0];
                if (!preg_match('/wp-image-(\d+)/', $tag, $idm)) return $tag;
                // (?<![\w-]) rather than \b: "-" is a word boundary, so \balt= also
                // matched data-alt= and a lazy-load plugin's data-alt counted as the alt.
                $has_alt = preg_match('/(?<![\w-])alt=([\'"])(.*?)\1/i', $tag, $altm);
                if ($has_alt && trim($altm[2]) !== '') return $tag;
                $alt = (string) get_post_meta((int) $idm[1], '_wp_attachment_image_alt', true);
                if ($alt === '') return $tag;
                $alt_attr = 'alt="' . esc_attr($alt) . '"';
                return $has_alt
                    ? preg_replace('/(?<![\w-])alt=([\'"]).*?\1/i', $alt_attr, $tag, 1)
                    : preg_replace('/^<img\b/i', '<img ' . $alt_attr, $tag, 1);
            },
            $content
        );
    }

    public static function ajax_cancel() {
        check_ajax_referer('binaryph_ai_seo_nonce', 'nonce');
        if (!BPS_Capabilities::user_can()) wp_send_json_error('forbidden', 403);
        set_transient(self::CANCEL_TRANSIENT, 1, 5 * MINUTE_IN_SECONDS);
        wp_send_json_success(['ok' => true]);
    }

    public static function ajax_step() {
        check_ajax_referer('binaryph_ai_seo_nonce', 'nonce');
        if (!BPS_Capabilities::user_can()) wp_send_json_error('forbidden', 403);

        // Resolve mode: per-request override, else saved option, else heuristic.
        $mode_raw = isset($_POST['mode']) ? sanitize_key(wp_unslash($_POST['mode'])) : '';
        $mode = in_array($mode_raw, ['heuristic', 'ai'], true)
            ? $mode_raw
            : get_option('bps_media_alt_ai_mode', 'heuristic');
        if (!in_array($mode, ['heuristic', 'ai'], true)) $mode = 'heuristic';
        // Persist the explicit pick so the radio state survives a reload and the cron's
        // media sweep uses the same preference the user last chose here.
        if (in_array($mode_raw, ['heuristic', 'ai'], true)) {
            update_option('bps_media_alt_ai_mode', $mode_raw);
        }
        if ($mode === 'ai' && !bps_has_any_provider_configured()) $mode = 'heuristic';

        // A NEW run (reset=1 on its first step) clears leftovers from a previous run: a
        // stale cancel flag (5-min TTL) used to instantly kill the next run, and a stale
        // initial-count transient skewed the next run's progress denominator.
        if (!empty($_POST['reset'])) {
            delete_transient(self::CANCEL_TRANSIENT);
            delete_transient(self::INITIAL_TRANSIENT);
        }

        // AI batches (vision calls + image downloads) can outlive the default 30s limit.
        if ($mode === 'ai') @set_time_limit(120); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged

        // Honor cancel signal — stop before doing any work.
        if (get_transient(self::CANCEL_TRANSIENT)) {
            delete_transient(self::CANCEL_TRANSIENT);
            delete_transient(self::INITIAL_TRANSIENT);
            wp_send_json_success([
                'done' => 0, 'total_images' => 0, 'missing_initial' => 0,
                'remaining' => 0, 'cancelled' => true,
            ]);
        }

        global $wpdb;
        $batch_size = 4;
        $like_image = $wpdb->esc_like('image/') . '%';

        // Dry-run mode stages alt text in shadow meta instead of writing the
        // real key (same contract as the optimizer/cron). The candidate pool
        // must then also exclude already-staged rows — the real alt key stays
        // missing, so without this every batch would re-pick the same images.
        $dry_run = get_option('bps_dry_run_mode', '0') === '1';
        $not_exists = "NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} pm WHERE pm.post_id = p.ID AND pm.meta_key='_wp_attachment_image_alt' AND pm.meta_value <> '')";
        if ($dry_run) {
            $not_exists .= " AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} pm2 WHERE pm2.post_id = p.ID AND pm2.meta_key='_bps_proposed_image_alt' AND pm2.meta_value <> '')";
        }

        // $not_exists is built from hard-coded meta keys above (no user input, no
        // placeholders). The single-line phpcs:ignore can't reach the interpolated
        // line inside these multi-line prepare() calls, so disable across both.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             WHERE p.post_type='attachment' AND p.post_mime_type LIKE %s
               AND $not_exists
             LIMIT %d",
            $like_image, $batch_size
        ));

        $missing_now = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} p
             WHERE p.post_type='attachment' AND p.post_mime_type LIKE %s
               AND $not_exists",
            $like_image
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        // A single-line phpcs:ignore can't reach the $wpdb call inside this multi-line
        // prepare(), so disable/enable across the whole statement (same as the block above).
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $total_images = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='attachment' AND post_mime_type LIKE %s",
            $like_image
        ));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        // Lock the "what we set out to fill" count for the duration of this run,
        // so the progress denominator stays stable (e.g. 155, not the 966 total images).
        $initial = (int) get_transient(self::INITIAL_TRANSIENT);
        if ($initial <= 0) {
            $initial = $missing_now;
            if ($initial > 0) set_transient(self::INITIAL_TRANSIENT, $initial, 30 * MINUTE_IN_SECONDS);
        }

        // Null platform = the load balancer picks the provider per call.
        $platform = null;
        $done = 0;
        // Wall-clock budget for this step, well inside the 120s limit above: a full
        // failover chain per image (download + vision call per provider) can take 30s+,
        // so four images without a deadline could outlive PHP/proxy timeouts and kill
        // the response mid-batch. Same contract as the cron path (process_batch).
        $deadline = time() + 90;

        foreach ($rows as $att_id) {
            // Out of time — stop; the JS loop's next step picks up the rest.
            if ($mode === 'ai' && time() >= $deadline) break;
            // Per-attachment capability: the route gate (bps_manage_seo) is plugin-wide;
            // this keeps a restricted editor from retitling attachments they can't edit.
            if (!current_user_can('edit_post', $att_id)) continue;
            // Check cancel between each item so a long batch can still be aborted mid-flight.
            if (get_transient(self::CANCEL_TRANSIENT)) {
                delete_transient(self::CANCEL_TRANSIENT);
                delete_transient(self::INITIAL_TRANSIENT);
                wp_send_json_success([
                    'done' => $done,
                    'total_images' => $total_images,
                    'missing_initial' => $initial,
                    'remaining' => max(0, $missing_now - $done),
                    'cancelled' => true,
                ]);
            }

            if ($mode === 'ai') {
                $url = self::vision_url($att_id);
                $context = self::context_for($att_id);
                $alt = bps_get_image_alt($context, $url, $platform, ['deadline' => $deadline]);
                // Deadline hit before any provider answered: defer this image to the
                // next step instead of downgrading it to the filename heuristic.
                if (!$alt && function_exists('bps_ai_last_call_status') && bps_ai_last_call_status() === 'deadline') {
                    break;
                }
                if (!$alt) {
                    $alt = self::fallback_alt($att_id);
                }
            } else {
                $alt = self::fallback_alt($att_id);
            }
            // Gate on the sanitized value: an alt that sanitizes to '' (e.g. a
            // markup-only title) would write empty meta the candidate query still
            // counts as missing — incrementing $done for it would loop forever.
            $alt_clean = sanitize_text_field((string) $alt);
            if ($alt_clean !== '') {
                if ($dry_run) {
                    update_post_meta($att_id, '_bps_proposed_image_alt', $alt_clean);
                } else {
                    update_post_meta($att_id, '_wp_attachment_image_alt', $alt_clean);
                    BPS_Audit_Logger::log($att_id, 'image_alt', '', $alt_clean, 'media-bulk');
                }
                $done++;
            }
        }

        $remaining_after = max(0, $missing_now - $done);
        if ($remaining_after === 0) {
            // Run complete — clear the run-initial transient so the next run starts fresh.
            delete_transient(self::INITIAL_TRANSIENT);
        }

        wp_send_json_success([
            'done' => $done,
            'total_images' => $total_images,        // kept for context
            'missing_initial' => $initial,          // STABLE denominator for progress
            'remaining' => $remaining_after,
            'dry_run' => $dry_run,                  // JS adjusts the completion toast
        ]);
    }

    /**
     * LIMIT-1 probe for the automation catch-up chain: does any image attachment still
     * lack alt text? Honors dry-run staging the same way the sweep's candidate query does.
     */
    public static function has_missing() {
        global $wpdb;
        $like_image = $wpdb->esc_like('image/') . '%';
        $not_exists = "NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} pm WHERE pm.post_id = p.ID AND pm.meta_key='_wp_attachment_image_alt' AND pm.meta_value <> '')";
        if (get_option('bps_dry_run_mode', '0') === '1') {
            $not_exists .= " AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} pm2 WHERE pm2.post_id = p.ID AND pm2.meta_key='_bps_proposed_image_alt' AND pm2.meta_value <> '')";
        }
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $id = $wpdb->get_var($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             WHERE p.post_type='attachment' AND p.post_mime_type LIKE %s
               AND $not_exists
             LIMIT 1",
            $like_image
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return !empty($id);
    }

    /**
     * Fills alt text for up to $limit image attachments that lack it. Shared worker for
     * the daily cron sweep (the admin-ajax bulk tool above keeps its own loop for
     * cancel/progress bookkeeping). AI mode falls back to the heuristic per image when
     * the provider yields nothing, so a broken key never stalls the sweep.
     *
     * @param int    $limit     Max attachments to process this call.
     * @param string $mode      'heuristic'|'ai' (AI auto-downgrades when no provider).
     * @param int    $ai_budget Max AI calls available to this batch (AI mode only).
     * @param string $context   Audit-log source tag.
     * @param int    $sleep     Seconds to pause between AI calls (cron rate limiting).
     * @param int    $deadline  Absolute unix timestamp to stop at (0 = no deadline).
     * @return array{filled:int, calls:int}
     */
    public static function process_batch($limit, $mode, $ai_budget = 0, $context = 'cron', $sleep = 0, $deadline = 0) {
        global $wpdb;
        $limit = max(1, (int) $limit);
        if ($mode === 'ai' && !bps_has_any_provider_configured()) $mode = 'heuristic';

        $dry_run = get_option('bps_dry_run_mode', '0') === '1';
        $like_image = $wpdb->esc_like('image/') . '%';
        $not_exists = "NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} pm WHERE pm.post_id = p.ID AND pm.meta_key='_wp_attachment_image_alt' AND pm.meta_value <> '')";
        if ($dry_run) {
            $not_exists .= " AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} pm2 WHERE pm2.post_id = p.ID AND pm2.meta_key='_bps_proposed_image_alt' AND pm2.meta_value <> '')";
        }
        // $not_exists is built from hard-coded meta keys (no user input); safe-by-construction.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             WHERE p.post_type='attachment' AND p.post_mime_type LIKE %s
               AND $not_exists
             LIMIT %d",
            $like_image, $limit
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        // Null platform = the load balancer picks per call (strategy, failover, cooldowns).
        $platform = null;
        $filled = 0;
        $calls = 0;
        $did_dispatch = false;
        foreach ($rows as $att_id) {
            // Cron passes its wall-clock deadline: each AI item can take 30s+ (full
            // failover chain), and overrunning the run budget here would both skip the
            // final stats write and outlive the 15-min cron lock (overlapping runs).
            if ($deadline > 0 && time() > $deadline) break;
            $alt = '';
            if ($mode === 'ai' && $calls < $ai_budget) {
                if ($did_dispatch && $sleep > 0) sleep($sleep);
                $alt = bps_get_image_alt(self::context_for($att_id), self::vision_url($att_id), $platform,
                    $deadline > 0 ? ['deadline' => (int) $deadline] : []);
                // Same accounting as the cron post loop: real dispatches and whole-chain
                // failures consume a budget slot (the brake that bounds outage runs);
                // cache hits and deadline skips stay free.
                $dispatched = function_exists('bps_ai_last_call_dispatched') && bps_ai_last_call_dispatched();
                if ($dispatched) $did_dispatch = true;
                $status = function_exists('bps_ai_last_call_status') ? bps_ai_last_call_status() : '';
                if ($dispatched || in_array($status, ['error', 'budget'], true)) {
                    $calls++;
                }
                // Zero-dispatch chain skip for a RUN-LEVEL reason (monthly budget, run
                // deadline, no routable provider, no vision-capable model) — nothing later
                // in this batch can succeed either. Defer the rest instead of permanently
                // converting AI-requested alts to filename heuristics. A failed IMAGE
                // download is per-image: fall through to the heuristic for that image.
                if ($alt === '' && !$dispatched
                        && in_array($status, ['budget', 'deadline', 'no_chain', 'error'], true)
                        && !(function_exists('bps_ai_last_call_image_failed') && bps_ai_last_call_image_failed())) {
                    break;
                }
            }
            if (!$alt) $alt = self::fallback_alt($att_id);
            $alt_clean = sanitize_text_field((string) $alt);
            if ($alt_clean === '') continue;
            if ($dry_run) {
                update_post_meta($att_id, '_bps_proposed_image_alt', $alt_clean);
            } else {
                update_post_meta($att_id, '_wp_attachment_image_alt', $alt_clean);
                BPS_Audit_Logger::log($att_id, 'image_alt', '', $alt_clean, $context);
            }
            $filled++;
        }
        return ['filled' => $filled, 'calls' => $calls];
    }

    /**
     * URL to send to vision providers: the 'large' rendition when one exists. Originals
     * can be multi-MB — base64-inlined (+33%) they blow provider payload limits and PHP
     * memory; the description quality is identical at 1024px.
     */
    public static function vision_url($att_id) {
        $url = wp_get_attachment_image_url($att_id, 'large');
        return (string) ($url ?: wp_get_attachment_url($att_id));
    }

    private static function context_for($att_id) {
        $att = get_post($att_id);
        $title = $att ? $att->post_title : '';
        $parent = $att && $att->post_parent ? get_the_title($att->post_parent) : '';
        $filename = wp_basename(get_attached_file($att_id));
        return trim($parent . ' ' . $title . ' ' . $filename);
    }

    private static function fallback_alt($att_id) {
        $att = get_post($att_id);
        if (!$att) return '';
        $name = $att->post_title ?: pathinfo(get_attached_file($att_id), PATHINFO_FILENAME);
        $name = preg_replace('/[-_]+/', ' ', $name);
        return trim($name);
    }
}
