<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Capabilities {
    const CAP = 'bps_manage_seo';

    public static function register() {
        $role = get_role('administrator');
        if ($role && !$role->has_cap(self::CAP)) {
            $role->add_cap(self::CAP);
        }
    }

    public static function user_can() {
        return current_user_can(self::CAP) || current_user_can('manage_options');
    }
}
