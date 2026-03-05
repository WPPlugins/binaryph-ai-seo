<?php
if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

function binaryph_ai_seo_get_posts_without_keywords($post_type = 'post', $include_existing = false) {
    $args = [
        'post_type' => $post_type,
        'post_status' => 'publish',
        'posts_per_page' => -1,
    ];
    
    if (!$include_existing) {
        // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
        $args['meta_query'] = [
            'relation' => 'AND',
            [
                'relation' => 'OR',
                [
                    'key' => '_yoast_wpseo_focuskw',
                    'compare' => 'NOT EXISTS'
                ],
                [
                    'key' => '_yoast_wpseo_focuskw',
                    'value' => '',
                    'compare' => '='
                ]
            ],
            [
                'relation' => 'OR',
                [
                    'key' => 'rank_math_focus_keyword',
                    'compare' => 'NOT EXISTS'
                ],
                [
                    'key' => 'rank_math_focus_keyword',
                    'value' => '',
                    'compare' => '='
                ]
            ]
        ];
    }
    
    $query = new WP_Query($args);
    return $query->posts;
}

function binaryph_ai_seo_get_existing_keyword($post_id) {
    $yoast_keyword = get_post_meta($post_id, '_yoast_wpseo_focuskw', true);
    $rank_math_keyword = get_post_meta($post_id, 'rank_math_focus_keyword', true);
    return $yoast_keyword ?: $rank_math_keyword ?: '';
}

function binaryph_ai_seo_set_focus_keywords($post_id, $keyword) {
    if (class_exists('WPSEO_Meta')) {
        update_post_meta($post_id, '_yoast_wpseo_focuskw', sanitize_text_field($keyword));
        // Optionally update meta title, description, etc. using Yoast API
    } elseif (defined('RANK_MATH_VERSION')) {
        update_post_meta($post_id, 'rank_math_focus_keyword', sanitize_text_field($keyword));
        // Optionally update Rank Math settings
    }
}
?>