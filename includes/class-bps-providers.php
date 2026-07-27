<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

/**
 * Central AI-provider registry. Single source of truth for every provider the plugin can
 * talk to: endpoints, auth style, request/response family, native-search capability,
 * free-tier labeling rules, and live model-list fetching.
 *
 * API families:
 *  - 'openai': OpenAI-compatible chat completions (groq, cerebras, mistral, grok,
 *    openrouter, pollinations, openwebui). One request builder + one parser covers all.
 *  - 'gemini': Google generateContent shape.
 *  - 'ollama': local /api/generate shape.
 */
class BPS_Providers {

    const MODELS_CACHE_TTL = 6 * HOUR_IN_SECONDS;

    /**
     * @return array<string, array> id => definition
     */
    public static function all() {
        return [
            'groq' => [
                'label'          => __('Groq', 'binaryph-ai-seo'),
                'family'         => 'openai',
                'endpoint'       => 'https://api.groq.com/openai/v1/chat/completions',
                'models_url'     => 'https://api.groq.com/openai/v1/models',
                'default_model'  => 'llama-3.3-70b-versatile',
                'needs_key'      => true,
                'native_search'  => 'groq_compound',
                'vision'         => true,
                'free'           => 'all', // whole API has a rate-limited free plan
                'key_url'        => 'https://console.groq.com/keys',
            ],
            'gemini' => [
                'label'          => __('Google Gemini', 'binaryph-ai-seo'),
                'family'         => 'gemini',
                'endpoint'       => 'https://generativelanguage.googleapis.com/v1beta/models/{model}:generateContent',
                'models_url'     => 'https://generativelanguage.googleapis.com/v1beta/models?pageSize=200',
                'default_model'  => 'gemini-2.5-flash',
                'needs_key'      => true,
                'native_search'  => 'gemini_tool',
                'vision'         => true,
                'free'           => 'model', // flash/lite families have a free tier; pro-class is paid
                'key_url'        => 'https://aistudio.google.com/app/apikey',
            ],
            'cerebras' => [
                'label'          => __('Cerebras', 'binaryph-ai-seo'),
                'family'         => 'openai',
                'endpoint'       => 'https://api.cerebras.ai/v1/chat/completions',
                'models_url'     => 'https://api.cerebras.ai/v1/models',
                'default_model'  => 'gpt-oss-120b',
                'needs_key'      => true,
                'native_search'  => '',
                'vision'         => true, // gemma-4-31b only
                'inline_images'  => true, // API rejects remote image URLs; images must be data URIs
                'free'           => 'all', // free-trial tier covers all serverless models
                'key_url'        => 'https://cloud.cerebras.ai/',
            ],
            'mistral' => [
                'label'          => __('Mistral AI', 'binaryph-ai-seo'),
                'family'         => 'openai',
                'endpoint'       => 'https://api.mistral.ai/v1/chat/completions',
                'models_url'     => 'https://api.mistral.ai/v1/models',
                'default_model'  => 'mistral-small-latest',
                'needs_key'      => true,
                'native_search'  => '', // web_search lives in the Conversations/Agents API, not chat completions
                'vision'         => true,
                'free'           => 'all', // Experiment plan: all API models, rate-limited
                'key_url'        => 'https://console.mistral.ai/api-keys',
            ],
            'openrouter' => [
                'label'          => __('OpenRouter', 'binaryph-ai-seo'),
                'family'         => 'openai',
                'endpoint'       => 'https://openrouter.ai/api/v1/chat/completions',
                'models_url'     => 'https://openrouter.ai/api/v1/models',
                'default_model'  => 'deepseek/deepseek-r1-0528-qwen3-8b:free',
                'needs_key'      => true,
                'native_search'  => 'openrouter_plugin',
                'vision'         => true,
                'free'           => 'model', // ':free' variants / zero pricing
                'key_url'        => 'https://openrouter.ai/keys',
            ],
            'pollinations' => [
                'label'          => __('Pollinations', 'binaryph-ai-seo'),
                'family'         => 'openai',
                'endpoint'       => 'https://gen.pollinations.ai/v1/chat/completions',
                'models_url'     => 'https://gen.pollinations.ai/text/models',
                'default_model'  => 'openai-fast',
                'needs_key'      => true,
                'native_search'  => '',
                'vision'         => true,
                'free'           => 'model', // models without paid_only are usable on quest credits
                'key_url'        => 'https://enter.pollinations.ai',
            ],
            'grok' => [
                'label'          => __('xAI Grok', 'binaryph-ai-seo'),
                'family'         => 'openai',
                'endpoint'       => 'https://api.x.ai/v1/chat/completions',
                'models_url'     => 'https://api.x.ai/v1/language-models',
                'default_model'  => 'grok-4.3',
                'needs_key'      => true,
                'native_search'  => '', // Live Search retired Jan 2026 (HTTP 410); Agent Tools needs /v1/responses
                'vision'         => true,
                'free'           => 'none',
                'key_url'        => 'https://console.x.ai/',
            ],
            'ollama' => [
                'label'          => __('Ollama (local)', 'binaryph-ai-seo'),
                'family'         => 'ollama',
                'endpoint'       => 'http://localhost:11434/api/generate',
                'models_url'     => 'http://localhost:11434/api/tags',
                'default_model'  => 'llama2',
                'needs_key'      => false,
                'native_search'  => '',
                'vision'         => true,
                'free'           => 'all',
                'key_url'        => 'https://ollama.com/',
            ],
            'openwebui' => [
                'label'          => __('OpenWebUI (self-hosted)', 'binaryph-ai-seo'),
                'family'         => 'openai',
                'endpoint'       => '', // built from bps_openwebui_instance_url
                'models_url'     => '',
                'default_model'  => 'llama3.1',
                'needs_key'      => true,
                'native_search'  => '',
                'vision'         => false,
                'free'           => 'all',
                'key_url'        => 'https://openwebui.com/',
            ],
        ];
    }

