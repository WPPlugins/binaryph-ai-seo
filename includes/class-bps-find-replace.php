<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

class BPS_Find_Replace {

    /**
     * Replace strings across post titles, content, excerpts, and image alt/title/caption.
     *
     * @param string $find
     * @param string $replace
     * @param array<string> $scopes  e.g. ['post_title','post_content','image_alt','image_title','image_caption']
     * @param bool   $regex
     * @param bool   $dry_run
     * @return array{matched_posts:int, replacements:int, samples:array<int,array<mixed>>}
     */
    public static function run($find, $replace, array $scopes, $regex = false, $dry_run = false) {
        global $wpdb;

        $find    = (string) $find;
        $replace = (string) $replace;

        if ($find === '') {
            return ['matched_posts' => 0, 'replacements' => 0, 'samples' => []];
        }

        // Validate regex up-front. Without this, an invalid pattern silently produced
        // "0 matches, 0 replacements" with no clue why - `do_replace` returns null for
        // bad regex and the row loop just kept going.
        if ($regex) {
            // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged
            $check = @preg_match('#' . preg_replace('/(?<!\\\\)#/', '\#', $find) . '#u', '');
            if ($check === false) {
                return [
                    'matched_posts' => 0,
                    'replacements'  => 0,
                    'samples'       => [],
                    'error'         => 'Invalid regular expression. Check your "Find" pattern.',
                ];
            }
        }

        $allowed_scopes = ['post_title', 'post_content', 'post_excerpt', 'image_alt', 'image_title', 'image_caption'];
        $scopes = array_values(array_intersect($allowed_scopes, $scopes));
        if (empty($scopes)) {
            return ['matched_posts' => 0, 'replacements' => 0, 'samples' => []];
        }

        $stats = ['matched_posts' => 0, 'replacements' => 0, 'samples' => []];
        $sample_max = 8;

        // Posts table (title/content/excerpt)
        $allowed_post_cols = ['post_title', 'post_content', 'post_excerpt'];
        $post_columns = array_values(array_intersect($scopes, $allowed_post_cols));
        if (!empty($post_columns)) {
            // Column names come from a hard-coded whitelist above, so direct interpolation
            // is safe and unavoidable (column identifiers can't be parameterised).
            $where_or = [];
            foreach ($post_columns as $col) {
                $where_or[] = "`$col` LIKE %s";
            }
            $like = '%' . $wpdb->esc_like($find) . '%';
            $where_clause = implode(' OR ', $where_or);
            // A regex pattern can't be pre-filtered with LIKE - the literal
            // pattern text ("colou?r", "\d{4}") almost never appears in
            // content - so regex mode scans every row in ID-cursor batches and
            // lets do_replace() decide what matches.
            $batch_size = 200;
            $last_id = 0;
            do {
                // The non-regex branch builds N `%s` placeholders inside the interpolated
                // $where_clause plus two literal %d's, matched by array_merge($params, [...]).
                // PHPCS can't see the interpolated placeholders, so ReplacementsWrongNumber
                // miscounts - the runtime counts are correct.
                // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
                if ($regex) {
                    $rows = $wpdb->get_results($wpdb->prepare(
                        "SELECT ID, post_title, post_content, post_excerpt FROM {$wpdb->posts}
                         WHERE post_status IN ('publish','draft','pending','private')
                           AND post_type NOT IN ('revision','attachment','nav_menu_item','customize_changeset','oembed_cache','user_request')
                           AND ID > %d ORDER BY ID ASC LIMIT %d",
                        $last_id, $batch_size
                    ));
                } else {
                    $params = array_fill(0, count($post_columns), $like);
                    $rows = $wpdb->get_results($wpdb->prepare(
                        "SELECT ID, post_title, post_content, post_excerpt FROM {$wpdb->posts}
                         WHERE post_status IN ('publish','draft','pending','private')
                           AND post_type NOT IN ('revision','attachment','nav_menu_item','customize_changeset','oembed_cache','user_request')
                           AND ($where_clause) AND ID > %d ORDER BY ID ASC LIMIT %d",
                        array_merge($params, [$last_id, $batch_size])
                    ));
                }
                // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
                foreach ($rows as $row) {
                    $last_id = (int) $row->ID;
                    $changed_any = false;
                    $update = [];
                    foreach ($post_columns as $col) {
                        $original = (string) $row->$col;
                        $new = self::do_replace($original, $find, $replace, $regex, $count);
                        if ($new !== null && $new !== $original) {
                            $update[$col] = $new;
                            $stats['replacements'] += $count;
                            $changed_any = true;
                            if (count($stats['samples']) < $sample_max) {
                                $stats['samples'][] = [
                                    'id'     => (int) $row->ID,
                                    'field'  => $col,
                                    'before' => mb_substr($original, 0, 160),
                                    'after'  => mb_substr($new, 0, 160),
                                ];
                            }
                        }
                    }
                    if ($changed_any) {
                        $stats['matched_posts']++;
                        if (!$dry_run) {
                            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- core $wpdb->update on $wpdb->posts; cache busted via clean_post_cache below.
                            $wpdb->update($wpdb->posts, $update, ['ID' => (int) $row->ID]);
                            clean_post_cache((int) $row->ID);
                        }
                    }
                }
                // Reviewed (code check): count() on an array is O(1) in PHP; this is the do-while exit test, not a hot loop bound.
            } while (count($rows) === $batch_size); // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found
        }

        // Image alt
        if (in_array('image_alt', $scopes, true)) {
            self::replace_postmeta($wpdb, '_wp_attachment_image_alt', $find, $replace, $regex, $dry_run, $stats, $sample_max);
        }
        // Image title (post_title of attachments)
        if (in_array('image_title', $scopes, true)) {
            self::replace_attachment_field($wpdb, 'post_title', $find, $replace, $regex, $dry_run, $stats, $sample_max);
        }
        // Image caption (post_excerpt of attachments)
        if (in_array('image_caption', $scopes, true)) {
            self::replace_attachment_field($wpdb, 'post_excerpt', $find, $replace, $regex, $dry_run, $stats, $sample_max);
        }

        return $stats;
    }

