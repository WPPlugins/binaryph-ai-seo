<?php
if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * The main function for the cron job to automate focus keyword generation.
 */
add_action('binaryph_ai_seo_cron_hook', 'binaryph_ai_seo_automate_focus_keywords');
function binaryph_ai_seo_automate_focus_keywords() {
    // Safely check if this was triggered manually with proper nonce verification
    $is_manual_run = false;
    if (isset($_POST['run_now']) && isset($_POST['binaryph_ai_seo_run_now_nonce'])) {
        if (wp_verify_nonce(sanitize_key($_POST['binaryph_ai_seo_run_now_nonce']), 'binaryph_ai_seo_run_now_action')) {
            $is_manual_run = true;
        }
    }

    // Only run if scheduling is enabled OR if triggered manually via the settings page
    if (get_option('binaryph_ai_seo_schedule_enabled', '0') != '1' && !$is_manual_run) {
        return;
    }

    // Base post types to process
    $post_types = ['post', 'page'];

    // Add 'product' post type if WooCommerce is active
    if (class_exists('WooCommerce')) {
        $post_types[] = 'product';
    }

    $ai_platform = get_option('binaryph_ai_seo_default_ai', 'openrouter');
    $delay = 5; // Reduced delay to 5 seconds to fit into standard execution limits

    // Limit the maximum number of items processed per run to avoid max_execution_time timeout
    $batch_limit = 5;
    $processed_count = 0;

    foreach ($post_types as $post_type) {
        // Stop entirely if we've reached our batch limit
        if ($processed_count >= $batch_limit) {
            break;
        }

        // Get all items of the current post type that don't have a focus keyword
        $posts = binaryph_ai_seo_get_posts_without_keywords($post_type, false); 
        
        foreach ($posts as $post) {
            if ($processed_count >= $batch_limit) {
                break 2; // Break out of both loops
            }

            $title = get_the_title($post->ID);
            // Fetch focus keywords from the AI service
            $keywords = binaryph_ai_seo_get_focus_keywords($title, $ai_platform);
            
            if (!empty($keywords)) {
                // Set the first keyword returned as the focus keyword
                binaryph_ai_seo_set_focus_keywords($post->ID, $keywords[0]);
            }
            
            $processed_count++;

            // Pause between requests to avoid rate limiting, but skip sleeping if it's the last item
            if ($processed_count < $batch_limit) {
                sleep($delay);
            }
        }
    }
}