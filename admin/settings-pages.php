<?php
if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

function binaryph_ai_seo_pages_page() {
    $last_synced = get_option('binaryph_ai_seo_pages_last_synced', 'Never');

    $nonce_verified = isset($_POST['load_items_nonce']) && wp_verify_nonce(sanitize_key($_POST['load_items_nonce']), 'binaryph_ai_seo_load_pages');
    $include_existing = $nonce_verified && isset($_POST['include_existing']) && $_POST['include_existing'] == '1';

    $pages = binaryph_ai_seo_get_posts_without_keywords('page', $include_existing);
    $count = count($pages);
    ?>
    <div class="wrap">
        <h1>Pages</h1>
        <p>Before adding your Focus Keywords, you should allow the plugin to identify where they are located. A quick “Load Items” and ... you're ready to “Fetch Keywords” and “Apply”.</p>
        <form method="post">
            <?php wp_nonce_field('binaryph_ai_seo_load_pages', 'load_items_nonce'); ?>
            <p><input type="checkbox" name="include_existing" value="1" <?php checked($include_existing); ?>> Include items with existing keywords</p>
            <input type="submit" name="load_items" value="Load Items" class="button">
        </form>
        <p><?php echo esc_html($count); ?> published items found. Click "Fetch Keywords" button to get suggested keywords.</p>
        <p>Last Synced: <?php echo esc_html($last_synced); ?></p>
        <button id="fetch-keywords-pages" class="button">Fetch Keywords</button>
        <form id="sync-pages-form" method="post">
            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th><input type="checkbox" id="select-all-pages"></th>
                        <th>Title</th>
                        <th>Suggested Keyword</th>
                        <th>Existing Keyword</th>
                    </tr>
                </thead>
                <tbody id="pages-table-body">
                    <?php foreach ($pages as $page) : 
                        $existing_keyword = binaryph_ai_seo_get_existing_keyword($page->ID);
                    ?>
                    <tr>
                        <td><input type="checkbox" name="page_ids[]" value="<?php echo esc_attr($page->ID); ?>"></td>
                        <td><?php echo esc_html($page->post_title); ?></td>
                        <td><span class="suggested-keyword" data-page-id="<?php echo esc_attr($page->ID); ?>"></span></td>
                        <td><?php echo esc_html($existing_keyword); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <input type="hidden" name="action" value="sync_pages">
            <?php wp_nonce_field('binaryph_ai_seo_sync_pages', 'sync_pages_nonce'); ?>
            <input type="submit" class="button button-primary" value="Apply">
        </form>
    </div>
    <?php
}

add_action('wp_ajax_binaryph_ai_seo_sync_pages', 'binaryph_ai_seo_sync_pages');
function binaryph_ai_seo_sync_pages() {
    check_ajax_referer('binaryph_ai_seo_sync_pages', 'sync_pages_nonce');
    if (!current_user_can('manage_options')) {
        wp_die('Unauthorized');
    }

    $keywords_data = [];

    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Safely fetching array to sanitize values within the loop below.
    $raw_keywords = isset($_POST['keywords']) ? wp_unslash($_POST['keywords']) : [];

    if (is_array($raw_keywords)) {
        foreach ($raw_keywords as $page_id => $keyword) {
            $keywords_data[intval($page_id)] = sanitize_text_field($keyword);
        }
    }

    if (empty($keywords_data)) {
        wp_send_json_error('No keywords received to update.');
    }

    foreach ($keywords_data as $page_id => $keyword) {
        if ($page_id > 0 && !empty($keyword)) {
            binaryph_ai_seo_set_focus_keywords($page_id, $keyword);
            
            $thumbnail_id = get_post_thumbnail_id($page_id);
            if ($thumbnail_id) {
                $alt_text = get_post_meta($thumbnail_id, '_wp_attachment_image_alt', true);
                if (empty($alt_text)) {
                    update_post_meta($thumbnail_id, '_wp_attachment_image_alt', sanitize_text_field($keyword));
                }
            }
        }
    }
    
    update_option('binaryph_ai_seo_pages_last_synced', current_time('F j, Y g:i:s a'));
    wp_send_json_success('Pages updated successfully. Meta Descriptions will generate automatically in the background via Schedule.');
}
?>