<?php
/**
 * Deterministic quality score for generated translations.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class LinguaRank_AI_Quality {
    public static function score($source, $translation, $language, $structure_valid, $glossary_entries = array(), $seo = array()) {
        $score = 100;
        $checks = array();
        if (!$structure_valid) {
            $score -= 30;
            $checks[] = 'structure';
        }
        if (trim((string) $translation->post_title) === '') {
            $score -= 15;
            $checks[] = 'title';
        }
        $source_length = self::length(wp_strip_all_tags((string) $source->post_content));
        $target_length = self::length(wp_strip_all_tags((string) $translation->post_content));
        if ($source_length > 200 && ($target_length < $source_length * 0.35 || $target_length > $source_length * 2.4)) {
            $score -= 20;
            $checks[] = 'completeness';
        }
        $target_text = (string) $translation->post_title . "\n" . wp_strip_all_tags((string) $translation->post_content);
        foreach (LinguaRank_AI_Glossary::for_language($glossary_entries, $language) as $entry) {
            if ($entry['mode'] !== 'preserve' || stripos((string) $source->post_content, $entry['source']) === false) {
                continue;
            }
            if (stripos($target_text, $entry['translation']) === false) {
                $score -= 5;
                $checks[] = 'glossary:' . $entry['source'];
            }
        }
        if (trim((string) ($seo['title'] ?? '')) === '') {
            $score -= 5;
            $checks[] = 'seo_title';
        }
        if (trim((string) ($seo['meta_description'] ?? '')) === '') {
            $score -= 5;
            $checks[] = 'seo_description';
        }
        if (trim((string) $translation->post_name) === '' || $translation->post_name === $source->post_name) {
            $score -= 5;
            $checks[] = 'slug';
        }

        return array('score' => max(0, $score), 'checks' => array_values(array_unique($checks)));
    }

    private static function length($text) {
        return function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);
    }
}
