<?php
if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

add_action('admin_init', 'binaryph_ai_seo_schedule_settings_init');
function binaryph_ai_seo_schedule_settings_init() {
    register_setting('binaryph_ai_seo_schedule_group', 'binaryph_ai_seo_schedule_enabled', ['sanitize_callback' => 'binaryph_ai_seo_sanitize_checkbox']);
    register_setting('binaryph_ai_seo_schedule_group', 'binaryph_ai_seo_schedule_frequency', ['sanitize_callback' => 'binaryph_ai_seo_sanitize_schedule_frequency']);
    register_setting('binaryph_ai_seo_schedule_group', 'binaryph_ai_seo_schedule_time', ['sanitize_callback' => 'sanitize_text_field']);

    add_settings_section(
        'binaryph_ai_seo_schedule_section',
        'Automation Settings',
        null,
        'binaryph-ai-seo-schedule'
    );

    add_settings_field(
        'schedule_enabled',
        'Enable Scheduling',
        'binaryph_ai_seo_schedule_enabled_callback',
        'binaryph-ai-seo-schedule',
        'binaryph_ai_seo_schedule_section'
    );
    add_settings_field(
        'schedule_frequency',
        'Frequency',
        'binaryph_ai_seo_schedule_frequency_callback',
        'binaryph-ai-seo-schedule',
        'binaryph_ai_seo_schedule_section'
    );
    add_settings_field(
        'schedule_time',
        'Daily Run Time',
        'binaryph_ai_seo_schedule_time_callback',
        'binaryph-ai-seo-schedule',
        'binaryph_ai_seo_schedule_section'
    );
}

function binaryph_ai_seo_sanitize_checkbox($input) {
    return '1' === $input ? '1' : '0';
}

function binaryph_ai_seo_sanitize_schedule_frequency($input) {
    $valid = ['hourly', 'daily', 'weekly'];
    if (in_array($input, $valid, true)) {
        return $input;
    }
    return 'daily';
}

function binaryph_ai_seo_schedule_enabled_callback() {
    $value = get_option('binaryph_ai_seo_schedule_enabled', '0');
    echo '<input type="checkbox" name="binaryph_ai_seo_schedule_enabled" value="1" ' . checked(1, $value, false) . ' />';
}

function binaryph_ai_seo_schedule_frequency_callback() {
    $value = get_option('binaryph_ai_seo_schedule_frequency', 'daily');
    $options = [
        'hourly' => 'Hourly',
        'daily' => 'Daily',
        'weekly' => 'Weekly'
    ];
    echo '<select name="binaryph_ai_seo_schedule_frequency">';
    foreach ($options as $key => $label) {
        echo '<option value="' . esc_attr($key) . '" ' . selected($value, $key, false) . '>' . esc_html($label) . '</option>';
    }
    echo '</select>';
}

function binaryph_ai_seo_schedule_time_callback() {
    $value = get_option('binaryph_ai_seo_schedule_time', '00:00');
    echo '<input type="time" name="binaryph_ai_seo_schedule_time" value="' . esc_attr($value) . '" />';
    echo '<p class="description">Set the time for daily runs (e.g., 03:00 for 3 AM). Used only when frequency is set to Daily.</p>';
}

