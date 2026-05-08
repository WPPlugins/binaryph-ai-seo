<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Adapter_Factory {
    private static $primary = null;
    private static $all = null;

    public static function init() {
        add_action('admin_notices', [__CLASS__, 'maybe_show_conflict_notice']);
    }

    /**
     * True when our Native adapter is the primary writer AND a third-party SEO
     * plugin is still active and emitting its own head tags. In this state we
     * suppress our canonical / OG / schema / meta-description / robots output
     * to prevent duplicate tags on the page. Checking `primary() instanceof
     * BPS_Native_Adapter` instead of just the mode handles the edge case where
     * a power-user has forced `bps_seo_target` to a third-party adapter.
     */
    public static function has_third_party_conflict() {
        if (!(self::primary() instanceof BPS_Native_Adapter)) return false;
        return self::detected_third_party() !== null;
    }

    public static function maybe_show_conflict_notice() {
        if (!self::has_third_party_conflict()) return;
        if (!current_user_can('activate_plugins')) return;

        $names = ['yoast' => 'Yoast SEO', 'rankmath' => 'Rank Math', 'aioseo' => 'All in One SEO'];
        $third = self::detected_third_party();
        $name = $names[$third] ?? ucfirst((string) $third);
        $settings_url = admin_url('admin.php?page=binaryph-seo-settings&tab=advanced');
        $plugins_url = admin_url('plugins.php');

        echo '<div class="notice notice-error"><p>';
        echo '<strong>' . esc_html__('BinaryPH AI SEO — duplicate-tag conflict detected.', 'binaryph-ai-seo') . '</strong> ';
        printf(
            /* translators: 1: third-party plugin name, 2: link open, 3: link close, 4: link open, 5: link close */
            esc_html__('Standalone mode is on but %1$s is also active. To prevent duplicate SEO tags on your pages, BinaryPH AI SEO has temporarily stopped emitting its own canonical, Open Graph, schema, and robots tags. Either %2$sdeactivate %1$s%3$s or %4$sswitch to Defer mode%5$s.', 'binaryph-ai-seo'),
            '<strong>' . esc_html($name) . '</strong>',
            '<a href="' . esc_url($plugins_url) . '">',
            '</a>',
            '<a href="' . esc_url($settings_url) . '">',
            '</a>'
        );
        echo '</p></div>';
    }

    public static function all() {
        if (self::$all === null) {
            self::$all = [
                'native'   => new BPS_Native_Adapter(),
                'yoast'    => new BPS_Yoast_Adapter(),
                'rankmath' => new BPS_RankMath_Adapter(),
                'aioseo'   => new BPS_AIOSEO_Adapter(),
            ];
        }
        return self::$all;
    }

    /**
     * Returns the primary adapter based on coexistence_mode + user pick.
     *  - native: always use BPS_Native_Adapter (standalone)
     *  - defer:  use detected SEO plugin if active; fall back to native
     *  - supplement: same as defer (we add what they don't handle)
     *  - override: use native; ignore other SEO plugins
     */
    public static function primary() {
        if (self::$primary !== null) return self::$primary;

        $mode = get_option('bps_coexistence_mode', 'native');
        $forced = get_option('bps_seo_target', 'auto');
        $all = self::all();

        if ($forced !== 'auto' && isset($all[$forced]) && $all[$forced]->is_active()) {
            return self::$primary = $all[$forced];
        }

        if ($mode === 'native' || $mode === 'override') {
            return self::$primary = $all['native'];
        }

        // defer or supplement — pick first active third-party
        foreach (['yoast', 'rankmath', 'aioseo'] as $id) {
            if ($all[$id]->is_active()) return self::$primary = $all[$id];
        }
        return self::$primary = $all['native'];
    }

    public static function get($id) {
        $all = self::all();
        return $all[$id] ?? $all['native'];
    }

    public static function detected_third_party() {
        foreach (['yoast', 'rankmath', 'aioseo'] as $id) {
            if (self::all()[$id]->is_active()) return $id;
        }
        return null;
    }

    /** Reset cache (used by tests or after coexistence mode change). */
    public static function reset_cache() {
        self::$primary = null;
    }
}

add_action('update_option_bps_coexistence_mode', ['BPS_Adapter_Factory', 'reset_cache']);
add_action('update_option_bps_seo_target', ['BPS_Adapter_Factory', 'reset_cache']);

// When the user switches coexistence/target (e.g. defer → standalone after a Rank Math import),
// our sitemap and other rewrite rules need to be flushed to disk so /sitemap.xml actually routes.
// The Sitemap class picks this transient up on its next init() pass.
add_action('update_option_bps_coexistence_mode', function () {
    set_transient('bps_flush_rewrites', 1, MINUTE_IN_SECONDS);
});
add_action('update_option_bps_seo_target', function () {
    set_transient('bps_flush_rewrites', 1, MINUTE_IN_SECONDS);
});
