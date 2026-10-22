<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

/**
 * Author identity fields on the user profile screen: job title and social profile URLs.
 * They feed the author Person node in the schema graph (sameAs / jobTitle) - the
 * experience/expertise signals Google and AI answer engines use to attribute content
 * to a real, verifiable person.
 */
class BPS_User_Profile {
    const META_JOB    = 'bps_job_title';
    const META_SAMEAS = 'bps_sameas';

    public static function init(): void {
        if (!is_admin()) return;
        add_action('show_user_profile', [__CLASS__, 'render']);
        add_action('edit_user_profile', [__CLASS__, 'render']);
        add_action('personal_options_update', [__CLASS__, 'save']);
        add_action('edit_user_profile_update', [__CLASS__, 'save']);
    }

    /**
     * @param \WP_User $user
     */
    public static function render($user): void {
        if (!current_user_can('edit_user', $user->ID)) return;
        wp_nonce_field('bps_user_profile', 'bps_user_profile_nonce');
        ?>
        <h2><?php esc_html_e('Author SEO (BinaryPH AI SEO)', 'binaryph-ai-seo'); ?></h2>
        <table class="form-table" role="presentation">
            <tr>
                <th><label for="bps_job_title"><?php esc_html_e('Job title / expertise', 'binaryph-ai-seo'); ?></label></th>
                <td><input type="text" class="regular-text" id="bps_job_title" name="bps_job_title" value="<?php echo esc_attr(get_user_meta($user->ID, self::META_JOB, true)); ?>" placeholder="<?php esc_attr_e('e.g. Network Engineer', 'binaryph-ai-seo'); ?>"></td>
            </tr>
            <tr>
                <th><label for="bps_sameas"><?php esc_html_e('Social profiles', 'binaryph-ai-seo'); ?></label></th>
                <td>
                    <textarea class="large-text" rows="4" id="bps_sameas" name="bps_sameas" placeholder="https://www.linkedin.com/in/…&#10;https://x.com/…"><?php echo esc_textarea(implode("\n", self::sameas($user->ID))); ?></textarea>
                    <p class="description"><?php esc_html_e('One URL per line (LinkedIn, X, GitHub, personal site…). Added to your author schema so search engines and AI assistants can confirm who wrote your articles.', 'binaryph-ai-seo'); ?></p>
                </td>
            </tr>
        </table>
        <?php
    }

    /**
     * @param int $user_id
     */
    public static function save($user_id): void {
        if (!isset($_POST['bps_user_profile_nonce']) || !wp_verify_nonce(sanitize_key($_POST['bps_user_profile_nonce']), 'bps_user_profile')) return;
        if (!current_user_can('edit_user', $user_id)) return;
        if (isset($_POST['bps_job_title'])) {
            update_user_meta($user_id, self::META_JOB, sanitize_text_field(wp_unslash($_POST['bps_job_title'])));
        }
        if (isset($_POST['bps_sameas'])) {
            $lines = preg_split('/[\r\n]+/', (string) wp_unslash($_POST['bps_sameas'])); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each line is esc_url_raw()'d below.
            $urls  = array_values(array_unique(array_filter(array_map([__CLASS__, 'profile_url'], $lines))));
            update_user_meta($user_id, self::META_SAMEAS, $urls);
        }
    }

    /**
     * One profile line → a clean absolute http(s) URL, or '' for anything else. esc_url_raw()
     * alone would turn "not a url" into "http://not%20a%20url".
     * @param mixed $line
     * @return string
     */
    public static function profile_url($line) {
        $line = trim((string) $line);
        if (!preg_match('#^https?://[^\s/]+\.[^\s]+$#i', $line)) return '';
        return esc_url_raw($line, ['http', 'https']);
    }

    /**
     * Saved profile URLs for a user (the schema adds the core "Website" field itself).
     * @param mixed $user_id
     * @return array<mixed>
     */
    public static function sameas($user_id) {
        $urls = get_user_meta($user_id, self::META_SAMEAS, true);
        return is_array($urls) ? $urls : [];
    }
}
