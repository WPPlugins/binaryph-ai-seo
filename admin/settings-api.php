<?php
if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

add_action('admin_init', 'binaryph_ai_seo_api_settings_init');
function binaryph_ai_seo_api_settings_init() {
    register_setting('binaryph_ai_seo_api_group', 'binaryph_ai_seo_grok_api_key', ['sanitize_callback' => 'sanitize_text_field']);
    register_setting('binaryph_ai_seo_api_group', 'binaryph_ai_seo_gemini_api_key', ['sanitize_callback' => 'sanitize_text_field']);
    register_setting('binaryph_ai_seo_api_group', 'binaryph_ai_seo_openrouter_api_key', ['sanitize_callback' => 'sanitize_text_field']);
    register_setting('binaryph_ai_seo_api_group', 'binaryph_ai_seo_ollama_api_key', ['sanitize_callback' => 'sanitize_text_field']);
    register_setting('binaryph_ai_seo_api_group', 'binaryph_ai_seo_openwebui_api_key', ['sanitize_callback' => 'sanitize_text_field']);
    register_setting('binaryph_ai_seo_api_group', 'binaryph_ai_seo_pollinations_api_key', ['sanitize_callback' => 'sanitize_text_field']);
    register_setting('binaryph_ai_seo_api_group', 'binaryph_ai_seo_openwebui_instance_url', ['sanitize_callback' => 'esc_url_raw']);
    register_setting('binaryph_ai_seo_api_group', 'binaryph_ai_seo_default_ai', ['sanitize_callback' => 'binaryph_ai_seo_sanitize_default_ai']);
    register_setting('binaryph_ai_seo_api_group', 'binaryph_ai_seo_ai_model', ['sanitize_callback' => 'sanitize_text_field']);

    add_settings_section(
        'binaryph_ai_seo_api_section',
        'AI API Settings',
        null,
        'binaryph-ai-seo-api'
    );

    add_settings_field(
        'grok_api_key',
        'Grok API Key',
        'binaryph_ai_seo_grok_api_key_callback',
        'binaryph-ai-seo-api',
        'binaryph_ai_seo_api_section'
    );
    add_settings_field(
        'gemini_api_key',
        'Gemini API Key',
        'binaryph_ai_seo_gemini_api_key_callback',
        'binaryph-ai-seo-api',
        'binaryph_ai_seo_api_section'
    );
    add_settings_field(
        'openrouter_api_key',
        'OpenRouter API Key',
        'binaryph_ai_seo_openrouter_api_key_callback',
        'binaryph-ai-seo-api',
        'binaryph_ai_seo_api_section'
    );
    add_settings_field(
        'ollama_api_key',
        'Ollama API Key',
        'binaryph_ai_seo_ollama_api_key_callback',
        'binaryph-ai-seo-api',
        'binaryph_ai_seo_api_section'
    );
    add_settings_field(
        'openwebui_api_key',
        'Open WebUI API Key',
        'binaryph_ai_seo_openwebui_api_key_callback',
        'binaryph-ai-seo-api',
        'binaryph_ai_seo_api_section'
    );
    add_settings_field(
        'pollinations_api_key',
        'Pollinations API Key',
        'binaryph_ai_seo_pollinations_api_key_callback',
        'binaryph-ai-seo-api',
        'binaryph_ai_seo_api_section'
    );
    add_settings_field(
        'openwebui_instance_url',
        'OpenWebUI Instance URL',
        'binaryph_ai_seo_openwebui_instance_url_callback',
        'binaryph-ai-seo-api',
        'binaryph_ai_seo_api_section'
    );
    add_settings_field(
        'default_ai',
        'Default AI Platform',
        'binaryph_ai_seo_default_ai_callback',
        'binaryph-ai-seo-api',
        'binaryph_ai_seo_api_section'
    );
    add_settings_field(
        'ai_model',
        'AI Model',
        'binaryph_ai_seo_ai_model_callback',
        'binaryph-ai-seo-api',
        'binaryph_ai_seo_api_section'
    );
}

