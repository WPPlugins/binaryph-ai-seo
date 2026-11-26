<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

/**
 * AI-call load balancer + failover.
 *
 * Config lives in the `bps_lb_ai` option:
 *   [
 *     'strategy'  => 'free_first' | 'round_robin' | 'priority',
 *     'providers' => [                      // array order = priority
 *       ['id' => 'groq', 'enabled' => true, 'search' => 'off'|'native'|'external'],
 *       ...
 *     ],
 *   ]
 *
 * Per-provider models are separate `bps_{provider}_model` options (saved by the
 * settings tab, consumed via BPS_Providers::model_for()).
 *
 * chain() emits the ordered list of providers to attempt for one call:
 *   - only enabled + configured providers are considered;
 *   - strategy picks who goes first (see below);
 *   - providers in failure cooldown are moved to the back (still attempted last  - 
 *     a cooling provider is a worse bet, not a dead one);
 *   - an explicit $preferred provider (legacy callers / tests) always goes first.
 *
 * Strategies:
 *   free_first  - effectively-free providers (registry rule + selected model) come
 *                 before paid ones; rotation inside each group spreads rate-limit load.
 *   round_robin - flat rotation across the whole pool.
 *   priority    - the configured order, verbatim (classic failover-only).
 */
class BPS_AI_Router {

    const OPT = 'bps_lb_ai';
    const CURSOR_OPT = 'bps_lb_ai_cursor';
    const COOLDOWN_PREFIX = 'bps_provider_cooldown_';
    /** provider => failures in a row; a success or a settings save clears it. */
    const STREAK_OPT = 'bps_lb_fail_streak';
    /** Longest cooldown a failure streak can reach. */
    const MAX_STREAK_COOLDOWN = 2 * DAY_IN_SECONDS;

    /**
     * Normalized config: every registry provider present, valid strategy.
     * @return array<mixed>
     */
    public static function config(): array {
        $raw = get_option(self::OPT, null);
        $strategy = 'free_first';
        $rows = [];
        if (is_array($raw)) {
            if (in_array($raw['strategy'] ?? '', ['free_first', 'round_robin', 'priority'], true)) {
                $strategy = $raw['strategy'];
            }
            foreach ((array) ($raw['providers'] ?? []) as $row) {
                $id = is_array($row) ? (string) ($row['id'] ?? '') : '';
                if ($id === '' || !BPS_Providers::get($id) || isset($rows[$id])) continue;
                $search = in_array($row['search'] ?? '', ['off', 'native', 'external'], true) ? $row['search'] : 'off';
                $rows[$id] = ['id' => $id, 'enabled' => !empty($row['enabled']), 'search' => $search];
            }
        }
        if (empty($rows)) {
            // No saved config (pre-2.8 install mid-upgrade): synthesize from the legacy
            // default + fallback-chain options so routing behaves exactly as before.
            $legacy = [];
            $default = (string) get_option('bps_default_ai', 'pollinations');
            if ($default !== '') $legacy[] = $default;
            foreach (explode(',', (string) get_option('bps_fallback_chain', 'pollinations,openrouter,gemini')) as $p) {
                $p = trim($p);
                if ($p !== '' && !in_array($p, $legacy, true)) $legacy[] = $p;
            }
            $strategy = 'priority';
            foreach ($legacy as $id) {
                if (BPS_Providers::get($id)) {
                    $rows[$id] = ['id' => $id, 'enabled' => true, 'search' => 'off'];
                }
            }
        }
        // Ensure every registry provider appears (disabled) so the settings UI and
        // provider_settings() lookups never miss one.
        foreach (BPS_Providers::ids() as $id) {
            if (!isset($rows[$id])) $rows[$id] = ['id' => $id, 'enabled' => false, 'search' => 'off'];
        }
        return ['strategy' => $strategy, 'providers' => array_values($rows)];
    }

    /**
     * @return array{id:string,enabled:bool,search:string}
     * @param mixed $id
     */
    public static function provider_settings($id) {
        foreach (self::config()['providers'] as $row) {
            if ($row['id'] === $id) return $row;
        }
        return ['id' => (string) $id, 'enabled' => false, 'search' => 'off'];
    }

    /** Enabled + configured providers in configured priority order.
     * @return mixed[] */
    public static function pool(): array {
        $pool = [];
        foreach (self::config()['providers'] as $row) {
            if ($row['enabled'] && BPS_Providers::is_configured($row['id'])) $pool[] = $row['id'];
        }
        return $pool;
    }

    /**
     * Ordered provider ids to attempt for one AI call.
     *
     * @param string|null $preferred Explicit provider to try first (tests, legacy callers).
     * @return array<mixed>
     */
    public static function chain($preferred = null): array {
        $config = self::config();
        $pool = self::pool();

        if (!empty($pool)) {
            switch ($config['strategy']) {
                case 'round_robin':
                    $pool = self::rotate($pool, self::bump_cursor());
                    break;
                case 'free_first':
                    $free = [];
                    $paid = [];
                    foreach ($pool as $id) {
                        if (BPS_Providers::is_free_model($id, BPS_Providers::model_for($id))) $free[] = $id;
                        else $paid[] = $id;
                    }
                    $cursor = self::bump_cursor();
                    $pool = array_merge(self::rotate($free, $cursor), self::rotate($paid, $cursor));
                    break;
                // 'priority': configured order as-is.
            }
        }

        // Cooling providers drop to the back: still reachable as a last resort, but a
        // provider that just 429'd/500'd shouldn't burn the first attempt of every call.
        $hot = [];
        $cooling = [];
        foreach ($pool as $id) {
            if (self::in_cooldown($id)) $cooling[] = $id;
            else $hot[] = $id;
        }
        $chain = array_merge($hot, $cooling);

        // is_configured guard: a keyless preferred would be a guaranteed-dead first
        // attempt on every call (the executor rejects it before any HTTP anyway).
        if ($preferred && BPS_Providers::get($preferred) && BPS_Providers::is_configured($preferred)) {
            array_unshift($chain, $preferred);
        }
        return array_values(array_unique($chain));
    }

