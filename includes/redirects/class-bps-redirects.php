<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

/**
 * Custom-table CRUD for bps_redirects and bps_404s. Table names come from
 * $wpdb->prefix + hard-coded suffix (safe-by-construction). Neither table is
 * covered by a core caching API, so direct queries are intentional.
 */
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter

class BPS_Redirects {
    const ALLOWED_CODES = [301, 302, 307, 410, 451];
    /**
     * The five Rank-Math-style match types. `exact` is path-equality (indexed lookup);
     * the rest are scanned in PHP after a single bulk fetch of effective-active rows.
     */
    const MATCH_TYPES = ['exact', 'contains', 'starts', 'ends', 'regex'];

    public static function init(): void {
        add_action('template_redirect', [__CLASS__, 'maybe_redirect'], 1);
        add_action('template_redirect', [__CLASS__, 'maybe_log_404'], 999);
    }

    /**
     * SQL fragment that filters a redirect query down to effective-active rows.
     * "Effective active" means: user toggle is on, AND any scheduled activate_at has
     * already passed, AND any scheduled deactivate_at has not yet passed. Used by
     * every read path that fires a redirect - disabled or out-of-window rows must
     * never redirect, ever.
     */
    private static function effective_active_sql(): string {
        return "active = 1
            AND (activate_at IS NULL OR activate_at <= UTC_TIMESTAMP())
            AND (deactivate_at IS NULL OR deactivate_at > UTC_TIMESTAMP())";
    }

    public static function maybe_redirect(): void {
        if (is_admin()) return;
        $req = self::current_path();
        if (!$req) return;

        // Never redirect core WordPress system endpoints (saves DB lookups on high-volume API/cron traffic)
        if (preg_match('#/wp-(login|json|cron|includes)(/|\.php|$)#i', $req)) return;

        // Cached rule counts: most sites have zero redirects, and this hook runs on
        // EVERY front-end request - without the short-circuit each pageview paid 1-2
        // uncached queries for nothing. Counts ignore active/schedule state on purpose
        // (conservative - the real lookups below still enforce it) so time passing
        // can't make the cache wrong.
        $counts = self::rule_counts();
        if ($counts['exact'] === 0 && $counts['pattern'] === 0) return;

        // 1) Exact-match (indexed) - handles match_type='exact' rows. The single SQL covers
        //    both case-sensitive (BINARY equality) and case-insensitive (default collation
        //    equality, but only when the row opts into ignore_case) lookups.
        $row = $counts['exact'] > 0 ? self::find_exact_match($req) : null;

        // 2) Pattern scan - match_type IN ('contains','starts','ends','regex'). Bounded fetch
        //    + PHP-side test of each row's pattern. Older versions had an `~...~`-wrapped
        //    regex convention; the migration in BPS_Installer backfills those rows to
        //    match_type='regex' so they stay live.
        //
        //    Pattern matching uses the RAW request path (no trailing-slash normalization)
        //    so "ends with .html" rules can match `/old-page.html`. The exact-match path
        //    above keeps the normalization since it backs the UNIQUE-source dedupe.
        if (!$row && $counts['pattern'] > 0) {
            $row = self::find_pattern_match(self::current_raw_path());
        }
        if (!$row) return;

        global $wpdb;
        $table = $wpdb->prefix . 'bps_redirects';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->update($table, ['hits' => $row->hits + 1, 'last_hit' => current_time('mysql')], ['id' => $row->id]);

        $code = (int) $row->code;
        if (!in_array($code, self::ALLOWED_CODES, true)) $code = 301;

        // 410 / 451 do not redirect - they emit a status and stop.
        if ($code === 410) {
            status_header(410);
            nocache_headers();
            wp_die(esc_html__('410: Gone', 'binaryph-ai-seo'), '', ['response' => 410]);
            // Reviewed (code check): a filtered wp_die handler may return, so exit stays as a backstop.
            exit; // @phpstan-ignore deadCode.unreachable
        }
        if ($code === 451) {
            status_header(451);
            nocache_headers();
            wp_die(esc_html__('451: Unavailable for legal reasons', 'binaryph-ai-seo'), '', ['response' => 451]);
            // Reviewed (code check): a filtered wp_die handler may return, so exit stays as a backstop.
            exit; // @phpstan-ignore deadCode.unreachable
        }

        $target = $row->target;

        // Capture the redirect host from the rule as STORED, before any regex
        // back-reference substitution below - a target like `$1` would otherwise
        // carry a visitor-controlled host, turning the allowed-hosts whitelist
        // into an open redirect.
        $stored_target_host = wp_parse_url((string) $row->target, PHP_URL_HOST);

        // For regex rows, support back-references in the target (e.g. /old/(.+) -> /new/$1).
        // We MUST run preg_replace against the same raw path the row was matched against
        // (current_raw_path), not the normalized $req - otherwise a regex with a `$` anchor
        // matches in find_pattern_match() but fails to capture in preg_replace, making the
        // back-references resolve to empty strings. Pre-2.6 the regex source was wrapped in
        // `~...~`; 2.6+ keeps the wrapper as the canonical storage form for legacy parity.
        if ($row->match_type === 'regex') {
            $pattern = self::regex_pattern($row->source, !empty($row->ignore_case));
            if ($pattern) {
                $req_raw = self::current_raw_path();
                $replaced = @preg_replace($pattern, $target, $req_raw);
                if ($replaced === null) return; // bad regex - fail closed (don't redirect)
                // Loop guard: if the substituted same-site target STILL matches this rule's
                // own pattern, the redirect target would re-trigger the same rule on the next
                // request and loop forever (e.g. source ~^/p/(.*)$~ with target /p/$1-x).
                // Bail instead of sending the browser into a redirect loop. Cross-site targets
                // leave this WordPress install entirely, so they can't loop back here.
                $rep_parts = wp_parse_url($replaced);
                $rep_host  = $rep_parts['host'] ?? '';
                $home_host = wp_parse_url(home_url(), PHP_URL_HOST);
                if (($rep_host === '' || strcasecmp($rep_host, (string) $home_host) === 0)
                    && @preg_match($pattern, (string) ($rep_parts['path'] ?? $replaced))) {
                    return;
                }
                $target = $replaced;
            }
        }

        // Self-target check: prevents the simplest form of redirect loop where the user
        // wrote `source=/foo/, target=/foo/`. Without this we'd send the browser back to
        // the same URL (or its trailing-slash variant) until it gives up. Only same-site
        // targets can loop - a cross-domain rule like /pricing/ → https://newbrand.com/pricing/
        // shares the path but leaves this install, so it must still fire.
        $target_parts = wp_parse_url($target);
        $target_host  = is_array($target_parts) ? (string) ($target_parts['host'] ?? '') : '';
        $site_host    = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        $target_path  = is_array($target_parts) ? ($target_parts['path'] ?? '') : '';
        if ($target_path && ($target_host === '' || strcasecmp($target_host, $site_host) === 0)) {
            $target_norm = rtrim((string) $target_path, '/') . '/';
            if ($target_norm === $req) return;
        }

        if (strpos($target, 'http') !== 0) $target = home_url($target);
        // wp_safe_redirect() only allows same-host targets and silently falls
        // back to admin_url() for anything else - which would send visitors of
        // an external-domain redirect to the wp-login screen instead. Targets
        // are admin-entered and sanitized at save time, so whitelist the host
        // from the stored rule while keeping wp_safe_redirect's validation
        // (a substituted host that differs from the stored one is refused).
        if ($stored_target_host) {
            add_filter('allowed_redirect_hosts', function ($hosts) use ($stored_target_host) {
                // wp_validate_redirect() lowercases the target host before its in_array()
                // check, so a mixed-case stored host (NewBrand.com) must be lowercased too.
                $hosts[] = strtolower((string) $stored_target_host);
                return $hosts;
            });
        }
        wp_safe_redirect($target, $code);
        exit;
    }

