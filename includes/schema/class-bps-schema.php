<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Schema {
    public static function init() {
        add_action('wp_head', [__CLASS__, 'output'], 5);
    }

    public static function should_emit() {
        // Same fail-safe as BPS_Native_Output: don't emit if a third-party SEO plugin
        // is still active in Standalone mode (they'd both add JSON-LD to wp_head).
        if (BPS_Adapter_Factory::has_third_party_conflict()) return false;
        $primary = BPS_Adapter_Factory::primary();
        return $primary instanceof BPS_Native_Adapter;
    }

    public static function output() {
        if (!self::should_emit()) return;
        $graph = [];

        $org_enabled = get_option('bps_schema_org_enabled', '1') === '1';
        $article_enabled = is_singular('post') && get_option('bps_schema_article_enabled', '1') === '1';

        // The Article node references the Organization node by @id as its publisher. If
        // Article is emitted but Organization is disabled, that reference dangles and Google
        // flags the Article as missing a valid publisher (name/logo). So emit the
        // Organization node whenever it's enabled OR an Article needs it as its publisher.
        if ($org_enabled || $article_enabled) {
            $graph[] = self::organization();
        }

        if ($article_enabled) {
            $graph[] = self::article();
        }

        if (is_singular() && get_option('bps_schema_breadcrumb_enabled', '1') === '1') {
            $bc = self::breadcrumb();
            if ($bc) $graph[] = $bc;
        }

        $graph = array_values(array_filter($graph));
        if (empty($graph)) return;

        $payload = ['@context' => 'https://schema.org', '@graph' => $graph];
        // Default `/` escaping kept intentionally — it prevents a stray "</script>" inside any
        // string value from breaking out of the script tag. Google/Bing parsers accept "https:\/\/..." fine.
        echo "\n<script type=\"application/ld+json\">" . wp_json_encode($payload, JSON_UNESCAPED_UNICODE) . "</script>\n";
    }

    public static function organization() {
        $name = get_option('bps_org_name', get_bloginfo('name'));
        $logo = get_option('bps_org_logo', '');
        $type = get_option('bps_org_type', 'Organization');
        $node = [
            '@type' => $type,
            '@id'   => home_url('/#organization'),
            'name'  => $name,
            'url'   => home_url('/'),
        ];
        if ($logo) $node['logo'] = ['@type' => 'ImageObject', 'url' => $logo];
        $address = get_option('bps_org_address', '');
        $phone   = get_option('bps_org_phone', '');
        if ($address) $node['address'] = ['@type' => 'PostalAddress', 'streetAddress' => $address];
        if ($phone)   $node['telephone'] = $phone;
        return $node;
    }

    public static function article() {
        $post = get_queried_object();
        if (!$post) return null;
        $author = get_userdata($post->post_author);
        $img = get_the_post_thumbnail_url($post->ID, 'full');
        $a = BPS_Adapter_Factory::primary();
        $desc = $a->get_meta_desc($post->ID) ?: wp_trim_words(wp_strip_all_tags(strip_shortcodes($post->post_content)), 30);
        $node = [
            '@type'         => 'Article',
            '@id'           => get_permalink($post) . '#article',
            'headline'      => get_the_title($post),
            'description'   => $desc,
            // gmdate over mysql2date: the *_gmt columns are naive UTC strings;
            // mysql2date('c', ...) would stamp them with the site's UTC offset.
            'datePublished' => gmdate('c', strtotime($post->post_date_gmt . ' +0000')),
            'dateModified'  => gmdate('c', strtotime($post->post_modified_gmt . ' +0000')),
            'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => get_permalink($post)],
            'publisher' => ['@id' => home_url('/#organization')],
        ];
        if ($author) $node['author'] = ['@type' => 'Person', 'name' => $author->display_name];
        if ($img)    $node['image']  = $img;
        return $node;
    }

    public static function breadcrumb() {
        $post = get_queried_object();
        if (!$post) return null;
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
                $items[] = ['@type' => 'ListItem', 'position' => $pos++, 'name' => $cat->name, 'item' => get_category_link($cat->term_id)];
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
                $items[] = ['@type' => 'ListItem', 'position' => $pos++, 'name' => $term->name, 'item' => get_term_link($term)];
            }
        } elseif (is_page() && $post->post_parent) {
            $ancestors = array_reverse(get_post_ancestors($post->ID));
            foreach ($ancestors as $aid) {
                $items[] = ['@type' => 'ListItem', 'position' => $pos++, 'name' => get_the_title($aid), 'item' => get_permalink($aid)];
            }
        }

        $items[] = ['@type' => 'ListItem', 'position' => $pos, 'name' => get_the_title($post), 'item' => get_permalink($post)];
        return ['@type' => 'BreadcrumbList', 'itemListElement' => $items];
    }
}

