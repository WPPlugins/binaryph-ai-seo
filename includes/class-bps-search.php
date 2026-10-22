<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

/**
 * External web-search layer with its own load balancing + failover, used to inject
 * fresh SERP context into AI prompts for providers without native search.
 *
 * Engines:
 *   brave         - Brave Search API (X-Subscription-Token).
 *   google_pse    - Google Custom Search JSON API (existing customers only; the API is
 *                   closed to new signups and sunsets 2027-01-01 - the UI says so).
 *   mistral_agent - a user-built Mistral agent called via the Conversations API. Built
 *                   for agents that return Google-CSE-shaped JSON (items[].title/link/
 *                   snippet), with a citation-chunk fallback for any web-search agent.
 *
 * Config lives in `bps_lb_search`:
 *   ['strategy' => 'priority'|'round_robin', 'engines' => [['id','enabled'], ...], 'results' => 5]
 */
class BPS_Search {

    const OPT = 'bps_lb_search';
    const CURSOR_OPT = 'bps_lb_search_cursor';
    const STATS_OPT = 'bps_search_stats';
    const ENGINES = ['brave', 'google_pse', 'mistral_agent'];
    const CACHE_TTL = HOUR_IN_SECONDS;

    /**
     * Normalized config with every engine present.
     * @return array<mixed>
     */
    public static function config(): array {
        $raw = get_option(self::OPT, null);
        $strategy = 'priority';
        $rows = [];
        $results = 5;
        if (is_array($raw)) {
            if (in_array($raw['strategy'] ?? '', ['priority', 'round_robin'], true)) $strategy = $raw['strategy'];
            $results = max(1, min(10, (int) ($raw['results'] ?? 5)));
            foreach ((array) ($raw['engines'] ?? []) as $row) {
                $id = is_array($row) ? (string) ($row['id'] ?? '') : '';
                if (!in_array($id, self::ENGINES, true) || isset($rows[$id])) continue;
                $rows[$id] = ['id' => $id, 'enabled' => !empty($row['enabled'])];
            }
        }
        foreach (self::ENGINES as $id) {
            if (!isset($rows[$id])) $rows[$id] = ['id' => $id, 'enabled' => false];
        }
        return ['strategy' => $strategy, 'engines' => array_values($rows), 'results' => $results];
    }

    /**
     * @param array<mixed> $engines
     * @param int $results
     * @param string $strategy
     */
    public static function save_config($strategy, array $engines, $results): void {
        if (!in_array($strategy, ['priority', 'round_robin'], true)) $strategy = 'priority';
        $rows = [];
        foreach ($engines as $row) {
            $id = is_array($row) ? (string) ($row['id'] ?? '') : '';
            if (!in_array($id, self::ENGINES, true) || isset($rows[$id])) continue;
            $rows[$id] = ['id' => $id, 'enabled' => !empty($row['enabled'])];
        }
        foreach (self::ENGINES as $id) {
            if (!isset($rows[$id])) $rows[$id] = ['id' => $id, 'enabled' => false];
        }
        update_option(self::OPT, [
            'strategy' => $strategy,
            'engines'  => array_values($rows),
            'results'  => max(1, min(10, (int) $results)),
        ]);
    }

    /**
     * @param mixed $id
     * @return mixed
     */
    public static function engine_label($id) {
        $labels = [
            'brave'         => __('Brave Search', 'binaryph-ai-seo'),
            'google_pse'    => __('Google PSE (Custom Search)', 'binaryph-ai-seo'),
            'mistral_agent' => __('Mistral Agent', 'binaryph-ai-seo'),
        ];
        return $labels[$id] ?? $id;
    }

    /**
     * True when the engine has the credentials it needs.
     * @param mixed $id
     * @return bool
     */
    public static function engine_configured($id) {
        switch ($id) {
            case 'brave':
                return self::key('bps_brave_api_key') !== '';
            case 'google_pse':
                return self::key('bps_google_pse_api_key') !== '' && get_option('bps_google_pse_cx', '') !== '';
            case 'mistral_agent':
                return BPS_Providers::api_key('mistral') !== '' && get_option('bps_mistral_search_agent_id', '') !== '';
        }
        return false;
    }

    /** Enabled + configured engines in priority order (strategy applied by query()).
     * @return mixed[] */
    public static function enabled_engines(): array {
        $out = [];
        foreach (self::config()['engines'] as $row) {
            if ($row['enabled'] && self::engine_configured($row['id'])) $out[] = $row['id'];
        }
        return $out;
    }

