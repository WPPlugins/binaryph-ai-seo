<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

/**
 * Core JSON-LD graph: Organization, WebSite, WebPage, primary ImageObject, Article,
 * author Person, BreadcrumbList, and ProfilePage on author archives. Nodes reference
 * each other by @id so search engines and AI answer engines read one connected entity
 * graph (who publishes the site, which page this is, who wrote it) instead of islands.
 */
class BPS_Schema {
    public static function init(): void {
        add_action('wp_head', [__CLASS__, 'output'], 5);
    }

    /**
     * @return bool
     */
    public static function should_emit() {
        // Same fail-safe as BPS_Native_Output: don't emit if a third-party SEO plugin
        // is still active in Standalone mode (they'd both add JSON-LD to wp_head).
        if (BPS_Adapter_Factory::has_third_party_conflict()) return false;
        $primary = BPS_Adapter_Factory::primary();
        return $primary instanceof BPS_Native_Adapter;
    }

    /**
     * Post types that get an Article node.
     * @return array<mixed>
     */
    public static function article_types(): array {
        return (array) apply_filters('bps_schema_article_post_types', ['post']);
    }

    public static function output(): void {
        if (!self::should_emit()) return;
        $graph = [];

        $org_enabled = get_option('bps_schema_org_enabled', '1') === '1';
        // On another plugin's screen inside a host page (forum topic, member profile) only the
        // site-level nodes are true; the host page's WebPage, Article and breadcrumb are not.
        $post = is_singular() && !BPS_Native_Output::is_virtual_view() ? get_queried_object() : null;
        if (!$post instanceof WP_Post) $post = null;
        $article_enabled = $post && in_array($post->post_type, self::article_types(), true) && get_option('bps_schema_article_enabled', '1') === '1';

        // The Article (and WebSite) reference the Organization node by @id as publisher. If
        // Article is emitted but Organization is disabled, that reference would dangle.
        $with_org = $org_enabled || $article_enabled;
        if ($with_org) $graph[] = self::organization();
        $graph[] = self::website($with_org);

        $breadcrumb = null;
        if ($post && get_option('bps_schema_breadcrumb_enabled', '1') === '1') {
            $breadcrumb = self::breadcrumb();
        }

        if ($post) {
            $image = self::primary_image($post);
            $graph[] = self::webpage($post, $breadcrumb ? true : false, $image);
            if ($image) $graph[] = $image;
            if ($article_enabled) {
                $graph[] = self::article($post, $image);
                $person = self::person((int) $post->post_author);
                if ($person) $graph[] = $person;
            }
        } elseif (is_front_page() || is_home()) {
            $graph[] = self::collection_page();
        } elseif (is_author()) {
            $author = get_queried_object();
            if ($author instanceof WP_User) {
                $person = self::person($author->ID);
                if ($person) {
                    $graph[] = [
                        '@type'      => 'ProfilePage',
                        '@id'        => get_author_posts_url($author->ID) . '#webpage',
                        'url'        => get_author_posts_url($author->ID),
                        'name'       => $author->display_name,
                        'isPartOf'   => ['@id' => home_url('/#website')],
                        'mainEntity' => ['@id' => $person['@id']],
                        'inLanguage' => get_bloginfo('language'),
                    ];
                    $graph[] = $person;
                }
            }
        }

        if ($breadcrumb) $graph[] = $breadcrumb;

        $graph = array_values(array_filter((array) apply_filters('bps_schema_graph', array_values(array_filter($graph)))));
        if (empty($graph)) return;

        $payload = ['@context' => 'https://schema.org', '@graph' => $graph];
        // Default `/` escaping kept intentionally - it prevents a stray "</script>" inside any
        // string value from breaking out of the script tag. Google/Bing parsers accept "https:\/\/..." fine.
        echo "\n<script type=\"application/ld+json\">" . wp_json_encode($payload, JSON_UNESCAPED_UNICODE) . "</script>\n";
    }