    public static function ids() {
        return array_keys(self::all());
    }

    public static function get($id) {
        $all = self::all();
        return $all[$id] ?? null;
    }

    public static function label($id) {
        $def = self::get($id);
        return $def ? $def['label'] : ucfirst((string) $id);
    }

    public static function supports_native_search($id) {
        $def = self::get($id);
        return $def && $def['native_search'] !== '' ? $def['native_search'] : '';
    }

    /**
     * Decrypted API key for a provider, honoring legacy option names and legacy
     * plaintext storage. Empty string when no usable key exists.
     */
    public static function api_key($id) {
        $raw = get_option("bps_{$id}_api_key", '');
        if (!$raw) $raw = get_option("binaryph_ai_seo_{$id}_api_key", '');
        if (!$raw) return '';
        $key = BPS_Crypto::decrypt($raw);
        // decrypt() returns non-prefixed values unchanged, so a falsy result for a
        // non-empty raw value can only mean an encrypted blob that failed to open
        // (salt rotation, migrated DB) — treat as missing rather than sending ciphertext.
        if (!$key && !BPS_Crypto::is_encrypted($raw)) $key = $raw;
        return is_string($key) ? $key : '';
    }

    /**
     * True when the provider has what it needs to accept a request (key / local URL).
     */
    public static function is_configured($id) {
        $def = self::get($id);
        if (!$def) return false;
        if ($id === 'openwebui' && get_option('bps_openwebui_instance_url', get_option('binaryph_ai_seo_openwebui_instance_url', '')) === '') return false;
        if (!$def['needs_key']) return true;
        return self::api_key($id) !== '';
    }

    /**
     * Effective model for a provider: per-provider option, then the legacy global
     * bps_ai_model (only when this provider is the legacy primary — kept so
     * un-migrated installs behave exactly as before), then the registry default.
     */
    public static function model_for($id) {
        $model = (string) get_option("bps_{$id}_model", '');
        if ($model !== '') return $model;
        if ($id === get_option('bps_default_ai', '')) {
            $legacy = (string) get_option('bps_ai_model', '');
            if ($legacy !== '') return $legacy;
        }
        $def = self::get($id);
        return $def ? $def['default_model'] : '';
    }

    /**
     * Free-tier heuristic for the "(free)" label and the prefer-free routing strategy.
     * Uses the cached model list when it carries per-model info (openrouter,
     * pollinations); otherwise falls back to provider-level knowledge.
     */
    public static function is_free_model($id, $model) {
        $def = self::get($id);
        if (!$def) return false;
        if ($def['free'] === 'all') return true;
        if ($def['free'] === 'none') return false;

        // Model-dependent providers.
        $model = (string) $model;
        $cached = self::models_cached($id);
        if ($cached) {
            foreach ($cached as $m) {
                if ($m['id'] === $model) return !empty($m['free']);
            }
        }
        switch ($id) {
            case 'openrouter':
                return substr($model, -5) === ':free';
            case 'gemini':
                return (bool) preg_match('/flash|lite|gemma/i', $model);
            case 'pollinations':
                return true; // default model set is quest-credit usable
        }
        return false;
    }

    /** Cached model list (no network). Empty array when never fetched. */
    public static function models_cached($id) {
        $cached = get_transient('bps_models_' . $id);
        return is_array($cached) ? $cached : [];
    }