    public static function maybe_log_404(): void {
        if (!is_404()) return;
        if (get_option('bps_redirect_404_logging', '1') !== '1') return;
        $url = self::current_path();
        if (!$url) return;
        // Skip bot-scan / attack-probe noise so it doesn't pollute the score and the UI.
        // The live query string is passed explicitly - this is the ONLY caller that may
        // match against it (see is_noise_url).
        $qs = isset($_SERVER['QUERY_STRING']) ? (string) wp_unslash($_SERVER['QUERY_STRING']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- regex match only; never echoed/stored.
        if (self::is_noise_url($url, $qs)) return;
        global $wpdb;
        $table = $wpdb->prefix . 'bps_404s';
        // Atomic upsert via INSERT ... ON DUPLICATE KEY UPDATE - concurrent 404s for the
        // same URL no longer race against each other (SELECT-then-INSERT had a TOCTOU
        // window where the second insert silently failed on the UNIQUE(url(191)) index).
        $referrer = isset($_SERVER['HTTP_REFERER']) ? substr(esc_url_raw(wp_unslash($_SERVER['HTTP_REFERER'])), 0, 255) : '';
        $now = current_time('mysql');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (url, referrer, hits, last_hit) VALUES (%s, %s, 1, %s)
             ON DUPLICATE KEY UPDATE hits = hits + 1, last_hit = VALUES(last_hit), referrer = COALESCE(NULLIF(VALUES(referrer), ''), referrer)",
            $table,
            substr($url, 0, 255),
            $referrer,
            $now
        ));
    }

    /**
     * Returns true for paths that look like attacker/bot scans. These dominate 404 logs
     * on most public sites - every minute someone probes /.env, /wp-config.bak, /.git/...
     * and so on. Filtering them at ingest keeps the log focused on real broken links a
     * human might click, and keeps the "Low 404 rate" score from scoring the user
     * negatively for traffic they have no agency over.
     *
     * Filter `bps_404_noise_patterns` to add/remove. Set option `bps_404_filter_noise`
     * to '0' to disable filtering entirely (defaults to '1').
     * @param string|null $query
     * @param string $url
     */
    public static function is_noise_url($url, $query = null): bool {
        if (get_option('bps_404_filter_noise', '1') !== '1') return false;
        $patterns = apply_filters('bps_404_noise_patterns', [
            // Secrets/config probes
            '#/\.env(\.|$|/)#i',
            '#/\.git(/|$)#i',
            '#/\.svn(/|$)#i',
            '#/\.htaccess$#i',
            '#/wp-config(\.|-).*$#i',
            '#/phpinfo\.php#i',
            // Backup/archive extensions on root paths
            '#\.(bak|swp|orig|old|sql|sql\.gz|tar|tar\.gz|zip|rar)$#i',
            // Common attack endpoints
            '#/xmlrpc\.php#i',
            // PHP shell / RCE probes
            '#/(shell|c99|r57|wso|alfa|adminer)\.php#i',
            // Author-enum exploit probes (matched against the query string - see below)
            '#(?:^|&|\?)author=\d+#i',
            // WordPress system paths and APIs
            '#/wp-(admin|login|includes|json|cron|signup|activate|mail|trackback)(/|\.php|$)#i',
            '#/wp-content/(plugins|themes|mu-plugins|upgrade)/#i',
            // CGI / Apache vulnerability probes
            '#/cgi-bin/#i',
            // Vendor leak probes
            '#/vendor/phpunit/#i',
        ]);
        // The query string is matched only when the CALLER passes it (ingest time  - 
        // maybe_log_404). This used to read $_SERVER['QUERY_STRING'] directly, which
        // poisoned stored-row sweeps: clean_noise()/bulk_404_summary() iterate SAVED
        // rows, and a triggering request that itself carried e.g. ?author=1 classified
        // every scanned row as noise - one Clean-noise click could wipe the whole log.
        $query = (is_string($query) && $query !== '') ? '?' . ltrim($query, '?') : '';
        // Test both the raw path and a trailing-slash-stripped variant. maybe_log_404()
        // stores URLs via current_path(), which appends a trailing slash, so $-anchored
        // extension patterns (\.zip$, /.htaccess$) would never match a probe like
        // /backup.zip (stored as /backup.zip/) without this. Stripping one trailing slash
        // doesn't hurt the directory patterns, which match an interior "/dir/" substring.
        $paths = [$url];
        $deslashed = ($url !== '/') ? rtrim((string) $url, '/') : $url;
        if ($deslashed !== $url && $deslashed !== '') $paths[] = $deslashed;
        foreach ($patterns as $p) {
            foreach ($paths as $candidate) {
                if (@preg_match($p, $candidate)) return true;
            }
            if ($query !== '' && @preg_match($p, $query)) return true;
        }
        return false;
    }

    public static function current_path(): string {
        $uri = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '';
        if (!$uri) return '';
        $parts = wp_parse_url($uri);
        $path = $parts['path'] ?? '/';
        return rtrim($path, '/') . '/';
    }

    /**
     * Same as current_path() but WITHOUT the trailing-slash normalization. Used by
     * find_pattern_match() so that "ends with .html" rules can match `/old-page.html`
     * (which current_path() would turn into `/old-page.html/`). Pattern matchers compare
     * raw bytes, not normalized paths - the user types what they expect to match.
     * @return string
     */
    private static function current_raw_path() {
        $uri = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '';
        if (!$uri) return '';
        $parts = wp_parse_url($uri);
        $path = $parts['path'] ?? '/';
        return $path === '' ? '/' : $path;
    }

    /**
     * Returns the row whose `source` exactly matches $source as a path string.
     * Used by the admin form's "is this source already used?" check, the slug-rename
     * auto-redirect, and the CSV import dedupe - all of which key off literal source.
     * NOT used by the front-end redirect dispatcher (which goes through find_exact_match()
     * because it needs the effective_active filter).
     * @param string $source
     * @return mixed
     */
    public static function find($source) {
        global $wpdb;
        $table = $wpdb->prefix . 'bps_redirects';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE source = %s LIMIT 1", $source));
    }

    /**
     * Stored match_type of a rule by id ('exact' when the row is missing). Lets the REST
     * inline-edit path pick the right sanitizer mode when only the source is changing.
     * @param int $id
     */
    public static function match_type_of($id): string {
        global $wpdb;
        $table = $wpdb->prefix . 'bps_redirects';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $mt = $wpdb->get_var($wpdb->prepare("SELECT match_type FROM $table WHERE id = %d", (int) $id));
        return in_array($mt, self::MATCH_TYPES, true) ? $mt : 'exact';
    }

    /**
     * Front-end exact-match lookup with effective-active gating. Single SQL covers both
     * case-sensitive (default) and case-insensitive (ignore_case=1) exact matches:
     *   - BINARY equality is case-sensitive (and respects MySQL's binary collation).
     *   - The non-binary equality clause only fires for rows that opted into ignore_case=1,
     *     so a case-sensitive rule with mixed-case source won't accidentally match a
     *     differently-cased request.
     * Limit 1 because exact source has UNIQUE index - at most one row can match.
     * @param string $req
     * @return mixed
     */
    private static function find_exact_match($req) {
        global $wpdb;
        $table = $wpdb->prefix . 'bps_redirects';
        $where_active = self::effective_active_sql();
        // The ci-collation equality `source = %s` leads so the UNIQUE source(191) index
        // is used (a leading BINARY cast forced a full scan); its match set is a
        // superset of binary equality, and the residual predicate then enforces
        // exact-case unless the row opted into ignore_case. Identical results.
        // Reviewed (code check): $where_active is the constant SQL fragment from effective_active_sql(); no input reaches it.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM %i
             WHERE match_type='exact'
               AND $where_active
               AND source = %s
               AND ((BINARY source = %s) OR ignore_case = 1)
             LIMIT 1",
            $table,
            $req,
            $req
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    /**
     * Cached {exact, pattern} rule counts for the front-end short-circuit. Busted by
     * every mutation path (add/update/delete/bulk ops - CSV import funnels through
     * add()). 12h TTL is only a safety net.
     * @return array<string, int>
     */
    private static function rule_counts() {
        $counts = get_transient('bps_redirect_counts');
        if (is_array($counts) && isset($counts['exact'], $counts['pattern'])) {
            return ['exact' => (int) $counts['exact'], 'pattern' => (int) $counts['pattern']];
        }
        global $wpdb;
        $table = $wpdb->prefix . 'bps_redirects';
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $counts = [
            'exact'   => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE match_type='exact'", $table)),
            'pattern' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE match_type <> 'exact'", $table)),
        ];
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        set_transient('bps_redirect_counts', $counts, 12 * HOUR_IN_SECONDS);
        return $counts;
    }

    /** @internal Call after any write to the redirects table. */
    public static function bust_rule_counts(): void {
        delete_transient('bps_redirect_counts');
    }

    /**
     * Front-end pattern-match lookup. Loads up to `bps_redirect_pattern_scan_cap` (default
     * 500) effective-active non-exact rows ordered by id ASC (insertion order - predictable
     * "first rule wins" semantics, matches Rank Math's behavior), then tests each in PHP.
     * Returns the first row whose pattern matches the request path; null if none.
     * @param mixed $req
     * @return mixed
     */
    private static function find_pattern_match($req) {
        global $wpdb;
        $table = $wpdb->prefix . 'bps_redirects';
        $cap = (int) apply_filters('bps_redirect_pattern_scan_cap', 500);
        $cap = max(1, min(5000, $cap));
        $where_active = self::effective_active_sql();
        // Reviewed (code check): $where_active is the constant SQL fragment from effective_active_sql(); no input reaches it.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM %i
             WHERE match_type IN ('contains','starts','ends','regex')
               AND $where_active
             ORDER BY id ASC LIMIT %d",
            $table,
            $cap
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        if (!$rows) return null;
        foreach ($rows as $row) {
            if (self::row_matches_request($row, $req)) return $row;
        }
        return null;
    }

    /**
     * Tests a single redirect row's pattern against the request path. Routing by match_type
     * keeps the per-type logic readable and lets us add types later (e.g. "matches"
     * with anchored regex) without touching the dispatcher.
     * @param mixed $req
     * @param mixed $row
     * @return bool
     */
    private static function row_matches_request($row, $req) {
        $needle = (string) $row->source;
        $haystack = $req;
        $ci = !empty($row->ignore_case);
        switch ($row->match_type) {
            case 'contains':
                if ($needle === '') return false;
                return $ci ? (stripos($haystack, $needle) !== false) : (strpos($haystack, $needle) !== false);
            case 'starts':
                if ($needle === '') return false;
                $len = strlen($needle);
                return $ci
                    ? (strncasecmp($haystack, $needle, $len) === 0)
                    : (strncmp($haystack, $needle, $len) === 0);
            case 'ends':
                if ($needle === '') return false;
                $len = strlen($needle);
                if (strlen($haystack) < $len) return false;
                $tail = substr($haystack, -$len);
                return $ci ? (strcasecmp($tail, $needle) === 0) : ($tail === $needle);
            case 'regex':
                $pattern = self::regex_pattern($needle, $ci);
                if (!$pattern) return false;
                return (bool) @preg_match($pattern, $haystack);
        }
        return false;
    }

    /**
     * Builds the PCRE pattern from a stored regex source. Canonical storage is `~BODY~`
     * (legacy + new); a bare body without the wrapper is also accepted so users can
     * paste a raw regex into the form without thinking about delimiters. The `i` flag is
     * applied when the row's ignore_case=1.
     * @param bool $case_insensitive
     * @param mixed $source
     * @return string|null
     */
    private static function regex_pattern($source, $case_insensitive = false) {
        if (preg_match('/^~(.+)~$/', $source, $m)) {
            $body = $m[1];
        } else {
            $body = $source;
        }
        if ($body === '') return null;
        // Escape bare `#` delimiters only - a user who already wrote `\#` would otherwise
        // get `\\#` (a literal backslash followed by an unescaped delimiter = broken regex).
        $body = preg_replace('/(?<!\\\\)#/', '\#', $body);
        return '#' . $body . '#' . ($case_insensitive ? 'i' : '');
    }

    /**
     * Inserts a redirect row. The 3-arg call signature is preserved (`add($source, $target,
     * $code)` defaults to exact match, case-sensitive, active, no schedule) so every legacy
     * caller - admin form, slug-rename hook, CSV import, migrator, quick-redirect button  - 
     * keeps working without modification.
     *
     * Pass an array as $opts to set match_type / ignore_case / active / activate_at /
     * deactivate_at. activate_at and deactivate_at are MySQL DATETIME strings in UTC
     * (caller is responsible for converting from site time).
     *
     * Refuses to create a redirect from `/` (the homepage). Rank Math calls this out
     * explicitly - a homepage redirect can lock the user out of their own site if the
     * destination is broken, and there's no way to recover except editing the database
     * directly. We block it at the data layer so every caller (form, CSV import, slug
     * rename, migrator) inherits the safety guarantee.
     *
     * @param int|array<mixed> $opts Either legacy int $code or an opts array.
     * @return int|false Inserted row id, or false on failure / dedupe / safety-block.
     * @param mixed $source
     * @param mixed $target
     */
    public static function add($source, $target, $opts = 301) {
        global $wpdb;
        $table = $wpdb->prefix . 'bps_redirects';

        // Back-compat: 3-arg form with $opts as int code.
        if (is_array($opts)) {
            $code        = isset($opts['code']) ? (int) $opts['code'] : 301;
            $match_type  = isset($opts['match_type']) && in_array($opts['match_type'], self::MATCH_TYPES, true) ? $opts['match_type'] : 'exact';
            $ignore_case = !empty($opts['ignore_case']) ? 1 : 0;
            $active      = isset($opts['active']) ? ((int) $opts['active'] ? 1 : 0) : 1;
            $activate_at   = !empty($opts['activate_at'])   ? (string) $opts['activate_at']   : null;
            $deactivate_at = !empty($opts['deactivate_at']) ? (string) $opts['deactivate_at'] : null;
        } else {
            $code = (int) $opts;
            $match_type = 'exact';
            $ignore_case = 0;
            $active = 1;
            $activate_at = null;
            $deactivate_at = null;
        }
        if (!in_array($code, self::ALLOWED_CODES, true)) $code = 301;

        // Source normalisation depends on match type. Exact-match sources are paths and
        // get the standard "/foo/" shape; pattern-match sources are needles/regexes and
        // are stored verbatim (regex sources keep their `~...~` wrapper if present, but
        // it's no longer required to be detected as a regex - the column tells us now).
        if ($match_type === 'exact') {
            $source = '/' . ltrim((string) $source, '/');
            $source = rtrim($source, '/') . '/';
            // Homepage lockout guard. Rank Math: "Rank Math's Redirection module does not
            // allow redirection of the homepage. If you try to redirect the homepage you'll
            // no longer be able to access your website." Same reasoning here.
            if ($source === '/') return false;
            // System paths lockout guard so users don't break WP admin/login/API.
            if (preg_match('#/wp-(admin|login|includes|json|cron)(/|\.php|$)#i', $source)) return false;
        } else {
            $source = trim((string) $source);
            if ($source === '') return false;
        }

        // De-dupe on exact source up front (friendlier than relying on the DB error).
        // Pattern-match rows are also unique-by-source - the UNIQUE KEY on source(191)
        // applies to every row, the migrator's ON-DUPLICATE-KEY imports depend on it,
        // and two rules with the same needle would be ambiguous anyway (only one could
        // fire) - so a duplicate pattern insert fails below and we return false.
        if ($match_type === 'exact' && self::find($source)) return false;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $inserted = $wpdb->insert($table, [
            'source'        => $source,
            'target'        => (string) $target,
            'match_type'    => $match_type,
            'ignore_case'   => $ignore_case,
            'active'        => $active,
            'activate_at'   => $activate_at,
            'deactivate_at' => $deactivate_at,
            'code'          => $code,
            'hits'          => 0,
            'created_at'    => current_time('mysql'),
        ]);
        // Check the actual insert result, not just $wpdb->insert_id - on failure (e.g.
        // a race where another process won a UNIQUE-constraint conflict between our
        // find() and our insert), insert_id retains its previous value, which would
        // make the caller think the insert succeeded AND would falsely delete the
        // matching 404 row below.
        if ($inserted === false) return false;
        $insert_id = $wpdb->insert_id;
        // The 404 row for this exact source is now resolved; deleting it both removes
        // visual noise from the Redirects page and stops it counting against the
        // "Low 404 rate" score component. Pattern-match sources skip this - a single
        // contains/starts/ends/regex rule could resolve many 404 URLs at once and we
        // don't want to mass-delete on insert.
        if ($insert_id && $match_type === 'exact') {
            $logs404 = $wpdb->prefix . 'bps_404s';
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $deleted = (int) $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE url = %s', $logs404, $source));
            if ($deleted > 0) delete_transient('bps_404_summary');
        }
        self::bust_rule_counts();
        return $insert_id;
    }

    /**
     * Updates an existing redirect by id. Whitelisted fields only (no $wpdb->update of an
     * arbitrary $data array - caller could otherwise sneak `id` or `created_at` overwrites).
     *
     * Same homepage-lockout guard applies if the user edits an existing exact rule's source
     * down to "/".
     * @param array<mixed> $data
     * @param int $id
     */
    public static function update($id, array $data): bool {
        $id = (int) $id;
        if ($id <= 0) return false;
        global $wpdb;
        $table = $wpdb->prefix . 'bps_redirects';
        $allowed = ['source', 'target', 'match_type', 'ignore_case', 'active', 'activate_at', 'deactivate_at', 'code'];
        $clean = [];
        foreach ($allowed as $k) {
            if (!array_key_exists($k, $data)) continue;
            $v = $data[$k];
            switch ($k) {
                case 'match_type':
                    if (!in_array($v, self::MATCH_TYPES, true)) continue 2;
                    break;
                case 'ignore_case':
                case 'active':
                    $v = ((int) $v) ? 1 : 0;
                    break;
                case 'code':
                    $v = (int) $v;
                    if (!in_array($v, self::ALLOWED_CODES, true)) $v = 301;
                    break;
                case 'activate_at':
                case 'deactivate_at':
                    $v = ($v === '' || $v === null) ? null : (string) $v;
                    break;
                case 'source':
                case 'target':
                    $v = (string) $v;
                    break;
            }
            $clean[$k] = $v;
        }
        // Re-apply normalisation + homepage guard if source/match_type are changing.
        if (isset($clean['source'])) {
            $type_now = $clean['match_type'] ?? null;
            if ($type_now === null) {
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $type_now = $wpdb->get_var($wpdb->prepare('SELECT match_type FROM %i WHERE id=%d', $table, $id));
            }
            if ($type_now === 'exact') {
                $clean['source'] = '/' . ltrim($clean['source'], '/');
                $clean['source'] = rtrim($clean['source'], '/') . '/';
                if ($clean['source'] === '/') return false;
                if (preg_match('#/wp-(admin|login|includes|json|cron)(/|\.php|$)#i', $clean['source'])) return false;
            } else {
                $clean['source'] = trim($clean['source']);
                if ($clean['source'] === '') return false;
            }
        }
        if (empty($clean)) return false;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $r = $wpdb->update($table, $clean, ['id' => $id]);
        if ($r === false) return false;
        self::bust_rule_counts();
        // Same 404-row cleanup add() does: if the user changed an exact-match source to
        // resolve a different 404 URL, the matching 404 row should be removed so it stops
        // appearing in the redirects page UI and stops counting against the score.
        // Pattern-match sources skip this - they could resolve many 404 URLs at once.
        if (isset($clean['source'])) {
            $type_now = $clean['match_type'] ?? null;
            if ($type_now === null) {
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $type_now = $wpdb->get_var($wpdb->prepare('SELECT match_type FROM %i WHERE id=%d', $table, $id));
            }
            if ($type_now === 'exact') {
                $logs404 = $wpdb->prefix . 'bps_404s';
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $deleted = (int) $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE url = %s', $logs404, $clean['source']));
                if ($deleted > 0) {
                    delete_transient('bps_404_summary');
                    if (class_exists('BPS_Score')) BPS_Score::bust_cache();
                }
            }
        }
        return true;
    }

    /**
     * Bulk delete by id list. Used by the redirects table's bulk-action toolbar.
     * @param list<int> $ids
     */
    public static function bulk_delete(array $ids): int {
        $ids = array_values(array_filter(array_map('intval', $ids), function ($n) { return $n > 0; }));
        if (empty($ids)) return 0;
        global $wpdb;
        $table = $wpdb->prefix . 'bps_redirects';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $n = (int) $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')', array_merge([$table], $ids)));
        self::bust_rule_counts();
        return $n;
    }

    /**
     * Bulk activate/deactivate by id list. Sets the `active` column directly - does NOT
     * clear schedule fields, so a row with `activate_at = future` stays gated by schedule
     * even when active=1. Combined gating happens in effective_active_sql().
     * @param int $active
     * @param list<int> $ids
     */
    public static function bulk_set_active(array $ids, $active): int {
        $ids = array_values(array_filter(array_map('intval', $ids), function ($n) { return $n > 0; }));
        if (empty($ids)) return 0;
        $active = ((int) $active) ? 1 : 0;
        global $wpdb;
        $table = $wpdb->prefix . 'bps_redirects';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $n = (int) $wpdb->query($wpdb->prepare('UPDATE %i SET active=%d WHERE id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')', array_merge([$table, $active], $ids)));
        self::bust_rule_counts();
        return $n;
    }

    /**
     * Renders the current redirect set as a CSV string for the export-CSV button. Columns
     * mirror the import format so an exported file can be re-imported without translation.
     * Header row is included.
     * @return (bool|string)
     */
    public static function to_csv() {
        global $wpdb;
        $table = $wpdb->prefix . 'bps_redirects';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results($wpdb->prepare('SELECT source, target, match_type, ignore_case, active, activate_at, deactivate_at, code, hits, last_hit, created_at FROM %i ORDER BY id ASC', $table));
        // We use php://temp (in-memory stream that spills to disk past 2 MB) to build the
        // CSV body via fputcsv() - that's the only sane way to get correct RFC 4180 quoting
        // without reimplementing it. WP_Filesystem doesn't model PHP stream wrappers, so
        // the AlternativeFunctions sniff is a false positive here. There's no actual
        // filesystem write - this stream is never visible outside the request.
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        $out = fopen('php://temp', 'r+');
        // Separator/enclosure/escape passed explicitly: PHP 8.4 deprecates relying on the
        // default $escape. "\\" keeps the exact pre-8.4 output (and matches the importer).
        fputcsv($out, ['source', 'target', 'match_type', 'ignore_case', 'active', 'activate_at', 'deactivate_at', 'code', 'hits', 'last_hit', 'created_at'], ',', '"', '\\');
        if ($rows) {
            foreach ($rows as $r) {
                fputcsv($out, [
                    (string) $r->source,
                    (string) $r->target,
                    (string) ($r->match_type ?: 'exact'),
                    (int) $r->ignore_case,
                    (int) $r->active,
                    (string) ($r->activate_at ?? ''),
                    (string) ($r->deactivate_at ?? ''),
                    (int) $r->code,
                    (int) $r->hits,
                    (string) ($r->last_hit ?? ''),
                    (string) ($r->created_at ?? ''),
                ], ',', '"', '\\');
            }
        }
        rewind($out);
        $csv = stream_get_contents($out);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose($out);
        return $csv;
    }

    /**
     * Suggests a likely redirect target for a 404 URL by matching the last path segment
     * against published-post slugs (using similar_text scoring). Returns '' when no
     * confident match exists - caller falls back to manual entry.
     *
     * Cheap: one indexed slug query over published posts/pages, ranked in PHP. The
     * Redirects page calls this once per visible 404 row (≤10 by default), all covered
     * by a single result set.
     * @param mixed $url
     * @return string
     */
    public static function suggest_target($url) {
        $r = self::suggest_target_with_score($url);
        return $r ? $r['target'] : '';
    }

    /**
     * Same matching logic as suggest_target() but returns the similarity score alongside
     * the path so the bulk-review modal can sort by confidence and pre-uncheck low-confidence
     * matches. Returns null when no match clears the 60% floor.
     *
     * @return array{target:string,score:float}|null
     * @param mixed $url
     */
    public static function suggest_target_with_score($url) {
        $url = (string) $url;
        if ($url === '') return null;
        // Last non-empty path segment is usually the slug the user mistyped or that was renamed.
        $path = trim(wp_parse_url($url, PHP_URL_PATH) ?: '', '/');
        if ($path === '') return null;
        $segments = array_values(array_filter(explode('/', $path), static fn($s) => $s !== ''));
        if (empty($segments)) return null;
        $needle = end($segments);
        $needle_norm = strtolower(str_replace(['-', '_', '+'], ' ', $needle));
        if (mb_strlen($needle_norm) < 3) return null;

        global $wpdb;
        // Search across every public post type (was: post + page only, which silently
        // missed WooCommerce products and every CPT). Attachment is excluded - redirecting
        // to an image/file is rarely what the user wants.
        $public_types = get_post_types(['public' => true], 'names');
        unset($public_types['attachment']);
        if (empty($public_types)) return null;
        $public_types = array_values($public_types);

        // Tier 1: slug LIKE %needle%. Pool is 50 (was 25) - gives the title-fallback below
        // a richer match space when the slug match is mediocre.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $candidates = $wpdb->get_results($wpdb->prepare(
            "SELECT ID, post_name, post_title FROM {$wpdb->posts}
             WHERE post_status='publish' AND post_type IN (" . implode(',', array_fill(0, count($public_types), '%s')) . ')
               AND post_name LIKE %s LIMIT 50',
            array_merge($public_types, ['%' . $wpdb->esc_like($needle) . '%'])
        ));

        // Tier 2: title LIKE - covers the common "post got renamed, new slug is totally
        // different" case where slug similarity alone returns nothing.
        if (empty($candidates)) {
            $title_needle = trim(str_replace(['-', '_', '+'], ' ', $needle));
            if ($title_needle !== '') {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $candidates = $wpdb->get_results($wpdb->prepare(
                    "SELECT ID, post_name, post_title FROM {$wpdb->posts}
                     WHERE post_status='publish' AND post_type IN (" . implode(',', array_fill(0, count($public_types), '%s')) . ')
                       AND post_title LIKE %s LIMIT 50',
                    array_merge($public_types, ['%' . $wpdb->esc_like($title_needle) . '%'])
                ));
            }
        }
        if (!$candidates) return null;

        $best = null; $best_score = 0;
        foreach ($candidates as $c) {
            $slug_norm  = strtolower(str_replace(['-', '_', '+'], ' ', (string) $c->post_name));
            $title_norm = strtolower((string) $c->post_title);
            similar_text($needle_norm, $slug_norm, $pct_slug);
            similar_text($needle_norm, $title_norm, $pct_title);
            // Take the better of slug-vs-needle and title-vs-needle. Title matches earn a
            // small confidence penalty because slug equality is a stronger signal of
            // "this is the same conceptual page" than title equality.
            $pct = max((float) $pct_slug, (float) $pct_title - 5);
            if ($pct > $best_score) {
                $best_score = $pct;
                $best = $c;
            }
        }
        // 60% is the display threshold (suggestions below this would be more confusing
        // than helpful). The review modal pre-unchecks anything below 75% - between 60-75
        // is "shown but you have to opt in", above 75% is "default-checked".
        if (!$best || $best_score < 60) return null;
        $perma = get_permalink($best->ID);
        if (!$perma) return null;
        return [
            'target' => wp_make_link_relative($perma),
            'score'  => (float) $best_score,
        ];
    }

    /**
     * Best-effort URL categorisation for the redirects/404 UI. Pure pattern-matching on
     * the path - no DB lookups, no rewrite-rule resolution - because:
     *   - 404 URLs by definition no longer resolve, so url_to_postid() returns 0 anyway.
     *   - Surfacing "Category" / "Tag" / "Product" / "Post or page" / "Bot scan" gives
     *     the user enough context to decide whether to redirect, dismiss, or ignore the
     *     entry without having to mentally parse every URL.
     *
     * Returned 'type' is a stable machine key (used as a CSS modifier); 'label' is the
     * translatable display string.
     *
     * @return array{type:string,label:string}
     * @param mixed $url
     */
    public static function categorize_url($url): array {
        $url  = (string) $url;
        $path = wp_parse_url($url, PHP_URL_PATH);
        $path = is_string($path) ? $path : '';
        // Homepage / root.
        if ($path === '' || $path === '/') {
            return ['type' => 'home', 'label' => __('Home', 'binaryph-ai-seo')];
        }
        // Bot-scan / attack-probe pattern (filter is on by default; we still classify so
        // pre-filter rows in the existing log show the correct badge).
        if (self::is_noise_url($url)) {
            return ['type' => 'bot-scan', 'label' => __('Bot scan', 'binaryph-ai-seo')];
        }
        // Static asset / file extension. We check both the path and a possible query string
        // because some scanners append querystrings after .php / .zip etc.
        if (preg_match('#\.(jpe?g|png|gif|webp|avif|svg|bmp|ico|pdf|zip|rar|gz|mp3|mp4|mov|css|js|xml|txt|doc|docx|xls|xlsx)(?:$|/)#i', $path)) {
            return ['type' => 'asset', 'label' => __('File', 'binaryph-ai-seo')];
        }
        // Feed.
        if (preg_match('#/feed/?$#i', $path)) {
            return ['type' => 'feed', 'label' => __('Feed', 'binaryph-ai-seo')];
        }
        // Built-in archives.
        if (preg_match('#^/category/#i', $path))  return ['type' => 'category', 'label' => __('Category', 'binaryph-ai-seo')];
        if (preg_match('#^/tag/#i', $path))       return ['type' => 'tag',      'label' => __('Tag',      'binaryph-ai-seo')];
        if (preg_match('#^/author/#i', $path))    return ['type' => 'author',   'label' => __('Author',   'binaryph-ai-seo')];
        // Date archive: /YYYY/[MM]/[DD]/
        if (preg_match('#^/\d{4}(/\d{2})?(/\d{2})?/?$#', $path)) {
            return ['type' => 'archive', 'label' => __('Date archive', 'binaryph-ai-seo')];
        }
        // Custom taxonomy or CPT inferred from the first path segment matching a registered
        // public taxonomy/CPT rewrite slug. Cached in-memory per request so a 1000-row
        // review pass doesn't re-resolve get_taxonomies() for every URL.
        $first = '';
        $segments = explode('/', trim($path, '/'));
        if (!empty($segments)) $first = strtolower((string) $segments[0]);
        if ($first !== '') {
            static $tax_map = null, $cpt_map = null;
            if ($tax_map === null) {
                $tax_map = [];
                foreach (get_taxonomies(['public' => true], 'objects') as $tax) {
                    if (in_array($tax->name, ['category', 'post_tag'], true)) continue;
                    $slug = (is_array($tax->rewrite) && !empty($tax->rewrite['slug'])) ? $tax->rewrite['slug'] : $tax->name;
                    $tax_map[strtolower($slug)] = $tax;
                }
            }
            if ($cpt_map === null) {
                $cpt_map = [];
                foreach (get_post_types(['public' => true, '_builtin' => false], 'objects') as $cpt) {
                    $slug = (is_array($cpt->rewrite) && !empty($cpt->rewrite['slug'])) ? $cpt->rewrite['slug'] : $cpt->name;
                    $cpt_map[strtolower($slug)] = $cpt;
                }
            }
            if (isset($tax_map[$first])) {
                return ['type' => 'tax', 'label' => $tax_map[$first]->labels->singular_name ?: $tax_map[$first]->name];
            }
            if (isset($cpt_map[$first])) {
                return ['type' => 'cpt', 'label' => $cpt_map[$first]->labels->singular_name ?: $cpt_map[$first]->name];
            }
        }
        // Cannot reliably distinguish post vs page from URL alone in standard WP permalinks,
        // so we group them. Better to be honest than guess.
        return ['type' => 'post-or-page', 'label' => __('Post or page', 'binaryph-ai-seo')];
    }

    /**
     * Compares two URL paths for equality after normalization (case-insensitive,
     * leading/trailing slash forced). Detects when a suggested redirect target is the
     * same page as the source (would create a self-loop). Public so apply_selected_redirects
     * can defensively re-validate frontend-submitted pairs.
     * @param string $a
     * @param string $b
     * @return bool
     */
    public static function same_path($a, $b) {
        $norm = function ($p) {
            $path = wp_parse_url((string) $p, PHP_URL_PATH);
            if (!is_string($path) || $path === '') return '';
            $path = trim($path, '/');
            return $path === '' ? '/' : '/' . $path . '/';
        };
        $a_n = $norm($a);
        $b_n = $norm($b);
        if ($a_n === '' || $b_n === '') return false;
        return strcasecmp($a_n, $b_n) === 0;
    }

    /**
     * Shared input sanitizer for redirect sources and targets - every write boundary
     * (admin form, REST inline edit, review modal, CSV import) funnels through here.
     *
     * sanitize_text_field() was used before and silently destroyed percent-encoded
     * paths (it strips every `%XX` octet), so /caf%C3%A9/ was saved as /caf/. This keeps
     * `%XX` intact, strips control characters (header-injection / invisible junk) and,
     * for non-regex values, HTML tags. Absolute http(s) URLs go through esc_url_raw().
     * Regex sources keep every character (`(?<name>…)`, `<`, `>`) - only control chars
     * are stripped and the value trimmed.
     *
     * Expects already-unslashed input (callers wp_unslash() superglobals themselves;
     * unslashing again here would eat regex backslashes like `\d`).
     *
     * @param mixed  $value      Raw source/target value.
     * @param string $match_type The rule's match type; 'regex' preserves regex syntax.
     * @return string
     */
    public static function sanitize_path_or_url($value, $match_type = 'exact'): string {
        if (!is_scalar($value)) return '';
        $v = preg_replace('/[\x00-\x1F\x7F]/', '', (string) $value);
        if (!is_string($v)) return '';
        if ($match_type === 'regex') return trim($v);
        $v = trim(wp_strip_all_tags($v));
        if ($v === '') return '';
        if (preg_match('#^https?://#i', $v)) return (string) esc_url_raw($v, ['http', 'https']);
        return $v;
    }

    /**
     * Removes a 404 log row by id.
     * @param int $id
     * @return mixed
     */
    public static function delete_404($id) {
        global $wpdb;
        $table = $wpdb->prefix . 'bps_404s';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $result = $wpdb->delete($table, ['id' => (int) $id]);
        if ($result) delete_transient('bps_404_summary');
        return $result;
    }

    /**
     * Truncates the entire 404 log. Used by the "Clear all" bulk button.
     */
    public static function clear_404s(): int {
        global $wpdb;
        $table = $wpdb->prefix . 'bps_404s';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $count = (int) $wpdb->query($wpdb->prepare('DELETE FROM %i', $table));
        delete_transient('bps_404_summary');
        if (class_exists('BPS_Score')) BPS_Score::bust_cache();
        return $count;
    }

    /**
     * Cron-driven prune: deletes 404 log rows older than N days (default 90, filterable
     * via `bps_404_prune_days`). Bounded at LIMIT 5000 per call so a years-old log on a
     * site that just installed this plugin can't lock the table for minutes - the next
     * cron run picks up where this one stopped.
     *
     * Why 90 days: the score component already only counts last-30-day rows, so anything
     * older has zero impact on the dashboard and is just storage bloat.
     *
     * @return int Rows deleted this call.
     */
    public static function prune_old_404s(): int {
        $days = (int) apply_filters('bps_404_prune_days', 90);
        if ($days < 1) return 0;
        $batch = (int) apply_filters('bps_404_prune_batch', 5000);
        if ($batch < 1) return 0;
        global $wpdb;
        $table = $wpdb->prefix . 'bps_404s';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $deleted = (int) $wpdb->query($wpdb->prepare(
            'DELETE FROM %i WHERE last_hit < DATE_SUB(NOW(), INTERVAL %d DAY) LIMIT %d',
            $table,
            $days,
            $batch
        ));
        if ($deleted > 0) delete_transient('bps_404_summary');
        return $deleted;
    }

    /**
     * @param string $source
     * @param string $target
     * @return bool|int
     */
    public static function add_auto($source, $target) {
        return self::add($source, $target, 301);
    }

    /**
     * @param int $id
     * @return mixed
     */
    public static function delete($id) {
        global $wpdb;
        $table = $wpdb->prefix . 'bps_redirects';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $r = $wpdb->delete($table, ['id' => (int) $id]);
        self::bust_rule_counts();
        return $r;
    }

    /**
     * @param int $limit
     * @return mixed
     */
    public static function all($limit = 200) {
        global $wpdb;
        $table = $wpdb->prefix . 'bps_redirects';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY id DESC LIMIT %d', $table, $limit));
    }

    /**
     * @param int $limit
     * @return mixed
     */
    public static function recent_404s($limit = 200) {
        global $wpdb;
        $table = $wpdb->prefix . 'bps_404s';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY last_hit DESC LIMIT %d', $table, $limit));
    }

    /**
     * Computes redirect suggestions for the unresolved 404 log (capped at 1000 by
     * default, hard ceiling 2000, filterable via `bps_redirect_preview_cap`) and
     * returns them sorted by confidence desc. Used by the "Review redirects" modal.
     *
     * Returns a structured object so the modal can show coverage info - e.g. "scanned
     * the top 1000 of 1300 unresolved; re-run after applying to scan the rest". This
     * matters on big logs where one session can't cover everything.
     *
     * Excludes from the suggestion list:
     *  - 404 URLs that already have a redirect (NOT EXISTS join on bps_redirects.source).
     *  - URLs where suggest_target_with_score returns null (no candidate ≥60%).
     *  - Self-redirect candidates (source path == target path after normalization).
     *
     * Why the cap: each scanned row triggers up to two SQL queries + similar_text loops
     * over a ≤50-row pool. 1000 rows is ~5-15s of work on shared hosting under the 30s
     * PHP default. Going higher risks timeouts. The user can iterate (apply, re-run) for
     * huge logs - the modal explicitly tells them when not everything was scanned.
     *
     * @return array{suggestions:array<int,array{id:int,url:string,target:string,similarity:int,hits:int,type:string,type_label:string}>,scanned:int,total_unresolved:int,cap:int}
     */
    public static function preview_suggestions(): array {
        $cap = (int) apply_filters('bps_redirect_preview_cap', 1000);
        $cap = max(1, min(2000, $cap));
        // Give shared hosts headroom - default php.ini is often 30s and a 1000-URL pass
        // can occasionally clip that on slow databases. Bumping to 120s keeps the scan
        // honest without exposing the user to runaway requests (REST timeout still applies).
        @set_time_limit(120); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged

        global $wpdb;
        $table = $wpdb->prefix . 'bps_404s';
        $redirects = $wpdb->prefix . 'bps_redirects';

        // Total unresolved count - how many 404s in the log without a matching redirect.
        // Used by the modal footer to communicate when not everything was scanned.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $total_unresolved = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM %i l
             WHERE NOT EXISTS (SELECT 1 FROM %i r WHERE r.source = l.url)',
            $table,
            $redirects
        ));

        if ($total_unresolved === 0) {
            return ['suggestions' => [], 'scanned' => 0, 'total_unresolved' => 0, 'cap' => $cap];
        }

        // Pull only 404s that AREN'T already redirected.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT id, url, hits FROM %i l
             WHERE NOT EXISTS (SELECT 1 FROM %i r WHERE r.source = l.url)
             ORDER BY hits DESC, last_hit DESC LIMIT %d',
            $table,
            $redirects,
            $cap
        ));

        $scanned = is_array($rows) ? count($rows) : 0;
        if ($scanned === 0) {
            return ['suggestions' => [], 'scanned' => 0, 'total_unresolved' => $total_unresolved, 'cap' => $cap];
        }

        $out = [];
        foreach ($rows as $r) {
            $url = (string) $r->url;
            if ($url === '') continue;
            $sug = self::suggest_target_with_score($url);
            if (!$sug) continue;
            // Self-redirect guard: skip when the suggested target normalizes to the same
            // path as the source (e.g. an existing post that's appearing as 404 due to
            // a permalink-flush bug - we'd be told to redirect /foo/ → /foo/).
            if (self::same_path($url, $sug['target'])) continue;
            $cat = self::categorize_url($url);
            $out[] = [
                'id'         => (int) $r->id,
                'url'        => $url,
                'target'     => $sug['target'],
                'similarity' => (int) round($sug['score']),
                'hits'       => (int) $r->hits,
                'type'       => $cat['type'],
                'type_label' => $cat['label'],
            ];
        }
        // Sort by similarity DESC so high-confidence matches lead the list. Tied scores
        // fall back to hits DESC (more impactful 404s first).
        usort($out, function ($a, $b) {
            if ($a['similarity'] !== $b['similarity']) return $b['similarity'] - $a['similarity'];
            return $b['hits'] - $a['hits'];
        });
        return [
            'suggestions'      => $out,
            'scanned'          => $scanned,
            'total_unresolved' => $total_unresolved,
            'cap'              => $cap,
        ];
    }

    /**
     * Creates redirects for the items the user explicitly checked in the review modal.
     *
     * Each item is server-side validated (defensive, even though the JS sends only
     * checked rows): non-empty source + target, no self-redirect, allowed code. The
     * existing add() call handles UNIQUE-source dedupe, atomic insert checking, and
     * matching-404-row deletion - so this method is just the multi-call wrapper with
     * tally counts for the UI.
     *
     * @param array<int, array{source:string,target:string}> $items
     * @return array{created:int,skipped:int,errors:int,code:int}
     * @param int $code
     */
    public static function apply_selected_redirects(array $items, $code = 301): array {
        $code = (int) $code;
        if (!in_array($code, self::ALLOWED_CODES, true)) $code = 301;

        $created = 0; $skipped = 0; $errors = 0;
        foreach ($items as $item) {
            if (!is_array($item)) { $errors++; continue; }
            $source = isset($item['source']) ? self::sanitize_path_or_url($item['source']) : '';
            $target = isset($item['target']) ? self::sanitize_path_or_url($item['target']) : '';
            if ($source === '' || $target === '') { $errors++; continue; }
            // Re-check self-redirect server-side - JS preview already filters these,
            // but a hand-crafted POST could submit them.
            if (self::same_path($source, $target)) { $skipped++; continue; }
            $result = self::add($source, $target, $code);
            if ($result) $created++; else $skipped++;
        }
        if ($created > 0) {
            delete_transient('bps_404_summary');
            if (class_exists('BPS_Score')) BPS_Score::bust_cache();
        }
        return ['created' => $created, 'skipped' => $skipped, 'errors' => $errors, 'code' => $code];
    }

    /**
     * Sweep the 404 log for entries matching the noise-pattern filter and delete them in
     * one DELETE. Useful after enabling the noise filter retroactively (existing rows
     * were ingested before the filter and stick around penalising the score).
     *
     * @return array{deleted:int,scanned:int}
     */
    public static function clean_noise(): array {
        global $wpdb;
        $table = $wpdb->prefix . 'bps_404s';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results($wpdb->prepare('SELECT id, url FROM %i LIMIT 5000', $table));
        $delete_ids = [];
        foreach ($rows as $r) {
            if (self::is_noise_url((string) $r->url)) $delete_ids[] = (int) $r->id;
        }
        if (empty($delete_ids)) {
            return ['deleted' => 0, 'scanned' => count($rows)];
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE id IN (' . implode(',', array_fill(0, count($delete_ids), '%d')) . ')', array_merge([$table], $delete_ids)));
        delete_transient('bps_404_summary');
        if (class_exists('BPS_Score')) BPS_Score::bust_cache();
        return ['deleted' => count($delete_ids), 'scanned' => count($rows)];
    }

    /**
     * Returns counts the redirects page uses to label its bulk buttons before they run.
     * Cheap aggregate query - single COUNT(*) per category.
     *
     * @return array{total:int,noise:int}
     */
    public static function bulk_404_summary(): array {
        // Cached because computing this on every redirects-page load would otherwise run
        // up to 14 regex patterns × 5000 stored URLs = ~70k regex ops on a hot path.
        // Busted explicitly by auto_fix_step() and clean_noise() so the page reflects
        // bulk operations immediately on reload; otherwise expires after 5 min.
        $cache_key = 'bps_404_summary';
        $cached = get_transient($cache_key);
        if (is_array($cached) && isset($cached['total'], $cached['noise'])) return $cached;

        global $wpdb;
        $table = $wpdb->prefix . 'bps_404s';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $total = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table));
        if ($total === 0) {
            $result = ['total' => 0, 'noise' => 0];
            set_transient($cache_key, $result, 5 * MINUTE_IN_SECONDS);
            return $result;
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_col($wpdb->prepare('SELECT url FROM %i LIMIT 5000', $table));
        $noise = 0;
        foreach ($rows as $url) {
            if (self::is_noise_url((string) $url)) $noise++;
        }
        $result = ['total' => $total, 'noise' => $noise];
        set_transient($cache_key, $result, 5 * MINUTE_IN_SECONDS);
        return $result;
    }
}
