<?php
if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

function binaryph_ai_seo_get_posts_without_keywords($post_type = 'post', $include_existing = false, $strict_all_seo = false) {
    if ($include_existing) {
        return get_posts([
            'post_type' => $post_type,
            'post_status' => 'publish',
            'posts_per_page' => -1,
        ]);
    }
    
    global $wpdb;
    
    // Base condition: Look for missing Focus Keywords
    $where_cond = "((pm_kw_y.meta_id IS NULL OR pm_kw_y.meta_value = '') AND (pm_kw_rm.meta_id IS NULL OR pm_kw_rm.meta_value = ''))";
    
    // If strict mode is ON (Cron Job), also look for missing descriptions or missing alt text
    if ($strict_all_seo) {
        $where_cond .= " OR ((pm_desc_y.meta_id IS NULL OR pm_desc_y.meta_value = '') AND (pm_desc_rm.meta_id IS NULL OR pm_desc_rm.meta_value = '')) OR (pm_thumb.meta_id IS NOT NULL AND (pm_alt.meta_id IS NULL OR pm_alt.meta_value = ''))";
    }

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $post_ids = $wpdb->get_col(
        $wpdb->prepare("
            SELECT DISTINCT p.ID 
            FROM {$wpdb->posts} p
            LEFT JOIN {$wpdb->postmeta} pm_kw_y ON (p.ID = pm_kw_y.post_id AND pm_kw_y.meta_key = '_yoast_wpseo_focuskw')
            LEFT JOIN {$wpdb->postmeta} pm_kw_rm ON (p.ID = pm_kw_rm.post_id AND pm_kw_rm.meta_key = 'rank_math_focus_keyword')
            LEFT JOIN {$wpdb->postmeta} pm_desc_y ON (p.ID = pm_desc_y.post_id AND pm_desc_y.meta_key = '_yoast_wpseo_metadesc')
            LEFT JOIN {$wpdb->postmeta} pm_desc_rm ON (p.ID = pm_desc_rm.post_id AND pm_desc_rm.meta_key = 'rank_math_description')
            LEFT JOIN {$wpdb->postmeta} pm_thumb ON (p.ID = pm_thumb.post_id AND pm_thumb.meta_key = '_thumbnail_id')
            LEFT JOIN {$wpdb->postmeta} pm_alt ON (pm_thumb.meta_value = pm_alt.post_id AND pm_alt.meta_key = '_wp_attachment_image_alt')
            WHERE p.post_type = %s AND p.post_status = 'publish'
            AND ( $where_cond )
        ", $post_type)
    );

    $posts = [];
    if (!empty($post_ids)) {
        foreach ($post_ids as $id) {
            $posts[] = get_post($id);
        }
    }
    return $posts;
}

function binaryph_ai_seo_get_existing_keyword($post_id) {
    $yoast_keyword = get_post_meta($post_id, '_yoast_wpseo_focuskw', true);
    $rank_math_keyword = get_post_meta($post_id, 'rank_math_focus_keyword', true);
    return $yoast_keyword ?: $rank_math_keyword ?: '';
}

function binaryph_ai_seo_get_existing_description($post_id) {
    $yoast_desc = get_post_meta($post_id, '_yoast_wpseo_metadesc', true);
    $rank_math_desc = get_post_meta($post_id, 'rank_math_description', true);
    return $yoast_desc ?: $rank_math_desc ?: '';
}

function binaryph_ai_seo_set_focus_keywords($post_id, $keyword) {
    if (class_exists('WPSEO_Meta')) {
        update_post_meta($post_id, '_yoast_wpseo_focuskw', sanitize_text_field($keyword));
    } elseif (defined('RANK_MATH_VERSION')) {
        update_post_meta($post_id, 'rank_math_focus_keyword', sanitize_text_field($keyword));
    }
}

function binaryph_ai_seo_set_meta_description($post_id, $description) {
    if (class_exists('WPSEO_Meta')) {
        update_post_meta($post_id, '_yoast_wpseo_metadesc', sanitize_text_field($description));
    } elseif (defined('RANK_MATH_VERSION')) {
        update_post_meta($post_id, 'rank_math_description', sanitize_text_field($description));
    }
}
?>