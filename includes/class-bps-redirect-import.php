<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

/**
 * Import redirects from CSV.
 * Supported columns (case-insensitive header detection, any subset / any order):
 *   source / from / url / old / old_url / redirect_from
 *   target / to / destination / new / new_url / redirect_to
 *   code / type / status / status_code / http_code
 *   match_type / matching                                       (v2.6.0+)
 *   ignore_case / ignore                                        (v2.6.0+)
 *   active / status (when value is 0/1/true/false/yes/no)       (v2.6.0+ - alias-aware)
 *   activate_at  / scheduled_activation                         (v2.6.0+)
 *   deactivate_at / scheduled_deactivation                      (v2.6.0+)
 * If no header row is detected, columns are assumed in order: source, target, code.
 * Round-trips with BPS_Redirects::to_csv() - exporting and re-importing produces an
 * identical set (modulo dedupe, which silently drops repeats).
 */
class BPS_Redirect_Import {

    const ALLOWED_CODES = [301, 302, 307, 410, 451];

    /**
     * @param string $csv_text
     * @param int $default_code
     * @return array<mixed>
     */
    public static function import($csv_text, $default_code = 301): array {
        $csv_text = (string) $csv_text;
        // Excel's "CSV UTF-8" export prepends a byte-order mark; left in place it glues
        // itself to the first header cell ("\xEF\xBB\xBFsource") and header detection fails.
        if (strncmp($csv_text, "\xEF\xBB\xBF", 3) === 0) $csv_text = substr($csv_text, 3);
        $lines = preg_split('/\r\n|\r|\n/', trim($csv_text));
        if (!$lines) return ['ok' => 0, 'fail' => 0, 'errors' => ['empty file']];

        $first = self::parse_csv_row($lines[0]);
        $aliases = [
            'source'        => ['source','from','url','old','old_url','redirect_from'],
            'target'        => ['target','to','destination','new','new_url','redirect_to'],
            'code'          => ['code','type','status_code','http_code'],
            'match_type'    => ['match_type','matching','match'],
            'ignore_case'   => ['ignore_case','ignore'],
            'active'        => ['active','enabled','status'],
            'activate_at'   => ['activate_at','scheduled_activation','activate'],
            'deactivate_at' => ['deactivate_at','scheduled_deactivation','deactivate'],
        ];
        $columns = array_fill_keys(array_keys($aliases), null);
        $is_header = false;
        foreach ($first as $i => $cell) {
            $low = strtolower(trim($cell));
            foreach ($aliases as $key => $names) {
                if (in_array($low, $names, true)) { $columns[$key] = $i; $is_header = true; break; }
            }
        }
        if (!$is_header) {
            // No header row - assume the original 3-column shape so existing CSVs keep
            // importing exactly as they did pre-2.6.0.
            $columns['source'] = 0;
            $columns['target'] = 1;
            $columns['code']   = 2;
        }

        $start = $is_header ? 1 : 0;
        $ok = 0; $fail = 0; $errors = [];
        $line_count = count($lines);
        for ($i = $start; $i < $line_count; $i++) {
            $line = $lines[$i];
            if (trim($line) === '') continue;
            $row = self::parse_csv_row($line);
            $get = function ($key) use ($row, $columns) {
                if ($columns[$key] === null) return null;
                return isset($row[$columns[$key]]) ? trim($row[$columns[$key]]) : null;
            };
            $src = (string) $get('source');
            $tgt = (string) $get('target');
            $code = $get('code');
            $code = $code !== null && $code !== '' ? (int) $code : $default_code;
            if (!in_array($code, self::ALLOWED_CODES, true)) $code = $default_code;
            $is_maintenance = in_array($code, [410, 451], true);
            if ($src === '' || (!$is_maintenance && $tgt === '')) { $fail++; continue; }

            $opts = ['code' => $code];
            $mt = $get('match_type');
            if ($mt !== null && $mt !== '') {
                $mt = strtolower($mt);
                if (in_array($mt, BPS_Redirects::MATCH_TYPES, true)) $opts['match_type'] = $mt;
            }
            // The documented `~...~` regex shorthand (and pre-2.6 exports) carries no
            // match_type column - without this, such rows would be stored as exact
            // matches with a slash-mangled source that can never match a request.
            if (!isset($opts['match_type']) && preg_match('/^~.+~$/s', $src)) {
                $opts['match_type'] = 'regex';
            }
            $ic = $get('ignore_case');
            if ($ic !== null && $ic !== '')   $opts['ignore_case'] = self::truthy($ic) ? 1 : 0;
            $ac = $get('active');
            if ($ac !== null && $ac !== '')   $opts['active']      = self::truthy($ac) ? 1 : 0;
            $aa = $get('activate_at');
            if ($aa !== null && $aa !== '')   $opts['activate_at']   = $aa;
            $da = $get('deactivate_at');
            if ($da !== null && $da !== '')   $opts['deactivate_at'] = $da;

            // Same sanitizer as the admin form / REST edit (keeps %XX, preserves regex syntax).
            $src = BPS_Redirects::sanitize_path_or_url($src, $opts['match_type'] ?? 'exact');
            $tgt = BPS_Redirects::sanitize_path_or_url($tgt);
            if ($src === '' || (!$is_maintenance && $tgt === '')) { $fail++; continue; }

            $r = BPS_Redirects::add($src, $tgt, $opts);
            if ($r) $ok++; else $fail++;
        }
        return ['ok' => $ok, 'fail' => $fail, 'errors' => $errors];
    }

    /**
     * Boolean-ish parser for CSV column values. Accepts 1/0, true/false, yes/no, on/off.
     * Anything else is falsy. Used for ignore_case / active.
     * @param string $v
     */
    private static function truthy($v): bool {
        $v = strtolower(trim((string) $v));
        return in_array($v, ['1', 'true', 'yes', 'on', 'y', 't'], true);
    }

    /**
     * @param string $line
     * @return array<mixed>
     */
    private static function parse_csv_row($line): array {
        // str_getcsv handles quoted fields, embedded commas, etc. Separator/enclosure/escape
        // are explicit (PHP 8.4 deprecates the implicit $escape); "\\" keeps the pre-8.4
        // parsing and matches BPS_Redirects::to_csv().
        return str_getcsv($line, ',', '"', '\\');
    }
}
