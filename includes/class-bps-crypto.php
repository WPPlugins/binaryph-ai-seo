<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Crypto {
    const PREFIX = 'bps_enc_v1:';

    public static function init(): void {
        if (!self::available() && !get_transient('bps_crypto_warning_shown')) {
            add_action('admin_notices', [__CLASS__, 'libsodium_warning']);
        }
        if (get_transient('bps_crypto_undecryptable')) {
            add_action('admin_notices', [__CLASS__, 'undecryptable_warning']);
        }
    }

    public static function available(): bool {
        return function_exists('sodium_crypto_secretbox')
            && function_exists('sodium_crypto_secretbox_open')
            && defined('SODIUM_CRYPTO_SECRETBOX_NONCEBYTES')
            && defined('SODIUM_CRYPTO_SECRETBOX_KEYBYTES');
    }

    private static function key(): string {
        $salt = wp_salt('auth');
        return substr(hash('sha256', 'bps|' . $salt, true), 0, SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }

    /**
     * @param mixed $plaintext
     * @return mixed
     */
    public static function encrypt($plaintext) {
        if ($plaintext === '' || $plaintext === null) return '';
        // A key is being (re-)saved - the remedy the undecryptable notice asks for. Clear
        // the flag; any OTHER key that still can't be opened re-flags on its next read.
        delete_transient('bps_crypto_undecryptable');
        if (!self::available()) return $plaintext;
        try {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $cipher = sodium_crypto_secretbox((string) $plaintext, $nonce, self::key());
            return self::PREFIX . base64_encode($nonce . $cipher);
        } catch (Throwable $e) {
            return $plaintext;
        }
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    public static function decrypt($value) {
        if ($value === '' || $value === null) return '';
        if (strpos($value, self::PREFIX) !== 0) return $value;
        if (!self::available()) {
            // Ciphertext exists but libsodium is no longer installed - flag a distinct admin
            // notice so the user knows their previously-encrypted keys can't be read (rather than
            // the misleading "no API key configured" message they'd otherwise see).
            set_transient('bps_crypto_undecryptable', 1, DAY_IN_SECONDS);
            return '';
        }
        try {
            $bin = base64_decode(substr($value, strlen(self::PREFIX)), true);
            if ($bin === false || strlen($bin) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
                set_transient('bps_crypto_undecryptable', 1, DAY_IN_SECONDS);
                return '';
            }
            $nonce = substr($bin, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $cipher = substr($bin, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $plain = sodium_crypto_secretbox_open($cipher, $nonce, self::key());
            if ($plain === false) {
                // Ciphertext present but the key no longer opens it (wp_salt
                // rotation, DB migrated to another install). Same remedy as the
                // libsodium-missing case: re-enter the keys - so flag the same notice.
                set_transient('bps_crypto_undecryptable', 1, DAY_IN_SECONDS);
                return '';
            }
            return $plain;
        } catch (Throwable $e) {
            return '';
        }
    }

    /**
     * @param mixed $value
     */
    public static function is_encrypted($value): bool {
        return is_string($value) && strpos($value, self::PREFIX) === 0;
    }

    public static function migrate_plaintext_keys(): void {
        $keys = [
            'bps_grok_api_key', 'bps_gemini_api_key', 'bps_openrouter_api_key',
            'bps_ollama_api_key', 'bps_openwebui_api_key', 'bps_pollinations_api_key',
            'bps_groq_api_key', 'bps_cerebras_api_key', 'bps_mistral_api_key',
            'bps_brave_api_key', 'bps_google_pse_api_key',
        ];
        foreach ($keys as $k) {
            $v = get_option($k, '');
            if ($v && !self::is_encrypted($v)) {
                update_option($k, self::encrypt($v));
            }
        }
    }

    public static function libsodium_warning(): void {
        if (!current_user_can('manage_options')) return;
        echo '<div class="notice notice-warning"><p><strong>BinaryPH AI SEO:</strong> ';
        echo esc_html__('libsodium is not available on this server. API keys will be stored in plaintext. Consider upgrading PHP or contacting your host.', 'binaryph-ai-seo');
        echo '</p></div>';
        set_transient('bps_crypto_warning_shown', 1, DAY_IN_SECONDS);
    }

    public static function undecryptable_warning(): void {
        if (!current_user_can('manage_options')) return;
        // Re-check at render time: a key saved earlier in this request clears the flag.
        if (!get_transient('bps_crypto_undecryptable')) return;
        echo '<div class="notice notice-error"><p><strong>BinaryPH AI SEO:</strong> ';
        // Two causes set the flag - salt rotation / a DB migrated from another site (the
        // common one) and libsodium going missing - so don't blame either outright.
        echo esc_html__('Some saved API keys cannot be decrypted. They were encrypted with different WordPress salts (for example after a site migration or salt change), or libsodium is missing on this server. Re-enter your provider keys in Settings → AI & Search.', 'binaryph-ai-seo');
        echo '</p></div>';
    }
}
