<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_REST {
    const NS = 'bps/v1';

    public static function init() {
        add_action('rest_api_init', [__CLASS__, 'routes']);
    }

    public static function permission() {
        return BPS_Capabilities::user_can();
    }

    public static function routes() {
        register_rest_route(self::NS, '/content', [
            'methods' => 'GET',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => [__CLASS__, 'list_content'],
        ]);

        register_rest_route(self::NS, '/posts/(?P<id>\d+)/regenerate', [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => [__CLASS__, 'regenerate'],
            'args' => ['field' => ['type' => 'string', 'required' => true]],
        ]);

        register_rest_route(self::NS, '/posts/(?P<id>\d+)/save', [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => [__CLASS__, 'save_field'],
        ]);

        register_rest_route(self::NS, '/posts/bulk-apply', [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => [__CLASS__, 'bulk_apply'],
        ]);

        register_rest_route(self::NS, '/optimize/preview', [
            'methods' => 'GET',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => fn() => rest_ensure_response(BPS_Optimizer::preview()),
        ]);
        register_rest_route(self::NS, '/optimize/start',  ['methods' => 'POST', 'permission_callback' => [__CLASS__, 'permission'], 'callback' => function ($req) {
            $mode = sanitize_key((string) $req->get_param('mode'));
            $limit_raw = $req->get_param('items_limit');
            $limit = is_numeric($limit_raw) ? max(1, min(2000, (int) $limit_raw)) : null;
            // Optional per-feature mode map. When present it wins over the legacy `mode` param.
            $features_raw = $req->get_param('features');
            $features = null;
            if (is_array($features_raw)) {
                $valid = ['heuristic', 'ai', 'off'];
                $features = [];
                foreach (BPS_Optimizer::FEATURES as $f) {
                    $v = isset($features_raw[$f]) ? sanitize_key((string) $features_raw[$f]) : 'heuristic';
                    $features[$f] = in_array($v, $valid, true) ? $v : 'heuristic';
                }
            }
            return rest_ensure_response(BPS_Optimizer::start('all', $mode ?: null, $limit, $features));
        },]);
        register_rest_route(self::NS, '/optimize/step',   ['methods' => 'POST', 'permission_callback' => [__CLASS__, 'permission'], 'callback' => function ($req) {
            $count = (int) $req->get_param('count') ?: 1;
            return rest_ensure_response(BPS_Optimizer::step($count));
        },]);
        register_rest_route(self::NS, '/optimize/cleanup', ['methods' => 'POST', 'permission_callback' => [__CLASS__, 'permission'], 'callback' => fn() => rest_ensure_response(BPS_Optimizer::cleanup())]);
        register_rest_route(self::NS, '/optimize/pause',  ['methods' => 'POST', 'permission_callback' => [__CLASS__, 'permission'], 'callback' => fn() => rest_ensure_response(BPS_Optimizer::pause())]);
        register_rest_route(self::NS, '/optimize/resume', ['methods' => 'POST', 'permission_callback' => [__CLASS__, 'permission'], 'callback' => fn() => rest_ensure_response(BPS_Optimizer::resume())]);
        register_rest_route(self::NS, '/optimize/cancel', ['methods' => 'POST', 'permission_callback' => [__CLASS__, 'permission'], 'callback' => fn() => rest_ensure_response(BPS_Optimizer::cancel())]);
        register_rest_route(self::NS, '/optimize/status', ['methods' => 'GET',  'permission_callback' => [__CLASS__, 'permission'], 'callback' => fn() => rest_ensure_response(BPS_Optimizer::status())]);
        register_rest_route(self::NS, '/optimize/retry',  ['methods' => 'POST', 'permission_callback' => [__CLASS__, 'permission'], 'callback' => function ($req) {
            // get_json_params() is null for a missing/non-JSON body — passing that on
            // TypeErrors in array_merge(). Reject anything that isn't an item object.
            $item = $req->get_json_params();
            if (!is_array($item) || empty($item)) {
                return new WP_Error('bad_request', __('Retry expects a JSON queue item.', 'binaryph-ai-seo'), ['status' => 400]);
            }
            return rest_ensure_response(BPS_Optimizer::retry($item));
        },]);
        register_rest_route(self::NS, '/optimize/autolink', ['methods' => 'POST', 'permission_callback' => [__CLASS__, 'permission'], 'callback' => function ($req) {
            // Toggle the orphan auto-link feature from the dashboard. Saves the same options
            // exposed on Settings → Schema (kept as the canonical store) so flipping here
            // immediately affects every code path that reads them — inline optimizer,
            // cron worker, and the front-end `the_content` filter.
            $enabled = (bool) $req->get_param('enabled') ? '1' : '0';
            $count_raw = $req->get_param('count');
            $previous = get_option('bps_orphan_autolink_enabled', '0');
            update_option('bps_orphan_autolink_enabled', $enabled);
            if ($count_raw !== null) {
                $count = ((int) $count_raw === 3) ? 3 : 1;
                update_option('bps_orphan_autolink_count', $count);
            }
            // Toggling on/off changes whether `_bps_autolink_targets` count as inbound links
            // in the orphan detector — bust the cache so the dashboard count updates without
            // waiting on the 1-hour transient.
            if ($previous !== $enabled && class_exists('BPS_Orphan_Detector')) {
                BPS_Orphan_Detector::invalidate();
            }
            return rest_ensure_response([
                'enabled' => $enabled === '1',
                'count'   => (int) get_option('bps_orphan_autolink_count', 1),
            ]);
        },]);
        register_rest_route(self::NS, '/optimize/schedule', ['methods' => 'POST', 'permission_callback' => [__CLASS__, 'permission'], 'callback' => function ($req) {
            // New shape: features map. Old shape (mode + items_per_day) still accepted for
            // backward compat with any external callers.
            // Only update the saved cap when the request explicitly carries items_per_day.
            // The dashboard AI quick-toggle calls this endpoint with just `{features}`, so
            // `(int) null ?: 10` was silently overwriting users' customised cap (e.g. 50)
            // back to 10 every time they flipped the switch.
            $items_per_day_raw = $req->get_param('items_per_day');
            if (is_numeric($items_per_day_raw)) {
                $items_per_day = max(1, min(200, (int) $items_per_day_raw));
                update_option('bps_max_api_calls_per_run', $items_per_day);
            } else {
                $items_per_day = (int) get_option('bps_max_api_calls_per_run', 10);
            }

            $features_raw = $req->get_param('features');
            $features = null;
            if (is_array($features_raw)) {
                $valid = ['heuristic', 'ai', 'off'];
                $features = [];
                foreach (BPS_Optimizer::FEATURES as $f) {
                    $v = isset($features_raw[$f]) ? sanitize_key((string) $features_raw[$f]) : 'heuristic';
                    $features[$f] = in_array($v, $valid, true) ? $v : 'heuristic';
                }
            } else {
                // Legacy: blanket mode applied to all features.
                $mode = sanitize_key((string) $req->get_param('mode'));
                $mode = in_array($mode, ['heuristic', 'ai'], true) ? $mode : 'heuristic';
                $features = array_fill_keys(BPS_Optimizer::FEATURES, $mode);
            }

            $result = BPS_Optimizer::schedule_features($features);
            if (!empty($result['error']) && $result['error'] === 'no_provider') {
                return new WP_Error('no_provider', $result['message'], ['status' => 400]);
            }
            return rest_ensure_response(array_merge($result, ['items_per_day' => $items_per_day]));
        },]);

        register_rest_route(self::NS, '/score', [
            'methods' => 'GET',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => fn() => rest_ensure_response([
                'score' => BPS_Score::compute(),
                'components' => BPS_Score::components(),
                'totals' => BPS_Score::content_totals(),
            ]),
        ]);

        register_rest_route(self::NS, '/test-provider', [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => [__CLASS__, 'test_provider'],
        ]);

        register_rest_route(self::NS, '/providers/(?P<platform>[a-z_]+)/models', [
            'methods' => 'GET',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => [__CLASS__, 'provider_models'],
        ]);

        register_rest_route(self::NS, '/providers/mistral/agents', [
            'methods' => 'GET',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => [__CLASS__, 'mistral_agents'],
        ]);

        register_rest_route(self::NS, '/search/test', [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => [__CLASS__, 'test_search_engine'],
        ]);

        register_rest_route(self::NS, '/quick-setup', [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => function ($req) {
                $force_reset = (bool) $req->get_param('reset');
                BPS_Presets::apply_quick_setup($force_reset);
                $third = BPS_Adapter_Factory::detected_third_party();
                // Fixable-item estimate from the cheap cached totals — the old
                // count(BPS_Optimizer::preview()) built the full queue including a
                // 5000-post orphan scan, which timed out on large sites and made the
                // wizard report "Setup failed" even though setup had succeeded.
                $totals = BPS_Score::content_totals();
                $preview = max(0, ($totals['posts'] ?? 0) - ($totals['with_kw'] ?? 0))
                    + max(0, ($totals['posts'] ?? 0) - ($totals['with_desc'] ?? 0))
                    + max(0, ($totals['posts'] ?? 0) - ($totals['with_title'] ?? 0))
                    + max(0, ($totals['imgs'] ?? 0) - ($totals['imgs_with_alt'] ?? 0));
                return rest_ensure_response([
                    'ok' => true,
                    'reset' => $force_reset,
                    'detected_third_party' => $third,
                    'preview' => $preview,
                    'has_provider' => bps_has_any_provider_configured(),
                    'settings_url' => admin_url('admin.php?page=binaryph-seo-settings&tab=ai-search'),
                ]);
            },
        ]);

        register_rest_route(self::NS, '/preset', [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => function ($req) {
                $id = sanitize_key($req->get_param('id'));
                $ok = BPS_Presets::apply_preset($id);
                if (!$ok) return new WP_Error('bad_preset', __('Unknown preset.', 'binaryph-ai-seo'), ['status' => 400]);
                return rest_ensure_response(['ok' => true, 'preset' => $id]);
            },
        ]);

        register_rest_route(self::NS, '/audit', [
            'methods' => 'GET',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => function ($req) {
                $page = max(1, (int) $req->get_param('page'));
                $per_page = min(100, max(5, (int) $req->get_param('per_page') ?: 20));
                $field = sanitize_key($req->get_param('field') ?: '');
                // Sources carry a ':dryrun' suffix (e.g. 'cron:dryrun') — sanitize_key
                // would eat the colon, so use a matching custom whitelist instead.
                $source = preg_replace('/[^a-z0-9:_\-]/', '', strtolower((string) $req->get_param('source')));
                $search = sanitize_text_field((string) $req->get_param('search'));

                $total = BPS_Audit_Logger::count($field, $source, $search);
                $rows = BPS_Audit_Logger::recent($per_page, ($page - 1) * $per_page, $field, $source, $search);

                // Prime the post cache once for the page — the old page did an uncached
                // get_the_title() per row (100 queries per render).
                $ids = array_values(array_unique(array_filter(array_map(function ($r) {
                    return (int) $r->post_id;
                }, $rows))));
                if ($ids && function_exists('_prime_post_caches')) {
                    _prime_post_caches($ids, false, false);
                }

                $items = [];
                foreach ($rows as $r) {
                    $src = (string) $r->source;
                    $dryrun = substr($src, -7) === ':dryrun';
                    if ($dryrun) $src = substr($src, 0, -7);
                    $title = $r->post_id ? get_the_title($r->post_id) : '';
                    $edit = $r->post_id ? get_edit_post_link((int) $r->post_id, 'raw') : '';
                    $items[] = [
                        'id'          => (int) $r->id,
                        'when'        => (string) $r->created_at,
                        'when_rel'    => human_time_diff(strtotime($r->created_at), (int) current_time('timestamp')),
                        'post_id'     => (int) $r->post_id,
                        'title'       => $title !== '' ? $title : ('#' . (int) $r->post_id),
                        'edit_link'   => (string) $edit,
                        'field'       => (string) $r->field,
                        // Excerpts only — old/new are LONGTEXT and a page of raw values
                        // could be megabytes.
                        'old_excerpt' => wp_trim_words((string) $r->old_value, 12),
                        'new_excerpt' => wp_trim_words((string) $r->new_value, 12),
                        'source'      => $src,
                        'dryrun'      => $dryrun,
                    ];
                }
                return rest_ensure_response([
                    'items' => $items,
                    'total' => $total,
                    'pages' => (int) ceil($total / $per_page),
                    'page'  => $page,
                ]);
            },
        ]);

        register_rest_route(self::NS, '/audit/clear', [
            'methods' => 'POST',
            // Destructive, site-wide: raw manage_options like migrate/find-replace.
            'permission_callback' => [__CLASS__, 'permission_admin'],
            'callback' => function ($req) {
                $days = (int) $req->get_param('days');
                if (!in_array($days, [0, 30, 90], true)) {
                    return new WP_Error('bad_days', __('days must be 0, 30, or 90.', 'binaryph-ai-seo'), ['status' => 400]);
                }
                $deleted = BPS_Audit_Logger::clear_older_than($days);
                return rest_ensure_response([
                    'ok'        => true,
                    'deleted'   => $deleted,
                    'remaining' => BPS_Audit_Logger::count(),
                ]);
            },
        ]);

        register_rest_route(self::NS, '/dismiss-help', [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => function ($req) {
                $page = sanitize_key($req->get_param('page'));
                if ($page) update_user_meta(get_current_user_id(), 'bps_dismissed_help_' . $page, 1);
                return rest_ensure_response(['ok' => true]);
            },
        ]);

        register_rest_route(self::NS, '/migrate/scan', [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'permission_admin'],
            'callback' => function ($req) {
                $source = sanitize_key($req->get_param('source'));
                if (!in_array($source, BPS_Migrator::SOURCES, true)) return new WP_Error('bad_source', __('Unknown source.', 'binaryph-ai-seo'), ['status' => 400]);
                return rest_ensure_response(BPS_Migrator::scan($source));
            },
        ]);

        register_rest_route(self::NS, '/migrate/run', [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'permission_admin'],
            'callback' => function ($req) {
                $source = sanitize_key($req->get_param('source'));
                if (!in_array($source, BPS_Migrator::SOURCES, true)) return new WP_Error('bad_source', __('Unknown source.', 'binaryph-ai-seo'), ['status' => 400]);
                $dry_run = (bool) $req->get_param('dry_run');
                // Migration of large datasets can exceed default 30s. Hosts that disable this silently no-op.
                @set_time_limit(300); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
                return rest_ensure_response(BPS_Migrator::run($source, $dry_run));
            },
        ]);

        register_rest_route(self::NS, '/migrate/cancel', [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'permission_admin'],
            'callback' => function () {
                BPS_Migrator::request_cancel();
                return rest_ensure_response(['ok' => true]);
            },
        ]);

        // ---- AI helper endpoints ----
        // Resolves request mode (per-request > saved global > heuristic) and short-circuits to
        // heuristic when AI was requested but no provider is configured, so callers never get
        // a hard failure they can't recover from.
        $resolve_mode = function ($req) {
            $m = sanitize_key((string) $req->get_param('mode'));
            if (!in_array($m, ['heuristic', 'ai'], true)) {
                $m = get_option('bps_optimizer_ai_mode', 'heuristic');
            }
            if ($m === 'ai' && !BPS_AI_Helpers::has_provider()) $m = 'heuristic';
            return $m;
        };
        $access_guard = function ($id) {
            if (!current_user_can('edit_post', $id)) return new WP_Error('forbidden', __('You cannot edit this post.', 'binaryph-ai-seo'), ['status' => 403]);
            return null;
        };
        register_rest_route(self::NS, '/ai/faq/(?P<id>\d+)', [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => function ($req) use ($access_guard, $resolve_mode) {
                $id = (int) $req['id'];
                if ($err = $access_guard($id)) return $err;
                $mode = $resolve_mode($req);
                $faqs = ($mode === 'ai')
                    ? BPS_AI_Helpers::extract_faq($id)
                    : BPS_AI_Helpers::extract_faq_heuristic($id);
                if (empty($faqs) && $mode === 'ai') {
                    // Provider failed or returned unusable JSON — the heuristic extractor
                    // still finds question-shaped headings, so the click isn't a dead end.
                    $faqs = BPS_AI_Helpers::extract_faq_heuristic($id);
                    if (!empty($faqs)) $mode = 'heuristic';
                }
                return rest_ensure_response(['faqs' => $faqs, 'mode' => $mode]);
            },
        ]);
        register_rest_route(self::NS, '/ai/slug/(?P<id>\d+)', [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => function ($req) use ($access_guard, $resolve_mode) {
                $id = (int) $req['id'];
                if ($err = $access_guard($id)) return $err;
                $mode = $resolve_mode($req);
                $slug = ($mode === 'ai')
                    ? BPS_AI_Helpers::optimize_slug($id)
                    : BPS_AI_Helpers::optimize_slug_heuristic($id);
                if ($slug === '' && $mode === 'ai') {
                    $slug = BPS_AI_Helpers::optimize_slug_heuristic($id);
                    if ($slug !== '') $mode = 'heuristic';
                }
                return rest_ensure_response(['slug' => $slug, 'mode' => $mode]);
            },
        ]);
        register_rest_route(self::NS, '/ai/readability/(?P<id>\d+)', [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => function ($req) use ($access_guard, $resolve_mode) {
                $id = (int) $req['id'];
                if ($err = $access_guard($id)) return $err;
                $mode = $resolve_mode($req);
                $result = BPS_AI_Helpers::readability($id, $mode);
                if (is_array($result)) $result['mode'] = $mode;
                return rest_ensure_response($result);
            },
        ]);
        register_rest_route(self::NS, '/ai/internal-links/(?P<id>\d+)', [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => function ($req) use ($access_guard, $resolve_mode) {
                $id = (int) $req['id'];
                if ($err = $access_guard($id)) return $err;
                $mode = $resolve_mode($req);
                $autolink_on = class_exists('BPS_Orphan_Autolink') && BPS_Orphan_Autolink::enabled();
                $sugs = ($mode === 'ai')
                    ? BPS_AI_Helpers::internal_link_suggestions($id)
                    : BPS_Orphan_Detector::similar_pages($id, $autolink_on ? 50 : 5);
                $sugs = is_array($sugs) ? array_values($sugs) : [];
                if (empty($sugs) && $mode === 'ai') {
                    // AI yielded nothing — heuristic fallback so the click still produces
                    // suggestions (and wires the orphan when autolink is on).
                    $sugs = array_values((array) BPS_Orphan_Detector::similar_pages($id, $autolink_on ? 50 : 5));
                }
                // Wire autolinks when the toggle is on, then persist the suggestion cache with
                // the wired count, so a single-row "Find similar / AI suggestions" click on the
                // Tools page also fixes that orphan — not just the bulk button — and an
                // unproductive attempt retries on the short TTL instead of parking for a week.
                $wired = 0;
                if ($autolink_on && !empty($sugs)) {
                    $wired = (int) BPS_Orphan_Autolink::ensure_targets($id, $sugs);
                }
                BPS_Orphan_Detector::cache_suggestions($id, $mode, $sugs, $autolink_on, $wired);
                return rest_ensure_response([
                    'suggestions' => array_slice($sugs, 0, 5),
                    'mode'        => $mode,
                    'autolinked'  => $wired,
                    'autolink_on' => $autolink_on,
                ]);
            },
        ]);
        register_rest_route(self::NS, '/orphans', [
            'methods' => 'GET',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => function () {
                return rest_ensure_response([
                    'orphans' => BPS_Orphan_Detector::find(500),
                    'total'   => BPS_Orphan_Detector::count(),
                ]);
            },
        ]);
        register_rest_route(self::NS, '/orphans/similar/(?P<id>\d+)', [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => function ($req) use ($access_guard) {
                $id = (int) $req['id'];
                // Writes suggestion meta onto this post — same per-post check as /ai/*.
                $err = $access_guard($id);
                if ($err) return $err;
                $autolink_on = class_exists('BPS_Orphan_Autolink') && BPS_Orphan_Autolink::enabled();
                // Larger candidate pool when autolink is on so ensure_targets has fallback
                // room when popular source posts hit the per-source cap. Display still gets
                // sliced to 5 below.
                $pool = BPS_Orphan_Detector::similar_pages($id, $autolink_on ? 50 : 5);
                $pool = is_array($pool) ? array_values($pool) : [];
                $display = array_slice($pool, 0, 5);
                $wired = 0;
                if ($autolink_on && !empty($pool)) {
                    $wired = (int) BPS_Orphan_Autolink::ensure_targets($id, $pool);
                }
                BPS_Orphan_Detector::cache_suggestions($id, 'heuristic', $pool, $autolink_on, $wired);
                return rest_ensure_response([
                    'suggestions' => $display,
                    'autolinked'  => $wired,
                    'autolink_on' => $autolink_on,
                ]);
            },
        ]);
        register_rest_route(self::NS, '/orphans/similar/bulk', [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => function ($req) {
                $body = $req->get_json_params();
                $ids  = is_array($body['ids'] ?? null) ? array_map('intval', $body['ids']) : [];
                // The Tools page "Preview suggestions only" button passes wire:false —
                // it must NOT write live auto-links (that's what the wire button is for).
                $wire = !array_key_exists('wire', (array) $body) || !empty($body['wire']);
                $autolink_on = $wire && class_exists('BPS_Orphan_Autolink') && BPS_Orphan_Autolink::enabled();
                if ($autolink_on) BPS_Orphan_Autolink::suspend_cache_bust(true);

                $results = [];
                $count = 0;
                foreach ($ids as $orphan_id) {
                    $orphan_id = (int) $orphan_id;
                    if ($orphan_id <= 0) continue;
                    // Per-post check (writes suggestion meta onto the orphan) — skip, don't fail the batch.
                    if (!current_user_can('edit_post', $orphan_id)) continue;
                    if (++$count > 25) break;
                    $pool = BPS_Orphan_Detector::similar_pages($orphan_id, $autolink_on ? 50 : 5);
                    $pool = is_array($pool) ? array_values($pool) : [];
                    $display = array_slice($pool, 0, 5);
                    $results[$orphan_id] = $display;
                    $wired = 0;
                    if ($autolink_on && !empty($pool)) {
                        $wired = (int) BPS_Orphan_Autolink::ensure_targets($orphan_id, $pool);
                    }
                    BPS_Orphan_Detector::cache_suggestions($orphan_id, 'heuristic', $pool, $autolink_on, $wired);
                }

                if ($autolink_on) {
                    BPS_Orphan_Autolink::suspend_cache_bust(false);
                    BPS_Orphan_Detector::invalidate();
                }
                return rest_ensure_response(['results' => $results, 'wired' => $autolink_on]);
            },
        ]);
        // "Wire up auto-links for all orphans" — server-side batched bulk that operates on
        // the FULL orphan list (not just the 500-row visible slice). The Tools-page JS
        // polls this until done, showing progress + counters.
        register_rest_route(self::NS, '/orphans/wire-step', [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => function ($req) {
                $offset = (int) $req->get_param('offset');
                $size   = (int) $req->get_param('size') ?: 25;
                return rest_ensure_response(BPS_Orphan_Detector::wire_step($offset, $size));
            },
        ]);

        // Per-row "Apply" — wires a single source-post → orphan auto-link from the Tools page.
        // Also enables the autolink feature on first apply (otherwise the meta would be
        // written but never render). Returns autolink_on so the JS can flip its UI state.
        register_rest_route(self::NS, '/orphans/wire-one', [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => function ($req) {
                $orphan_id = (int) $req->get_param('orphan_id');
                $source_id = (int) $req->get_param('source_id');
                if ($orphan_id <= 0 || $source_id <= 0) {
                    return new WP_Error('bad_request', __('Missing orphan_id or source_id.', 'binaryph-ai-seo'), ['status' => 400]);
                }
                if (!current_user_can('edit_post', $source_id)) {
                    return new WP_Error('forbidden', __('You cannot edit the source post.', 'binaryph-ai-seo'), ['status' => 403]);
                }
                $enable = (bool) $req->get_param('enable');
                $was_on = class_exists('BPS_Orphan_Autolink') && BPS_Orphan_Autolink::enabled();
                if ($enable && !$was_on) {
                    update_option('bps_orphan_autolink_enabled', '1');
                }
                $added = class_exists('BPS_Orphan_Autolink')
                    ? (bool) BPS_Orphan_Autolink::add_target($source_id, $orphan_id)
                    : false;
                return rest_ensure_response([
                    'ok'             => $added,
                    'autolink_on'    => class_exists('BPS_Orphan_Autolink') && BPS_Orphan_Autolink::enabled(),
                    'enabled_now'    => $enable && !$was_on,
                    'source_at_cap'  => !$added,
                ]);
            },
        ]);

        // ---- 404 maintenance ----
        // Bulk auto-fix-by-similarity was removed in v2.5.0. v2.5.1 reintroduces a SAFER
        // form: server computes suggestions, modal lets user select-all + review + apply
        // only the checked rows. Every redirect is still an explicit user decision —
        // just on one screen instead of clicking through 50+ rows individually.
        register_rest_route(self::NS, '/redirects/preview-suggestions', [
            'methods' => 'GET',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => function () {
                // preview_suggestions() already returns a structured object with
                // suggestions + coverage metadata (scanned / total_unresolved / cap),
                // so pass it through as-is.
                return rest_ensure_response(BPS_Redirects::preview_suggestions());
            },
        ]);
        register_rest_route(self::NS, '/redirects/apply-selected', [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => function ($req) {
                $items_raw = $req->get_param('items');
                $items = is_array($items_raw) ? $items_raw : [];
                $code  = (int) $req->get_param('code') ?: 301;
                return rest_ensure_response(BPS_Redirects::apply_selected_redirects($items, $code));
            },
        ]);
        register_rest_route(self::NS, '/redirects/clean-noise', [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => function () {
                return rest_ensure_response(BPS_Redirects::clean_noise());
            },
        ]);

        // v2.6.0: inline edit + bulk actions + CSV export to bring the redirects feature
        // up to Rank Math parity. All three endpoints take the same admin-only permission
        // as the rest of the redirects management surface.
        register_rest_route(self::NS, '/redirects/update', [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => function ($req) {
                $id = (int) $req->get_param('id');
                if ($id <= 0) return new WP_Error('bad_id', __('Missing redirect id.', 'binaryph-ai-seo'), ['status' => 400]);
                $data = (array) $req->get_param('data');
                if (empty($data)) return new WP_Error('no_changes', __('No fields to update.', 'binaryph-ai-seo'), ['status' => 400]);
                // Sanitize at the boundary: only known columns, typed values.
                $clean = [];
                if (isset($data['match_type'])) {
                    $mt = sanitize_key((string) $data['match_type']);
                    if (in_array($mt, ['exact', 'contains', 'starts', 'ends', 'regex'], true)) $clean['match_type'] = $mt;
                }
                // Shared redirect sanitizer (keeps %XX encoding; regex sources keep their
                // syntax). The source's mode follows the new match_type, else the stored one.
                if (isset($data['source'])) {
                    $src_mt = $clean['match_type'] ?? BPS_Redirects::match_type_of($id);
                    $clean['source'] = BPS_Redirects::sanitize_path_or_url($data['source'], $src_mt);
                }
                if (isset($data['target'])) $clean['target'] = BPS_Redirects::sanitize_path_or_url($data['target']);
                if (isset($data['code'])) {
                    $code = (int) $data['code'];
                    $clean['code'] = in_array($code, [301, 302, 307, 410, 451], true) ? $code : 301;
                }
                foreach (['ignore_case', 'active'] as $flag) {
                    if (isset($data[$flag])) $clean[$flag] = !empty($data[$flag]) ? 1 : 0;
                }
                foreach (['activate_at', 'deactivate_at'] as $dt) {
                    if (array_key_exists($dt, $data)) $clean[$dt] = sanitize_text_field((string) $data[$dt]);
                }
                if (empty($clean)) return new WP_Error('no_changes', __('No valid fields to update.', 'binaryph-ai-seo'), ['status' => 400]);
                $ok = BPS_Redirects::update($id, $clean);
                if (!$ok) return new WP_Error('update_failed', __('Could not update redirect (homepage source, duplicate source, or invalid data).', 'binaryph-ai-seo'), ['status' => 400]);
                return rest_ensure_response(['ok' => true]);
            },
        ]);
        register_rest_route(self::NS, '/redirects/bulk-action', [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => function ($req) {
                $action = sanitize_key((string) $req->get_param('action'));
                $ids    = (array) $req->get_param('ids');
                $ids    = array_values(array_filter(array_map('intval', $ids), function ($n) { return $n > 0; }));
                if (empty($ids)) return new WP_Error('no_ids', __('No redirects selected.', 'binaryph-ai-seo'), ['status' => 400]);
                switch ($action) {
                    case 'delete':
                        return rest_ensure_response(['ok' => true, 'count' => BPS_Redirects::bulk_delete($ids)]);
                    case 'activate':
                        return rest_ensure_response(['ok' => true, 'count' => BPS_Redirects::bulk_set_active($ids, 1)]);
                    case 'deactivate':
                        return rest_ensure_response(['ok' => true, 'count' => BPS_Redirects::bulk_set_active($ids, 0)]);
                }
                return new WP_Error('bad_action', __('Unknown bulk action.', 'binaryph-ai-seo'), ['status' => 400]);
            },
        ]);
        register_rest_route(self::NS, '/redirects/export-csv', [
            'methods' => 'GET',
            'permission_callback' => [__CLASS__, 'permission'],
            'callback' => function () {
                // Stream the CSV directly with explicit headers — same pattern as
                // /tools/settings/export — to avoid WP_REST_Response double-encoding.
                $filename = 'bps-redirects-' . gmdate('Ymd-His') . '.csv';
                nocache_headers();
                header('Content-Type: text/csv; charset=' . get_bloginfo('charset'));
                header('Content-Disposition: attachment; filename="' . $filename . '"');
                echo BPS_Redirects::to_csv(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw CSV body
                exit;
            },
        ]);

        // ---- Find & Replace ----
        register_rest_route(self::NS, '/tools/find-replace', [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'permission_admin'],
            'callback' => function ($req) {
                $p = $req->get_json_params();
                $find    = (string) ($p['find'] ?? '');
                $replace = (string) ($p['replace'] ?? '');
                $scopes  = (array) ($p['scopes'] ?? []);
                $regex   = (bool) ($p['regex'] ?? false);
                $dry     = (bool) ($p['dry_run'] ?? true);
                // Find-and-replace across thousands of rows can exceed default 30s.
                @set_time_limit(180); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
                return rest_ensure_response(BPS_Find_Replace::run($find, $replace, $scopes, $regex, $dry));
            },
        ]);

        // ---- Settings IO ----
        register_rest_route(self::NS, '/tools/settings/export', [
            'methods' => 'GET',
            'permission_callback' => [__CLASS__, 'permission_admin'],
            'callback' => function () {
                // Bypass WP's automatic JSON encoding so the file body is the raw JSON string.
                $filename = 'bps-settings-' . gmdate('Ymd-His') . '.json';
                nocache_headers();
                header('Content-Type: application/json; charset=' . get_bloginfo('charset'));
                header('Content-Disposition: attachment; filename="' . $filename . '"');
                // Body is JSON text served with application/json Content-Type — HTML escaping would corrupt it.
                echo BPS_Settings_IO::export_json(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                exit;
            },
        ]);
        register_rest_route(self::NS, '/tools/settings/import', [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'permission_admin'],
            'callback' => function ($req) {
                $p = $req->get_json_params();
                $json = (string) ($p['json'] ?? '');
                return rest_ensure_response(BPS_Settings_IO::import_json($json));
            },
        ]);

        // ---- CSV redirect import ----
        register_rest_route(self::NS, '/tools/redirects/import-csv', [
            'methods' => 'POST',
            'permission_callback' => [__CLASS__, 'permission_admin'],
            'callback' => function ($req) {
                $p = $req->get_json_params();
                $csv = (string) ($p['csv'] ?? '');
                $code = (int) ($p['default_code'] ?? 301);
                return rest_ensure_response(BPS_Redirect_Import::import($csv, $code));
            },
        ]);
    }

    /**
     * Stricter check for write-heavy admin tasks like data migration.
     * Requires raw `manage_options` even if a custom role grants `bps_manage_seo`.
     */
    public static function permission_admin() {
        return current_user_can('manage_options');
    }

    public static function list_content($req) {
        $allowed_types = ['post', 'page'];
        if (post_type_exists('product')) $allowed_types[] = 'product';
        $allowed_missing = ['', 'focus_kw', 'meta_desc', 'seo_title', 'canonical'];

        // 'all' spans every supported type — the dashboard cards count posts+pages(+products),
        // so their "Fix now" links land here with type=all to show the same population.
        $type_raw = sanitize_key($req->get_param('type') ?: 'post');
        $type = ($type_raw === 'all') ? $allowed_types : (in_array($type_raw, $allowed_types, true) ? $type_raw : 'post');

        $missing = sanitize_key($req->get_param('missing') ?: '');
        if (!in_array($missing, $allowed_missing, true)) $missing = '';

        $page = max(1, (int) $req->get_param('page') ?: 1);
        $per_page = min(100, max(5, (int) $req->get_param('per_page') ?: 20));
        $search = sanitize_text_field($req->get_param('search') ?: '');

        $args = [
            'post_type' => $type,
            'post_status' => 'publish',
            'posts_per_page' => $per_page,
            'paged' => $page,
            's' => $search,
            'orderby' => 'date',
            'order' => 'DESC',
        ];
        if ($missing) {
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- needed to filter posts missing SEO fields; admin-only Content list, paginated.
            $args['meta_query'] = self::missing_meta_query($missing);
        }
        $q = new WP_Query($args);
        $items = [];
        $a = BPS_Adapter_Factory::primary();
        foreach ($q->posts as $p) {
            $items[] = [
                'id'        => $p->ID,
                'title'     => $p->post_title,
                'edit_link' => get_edit_post_link($p->ID, 'raw'),
                'view_link' => get_permalink($p->ID),
                'focus_kw'  => $a->get_focus_kw($p->ID),
                'meta_desc' => $a->get_meta_desc($p->ID),
                'seo_title' => $a->get_seo_title($p->ID),
            ];
        }
        return rest_ensure_response([
            'items' => $items,
            'total' => (int) $q->found_posts,
            'pages' => (int) $q->max_num_pages,
            'page'  => $page,
        ]);
    }

    private static function missing_meta_query($field) {
        $keys = bps_meta_key_aliases($field === 'image_alt' ? 'focus_kw' : $field);
        $sub = ['relation' => 'AND'];
        foreach ($keys as $k) {
            $sub[] = ['relation' => 'OR',
                ['key' => $k, 'compare' => 'NOT EXISTS'],
                ['key' => $k, 'value' => '', 'compare' => '='],
            ];
        }
        return $sub;
    }

    public static function regenerate($req) {
        $post_id = (int) $req['id'];
        $field = sanitize_key($req->get_param('field'));
        if (!$post_id || !get_post($post_id)) return new WP_Error('not_found', __('Post not found.', 'binaryph-ai-seo'), ['status' => 404]);
        if (!current_user_can('edit_post', $post_id)) return new WP_Error('forbidden', __('You cannot edit this post.', 'binaryph-ai-seo'), ['status' => 403]);

        // Resolve mode: per-request override > saved global mode > heuristic. AI is auto-downgraded
        // to heuristic when no provider is configured, but we surface the downgrade so the JS can
        // tell the user (the field "downgraded" + a settings_url) instead of silently substituting
        // a heuristic answer for an AI-labelled button.
        $mode_param = sanitize_key((string) $req->get_param('mode'));
        $requested_mode = in_array($mode_param, ['heuristic', 'ai'], true)
            ? $mode_param
            : get_option('bps_optimizer_ai_mode', 'heuristic');
        $mode = $requested_mode;
        $downgraded = false;
        if ($mode === 'ai' && !bps_has_any_provider_configured()) {
            $mode = 'heuristic';
            $downgraded = true;
        }

        // get_the_title() is display-escaped (wptexturize → &#8217; etc.); decode so the
        // entities don't leak into heuristics, AI prompts and the generated value.
        $title = html_entity_decode((string) get_the_title($post_id), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Null platform = the load balancer picks the provider per call.
        $platform = null;
        $kw = bps_get_field($post_id, 'focus_kw');
        // Interactive regenerate = "try again": bypass the 1-hour response cache so a
        // second click can produce a different suggestion instead of the identical line.
        $fresh = ['fresh' => true];

        // AI branches fall back to the heuristic when the provider chain yields nothing,
        // so a Generate click always produces a usable value. `fallback` is surfaced to
        // the JS so the UI can tell the user a heuristic stood in for the AI.
        $fallback = false;
        switch ($field) {
            case 'focus_kw':
                $value = ($mode === 'ai')
                    ? binaryph_ai_seo_get_focus_keywords($title, $platform, $fresh)
                    : BPS_Optimizer::heuristic_focus_kw($title);
                if ($value === '' && $mode === 'ai') {
                    $value = BPS_Optimizer::heuristic_focus_kw($title);
                    $fallback = $value !== '';
                }
                break;
            case 'meta_desc':
                if ($mode === 'ai') {
                    if (!$kw) $kw = binaryph_ai_seo_get_focus_keywords($title, $platform);
                    $value = $kw ? binaryph_ai_seo_get_meta_description($title, $kw, $platform, $fresh) : '';
                    if ($value === '') {
                        $value = BPS_Optimizer::heuristic_meta_desc($post_id);
                        $fallback = $value !== '';
                    }
                } else {
                    $value = BPS_Optimizer::heuristic_meta_desc($post_id);
                }
                break;
            case 'seo_title':
                if ($mode === 'ai') {
                    if (!$kw) $kw = binaryph_ai_seo_get_focus_keywords($title, $platform);
                    $value = $kw ? bps_get_seo_title($title, $kw, $platform, $fresh) : '';
                    if ($value === '') {
                        $value = BPS_Optimizer::heuristic_seo_title($post_id, $title);
                        $fallback = $value !== '';
                    }
                } else {
                    $value = BPS_Optimizer::heuristic_seo_title($post_id, $title);
                }
                break;
            case 'slug':
                $kw_val = $kw;
                if (!$kw_val) {
                    $kw_val = ($mode === 'ai')
                        ? binaryph_ai_seo_get_focus_keywords($title, $platform)
                        : BPS_Optimizer::heuristic_focus_kw($title);
                }
                $value = sanitize_title($kw_val);
                break;
            default:
                return new WP_Error('bad_field', __('Unknown field.', 'binaryph-ai-seo'), ['status' => 400]);
        }

        return rest_ensure_response([
            'ok'           => $value !== '',
            'value'        => $value,
            'mode'         => $mode,
            'downgraded'   => $downgraded,
            'fallback'     => $fallback,
            'settings_url' => $downgraded ? admin_url('admin.php?page=binaryph-seo-settings&tab=ai-search') : '',
        ]);
    }

    public static function save_field($req) {
        $post_id = (int) $req['id'];
        $field = sanitize_key($req->get_param('field'));
        $value = $req->get_param('value');
        if (!$post_id || !current_user_can('edit_post', $post_id)) return new WP_Error('forbidden', __('You cannot edit this post.', 'binaryph-ai-seo'), ['status' => 403]);

        if ($field === 'noindex') {
            BPS_Adapter_Factory::primary()->set_noindex($post_id, $value ? 1 : 0);
            BPS_Audit_Logger::log($post_id, 'noindex', '', $value ? '1' : '0', 'manual');
        } elseif (in_array($field, ['focus_kw', 'meta_desc', 'seo_title', 'canonical'], true)) {
            bps_set_field($post_id, $field, $value, 'manual');
        } elseif ($field === 'slug') {
            $slug = sanitize_title($value);
            if ($slug) {
                $old = get_post_field('post_name', $post_id);
                $old_permalink = get_permalink($post_id);
                wp_update_post(['ID' => $post_id, 'post_name' => $slug]);
                BPS_Audit_Logger::log($post_id, 'slug', $old, $slug, 'manual');
                if (get_option('bps_redirect_404_logging', '1') === '1' && $old && $old !== $slug) {
                    // Build both sides from real permalinks — '/' . slug . '/'
                    // only matches flat /%postname%/ structures and produces a
                    // dead redirect for child pages or date/category permalinks.
                    $new_permalink = get_permalink($post_id);
                    $old_path = $old_permalink ? (string) wp_parse_url($old_permalink, PHP_URL_PATH) : '';
                    $new_path = $new_permalink ? (string) wp_parse_url($new_permalink, PHP_URL_PATH) : '';
                    if ($old_path && $new_path && $old_path !== $new_path) {
                        BPS_Redirects::add_auto($old_path, $new_path);
                    }
                }
            }
        } else {
            return new WP_Error('bad_field', __('Unknown field.', 'binaryph-ai-seo'), ['status' => 400]);
        }

        return rest_ensure_response(['ok' => true]);
    }

    public static function bulk_apply($req) {
        $items = $req->get_param('items');
        if (!is_array($items)) return new WP_Error('bad_request', 'items required', ['status' => 400]);
        $allowed_fields = ['focus_kw', 'meta_desc', 'seo_title', 'canonical'];
        $applied = 0;
        foreach ($items as $i) {
            $post_id = (int) ($i['post_id'] ?? 0);
            $field = sanitize_key($i['field'] ?? '');
            $value = $i['value'] ?? '';
            if (!$post_id || !in_array($field, $allowed_fields, true)) continue;
            if (!current_user_can('edit_post', $post_id)) continue;
            bps_set_field($post_id, $field, $value, 'bulk');
            $applied++;
        }
        return rest_ensure_response(['ok' => true, 'applied' => $applied]);
    }

    public static function test_provider($req) {
        $platform = sanitize_key($req->get_param('platform') ?: get_option('bps_default_ai', 'pollinations'));
        // Same guards as real generation: the monthly budget cap applies to test pings too,
        // and a short cooldown stops button-mashing from hammering the provider.
        if (function_exists('bps_within_budget') && !bps_within_budget()) {
            return new WP_Error('budget_reached', __('Monthly AI budget reached — test calls are paused too.', 'binaryph-ai-seo'), ['status' => 429]);
        }
        if (get_transient('bps_test_provider_cooldown_' . $platform)) {
            return new WP_Error('too_fast', __('Please wait a few seconds between test calls.', 'binaryph-ai-seo'), ['status' => 429]);
        }
        set_transient('bps_test_provider_cooldown_' . $platform, 1, 5);
        // The executor reports failures via the shared call-state (it no longer emits
        // per-attempt admin notices); reset the window so this test's error is its own.
        if (function_exists('bps_ai_state_reset')) bps_ai_state_reset();
        $start = microtime(true);
        $r = binaryph_ai_seo_execute_api_call('Reply with the single word: ok', $platform);
        $ms = (int) ((microtime(true) - $start) * 1000);
        if (!empty($r) && !empty($r[0])) {
            return rest_ensure_response(['ok' => true, 'ms' => $ms, 'response' => bps_clean_ai_response($r[0])]);
        }
        $errors = function_exists('bps_ai_last_call_errors') ? bps_ai_last_call_errors() : [];
        return rest_ensure_response(['ok' => false, 'ms' => $ms, 'error' => (string) ($errors[$platform] ?? '')]);
    }

    /**
     * GET /providers/{platform}/models — live model list, normalized + free-first sorted
     * (BPS_Providers::fetch_models caches for 6h; ?refresh=1 busts). The settings tab
     * uses this to populate the model picker with "(free)" labels.
     */
    public static function provider_models($req) {
        $platform = sanitize_key($req->get_param('platform'));
        if (!BPS_Providers::get($platform)) {
            return new WP_Error('unknown_provider', __('Unknown provider.', 'binaryph-ai-seo'), ['status' => 404]);
        }
        // Short cooldown so a stuck Fetch button can't hammer the provider.
        $refresh = (bool) $req->get_param('refresh');
        if ($refresh && get_transient('bps_models_cooldown_' . $platform)) {
            return new WP_Error('too_fast', __('Please wait a few seconds between refreshes.', 'binaryph-ai-seo'), ['status' => 429]);
        }
        if ($refresh) set_transient('bps_models_cooldown_' . $platform, 1, 5);

        $models = BPS_Providers::fetch_models($platform, $refresh);
        if (is_wp_error($models)) {
            return new WP_Error($models->get_error_code(), $models->get_error_message(), ['status' => 400]);
        }
        return rest_ensure_response([
            'ok'       => true,
            'platform' => $platform,
            'models'   => $models,
            'default'  => BPS_Providers::get($platform)['default_model'],
            'current'  => (string) get_option('bps_' . $platform . '_model', ''),
        ]);
    }

    /**
     * GET /providers/mistral/agents — the user's Mistral Studio agents, for picking the
     * web-search agent used by the mistral_agent search engine.
     */
    public static function mistral_agents() {
        $agents = BPS_Search::fetch_mistral_agents();
        if (is_wp_error($agents)) {
            return new WP_Error($agents->get_error_code(), $agents->get_error_message(), ['status' => 400]);
        }
        return rest_ensure_response([
            'ok'      => true,
            'agents'  => $agents,
            'current' => (string) get_option('bps_mistral_search_agent_id', ''),
        ]);
    }

    /**
     * POST /search/test — one live query through a single engine so the user can verify
     * keys before relying on the pool. Mirrors /test-provider's cooldown pattern.
     */
    public static function test_search_engine($req) {
        $engine = sanitize_key($req->get_param('engine'));
        if (!in_array($engine, BPS_Search::ENGINES, true)) {
            return new WP_Error('unknown_engine', __('Unknown search engine.', 'binaryph-ai-seo'), ['status' => 404]);
        }
        if (get_transient('bps_test_search_cooldown_' . $engine)) {
            return new WP_Error('too_fast', __('Please wait a few seconds between test calls.', 'binaryph-ai-seo'), ['status' => 429]);
        }
        set_transient('bps_test_search_cooldown_' . $engine, 1, 5);

        $start = microtime(true);
        $results = BPS_Search::query_engine($engine, get_bloginfo('name') ?: 'WordPress seo', 3);
        $ms = (int) ((microtime(true) - $start) * 1000);
        if (is_wp_error($results)) {
            return rest_ensure_response(['ok' => false, 'ms' => $ms, 'error' => $results->get_error_message()]);
        }
        BPS_Search::record_use($engine);
        return rest_ensure_response([
            'ok'      => true,
            'ms'      => $ms,
            'count'   => count($results),
            'first'   => !empty($results) ? ($results[0]['title'] . ' — ' . $results[0]['url']) : '',
        ]);
    }
}
