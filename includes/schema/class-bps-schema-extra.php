<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

/**
 * Extra schema types: FAQ, HowTo, Product, Recipe, Event, Course, JobPosting,
 * LocalBusiness multi-location, plus a custom JSON-LD pass-through.
 *
 * All emitters check the relevant per-post meta or settings option and only emit
 * when the data is present. This keeps the schema graph lean by default.
 */
class BPS_Schema_Extra {

    public static function init(): void {
        add_action('wp_head', [__CLASS__, 'emit_per_post'], 11);
        add_action('wp_head', [__CLASS__, 'emit_localbusiness_locations'], 12);
        add_shortcode('bps_faq', [__CLASS__, 'faq_shortcode']);
        if (get_option('bps_faq_display', '0') === '1') {
            add_filter('the_content', [__CLASS__, 'append_faq'], 20);
        }
    }

    public static function emit_per_post(): void {
        if (!is_singular() || is_admin()) return;
        $post_id = get_queried_object_id();
        if (!$post_id) return;
        if (!class_exists('BPS_Schema') || !BPS_Schema::should_emit()) return;
        // A forum topic or member profile drawn inside this page is not the page itself.
        if (BPS_Native_Output::is_virtual_view()) return;

        $blocks = [];
        if (self::on('faq')) self::push($blocks, self::faq($post_id));
        if (self::on('howto')) self::push($blocks, self::howto($post_id));
        if (self::on('product')) self::push($blocks, self::product($post_id));
        if (self::on('recipe')) self::push($blocks, self::recipe($post_id));
        if (self::on('event')) self::push($blocks, self::event($post_id));
        if (self::on('course')) self::push($blocks, self::course($post_id));
        if (self::on('jobposting')) self::push($blocks, self::jobposting($post_id));
        self::push($blocks, self::custom($post_id));

        // Default `/` escaping kept intentionally - prevents a stray "</script>" inside any
        // user-supplied JSON-LD value (especially the custom block) from breaking out of the tag.
        foreach ($blocks as $b) {
            echo '<script type="application/ld+json">' . wp_json_encode($b, JSON_UNESCAPED_UNICODE) . "</script>\n";
        }
    }

    /**
     * @param string $type
     */
    private static function on($type): bool {
        $key = 'bps_schema_' . $type . '_enabled';
        return get_option($key, BPS_Presets::checkbox_default($key)) === '1';
    }

    /**
     * @param mixed $b
     * @param mixed $blocks
     */
    private static function push(&$blocks, $b): void {
        if (!$b) return;
        if (isset($b[0]) && is_array($b[0])) { foreach ($b as $one) $blocks[] = $one; return; }
        $blocks[] = $b;
    }

    /* ---------------- FAQ ---------------- */

    /**
     * Valid [q, a] pairs from the metabox.
     * @param mixed $post_id
     * @return array<mixed>
     */
    public static function faq_items($post_id): array {
        $items = get_post_meta($post_id, '_bps_faq_items', true);
        if (!is_array($items)) return [];
        $out = [];
        foreach ($items as $row) {
            $q = trim((string) ($row['q'] ?? ''));
            $a = trim((string) ($row['a'] ?? ''));
            if ($q !== '' && $a !== '') $out[] = ['q' => $q, 'a' => $a];
        }
        return $out;
    }

    /**
     * Structured data must describe content visitors can see - FAQ markup for questions
     * that only exist in a meta box is a spam-policy violation. Visible means: the FAQ is
     * auto-displayed, the post contains [bps_faq], or every question already appears in
     * the post body (the author wrote the FAQ into the content themselves).
     * @param array<mixed>|null $items
     * @param mixed $post_id
     */
    public static function faq_visible($post_id, $items = null): bool {
        $items = $items ?? self::faq_items($post_id);
        if (!$items) return false;
        if (get_option('bps_faq_display', '0') === '1') return true;
        $content = (string) get_post_field('post_content', $post_id);
        if (has_shortcode($content, 'bps_faq')) return true;
        $body = self::normalize_text($content);
        foreach ($items as $row) {
            if (strpos($body, self::normalize_text($row['q'])) === false) return false;
        }
        return true;
    }

