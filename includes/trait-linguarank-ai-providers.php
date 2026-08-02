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

        if (!$this->translation_memory_db_set($key, $payload)) {
            if (get_option($key, null) === null) {
                add_option($key, $payload, '', false);
            } else {
                update_option($key, $payload, false);
            }
        }

        $this->translation_memory_index_add($key);
        $this->cleanup_translation_memory();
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
            'custom_provider_endpoint' => $this->option('custom_provider_endpoint', self::defaults()['custom_provider_endpoint']),
            'mode' => $this->option('translation_mode', 'full'),
            'preset' => $this->option('glossary_preset', 'crypto_tax'),
        ), JSON_UNESCAPED_UNICODE));
    }

    private function provider_chain() {
        $available = array();
        foreach ($this->provider_base_order() as $provider) {
            if ($this->provider_has_key($provider)) {
                $available[] = $provider;
            }
        }

        $mode = $this->sanitize_provider_mode($this->option('provider_mode', 'auto'));
        $fallback_enabled = $this->option('provider_fallback', '1') === '1';

        if ($mode === 'auto') {
            return array_values(array_unique((array) apply_filters('linguarank_ai_provider_chain', $available)));
        }

        if (!$this->provider_has_key($mode)) {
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
                $this->record_api_diagnostic($provider, false, $exception->getMessage(), isset($started) ? microtime(true) - $started : 0, LinguaRank_AI_Modules::estimate_tokens($instructions . "\n" . $input));
                do_action('linguarank_ai_provider_request_completed', $provider, false, isset($started) ? microtime(true) - $started : 0, LinguaRank_AI_Modules::estimate_tokens($instructions . "\n" . $input), $exception->getMessage());
                $errors[] = $this->provider_label($provider) . ': ' . $exception->getMessage();
                $this->record_log('error', $this->t('provider_skipped', array($this->provider_label($provider), $exception->getMessage())));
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

    private function ai_json($instructions, $input, $schema, $schema_name) {
        $errors = array();

        foreach ($this->provider_chain() as $provider) {
            if (!empty($this->provider_failures[$provider])) {
                $errors[] = $this->provider_label($provider) . ': skipped after previous failure - ' . $this->provider_failures[$provider];
                continue;
            }

            try {
                $started = microtime(true);
                $json = $this->provider_json($provider, $instructions, $input, $schema, $schema_name);
                $this->record_api_diagnostic($provider, true, 'JSON OK', microtime(true) - $started, LinguaRank_AI_Modules::estimate_tokens($instructions . "\n" . $input . "\n" . wp_json_encode($json, JSON_UNESCAPED_UNICODE)));
                $this->record_log('success', $this->t('provider_returned_json', array($this->provider_label($provider))));
                return $json;
            } catch (Exception $exception) {
                $this->record_api_diagnostic($provider, false, $exception->getMessage(), isset($started) ? microtime(true) - $started : 0, LinguaRank_AI_Modules::estimate_tokens($instructions . "\n" . $input));
                $errors[] = $this->provider_label($provider) . ': ' . $exception->getMessage();
                $this->record_log('error', $this->t('provider_json_fallback', array($this->provider_label($provider), $exception->getMessage())));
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
        $raw = $this->strip_code_fences($this->provider_text($provider, $json_instructions, $input));
        $json = json_decode($raw, true);

        if (!is_array($json)) {
            throw new RuntimeException(esc_html($this->provider_label($provider)) . ' returned invalid JSON.');
        }

        return $json;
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

    private function cleanup_translation_memory() {
        LinguaRank_AI_Memory_Store::cleanup(self::memory_table_name(), 5000);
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
            ->using_temperature((float) $this->option('temperature', 0.2));

        if ($preferences === null) {
            $preferences = $this->wordpress_ai_model_preferences();
        }
        if ($preferences) {
            $builder = $builder->using_model_preference(...$preferences);
        }

        return $builder;
    }

    private function wordpress_ai_connector_configured() {
        if (!function_exists('wp_ai_client_prompt')) {
            return false;
        }

        $active_plugins = (array) get_option('active_plugins', array());
        if (is_multisite()) {
            $active_plugins = array_merge($active_plugins, array_keys((array) get_site_option('active_sitewide_plugins', array())));
        }
        foreach ($active_plugins as $plugin_file) {
            $directory = dirname((string) $plugin_file);
            if (strpos($directory, 'ai-provider-for-') !== 0) {
                continue;
            }

            $provider = sanitize_key(substr($directory, strlen('ai-provider-for-')));
            if ($provider === '') {
                continue;
            }
            $provider_key = str_replace('-', '_', $provider);
            $constant_name = strtoupper($provider_key) . '_API_KEY';
            $environment_value = getenv($constant_name);
            if ((defined($constant_name) && trim((string) constant($constant_name)) !== '') || ($environment_value !== false && trim((string) $environment_value) !== '')) {
                return true;
            }
            if (trim((string) get_option('connectors_ai_' . $provider_key . '_api_key', '')) !== '') {
                return true;
            }
        }

        return false;
    }

    private function wordpress_ai_text_supported() {
        if (!function_exists('wp_ai_client_prompt')) {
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
        if (!function_exists('wp_ai_client_prompt')) {
            throw new RuntimeException('WordPress AI Client is unavailable. Use WordPress 7.0+ with a configured AI connector, or choose a direct fallback provider.');
        }

        $prompt = trim((string) $instructions) . "\n\n" . trim((string) $input);
        $preferences = $this->wordpress_ai_model_preferences();
        $preference_sets = array(array(), $preferences);
        if (count($preferences) > 1) {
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

        $response = $this->raw_json_post($this->option('deepseek_endpoint', self::defaults()['deepseek_endpoint']), array(
            'Authorization' => 'Bearer ' . $api_key,
            'Content-Type' => 'application/json',
        ), $body);

        $code = absint($response['code'] ?? 0);
        $data = json_decode((string) ($response['body'] ?? ''), true);
        if ($code < 200 || $code >= 300) {
            $message = is_array($data) ? (string) ($data['error']['message'] ?? ('DeepSeek API HTTP ' . $code)) : ('DeepSeek API HTTP ' . $code);
            throw new RuntimeException(esc_html((string) $message));
        }

        $text = $data['choices'][0]['message']['content'] ?? '';
        if (!is_string($text) || trim($text) === '') {
            throw new RuntimeException('DeepSeek API response did not contain message content.');
        }

        return $text;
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

        $response = $this->raw_json_post($this->option('openrouter_endpoint', self::defaults()['openrouter_endpoint']), $headers, $body);
        $code = absint($response['code'] ?? 0);
        $data = json_decode((string) ($response['body'] ?? ''), true);
        if ($code < 200 || $code >= 300) {
            $message = is_array($data) ? (string) ($data['error']['message'] ?? ('OpenRouter API HTTP ' . $code)) : ('OpenRouter API HTTP ' . $code);
            throw new RuntimeException(esc_html((string) $message));
        }

        $text = $data['choices'][0]['message']['content'] ?? '';
        if (!is_string($text) || trim($text) === '') {
            throw new RuntimeException('OpenRouter API response did not contain message content.');
        }

        return $text;
    }

    private function custom_provider_text($instructions, $input) {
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
        if ($api_key !== '') {
            $headers['Authorization'] = 'Bearer ' . $api_key;
        }
        $response = $this->raw_json_post(
            $this->option('custom_provider_endpoint', self::defaults()['custom_provider_endpoint']),
            $headers,
            $body,
            'custom'
        );
        $code = absint($response['code'] ?? 0);
        $data = json_decode((string) ($response['body'] ?? ''), true);
        if ($code < 200 || $code >= 300) {
            $message = is_array($data) ? (string) ($data['error']['message'] ?? ('OpenAI-compatible endpoint HTTP ' . $code)) : ('OpenAI-compatible endpoint HTTP ' . $code);
            throw new RuntimeException(esc_html($message));
        }
        $text = $data['choices'][0]['message']['content'] ?? '';
        if (!is_string($text) || trim($text) === '') {
            throw new RuntimeException('OpenAI-compatible endpoint did not return message content.');
        }

        return $text;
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
        if (!$this->is_allowed_api_endpoint($url, $provider)) {
            throw new RuntimeException('Unsafe API endpoint blocked. Use a public HTTPS API URL.');
        }

        $headers = $this->clean_http_headers($headers);
        $json = wp_json_encode($body, JSON_UNESCAPED_UNICODE);
        if (!is_string($json) || $json === '') {
            throw new RuntimeException('Could not encode API request body.');
        }

        $response = wp_remote_post($url, array(
            'headers' => $headers,
            'timeout' => absint($this->option('timeout', 120)),
            'body' => $json,
            'redirection' => $provider === 'custom' ? 0 : 2,
            'sslverify' => true,
            'reject_unsafe_urls' => $provider !== 'custom' || !in_array(strtolower((string) wp_parse_url($url, PHP_URL_HOST)), array('localhost', '127.0.0.1', '::1'), true),
        ));

        if (!is_wp_error($response)) {
            return array(
                'code' => wp_remote_retrieve_response_code($response),
                'body' => wp_remote_retrieve_body($response),
            );
        }

        throw new RuntimeException(esc_html($response->get_error_message()));
    }

}
