<?php
if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

add_action('binaryph_ai_seo_cron_hook', 'binaryph_ai_seo_automate_focus_keywords');
function binaryph_ai_seo_automate_focus_keywords() {
    $is_manual_run = false;
    if (isset($_POST['run_now']) && isset($_POST['binaryph_ai_seo_run_now_nonce'])) {
        if (wp_verify_nonce(sanitize_key($_POST['binaryph_ai_seo_run_now_nonce']), 'binaryph_ai_seo_run_now_action')) {
            $is_manual_run = true;
        }
    }

    if (get_option('binaryph_ai_seo_schedule_enabled', '0') != '1' && !$is_manual_run) {
        return;
    }

    $post_types = ['post', 'page'];
    if (class_exists('WooCommerce')) {
        $post_types[] = 'product';
    }

    $ai_platform = get_option('binaryph_ai_seo_default_ai', 'openrouter');
    $delay = 5; 
    
    // Limit by API calls, not posts, to strictly prevent server timeouts
    $max_api_calls = 4; 
    $api_call_count = 0;

    foreach ($post_types as $post_type) {
        if ($api_call_count >= $max_api_calls) break;

        // Passing 'true' to strict_all_seo to find missing descriptions and alt texts
        $posts = binaryph_ai_seo_get_posts_without_keywords($post_type, false, true); 
        
        foreach ($posts as $post) {
            if ($api_call_count >= $max_api_calls) break 2;

            $title = get_the_title($post->ID);
            $keyword = binaryph_ai_seo_get_existing_keyword($post->ID);
            $desc = binaryph_ai_seo_get_existing_description($post->ID);
            
            $thumbnail_id = get_post_thumbnail_id($post->ID);
            $alt_text = $thumbnail_id ? get_post_meta($thumbnail_id, '_wp_attachment_image_alt', true) : 'N/A';
            
            $did_call_api = false;

            // 1. Generate Keyword if missing
            if (empty($keyword)) {
                if ($api_call_count >= $max_api_calls) break 2; // Hard stop check

                $keywords = binaryph_ai_seo_get_focus_keywords($title, $ai_platform);
                $api_call_count++;
                $did_call_api = true;

                if (!empty($keywords)) {
                    $keyword = $keywords[0];
                    binaryph_ai_seo_set_focus_keywords($post->ID, $keyword);
                }
            }

            // 2. Generate Description if missing (Requires keyword)
            if (empty($desc) && !empty($keyword)) {
                if ($api_call_count >= $max_api_calls) break 2; // Hard stop check
                if ($did_call_api) sleep($delay); // Prevent rate limit if we just fetched a keyword

                $descriptions = binaryph_ai_seo_get_meta_description($title, $keyword, $ai_platform);
                $api_call_count++;
                $did_call_api = true;

                if (!empty($descriptions)) {
                    binaryph_ai_seo_set_meta_description($post->ID, $descriptions[0]);
                }
            }

            // 3. Set Alt Text if missing (Requires keyword & existing image, ZERO API cost)
            if ($thumbnail_id && empty($alt_text) && !empty($keyword)) {
                update_post_meta($thumbnail_id, '_wp_attachment_image_alt', sanitize_text_field($keyword));
            }
            
            // Sleep after post is done if we made an API call
            if ($did_call_api && $api_call_count < $max_api_calls) {
                sleep($delay);
            }
        }
    }
}
?>