<?php
if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * The main function for the cron job to automate focus keyword generation.
 */
add_action('binaryph_ai_seo_cron_hook', 'binaryph_ai_seo_automate_focus_keywords');
function binaryph_ai_seo_automate_focus_keywords() {
    // Only run if scheduling is enabled
    if (get_option('binaryph_ai_seo_schedule_enabled', '0') != '1') {
        return;
    }

    // Base post types to process
    $post_types = ['post', 'page'];

    // Add 'product' post type if WooCommerce is active
    if (class_exists('WooCommerce')) {
        $post_types[] = 'product';
    }

    $ai_platform = get_option('binaryph_ai_seo_default_ai', 'openrouter');
    $delay = 15; // Delay in seconds between API requests to avoid rate limiting

    foreach ($post_types as $post_type) {
        // Get all items of the current post type that don't have a focus keyword
        $posts = binaryph_ai_seo_get_posts_without_keywords($post_type, false); // false to only get items without keywords
        
        foreach ($posts as $post) {
            $title = get_the_title($post->ID);
            // Fetch focus keywords from the AI service
            $keywords = binaryph_ai_seo_get_focus_keywords($title, $ai_platform);
            
            if (!empty($keywords)) {
                // Set the first keyword returned as the focus keyword
                binaryph_ai_seo_set_focus_keywords($post->ID, $keywords[0]);
            }
            
            // Pause between requests
            sleep($delay);
        }
    }
}
