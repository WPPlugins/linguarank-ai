<?php
/**
 * Extracted subsystem for LinguaRank AI.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait LinguaRank_AI_Providers_Trait {
    private function token_usage_mode() {
        $mode = sanitize_key((string) $this->option('token_usage_mode', 'balanced'));

        return in_array($mode, array('economy', 'balanced', 'quality'), true) ? $mode : 'balanced';
    }

    private function effective_translation_batch_size() {
        $configured = min(20, max(1, absint($this->option('batch_size', 10))));
        $mode = $this->token_usage_mode();

        if ($mode === 'economy') {
            return max(16, $configured);
        }
        if ($mode === 'quality') {
            return min(6, $configured);
        }

        return $configured;
    }

    private function glossary_instruction($language = '') {
        $glossary = trim((string) $this->option('glossary', ''));
        $default_glossary = self::default_glossary();
        $presets = $this->glossary_presets();
        $preset = $this->option('glossary_preset', 'crypto_tax');
        $preset_rules = trim((string) ($presets[$preset] ?? ''));

        if ($glossary === '') {
            $glossary = $default_glossary;
        } elseif ($glossary !== $default_glossary) {
            $glossary = $default_glossary . "\n" . $glossary;
        }

        if ($preset_rules !== '') {
            $glossary = $preset_rules . "\n" . $glossary;
        }

        $structured = LinguaRank_AI_Glossary::instruction($this->option('glossary_entries', array()), $language);
        if ($structured !== '') {
            $glossary .= "\nStructured glossary (mandatory exact rules):\n" . $structured;
        }

        $glossary = (string) apply_filters('linguarank_ai_translation_instructions', $glossary, sanitize_key((string) $language));

        $glossary = $this->safe_substr($glossary, 0, 6000);

        return "\n\nClient glossary and terminology rules. Follow these over generic translation choices:\n" . $glossary;
    }

    private function fixed_glossary_terms($language = '') {
        $terms = array('E-SW', 'ESW');
        $terms = array_merge($terms, LinguaRank_AI_Glossary::fixed_terms($this->option('glossary_entries', array()), $language));
        $rules = trim((string) $this->option('glossary', ''));
        foreach (preg_split('/\R/u', $rules) as $line) {
            if (!preg_match('/^\s*(.+?)\s*=\s*(.+?)\s*$/u', (string) $line, $match)) {
                continue;
            }
            $source = trim(wp_strip_all_tags((string) $match[1]));
            $target = trim(wp_strip_all_tags((string) $match[2]));
            if ($source !== '' && $source === $target && $this->safe_strlen($source) <= 120) {
                $terms[] = $source;
            }
        }

        $terms = array_values(array_unique(array_filter($terms)));
        usort($terms, function ($left, $right) {
            return $this->safe_strlen($right) <=> $this->safe_strlen($left);
        });

        return $terms;
    }

    private function protect_fixed_glossary_terms($text, $language = '') {
        $terms = array();
        $content = (string) $text;
        foreach ($this->fixed_glossary_terms($language) as $term) {
            $pattern = '/(?<![\p{L}\p{N}_])' . preg_quote($term, '/') . '(?![\p{L}\p{N}_])/u';
            $content = preg_replace_callback($pattern, function ($match) use (&$terms) {
                $token = '{{LINGUARANK_AI_TERM_' . str_pad((string) count($terms), 4, '0', STR_PAD_LEFT) . '}}';
                $terms[$token] = (string) $match[0];

                return $token;
            }, $content);
        }

        return array('content' => $content, 'terms' => $terms);
    }

    private function restore_fixed_glossary_terms($text, $terms) {
        return strtr((string) $text, is_array($terms) ? $terms : array());
    }

    private function translation_memory_get($type, $source_language, $language, $source_text) {
        if ($this->option('translation_memory', '1') !== '1') {
            return '';
        }

        $key = $this->translation_memory_key($type, $source_language, $language, $source_text);
        $db_value = $this->translation_memory_db_get($key);
        if ($db_value !== '') {
            return $db_value;
        }

        $fuzzy_value = (string) apply_filters('linguarank_ai_fuzzy_memory_match', '', array(
            'type' => sanitize_key((string) $type),
            'source_language' => sanitize_key((string) $source_language),
            'target_language' => sanitize_key((string) $language),
            'source_text' => (string) $source_text,
            'context_hash' => hash('sha256', self::MEMORY_PROMPT_VERSION . '|' . $this->provider_signature() . '|' . $this->glossary_instruction($language)),
        ));
        if ($fuzzy_value !== '') {
            return $fuzzy_value;
        }

        $payload = get_option($key, null);
        if (!is_array($payload) || !isset($payload['value'])) {
            return '';
        }

        return (string) $payload['value'];
    }

    private function translation_memory_set($type, $source_language, $language, $source_text, $translated_text) {
        if ($this->option('translation_memory', '1') !== '1') {
            return;
        }

        $translated_text = (string) $translated_text;
        if ($translated_text === '') {
            return;
        }

        $key = $this->translation_memory_key($type, $source_language, $language, $source_text);
        $payload = array(
            'value' => $translated_text,
            'created_at' => time(),
            'type' => sanitize_key($type),
            'source_language' => sanitize_key($source_language),
            'target_language' => sanitize_key($language),
            'provider_signature' => $this->provider_signature(),
            'context_hash' => hash('sha256', self::MEMORY_PROMPT_VERSION . '|' . $this->provider_signature() . '|' . $this->glossary_instruction($language)),
        );

        if ($this->translation_memory_db_set($key, $payload)) {
            $this->schedule_translation_memory_cleanup();
        } else {
            if (get_option($key, null) === null) {
                add_option($key, $payload, '', false);
            } else {
                update_option($key, $payload, false);
            }
            $this->translation_memory_index_add($key);
        }

        do_action('linguarank_ai_translation_memory_saved', array_merge($payload, array(
            'memory_key' => $key,
            'source_text' => (string) $source_text,
        )));
    }

    private function translation_memory_key($type, $source_language, $language, $source_text) {
        $fingerprint = implode('|', array(
            self::MEMORY_PROMPT_VERSION,
            (string) $type,
            (string) $source_language,
            (string) $language,
            $this->provider_signature(),
            hash('sha256', $this->glossary_instruction($language)),
            hash('sha256', (string) $source_text),
        ));

        return 'linguarank_ai_tm_' . hash('sha256', $fingerprint);
    }

    private function provider_signature() {
        return hash('sha256', wp_json_encode(array(
            'chain' => $this->provider_chain(),
            'provider_mode' => $this->option('provider_mode', 'auto'),
            'provider_fallback' => $this->option('provider_fallback', '1'),
            'deepseek_model' => $this->option('deepseek_model', self::defaults()['deepseek_model']),
            'openrouter_model' => $this->option('openrouter_model', self::defaults()['openrouter_model']),
            'custom_provider_model' => $this->option('custom_provider_model', self::defaults()['custom_provider_model']),
            'custom_provider_endpoint' => $this->option('custom_provider_endpoint', ''),
            'mode' => $this->option('translation_mode', 'full'),
            'preset' => $this->option('glossary_preset', 'crypto_tax'),
        ), JSON_UNESCAPED_UNICODE));
    }

    private function provider_chain() {
        $mode = $this->sanitize_provider_mode($this->option('provider_mode', 'auto'));
        $fallback_enabled = $this->option('provider_fallback', '1') === '1';
        $available = array();
        $candidates = $mode !== 'auto' && !$fallback_enabled ? array($mode) : $this->provider_base_order();
        foreach ($candidates as $provider) {
            if ($this->provider_has_key($provider)) {
                $available[] = $provider;
            }
        }

        if ($mode === 'auto') {
            // With fallback off, Auto uses only the first configured provider.
            $chain = $fallback_enabled ? $available : array_slice($available, 0, 1);

            return array_values(array_unique((array) apply_filters('linguarank_ai_provider_chain', $chain)));
        }

        if (!in_array($mode, $available, true)) {
            return $fallback_enabled ? $available : array();
        }

        $providers = array($mode);
        if ($fallback_enabled) {
            foreach ($available as $provider) {
                if ($provider !== $mode) {
                    $providers[] = $provider;
                }
            }
        }

        return array_values(array_unique((array) apply_filters('linguarank_ai_provider_chain', $providers)));
    }

    private function provider_base_order() {
        return array('wordpress_ai', 'deepseek', 'openrouter', 'custom');
    }

    private function provider_has_key($provider) {
        if ($provider === 'wordpress_ai') {
            return $this->wordpress_ai_connector_configured();
        }

        if ($provider === 'custom') {
            return $this->option('custom_provider_enabled', '0') === '1'
                && trim((string) $this->option('custom_provider_endpoint', '')) !== ''
                && $this->is_allowed_api_endpoint($this->option('custom_provider_endpoint', ''), 'custom');
        }

        $key_map = array(
            'openai' => 'api_key',
            'gemini' => 'gemini_api_key',
            'deepseek' => 'deepseek_api_key',
            'openrouter' => 'openrouter_api_key',
            'custom' => 'custom_provider_api_key',
        );

        $option_key = $key_map[$provider] ?? '';

        return $option_key !== '' && (bool) $this->option($option_key);
    }

    private function provider_label($provider) {
        $labels = array(
            'wordpress_ai' => 'WordPress AI Client',
            'openai' => 'OpenAI',
            'gemini' => 'Gemini',
            'deepseek' => 'DeepSeek',
            'openrouter' => 'OpenRouter',
            'custom' => 'Local / OpenAI-compatible',
        );

        return $labels[$provider] ?? $provider;
    }

    private function ai_text($instructions, $input) {
        $errors = array();

        foreach ($this->provider_chain() as $provider) {
            if (!empty($this->provider_failures[$provider])) {
                $errors[] = $this->provider_label($provider) . ': skipped after previous failure - ' . $this->provider_failures[$provider];
                continue;
            }

            try {
                $started = microtime(true);
                $text = $this->provider_text($provider, $instructions, $input);
                $elapsed = microtime(true) - $started;
                $tokens = LinguaRank_AI_Modules::estimate_tokens($instructions . "\n" . $input . "\n" . $text);
                $this->record_api_diagnostic($provider, true, 'OK', $elapsed, $tokens);
                do_action('linguarank_ai_provider_request_completed', $provider, true, $elapsed, $tokens, '');
                $this->record_log('success', $this->t('provider_answered', array($this->provider_label($provider))));
                return $text;
            } catch (Exception $exception) {
                $failure = $this->redact_secrets($exception->getMessage());
                $this->record_api_diagnostic($provider, false, $failure, isset($started) ? microtime(true) - $started : 0, LinguaRank_AI_Modules::estimate_tokens($instructions . "\n" . $input));
                do_action('linguarank_ai_provider_request_completed', $provider, false, isset($started) ? microtime(true) - $started : 0, LinguaRank_AI_Modules::estimate_tokens($instructions . "\n" . $input), $failure);
                $errors[] = $this->provider_label($provider) . ': ' . $failure;
                $this->record_log('error', $this->t('provider_skipped', array($this->provider_label($provider), $failure)));
                if ($this->should_cooldown_provider($exception->getMessage())) {
                    $this->provider_failures[$provider] = $exception->getMessage();
                }
            }
        }

        if (!$errors) {
            throw new RuntimeException(esc_html($this->t('missing_all_api_keys')));
        }

        throw new RuntimeException(esc_html($this->t('all_providers_unavailable', array(implode(' | ', $errors)))));
    }

    /**
     * @param callable|null $validator Receives the decoded JSON and returns '' when the answer matches the
     *                                 request contract, otherwise a reason. A contract failure counts as a
     *                                 provider failure, so the next provider is tried when fallback is on.
     */
    private function ai_json($instructions, $input, $schema, $schema_name, $validator = null) {
        $errors = array();

        foreach ($this->provider_chain() as $provider) {
            if (!empty($this->provider_failures[$provider])) {
                $errors[] = $this->provider_label($provider) . ': skipped after previous failure - ' . $this->provider_failures[$provider];
                continue;
            }

            try {
                $started = microtime(true);
                $json = $this->provider_json($provider, $instructions, $input, $schema, $schema_name);
                if (is_callable($validator)) {
                    $contract_error = (string) call_user_func($validator, $json);
                    if ($contract_error !== '') {
                        throw new RuntimeException('JSON contract not met: ' . esc_html($contract_error));
                    }
                }
                $this->record_api_diagnostic($provider, true, 'JSON OK', microtime(true) - $started, LinguaRank_AI_Modules::estimate_tokens($instructions . "\n" . $input . "\n" . wp_json_encode($json, JSON_UNESCAPED_UNICODE)));
                $this->record_log('success', $this->t('provider_returned_json', array($this->provider_label($provider))));
                return $json;
            } catch (Exception $exception) {
                $failure = $this->redact_secrets($exception->getMessage());
                $this->record_api_diagnostic($provider, false, $failure, isset($started) ? microtime(true) - $started : 0, LinguaRank_AI_Modules::estimate_tokens($instructions . "\n" . $input));
                $errors[] = $this->provider_label($provider) . ': ' . $failure;
                $this->record_log('error', $this->t('provider_json_fallback', array($this->provider_label($provider), $failure)));
                if ($this->should_cooldown_provider($exception->getMessage())) {
                    $this->provider_failures[$provider] = $exception->getMessage();
                }
            }
        }

        if (!$errors) {
            throw new RuntimeException(esc_html($this->t('missing_all_api_keys')));
        }

        throw new RuntimeException(esc_html($this->t('all_json_unavailable', array(implode(' | ', $errors)))));
    }

    private function provider_text($provider, $instructions, $input) {
        if ($provider === 'wordpress_ai') {
            return $this->wordpress_ai_text($instructions, $input);
        }

        if ($provider === 'openai') {
            return $this->openai_text($instructions, $input);
        }

        if ($provider === 'gemini') {
            return $this->gemini_text($instructions, $input);
        }

        if ($provider === 'deepseek') {
            return $this->deepseek_text($instructions, $input);
        }

        if ($provider === 'openrouter') {
            return $this->openrouter_text($instructions, $input);
        }

        if ($provider === 'custom') {
            return $this->custom_provider_text($instructions, $input);
        }

        throw new RuntimeException('Unknown provider: ' . esc_html((string) $provider));
    }

    private function record_api_diagnostic($provider, $ok, $message, $duration, $estimated_tokens) {
        LinguaRank_AI_Usage_Tracker::record(self::DIAGNOSTICS_KEY, self::USAGE_KEY, $provider, $ok, $message, $duration, $estimated_tokens);
    }

    private function usage_stats() {
        return LinguaRank_AI_Usage_Tracker::usage_stats(self::USAGE_KEY);
    }

    private function api_diagnostics() {
        return LinguaRank_AI_Usage_Tracker::diagnostics(self::DIAGNOSTICS_KEY);
    }

    private function should_cooldown_provider($message) {
        return (bool) preg_match('/\b(quota|rate.?limit|billing|insufficient_quota|insufficient balance|invalid api key|unauthorized|permission|forbidden|timeout|timed out|temporarily unavailable|overloaded|high demand|429|401|403|500|502|503|504)\b/i', (string) $message);
    }

    private function provider_json($provider, $instructions, $input, $schema, $schema_name) {
        if ($provider === 'openai') {
            return $this->openai_json($instructions, $input, $schema, $schema_name);
        }

        $json_instructions = $instructions . "\nReturn valid minified JSON only. It must match this JSON Schema exactly:\n" . wp_json_encode($schema, JSON_UNESCAPED_UNICODE);
        $raw = $this->provider_text($provider, $json_instructions, $input);
        $json = $this->decode_model_json($raw);

        if (!is_array($json)) {
            throw new RuntimeException(esc_html($this->provider_label($provider)) . ' returned text that is not valid JSON (' . esc_html($this->describe_json_problem($raw)) . ').');
        }

        return $json;
    }

    /**
     * Decode a JSON object from a model answer that may be wrapped in Markdown fences or short prose.
     */
    private function decode_model_json($raw) {
        $raw = trim((string) $raw);
        $candidates = array($raw, $this->strip_code_fences($raw));
        if (preg_match('/```(?:json)?\s*(\{[\s\S]*\})\s*```/i', $raw, $match)) {
            $candidates[] = $match[1];
        }
        $start = strpos($raw, '{');
        $end = strrpos($raw, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $candidates[] = substr($raw, $start, $end - $start + 1);
        }
        foreach ($candidates as $candidate) {
            $json = json_decode($candidate, true);
            if (is_array($json)) {
                return $json;
            }
        }

        return null;
    }

    private function describe_json_problem($raw) {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return 'empty answer';
        }
        if (preg_match('/^\s*</', $raw)) {
            return 'answer looks like HTML or XML';
        }
        if (strpos($raw, '{') !== false && substr_count($raw, '{') > substr_count($raw, '}')) {
            return 'answer looks truncated';
        }

        return 'JSON error: ' . json_last_error_msg();
    }

    private function gemini_model_candidates() {
        $preferred = trim((string) $this->option('gemini_model', self::defaults()['gemini_model']));
        $models = array(
            $preferred,
            'gemini-3.6-flash',
            'gemini-flash-latest',
            'gemini-2.5-flash',
            'gemini-3.5-flash-lite',
            'gemini-3.1-flash-lite',
            'gemini-flash-lite-latest',
            'gemini-2.5-flash-lite',
            'gemini-pro-latest',
        );

        return array_values(array_unique(array_filter(array_map('trim', $models))));
    }

    private function translation_memory_index_add($key) {
        $index = get_option(self::MEMORY_INDEX_KEY, array());
        $index = is_array($index) ? array_values(array_filter(array_map('sanitize_text_field', $index))) : array();
        array_unshift($index, $key);
        $index = array_values(array_unique($index));
        $dropped = array_slice($index, 5000);
        $index = array_slice($index, 0, 5000);
        foreach ($dropped as $dropped_key) {
            delete_option((string) $dropped_key);
        }
        update_option(self::MEMORY_INDEX_KEY, $index, false);
    }

    private function translation_memory_count() {
        if ($this->translation_memory_table_exists()) {
            return LinguaRank_AI_Memory_Store::count(self::memory_table_name());
        }

        $index = get_option(self::MEMORY_INDEX_KEY, array());

        return is_array($index) ? count($index) : 0;
    }

    private function clear_translation_memory() {
        LinguaRank_AI_Memory_Store::clear(self::memory_table_name());

        $index = get_option(self::MEMORY_INDEX_KEY, array());
        if (is_array($index)) {
            foreach ($index as $key) {
                delete_option((string) $key);
            }
        }

        delete_option(self::MEMORY_INDEX_KEY);
    }

    private function translation_memory_table_exists() {
        return LinguaRank_AI_Memory_Store::exists(self::memory_table_name());
    }

    private function translation_memory_db_get($key) {
        return LinguaRank_AI_Memory_Store::get(self::memory_table_name(), $key);
    }

    private function translation_memory_db_set($key, $payload) {
        return LinguaRank_AI_Memory_Store::set(self::memory_table_name(), $key, $payload);
    }

    private function schedule_translation_memory_cleanup() {
        static $scheduled = array();
        $table = self::memory_table_name();
        if (isset($scheduled[$table])) {
            return;
        }
        $scheduled[$table] = true;
        add_action('shutdown', static function () use ($table) {
            LinguaRank_AI_Memory_Store::cleanup($table, 5000);
        });
    }

    private function wordpress_ai_model_preferences() {
        $preferences = array(
            $this->option('model', 'gpt-5.4'),
            $this->option('gemini_model', self::defaults()['gemini_model']),
            $this->option('deepseek_model', self::defaults()['deepseek_model']),
            $this->option('openrouter_model', self::defaults()['openrouter_model']),
            'gpt-5.4',
            'gemini-3.6-flash',
        );

        $preferences = array_values(array_unique(array_filter(array_map('sanitize_text_field', $preferences))));

        return apply_filters('linguarank_ai_wp_ai_client_model_preferences', $preferences);
    }

    private function wordpress_ai_prompt_builder($prompt, $preferences = null) {
        $builder = wp_ai_client_prompt()
            ->with_text((string) $prompt)
            ->using_temperature((float) $this->option('temperature', 0.2))
            ->using_max_tokens(absint($this->option('max_output_tokens', 12000)));

        if ($preferences === null) {
            $preferences = $this->wordpress_ai_model_preferences();
        }
        if ($preferences) {
            $builder = $builder->using_model_preference(...$preferences);
        }

        return $builder;
    }

    private function wordpress_ai_connector_configured() {
        return $this->wordpress_ai_text_supported();
    }

    private function wordpress_ai_text_supported() {
        if (!function_exists('wp_ai_client_prompt') || (function_exists('wp_supports_ai') && !wp_supports_ai())) {
            return false;
        }

        try {
            return $this->wordpress_ai_prompt_builder('LinguaRank AI text capability check', array())
                ->is_supported_for_text_generation() === true;
        } catch (Throwable $exception) {
            return false;
        }
    }

    private function normalize_wordpress_ai_text_result($result) {
        if (is_wp_error($result)) {
            throw new RuntimeException(esc_html($result->get_error_message()));
        }

        if (is_string($result)) {
            return $result;
        }

        if (is_object($result)) {
            foreach (array('get_text', 'getText', 'get_content', 'getContent') as $method) {
                if (is_callable(array($result, $method))) {
                    $text = $result->{$method}();
                    if (is_string($text)) {
                        return $text;
                    }
                }
            }

            if (is_callable(array($result, 'to_array'))) {
                $result = $result->to_array();
            }
        }

        if (is_array($result)) {
            foreach (array('text', 'content', 'output_text') as $key) {
                if (isset($result[$key]) && is_string($result[$key])) {
                    return $result[$key];
                }
            }
        }

        throw new RuntimeException('WordPress AI Client returned a response that LinguaRank AI could not read as text.');
    }

    private function wordpress_ai_text($instructions, $input) {
        if (!function_exists('wp_ai_client_prompt') || (function_exists('wp_supports_ai') && !wp_supports_ai())) {
            throw new RuntimeException('WordPress AI Client is unavailable. Use WordPress 7.0+ with a configured AI connector, or choose a direct fallback provider.');
        }

        $prompt = trim((string) $instructions) . "\n\n" . trim((string) $input);
        $preferences = $this->wordpress_ai_model_preferences();
        $preference_sets = array(array(), $preferences);
        if ($this->option('provider_fallback', '1') !== '1') {
            // No fallback: let WordPress pick its configured connector once, without trying others.
            $preference_sets = array(array());
        } elseif (count($preferences) > 1) {
            // A connector can be installed but temporarily fail at generation time
            // (for example, quota exhaustion). Retry once without the first model
            // preference so WordPress can select the next configured connector.
            $preference_sets[] = array_slice($preferences, 1);
        }
        $preference_sets = array_values(array_unique($preference_sets, SORT_REGULAR));
        $errors = array();

        foreach ($preference_sets as $preference_set) {
            $builder = $this->wordpress_ai_prompt_builder($prompt, $preference_set);
            if ($builder->is_supported_for_text_generation() === false) {
                continue;
            }

            $result = $builder->generate_text();
            if (is_wp_error($result)) {
                $errors[] = $result->get_error_message();
                continue;
            }

            return $this->normalize_wordpress_ai_text_result($result);
        }

        if ($errors) {
            throw new RuntimeException(esc_html(implode(' | ', array_unique($errors))));
        }

        throw new RuntimeException('No configured WordPress AI Client connector supports text generation.');
    }

    private function openai_text($instructions, $input) {
        $api_key = $this->option('api_key');
        if (!$api_key) {
            throw new RuntimeException('Missing OpenAI API key.');
        }

        $body = array(
            'model' => $this->option('model', 'gpt-5.4'),
            'instructions' => $instructions,
            'input' => array(
                array(
                    'role' => 'user',
                    'content' => array(
                        array(
                            'type' => 'input_text',
                            'text' => $input,
                        ),
                    ),
                ),
            ),
            'text' => array(
                'format' => array('type' => 'text'),
            ),
            'temperature' => (float) $this->option('temperature', 0.2),
            'max_output_tokens' => absint($this->option('max_output_tokens', 12000)),
            'store' => false,
        );

        return $this->openai_response_text($this->openai_remote_post_with_retry($body));
    }

    private function gemini_text($instructions, $input) {
        $api_key = $this->option('gemini_api_key');
        if (!$api_key) {
            throw new RuntimeException('Missing Gemini API key.');
        }

        $endpoint = rtrim($this->option('gemini_endpoint', self::defaults()['gemini_endpoint']), '/');
        $errors = array();

        foreach ($this->gemini_model_candidates() as $model) {
            $url = $endpoint . '/' . rawurlencode($model) . ':generateContent';
            $body = array(
                'systemInstruction' => array(
                    'parts' => array(
                        array('text' => (string) $instructions),
                    ),
                ),
                'contents' => array(
                    array(
                        'role' => 'user',
                        'parts' => array(
                            array('text' => (string) $input),
                        ),
                    ),
                ),
                'generationConfig' => array(
                    'temperature' => (float) $this->option('temperature', 0.2),
                    'maxOutputTokens' => absint($this->option('max_output_tokens', 12000)),
                    'responseMimeType' => 'text/plain',
                ),
            );

            $response = $this->raw_json_post($url, array(
                'x-goog-api-key' => $api_key,
                'Content-Type' => 'application/json',
            ), $body);

            $code = absint($response['code'] ?? 0);
            $data = json_decode((string) ($response['body'] ?? ''), true);
            if ($code < 200 || $code >= 300) {
                $message = is_array($data) ? (string) ($data['error']['message'] ?? ('Gemini API HTTP ' . $code)) : ('Gemini API HTTP ' . $code);
                $errors[] = $model . ': ' . $message;
                continue;
            }

            if (!is_array($data) || empty($data['candidates'][0]['content']['parts'])) {
                $errors[] = $model . ': response did not contain candidates';
                continue;
            }

            $parts = array();
            foreach ($data['candidates'][0]['content']['parts'] as $part) {
                if (isset($part['text'])) {
                    $parts[] = (string) $part['text'];
                }
            }

            if ($parts) {
                if ($model !== $this->option('gemini_model', self::defaults()['gemini_model'])) {
                    $this->record_log('info', 'Gemini fallback model used: ' . $model);
                }
                return implode('', $parts);
            }

            $errors[] = $model . ': response did not contain text';
        }

        throw new RuntimeException('Gemini API failed for all configured models. ' . esc_html(implode(' | ', $errors)));
    }

    private function deepseek_text($instructions, $input) {
        $api_key = $this->option('deepseek_api_key');
        if (!$api_key) {
            throw new RuntimeException('Missing DeepSeek API key.');
        }

        $body = array(
            'model' => $this->option('deepseek_model', self::defaults()['deepseek_model']),
            'messages' => array(
                array('role' => 'system', 'content' => (string) $instructions),
                array('role' => 'user', 'content' => (string) $input),
            ),
            'thinking' => array('type' => 'disabled'),
            'stream' => false,
            'temperature' => (float) $this->option('temperature', 0.2),
            'max_tokens' => absint($this->option('max_output_tokens', 12000)),
        );

        return $this->chat_completions_request('deepseek', $this->option('deepseek_endpoint', self::defaults()['deepseek_endpoint']), array(
            'Authorization' => 'Bearer ' . $api_key,
            'Content-Type' => 'application/json',
        ), $body);
    }

    private function openrouter_text($instructions, $input) {
        $api_key = $this->option('openrouter_api_key');
        if (!$api_key) {
            throw new RuntimeException('Missing OpenRouter API key.');
        }

        $body = array(
            'model' => $this->option('openrouter_model', self::defaults()['openrouter_model']),
            'messages' => array(
                array('role' => 'system', 'content' => (string) $instructions),
                array('role' => 'user', 'content' => (string) $input),
            ),
            'stream' => false,
            'temperature' => (float) $this->option('temperature', 0.2),
            'max_tokens' => absint($this->option('max_output_tokens', 12000)),
        );

        $headers = array(
            'Authorization' => 'Bearer ' . $api_key,
            'Content-Type' => 'application/json',
            'HTTP-Referer' => home_url('/'),
            'X-OpenRouter-Title' => get_bloginfo('name') . ' - LinguaRank AI',
            'X-Title' => get_bloginfo('name') . ' - LinguaRank AI',
        );

        return $this->chat_completions_request('openrouter', $this->option('openrouter_endpoint', self::defaults()['openrouter_endpoint']), $headers, $body);
    }

    private function custom_provider_text($instructions, $input) {
        $endpoint = (string) $this->option('custom_provider_endpoint', '');
        if (trim($endpoint) === '') {
            throw new RuntimeException(esc_html($this->t('custom_endpoint_missing')));
        }
        $body = array(
            'model' => $this->option('custom_provider_model', self::defaults()['custom_provider_model']),
            'messages' => array(
                array('role' => 'system', 'content' => (string) $instructions),
                array('role' => 'user', 'content' => (string) $input),
            ),
            'stream' => false,
            'temperature' => (float) $this->option('temperature', 0.2),
            'max_tokens' => absint($this->option('max_output_tokens', 12000)),
        );
        $headers = array('Content-Type' => 'application/json');
        $api_key = trim((string) $this->option('custom_provider_api_key', ''));
        $host = (string) wp_parse_url($endpoint, PHP_URL_HOST);
        if (LinguaRank_AI_Security::is_loopback_host($host)
            && wp_parse_url($endpoint, PHP_URL_PORT) === 11434
            && preg_match('/^qwen3(?:\.5)?(?::|$)/i', (string) $body['model'])) {
            $body['reasoning_effort'] = 'none';
        }
        if ($api_key !== '') {
            $headers['Authorization'] = 'Bearer ' . $api_key;
        }
        return $this->chat_completions_request('custom', $endpoint, $headers, $body);
    }

    /**
     * Send a Chat Completions request and return the message text, with one retry for a rejected optional
     * parameter and one short retry for a temporary failure (429/5xx/timeout, honouring Retry-After).
     */
    private function chat_completions_request($provider, $endpoint, $headers, $body) {
        $label = $this->provider_label($provider);
        $dropped = array();
        $temporary_retry_used = false;

        for ($attempt = 0; $attempt < 4; $attempt++) {
            try {
                $response = $this->raw_json_post($endpoint, $headers, $body, $provider);
            } catch (RuntimeException $exception) {
                if (!$temporary_retry_used && preg_match('/\btimed? ?out\b|timeout/i', $exception->getMessage())) {
                    $temporary_retry_used = true;
                    $this->record_log('info', $label . ': timeout, retrying once.');
                    continue;
                }
                throw $exception;
            }

            $code = absint($response['code'] ?? 0);
            if ($code >= 200 && $code < 300) {
                return $this->chat_completions_text($label, $response, $body);
            }

            $server_message = $this->provider_error_message($response);
            // Some OpenAI-compatible servers reject optional sampling parameters: retry without them once.
            if (in_array($code, array(400, 422), true)) {
                if ($provider === 'custom' && isset($body['max_tokens']) && preg_match('/\bmax_tokens\b/i', $server_message)
                    && preg_match('/max_completion_tokens|unsupported|not supported|unknown|unrecognized/i', $server_message)) {
                    $body['max_completion_tokens'] = $body['max_tokens'];
                    unset($body['max_tokens']);
                    continue;
                }
                foreach (array('temperature', 'max_tokens', 'thinking', 'reasoning_effort') as $parameter) {
                    if (isset($body[$parameter]) && !in_array($parameter, $dropped, true) && stripos($server_message, $parameter) !== false) {
                        unset($body[$parameter]);
                        $dropped[] = $parameter;
                        $this->record_log('info', $label . ': endpoint rejected "' . $parameter . '", retrying without it.');
                        continue 2;
                    }
                }
            }
            if (!$temporary_retry_used && ($code === 429 || $code >= 500)) {
                $wait = $this->retry_after_seconds($response);
                if ($wait !== null && $wait <= 5) {
                    $temporary_retry_used = true;
                    $this->record_log('info', sprintf('%s: HTTP %d, retrying once after %d s.', $label, $code, $wait));
                    if ($wait > 0) {
                        sleep($wait);
                    }
                    continue;
                }
            }

            throw new RuntimeException(esc_html($this->describe_http_failure($label, $code, $server_message, $response, $endpoint, (string) ($body['model'] ?? ''))));
        }

        throw new RuntimeException(esc_html($label . ': request failed after retries.'));
    }

    /**
     * Extract the assistant text from a Chat Completions response and explain malformed answers.
     */
    private function chat_completions_text($label, $response, $body = array()) {
        $raw = (string) ($response['body'] ?? '');
        $type = strtolower((string) ($response['content_type'] ?? ''));
        if (trim($raw) === '') {
            throw new RuntimeException(esc_html($label . ': ' . $this->t('provider_empty_body')));
        }
        if (strpos($type, 'html') !== false || preg_match('/^\s*<(?:!doctype|html|head|body)\b/i', $raw)) {
            throw new RuntimeException(esc_html($label . ': ' . $this->t('provider_html_body')));
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new RuntimeException(esc_html($label . ': ' . $this->t('provider_bad_json', array(json_last_error_msg()))));
        }
        $choice = $data['choices'][0] ?? null;
        if (!is_array($choice)) {
            throw new RuntimeException(esc_html($label . ': ' . $this->t('provider_no_choices')));
        }
        $content = $choice['message']['content'] ?? ($choice['text'] ?? '');
        if (is_array($content)) {
            $parts = array();
            foreach ($content as $part) {
                if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                    $parts[] = $part['text'];
                } elseif (is_string($part)) {
                    $parts[] = $part;
                }
            }
            $content = implode('', $parts);
        }
        $finish = (string) ($choice['finish_reason'] ?? '');
        if ($finish === 'length') {
            throw new RuntimeException(esc_html($label . ': ' . $this->t('provider_truncated', array(absint($body['max_completion_tokens'] ?? $body['max_tokens'] ?? 0)))));
        }
        if ($finish === 'content_filter') {
            throw new RuntimeException(esc_html($label . ': ' . $this->t('provider_content_filter')));
        }
        if (!is_string($content) || trim($content) === '') {
            throw new RuntimeException(esc_html($label . ': ' . $this->t('provider_no_text')));
        }

        return $content;
    }

    private function provider_error_message($response) {
        $data = json_decode((string) ($response['body'] ?? ''), true);
        if (is_array($data)) {
            $message = $data['error']['message'] ?? ($data['error'] ?? ($data['message'] ?? ($data['detail'] ?? '')));
            if (is_array($message)) {
                $message = wp_json_encode($message);
            }

            return $this->redact_secrets($this->safe_substr(trim((string) $message), 0, 240));
        }

        return $this->redact_secrets($this->safe_substr(trim(wp_strip_all_tags((string) ($response['body'] ?? ''))), 0, 160));
    }

    private function retry_after_seconds($response) {
        $header = trim((string) ($response['retry_after'] ?? ''));
        if ($header === '') {
            return 2;
        }
        if (ctype_digit($header)) {
            return (int) $header;
        }
        $time = strtotime($header);

        return $time ? max(0, $time - time()) : null;
    }

    private function describe_http_failure($label, $code, $server_message, $response, $endpoint, $model) {
        $path = (string) wp_parse_url((string) $endpoint, PHP_URL_PATH);
        if ($code === 401 || $code === 403) {
            $reason = $this->t('http_auth');
        } elseif ($code === 404) {
            $reason = $this->t('http_not_found', array($path !== '' ? $path : '/', $model));
        } elseif ($code === 429) {
            $wait = trim((string) ($response['retry_after'] ?? ''));
            $reason = $this->t('http_rate_limit') . ($wait !== '' ? ' ' . $this->t('http_retry_after', array($wait)) : '');
        } elseif ($code === 400 || $code === 422) {
            $reason = $this->t('http_bad_request');
        } elseif ($code >= 500) {
            $reason = $this->t('http_server_error');
        } else {
            $reason = $this->t('http_unexpected');
        }
        $type = strtolower((string) ($response['content_type'] ?? ''));
        if (strpos($type, 'html') !== false) {
            $reason .= ' ' . $this->t('provider_html_body');
        }

        return sprintf('%s: HTTP %d - %s%s', $label, $code, $reason, $server_message !== '' ? ' ' . $this->t('server_said', array($server_message)) : '');
    }

    /**
     * Mask configured API keys and common secret patterns in a message before it is logged or shown.
     */
    private function redact_secrets($text) {
        $secrets = array();
        foreach (array_keys($this->api_key_constants()) as $key) {
            $secrets[] = (string) $this->option($key, '');
        }

        return LinguaRank_AI_Security::redact($text, $secrets);
    }

    /**
     * Explain a transport error (WP_Error from the HTTP API) in terms of DNS, TCP, TLS, timeout or URL safety.
     */
    private function describe_transport_error($message, $url, $provider) {
        $message = (string) $message;
        if (stripos($message, 'A valid URL was not provided') !== false) {
            $check = LinguaRank_AI_Security::endpoint_check($url, $provider, (string) $this->option('strict_provider_hosts', '1'), true);
            $reason = $check[0] !== '' ? $this->endpoint_problem_text($check[0], $url) : $this->t('transport_blocked');

            return $this->t('transport_blocked_prefix') . ' ' . $reason;
        }
        $map = array(
            '/cURL error 6\b|Could not resolve host|getaddrinfo/i' => 'transport_dns',
            '/cURL error 7\b|Connection refused|Failed to connect/i' => 'transport_tcp',
            '/cURL error 28\b|timed out|timeout/i' => 'transport_timeout',
            '/cURL error (35|51|53|54|58|59|60|64|66|77|80|82|83|90|91)\b|SSL|certificate|TLS/i' => 'transport_tls',
            '/cURL error 52\b|Empty reply/i' => 'transport_empty',
            '/cURL error (55|56)\b|Recv failure|Connection reset/i' => 'transport_reset',
        );
        foreach ($map as $pattern => $key) {
            if (preg_match($pattern, $message)) {
                return $this->t($key) . ' (' . $this->redact_secrets($this->safe_substr($message, 0, 160)) . ')';
            }
        }

        return $this->redact_secrets($this->safe_substr($message, 0, 240));
    }

    private function openai_json($instructions, $input, $schema, $schema_name) {
        $body = array(
            'model' => $this->option('model', 'gpt-5.4'),
            'instructions' => $instructions,
            'input' => array(
                array(
                    'role' => 'user',
                    'content' => array(
                        array(
                            'type' => 'input_text',
                            'text' => $input,
                        ),
                    ),
                ),
            ),
            'text' => array(
                'format' => array(
                    'type' => 'json_schema',
                    'name' => sanitize_key($schema_name),
                    'schema' => $schema,
                    'strict' => true,
                ),
            ),
            'temperature' => (float) $this->option('temperature', 0.2),
            'max_output_tokens' => absint($this->option('max_output_tokens', 12000)),
            'store' => false,
        );

        $response = $this->openai_remote_post_with_retry($body);
        if (absint($response['code'] ?? 0) >= 400) {
            $message = $this->openai_response_error_message($response);
            if (preg_match('/\b(json_schema|schema|text\.format|response_format|format)\b/i', $message)) {
                $fallback = $instructions . "\nReturn valid minified JSON only. It must match this JSON Schema exactly:\n" . wp_json_encode($schema, JSON_UNESCAPED_UNICODE);
                $raw = $this->strip_code_fences($this->openai_text($fallback, $input));
                $json = json_decode($raw, true);
                if (is_array($json)) {
                    return $json;
                }
            }
        }

        $raw = $this->strip_code_fences($this->openai_response_text($response));
        $json = json_decode($raw, true);
        if (!is_array($json)) {
            throw new RuntimeException('OpenAI API returned invalid structured JSON.');
        }

        return $json;
    }

    private function openai_remote_post_with_retry($body) {
        $response = $this->openai_remote_post($body);

        $retry_code = absint($response['code'] ?? 0);
        $retry_message = $this->openai_response_error_message($response);

        if ($retry_code >= 400 && preg_match('/\b(temperature|max_output_tokens)\b/i', $retry_message)) {
            if (stripos($retry_message, 'temperature') !== false) {
                unset($body['temperature']);
            }
            if (stripos($retry_message, 'max_output_tokens') !== false) {
                unset($body['max_output_tokens']);
            }
            $response = $this->openai_remote_post($body);
        }

        return $response;
    }

    private function openai_response_error_message($response) {
        $data = json_decode((string) ($response['body'] ?? ''), true);

        return is_array($data) ? (string) ($data['error']['message'] ?? '') : '';
    }

    private function openai_response_text($response) {
        $code = absint($response['code'] ?? 0);
        $raw = (string) ($response['body'] ?? '');
        $data = json_decode($raw, true);

        if ($code < 200 || $code >= 300) {
            $message = $data['error']['message'] ?? ('OpenAI API HTTP ' . $code);
            throw new RuntimeException(esc_html((string) $message));
        }

        if (!is_array($data)) {
            throw new RuntimeException('OpenAI API returned invalid JSON.');
        }

        if (isset($data['output_text']) && is_string($data['output_text'])) {
            return $data['output_text'];
        }

        if (!empty($data['output']) && is_array($data['output'])) {
            $parts = array();
            foreach ($data['output'] as $item) {
                if (empty($item['content']) || !is_array($item['content'])) {
                    continue;
                }
                foreach ($item['content'] as $content) {
                    if (($content['type'] ?? '') === 'output_text' && isset($content['text'])) {
                        $parts[] = (string) $content['text'];
                    }
                }
            }
            if ($parts) {
                return implode('', $parts);
            }
        }

        throw new RuntimeException('OpenAI API response did not contain output_text.');
    }

    private function openai_remote_post($body) {
        return $this->raw_json_post($this->option('endpoint'), array(
            'Authorization' => 'Bearer ' . $this->option('api_key'),
            'Content-Type' => 'application/json',
        ), $body);
    }

    private function clean_http_headers($headers) {
        return LinguaRank_AI_Security::clean_http_headers($headers);
    }

    private function raw_json_post($url, $headers, $body, $provider = '') {
        $provider = sanitize_key((string) $provider);
        $url = esc_url_raw(trim((string) $url), $provider === 'custom' ? array('http', 'https') : array('https'));
        $check = LinguaRank_AI_Security::endpoint_check($url, $provider, (string) $this->option('strict_provider_hosts', '1'), false);
        if ($url === '' || $check[0] !== '') {
            throw new RuntimeException(esc_html($this->provider_label($provider ?: 'openai') . ': ' . $this->t('transport_blocked_prefix') . ' ' . $this->endpoint_problem_text($check[0], $url)));
        }

        $headers = $this->clean_http_headers($headers);
        $json = wp_json_encode($body, JSON_UNESCAPED_UNICODE);
        if (!is_string($json) || $json === '') {
            throw new RuntimeException('Could not encode API request body.');
        }

        // Loopback and the wp-config trusted endpoint are exempt from the public-network rules for this one
        // request only; public endpoints keep the WordPress HTTP API checks (DNS, private ranges, ports).
        $mode = $check[1];
        $response = wp_remote_post($url, array(
            'headers' => $headers,
            'timeout' => absint($this->option('timeout', 120)),
            'body' => $json,
            'redirection' => $provider === 'custom' ? 0 : 2,
            'sslverify' => true,
            'reject_unsafe_urls' => $mode === 'public',
        ));

        if (!is_wp_error($response)) {
            return array(
                'code' => wp_remote_retrieve_response_code($response),
                'body' => wp_remote_retrieve_body($response),
                'content_type' => (string) wp_remote_retrieve_header($response, 'content-type'),
                'retry_after' => (string) wp_remote_retrieve_header($response, 'retry-after'),
            );
        }

        throw new RuntimeException(esc_html($this->provider_label($provider ?: 'openai') . ': ' . $this->describe_transport_error($response->get_error_message(), $url, $provider)));
    }

}
