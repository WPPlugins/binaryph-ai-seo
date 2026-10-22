<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Adapter_Factory {
    /**
     * @var mixed
     */
    private static $primary = null;
    /**
     * @var mixed
     */
    private static $all = null;

    public static function init(): void {
        add_action('admin_notices', [__CLASS__, 'maybe_show_conflict_notice']);
    }

    /**
     * True when our Native adapter is the primary writer AND a third-party SEO
     * plugin is still active and emitting its own head tags. In this state we
     * suppress our canonical / OG / schema / meta-description / robots / sitemap
     * output to prevent duplicate tags on the page. Checking `primary() instanceof
     * BPS_Native_Adapter` instead of just the mode handles the edge case where
     * a power-user has forced `bps_seo_target` to a third-party adapter.
     *
     * Detection uses detected_seo_plugin() (broader than detected_third_party()),
     * so SEO plugins we don't have a read/write adapter for - SEOPress, The SEO
     * Framework, Slim SEO, SmartCrawl, etc. - still trip the duplicate-tag fail-safe.
     * @return bool
     */
    public static function has_third_party_conflict() {
        if (!(self::primary() instanceof BPS_Native_Adapter)) return false;
        return self::detected_seo_plugin() !== null;
    }

    public static function maybe_show_conflict_notice(): void {
        if (!self::has_third_party_conflict()) return;
        if (!current_user_can('activate_plugins')) return;

        $name = self::detected_seo_plugin() ?: __('another SEO plugin', 'binaryph-ai-seo');
        $mode = get_option('bps_coexistence_mode', 'native');
        $settings_url = admin_url('admin.php?page=binaryph-seo-settings&tab=advanced');
        $plugins_url = admin_url('plugins.php');

        // Override mode is working as designed in this state: bps_set_field() writes BinaryPH's
        // values INTO the other plugin's fields (utils.php) and lets that plugin render them, so
        // BinaryPH intentionally stays silent on its own head/sitemap output. Surface that as
        // informational, not as an error the user must fix.
        if ($mode === 'override') {
            echo '<div class="notice notice-info is-dismissible"><p>';
            echo '<strong>' . esc_html__('BinaryPH AI SEO: Override mode active.', 'binaryph-ai-seo') . '</strong> ';
            printf(
                /* translators: %s: detected third-party SEO plugin name */
                esc_html__('Your SEO values are written into %s, which renders them on the front end. BinaryPH AI SEO intentionally does not emit its own canonical, Open Graph, schema, robots, or sitemap output while Override mode and that plugin are both active: this is expected.', 'binaryph-ai-seo'),
                '<strong>' . esc_html($name) . '</strong>'
            );
            echo '</p></div>';
            return;
        }

        echo '<div class="notice notice-error"><p>';
        echo '<strong>' . esc_html__('BinaryPH AI SEO: duplicate-tag conflict detected.', 'binaryph-ai-seo') . '</strong> ';
        printf(
            /* translators: 1: third-party plugin name, 2: link open, 3: link close, 4: link open, 5: link close */
            esc_html__('Standalone mode is on but %1$s is also active. To prevent duplicate SEO tags on your pages, BinaryPH AI SEO has temporarily stopped emitting its own canonical, Open Graph, schema, robots, and sitemap output. Either %2$sdeactivate %1$s%3$s or %4$sswitch to Defer mode%5$s.', 'binaryph-ai-seo'),
            '<strong>' . esc_html($name) . '</strong>',
            '<a href="' . esc_url($plugins_url) . '">',
            '</a>',
            '<a href="' . esc_url($settings_url) . '">',
            '</a>'
        );
        echo '</p></div>';
    }

    /**
     * @return mixed
     */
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
     * Returns the PRIMARY adapter - the one BinaryPH reads from, and (for native/override) the
     * one whose rules govern BinaryPH's own front-end head output. This is ONLY the read/emit
     * side; the extra WRITE fan-out that also pushes the value into other plugins lives in
     * bps_set_field() (includes/utils.php), not here.
     *  - native:     always BPS_Native_Adapter (standalone). bps_set_field writes native only.
     *  - defer:      first active third-party SEO plugin, else native. Writes that plugin only.
     *  - supplement: read side same as defer; bps_set_field ALSO backfills EMPTY fields on the
     *                other active adapters ("fill empty fields on both").
     *  - override:   read/emit side is native - so head output follows native's rules, including
     *                the has_third_party_conflict() fail-safe - while bps_set_field ALSO writes
     *                the value into EVERY active third-party plugin's storage ("write
     *                everywhere"), so whichever SEO plugin actually renders the page shows
     *                BinaryPH's values. (NOT "ignore other plugins" - the opposite.)
     * @return mixed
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

        // defer or supplement - pick first active third-party
        foreach (['yoast', 'rankmath', 'aioseo'] as $id) {
            if ($all[$id]->is_active()) return self::$primary = $all[$id];
        }
        return self::$primary = $all['native'];
    }

    /**
     * @param mixed $id
     * @return mixed
     */
    public static function get($id) {
        $all = self::all();
        return $all[$id] ?? $all['native'];
    }

    /**
     * @return string|null
     */
    public static function detected_third_party() {
        foreach (['yoast', 'rankmath', 'aioseo'] as $id) {
            if (self::all()[$id]->is_active()) return $id;
        }
        return null;
    }

    /**
     * Broader detection than detected_third_party(): returns a human-readable name for ANY
     * active SEO plugin that emits its own front-end head tags - including ones BinaryPH has no
     * read/write adapter for (SEOPress, The SEO Framework, Slim SEO, SmartCrawl, …). Used only
     * by the duplicate-tag fail-safe (has_third_party_conflict + the sitemap/admin-notice gates);
     * the write fan-out and primary() routing still use the adapter-backed detected_third_party().
     * A false positive degrades gracefully - BinaryPH just defers its own output to the other
     * plugin, which is the correct behavior when two SEO plugins are active at once.
     *
     * @return string|null Display name of the detected plugin, or null if none found.
     */
    public static function detected_seo_plugin() {
        $third = self::detected_third_party();
        if ($third) {
            $names = ['yoast' => 'Yoast SEO', 'rankmath' => 'Rank Math', 'aioseo' => 'All in One SEO'];
            return $names[$third] ?? ucfirst($third);
        }
        $others = [
            'SEOPress'          => defined('SEOPRESS_VERSION'),
            'The SEO Framework' => function_exists('the_seo_framework') || defined('THE_SEO_FRAMEWORK_VERSION'),
            'Slim SEO'          => defined('SLIM_SEO_DIR'),
            'SmartCrawl'        => defined('SMARTCRAWL_VERSION'),
        ];
        foreach ($others as $name => $active) {
            if ($active) return $name;
        }
        // Integrators can register additional SEO plugins for the duplicate-tag fail-safe.
        $extra = apply_filters('bps_detected_foreign_seo_plugin', null);
        return (is_string($extra) && $extra !== '') ? $extra : null;
    }

    /** Reset cache (used by tests or after coexistence mode change). */
    public static function reset_cache(): void {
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
