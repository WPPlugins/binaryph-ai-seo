<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

/**
 * Thin AI feature helpers - build prompts and dispatch through bps_call_ai().
 * All features here run on the user's own AI account via the provider configured
 * under Settings → AI & Search.
 */
class BPS_AI_Helpers {

    /**
     * Returns true if at least one provider is configured.
     * @return mixed
     */
    public static function has_provider() {
        return function_exists('bps_has_any_provider_configured') ? bps_has_any_provider_configured() : true;
    }

    /**
     * Dispatch a prompt to the configured provider via the canonical bps_call_ai()
     * gateway. Earlier versions called a `bps_call_ai_provider()` that never
     * existed, so every helper-based AI feature (FAQ, slug, readability, orphan
     * AI suggestions) silently failed both inline and in cron. The $max_tokens
     * arg is kept in the signature for source-compat with older callers but is
     * unused - bps_call_ai handles provider-specific limits internally.
     * @param int $max_tokens
     * @param array<mixed> $opts
     * @param string $prompt
     */
    private static function call($prompt, $max_tokens = 600, array $opts = []): string {
        unset($max_tokens);
        if (function_exists('bps_call_ai')) {
            // Null platform = the load balancer picks per call. Pinning to
            // bps_default_ai here used to bypass the rotation for every helper feature.
            $r = bps_call_ai($prompt, null, $opts);
            return is_string($r) ? $r : '';
        }
        return '';
    }

    /**
     * @param mixed $post_id
     * @return string
     */
    private static function content_for($post_id) {
        $post = get_post($post_id);
        if (!$post) return '';
        $text = $post->post_title . "\n\n" . wp_strip_all_tags($post->post_content);
        if (function_exists('bps_strip_for_prompt')) {
            return bps_strip_for_prompt($text, 4000);
        }
        return mb_substr($text, 0, 4000);
    }

    /* -------- FAQ extraction (returns array of {q, a}) -------- */

    /**
     * @param int $post_id
     * @return array<mixed>
     */
    public static function extract_faq($post_id): array {
        $body = self::content_for($post_id);
        if ($body === '') return [];

        $prompt = "From the following article, extract 4-6 frequently asked questions a reader might have, " .
            "with concise answers (each 2-3 sentences max). Return ONLY valid JSON in this exact shape: " .
            '{"faqs":[{"q":"...","a":"..."}]} ' .
            "Do not include any prose outside the JSON.\n\nArticle:\n" . $body;

        // raw: bps_call_ai's default one-liner cleanup reduced every fenced/multi-line
        // JSON reply to '{' or 'json', silently killing this feature on most models.
        $raw = self::call($prompt, 900, ['raw' => true]);
        if ($raw === '') return [];
        $json = self::extract_json($raw);
        if (!$json || empty($json['faqs']) || !is_array($json['faqs'])) return [];
        $out = [];
        foreach ($json['faqs'] as $f) {
            $q = trim((string) ($f['q'] ?? ''));
            $a = trim((string) ($f['a'] ?? ''));
            if ($q !== '' && $a !== '') $out[] = ['q' => $q, 'a' => $a];
        }
        return array_slice($out, 0, 8);
    }

    /* -------- Slug optimizer -------- */

    /**
     * @param int $post_id
     * @return string|null
     */
    public static function optimize_slug($post_id) {
        $post = get_post($post_id);
        if (!$post) return '';
        $kw = function_exists('bps_get_field') ? bps_get_field($post_id, 'focus_kw') : '';
        $title = $post->post_title;

        $prompt = "Suggest the BEST URL slug for this post. Rules: lowercase, hyphen-separated, 3-7 words, " .
            "no stop words (the, and, is, of), include the focus keyword if relevant, no special characters. " .
            "Return ONLY the slug: no quotes, no explanation.\n\n" .
            "Title: $title\nFocus keyword: $kw";

        $raw = self::call($prompt, 60);
        if ($raw === '') return '';
        $slug = trim($raw);
        $slug = preg_replace('/[^a-z0-9-]+/i', '-', $slug);
        $slug = trim(strtolower($slug), '-');
        $slug = preg_replace('/-+/', '-', $slug);
        return $slug;
    }

    /* -------- Readability scoring -------- */

