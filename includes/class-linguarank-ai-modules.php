<?php
/**
 * Small shared helpers used by several LinguaRank AI modules.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class LinguaRank_AI_Modules {
    public static function estimate_tokens($text) {
        $text = (string) $text;
        $length = function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);

        return max(1, (int) ceil($length / 4));
    }

    public static function normalize_meta_keys_text($value) {
        $lines = preg_split('/[\r\n,]+/', (string) $value) ?: array();
        $keys = array();

        foreach ($lines as $line) {
            $key = trim((string) $line);
            if ($key === '' || strlen($key) > 120 || !preg_match('/^[A-Za-z0-9_\-:]+$/', $key)) {
                continue;
            }
            $keys[] = $key;
        }

        return implode("\n", array_values(array_unique($keys)));
    }
}