    /**
     * Fetch + normalize the provider's model list. Free models sort first and carry
     * free=true for the "(free)" label. Returns array on success, WP_Error on failure.
     *
     * @return array<int, array{id:string,label:string,free:bool,vision:bool}>|WP_Error
     */
    public static function fetch_models($id, $refresh = false) {
        $def = self::get($id);
        if (!$def) return new WP_Error('unknown_provider', __('Unknown provider.', 'binaryph-ai-seo'));

        if (!$refresh) {
            $cached = get_transient('bps_models_' . $id);
            if (is_array($cached)) return $cached;
        }

        $url = $def['models_url'];
        $headers = ['Accept' => 'application/json'];
        $key = self::api_key($id);

        switch ($id) {
            case 'gemini':
                if ($key === '') return new WP_Error('no_key', __('Add and save an API key first.', 'binaryph-ai-seo'));
                $headers['x-goog-api-key'] = $key;
                break;
            case 'pollinations':
            case 'ollama':
                // Public / local — no auth needed.
                break;
            case 'openwebui':
                $instance = get_option('bps_openwebui_instance_url', get_option('binaryph_ai_seo_openwebui_instance_url', ''));
                if ($instance === '') return new WP_Error('no_url', __('Set the OpenWebUI instance URL first.', 'binaryph-ai-seo'));
                $url = rtrim($instance, '/') . '/api/models';
                if ($key !== '') $headers['Authorization'] = 'Bearer ' . $key;
                break;
            case 'openrouter':
                // Public endpoint; auth optional.
                if ($key !== '') $headers['Authorization'] = 'Bearer ' . $key;
                break;
            default:
                if ($key === '') return new WP_Error('no_key', __('Add and save an API key first.', 'binaryph-ai-seo'));
                $headers['Authorization'] = 'Bearer ' . $key;
        }

        $response = wp_remote_get($url, ['headers' => $headers, 'timeout' => 15]);
        if (is_wp_error($response)) return $response;
        $code = wp_remote_retrieve_response_code($response);
        if ($code >= 400) {
            /* translators: %d: HTTP status code returned by the provider's models endpoint */
            return new WP_Error('http_error', sprintf(__('Provider replied with HTTP %d.', 'binaryph-ai-seo'), $code));
        }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($data)) return new WP_Error('bad_json', __('Provider returned unparseable JSON.', 'binaryph-ai-seo'));

        $models = self::normalize_models($id, $data);
        if (empty($models) && $id === 'grok') {
            // /v1/language-models can be unavailable on some accounts — fall back to the
            // minimal OpenAI-shaped /v1/models list.
            $fallback = wp_remote_get('https://api.x.ai/v1/models', ['headers' => $headers, 'timeout' => 15]);
            if (!is_wp_error($fallback) && wp_remote_retrieve_response_code($fallback) < 400) {
                $fb = json_decode(wp_remote_retrieve_body($fallback), true);
                if (is_array($fb)) $models = self::normalize_openai_list($fb, false, []);
            }
        }
        if (empty($models)) return new WP_Error('no_models', __('No usable models found in the provider response.', 'binaryph-ai-seo'));

        // Free first, then alphabetical — the UI relies on this ordering.
        usort($models, function ($a, $b) {
            if ($a['free'] !== $b['free']) return $a['free'] ? -1 : 1;
            return strcasecmp($a['id'], $b['id']);
        });

