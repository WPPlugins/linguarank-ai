<?php
/**
 * Preflight token, request, and optional cost estimation.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class LinguaRank_AI_Estimator {
    public static function estimate_post($post_id, $languages, $batch_size, $options = array()) {
        $post = get_post(absint($post_id));
        if (!$post) {
            return array();
        }

        $text = implode("\n", array($post->post_title, $post->post_excerpt, wp_strip_all_tags($post->post_content)));
        $elementor_fragments = 0;
        if (class_exists('LinguaRank_AI_Elementor') && LinguaRank_AI_Elementor::post_has_data($post->ID)) {
            try {
                $documents = LinguaRank_AI_Elementor::collect_document_tree($post->ID);
                $fragments = LinguaRank_AI_Elementor::fragment_map($documents);
                $elementor_fragments = count($fragments);
                $text .= "\n" . implode("\n", $fragments);
            } catch (Exception $exception) {
                // The actual translation pipeline reports malformed Elementor data.
            }
        }

        $source_tokens = LinguaRank_AI_Modules::estimate_tokens($text);
        $language_count = max(1, count((array) $languages));
        $input_tokens = $source_tokens * $language_count;
        $output_tokens = (int) ceil($source_tokens * 1.15 * $language_count);
        $fragment_count = max(1, substr_count($post->post_content, '<!-- wp:') + $elementor_fragments + 3);
        $requests = $language_count * (4 + (int) ceil($fragment_count / max(1, absint($batch_size))));
        $input_rate = max(0, (float) ($options['cost_input_per_million'] ?? 0));
        $output_rate = max(0, (float) ($options['cost_output_per_million'] ?? 0));
        $cost = (($input_tokens / 1000000) * $input_rate) + (($output_tokens / 1000000) * $output_rate);

        return array(
            'post_id' => $post->ID,
            'characters' => function_exists('mb_strlen') ? mb_strlen($text) : strlen($text),
            'source_tokens' => $source_tokens,
            'input_tokens' => $input_tokens,
            'output_tokens' => $output_tokens,
            'total_tokens' => $input_tokens + $output_tokens,
            'requests' => $requests,
            'languages' => $language_count,
            'elementor_fragments' => $elementor_fragments,
            'estimated_cost' => round($cost, 4),
            'currency' => strtoupper(sanitize_key((string) ($options['cost_currency'] ?? 'USD'))),
        );
    }
}
