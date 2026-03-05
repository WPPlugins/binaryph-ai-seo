<?php
if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Adds the admin menu and submenus for the plugin.
 */
add_action('admin_menu', 'binaryph_ai_seo_admin_menu');
function binaryph_ai_seo_admin_menu() {
    // Main menu page
    add_menu_page(
        'BinaryPH AI SEO',
        'BinaryPH AI SEO',
        'manage_options',
        'binaryph-ai-seo',
        'binaryph_ai_seo_settings_page',
        'dashicons-admin-generic',
        80
    );
    // API Settings submenu
    add_submenu_page(
        'binaryph-ai-seo',
        'API Settings',
        'API Settings',
        'manage_options',
        'binaryph-ai-seo-api',
        'binaryph_ai_seo_api_settings_page'
    );
    // Posts submenu
    add_submenu_page(
        'binaryph-ai-seo',
        'Posts',
        'Posts',
        'manage_options',
        'binaryph-ai-seo-posts',
        'binaryph_ai_seo_posts_page'
    );
    // Pages submenu
    add_submenu_page(
        'binaryph-ai-seo',
        'Pages',
        'Pages',
        'manage_options',
        'binaryph-ai-seo-pages',
        'binaryph_ai_seo_pages_page'
    );

    // Conditionally add Products submenu if WooCommerce is active
    if (class_exists('WooCommerce')) {
        add_submenu_page(
            'binaryph-ai-seo',
            'Products',
            'Products',
            'manage_options',
            'binaryph-ai-seo-products',
            'binaryph_ai_seo_products_page'
        );
    }

    // Schedule submenu
    add_submenu_page(
        'binaryph-ai-seo',
        'Schedule',
        'Schedule',
        'manage_options',
        'binaryph-ai-seo-schedule',
        'binaryph_ai_seo_schedule_page'
    );
}

/**
 * Renders the main settings page content.
 */
function binaryph_ai_seo_settings_page() {
    ?>
    <div class="wrap">
        <h1>BinaryPH AI SEO</h1>
        <p>
Supercharge your SEO with our AI plugin. Intelligently sets focus keywords for pages, posts, and products to improve your search engine rankings.
This powerful tool leverages AI models to suggest relevant keywords, seamlessly integrating with popular SEO plugins like Yoast and Rank Math, and WooCommerce.
</p>
<p>
</p>
<h3>Key Features:</h3>
<p>
<ul>
    <li>AI-Powered Keyword Generation: Automatically identifies and suggests optimal focus keywords for your posts and pages.</li>
    <li>WooCommerce Integration: When WooCommerce is active, the plugin extends its AI capabilities to generate focus keywords for your products.</li>
    <li>Flexible AI Model Support: Choose your preferred AI platform and model. The plugin is compatible with:
        <ul>
            <li>Gemini: Specify your desired model name from <a href="https://ai.google.dev/gemini-api/docs/models" target="_blank">https://ai.google.dev/gemini-api/docs/models</a></li>
            <li>OpenRouter: Select a model from <a href="https://openrouter.ai/models?q=free&order=newest" target="_blank">https://openrouter.ai/models?q=free&order=newest</a></li>
            <li>Grok: Refer to <a href="https://docs.x.ai/docs/models" target="_blank">https://docs.x.ai/docs/models</a> for available models.</li>
            <li>OpenWebUI: See <a href="https://openwebui.com/models" target="_blank">https://openwebui.com/models</a> for compatible models.</li>
            <li>Pollinations: See <a href="https://gen.pollinations.ai/text/models" target="_blank">https://gen.pollinations.ai/text/models</a> for compatible text models.</li>
        </ul>
    </li>
    <li>Rate Limit Protection: Includes a built-in 5-second pause between suggestions to prevent overwhelming AI models, especially useful when using "Thinking/Reasoning" models. If you encounter an error due to many posts, pages, or products to set keywords when applying the suggestion by the AI, try checking only the checkboxes by 10 items. This usually depends on your hosting capacity to perform the task, or probably because of a timeout set within your WordPress environment.</li>
</ul>
</p>
<p>
This plugin is provided for free and as-is, helping you streamline your SEO workflow and improve your search engine rankings with the power of artificial intelligence.
</p>
<p>
For full instructions, see: <a href="https://binary.ph/binaryph-ai-seo" target="_blank">https://binary.ph/binaryph-ai-seo</a>
</p>
    </div>
    <?php
}

// Include other settings files
require_once BINARYPH_AI_SEO_PATH . 'admin/settings-api.php';
require_once BINARYPH_AI_SEO_PATH . 'admin/settings-posts.php';
require_once BINARYPH_AI_SEO_PATH . 'admin/settings-pages.php';
// Conditionally include the new products settings file
if (class_exists('WooCommerce')) {
    require_once BINARYPH_AI_SEO_PATH . 'admin/settings-products.php';
}
require_once BINARYPH_AI_SEO_PATH . 'admin/settings-schedule.php';