    /**
     * @return array<mixed>
     */
    public static function organization(): array {
        $name = self::plain(get_option('bps_org_name', '') ?: get_bloginfo('name'));
        $logo = get_option('bps_org_logo', '') ?: get_site_icon_url(512);
        $type = get_option('bps_org_type', 'Organization');
        $node = [
            '@type' => $type,
            '@id'   => home_url('/#organization'),
            'name'  => $name,
            'url'   => home_url('/'),
        ];
        if ($logo) {
            // `logo` is not a Person property - a personal site uses `image` instead.
            $node[$type === 'Person' ? 'image' : 'logo'] = ['@type' => 'ImageObject', '@id' => home_url('/#logo'), 'url' => $logo, 'contentUrl' => $logo];
        }
        $address = get_option('bps_org_address', '');
        $phone   = get_option('bps_org_phone', '');
        if ($address && $type !== 'Person') $node['address'] = ['@type' => 'PostalAddress', 'streetAddress' => $address];
        if ($phone)   $node['telephone'] = $phone;
        $same = BPS_Native_Output::social_profiles();
        if ($same) $node['sameAs'] = $same;
        return $node;
    }

    /**
     * @param bool $with_publisher
     * @return array<mixed>
     */
    public static function website($with_publisher = true): array {
        $node = [
            '@type'      => 'WebSite',
            '@id'        => home_url('/#website'),
            'url'        => home_url('/'),
            'name'       => self::plain(get_bloginfo('name')),
            'inLanguage' => get_bloginfo('language'),
        ];
        $desc = self::plain(get_bloginfo('description'));
        if ($desc) $node['description'] = $desc;
        $org_name = get_option('bps_org_name', '');
        // alternateName helps Google pick the right site name in results.
        if ($org_name && $org_name !== $node['name']) $node['alternateName'] = $org_name;
        if ($with_publisher) $node['publisher'] = ['@id' => home_url('/#organization')];
        return $node;
    }

