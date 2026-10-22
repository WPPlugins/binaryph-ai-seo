<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Robots {

    /**
     * AI crawler user-agent tokens, grouped by what the operator uses them for.
     * Sources: OpenAI, Anthropic, Perplexity, Google, Apple and Meta crawler docs (2026).
     * Token-only entries (Google-Extended, Applebot-Extended) have no crawler of their own  - 
     * they are read by the regular Googlebot/Applebot to decide AI-training use.
     */
    const AI_BOTS = [
        // Collect content to train models.
        'training' => ['GPTBot', 'ClaudeBot', 'Google-Extended', 'Applebot-Extended', 'CCBot', 'Bytespider', 'meta-externalagent', 'cohere-training-data-crawler'],
        // Build the indexes AI answer engines cite (ChatGPT search, Claude, Perplexity).
        'search'   => ['OAI-SearchBot', 'Claude-SearchBot', 'PerplexityBot'],
        // Fetch a page live because a person asked an assistant about it.
        'user'     => ['ChatGPT-User', 'Claude-User', 'Perplexity-User', 'meta-externalfetcher'],
    ];

    const POLICIES = ['allow', 'no_training', 'block_all'];

    public static function init(): void {
        add_filter('robots_txt', [__CLASS__, 'filter'], 10, 2);
    }

    /**
     * @param string $output
     * @param mixed $public
     * @return mixed
     */
    public static function filter($output, $public) {
        // "Discourage search engines" (Settings → Reading) must win: leave core's output
        // alone (it relies on the noindex robots meta) instead of advertising the sitemap
        // of a private/staging site. Core passes a bool; older versions passed '0'/'1' (both falsy when off).
        if (!$public) return $output;

        $sitemap = class_exists('BPS_Sitemap') ? BPS_Sitemap::url() : home_url('/sitemap.xml');
        $custom  = trim((string) get_option('bps_robots_txt', ''));
        if ($custom !== '') {
            if ($sitemap !== '') {
                $body = str_replace('{sitemap}', $sitemap, $custom);
            } else {
                // A third-party plugin owns the sitemap - drop the placeholder line rather
                // than advertise a URL nothing serves.
                $body = preg_replace('/^.*\{sitemap\}.*$\R?/m', '', $custom);
            }
        } else {
            $body = rtrim((string) $output);
            if ($sitemap !== '' && stripos($body, 'Sitemap: ' . $sitemap) === false) {
                $body .= "\n\nSitemap: " . $sitemap;
            }
        }
        return rtrim(self::apply_content_signal($body)) . "\n" . self::ai_rules() . "\n";
    }

    public static function policy(): string {
        $p = get_option('bps_ai_crawler_policy', 'allow');
        return in_array($p, self::POLICIES, true) ? $p : 'allow';
    }

    /**
     * Bots the current policy blocks.
     * @return array<mixed>
     */
    public static function blocked_bots(): array {
        switch (self::policy()) {
            case 'no_training':
                return self::AI_BOTS['training'];
            case 'block_all':
                return array_merge(self::AI_BOTS['training'], self::AI_BOTS['search'], self::AI_BOTS['user']);
        }
        return [];
    }

    private static function ai_rules(): string {
        $bots = (array) apply_filters('bps_robots_blocked_ai_bots', self::blocked_bots(), self::policy());
        if (!$bots) return '';
        $out = "\n# AI crawlers (BinaryPH AI SEO → Settings → AI Visibility)\n";
        foreach ($bots as $bot) $out .= 'User-agent: ' . sanitize_text_field($bot) . "\n";
        return $out . "Disallow: /\n";
    }

    /**
     * Content-Signal (contentsignals.org) states the usage preference in machine-readable
     * form for crawlers that honour it. Only emitted when the owner restricted AI use  - 
     * "allow" is already the default meaning of robots.txt.
     * @param string|null $body
     * @return mixed
     */
    private static function apply_content_signal($body) {
        $policy = self::policy();
        if ($policy === 'allow' || stripos($body, 'Content-Signal:') !== false) return $body;
        $signal = 'Content-Signal: search=yes, ai-input=' . ($policy === 'block_all' ? 'no' : 'yes') . ', ai-train=no';
        // Place it inside the existing "User-agent: *" group when there is one.
        $replaced = preg_replace('/^(User-agent:[ \t]*\*)[ \t]*\r?$/mi', '$1' . "\n" . $signal, $body, 1, $count);
        if ($count) return $replaced;
        return rtrim($body) . "\n\nUser-agent: *\n" . $signal . "\nAllow: /\n";
    }
}