    /**
     * @param mixed $text
     */
    private static function normalize_text($text): string {
        $text = html_entity_decode(wp_strip_all_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text)));
    }

    /**
     * @param int $post_id
     * @return array<string, list<array<string, mixed>>|string>|null
     */
    public static function faq($post_id) {
        $items = self::faq_items($post_id);
        if (!$items || !self::faq_visible($post_id, $items)) return null;
        $entities = [];
        foreach ($items as $row) {
            $entities[] = [
                '@type' => 'Question',
                'name'  => $row['q'],
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => $row['a']],
            ];
        }
        return ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $entities];
    }

    /**
     * Visible FAQ section - question headings with the answer directly beneath (answer-first).
     * @param mixed $post_id
     */
    public static function faq_html($post_id): string {
        $items = self::faq_items($post_id);
        if (!$items) return '';
        $heading = (string) apply_filters('bps_faq_heading', __('Frequently asked questions', 'binaryph-ai-seo'), $post_id);
        $out = '<section class="bps-faq">';
        if ($heading !== '') $out .= '<h2>' . esc_html($heading) . '</h2>';
        foreach ($items as $row) {
            $out .= '<h3>' . esc_html($row['q']) . '</h3>' . wpautop(esc_html($row['a']));
        }
        return $out . '</section>';
    }

    /**
     * @return string
     */
    public static function faq_shortcode() {
        $id = get_the_ID();
        return $id ? self::faq_html($id) : '';
    }

    /**
     * @param string $content
     * @return mixed
     */
    public static function append_faq($content) {
        if (!is_singular() || !in_the_loop() || !is_main_query()) return $content;
        $id = get_the_ID();
        if (!$id || $id !== get_queried_object_id() || has_shortcode(get_post_field('post_content', $id), 'bps_faq')) return $content;
        return $content . self::faq_html($id);
    }

    /* ---------------- HowTo ---------------- */

    /**
     * @param int $post_id
     * @return array<string, mixed>|null
     */
    public static function howto($post_id) {
        $steps = get_post_meta($post_id, '_bps_howto_steps', true);
        $name  = get_post_meta($post_id, '_bps_howto_name', true) ?: get_the_title($post_id);
        if (!is_array($steps) || empty($steps)) return null;
        $step_objs = [];
        foreach ($steps as $i => $s) {
            $text = trim((string) ($s['text'] ?? ''));
            if ($text === '') continue;
            $step_objs[] = [
                '@type' => 'HowToStep',
                'position' => $i + 1,
                'name' => trim((string) ($s['name'] ?? ('Step ' . ($i+1)))),
                'text' => $text,
            ];
        }
        if (!$step_objs) return null;
        // Same visibility rule as FAQ: only mark up steps that appear in the post body.
        $body = self::normalize_text(get_post_field('post_content', $post_id));
        foreach ($step_objs as $st) {
            if (strpos($body, self::normalize_text($st['text'])) === false) return null;
        }
        return ['@context' => 'https://schema.org', '@type' => 'HowTo', 'name' => $name, 'step' => $step_objs];
    }

    /* ---------------- Product (WooCommerce + manual) ---------------- */

    /**
     * @param int $post_id
     * @return mixed
     */
    public static function product($post_id) {
        if (function_exists('wc_get_product') && get_post_type($post_id) === 'product') {
            // WooCommerce core already emits Product JSON-LD on single product
            // pages via WC_Structured_Data - a second competing Product node
            // gets flagged by Google's rich-result validator. Filter returns
            // false to force our node anyway (e.g. if WC's output was unhooked).
            if (class_exists('WC_Structured_Data') && apply_filters('bps_schema_product_skip_when_wc', true)) {
                return null;
            }
            return self::product_from_wc($post_id);
        }
        $manual = get_post_meta($post_id, '_bps_product', true);
        if (!is_array($manual) || empty($manual['name'])) return null;
        $base = ['@context' => 'https://schema.org', '@type' => 'Product', 'name' => $manual['name']];
        if (!empty($manual['description'])) $base['description'] = $manual['description'];
        if (!empty($manual['sku']))         $base['sku']         = $manual['sku'];
        if (!empty($manual['brand']))       $base['brand']       = ['@type' => 'Brand', 'name' => $manual['brand']];
        if (!empty($manual['image']))       $base['image']       = $manual['image'];
        if (!empty($manual['price']) && !empty($manual['currency'])) {
            $base['offers'] = [
                '@type' => 'Offer',
                'price' => $manual['price'],
                'priceCurrency' => $manual['currency'],
                'availability' => $manual['availability'] ?? 'https://schema.org/InStock',
                'url' => get_permalink($post_id),
            ];
        }
        return $base;
    }

    /**
     * @param mixed $post_id
     * @return array<string, mixed>|null
     */
    private static function product_from_wc($post_id) {
        $p = wc_get_product($post_id);
        if (!$p) return null;
        $base = [
            '@context' => 'https://schema.org', '@type' => 'Product',
            'name' => $p->get_name(),
            'description' => wp_strip_all_tags($p->get_short_description() ?: $p->get_description()),
            'sku' => $p->get_sku(),
            'url' => get_permalink($post_id),
        ];
        $img_id = $p->get_image_id();
        if ($img_id) $base['image'] = wp_get_attachment_image_url((int) $img_id, 'large');
        $price = $p->get_price();
        if ($price !== '') {
            $base['offers'] = [
                '@type' => 'Offer',
                'price' => (string) $price,
                'priceCurrency' => function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : 'USD',
                'availability' => $p->is_in_stock() ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
                'url' => get_permalink($post_id),
            ];
        }
        $rating = $p->get_average_rating();
        $count  = $p->get_review_count();
        if ($count > 0 && $rating > 0) {
            $base['aggregateRating'] = [
                '@type' => 'AggregateRating',
                'ratingValue' => (string) $rating,
                'reviewCount' => (int) $count,
            ];
        }
        return array_filter($base, function ($v) { return $v !== null && $v !== ''; });
    }

    /* ---------------- Recipe ---------------- */

    /**
     * @param int $post_id
     * @return array<string, mixed>|null
     */
    public static function recipe($post_id) {
        $r = get_post_meta($post_id, '_bps_recipe', true);
        if (!is_array($r) || empty($r['name'])) return null;
        $out = [
            '@context' => 'https://schema.org', '@type' => 'Recipe',
            'name' => $r['name'],
            'description' => $r['description'] ?? wp_strip_all_tags(get_the_excerpt($post_id)),
            'image' => $r['image'] ?? get_the_post_thumbnail_url($post_id, 'large'),
            'author' => ['@type' => 'Person', 'name' => get_the_author_meta('display_name', (int) get_post_field('post_author', $post_id))],
            'datePublished' => get_the_date('c', $post_id),
        ];
        foreach (['prepTime','cookTime','totalTime','recipeYield','recipeCategory','recipeCuisine'] as $k) {
            if (!empty($r[$k])) $out[$k] = $r[$k];
        }
        if (!empty($r['ingredients']) && is_array($r['ingredients'])) {
            $out['recipeIngredient'] = array_values(array_filter(array_map('trim', $r['ingredients'])));
        }
        if (!empty($r['steps']) && is_array($r['steps'])) {
            $out['recipeInstructions'] = array_map(function ($t) { return ['@type' => 'HowToStep', 'text' => trim($t)]; }, array_filter(array_map('trim', $r['steps'])));
        }
        // Drop empty/false values so a recipe post without a featured image doesn't emit
        // "image": false (Google rejects it) and an empty description/excerpt is omitted  - 
        // matches the array_filter the event/course/jobposting/product emitters already use.
        return array_filter($out, function ($v) { return $v !== null && $v !== '' && $v !== false; });
    }

    /* ---------------- Event ---------------- */

    /**
     * @param int $post_id
     * @return array<string, mixed>|null
     */
    public static function event($post_id) {
        $e = get_post_meta($post_id, '_bps_event', true);
        if (!is_array($e) || empty($e['name']) || empty($e['startDate'])) return null;
        $out = [
            '@context' => 'https://schema.org', '@type' => 'Event',
            'name' => $e['name'],
            'startDate' => $e['startDate'],
            'endDate' => $e['endDate'] ?? null,
            'eventStatus' => $e['eventStatus'] ?? 'https://schema.org/EventScheduled',
            'eventAttendanceMode' => $e['attendance'] ?? 'https://schema.org/OfflineEventAttendanceMode',
            'description' => $e['description'] ?? wp_strip_all_tags(get_the_excerpt($post_id)),
            'image' => $e['image'] ?? get_the_post_thumbnail_url($post_id, 'large'),
        ];
        if (!empty($e['location_name'])) {
            $out['location'] = [
                '@type' => 'Place',
                'name' => $e['location_name'],
                'address' => $e['location_address'] ?? '',
            ];
        }
        if (!empty($e['price']) && !empty($e['currency'])) {
            $out['offers'] = [
                '@type' => 'Offer',
                'price' => $e['price'],
                'priceCurrency' => $e['currency'],
                'url' => get_permalink($post_id),
                'availability' => 'https://schema.org/InStock',
            ];
        }
        // $v !== false matters: get_the_post_thumbnail_url() returns false when
        // there's no featured image, and Google rejects "image": false.
        return array_filter($out, function ($v) { return $v !== null && $v !== '' && $v !== false; });
    }

    /* ---------------- Course ---------------- */

    /**
     * @param int $post_id
     * @return array<string, mixed>|null
     */
    public static function course($post_id) {
        $c = get_post_meta($post_id, '_bps_course', true);
        if (!is_array($c) || empty($c['name'])) return null;
        return array_filter([
            '@context' => 'https://schema.org', '@type' => 'Course',
            'name' => $c['name'],
            'description' => $c['description'] ?? wp_strip_all_tags(get_the_excerpt($post_id)),
            'provider' => !empty($c['provider']) ? ['@type' => 'Organization', 'name' => $c['provider']] : null,
            'url' => get_permalink($post_id),
        ]);
    }

    /* ---------------- Job Posting ---------------- */

    /**
     * @param int $post_id
     * @return array<string, mixed>|null
     */
    public static function jobposting($post_id) {
        $j = get_post_meta($post_id, '_bps_jobposting', true);
        if (!is_array($j) || empty($j['title'])) return null;
        $out = [
            '@context' => 'https://schema.org', '@type' => 'JobPosting',
            'title' => $j['title'],
            'description' => $j['description'] ?? get_the_content(null, false, $post_id),
            'datePosted' => $j['datePosted'] ?? get_the_date('c', $post_id),
            'validThrough' => $j['validThrough'] ?? null,
            'employmentType' => $j['employmentType'] ?? null,
            'hiringOrganization' => [
                '@type' => 'Organization',
                'name' => $j['org'] ?? get_option('bps_org_name', get_bloginfo('name')),
            ],
            'jobLocation' => !empty($j['location']) ? [
                '@type' => 'Place',
                'address' => [
                    '@type' => 'PostalAddress',
                    'streetAddress' => $j['location']['streetAddress'] ?? '',
                    'addressLocality' => $j['location']['city'] ?? '',
                    'addressRegion' => $j['location']['region'] ?? '',
                    'postalCode' => $j['location']['postalCode'] ?? '',
                    'addressCountry' => $j['location']['country'] ?? '',
                ],
            ] : null,
        ];
        if (!empty($j['salary_min']) || !empty($j['salary_max'])) {
            $out['baseSalary'] = [
                '@type' => 'MonetaryAmount',
                'currency' => $j['salary_currency'] ?? 'USD',
                'value' => [
                    '@type' => 'QuantitativeValue',
                    'minValue' => isset($j['salary_min']) ? (float) $j['salary_min'] : null,
                    'maxValue' => isset($j['salary_max']) ? (float) $j['salary_max'] : null,
                    'unitText' => $j['salary_unit'] ?? 'YEAR',
                ],
            ];
        }
        return array_filter($out);
    }

    /* ---------------- Custom JSON-LD ---------------- */

    /**
     * @param int $post_id
     * @return array<mixed, mixed>|null
     */
    public static function custom($post_id) {
        $raw = get_post_meta($post_id, '_bps_custom_jsonld', true);
        if (!$raw) return null;
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) return null;
        return $decoded;
    }

    /* ---------------- LocalBusiness multi-location ---------------- */

    public static function emit_localbusiness_locations(): void {
        if (is_admin()) return;
        // Honor the same conflict gate as the rest of our schema output. Without this,
        // sites in Standalone mode with a third-party SEO plugin still active would emit
        // duplicate JSON-LD blocks (BinaryPH LocalBusiness + the third-party graph).
        if (class_exists('BPS_Schema') && !BPS_Schema::should_emit()) return;
        if (!is_front_page() && !is_home() && !is_singular(['page'])) return;
        $locations = get_option('bps_schema_localbusiness_locations', '');
        if (!$locations) return;
        $rows = json_decode($locations, true);
        if (!is_array($rows)) return;
        // Each location is its own entity (a stable @id from its position in the list) and a
        // branch of the site's Organization, linked only when that node is in the graph.
        $org_in_graph = get_option('bps_schema_org_enabled', '1') === '1';
        foreach (array_values($rows) as $i => $loc) {
            if (!is_array($loc) || empty($loc['name'])) continue;
            $node = [
                '@context' => 'https://schema.org',
                '@type' => $loc['type'] ?? 'LocalBusiness',
                '@id' => home_url('/#location-' . ($i + 1)),
                'name' => $loc['name'],
                'url' => $loc['url'] ?? home_url(),
            ];
            if ($org_in_graph) $node['parentOrganization'] = ['@id' => home_url('/#organization')];
            if (!empty($loc['phone'])) $node['telephone'] = $loc['phone'];
            if (!empty($loc['image'])) $node['image'] = $loc['image'];
            if (!empty($loc['priceRange'])) $node['priceRange'] = $loc['priceRange'];
            if (!empty($loc['address']) && is_array($loc['address'])) {
                // Empty parts are left out: an empty string is flagged as an invalid value.
                $node['address'] = array_filter([
                    '@type' => 'PostalAddress',
                    'streetAddress' => (string) ($loc['address']['streetAddress'] ?? ''),
                    'addressLocality' => (string) ($loc['address']['city'] ?? ''),
                    'addressRegion' => (string) ($loc['address']['region'] ?? ''),
                    'postalCode' => (string) ($loc['address']['postalCode'] ?? ''),
                    'addressCountry' => (string) ($loc['address']['country'] ?? ''),
                ], static fn(string $v): bool => $v !== '');
            }
            if (!empty($loc['geo']['lat']) && !empty($loc['geo']['lng'])) {
                $node['geo'] = ['@type' => 'GeoCoordinates', 'latitude' => $loc['geo']['lat'], 'longitude' => $loc['geo']['lng']];
            }
            echo '<script type="application/ld+json">' . wp_json_encode($node, JSON_UNESCAPED_UNICODE) . "</script>\n";
        }
    }
}
