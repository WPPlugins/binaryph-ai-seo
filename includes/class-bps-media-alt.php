<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Media_Alt {
    const CANCEL_TRANSIENT  = 'bps_media_alt_cancel';
    const INITIAL_TRANSIENT = 'bps_media_alt_initial'; // missing-count locked at run start

    public static function init() {
        add_action('wp_ajax_bps_media_alt_step',   [__CLASS__, 'ajax_step']);
        add_action('wp_ajax_bps_media_alt_cancel', [__CLASS__, 'ajax_cancel']);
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
        if ($mode === 'ai' && !bps_has_any_provider_configured()) $mode = 'heuristic';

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

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             WHERE p.post_type='attachment' AND p.post_mime_type LIKE %s
               AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} pm WHERE pm.post_id = p.ID AND pm.meta_key='_wp_attachment_image_alt' AND pm.meta_value <> '')
             LIMIT %d",
            $like_image, $batch_size
        ));

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $missing_now = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} p
             WHERE p.post_type='attachment' AND p.post_mime_type LIKE %s
               AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} pm WHERE pm.post_id = p.ID AND pm.meta_key='_wp_attachment_image_alt' AND pm.meta_value <> '')",
            $like_image
        ));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $total_images = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='attachment' AND post_mime_type LIKE %s",
            $like_image
        ));

        // Lock the "what we set out to fill" count for the duration of this run,
        // so the progress denominator stays stable (e.g. 155, not the 966 total images).
        $initial = (int) get_transient(self::INITIAL_TRANSIENT);
        if ($initial <= 0) {
            $initial = $missing_now;
            if ($initial > 0) set_transient(self::INITIAL_TRANSIENT, $initial, 30 * MINUTE_IN_SECONDS);
        }

        $platform = get_option('bps_default_ai', 'pollinations');
        $done = 0;

        foreach ($rows as $att_id) {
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
                $url = wp_get_attachment_url($att_id);
                $context = self::context_for($att_id);
                $alt = bps_get_image_alt($context, $url, $platform);
                if (!$alt) {
                    $alt = self::fallback_alt($att_id);
                }
            } else {
                $alt = self::fallback_alt($att_id);
            }
            if ($alt) {
                update_post_meta($att_id, '_wp_attachment_image_alt', sanitize_text_field($alt));
                BPS_Audit_Logger::log($att_id, 'image_alt', '', $alt, 'media-bulk');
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
        ]);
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