    public static function available(): bool {
        return !empty(self::enabled_engines());
    }

    /**
     * Run a web search through the engine pool. First engine to return results wins;
     * failures fall through to the next. Results are cached for an hour so failover
     * retries inside one AI-call chain don't repeat the search.
     *
     * @return array<int, array{title:string,url:string,snippet:string}>
     * @param mixed $count
     * @param string $q
     */
    public static function query($q, $count = null): array {
        $q = trim(wp_strip_all_tags((string) $q));
        if ($q === '') return [];
        $config = self::config();
        $count = max(1, min(10, (int) ($count ?: $config['results'])));

        $cache_key = 'bps_search_' . md5($q . '|' . $count);
        $cached = get_transient($cache_key);
        if (is_array($cached)) return $cached;

        $engines = self::enabled_engines();
        if (empty($engines)) return [];
        if ($config['strategy'] === 'round_robin' && count($engines) > 1) {
            $cursor = (int) get_option(self::CURSOR_OPT, 0);
            update_option(self::CURSOR_OPT, ($cursor + 1) % 1000000, false);
            $offset = $cursor % count($engines);
            $engines = array_merge(array_slice($engines, $offset), array_slice($engines, 0, $offset));
        }

        foreach ($engines as $engine) {
            $results = self::query_engine($engine, $q, $count);
            if (is_array($results) && !empty($results)) {
                self::record_use($engine);
                set_transient($cache_key, $results, self::CACHE_TTL);
                return $results;
            }
        }
        // Negative cache: a failed/empty search must not be re-run for every provider in
        // the AI failover chain (each Brave timeout is 15s - a bad engine would multiply
        // across attempts and calls). Short TTL so recovery is quick.
        set_transient($cache_key, [], 5 * MINUTE_IN_SECONDS);
        return [];
    }

    /**
     * One engine, one query. Public so the settings-tab Test button can target a
     * specific engine. Returns results array, [] for empty, WP_Error for hard failure.
     * @param int $count
     * @param mixed $engine
     * @param string $q
     * @return mixed
     */
    public static function query_engine($engine, $q, $count = 5) {
        $count = max(1, min(10, (int) $count));
        switch ($engine) {
            case 'brave':
                return self::query_brave($q, $count);
            case 'google_pse':
                return self::query_google_pse($q, $count);
            case 'mistral_agent':
                return self::query_mistral_agent($q, $count);
        }
        return new WP_Error('unknown_engine', __('Unknown search engine.', 'binaryph-ai-seo'));
    }