function binaryph_ai_seo_schedule_page() {
    if (isset($_POST['run_now']) && isset($_POST['binaryph_ai_seo_run_now_nonce']) && wp_verify_nonce(sanitize_key($_POST['binaryph_ai_seo_run_now_nonce']), 'binaryph_ai_seo_run_now_action')) {
        binaryph_ai_seo_automate_focus_keywords();
        // Updated text to reflect the new API call limit logic
        echo '<div class="notice notice-success"><p>Automation task triggered successfully. It will perform up to 4 API calls per run to strictly prevent server timeouts while updating keywords and descriptions.</p></div>';
    }
    ?>
    <div class="wrap">
        <h1>Schedule</h1>
        <form method="post" action="options.php">
            <?php
            settings_fields('binaryph_ai_seo_schedule_group');
            do_settings_sections('binaryph-ai-seo-schedule');
            submit_button('Save Settings');
            ?>
        </form>
        <h2>Manual Run</h2>
        <form method="post">
            <?php wp_nonce_field('binaryph_ai_seo_run_now_action', 'binaryph_ai_seo_run_now_nonce'); ?>
            <input type="submit" name="run_now" value="Run Now" class="button">
            <p>Clicking <strong>Run Now</strong> will immediately trigger the automation task.</p>

<p>Even if you run it manually, the next scheduled run will still proceed as configured.</p>

<p><strong>Note:</strong> Whether you schedule this task or click <strong>Run Now</strong>, the plugin will automatically process your posts, pages, and products in small batches (capped at 4 API requests) to protect your server limits and avoid timeout errors.</p>
        </form>
    </div>
    <?php
}

// Update cron schedule when frequency settings are saved
add_action('update_option_binaryph_ai_seo_schedule_frequency', 'binaryph_ai_seo_update_cron_schedule', 10, 2);
function binaryph_ai_seo_update_cron_schedule($old_value, $new_value) {
    wp_clear_scheduled_hook('binaryph_ai_seo_cron_hook');
    if (get_option('binaryph_ai_seo_schedule_enabled', '0') == '1') {
        if ($new_value == 'daily') {
            $time_str = get_option('binaryph_ai_seo_schedule_time', '00:00');
            $timestamp = binaryph_ai_seo_get_next_daily_timestamp($time_str);
            wp_schedule_event($timestamp, 'daily', 'binaryph_ai_seo_cron_hook');
        } else {
            wp_schedule_event(time(), $new_value, 'binaryph_ai_seo_cron_hook');
        }
    }
}

// Update cron schedule when time settings are saved
add_action('update_option_binaryph_ai_seo_schedule_time', 'binaryph_ai_seo_update_cron_time', 10, 2);
function binaryph_ai_seo_update_cron_time($old_value, $new_value) {
    if (get_option('binaryph_ai_seo_schedule_enabled', '0') == '1' && get_option('binaryph_ai_seo_schedule_frequency', 'daily') == 'daily') {
        wp_clear_scheduled_hook('binaryph_ai_seo_cron_hook');
        $timestamp = binaryph_ai_seo_get_next_daily_timestamp($new_value);
        wp_schedule_event($timestamp, 'daily', 'binaryph_ai_seo_cron_hook');
    }
}

// Update cron schedule when enable/disable checkbox is saved
add_action('update_option_binaryph_ai_seo_schedule_enabled', 'binaryph_ai_seo_toggle_cron_schedule', 10, 2);
function binaryph_ai_seo_toggle_cron_schedule($old_value, $new_value) {
    if ($new_value == '1') {
        if (!wp_next_scheduled('binaryph_ai_seo_cron_hook')) {
            $frequency = get_option('binaryph_ai_seo_schedule_frequency', 'daily');
            if ($frequency == 'daily') {
                $time_str = get_option('binaryph_ai_seo_schedule_time', '00:00');
                $timestamp = binaryph_ai_seo_get_next_daily_timestamp($time_str);
                wp_schedule_event($timestamp, 'daily', 'binaryph_ai_seo_cron_hook');
            } else {
                wp_schedule_event(time(), $frequency, 'binaryph_ai_seo_cron_hook');
            }
        }
    } else {
        wp_clear_scheduled_hook('binaryph_ai_seo_cron_hook');
    }
}

function binaryph_ai_seo_get_next_daily_timestamp($time_str) {
    $now = current_time('timestamp');
    list($hour, $minute) = explode(':', $time_str);
    $next_time = mktime((int)$hour, (int)$minute, 0, (int)wp_date('n', $now), (int)wp_date('j', $now), (int)wp_date('Y', $now));
    if ($next_time < $now) {
        $next_time += 86400; // Add one day
    }
    return $next_time;
}
?>