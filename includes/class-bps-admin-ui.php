<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Admin_UI {

    /**
     * @param string $body
     * @param string $heading
     * @param string $page_id
     */
    public static function help_card($page_id, $heading, $body): void {
        $dismissed = get_user_meta(get_current_user_id(), 'bps_dismissed_help_' . $page_id, true);
        if ($dismissed) return;
        echo '<div class="bps-help-card" data-page="' . esc_attr($page_id) . '" role="region" aria-label="' . esc_attr__('Why this matters', 'binaryph-ai-seo') . '">';
        echo '<svg class="bps-help-icon" width="20" height="20" viewBox="0 0 20 20" aria-hidden="true"><circle cx="10" cy="10" r="9" stroke="currentColor" stroke-width="2" fill="none"/><path d="M10 6v5M10 14v.01" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>';
        echo '<div><strong>' . esc_html($heading) . '</strong><div>' . wp_kses_post($body) . '</div></div>';
        echo '<button type="button" class="bps-dismiss" aria-label="' . esc_attr__('Dismiss', 'binaryph-ai-seo') . '">&times;</button>';
        echo '</div>';
    }

    /**
     * Render the page header. $actions_html is intentionally raw HTML composed by
     * callers (links/buttons that include their own escaping). Filtered through
     * wp_kses_post() before output as a defense-in-depth guard.
     * @param string $actions_html
     * @param string $title
     */
    public static function page_header($title, $actions_html = ''): void {
        // Custom admin.php?page= screens never auto-print $wp_settings_errors
        // (core only does that on options pages), so flush our queued
        // save/error notices here where every plugin page renders its header.
        settings_errors('bps');
        echo '<div class="bps-page-header">';
        echo '<h1>' . esc_html($title) . '</h1>';
        if ($actions_html) {
            echo '<div class="bps-actions">' . wp_kses_post($actions_html) . '</div>';
        }
        echo '</div>';
    }

    /**
     * @param string $text
     */
    public static function tip($text): void {
        echo '<span class="bps-help-tip" tabindex="0" role="img" aria-label="' . esc_attr($text) . '" title="' . esc_attr($text) . '">?</span>';
    }

    /**
     * Show/hide toggle for a secret field (an API key). The field always renders hidden;
     * core.js flips its type while the toggle is pressed and never stores that state.
     */
    public static function secret_toggle(string $input_id): void {
        printf(
            '<button type="button" class="bps-btn bps-secret-toggle" aria-controls="%1$s" aria-pressed="false" aria-label="%2$s" data-label-show="%2$s" data-label-hide="%3$s"><span class="dashicons dashicons-visibility" aria-hidden="true"></span></button>',
            esc_attr($input_id),
            esc_attr__('Show key', 'binaryph-ai-seo'),
            esc_attr__('Hide key', 'binaryph-ai-seo')
        );
    }

    /**
     * Render an empty-state block. $icon_svg and $cta_html are intentionally raw HTML
     * (inline SVG and link/button markup composed by callers). Both run through
     * wp_kses() with a small allowed-tag set as defense-in-depth.
     * @param string $body
     * @param string $cta_html
     * @param string $heading
     * @param string $icon_svg
     */
    public static function empty_state($icon_svg, $heading, $body, $cta_html = ''): void {
        $svg_allowed = [
            'svg'    => ['width' => true, 'height' => true, 'viewbox' => true, 'fill' => true, 'stroke' => true, 'xmlns' => true, 'aria-hidden' => true],
            'circle' => ['cx' => true, 'cy' => true, 'r' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true],
            'path'   => ['d' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true],
            'rect'   => ['x' => true, 'y' => true, 'width' => true, 'height' => true, 'rx' => true, 'fill' => true, 'stroke' => true],
            'g'      => ['fill' => true, 'stroke' => true],
            'line'   => ['x1' => true, 'y1' => true, 'x2' => true, 'y2' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true],
        ];
        echo '<div class="bps-empty">';
        echo wp_kses($icon_svg, $svg_allowed);
        echo '<h3>' . esc_html($heading) . '</h3><p>' . esc_html($body) . '</p>';
        echo wp_kses_post($cta_html);
        echo '</div>';
    }

    public static function show_advanced(): bool {
        return get_option('bps_show_advanced_settings', '0') === '1';
    }

    /**
     * Render a styled toggle switch tied to a checkbox <input>.
     * @param string $aria_label
     * @param bool $checked
     * @param string $desc
     * @param string $label
     * @param string $name
     */
    public static function switch_input($name, $checked, $label = '', $desc = '', $aria_label = ''): void {
        ?>
        <label class="bps-switch">
            <input type="checkbox" name="<?php echo esc_attr($name); ?>" value="1" <?php checked($checked); ?><?php if ($aria_label !== ''): ?> aria-label="<?php echo esc_attr($aria_label); ?>"<?php endif; ?>>
            <span class="bps-switch-track" aria-hidden="true"></span>
            <?php if ($label || $desc): ?>
                <span>
                    <?php if ($label): ?><span class="bps-switch-label"><?php echo esc_html($label); ?></span><?php endif; ?>
                    <?php if ($desc):  ?><span class="bps-switch-desc"><?php echo esc_html($desc); ?></span><?php endif; ?>
                </span>
            <?php endif; ?>
        </label>
        <?php
    }

    /**
     * Render a feature card with an icon, label/description and a switch toggle.
     * $icon is a short literal string (emoji or single character), no HTML.
     * @param bool $checked
     * @param string $desc
     * @param string $icon
     * @param string $name
     * @param string $title
     */
    public static function feature_card($icon, $title, $desc, $name, $checked): void {
        ?>
        <div class="bps-feature-card">
            <div class="bps-feature-head">
                <div class="bps-feature-icon" aria-hidden="true"><?php echo esc_html($icon); ?></div>
                <div class="bps-feature-meta">
                    <h4><?php echo esc_html($title); ?></h4>
                    <p><?php echo esc_html($desc); ?></p>
                </div>
                <div class="bps-feature-toggle">
                    <label class="bps-switch">
                        <input type="checkbox" name="<?php echo esc_attr($name); ?>" value="1" <?php checked($checked); ?> aria-label="<?php echo esc_attr($title); ?>">
                        <span class="bps-switch-track" aria-hidden="true"></span>
                    </label>
                </div>
            </div>
        </div>
        <?php
    }
}