    /**
     * @param mixed $count
     * @param mixed $find
     * @param mixed $haystack
     * @param mixed $regex
     * @param mixed $replace
     * @return array<string>|string|null
     */
    private static function do_replace($haystack, $find, $replace, $regex, &$count) {
        $count = 0;
        if ($regex) {
            // User-supplied regex MUST be delimited: prepend # delimiters and escape bare #'s
            // (an already-escaped \# is left alone - escaping it again yields \\# = broken).
            $pattern = '#' . preg_replace('/(?<!\\\\)#/', '\#', $find) . '#u';
            $result  = @preg_replace($pattern, $replace, $haystack, -1, $count);
            if ($result === null) return null; // bad regex
            return $result;
        }
        $result = str_replace($find, $replace, $haystack, $count);
        return $result;
    }

    /**
     * @param bool $dry_run
     * @param string $find
     * @param string $meta_key
     * @param bool $regex
     * @param string $replace
     * @param int $sample_max
     * @param array<string, mixed> $stats
     * @param mixed $wpdb
     */
    private static function replace_postmeta($wpdb, $meta_key, $find, $replace, $regex, $dry_run, &$stats, $sample_max): void {
        $like = '%' . $wpdb->esc_like($find) . '%';
        $batch_size = 500;
        $last_meta_id = 0;
        do {
            // LIKE can't pre-filter a regex pattern, so regex mode scans every
            // row for this meta key in cursor batches (see run()).
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- direct query needed to enumerate matches; update_post_meta() handles the cache.
            if ($regex) {
                $rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_id > %d ORDER BY meta_id ASC LIMIT %d",
                    $meta_key, $last_meta_id, $batch_size
                ));
            } else {
                $rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s AND meta_id > %d ORDER BY meta_id ASC LIMIT %d",
                    $meta_key, $like, $last_meta_id, $batch_size
                ));
            }
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            foreach ($rows as $row) {
                $last_meta_id = (int) $row->meta_id;
                $new = self::do_replace($row->meta_value, $find, $replace, $regex, $count);
                if ($new !== null && $new !== $row->meta_value) {
                    if (!$dry_run) {
                        update_post_meta((int) $row->post_id, $meta_key, $new);
                    }
                    $stats['matched_posts']++;
                    $stats['replacements'] += $count;
                    if (count($stats['samples']) < $sample_max) {
                        $stats['samples'][] = [
                            'id'     => (int) $row->post_id,
                            'field'  => $meta_key,
                            'before' => mb_substr($row->meta_value, 0, 160),
                            'after'  => mb_substr($new, 0, 160),
                        ];
                    }
                }
            }
            // Reviewed (code check): count() on an array is O(1) in PHP; this is the do-while exit test, not a hot loop bound.
        } while (count($rows) === $batch_size); // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found
    }

    /**
     * @param string $col
     * @param bool $dry_run
     * @param string $find
     * @param bool $regex
     * @param string $replace
     * @param int $sample_max
     * @param mixed $stats
     * @param mixed $wpdb
     */
    private static function replace_attachment_field($wpdb, $col, $find, $replace, $regex, $dry_run, &$stats, $sample_max): void {
        // $col is hard-coded by the caller (post_title or post_excerpt only) - never user input.
        if (!in_array($col, ['post_title', 'post_excerpt'], true)) return;
        $like = '%' . $wpdb->esc_like($find) . '%';
        $batch_size = 500;
        $last_id = 0;
        do {
            // LIKE can't pre-filter a regex pattern, so regex mode scans all
            // attachments in cursor batches (see run()).
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
            if ($regex) {
                $rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT ID, `$col` FROM {$wpdb->posts} WHERE post_type='attachment' AND ID > %d ORDER BY ID ASC LIMIT %d",
                    $last_id, $batch_size
                ));
            } else {
                $rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT ID, `$col` FROM {$wpdb->posts} WHERE post_type='attachment' AND `$col` LIKE %s AND ID > %d ORDER BY ID ASC LIMIT %d",
                    $like, $last_id, $batch_size
                ));
            }
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
            foreach ($rows as $row) {
                $last_id = (int) $row->ID;
                $original = (string) $row->$col;
                $new = self::do_replace($original, $find, $replace, $regex, $count);
                if ($new !== null && $new !== $original) {
                    if (!$dry_run) {
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- core table update; clean_post_cache busts caches below.
                        $wpdb->update($wpdb->posts, [$col => $new], ['ID' => (int) $row->ID]);
                        clean_post_cache((int) $row->ID);
                    }
                    $stats['matched_posts']++;
                    $stats['replacements'] += $count;
                    if (count($stats['samples']) < $sample_max) {
                        $stats['samples'][] = [
                            'id'     => (int) $row->ID,
                            'field'  => 'attachment_' . $col,
                            'before' => mb_substr($original, 0, 160),
                            'after'  => mb_substr($new, 0, 160),
                        ];
                    }
                }
            }
            // Reviewed (code check): count() on an array is O(1) in PHP; this is the do-while exit test, not a hot loop bound.
        } while (count($rows) === $batch_size); // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found
    }
}