    /**
     * @param bool $has_breadcrumb
     * @param mixed $image
     * @param WP_Post $post
     * @return array<string, mixed>
     */
    private static function webpage($post, $has_breadcrumb, $image) {
        $url  = get_permalink($post);
        $node = [
            '@type'         => 'WebPage',
            '@id'           => $url . '#webpage',
            'url'           => $url,
            'name'          => BPS_Native_Output::seo_title($post) ?: html_entity_decode(get_the_title($post), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'isPartOf'      => ['@id' => home_url('/#website')],
            'inLanguage'    => get_bloginfo('language'),
            'datePublished' => self::w3c($post->post_date_gmt),
            'dateModified'  => self::w3c($post->post_modified_gmt),
        ];
        $desc = BPS_Native_Output::meta_desc($post);
        if ($desc) $node['description'] = $desc;
        if ($image) $node['primaryImageOfPage'] = ['@id' => $image['@id']];
        if ($has_breadcrumb) $node['breadcrumb'] = ['@id' => $url . '#breadcrumb'];
        return $node;
    }

    /**
     * @return array<string, array<string, string>|bool|string>
     */
    private static function collection_page() {
        $url = is_home() && !is_front_page() ? get_permalink((int) get_option('page_for_posts')) : home_url('/');
        $node = [
            '@type'      => 'CollectionPage',
            '@id'        => $url . '#webpage',
            'url'        => $url,
            'name'       => self::plain(get_bloginfo('name')),
            'isPartOf'   => ['@id' => home_url('/#website')],
            'inLanguage' => get_bloginfo('language'),
        ];
        $desc = self::plain(get_bloginfo('description'));
        if ($desc) $node['description'] = $desc;
        return $node;
    }

    /**
     * @param WP_Post $post
     * @return array<string, mixed>|null
     */
    private static function primary_image($post) {
        $id = get_post_thumbnail_id($post);
        if (!$id) return null;
        $src = wp_get_attachment_image_src($id, 'full');
        if (!$src) return null;
        $node = [
            '@type'      => 'ImageObject',
            '@id'        => get_permalink($post) . '#primaryimage',
            'url'        => $src[0],
            'contentUrl' => $src[0],
        ];
        if (!empty($src[1]) && !empty($src[2])) {
            $node['width']  = (int) $src[1];
            $node['height'] = (int) $src[2];
        }
        $alt = get_post_meta($id, '_wp_attachment_image_alt', true);
        if ($alt) $node['caption'] = $alt;
        return $node;
    }

    /**
     * @param mixed $image
     * @param WP_Post|null $post
     * @return array<string, mixed>|null
     */
    public static function article($post = null, $image = null) {
        $post = $post ?: get_queried_object();
        if (!$post instanceof WP_Post) return null;
        $url  = get_permalink($post);
        $type = (string) apply_filters('bps_schema_article_type', 'Article', $post);
        $node = [
            '@type'            => $type,
            '@id'              => $url . '#article',
            'headline'         => self::headline($post),
            'description'      => BPS_Native_Output::meta_desc($post),
            'datePublished'    => self::w3c($post->post_date_gmt),
            'dateModified'     => self::w3c($post->post_modified_gmt),
            'mainEntityOfPage' => ['@id' => $url . '#webpage'],
            'isPartOf'         => ['@id' => $url . '#webpage'],
            'publisher'        => ['@id' => home_url('/#organization')],
            'inLanguage'       => get_bloginfo('language'),
        ];
        if ($post->post_author) $node['author'] = ['@id' => self::person_id((int) $post->post_author)];
        if ($image) $node['image'] = ['@id' => $image['@id']];
        $cats = get_the_category($post->ID);
        if ($cats) $node['articleSection'] = array_map([__CLASS__, 'plain'], wp_list_pluck($cats, 'name'));
        $tags = get_the_tags($post->ID);
        if ($tags && !is_wp_error($tags)) $node['keywords'] = array_map([__CLASS__, 'plain'], wp_list_pluck($tags, 'name'));
        if ($post->post_password === '') {
            $words = str_word_count(wp_strip_all_tags(strip_shortcodes($post->post_content)));
            if ($words > 0) $node['wordCount'] = $words;
        }
        return array_filter($node, function ($v) { return $v !== '' && $v !== null && $v !== []; });
    }

    /**
     * Google truncates headlines past 110 characters.
     * @param WP_Post $post
     */
    private static function headline($post): string {
        $h = html_entity_decode(get_the_title($post), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return mb_strlen($h) > 110 ? mb_substr($h, 0, 109) . '…' : $h;
    }

    /**
     * @param mixed $user_id
     */
    private static function person_id($user_id): string {
        return get_author_posts_url($user_id) . '#person';
    }

    /**
     * Author entity: name, profile URL, bio, avatar, job title, and verifiable profiles.
     * @param int $user_id
     * @return array<string, mixed>|null
     */
    public static function person($user_id) {
        $user = get_userdata($user_id);
        if (!$user) return null;
        $node = [
            '@type' => 'Person',
            '@id'   => self::person_id($user_id),
            'name'  => $user->display_name,
            'url'   => get_author_posts_url($user_id),
        ];
        $bio = get_the_author_meta('description', $user_id);
        if ($bio) $node['description'] = wp_strip_all_tags($bio);
        $job = get_user_meta($user_id, BPS_User_Profile::META_JOB, true);
        if ($job) $node['jobTitle'] = $job;
        $avatar = self::absolute_url((string) get_avatar_url($user_id, ['size' => 256]));
        if ($avatar) $node['image'] = ['@type' => 'ImageObject', 'url' => $avatar];
        $same = BPS_User_Profile::sameas($user_id);
        if ($user->user_url) array_unshift($same, $user->user_url);
        $same = array_values(array_unique(array_filter($same)));
        if ($same) $node['sameAs'] = $same;
        return $node;
    }

    /**
     * Names as people read them. WordPress stores the site title, the tagline and term names
     * with HTML entities ("Tools &amp; Tips"); JSON-LD is not HTML, so an entity would be shown
     * to searchers as typed.
     *
     * @param mixed $text
     */
    public static function plain($text): string {
        return html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Schema URLs must be absolute. Some avatar and CDN plugins hand back a scheme-less
     * ("//host/a.jpg") or root-relative ("/a.jpg") address.
     */
    private static function absolute_url(string $url): string {
        if ($url === '') return '';
        $scheme = wp_parse_url(home_url('/'), PHP_URL_SCHEME) === 'http' ? 'http' : 'https';
        if (strpos($url, '//') === 0) return set_url_scheme($url, $scheme);
        if ($url[0] === '/') {
            $host = (string) wp_parse_url(home_url('/'), PHP_URL_HOST);
            $port = wp_parse_url(home_url('/'), PHP_URL_PORT);
            return $host === '' ? $url : $scheme . '://' . $host . ($port ? ':' . $port : '') . $url;
        }
        return $url;
    }

    /**
     * @param mixed $gmt
     */
    private static function w3c($gmt): string {
        // gmdate over mysql2date: the *_gmt columns are naive UTC strings;
        // mysql2date('c', ...) would stamp them with the site's UTC offset.
        return gmdate('c', strtotime($gmt . ' +0000'));
    }

    /**
     * @return array<string, list<array<string, bool|int|string|WP_Error>>|string>|null
     */
    public static function breadcrumb() {
        $post = get_queried_object();
        if (!$post instanceof WP_Post) return null;
        // The front page is the top of every trail: "Home > Home" (one URL twice) is not one.
        if (is_front_page()) return null;
        $items = [['@type' => 'ListItem', 'position' => 1, 'name' => __('Home', 'binaryph-ai-seo'), 'item' => home_url('/')]];
        $pos = 2;

        if (is_singular('post')) {
            $cats = get_the_category($post->ID);
            if (!empty($cats)) {
                // Honor a user-set primary category if it's actually attached to the post,
                // otherwise fall back to the first category (matches WP's natural ordering).
                $primary_id = (int) get_post_meta($post->ID, '_bps_primary_category', true);
                $cat = $cats[0];
                if ($primary_id > 0) {
                    foreach ($cats as $c) {
                        if ((int) $c->term_id === $primary_id) { $cat = $c; break; }
                    }
                }
                $items[] = ['@type' => 'ListItem', 'position' => $pos++, 'name' => self::plain($cat->name), 'item' => get_category_link($cat->term_id)];
            }
        } elseif (is_singular('product') && function_exists('wc_get_product')) {
            $terms = get_the_terms($post->ID, 'product_cat');
            if (!empty($terms) && !is_wp_error($terms)) {
                $primary_id = (int) get_post_meta($post->ID, '_bps_primary_category', true);
                $term = $terms[0];
                if ($primary_id > 0) {
                    foreach ($terms as $t) {
                        if ((int) $t->term_id === $primary_id) { $term = $t; break; }
                    }
                }
                $items[] = ['@type' => 'ListItem', 'position' => $pos++, 'name' => self::plain($term->name), 'item' => get_term_link($term)];
            }
        } elseif (is_page() && $post->post_parent) {
            $ancestors = array_reverse(get_post_ancestors($post->ID));
            foreach ($ancestors as $aid) {
                $items[] = ['@type' => 'ListItem', 'position' => $pos++, 'name' => html_entity_decode(get_the_title($aid), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'item' => get_permalink($aid)];
            }
        }

        $items[] = ['@type' => 'ListItem', 'position' => $pos, 'name' => html_entity_decode(get_the_title($post), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'item' => get_permalink($post)];
        return ['@type' => 'BreadcrumbList', '@id' => get_permalink($post) . '#breadcrumb', 'itemListElement' => $items];
    }
}