        set_transient('bps_models_' . $id, $models, self::MODELS_CACHE_TTL);
        return $models;
    }

    /** @return array<int, array{id:string,label:string,free:bool,vision:bool}> */
    private static function normalize_models($id, array $data) {
        switch ($id) {
            case 'gemini':
                $out = [];
                foreach ((array) ($data['models'] ?? []) as $m) {
                    $name = (string) ($m['name'] ?? '');
                    $mid = preg_replace('#^models/#', '', $name);
                    if ($mid === '') continue;
                    $methods = (array) ($m['supportedGenerationMethods'] ?? []);
                    if (!in_array('generateContent', $methods, true)) continue;
                    // Chat-usable text models only — drop embedding/media/special-purpose entries.
                    if (preg_match('/embedding|imagen|veo|aqa|tts|image-generation|native-audio|live/i', $mid)) continue;
                    $out[] = [
                        'id'     => $mid,
                        'label'  => (string) ($m['displayName'] ?? $mid),
                        'free'   => (bool) preg_match('/flash|lite|gemma/i', $mid),
                        'vision' => true, // all current generateContent Gemini models accept images
                    ];
                }
                return $out;

            case 'groq':
                $out = [];
                foreach ((array) ($data['data'] ?? []) as $m) {
                    $mid = (string) ($m['id'] ?? '');
                    if ($mid === '' || (isset($m['active']) && !$m['active'])) continue;
                    // Text-generation models only.
                    if (preg_match('/whisper|tts|orpheus|guard|allam/i', $mid)) continue;
                    $out[] = [
                        'id'     => $mid,
                        'label'  => $mid,
                        'free'   => true,
                        'vision' => (bool) preg_match('/qwen3|maverick|scout|vision/i', $mid),
                    ];
                }
                return $out;

            case 'cerebras':
                return self::normalize_openai_list($data, true, ['/gemma/i' => 'vision']);

            case 'mistral':
                $out = [];
                $seen = [];
                foreach ((array) ($data['data'] ?? []) as $m) {
                    $mid = (string) ($m['id'] ?? '');
                    if ($mid === '' || isset($seen[$mid])) continue;
                    if (!empty($m['archived'])) continue;
                    $caps = (array) ($m['capabilities'] ?? []);
                    if (isset($caps['completion_chat']) && !$caps['completion_chat']) continue;
                    $seen[$mid] = true;
                    $out[] = [
                        'id'     => $mid,
                        'label'  => (string) ($m['name'] ?? $mid),
                        'free'   => true, // Experiment plan covers all API models
                        'vision' => !empty($caps['vision']),
                    ];
                }
                return $out;

            case 'openrouter':
                $out = [];
                foreach ((array) ($data['data'] ?? []) as $m) {
                    $mid = (string) ($m['id'] ?? '');
                    if ($mid === '') continue;
                    $pricing = (array) ($m['pricing'] ?? []);
                    $free = substr($mid, -5) === ':free'
                        || ((($pricing['prompt'] ?? '') === '0') && (($pricing['completion'] ?? '') === '0'));
                    $modalities = (array) (($m['architecture'] ?? [])['input_modalities'] ?? []);
                    $out[] = [
                        'id'     => $mid,
                        'label'  => (string) ($m['name'] ?? $mid),
                        'free'   => $free,
                        'vision' => in_array('image', $modalities, true),
                    ];
                }
                return $out;

            case 'pollinations':
                $out = [];
                // gen.pollinations.ai/text/models returns a top-level array.
                $rows = array_values(array_filter($data, 'is_array'));
                foreach ($rows as $m) {
                    $mid = (string) ($m['name'] ?? '');
                    if ($mid === '') continue;
                    $modalities = (array) ($m['input_modalities'] ?? []);
                    $out[] = [
                        'id'     => $mid,
                        'label'  => (string) ($m['title'] ?? $mid),
                        'free'   => empty($m['paid_only']),
                        'vision' => in_array('image', $modalities, true),
                    ];
                }
                return $out;

            case 'grok':
                $out = [];
                foreach ((array) ($data['models'] ?? []) as $m) {
                    $mid = (string) ($m['id'] ?? '');
                    if ($mid === '') continue;
                    $modalities = (array) ($m['input_modalities'] ?? []);
                    $out[] = [
                        'id'     => $mid,
                        'label'  => $mid,
                        'free'   => false,
                        'vision' => in_array('image', $modalities, true),
                    ];
                }
                return $out;

            case 'ollama':
                $out = [];
                foreach ((array) ($data['models'] ?? []) as $m) {
                    $mid = (string) ($m['name'] ?? '');
                    if ($mid === '') continue;
                    $out[] = ['id' => $mid, 'label' => $mid, 'free' => true, 'vision' => true];
                }
                return $out;

            case 'openwebui':
                return self::normalize_openai_list($data, true, []);
        }
        return [];
    }

    /**
     * Normalizer for plain OpenAI-shaped {data:[{id,...}]} lists.
     *
     * @param array $data           Decoded response.
     * @param bool  $free           Whether every model counts as free.
     * @param array $vision_patterns Map of regex => 'vision' for flagging vision models.
     */
    private static function normalize_openai_list(array $data, $free, array $vision_patterns) {
        $out = [];
        foreach ((array) ($data['data'] ?? []) as $m) {
            $mid = (string) ($m['id'] ?? '');
            if ($mid === '') continue;
            $vision = false;
            foreach ($vision_patterns as $pattern => $_flag) {
                if (preg_match($pattern, $mid)) { $vision = true; break; }
            }
            $out[] = [
                'id'     => $mid,
                'label'  => (string) ($m['name'] ?? $mid),
                'free'   => (bool) $free,
                'vision' => $vision,
            ];
        }
        return $out;
    }

    /**
     * Best-effort vision check for image-alt calls: true unless the cached model list
     * positively says the selected model can't take images. Unknown = assume capable
     * (the provider call will fail over gracefully anyway).
     */
    public static function model_supports_vision($id, $model) {
        $def = self::get($id);
        if (!$def) return false;
        if (empty($def['vision'])) return false;
        $cached = self::models_cached($id);
        foreach ($cached as $m) {
            if ($m['id'] === $model) return !empty($m['vision']);
        }
        return true;
    }
}