    /**
     * @param mixed $mode
     * @param int $post_id
     * @return array<string, mixed>|null
     */
    public static function readability($post_id, $mode = 'ai') {
        $body = self::content_for($post_id);
        if ($body === '') return null;

        // Flesch is pure math - no provider needed.
        $score = self::flesch_score($body);

        if ($mode !== 'ai') {
            return ['score' => $score, 'tips' => self::heuristic_tips($body), 'flesch' => $score];
        }

        $prompt = "Rate this article's readability on a 0-100 scale (0=very hard, 100=very easy) and give 3 SHORT, " .
            "specific suggestions to improve it (each <= 12 words). Return JSON: " .
            '{"score":<int>,"tips":["...","...","..."]} ' .
            "No prose outside the JSON.\n\nArticle:\n" . mb_substr($body, 0, 3000);

        $raw = self::call($prompt, 300, ['raw' => true]);
        $json = $raw ? self::extract_json($raw) : null;
        if (is_array($json) && isset($json['score'])) {
            return [
                'score' => max(0, min(100, (int) $json['score'])),
                'tips'  => array_slice(array_map('strval', (array) ($json['tips'] ?? [])), 0, 5),
                'flesch' => $score,
            ];
        }
        return ['score' => $score, 'tips' => self::heuristic_tips($body), 'flesch' => $score];
    }

    /**
     * @param mixed $text
     */
    public static function flesch_score($text): int {
        $text = preg_replace('/\s+/', ' ', wp_strip_all_tags($text));
        $sentences = max(1, preg_match_all('/[.!?]+(\s|$)/u', $text));
        $words_arr = preg_split('/\s+/', trim($text));
        $words = max(1, count($words_arr));
        $syllables = 0;
        foreach ($words_arr as $w) {
            $syllables += max(1, preg_match_all('/[aeiouy]+/i', $w));
        }
        $score = 206.835 - 1.015 * ($words / $sentences) - 84.6 * ($syllables / $words);
        return (int) round(max(0, min(100, $score)));
    }

    /**
     * @param mixed $text
     * @return list<string>
     */
    private static function heuristic_tips($text) {
        $tips = [];
        if (substr_count($text, '. ') < 5) $tips[] = 'Use shorter sentences.';
        $words = explode(' ', $text);
        $longs = array_filter($words, function ($w) { return strlen($w) > 12; });
        if (count($longs) > count($words) * 0.05) $tips[] = 'Replace long words where possible.';
        if (substr_count($text, "\n\n") < 3) $tips[] = 'Break the content into more paragraphs.';
        return $tips;
    }

    /* -------- Internal-link suggestions -------- */

    /**
     * @param int $candidates_limit
     * @param array<string, int> $opts
     * @param int $post_id
     * @return array<mixed>
     */
    public static function internal_link_suggestions($post_id, $candidates_limit = 30, array $opts = []): array {
        $post = get_post($post_id);
        if (!$post) return [];

        // Pull candidate posts (recent + same taxonomies). AI ranks by semantic relevance.
        // Source candidates restricted to the configured auto-link source post types so the
        // AI doesn't pick static pages as "Related:" hosts unless the site has explicitly
        // opted them in.
        $cats = wp_get_post_categories($post_id);
        $source_types = class_exists('BPS_Orphan_Autolink')
            ? BPS_Orphan_Autolink::source_post_types()
            : ['post'];
        if (empty($source_types)) $source_types = ['post'];
        $args = [
            'post_type' => $source_types,
            // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- excluding only the source post; bounded to $candidates_limit rows.
            'post__not_in' => [$post_id],
            'posts_per_page' => $candidates_limit,
            'post_status' => 'publish',
            'orderby' => 'date',
            'order' => 'DESC',
        ];
        if (!empty($cats)) $args['category__in'] = $cats;
        $candidates = get_posts($args);

        if (empty($candidates)) return [];

        $list = [];
        foreach ($candidates as $c) {
            $list[] = ['id' => $c->ID, 'title' => $c->post_title, 'excerpt' => wp_trim_words(wp_strip_all_tags($c->post_content), 30)];
        }

        $body = mb_substr(wp_strip_all_tags($post->post_content), 0, 3000);
        $prompt = "I am writing this article. Pick 3-5 of the candidate posts whose topics are most semantically relevant " .
            "to link from this article. For each pick, return: id, title, anchor (a short natural anchor text 2-6 words " .
            "that fits inline in this article), and reason (<= 10 words). Return JSON: " .
            '{"links":[{"id":<int>,"title":"...","anchor":"...","reason":"..."}]}' . "\n\n" .
            "Article title: " . $post->post_title . "\nArticle body:\n" . $body . "\n\n" .
            "Candidates:\n" . wp_json_encode($list, JSON_UNESCAPED_UNICODE);

        $raw = self::call($prompt, 700, array_merge($opts, ['raw' => true]));
        $json = $raw ? self::extract_json($raw) : null;
        if (!is_array($json) || empty($json['links'])) return [];
        // Only accept IDs that were actually in the candidate list - models sometimes
        // hallucinate IDs, and an invented ID would flow into ensure_targets and write
        // autolink meta onto a nonexistent (or arbitrary) post. Candidate titles are
        // authoritative; the AI copy of the title is ignored.
        $by_id = [];
        foreach ($candidates as $c) $by_id[(int) $c->ID] = $c;
        $out = [];
        foreach ($json['links'] as $l) {
            $id = (int) ($l['id'] ?? 0);
            if (!$id || $id === (int) $post_id || !isset($by_id[$id])) continue;
            $url = get_permalink($id);
            if (!$url) continue;
            $out[] = [
                'id'     => $id,
                'title'  => (string) $by_id[$id]->post_title,
                'anchor' => (string) ($l['anchor'] ?? ''),
                'reason' => (string) ($l['reason'] ?? ''),
                'url'    => $url,
            ];
        }
        return $out;
    }