function binaryph_ai_seo_sanitize_default_ai($input) {
    $valid = ['grok', 'gemini', 'openrouter', 'ollama', 'openwebui', 'pollinations'];
    if (in_array($input, $valid, true)) {
        return $input;
    }
    return 'openrouter';
}

function binaryph_ai_seo_grok_api_key_callback() {
    $value = get_option('binaryph_ai_seo_grok_api_key', '');
    echo '<input type="text" name="binaryph_ai_seo_grok_api_key" value="' . esc_attr($value) . '" size="50" />';
}

function binaryph_ai_seo_gemini_api_key_callback() {
    $value = get_option('binaryph_ai_seo_gemini_api_key', '');
    echo '<input type="text" name="binaryph_ai_seo_gemini_api_key" value="' . esc_attr($value) . '" size="50" />';
}

function binaryph_ai_seo_openrouter_api_key_callback() {
    $value = get_option('binaryph_ai_seo_openrouter_api_key', '');
    echo '<input type="text" name="binaryph_ai_seo_openrouter_api_key" value="' . esc_attr($value) . '" size="50" />';
}

function binaryph_ai_seo_ollama_api_key_callback() {
    $value = get_option('binaryph_ai_seo_ollama_api_key', '');
    echo '<input type="text" name="binaryph_ai_seo_ollama_api_key" value="' . esc_attr($value) . '" size="50" />';
}

function binaryph_ai_seo_openwebui_api_key_callback() {
    $value = get_option('binaryph_ai_seo_openwebui_api_key', '');
    echo '<input type="text" name="binaryph_ai_seo_openwebui_api_key" value="' . esc_attr($value) . '" size="50" />';
}

function binaryph_ai_seo_pollinations_api_key_callback() {
    $value = get_option('binaryph_ai_seo_pollinations_api_key', '');
    echo '<input type="text" name="binaryph_ai_seo_pollinations_api_key" value="' . esc_attr($value) . '" size="50" />';
}

function binaryph_ai_seo_openwebui_instance_url_callback() {
    $value = get_option('binaryph_ai_seo_openwebui_instance_url', '');
    echo '<input type="text" name="binaryph_ai_seo_openwebui_instance_url" value="' . esc_attr($value) . '" size="50" />';
    echo '<p class="description">Enter the URL of your OpenWebUI instance (e.g., http://localhost:3000).</p>';
}

function binaryph_ai_seo_default_ai_callback() {
    $value = get_option('binaryph_ai_seo_default_ai', 'openrouter');
    $options = [
        'grok' => 'Grok',
        'gemini' => 'Gemini',
        'openrouter' => 'OpenRouter',
        'ollama' => 'Ollama',
        'openwebui' => 'Open WebUI',
        'pollinations' => 'Pollinations'
    ];
    echo '<select name="binaryph_ai_seo_default_ai">';
    foreach ($options as $key => $label) {
        echo '<option value="' . esc_attr($key) . '" ' . selected($value, $key, false) . '>' . esc_html($label) . '</option>';
    }
    echo '</select>';
}

function binaryph_ai_seo_ai_model_callback() {
    $value = get_option('binaryph_ai_seo_ai_model', '');
    echo '<input type="text" name="binaryph_ai_seo_ai_model" value="' . esc_attr($value) . '" size="50" />';
    echo '<p class="description">Enter the AI model name for the selected platform (https://ai.google.dev/gemini-api/docs/models for Gemini, https://openrouter.ai/models?q=free&order=newest for OpenRouter, https://docs.x.ai/docs/models for Grok, https://openwebui.com/models for OpenWebUI, https://gen.pollinations.ai/text/models for Pollinations).</p>';
}

function binaryph_ai_seo_api_settings_page() {
    ?>
    <div class="wrap">
        <h1>API Settings</h1>
        <form method="post" action="options.php">
            <?php
            settings_fields('binaryph_ai_seo_api_group');
            do_settings_sections('binaryph-ai-seo-api');
            submit_button('Save Settings');
            ?>
        </form>
    </div>
    <?php
}
?>