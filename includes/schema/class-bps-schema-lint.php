<?php
if (!defined('ABSPATH')) exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- BPS_/bps_/binaryph_ai_seo are intentional plugin prefixes; sniffer does not auto-detect them.

/**
 * Checks a custom JSON-LD block before it ships: missing @context or @type, types that no
 * longer earn a Google rich result, and template placeholders left in values. Warnings only:
 * the block is still saved, the editor is told what to fix.
 */
class BPS_Schema_Lint {
    /** Types whose Google rich result is retired; the markup is ignored for search features. */
    private const RETIRED = ['HowTo', 'SpecialAnnouncement', 'CourseInfo', 'EstimatedSalary', 'OccupationalAggregateRating', 'LearningVideo', 'ClaimReview', 'VehicleListing'];

    private const CONTEXTS = ['https://schema.org', 'http://schema.org', 'https://schema.org/', 'http://schema.org/'];

    /**
     * @param array<mixed> $data Decoded JSON-LD (an object, a list of objects, or an @graph container).
     * @return list<string> Human-readable warnings; empty when the block looks clean.
     */
    public static function check(array $data): array {
        $warnings = [];
        // A list of blocks, or one block (array_is_list() is PHP 8.1+; the floor is 8.0).
        $top = ($data !== [] && array_keys($data) === range(0, count($data) - 1)) ? $data : [$data];
        foreach ($top as $block) {
            if (!is_array($block)) {
                $warnings[] = __('Each JSON-LD block must be an object.', 'binaryph-ai-seo');
                continue;
            }
            $context = $block['@context'] ?? null;
            if ($context === null) {
                $warnings[] = __('Missing "@context": add "@context": "https://schema.org".', 'binaryph-ai-seo');
            } elseif (is_string($context) && !in_array($context, self::CONTEXTS, true)) {
                /* translators: %s: the @context value found */
                $warnings[] = sprintf(__('Unexpected "@context" "%s": use "https://schema.org".', 'binaryph-ai-seo'), $context);
            }
            $nodes = isset($block['@graph']) && is_array($block['@graph']) ? $block['@graph'] : [$block];
            foreach ($nodes as $node) {
                if (!is_array($node)) continue;
                self::check_node($node, $warnings);
            }
        }
        return array_values(array_unique($warnings));
    }

    /**
     * @param array<mixed> $node
     * @param list<string> $warnings
     */
    private static function check_node(array $node, array &$warnings): void {
        $types = isset($node['@type']) ? (array) $node['@type'] : [];
        if ($types === []) {
            $warnings[] = __('A node has no "@type".', 'binaryph-ai-seo');
        }
        foreach ($types as $t) {
            if (!is_string($t)) continue;
            if (in_array($t, self::RETIRED, true)) {
                /* translators: %s: a schema.org type name such as HowTo */
                $warnings[] = sprintf(__('"%s" no longer earns a rich result in Google Search; the markup is ignored there.', 'binaryph-ai-seo'), $t);
            } elseif ($t === 'FAQPage') {
                $warnings[] = __('FAQ rich results are retired for all sites. The markup is harmless but earns no rich result; keep the visible questions and answers, which answer engines still read.', 'binaryph-ai-seo');
            }
        }
        $placeholder = self::find_placeholder($node);
        if ($placeholder !== null) {
            /* translators: %s: the placeholder text found, such as [Business Name] */
            $warnings[] = sprintf(__('Placeholder text "%s" is still in the markup: replace it with the real value.', 'binaryph-ai-seo'), $placeholder);
        }
    }

    /**
     * First template placeholder in any string value, or null.
     *
     * @param array<mixed> $node
     */
    private static function find_placeholder(array $node): ?string {
        foreach ($node as $key => $value) {
            if ($key === '@graph') continue;
            if (is_array($value)) {
                $found = self::find_placeholder($value);
                if ($found !== null) return $found;
            } elseif (is_string($value)) {
                if (preg_match('/\[(?:Business Name|City|State|Phone|Address|URL|Email)\]|\[(?:Your|INSERT)\b[^\]]*\]?/i', $value, $m) === 1) return $m[0];
                if (preg_match('/\bREPLACE(?:_[A-Z]+)*\b/', $value, $m) === 1) return $m[0];
            }
        }
        return null;
    }
}