    /**
     * @param int $count
     * @param mixed $q
     * @return list<array<string, string>>|WP_Error
     */
    private static function query_brave($q, $count) {
        $key = self::key('bps_brave_api_key');
        if ($key === '') return new WP_Error('no_key', __('No Brave API key saved.', 'binaryph-ai-seo'));
        // http_build_query RFC-encodes every value - post titles contain &, #, and
        // entities, and focus keywords are user input (a raw value could inject extra
        // query parameters into this server-side request).
        $url = 'https://api.search.brave.com/res/v1/web/search?' . http_build_query([
            'q'     => $q,
            'count' => $count,
        ]);
        $response = wp_remote_get($url, [
            'headers' => ['X-Subscription-Token' => $key, 'Accept' => 'application/json'],
            'timeout' => 15,
        ]);
        $data = self::decode_or_error($response, 'brave');
        if (is_wp_error($data)) return $data;
        $out = [];
        foreach ((array) (($data['web'] ?? [])['results'] ?? []) as $r) {
            $out[] = [
                'title'   => (string) ($r['title'] ?? ''),
                'url'     => (string) ($r['url'] ?? ''),
                'snippet' => (string) ($r['description'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * @param int $count
     * @param mixed $q
     * @return list<array<string, string>>|WP_Error
     */
    private static function query_google_pse($q, $count) {
        $key = self::key('bps_google_pse_api_key');
        $cx  = get_option('bps_google_pse_cx', '');
        if ($key === '' || $cx === '') return new WP_Error('no_key', __('Google PSE key or engine ID (cx) missing.', 'binaryph-ai-seo'));
        // RFC-encoded - a crafted focus keyword must not be able to smuggle extra
        // parameters (e.g. an attacker-controlled cx/key) into this request.
        $url = 'https://www.googleapis.com/customsearch/v1?' . http_build_query([
            'key' => $key,
            'cx'  => $cx,
            'q'   => $q,
            'num' => $count,
        ]);
        $response = wp_remote_get($url, ['timeout' => 15]);
        $data = self::decode_or_error($response, 'google_pse');
        if (is_wp_error($data)) return $data;
        $out = [];
        foreach ((array) ($data['items'] ?? []) as $r) {
            $out[] = [
                'title'   => (string) ($r['title'] ?? ''),
                'url'     => (string) ($r['link'] ?? ''),
                'snippet' => (string) ($r['snippet'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * Calls the user's Mistral agent via the Conversations API (stateless one-shot).
     * Primary parse path expects Google-CSE-shaped JSON from a JSON-Schema agent
     * (items[].title/link/snippet); falls back to tool_reference citation chunks so any
     * web-search agent still yields usable results.
     * @param int $count
     * @param mixed $q
     * @return array<mixed>|WP_Error
     */
    private static function query_mistral_agent($q, $count) {
        $key = BPS_Providers::api_key('mistral');
        $agent_id = (string) get_option('bps_mistral_search_agent_id', '');
        if ($key === '' || $agent_id === '') return new WP_Error('no_key', __('Mistral key or agent not configured.', 'binaryph-ai-seo'));

        $response = wp_remote_post('https://api.mistral.ai/v1/conversations', [
            'headers' => [
                'Authorization' => 'Bearer ' . $key,
                'Content-Type'  => 'application/json',
                'Accept'        => 'application/json',
            ],
            'body'    => wp_json_encode([
                'agent_id' => $agent_id,
                'inputs'   => $q,
                'stream'   => false,
                'store'    => false,
            ]),
            'timeout' => 45, // agent does a live web search + generation; slower than plain chat
        ]);
        $data = self::decode_or_error($response, 'mistral_agent');
        if (is_wp_error($data)) return $data;

        $text = '';
        $references = [];
        foreach ((array) ($data['outputs'] ?? []) as $entry) {
            if (($entry['type'] ?? '') !== 'message.output') continue;
            $content = $entry['content'] ?? '';
            if (is_string($content)) {
                $text .= $content;
                continue;
            }
            foreach ((array) $content as $chunk) {
                $ctype = $chunk['type'] ?? '';
                if ($ctype === 'text') {
                    $text .= (string) ($chunk['text'] ?? '');
                } elseif ($ctype === 'tool_reference') {
                    $references[] = [
                        'title'   => (string) ($chunk['title'] ?? ''),
                        'url'     => (string) ($chunk['url'] ?? ''),
                        'snippet' => '',
                    ];
                }
            }
        }

        // Primary: the agent was instructed to answer with CSE-shaped JSON.
        $parsed = self::parse_cse_json($text);
        if (!empty($parsed)) return array_slice($parsed, 0, $count);

        // Fallback: citation chunks from the web_search connector.
        if (!empty($references)) return array_slice($references, 0, $count);

        return [];
    }

    /**
     * Extract items[] from CSE-shaped JSON text (tolerates markdown fences).
     * @param string $text
     * @return list<array<string, string>>
     */
    private static function parse_cse_json($text) {
        $text = trim((string) $text);
        if ($text === '') return [];
        // Strip ```json fences if the model wrapped its output.
        $text = preg_replace('/^```(?:json)?\s*|\s*```$/', '', $text);
        $data = json_decode($text, true);
        if (!is_array($data)) {
            // Last resort: grab the outermost JSON object embedded in prose.
            if (preg_match('/\{.*\}/s', $text, $m)) $data = json_decode($m[0], true);
        }
        if (!is_array($data)) return [];
        $out = [];
        foreach ((array) ($data['items'] ?? []) as $r) {
            if (!is_array($r)) continue;
            $url = (string) ($r['link'] ?? ($r['url'] ?? ''));
            $title = (string) ($r['title'] ?? '');
            if ($url === '' && $title === '') continue;
            $out[] = [
                'title'   => $title,
                'url'     => $url,
                'snippet' => (string) ($r['snippet'] ?? ($r['description'] ?? '')),
            ];
        }
        return $out;
    }

    /**
     * Formats results as a prompt-context block. Kept compact - this precedes the real
     * instruction, and models treat it as reference material.
     * @param string $q
     * @param array<int, array<string, string>> $results
     */
    public static function format_for_prompt(array $results, $q): string {
        if (empty($results)) return '';
        $lines = [];
        $i = 1;
        foreach (array_slice($results, 0, 10) as $r) {
            $title = trim((string) $r['title']);
            $snippet = trim(preg_replace('/\s+/', ' ', (string) $r['snippet']));
            if (function_exists('mb_substr')) $snippet = mb_substr($snippet, 0, 200);
            else $snippet = substr($snippet, 0, 200);
            $lines[] = $i . '. ' . $title . ($snippet !== '' ? ': ' . $snippet : '');
            $i++;
        }
        return "Current web search results for \"$q\":\n" . implode("\n", $lines)
            . "\n\nUse these results as up-to-date context for the task below.\n\n";
    }

    /**
     * Fetch the user's Mistral agents for the settings picker. Tries the current
     * cursor-paginated endpoint, falls back to the deprecated flat list.
     *
     * @return array<int, array{id:string,name:string,model:string}>|WP_Error
     */
    public static function fetch_mistral_agents() {
        $key = BPS_Providers::api_key('mistral');
        if ($key === '') return new WP_Error('no_key', __('Save a Mistral API key first.', 'binaryph-ai-seo'));
        $headers = ['Authorization' => 'Bearer ' . $key, 'Accept' => 'application/json'];

        $rows = [];
        $response = wp_remote_get('https://api.mistral.ai/v1/agents/pages', ['headers' => $headers, 'timeout' => 15]);
        if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) < 400) {
            $data = json_decode(wp_remote_retrieve_body($response), true);
            if (is_array($data)) $rows = (array) ($data['data'] ?? []);
        }
        if (empty($rows)) {
            // Deprecated endpoint returns a bare array of agent objects.
            $response = wp_remote_get('https://api.mistral.ai/v1/agents?page=0&page_size=100', ['headers' => $headers, 'timeout' => 15]);
            if (is_wp_error($response)) return $response;
            if (wp_remote_retrieve_response_code($response) >= 400) {
                return new WP_Error('http_error', __('Mistral rejected the agents request: check the API key.', 'binaryph-ai-seo'));
            }
            $data = json_decode(wp_remote_retrieve_body($response), true);
            if (is_array($data)) $rows = isset($data['data']) ? (array) $data['data'] : $data;
        }

        $out = [];
        foreach ($rows as $agent) {
            if (!is_array($agent) || empty($agent['id'])) continue;
            $out[] = [
                'id'    => (string) $agent['id'],
                'name'  => (string) ($agent['name'] ?? $agent['id']),
                'model' => (string) ($agent['model'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * Daily per-engine usage counters, for quota awareness in the settings UI.
     * @param mixed $engine
     */
    public static function record_use($engine): void {
        $stats = get_option(self::STATS_OPT, []);
        if (!is_array($stats)) $stats = [];
        $today = wp_date('Y-m-d');
        // Keep only today + yesterday so the option stays tiny.
        foreach (array_keys($stats) as $day) {
            if ($day !== $today && $day !== wp_date('Y-m-d', strtotime('-1 day'))) unset($stats[$day]);
        }
        if (!isset($stats[$today])) $stats[$today] = [];
        $stats[$today][$engine] = (int) ($stats[$today][$engine] ?? 0) + 1;
        update_option(self::STATS_OPT, $stats, false);
    }

    /**
     * @param mixed $engine
     */
    public static function uses_today($engine): int {
        $stats = get_option(self::STATS_OPT, []);
        if (!is_array($stats)) return 0;
        $day = (array) ($stats[wp_date('Y-m-d')] ?? []);
        return (int) ($day[$engine] ?? 0);
    }

    /**
     * @param string $option
     */
    private static function key($option): string {
        $raw = get_option($option, '');
        if (!$raw) return '';
        $key = BPS_Crypto::decrypt($raw);
        if (!$key && !BPS_Crypto::is_encrypted($raw)) $key = $raw;
        return is_string($key) ? $key : '';
    }

    /**
     * Shared HTTP response handling: WP_Error passthrough, HTTP>=400 to WP_Error, JSON decode.
     * @param string $engine
     * @param array<mixed>|WP_Error $response
     * @return array<mixed, mixed>|WP_Error
     */
    private static function decode_or_error($response, $engine) {
        if (is_wp_error($response)) return $response;
        $code = wp_remote_retrieve_response_code($response);
        if ($code >= 400) {
            /* translators: 1: search engine id, 2: HTTP status code */
            return new WP_Error('http_error', sprintf(__('%1$s returned HTTP %2$d.', 'binaryph-ai-seo'), self::engine_label($engine), $code));
        }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($data)) return new WP_Error('bad_json', __('Search engine returned unparseable JSON.', 'binaryph-ai-seo'));
        return $data;
    }
}
