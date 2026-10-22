<?php
if (!defined('ABSPATH')) exit;

/**
 * Reads/writes the third-party AIOSEO custom table (aioseo_posts). Table name is
 * $wpdb->prefix + hard-coded suffix. AIOSEO's own table is not covered by any
 * caching API.
 */
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter

class BPS_AIOSEO_Adapter implements BPS_SEO_Adapter {
    public function id(): string { return 'aioseo'; }
    public function label(): string { return 'All in One SEO'; }
    public function is_active(): bool { return defined('AIOSEO_VERSION') || function_exists('aioseo'); }

    /**
     * @param mixed $post_id
     * @return mixed
     */
    private function row($post_id) {
        global $wpdb;
        $table = $wpdb->prefix . 'aioseo_posts';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE post_id = %d", $post_id), ARRAY_A);
    }

    /**
     * @param string $field
     * @param mixed $post_id
     * @param bool|string|int $value
     */
    private function update($post_id, $field, $value): void {
        global $wpdb;
        $table = $wpdb->prefix . 'aioseo_posts';
        $existing = $this->row($post_id);
        if ($existing) {
            $wpdb->update($table, [$field => $value, 'updated' => current_time('mysql')], ['post_id' => $post_id]);
            return;
        }

        // Insert path: AIOSEO's table has many NOT NULL columns without defaults (robots_*,
        // og_*, twitter_*, etc.). A bare INSERT with only post_id + the changed field would
        // silently fail on most installs. Fill the well-known required columns with empty
        // strings / sane defaults so the row materialises and the change persists.
        $defaults = [
            'post_id'         => (int) $post_id,
            'title'           => '',
            'description'     => '',
            'keyphrases'      => wp_json_encode(['focus' => ['keyphrase' => '']]),
            'canonical_url'   => '',
            'robots_default'  => 1,
            'robots_noindex'  => 0,
            'robots_nofollow' => 0,
            'created'         => current_time('mysql'),
            'updated'         => current_time('mysql'),
        ];
        $defaults[$field] = $value;
        $ok = $wpdb->insert($table, $defaults);
        // If the insert still fails (very old AIOSEO schema or extra non-default cols),
        // fall back to writing the value into our native postmeta so the change isn't lost.
        if ($ok === false) {
            $native_map = [
                'title' => '_bps_seo_title',
                'description' => '_bps_meta_desc',
                'canonical_url' => '_bps_canonical',
                'robots_noindex' => '_bps_noindex',
                'keyphrases' => '_bps_focus_kw',
            ];
            if (isset($native_map[$field])) {
                if ($field === 'keyphrases') {
                    $obj = json_decode((string) $value, true);
                    $kw = is_array($obj) ? ($obj['focus']['keyphrase'] ?? '') : '';
                    update_post_meta($post_id, $native_map[$field], (string) $kw);
                } elseif ($field === 'robots_noindex') {
                    update_post_meta($post_id, $native_map[$field], $value ? '1' : '0');
                } else {
                    update_post_meta($post_id, $native_map[$field], (string) $value);
                }
            }
        }
    }

    /**
     * @param int $post_id
     * @return mixed
     */
    public function get_focus_kw($post_id) {
        $r = $this->row($post_id);
        if (!$r || empty($r['keyphrases'])) return '';
        $data = json_decode($r['keyphrases'], true);
        return $data['focus']['keyphrase'] ?? '';
    }
    /**
     * @param int $post_id
     * @param mixed $v
     */
    public function set_focus_kw($post_id, $v): void {
        // Merge into the existing keyphrases JSON: rewriting the whole column dropped the
        // user's additional[] keyphrases (and focus score/analysis) on every save.
        $r = $this->row($post_id);
        $data = ($r && !empty($r['keyphrases'])) ? json_decode($r['keyphrases'], true) : null;
        if (!is_array($data)) $data = [];
        if (!isset($data['focus']) || !is_array($data['focus'])) $data['focus'] = [];
        $data['focus']['keyphrase'] = sanitize_text_field($v);
        $this->update($post_id, 'keyphrases', wp_json_encode($data));
    }

    /**
     * @param int $post_id
     * @return mixed
     */
    public function get_meta_desc($post_id)   { $r = $this->row($post_id); return $r['description'] ?? ''; }
    /**
     * @param int $post_id
     * @param mixed $v
     */
    public function set_meta_desc($post_id, $v): void { $this->update($post_id, 'description', sanitize_text_field($v)); }

    /**
     * @param int $post_id
     * @return mixed
     */
    public function get_seo_title($post_id)   { $r = $this->row($post_id); return $r['title'] ?? ''; }
    /**
     * @param int $post_id
     * @param mixed $v
     */
    public function set_seo_title($post_id, $v): void { $this->update($post_id, 'title', sanitize_text_field($v)); }

    /**
     * @param int $post_id
     * @return mixed
     */
    public function get_canonical($post_id)   { $r = $this->row($post_id); return $r['canonical_url'] ?? ''; }
    /**
     * @param int $post_id
     * @param mixed $v
     */
    public function set_canonical($post_id, $v): void { $this->update($post_id, 'canonical_url', esc_url_raw($v)); }

    /**
     * @param int $post_id
     */
    public function get_noindex($post_id): bool   { $r = $this->row($post_id); return !empty($r['robots_noindex']); }
    /**
     * @param int $post_id
     * @param mixed $v
     */
    public function set_noindex($post_id, $v): void { $this->update($post_id, 'robots_noindex', $v ? 1 : 0); }

    public function handles_schema(): bool    { return true; }
    public function handles_sitemap(): bool   { return true; }
    public function handles_robots(): bool    { return false; }
    public function handles_canonical(): bool { return true; }
    public function handles_og(): bool        { return true; }
}
