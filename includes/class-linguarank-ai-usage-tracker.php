<?php
/**
 * Provider diagnostics and approximate usage counters.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class LinguaRank_AI_Usage_Tracker {
    public static function record($diagnostics_key, $usage_key, $provider, $ok, $message, $duration, $estimated_tokens) {
        $provider = sanitize_key($provider);
        $diagnostics = get_option($diagnostics_key, array());
        $diagnostics = is_array($diagnostics) ? $diagnostics : array();
        $diagnostics[$provider] = array(
            'ok' => (bool) $ok,
            'message' => self::truncate(wp_strip_all_tags((string) $message), 240),
            'duration' => round(max(0, (float) $duration), 2),
            'estimated_tokens' => absint($estimated_tokens),
            'updated_at' => time(),
        );
        update_option($diagnostics_key, $diagnostics, false);

        $usage = get_option($usage_key, array());
        $usage = is_array($usage) ? $usage : array();
        if (!isset($usage[$provider]) || !is_array($usage[$provider])) {
            $usage[$provider] = array('requests' => 0, 'errors' => 0, 'estimated_tokens' => 0);
        }

        $usage[$provider]['requests'] = absint($usage[$provider]['requests'] ?? 0) + 1;
        $usage[$provider]['errors'] = absint($usage[$provider]['errors'] ?? 0) + ($ok ? 0 : 1);
        $usage[$provider]['estimated_tokens'] = absint($usage[$provider]['estimated_tokens'] ?? 0) + absint($estimated_tokens);
        update_option($usage_key, $usage, false);
    }

    public static function usage_stats($usage_key) {
        $usage = get_option($usage_key, array());

        return is_array($usage) ? $usage : array();
    }

    public static function diagnostics($diagnostics_key) {
        $diagnostics = get_option($diagnostics_key, array());

        return is_array($diagnostics) ? $diagnostics : array();
    }

    private static function truncate($text, $length) {
        if (function_exists('mb_substr')) {
            return mb_substr((string) $text, 0, absint($length));
        }

        return substr((string) $text, 0, absint($length));
    }
}
