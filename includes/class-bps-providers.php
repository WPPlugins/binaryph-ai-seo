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
     * @return array<string, array<mixed>> id => definition
     */
    public static function all(): array {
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
                'default_model'  => 'gemini-flash-latest', // stable alias - survives model retirements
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
                'default_model'  => 'gemma3', // multimodal, so the default also covers image alt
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

    /**
     * @return array<mixed>
     */
    public static function ids(): array {
        return array_keys(self::all());
    }

    /**
     * @param mixed $id
     * @return array<mixed>|null
     */
    public static function get($id) {
        $all = self::all();
        return $all[$id] ?? null;
    }

    /**
     * @param mixed $id
     * @return mixed
     */
    public static function label($id) {
        $def = self::get($id);
        return $def ? $def['label'] : ucfirst((string) $id);
    }

    /**
     * @param mixed $id
     * @return mixed
     */
    public static function supports_native_search($id) {
        $def = self::get($id);
        return $def && $def['native_search'] !== '' ? $def['native_search'] : '';
    }

    /**
     * Decrypted API key for a provider, honoring legacy option names and legacy
     * plaintext storage. Empty string when no usable key exists.
     * @param mixed $id
     */
    public static function api_key($id): string {
        $raw = get_option("bps_{$id}_api_key", '');
        if (!$raw) $raw = get_option("binaryph_ai_seo_{$id}_api_key", '');
        if (!$raw) return '';
        $key = BPS_Crypto::decrypt($raw);
        // decrypt() returns non-prefixed values unchanged, so a falsy result for a
        // non-empty raw value can only mean an encrypted blob that failed to open
        // (salt rotation, migrated DB) - treat as missing rather than sending ciphertext.
        if (!$key && !BPS_Crypto::is_encrypted($raw)) $key = $raw;
        return is_string($key) ? $key : '';
    }

    /**
     * True when the provider has what it needs to accept a request (key / local URL).
     * @param mixed $id
     * @return bool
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
     * bps_ai_model (only when this provider is the legacy primary - kept so
     * un-migrated installs behave exactly as before), then the registry default.
     * @param mixed $id
     * @return mixed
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
     * @param mixed $id
     * @param mixed $model
     * @return bool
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

    /**
     * Cached model list (no network). Empty array when never fetched.
     * @param mixed $id
     * @return array<mixed>
     */
    public static function models_cached($id) {
        $cached = get_transient('bps_models_' . $id);
        return is_array($cached) ? $cached : [];
    }

    /**
     * Fetch + normalize the provider's model list. Free models sort first and carry
     * free=true for the "(free)" label. Returns array on success, WP_Error on failure.
     *
     * @return array<int, array{id:string,label:string,free:bool,vision:bool}>|WP_Error
     * @param mixed $id
     * @param bool $refresh
     * @param mixed $timeout
     */
    public static function fetch_models($id, $refresh = false, $timeout = 15) {
        $def = self::get($id);
        if (!$def) return new WP_Error('unknown_provider', __('Unknown provider.', 'binaryph-ai-seo'));
        $timeout = max(3, min(15, (int) $timeout));
        // grok can issue TWO sequential requests (language-models + the /v1/models
        // fallback below); split the budget so the pair stays within what the caller  - 
        // possibly the deadline-clamped cron vision gate - allotted.
        if ($id === 'grok') $timeout = max(3, (int) floor($timeout / 2));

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
                // Public / local - no auth needed.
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

        $response = wp_remote_get($url, ['headers' => $headers, 'timeout' => $timeout]);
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
            // /v1/language-models can be unavailable on some accounts - fall back to the
            // minimal OpenAI-shaped /v1/models list.
            $fallback = wp_remote_get('https://api.x.ai/v1/models', ['headers' => $headers, 'timeout' => $timeout]);
            if (!is_wp_error($fallback) && wp_remote_retrieve_response_code($fallback) < 400) {
                $fb = json_decode(wp_remote_retrieve_body($fallback), true);
                // The minimal list carries no modality info - flag vision from the model
                // name, or every grok model caches vision=false and image calls to a
                // genuinely multimodal grok-4 are skipped for each 6h cache cycle.
                if (is_array($fb)) $models = self::normalize_openai_list($fb, false, [self::vision_fallback_pattern('grok') => 'vision']);
            }
        }
        if (empty($models)) return new WP_Error('no_models', __('No usable models found in the provider response.', 'binaryph-ai-seo'));

        // Free first, then alphabetical - the UI relies on this ordering.
        usort($models, function ($a, $b) {
            if ($a['free'] !== $b['free']) return $a['free'] ? -1 : 1;
            return strcasecmp($a['id'], $b['id']);
        });

        set_transient('bps_models_' . $id, $models, self::MODELS_CACHE_TTL);
        return $models;
    }

    /**
     * @return array<int, array{id:string,label:string,free:bool,vision:bool}>
     * @param array<mixed, mixed> $data
     * @param mixed $id
     */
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
                    // Chat-usable text models only - drop embedding/media/special-purpose entries.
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
                        // Llama-4 maverick/scout and explicit -vision- models accept image
                        // parts; Groq's qwen3 models are text-only reasoning models and 400
                        // on content arrays despite the "qwen" name.
                        'vision' => (bool) preg_match('/maverick|scout|vision/i', $mid),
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
                    // /api/tags carries no capability info - flag vision from the name.
                    $out[] = ['id' => $mid, 'label' => $mid, 'free' => true, 'vision' => (bool) preg_match(self::vision_fallback_pattern('ollama'), $mid)];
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
     * @param array<mixed> $data           Decoded response.
     * @param bool  $free           Whether every model counts as free.
     * @param array<mixed> $vision_patterns Map of regex => 'vision' for flagging vision models.
     * @return list<array<string, bool|string>>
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
     * Vision check for image-alt calls. Unknown must NOT mean capable: on cron-only
     * sites the model cache is usually cold (only the settings model picker used to
     * populate it), and the old assume-capable fallback sent multimodal content arrays
     * to text-only default models - Groq answers that with HTTP 400
     * "messages[0].content must be a string" on every alt call. Resolution order:
     * cached list → one on-demand fetch (failure negative-cached 15 min so a dead
     * models endpoint can't add 15s to every image call) → static per-provider
     * model-name patterns. A skipped provider fails over; a doomed request just burns
     * the chain slot and cools the provider.
     * @param int $fetch_timeout
     * @param mixed $id
     * @param mixed $model
     * @return bool
     */
    public static function model_supports_vision($id, $model, $fetch_timeout = 15) {
        $def = self::get($id);
        if (!$def) return false;
        if (empty($def['vision'])) return false;
        // Local ollama's /api/tags has no capability metadata, so a list fetch adds
        // nothing - decide from the model name alone. Unknown names fail closed like
        // every other provider: a text-only model (llama3, mistral…) handed an image
        // silently ignores it and hallucinates alt text. (openwebui is denied above via
        // its registry vision=false - with no capability signal for arbitrary fronted
        // models, sending content arrays blind would reintroduce the doomed-request bug.)
        if ($def['family'] === 'ollama') {
            return (bool) preg_match(self::vision_fallback_pattern($id), (string) $model);
        }

        $cached = self::models_cached($id);
        // $fetch_timeout < 3 means the caller has no time budget left for a network
        // fetch - fall straight through to the static patterns.
        if (empty($cached) && $fetch_timeout >= 3 && !get_transient('bps_models_unavailable_' . $id)) {
            $fetched = self::fetch_models($id, false, $fetch_timeout);
            if (is_array($fetched)) {
                $cached = $fetched;
            } else {
                set_transient('bps_models_unavailable_' . $id, 1, 15 * MINUTE_IN_SECONDS);
            }
        }
        foreach ($cached as $m) {
            if ($m['id'] === $model) return !empty($m['vision']);
        }
        return (bool) preg_match(self::vision_fallback_pattern($id), (string) $model);
    }

    /**
     * Model-name patterns used only when the live model list is unavailable or the
     * selected model id is absent from it. Deliberately conservative: a false negative
     * skips one provider for one image call (the chain fails over, and the cron's
     * keyword/title fallback still fills the alt); a false positive sends a request
     * the provider is guaranteed to 400.
     * @param mixed $id
     */
    private static function vision_fallback_pattern($id): string {
        switch ($id) {
            case 'groq':         return '/maverick|scout|vision/i';
            case 'cerebras':     return '/gemma/i'; // matches the registry note: gemma only
            case 'gemini':       return '/gemini|gemma/i'; // all generateContent models accept images
            case 'mistral':      return '/pixtral|mistral-(small|medium|large)/i';
            case 'grok':         return '/grok-[4-9]|vision/i';
            case 'openrouter':   return '/vision|-vl\b|pixtral|maverick|scout|llama-4|gpt-4o|gpt-4\.1|gpt-5|claude|gemini|gemma-3/i';
            case 'pollinations': return '/openai|gpt|gemini|claude|vision/i';
        }
        if ($id === 'ollama') {
            // Ollama library tags ("gemma3:4b", "qwen2.5vl:7b", "llama3.2-vision"). gemma3
            // 1b/270m and gemma3n are text-only in Ollama, hence the lookaheads.
            return '/llava|vision|gemma3(?!n)(?!:(?:1b|270m)\b)|qwen[\d.]*-?vl|llama4|minicpm-v|moondream|mistral-small3\.[12]/i';
        }
        return '/$^/'; // unknown provider: match nothing
    }
}