    /* -------- Heuristic counterparts (no AI, no API key) -------- */

    /**
     * Best-effort FAQ extraction without AI: finds heading-tag elements that look like questions
     * (end in '?') and uses the following paragraph(s) as the answer. Quality varies - tells the
     * user clearly when nothing useful was found.
     * @param int $post_id
     * @return array<mixed>
     */
    public static function extract_faq_heuristic($post_id): array {
        $post = get_post($post_id);
        if (!$post || $post->post_content === '') return [];
        $html = $post->post_content;
        $out = [];
        if (preg_match_all('#<h([1-6])[^>]*>([^<]+)</h\1>([\s\S]*?)(?=<h[1-6]|$)#i', $html, $m)) {
            foreach ($m[2] as $i => $heading) {
                $q = trim(wp_strip_all_tags($heading));
                if (mb_substr($q, -1) !== '?') continue;
                $a_html = $m[3][$i] ?? '';
                if (preg_match('#<p[^>]*>([\s\S]*?)</p>#i', $a_html, $p)) {
                    $a = trim(wp_strip_all_tags($p[1]));
                } else {
                    $a = trim(wp_strip_all_tags($a_html));
                }
                $a = preg_replace('/\s+/u', ' ', (string) $a);
                if ($a === '' || mb_strlen($a) < 10) continue;
                if (mb_strlen($a) > 600) $a = mb_substr($a, 0, 600);
                $out[] = ['q' => $q, 'a' => $a];
                if (count($out) >= 8) break;
            }
        }
        return $out;
    }

    /**
     * Heuristic slug: title → sanitize_title → trim short stop-prefix words. No AI, no API key.
     * @param int $post_id
     * @return string
     */
    public static function optimize_slug_heuristic($post_id) {
        $post = get_post($post_id);
        if (!$post) return '';
        $kw = function_exists('bps_get_field') ? bps_get_field($post_id, 'focus_kw') : '';
        $source = $kw !== '' ? $kw : $post->post_title;
        $slug = sanitize_title($source);
        if ($slug === '') return '';
        // Drop stop words for a tighter slug - but if EVERY word was a stopword we keep the
        // sanitized original so the slug is at least valid (better than returning the post ID).
        $stop = ['the','a','an','and','or','of','to','in','on','for','with','by','at','from','as'];
        $parts = array_values(array_filter(explode('-', $slug), function ($w) use ($stop) {
            return $w !== '' && !in_array($w, $stop, true);
        }));
        if (!empty($parts)) {
            $slug = implode('-', array_slice($parts, 0, 7));
        }
        // else: keep $slug = sanitize_title($source) - the all-stopwords fallback.
        return $slug;
    }

    /* -------- Helpers -------- */

    /**
     * @param string $raw
     * @return array<mixed>|null
     */
    private static function extract_json($raw) {
        $raw = trim($raw);
        if ($raw === '') return null;
        // Strip code fences ```json ... ```
        $raw = preg_replace('/^```(?:json)?\s*/i', '', $raw);
        $raw = preg_replace('/\s*```$/', '', $raw);
        // First {...} block
        if (preg_match('/\{[\s\S]+\}/', $raw, $m)) {
            $decoded = json_decode($m[0], true);
            if (is_array($decoded)) return $decoded;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }
}
