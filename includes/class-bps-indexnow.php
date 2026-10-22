<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

/**
 * IndexNow (https://www.indexnow.org/) - tells Bing, Yandex, Seznam, Naver and Yep the
 * moment a URL is published, changed or removed. Bing's index also feeds ChatGPT search
 * and Copilot, so this is the fastest path for fresh content into AI answer engines.
 *
 * Opt-in. Changes are queued and sent in one batched request by a cron event ~1 minute
 * later, so editor saves never wait on the network and a burst of edits costs one call.
 */
class BPS_IndexNow {
    const ENDPOINT   = 'https://api.indexnow.org/indexnow';
    const QUEUE      = 'bps_indexnow_queue';
    const HOOK       = 'bps_indexnow_flush';
    const MAX_URLS   = 10000; // protocol limit per request

    public static function init(): void {
        add_action(self::HOOK, [__CLASS__, 'flush']);
        if (!self::enabled()) return;
        add_action('template_redirect', [__CLASS__, 'maybe_serve_key'], 0);
        add_action('wp_after_insert_post', [__CLASS__, 'on_save'], 20, 4);
        add_action('before_delete_post', [__CLASS__, 'on_delete'], 10, 2);
    }

    public static function enabled(): bool {
        return get_option('bps_indexnow_enabled', '0') === '1';
    }

    /**
     * Submissions only make sense for a public production site - a staging copy pinging
     * with the live host (or a private site announcing itself) would be wrong.
     */
    public static function can_submit(): bool {
        $ok = self::enabled()
            && get_option('blog_public', '1') !== '0'
            && wp_get_environment_type() === 'production';
        return (bool) apply_filters('bps_indexnow_can_submit', $ok);
    }

    public static function key(): string {
        $key = (string) get_option('bps_indexnow_key', '');
        if (!preg_match('/^[a-f0-9]{32}$/', $key)) {
            $key = bin2hex(random_bytes(16));
            update_option('bps_indexnow_key', $key, false);
        }
        return $key;
    }

    /**
     * @return string
     */
    public static function key_url() {
        return home_url('/' . self::key() . '.txt');
    }

    /** Serves /{key}.txt - engines fetch it to verify we own the host. No rewrite rule needed. */
    public static function maybe_serve_key(): void {
        $uri  = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '';
        $path = trim((string) wp_parse_url($uri, PHP_URL_PATH), '/');
        $home = trim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        if ($home !== '' && strpos($path, $home . '/') === 0) $path = substr($path, strlen($home) + 1);
        if ($path !== self::key() . '.txt') return;
        status_header(200);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Robots-Tag: noindex', true);
        echo esc_html(self::key());
        exit;
    }

    /**
     * @param mixed $post
     */
    private static function eligible_type($post): bool {
        return $post instanceof WP_Post
            && $post->post_type !== 'attachment'
            && is_post_type_viewable($post->post_type)
            && !wp_is_post_revision($post)
            && !wp_is_post_autosave($post);
    }

    /**
     * @param \WP_Post $post
     * @param mixed $post_before
     * @param int $post_id
     * @param mixed $update
     */
    public static function on_save($post_id, $post, $update, $post_before): void {
        if (!self::eligible_type($post)) return;
        $urls = [];
        if ($post->post_status === 'publish' && $post->post_password === '') {
            $urls[] = get_permalink($post);
        }
        // Unpublished, trashed or re-slugged: the old public URL changed too (now 404/410/redirect).
        if ($post_before instanceof WP_Post && $post_before->post_status === 'publish') {
            $old = get_permalink($post_before);
            if ($old && !in_array($old, $urls, true)) $urls[] = $old;
        }
        self::queue($urls);
    }

    /**
     * @param \WP_Post|null $post
     * @param int $post_id
     */
    public static function on_delete($post_id, $post = null): void {
        $post = $post instanceof WP_Post ? $post : get_post($post_id);
        if (!self::eligible_type($post) || $post->post_status !== 'publish') return;
        self::queue([get_permalink($post)]);
    }

    /**
     * @param list<bool|string> $urls
     */
    public static function queue($urls): void {
        if (!self::can_submit()) return;
        $host = wp_parse_url(home_url(), PHP_URL_HOST);
        $urls = array_filter((array) $urls, function ($u) use ($host) {
            return is_string($u) && $u !== '' && wp_parse_url($u, PHP_URL_HOST) === $host;
        });
        if (!$urls) return;
        $queue = get_option(self::QUEUE, []);
        if (!is_array($queue)) $queue = [];
        $queue = array_slice(array_values(array_unique(array_merge($queue, $urls))), -self::MAX_URLS);
        update_option(self::QUEUE, $queue, false);
        if (!wp_next_scheduled(self::HOOK)) {
            wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::HOOK);
        }
    }

    public static function flush(): void {
        $queue = get_option(self::QUEUE, []);
        delete_option(self::QUEUE);
        if (!is_array($queue) || !$queue || !self::can_submit()) return;
        self::submit($queue);
    }

    /**
     * @return array{time:int,code:int,count:int,error:string}
     * @param list<string>|array<mixed, mixed> $urls
     */
    public static function submit($urls): array {
        $urls = array_slice(array_values(array_unique($urls)), 0, self::MAX_URLS);
        $resp = wp_remote_post(self::ENDPOINT, [
            'timeout' => 15,
            'headers' => ['Content-Type' => 'application/json; charset=utf-8'],
            'body'    => wp_json_encode([
                'host'        => wp_parse_url(home_url(), PHP_URL_HOST),
                'key'         => self::key(),
                'keyLocation' => self::key_url(),
                'urlList'     => $urls,
            ]),
        ]);
        $status = [
            'time'  => time(),
            'code'  => is_wp_error($resp) ? 0 : (int) wp_remote_retrieve_response_code($resp),
            'count' => count($urls),
            'error' => is_wp_error($resp) ? $resp->get_error_message() : '',
        ];
        update_option('bps_indexnow_last', $status, false);
        return $status;
    }

    /**
     * Human-readable meaning of the last response code (codes per indexnow.org/documentation).
     * @param int $code
     * @return string
     */
    public static function describe_code($code) {
        switch ((int) $code) {
            case 200:
                return __('Accepted.', 'binaryph-ai-seo');
            case 202:
                return __('Accepted: key validation pending.', 'binaryph-ai-seo');
            case 400:
                return __('Rejected: invalid request format.', 'binaryph-ai-seo');
            case 403:
                return __('Rejected: the key file could not be verified. Make sure the key URL below opens and shows the key.', 'binaryph-ai-seo');
            case 422:
                return __('Rejected: URLs do not belong to this host.', 'binaryph-ai-seo');
            case 429:
                return __('Rate limited: too many submissions. They will resume automatically.', 'binaryph-ai-seo');
            case 0:
                return __('Network error.', 'binaryph-ai-seo');
        }
        /* translators: %d: HTTP status code */
        return sprintf(__('HTTP %d', 'binaryph-ai-seo'), (int) $code);
    }
}