    /**
     * @param int $cursor
     * @param array<mixed> $items
     * @return array<mixed>
     */
    private static function rotate(array $items, $cursor) {
        $n = count($items);
        if ($n < 2) return $items;
        $offset = $cursor % $n;
        return array_merge(array_slice($items, $offset), array_slice($items, 0, $offset));
    }

    /**
     * Advance the shared rotation cursor. One bump per chain build; a lost race between
     * two concurrent requests only means two calls land on the same provider - harmless.
     */
    private static function bump_cursor(): int {
        $cursor = (int) get_option(self::CURSOR_OPT, 0);
        $next = ($cursor + 1) % 1000000;
        if (get_option(self::CURSOR_OPT, null) === null) {
            add_option(self::CURSOR_OPT, $next, '', false);
        } else {
            update_option(self::CURSOR_OPT, $next, false);
        }
        return $cursor;
    }

    /**
     * @param mixed $id
     */
    public static function in_cooldown($id): bool {
        return (bool) get_transient(self::COOLDOWN_PREFIX . $id);
    }

    /**
     * Put a provider on cooldown after a failed call so subsequent chains de-prioritize
     * it. 429 responses can pass their Retry-After; otherwise the configured default.
     *
     * The cooldown doubles with every failure in a row, up to two days. A fixed cooldown of
     * an hour or less is always over by the next nightly run, so a provider that cannot
     * work (no credit, no allowance) took a first-attempt slot again every night. A
     * cooling provider is still tried last, and one success clears the streak.
     * @param mixed $id
     * @param int $retry_after
     */
    public static function record_failure($id, $retry_after = 0): void {
        $duration = (int) get_option('bps_lb_cooldown_secs', 300);
        $duration = max(30, min(3600, $duration));
        if ((int) $retry_after > 0) $duration = max($duration, min(3600, (int) $retry_after));

        $streaks = get_option(self::STREAK_OPT, []);
        if (!is_array($streaks)) $streaks = [];
        $streak = min(50, (int) ($streaks[(string) $id] ?? 0) + 1);
        $streaks[(string) $id] = $streak;
        update_option(self::STREAK_OPT, $streaks, false);
        $duration = (int) min(self::MAX_STREAK_COOLDOWN, $duration * (2 ** min(12, $streak - 1)));

        set_transient(self::COOLDOWN_PREFIX . $id, 1, $duration);
    }

    /**
     * @param mixed $id
     */
    public static function record_success($id): void {
        delete_transient(self::COOLDOWN_PREFIX . $id);
        $streaks = get_option(self::STREAK_OPT, []);
        if (is_array($streaks) && isset($streaks[(string) $id])) {
            unset($streaks[(string) $id]);
            update_option(self::STREAK_OPT, $streaks, false);
        }
    }

    /** Fresh start for every provider: used when the routing settings are saved. */
    public static function clear_cooldowns(): void {
        foreach (BPS_Providers::ids() as $id) {
            delete_transient(self::COOLDOWN_PREFIX . $id);
        }
        delete_option(self::STREAK_OPT);
    }

    /**
     * Resolve the effective search behavior for one provider on one call:
     * '' (no search), 'native', or 'external'. 'native' on a provider without native
     * support silently becomes 'external' so a config created before a provider lost
     * (or never had) native search still does the right thing.
     * @param mixed $id
     */
    public static function search_mode($id): string {
        $mode = self::provider_settings($id)['search'];
        if ($mode === 'off') return '';
        if ($mode === 'native' && BPS_Providers::supports_native_search($id) !== '') return 'native';
        return class_exists('BPS_Search') && BPS_Search::available() ? 'external' : '';
    }

    /**
     * Persist a sanitized config array (settings tab / migration). Also writes back the
     * legacy bps_default_ai + bps_fallback_chain options so third-party code and filters
     * that read them keep seeing a truthful value.
     * @param array<mixed> $providers
     * @param string $strategy
     */
    public static function save_config($strategy, array $providers): void {
        if (!in_array($strategy, ['free_first', 'round_robin', 'priority'], true)) $strategy = 'free_first';
        $rows = [];
        foreach ($providers as $row) {
            $id = is_array($row) ? (string) ($row['id'] ?? '') : '';
            if ($id === '' || !BPS_Providers::get($id) || isset($rows[$id])) continue;
            $search = in_array($row['search'] ?? '', ['off', 'native', 'external'], true) ? $row['search'] : 'off';
            $rows[$id] = ['id' => $id, 'enabled' => !empty($row['enabled']), 'search' => $search];
        }
        foreach (BPS_Providers::ids() as $id) {
            if (!isset($rows[$id])) $rows[$id] = ['id' => $id, 'enabled' => false, 'search' => 'off'];
        }
        update_option(self::OPT, ['strategy' => $strategy, 'providers' => array_values($rows)]);

        $enabled = [];
        foreach ($rows as $row) {
            if ($row['enabled']) $enabled[] = $row['id'];
        }
        if (!empty($enabled)) {
            update_option('bps_default_ai', $enabled[0]);
            update_option('bps_fallback_chain', implode(',', $enabled));
        }
        // A saved configuration (new key, new model, a provider switched back on) gets a
        // fresh start instead of waiting out a cooldown earned by the old one.
        self::clear_cooldowns();
        // Bust the AI response cache - routing/search config changes what a prompt returns.
        update_option('bps_ai_cache_ver', (int) get_option('bps_ai_cache_ver', 1) + 1);
    }
}
