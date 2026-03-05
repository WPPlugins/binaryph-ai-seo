<?php
if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

function binaryph_ai_seo_get_focus_keywords($title, $ai_platform) {
    $api_key = get_option("binaryph_ai_seo_{$ai_platform}_api_key", '');
    
    // We allow Ollama to bypass API key check since it often runs locally without one.
    if (empty($api_key) && !in_array($ai_platform, ['ollama'])) {
        return [];
    }
    
    $ai_model = get_option('binaryph_ai_seo_ai_model', '');

    $prompt = "Analyze the title: $title, and extract from it a single contiguous phrase, using the words in their ORIGINAL ORDER, that will serve as the most effective SEO focus keyword. Make sure that the output should be an exact phrase with words in the same order in the title: $title. Provide only 1 focus keyword, without any additional text and quotes.";

    $endpoint = '';
    $headers = [
        'Content-Type' => 'application/json'
    ];
    
    // Assign authorization if the key is available
    if (!empty($api_key)) {
        $headers['Authorization'] = "Bearer $api_key";
    }

    $body = '';

    switch ($ai_platform) {
        case 'grok':
            $model = $ai_model ?: 'grok-3-latest';
            $endpoint = 'https://api.x.ai/v1/chat/completions';
            $body = json_encode([
                'model' => $model,
                'messages' => [
                    ['role' => 'user', 'content' => $prompt]
                ]
            ]);
            break;
        case 'gemini':
            $model = $ai_model ?: 'gemini-2.0-flash';
            $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/$model:generateContent";
            $body = json_encode([
                'contents' => [
                    [
                        'parts' => [
                            ['text' => $prompt]
                        ]
                    ]
                ]
            ]);
            break;
        case 'openrouter':
            $model = $ai_model ?: 'deepseek/deepseek-r1-0528-qwen3-8b:free';
            $endpoint = 'https://openrouter.ai/api/v1/chat/completions';
            $body = json_encode([
                'model' => $model,
                'messages' => [
                    ['role' => 'user', 'content' => $prompt]
                ]
            ]);
            break;
        case 'pollinations':
            $model = $ai_model ?: 'openai';
            $endpoint = 'https://gen.pollinations.ai/v1/chat/completions';
            $body = json_encode([
                'model' => $model,
                'messages' => [
                    ['role' => 'user', 'content' => $prompt]
                ]
            ]);
            break;
        case 'ollama':
            $model = $ai_model ?: 'llama2';
            $endpoint = 'http://localhost:11434/api/generate';
            $body = json_encode([
                'model' => $model,
                'prompt' => $prompt,
                'stream' => false
            ]);
            break;
        case 'openwebui':
            $instance_url = get_option('binaryph_ai_seo_openwebui_instance_url', '');
            if (empty($instance_url)) {
                return [];
            }
            $model = $ai_model ?: 'llama3.1';
            $endpoint = rtrim($instance_url, '/') . '/api/chat/completions';
            $body = json_encode([
                'model' => $model,
                'messages' => [
                    ['role' => 'user', 'content' => $prompt]
                ]
            ]);
            break;
        default:
            return [];
    }

    $response = wp_remote_post($endpoint, [
        'headers' => $headers,
        'body' => $body,
        'timeout' => 30
    ]);

    if (is_wp_error($response)) {
        return [];
    }

    $body = wp_remote_retrieve_body($response);
    $data = json_decode($body, true);

    switch ($ai_platform) {
        case 'grok':
        case 'openwebui':
        case 'openrouter':
        case 'pollinations':
            $text = $data['choices'][0]['message']['content'] ?? '';
            return [$text];
        case 'gemini':
            $text = $data['candidates'][0]['content']['parts'][0]['text'] ?? '';
            return [$text];
        case 'ollama':
            $text = $data['response'] ?? '';
            return [$text];
    }

    return [];
}

add_action('wp_ajax_binaryph_ai_seo_fetch_keyword', 'binaryph_ai_seo_fetch_keyword');
function binaryph_ai_seo_fetch_keyword() {
    check_ajax_referer('binaryph_ai_seo_nonce', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_die('Unauthorized');
    }

    if (!isset($_POST['post_id'])) {
        wp_send_json_error('Post ID not provided.');
    }

    $post_id = intval($_POST['post_id']);
    $title = get_the_title($post_id);
    $ai_platform = get_option('binaryph_ai_seo_default_ai', 'openrouter');
    $keywords = binaryph_ai_seo_get_focus_keywords($title, $ai_platform);
    wp_send_json_success($keywords[0] ?? 'No keyword found');
}
?>