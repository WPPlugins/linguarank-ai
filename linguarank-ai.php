<?php
/**
 * Plugin Name: LinguaRank AI
 * Description: AI translation and SEO localization for Polylang, Gutenberg, Elementor, and ACF, with provider fallback.
 * Version: 1.2.6
 * Author: irbiscss
 * Author URI: https://profiles.wordpress.org/irbiscss/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 7.0
 * Requires PHP: 7.4
 * Requires Plugins: polylang
 * Text Domain: linguarank-ai
 * Domain Path: /languages
 */

if (!defined('ABSPATH')) {
    exit;
}

define('LINGUARANK_AI_VERSION', '1.2.6');
define('LINGUARANK_AI_PLUGIN_FILE', __FILE__);
define('LINGUARANK_AI_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('LINGUARANK_AI_PLUGIN_URL', plugin_dir_url(__FILE__));

require_once LINGUARANK_AI_PLUGIN_DIR . 'includes/bootstrap.php';

final class LinguaRank_AI_Plugin {
    use LinguaRank_AI_Content_Adapters_Trait;
    use LinguaRank_AI_Translation_Core_Trait;
    use LinguaRank_AI_Providers_Trait;
    use LinguaRank_AI_Admin_Features_Trait;

    const OPTION_KEY = 'linguarank_ai_options';
    const CRON_HOOK = 'linguarank_ai_translate_post_event';
    const REVIEW_CRON_HOOK = 'linguarank_ai_review_batch_event';
    const REVIEW_QUEUE_KEY = 'linguarank_ai_review_batch_state';
    const WORKER_LOCK_KEY = 'linguarank_ai_worker_lock';
    const WORKER_COOLDOWN_KEY = 'linguarank_ai_worker_cooldown';
    const MEMORY_INDEX_KEY = 'linguarank_ai_translation_memory_index';
    const LOG_KEY = 'linguarank_ai_recent_log';
    const USAGE_KEY = 'linguarank_ai_usage_stats';
    const DIAGNOSTICS_KEY = 'linguarank_ai_api_diagnostics';
    const JOB_META_KEY = '_linguarank_ai_translation_job_state';
    const QA_META_KEY = '_linguarank_ai_quality_report';
    const MEMORY_PROMPT_VERSION = '2026-08-02-v12';
    const OLLAMA_EXAMPLE_ENDPOINT = 'http://127.0.0.1:11434/v1/chat/completions';
    const REJECTED_ENDPOINT_TRANSIENT = 'linguarank_ai_rejected_endpoint_';

    private static $instance = null;
    private $options = array();
    private $rendering_translation = false;
    private $provider_failures = array();
    private $acf_field_cache = array();
    private $dashboard_query_info = array();
    private $dashboard_rendering = false;
    private $dashboard_status_cache = array();
    private $dashboard_review_cache = null;
    private $segment_request_stats = array();

    public static function instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Translate a reader-facing string for a trusted extension module.
     */
    public function translate_extension_text($text, $source_language, $target_language, $context = 'extension text') {
        return $this->translate_plain_text((string) $text, sanitize_key($source_language), sanitize_key($target_language), sanitize_text_field($context));
    }

    private function __construct() {
        $this->maybe_upgrade();
        $this->options = $this->get_options();

        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_assets'));

        add_action('admin_menu', array($this, 'add_settings_page'));
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_notices', array($this, 'admin_notices'));
        add_action('add_meta_boxes', array($this, 'add_meta_box'));
        add_action('admin_post_linguarank_ai_generate_translations', array($this, 'handle_generate_translations'));
        add_action('admin_post_linguarank_ai_clear_translations', array($this, 'handle_clear_translations'));
        add_action('admin_post_linguarank_ai_export_settings', array($this, 'handle_export_settings'));
        add_action('admin_post_linguarank_ai_import_settings', array($this, 'handle_import_settings'));
        add_action('admin_post_linguarank_ai_export_glossary', array($this, 'handle_export_glossary'));
        add_action('admin_post_linguarank_ai_import_glossary', array($this, 'handle_import_glossary'));
        add_action('admin_post_linguarank_ai_export_diagnostics', array($this, 'handle_export_diagnostics'));
        add_action('wp_ajax_linguarank_ai_generate_post_translations', array($this, 'ajax_generate_post_translations'));
        add_action('wp_ajax_linguarank_ai_retry_failed_translations', array($this, 'ajax_retry_failed_translations'));
        add_action('wp_ajax_linguarank_ai_clear_post_translations', array($this, 'ajax_clear_post_translations'));
        add_action('wp_ajax_linguarank_ai_clear_translation_memory', array($this, 'ajax_clear_translation_memory'));
        add_action('wp_ajax_linguarank_ai_test_openai_connection', array($this, 'ajax_test_openai_connection'));
        add_action('wp_ajax_linguarank_ai_test_provider_connection', array($this, 'ajax_test_provider_connection'));
        add_action('wp_ajax_linguarank_ai_run_health_check', array($this, 'ajax_run_health_check'));
        add_action('wp_ajax_linguarank_ai_get_translation_progress', array($this, 'ajax_get_translation_progress'));
        add_action('wp_ajax_linguarank_ai_process_translation_job', array($this, 'ajax_process_translation_job'));
        add_action('wp_ajax_linguarank_ai_cancel_translation_job', array($this, 'ajax_cancel_translation_job'));
        add_action('wp_ajax_linguarank_ai_approve_translation_review', array($this, 'ajax_approve_translation_review'));
        add_action('wp_ajax_linguarank_ai_mark_translation_needs_work', array($this, 'ajax_mark_translation_needs_work'));
        add_action('wp_ajax_linguarank_ai_restore_translation_snapshot', array($this, 'ajax_restore_translation_snapshot'));
        add_action('wp_ajax_linguarank_ai_benchmark_providers', array($this, 'ajax_benchmark_providers'));
        add_action('wp_ajax_linguarank_ai_translate_polylang_strings', array($this, 'ajax_translate_polylang_strings'));
        add_action('wp_ajax_linguarank_ai_estimate_translation', array($this, 'ajax_estimate_translation'));
        add_action('wp_ajax_linguarank_ai_assign_reviewer', array($this, 'ajax_assign_reviewer'));
        add_action('wp_ajax_linguarank_ai_toggle_translation_lock', array($this, 'ajax_toggle_translation_lock'));
        add_action('wp_ajax_linguarank_ai_elementor_matrix', array($this, 'ajax_elementor_matrix'));

        add_action('save_post', array($this, 'save_post_meta'), 10, 3);
        add_action('save_post', array($this, 'schedule_translation_on_save'), 20, 3);
        add_action(self::CRON_HOOK, array($this, 'translate_post_event'), 10, 2);
        add_action(self::REVIEW_CRON_HOOK, array($this, 'process_review_marking_batch'));

        if (get_option(self::REVIEW_QUEUE_KEY, array()) && !wp_next_scheduled(self::REVIEW_CRON_HOOK)) {
            wp_schedule_single_event(time() + 10, self::REVIEW_CRON_HOOK);
        }
    }


    private function maybe_upgrade() {
        $options = get_option(self::OPTION_KEY, array());
        $needs_upgrade = !is_array($options)
            || (string) ($options['settings_version'] ?? '') !== LINGUARANK_AI_VERSION
            || !$this->translation_memory_table_exists();

        if (!$needs_upgrade) {
            return;
        }

        self::activate();
        // activate() stores the defaults on a fresh install; continue from what is stored now.
        $options = get_option(self::OPTION_KEY, array());
        if (is_array($options)) {
            $glossary = trim((string) ($options['glossary'] ?? ''));
            if ($glossary === '' || $glossary === trim(self::legacy_default_glossary())) {
                $options['glossary'] = self::default_glossary();
            }
            $options['settings_version'] = LINGUARANK_AI_VERSION;
            update_option(self::OPTION_KEY, $options, false);
        }
    }

    public static function defaults() {
        return array(
            'api_key' => '',
            'model' => 'gpt-5.4',
            'endpoint' => 'https://api.openai.com/v1/responses',
            'gemini_api_key' => '',
            'gemini_model' => 'gemini-3.6-flash',
            'gemini_endpoint' => 'https://generativelanguage.googleapis.com/v1beta/models',
            'deepseek_api_key' => '',
            'deepseek_model' => 'deepseek-v4-pro',
            'deepseek_endpoint' => 'https://api.deepseek.com/chat/completions',
            'openrouter_api_key' => '',
            'openrouter_model' => 'openai/gpt-5.4',
            'openrouter_endpoint' => 'https://openrouter.ai/api/v1/chat/completions',
            'custom_provider_enabled' => '0',
            'custom_provider_api_key' => '',
            'custom_provider_model' => 'qwen3:8b',
            'custom_provider_endpoint' => '',
            'provider_mode' => 'auto',
            'provider_fallback' => '1',
            'enabled_languages' => array('uk', 'ru', 'en', 'pl'),
            'custom_languages' => array(),
            'post_types' => array('post', 'page'),
            'auto_generate' => '1',
            'timeout' => 120,
            'temperature' => 0.2,
            'max_output_tokens' => 12000,
            'batch_size' => 10,
            'translation_mode' => 'full',
            'token_usage_mode' => 'balanced',
            'translation_memory' => '1',
            'translate_acf' => '1',
            'translate_elementor' => '1',
            'translate_custom_meta' => '0',
            'custom_meta_keys_text' => '',
            'translate_media_meta' => '1',
            'translate_woocommerce_meta' => '1',
            'translate_woocommerce_variations' => '1',
            'translate_polylang_strings' => '0',
            'review_required' => '1',
            'manual_edit_lock' => '1',
            'translated_post_status' => 'same',
            'auto_retranslate_glossary' => '0',
            'translate_reusable_blocks' => '1',
            'localize_internal_links' => '1',
            'translate_taxonomy_terms' => '1',
            'strict_provider_hosts' => '1',
            'glossary_preset' => 'crypto_tax',
            'glossary' => self::default_glossary(),
            'glossary_entries' => LinguaRank_AI_Glossary::defaults(),
            'cost_input_per_million' => 0,
            'cost_output_per_million' => 0,
            'cost_currency' => 'USD',
            'settings_version' => LINGUARANK_AI_VERSION,
        );
    }

    public static function memory_table_name() {
        global $wpdb;

        return $wpdb->prefix . 'linguarank_ai_translation_memory';
    }

    public static function activate() {
        $options = get_option(self::OPTION_KEY);
        if (!is_array($options)) {
            add_option(self::OPTION_KEY, self::defaults(), '', false);
        }

        self::install_roles();

        LinguaRank_AI_Memory_Store::install(self::memory_table_name());

        delete_option('linguarank_ai_show_welcome');
    }

    private static function install_roles() {
        foreach (array('administrator', 'editor') as $role_name) {
            $role = get_role($role_name);
            if ($role) {
                $role->add_cap('linguarank_ai_translate_posts');
                $role->add_cap('linguarank_ai_review_translations');
            }
        }

        if (!get_role('linguarank_translator')) {
            add_role('linguarank_translator', 'LinguaRank Translator', array(
                'read' => true,
                'edit_posts' => true,
                'edit_pages' => true,
                'edit_others_posts' => true,
                'edit_others_pages' => true,
                'edit_published_posts' => true,
                'edit_published_pages' => true,
                'upload_files' => true,
                'linguarank_ai_translate_posts' => true,
                'linguarank_ai_review_translations' => true,
            ));
        }

        $translator = get_role('linguarank_translator');
        if ($translator) {
            foreach (array('read', 'edit_posts', 'edit_pages', 'edit_others_posts', 'edit_others_pages', 'edit_published_posts', 'edit_published_pages', 'upload_files', 'linguarank_ai_translate_posts', 'linguarank_ai_review_translations') as $capability) {
                $translator->add_cap($capability);
            }
        }

    }

    private static function default_glossary() {
        return implode("\n", array(
            'Gutenberg: translate only visible human text inside headings, paragraphs, lists, captions, buttons, FAQ, answers, alt text, and readable block copy.',
            'Gutenberg: never change block comments, block names, nesting, order, HTML tags, class, id, href, src, data attributes, shortcodes, JSON keys, placeholders, tracking parameters, domains, emails, phone numbers, legal numbers, tax IDs, or technical identifiers.',
            'Gutenberg: return the same structure after translation. The translated page must pass WordPress block validation without recovery.',
            'Style: translate naturally for native speakers, not word by word. Use established equivalents when they exist and keep terms untranslated only when that is the accepted target-language form.',
            'Style: do not mix forms from different languages in one translation. Use the short hyphen - instead of an em dash.',
            'Style: correct obvious grammar or spelling mistakes from the source in the translated text while preserving meaning and facts.',
            'FOB/FOP/ФОП: choose the established legal/business form by target language and article context. Ukrainian/Russian usually ФОП; English usually sole proprietor or private entrepreneur; Polish usually jednoosobowa działalność gospodarcza or JDG.',
            'ESW/E-SW: preserve the official abbreviation when the source uses it. Expand or translate only when the article itself clearly defines the term.',
            'Diia City = Diia City unless a target language has a stable official spelling.',
            'Brands, product names, visa names, official programs, government bodies, legal, accounting, tax, crypto, immigration, and professional terms: use the established target-language form used by native speakers.',
            'SEO: adapt H1, Title, Meta Description, focus keyphrase, keywords, and URL for the target language search intent, not as a mechanical literal translation.',
            'SEO: Title should be about 50-60 characters, Meta Description about 150-160 characters, with up to 20 percent flexibility if natural language requires it.',
            'SEO: focus keyphrase must look like a real search query. URL must be short, Latin-only, lowercase, hyphen-separated, without years, numeric IDs, and filler words.',
            'SEO/text: use keywords in natural grammar, cases, endings, prepositions, and agreement. Do not force exact-match phrases when they sound unnatural.',
            'Output discipline: no explanations, intros, Markdown fences, or comments outside the requested translated value.',
        ));
    }

    private static function legacy_default_glossary() {
        return implode("\n", array(
            'Diia City = Diia City',
            'FOB/FOP/ФОП: choose the established form by target language and article context. Ukrainian/Russian usually ФОП; English usually sole proprietor or private entrepreneur; Polish usually jednoosobowa działalność gospodarcza or JDG.',
            'ESW/E-SW: preserve the official abbreviation when the source uses it. Expand or translate only when the article itself clearly defines the term.',
            'Brands, product names, visa names, official programs, government bodies, legal/accounting/tax terms: use the established target-language form used by native speakers.',
            'Do not translate URLs, domains, emails, phone numbers, CSS classes, IDs, shortcode names, tracking parameters, legal numbers, tax IDs, or placeholders.',
        ));
    }

    public static function languages() {
        return array(
            'uk' => array(
                'label' => 'Українська',
                'native' => 'Українська',
                'flag' => '',
                'flag_code' => 'ua',
                'hreflang' => 'uk',
                'target' => 'Ukrainian',
                'locale' => 'uk_UA',
            ),
            'ru' => array(
                'label' => 'Русский',
                'native' => 'Русский',
                'flag' => '',
                'flag_code' => 'ru',
                'hreflang' => 'ru',
                'target' => 'Russian',
                'locale' => 'ru_RU',
            ),
            'en' => array(
                'label' => 'English',
                'native' => 'English',
                'flag' => '',
                'flag_code' => 'us',
                'hreflang' => 'en',
                'target' => 'English',
                'locale' => 'en_US',
            ),
            'pl' => array(
                'label' => 'Polski',
                'native' => 'Polski',
                'flag' => '',
                'flag_code' => 'pl',
                'hreflang' => 'pl',
                'target' => 'Polish',
                'locale' => 'pl_PL',
            ),
        );
    }

    private function language_presets() {
        return array(
            'tr' => array('native' => 'Türkçe', 'target' => 'Turkish', 'locale' => 'tr_TR', 'flag_code' => 'tr'),
            'de' => array('native' => 'Deutsch', 'target' => 'German', 'locale' => 'de_DE', 'flag_code' => 'de'),
            'fr' => array('native' => 'Français', 'target' => 'French', 'locale' => 'fr_FR', 'flag_code' => 'fr'),
            'es' => array('native' => 'Español', 'target' => 'Spanish', 'locale' => 'es_ES', 'flag_code' => 'es'),
            'it' => array('native' => 'Italiano', 'target' => 'Italian', 'locale' => 'it_IT', 'flag_code' => 'it'),
            'pt' => array('native' => 'Português', 'target' => 'Portuguese', 'locale' => 'pt_PT', 'flag_code' => 'pt'),
            'pt-br' => array('native' => 'Português do Brasil', 'target' => 'Brazilian Portuguese', 'locale' => 'pt_BR', 'flag_code' => 'br'),
            'nl' => array('native' => 'Nederlands', 'target' => 'Dutch', 'locale' => 'nl_NL', 'flag_code' => 'nl'),
            'cs' => array('native' => 'Čeština', 'target' => 'Czech', 'locale' => 'cs_CZ', 'flag_code' => 'cz'),
            'sk' => array('native' => 'Slovenčina', 'target' => 'Slovak', 'locale' => 'sk_SK', 'flag_code' => 'sk'),
            'ro' => array('native' => 'Română', 'target' => 'Romanian', 'locale' => 'ro_RO', 'flag_code' => 'ro'),
            'bg' => array('native' => 'Български', 'target' => 'Bulgarian', 'locale' => 'bg_BG', 'flag_code' => 'bg'),
            'hu' => array('native' => 'Magyar', 'target' => 'Hungarian', 'locale' => 'hu_HU', 'flag_code' => 'hu'),
            'el' => array('native' => 'Ελληνικά', 'target' => 'Greek', 'locale' => 'el_GR', 'flag_code' => 'gr'),
            'ar' => array('native' => 'العربية', 'target' => 'Arabic', 'locale' => 'ar', 'flag_code' => 'sa'),
            'he' => array('native' => 'עברית', 'target' => 'Hebrew', 'locale' => 'he_IL', 'flag_code' => 'il'),
            'zh' => array('native' => '中文', 'target' => 'Chinese', 'locale' => 'zh_CN', 'flag_code' => 'cn'),
            'ja' => array('native' => '日本語', 'target' => 'Japanese', 'locale' => 'ja', 'flag_code' => 'jp'),
            'ko' => array('native' => '한국어', 'target' => 'Korean', 'locale' => 'ko_KR', 'flag_code' => 'kr'),
        );
    }

    private function language_target_name($code, $locale = '', $native = '') {
        $map = array(
            'af' => 'Afrikaans', 'am' => 'Amharic', 'ar' => 'Arabic', 'az' => 'Azerbaijani', 'be' => 'Belarusian',
            'bg' => 'Bulgarian', 'bn' => 'Bengali', 'bs' => 'Bosnian', 'ca' => 'Catalan', 'cs' => 'Czech',
            'cy' => 'Welsh', 'da' => 'Danish', 'de' => 'German', 'el' => 'Greek', 'en' => 'English',
            'es' => 'Spanish', 'et' => 'Estonian', 'eu' => 'Basque', 'fa' => 'Persian', 'fi' => 'Finnish',
            'fr' => 'French', 'ga' => 'Irish', 'gl' => 'Galician', 'he' => 'Hebrew', 'hi' => 'Hindi',
            'hr' => 'Croatian', 'hu' => 'Hungarian', 'hy' => 'Armenian', 'id' => 'Indonesian', 'is' => 'Icelandic',
            'it' => 'Italian', 'ja' => 'Japanese', 'ka' => 'Georgian', 'kk' => 'Kazakh', 'ko' => 'Korean',
            'lt' => 'Lithuanian', 'lv' => 'Latvian', 'mk' => 'Macedonian', 'ms' => 'Malay', 'nb' => 'Norwegian Bokmal',
            'nl' => 'Dutch', 'pl' => 'Polish', 'pt' => 'Portuguese', 'pt-br' => 'Brazilian Portuguese', 'ro' => 'Romanian',
            'ru' => 'Russian', 'sk' => 'Slovak', 'sl' => 'Slovenian', 'sq' => 'Albanian', 'sr' => 'Serbian',
            'sv' => 'Swedish', 'sw' => 'Swahili', 'th' => 'Thai', 'tr' => 'Turkish', 'uk' => 'Ukrainian',
            'ur' => 'Urdu', 'vi' => 'Vietnamese', 'zh' => 'Chinese', 'zh-cn' => 'Simplified Chinese', 'zh-tw' => 'Traditional Chinese',
        );

        $code = $this->normalize_language_code($code);
        if (isset($map[$code])) {
            return $map[$code];
        }

        $primary = strtok($code, '-');
        if ($primary && isset($map[$primary])) {
            return $map[$primary];
        }

        if (class_exists('Locale') && $locale) {
            $display = Locale::getDisplayLanguage(str_replace('-', '_', (string) $locale), 'en');
            if (is_string($display) && trim($display) !== '') {
                return ucfirst(trim($display));
            }
        }

        return $native ? $native : strtoupper($code);
    }

    private function language_flag_country_code($code, $info = array()) {
        $code = $this->normalize_language_code($code);
        $info = is_array($info) ? $info : array();
        $country_map = array(
            'ar' => 'sa',
            'cs' => 'cz',
            'el' => 'gr',
            'en' => 'us',
            'he' => 'il',
            'ja' => 'jp',
            'ko' => 'kr',
            'uk' => 'ua',
            'vi' => 'vn',
            'zh' => 'cn',
            'zh-cn' => 'cn',
            'zh-tw' => 'tw',
        );

        if (isset($country_map[$code])) {
            return $country_map[$code];
        }

        $flag_code = strtolower(preg_replace('/[^a-z]/', '', (string) ($info['flag_code'] ?? '')));
        if (strlen($flag_code) === 2) {
            return $flag_code;
        }

        $locale = str_replace('-', '_', (string) ($info['locale'] ?? ''));
        if (preg_match('/_([A-Za-z]{2})$/', $locale, $matches)) {
            return strtolower($matches[1]);
        }

        $primary = strtolower((string) strtok($code, '-'));
        return strlen($primary) === 2 ? $primary : '';
    }

    private function language_flag_url($code, $info = array()) {
        $code = $this->normalize_language_code($code);

        // Polylang knows the flag of each configured language (en_US -> us, en_GB -> gb). Polylang 3.x ships SVG
        // flags in vendor/wpsyntex/flags and returns data: URIs that wp_kses would strip, so use the file URL.
        if (function_exists('PLL') && defined('POLYLANG_DIR')) {
            $polylang = PLL();
            $language = is_object($polylang) && isset($polylang->model) && is_object($polylang->model) && method_exists($polylang->model, 'get_language') ? $polylang->model->get_language($code) : null;
            $flag_code = is_object($language) ? sanitize_key((string) ($language->flag_code ?? '')) : '';
            if ($flag_code !== '') {
                foreach (array('vendor/wpsyntex/flags/' . $flag_code . '.svg', 'flags/' . $flag_code . '.png') as $relative) {
                    if (is_readable(trailingslashit(POLYLANG_DIR) . $relative)) {
                        return esc_url_raw(plugins_url($relative, trailingslashit(POLYLANG_DIR) . 'polylang.php'));
                    }
                }
            }
        }

        if (function_exists('PLL')) {
            $polylang = PLL();
            if (is_object($polylang) && isset($polylang->model) && is_object($polylang->model) && method_exists($polylang->model, 'get_language')) {
                $language = $polylang->model->get_language($code);
                if (is_object($language)) {
                    if (method_exists($language, 'get_display_flag_url')) {
                        $flag_url = (string) $language->get_display_flag_url();
                    } else {
                        $flag_url = (string) ($language->flag_url ?? '');
                    }
                    if ($flag_url !== '') {
                        return esc_url_raw($flag_url);
                    }
                }
            }
        }

        $country_code = $this->language_flag_country_code($code, $info);
        if ($country_code !== '' && defined('POLYLANG_DIR')) {
            foreach (array('vendor/wpsyntex/flags/' . $country_code . '.svg', 'flags/' . $country_code . '.png') as $relative) {
                if (is_readable(trailingslashit(POLYLANG_DIR) . $relative)) {
                    return esc_url_raw(plugins_url($relative, trailingslashit(POLYLANG_DIR) . 'polylang.php'));
                }
            }
        }

        return '';
    }

    private function render_language_flag($code, $info = array(), $class = '') {
        $info = is_array($info) ? $info : array();
        $name = trim((string) ($info['native'] ?? $info['label'] ?? strtoupper((string) $code)));
        $flag_url = $this->language_flag_url($code, $info);
        $classes = trim('linguarank-ai-flag-image ' . sanitize_html_class($class));

        if ($flag_url === '') {
            return '<span class="linguarank-ai-flag-image is-placeholder" role="img" aria-label="' . esc_attr($name) . '"></span>';
        }

        return '<img class="' . esc_attr($classes) . '" src="' . esc_url($flag_url) . '" alt="' . esc_attr($name) . '" width="24" height="16" loading="lazy" decoding="async">';
    }

    private function render_language_inline($code, $info = array(), $show_name = true, $class = '') {
        $info = is_array($info) ? $info : array();
        $name = trim((string) ($info['native'] ?? $info['label'] ?? strtoupper((string) $code)));
        $classes = trim('linguarank-ai-inline-language ' . sanitize_html_class($class));
        $html = '<span class="' . esc_attr($classes) . '">' . $this->render_language_flag($code, $info);
        if ($show_name) {
            $html .= '<span>' . esc_html($name) . '</span>';
        }
        return $html . '</span>';
    }

    private function language_info_from_preset($code, $preset) {
        $code = $this->normalize_language_code($code);
        $preset = is_array($preset) ? $preset : array();
        $locale = trim((string) ($preset['locale'] ?? str_replace('-', '_', $code)));
        $native = trim((string) ($preset['native'] ?? $preset['name'] ?? strtoupper($code)));
        $target = trim((string) ($preset['target'] ?? $this->language_target_name($code, $locale, $native)));
        $flag_code = strtolower(trim((string) ($preset['flag_code'] ?? '')));
        if ($flag_code === '' && !empty($preset['flag']) && preg_match('/^[a-z]{2,5}$/i', (string) $preset['flag'])) {
            $flag_code = strtolower((string) $preset['flag']);
        }

        if ($flag_code === '') {
            $flag_code = $this->language_flag_country_code($code, array('locale' => $locale));
        }

        return array(
            'label' => sanitize_text_field($native),
            'native' => sanitize_text_field($native),
            'flag' => '',
            'flag_code' => sanitize_key($flag_code),
            'hreflang' => sanitize_text_field(str_replace('_', '-', $preset['hreflang'] ?? $code)),
            'target' => sanitize_text_field($target),
            'locale' => sanitize_text_field($locale),
            'rtl' => !empty($preset['rtl']) || (isset($preset['dir']) && strtolower((string) $preset['dir']) === 'rtl'),
        );
    }

    private function language_preset_catalog($custom_languages = array()) {
        $catalog = array();
        foreach ($this->language_presets() as $code => $preset) {
            $code = $this->normalize_language_code($code);
            if ($code) {
                $catalog[$code] = $this->language_info_from_preset($code, $preset);
            }
        }

        $polylang_languages_file = defined('POLYLANG_DIR') ? POLYLANG_DIR . '/src/settings/languages.php' : '';
        if ($polylang_languages_file && is_readable($polylang_languages_file)) {
            $polylang_languages = include $polylang_languages_file;
            if (is_array($polylang_languages)) {
                foreach ($polylang_languages as $slug => $language) {
                    if (!is_array($language) || empty($language['locale']) || empty($language['name'])) {
                        continue;
                    }

                    $code = $this->normalize_language_code($slug);
                    if (!$code) {
                        continue;
                    }

                    $existing = $catalog[$code] ?? array();
                    $catalog[$code] = $this->language_info_from_preset($code, array_merge($language, $existing, array(
                        'native' => $existing['native'] ?? $language['name'],
                        'target' => $existing['target'] ?? $this->language_target_name($code, $language['locale'], $language['name']),
                        'flag_code' => $existing['flag_code'] ?? ($language['flag'] ?? ''),
                    )));
                }
            }
        }

        foreach ($this->clean_custom_languages($custom_languages) as $code => $info) {
            $catalog[$code] = $this->language_info_from_preset($code, $info);
        }

        uasort($catalog, function ($left, $right) {
            return strnatcasecmp((string) ($left['native'] ?? ''), (string) ($right['native'] ?? ''));
        });

        return $catalog;
    }

    private function custom_languages_from_codes($codes) {
        $codes = is_array($codes) ? $codes : array();
        $base_codes = array_keys(self::languages());
        $catalog = $this->language_preset_catalog();
        $items = array();

        foreach ($codes as $code) {
            $code = $this->normalize_language_code($code);
            if ($code === '' || in_array($code, $base_codes, true) || empty($catalog[$code])) {
                continue;
            }

            $items[$code] = $this->language_info_from_preset($code, $catalog[$code]);
        }

        return $items;
    }

    private function polylang_flag_code_for_language($code, $info) {
        $flag_code = sanitize_key($info['flag_code'] ?? '');
        if ($flag_code !== '') {
            return $flag_code;
        }

        $locale = (string) ($info['locale'] ?? '');
        if (preg_match('/[_-]([A-Z]{2})$/', $locale, $matches)) {
            return strtolower($matches[1]);
        }

        return preg_match('/^[a-z]{2}$/', $code) ? $code : '';
    }

    private function add_polylang_language($code, $info, $term_group) {
        if (!function_exists('PLL') || !is_object(PLL()) || empty(PLL()->model)) {
            return new WP_Error('linguarank_ai_polylang_unavailable', 'Polylang model is unavailable.');
        }

        $args = array(
            'name' => sanitize_text_field($info['native'] ?? strtoupper($code)),
            'slug' => sanitize_key($code),
            'locale' => sanitize_text_field($info['locale'] ?? str_replace('-', '_', $code)),
            'rtl' => !empty($info['rtl']),
            'term_group' => absint($term_group),
        );

        $flag = $this->polylang_flag_code_for_language($code, $info);
        if ($flag) {
            $args['flag'] = $flag;
        }

        $result = PLL()->model->add_language($args);
        if (is_wp_error($result) && !empty($args['flag'])) {
            unset($args['flag']);
            $result = PLL()->model->add_language($args);
        }

        return $result;
    }

    private function ensure_polylang_languages($custom_languages) {
        if (!$custom_languages || !$this->polylang_active() || !function_exists('PLL')) {
            return;
        }

        $existing = $this->raw_polylang_language_codes();
        $term_group = count($existing);
        foreach ($custom_languages as $code => $info) {
            $code = $this->normalize_language_code($code);
            if ($code === '' || in_array($code, $existing, true)) {
                continue;
            }

            $result = $this->add_polylang_language($code, $info, ++$term_group);
            if (is_wp_error($result)) {
                if (function_exists('add_settings_error')) {
                    add_settings_error(self::OPTION_KEY, 'linguarank_ai_polylang_language_' . $code, $this->t('language_add_failed', array(strtoupper($code), $result->get_error_message())), 'error');
                }
                continue;
            }

            $existing[] = $code;
            if (function_exists('add_settings_error')) {
                add_settings_error(self::OPTION_KEY, 'linguarank_ai_polylang_language_' . $code, $this->t('language_added_polylang', array($info['native'] ?? strtoupper($code))), 'updated');
            }
        }
    }

    private function normalize_language_code($code) {
        $code = strtolower(trim((string) $code));
        $code = str_replace('_', '-', $code);
        $code = preg_replace('/[^a-z0-9\-]/', '', $code);

        return preg_match('/^[a-z][a-z0-9\-]{1,15}$/', $code) ? $code : '';
    }

    private function clean_custom_languages($value) {
        $base_codes = array_keys(self::languages());
        $presets = $this->language_presets();
        $items = array();

        if (is_string($value)) {
            $lines = preg_split('/\R/u', $value) ?: array();
            foreach ($lines as $line) {
                $line = trim(wp_strip_all_tags((string) $line));
                if ($line === '' || strpos($line, '#') === 0) {
                    continue;
                }

                $parts = preg_split('/\s*[|;]\s*/u', $line);
                if (!$parts || count($parts) === 1) {
                    $parts = preg_split('/\s*=\s*/u', $line);
                }

                $code = $this->normalize_language_code($parts[0] ?? '');
                if ($code === '' || in_array($code, $base_codes, true)) {
                    continue;
                }

                $preset = $presets[$code] ?? array();
                $native = trim((string) ($parts[1] ?? ($preset['native'] ?? strtoupper($code))));
                $target = trim((string) ($parts[2] ?? ($preset['target'] ?? $native)));
                $locale = trim((string) ($parts[3] ?? ($preset['locale'] ?? str_replace('-', '_', $code))));
                $flag_code = sanitize_key($parts[4] ?? ($preset['flag_code'] ?? ''));
                if ($flag_code === '') {
                    $flag_code = $this->language_flag_country_code($code, array('locale' => $locale));
                }

                $items[$code] = array(
                    'label' => sanitize_text_field($native),
                    'native' => sanitize_text_field($native),
                    'flag' => '',
                    'flag_code' => sanitize_key($flag_code),
                    'hreflang' => sanitize_text_field(str_replace('_', '-', $code)),
                    'target' => sanitize_text_field($target),
                    'locale' => sanitize_text_field($locale),
                );
            }

            return $items;
        }

        if (!is_array($value)) {
            return array();
        }

        foreach ($value as $code => $info) {
            if (is_array($info)) {
                $code = $this->normalize_language_code($code);
                if ($code === '' || in_array($code, $base_codes, true)) {
                    continue;
                }

                $preset = $presets[$code] ?? array();
                $native = trim((string) ($info['native'] ?? $info['label'] ?? $preset['native'] ?? strtoupper($code)));
                $target = trim((string) ($info['target'] ?? $preset['target'] ?? $native));
                $locale = trim((string) ($info['locale'] ?? $preset['locale'] ?? str_replace('-', '_', $code)));
                $flag_code = sanitize_key($info['flag_code'] ?? $preset['flag_code'] ?? '');
                if ($flag_code === '' && !empty($info['flag']) && preg_match('/^[a-z]{2,5}$/i', (string) $info['flag'])) {
                    $flag_code = sanitize_key($info['flag']);
                }
                if ($flag_code === '') {
                    $flag_code = $this->language_flag_country_code($code, array('locale' => $locale));
                }

                $items[$code] = array(
                    'label' => sanitize_text_field($native),
                    'native' => sanitize_text_field($native),
                    'flag' => '',
                    'flag_code' => sanitize_key($flag_code),
                    'hreflang' => sanitize_text_field($info['hreflang'] ?? str_replace('_', '-', $code)),
                    'target' => sanitize_text_field($target),
                    'locale' => sanitize_text_field($locale),
                );
            }
        }

        return $items;
    }

    private function languages_config($custom_languages = null) {
        $languages = self::languages();
        $custom_languages = $custom_languages === null ? ($this->options['custom_languages'] ?? array()) : $custom_languages;

        foreach ($this->clean_custom_languages($custom_languages) as $code => $info) {
            $languages[$code] = $info;
        }

        $polylang_codes = $this->raw_polylang_language_codes();
        if ($polylang_codes) {
            $catalog = $this->language_preset_catalog($custom_languages);
            foreach ($polylang_codes as $code) {
                $preset = $catalog[$code] ?? ($languages[$code] ?? array());
                $language = $this->polylang_language_object($code);
                if (is_object($language)) {
                    $preset = array_merge($preset, array(
                        'native' => isset($language->name) ? (string) $language->name : ($preset['native'] ?? strtoupper($code)),
                        'locale' => isset($language->locale) ? (string) $language->locale : ($preset['locale'] ?? str_replace('-', '_', $code)),
                        'flag_code' => isset($language->flag_code) ? (string) $language->flag_code : ($preset['flag_code'] ?? ''),
                        'rtl' => !empty($language->is_rtl),
                    ));
                }

                $languages[$code] = $this->language_info_from_preset($code, $preset);
            }
        }

        return $languages;
    }

    private function custom_languages_text($custom_languages = null) {
        $lines = array();
        foreach ($this->clean_custom_languages($custom_languages === null ? $this->option('custom_languages', array()) : $custom_languages) as $code => $info) {
            $lines[] = implode(' | ', array(
                $code,
                $info['native'] ?? strtoupper($code),
                $info['target'] ?? ($info['native'] ?? strtoupper($code)),
                $info['locale'] ?? str_replace('-', '_', $code),
                $info['flag_code'] ?? $this->language_flag_country_code($code, $info),
            ));
        }

        return implode("\n", $lines);
    }

    private function language_codes($custom_languages = null) {
        return array_keys($this->languages_config($custom_languages));
    }

    public function get_options() {
        $saved = get_option(self::OPTION_KEY, array());
        if (!is_array($saved)) {
            $saved = array();
        }

        $options = wp_parse_args($saved, self::defaults());
        foreach ($this->api_key_constants() as $option_key => $constant_name) {
            $options[$option_key] = $this->unprotect_api_key((string) ($options[$option_key] ?? ''));
            if (defined($constant_name) && trim((string) constant($constant_name)) !== '') {
                $options[$option_key] = trim((string) constant($constant_name));
            }
        }
        $options['custom_languages'] = $this->clean_custom_languages($options['custom_languages'] ?? array());
        $options['enabled_languages'] = $this->clean_languages($options['enabled_languages'], $options['custom_languages']);
        $options['provider_mode'] = $this->sanitize_provider_mode($options['provider_mode'] ?? 'auto');
        if (empty($saved['settings_version']) && !in_array('uk', $options['enabled_languages'], true)) {
            array_unshift($options['enabled_languages'], 'uk');
            $options['enabled_languages'] = $this->clean_languages($options['enabled_languages'], $options['custom_languages']);
        }
        $options['post_types'] = $this->clean_post_types($options['post_types']);
        $options['batch_size'] = min(20, max(1, absint($options['batch_size'] ?? 10)));
        $options['translation_mode'] = $this->sanitize_translation_mode($options['translation_mode'] ?? 'full');
        $options['token_usage_mode'] = $this->sanitize_token_usage_mode($options['token_usage_mode'] ?? 'balanced');
        $options['translation_memory'] = !empty($options['translation_memory']) ? '1' : '0';
        $options['translate_acf'] = !empty($options['translate_acf']) ? '1' : '0';
        $options['translate_elementor'] = !empty($options['translate_elementor']) ? '1' : '0';
        $options['translate_custom_meta'] = !empty($options['translate_custom_meta']) ? '1' : '0';
        $options['custom_meta_keys_text'] = LinguaRank_AI_Modules::normalize_meta_keys_text($options['custom_meta_keys_text'] ?? '');
        $options['translate_media_meta'] = !empty($options['translate_media_meta']) ? '1' : '0';
        $options['translate_woocommerce_meta'] = !empty($options['translate_woocommerce_meta']) ? '1' : '0';
        $options['translate_woocommerce_variations'] = !empty($options['translate_woocommerce_variations']) ? '1' : '0';
        $options['translate_polylang_strings'] = !empty($options['translate_polylang_strings']) ? '1' : '0';
        $options['review_required'] = !empty($options['review_required']) ? '1' : '0';
        $options['manual_edit_lock'] = !empty($options['manual_edit_lock']) ? '1' : '0';
        $options['translated_post_status'] = $this->sanitize_translated_post_status($options['translated_post_status'] ?? 'same');
        $options['auto_retranslate_glossary'] = !empty($options['auto_retranslate_glossary']) ? '1' : '0';
        $options['translate_reusable_blocks'] = !empty($options['translate_reusable_blocks']) ? '1' : '0';
        $options['localize_internal_links'] = !empty($options['localize_internal_links']) ? '1' : '0';
        $options['translate_taxonomy_terms'] = !empty($options['translate_taxonomy_terms']) ? '1' : '0';
        $options['strict_provider_hosts'] = !empty($options['strict_provider_hosts']) ? '1' : '0';
        $options['glossary_preset'] = $this->sanitize_glossary_preset($options['glossary_preset'] ?? 'crypto_tax');
        $options['glossary'] = sanitize_textarea_field((string) ($options['glossary'] ?? ''));
        $options['glossary_entries'] = LinguaRank_AI_Glossary::sanitize_entries($options['glossary_entries'] ?? LinguaRank_AI_Glossary::defaults());
        $options['cost_input_per_million'] = max(0, (float) ($options['cost_input_per_million'] ?? 0));
        $options['cost_output_per_million'] = max(0, (float) ($options['cost_output_per_million'] ?? 0));
        $options['cost_currency'] = strtoupper(substr(sanitize_key((string) ($options['cost_currency'] ?? 'USD')), 0, 6));
        $options['custom_provider_enabled'] = !empty($options['custom_provider_enabled']) ? '1' : '0';
        $options['custom_provider_model'] = $this->sanitize_model_id($options['custom_provider_model'] ?? self::defaults()['custom_provider_model'], self::defaults()['custom_provider_model']);
        // The saved address is kept as saved. Reading settings must not depend on DNS or replace the address
        // with another server; the WordPress HTTP API checks the destination again when a request is sent.
        $options['custom_provider_endpoint'] = esc_url_raw(trim((string) ($options['custom_provider_endpoint'] ?? '')), array('http', 'https'));
        $options['model'] = $this->sanitize_model_choice('openai', $options['model'] ?? 'gpt-5.4', 'gpt-5.4');
        $options['gemini_model'] = $this->sanitize_model_choice('gemini', $options['gemini_model'] ?? self::defaults()['gemini_model'], self::defaults()['gemini_model']);
        $options['deepseek_model'] = $this->sanitize_model_choice('deepseek', $options['deepseek_model'] ?? self::defaults()['deepseek_model'], self::defaults()['deepseek_model']);
        $options['openrouter_model'] = $this->sanitize_model_choice('openrouter', $options['openrouter_model'] ?? self::defaults()['openrouter_model'], self::defaults()['openrouter_model']);
        $options['endpoint'] = $this->is_allowed_api_endpoint($options['endpoint'] ?? '', 'openai', $options['strict_provider_hosts']) ? esc_url_raw($options['endpoint']) : self::defaults()['endpoint'];
        $options['gemini_endpoint'] = $this->is_allowed_api_endpoint($options['gemini_endpoint'] ?? '', 'gemini', $options['strict_provider_hosts']) ? esc_url_raw($options['gemini_endpoint']) : self::defaults()['gemini_endpoint'];
        $options['deepseek_endpoint'] = $this->is_allowed_api_endpoint($options['deepseek_endpoint'] ?? '', 'deepseek', $options['strict_provider_hosts']) ? esc_url_raw($options['deepseek_endpoint']) : self::defaults()['deepseek_endpoint'];
        $options['openrouter_endpoint'] = $this->is_allowed_api_endpoint($options['openrouter_endpoint'] ?? '', 'openrouter', $options['strict_provider_hosts']) ? esc_url_raw($options['openrouter_endpoint']) : self::defaults()['openrouter_endpoint'];

        return $options;
    }

    private function option($key, $fallback = null) {
        $value = array_key_exists($key, $this->options) ? $this->options[$key] : $fallback;

        return apply_filters('linguarank_ai_option', $value, (string) $key, $fallback);
    }

    private function api_key_constants() {
        return array(
            'api_key' => 'LINGUARANK_AI_OPENAI_API_KEY',
            'gemini_api_key' => 'LINGUARANK_AI_GEMINI_API_KEY',
            'deepseek_api_key' => 'LINGUARANK_AI_DEEPSEEK_API_KEY',
            'openrouter_api_key' => 'LINGUARANK_AI_OPENROUTER_API_KEY',
            'custom_provider_api_key' => 'LINGUARANK_AI_CUSTOM_PROVIDER_API_KEY',
        );
    }

    private function api_key_cipher_key() {
        return LinguaRank_AI_Security::api_key_cipher_key();
    }

    private function protect_api_key($value) {
        return LinguaRank_AI_Security::protect_api_key($value);
    }

    private function unprotect_api_key($value) {
        return LinguaRank_AI_Security::unprotect_api_key($value);
    }

    private function model_choices($provider) {
        $choices = array(
            'openai' => array(
                'gpt-5.4' => 'GPT-5.4 - best quality',
                'gpt-5.4-mini' => 'GPT-5.4 Mini - balanced',
                'gpt-5.4-nano' => 'GPT-5.4 Nano - fastest',
                'gpt-5' => 'GPT-5 - stable fallback',
                'gpt-4.1' => 'GPT-4.1 - legacy fallback',
            ),
            'gemini' => array(
                'gemini-3.6-flash' => 'Gemini 3.6 Flash - default',
                'gemini-3.6-pro' => 'Gemini 3.6 Pro - quality',
                'gemini-flash-latest' => 'Gemini Flash latest',
                'gemini-2.5-flash' => 'Gemini 2.5 Flash',
                'gemini-2.5-pro' => 'Gemini 2.5 Pro',
                'gemini-2.5-flash-lite' => 'Gemini 2.5 Flash Lite',
            ),
            'deepseek' => array(
                'deepseek-v4-pro' => 'DeepSeek V4 Pro - default',
                'deepseek-chat' => 'DeepSeek Chat - stable',
                'deepseek-reasoner' => 'DeepSeek Reasoner - reasoning',
            ),
            'openrouter' => array(
                'openai/gpt-5.4' => 'OpenRouter: GPT-5.4 - quality',
                'openai/gpt-5.4-mini' => 'OpenRouter: GPT-5.4 Mini - balanced',
                'google/gemini-3.6-flash' => 'OpenRouter: Gemini 3.6 Flash',
                'deepseek/deepseek-chat' => 'OpenRouter: DeepSeek Chat',
                'anthropic/claude-sonnet-4.5' => 'OpenRouter: Claude Sonnet 4.5',
            ),
            'custom' => array(
                'qwen3:8b' => 'Ollama: Qwen 3 8B',
                'llama3.3' => 'Ollama: Llama 3.3',
                'mistral-small3.1' => 'Ollama: Mistral Small 3.1',
                'gemma3:12b' => 'Ollama: Gemma 3 12B',
            ),
        );

        $provider = sanitize_key($provider);
        $provider_choices = $choices[$provider] ?? array();

        return apply_filters('linguarank_ai_model_choices', $provider_choices, $provider);
    }

    private function sanitize_model_choice($provider, $model, $fallback) {
        $model = $this->sanitize_model_id($model, $fallback);
        $choices = $this->model_choices($provider);

        return isset($choices[$model]) ? $model : $fallback;
    }

    private function render_model_select($provider, $option_name, $selected) {
        $choices = $this->model_choices($provider);
        ob_start();
        ?>
        <select name="<?php echo esc_attr(self::OPTION_KEY); ?>[<?php echo esc_attr($option_name); ?>]" class="linguarank-ai-select">
            <?php foreach ($choices as $model => $label) : ?>
                <option value="<?php echo esc_attr($model); ?>" <?php selected($selected, $model); ?>>
                    <?php echo esc_html($label); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <?php
        return trim(ob_get_clean());
    }

    private function translatable_post_type_objects() {
        $post_types = get_post_types(array('public' => true), 'objects');
        unset($post_types['attachment']);

        return $post_types;
    }

    private function clean_languages($languages, $custom_languages = null) {
        $allowed = $this->language_codes($custom_languages);
        $languages = is_array($languages) ? $languages : array();
        $languages = array_values(array_intersect($allowed, array_map(array($this, 'normalize_language_code'), $languages)));

        return $languages;
    }

    private function clean_post_types($post_types) {
        $post_types = is_array($post_types) ? $post_types : array();
        $post_types = array_values(array_filter(array_map('sanitize_key', $post_types), 'post_type_exists'));
        $post_types = array_values(array_diff($post_types, array('attachment')));

        return $post_types ? $post_types : array('post', 'page');
    }

    private function sanitize_model_id($model, $fallback) {
        $model = sanitize_text_field(trim((string) $model));
        if ($model === '' || strlen($model) > 140 || !preg_match('/^[A-Za-z0-9._:\/+\-]+$/', $model)) {
            return $fallback;
        }

        return $model;
    }

    private function sanitize_api_endpoint($endpoint, $default, $label = 'API endpoint', $provider = '', $strict_provider_hosts = '1', $previous = '') {
        $endpoint = trim((string) $endpoint);
        $endpoint = $endpoint === '' ? $default : $endpoint;
        $previous = trim((string) $previous) !== '' ? (string) $previous : $default;
        $clean = esc_url_raw($endpoint, array('https'));
        $check_dns = untrailingslashit($clean) !== untrailingslashit($previous);
        $check = preg_match('#^[a-z][a-z0-9+.-]*://#i', $endpoint)
            ? LinguaRank_AI_Security::endpoint_check($clean !== '' ? $clean : $endpoint, $provider, $strict_provider_hosts, $check_dns)
            : array('syntax', '');

        if ($clean !== '' && $check[0] === '') {
            return $clean;
        }

        if (function_exists('add_settings_error')) {
            add_settings_error(
                self::OPTION_KEY,
                'linguarank_ai_invalid_endpoint_' . sanitize_key($label),
                $this->t('invalid_endpoint', array(sanitize_text_field($label))) . ' ' . $this->endpoint_problem_text($check[0], $endpoint) . ' ' . $this->t('endpoint_kept_previous'),
                'error'
            );
        }

        return $previous;
    }

    /**
     * Turn a base URL into the Chat Completions address without adding the path twice.
     * Returns array(url, note) where note explains an automatic change.
     */
    private function normalize_chat_completions_endpoint($url) {
        $url = trim((string) $url);
        $parts = wp_parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return array($url, '');
        }
        $path = (string) ($parts['path'] ?? '');
        $trimmed = rtrim($path, '/');
        if (preg_match('#/chat/completions$#i', $trimmed)) {
            return array($url, '');
        }
        if ($trimmed === '') {
            $suffix = '/v1/chat/completions';
        } elseif (preg_match('#/v1$#i', $trimmed)) {
            $suffix = '/chat/completions';
        } else {
            return array($url, '');
        }
        $new = strtolower((string) ($parts['scheme'] ?? 'https')) . '://' . (strpos((string) $parts['host'], ':') !== false && strpos((string) $parts['host'], '[') !== 0 ? '[' . $parts['host'] . ']' : $parts['host'])
            . (isset($parts['port']) ? ':' . (int) $parts['port'] : '')
            . $trimmed . $suffix
            . (isset($parts['query']) ? '?' . $parts['query'] : '');

        return array($new, $this->t('endpoint_path_added', array($suffix)));
    }

    /**
     * Validate the custom Chat Completions address. Invalid input keeps the previous configuration,
     * shows the reason near the field and keeps the typed address (without credentials) for correction.
     */
    private function sanitize_custom_endpoint($endpoint, $previous = '') {
        $typed = trim((string) $endpoint);
        $previous = (string) $previous;
        if ($typed === '') {
            return '';
        }

        list($normalized, $note) = $this->normalize_chat_completions_endpoint($typed);
        $clean = esc_url_raw($normalized, array('http', 'https'));
        $check_dns = untrailingslashit($clean) !== untrailingslashit($previous);
        $check = preg_match('#^[a-z][a-z0-9+.-]*://#i', $typed)
            ? LinguaRank_AI_Security::endpoint_check($clean !== '' ? $clean : $typed, 'custom', '0', $check_dns)
            : array('syntax', '');
        $user_id = function_exists('get_current_user_id') ? get_current_user_id() : 0;

        if ($clean !== '' && $check[0] === '') {
            delete_transient(self::REJECTED_ENDPOINT_TRANSIENT . $user_id);
            if ($note !== '' && function_exists('add_settings_error')) {
                add_settings_error(self::OPTION_KEY, 'linguarank_ai_custom_endpoint_normalized', $this->t('endpoint_saved_as', array(LinguaRank_AI_Security::strip_url_credentials($clean))) . ' ' . $note, 'info');
            }

            return $clean;
        }

        $message = $this->endpoint_problem_text($check[0], $typed);
        $message .= ' ' . ($previous !== '' ? $this->t('endpoint_kept_previous') : $this->t('endpoint_not_saved'));
        if ($user_id) {
            set_transient(self::REJECTED_ENDPOINT_TRANSIENT . $user_id, array(
                'input' => LinguaRank_AI_Security::strip_url_credentials($typed),
                'code' => $check[0],
                'message' => $message,
            ), 15 * MINUTE_IN_SECONDS);
        }
        if (function_exists('add_settings_error')) {
            add_settings_error(self::OPTION_KEY, 'linguarank_ai_invalid_custom_endpoint', $this->t('custom_provider_endpoint') . ': ' . $message, 'error');
        }

        return $previous;
    }

    /**
     * Plain-language reason for an endpoint_check() code.
     */
    private function endpoint_problem_text($code, $url = '') {
        $parts = wp_parse_url((string) $url);
        $port = is_array($parts) && isset($parts['port']) ? (string) $parts['port'] : '';
        $messages = array(
            'empty' => $this->t('endpoint_problem_empty'),
            'syntax' => $this->t('endpoint_problem_syntax'),
            'scheme' => $this->t('endpoint_problem_scheme'),
            'credentials' => $this->t('endpoint_problem_credentials'),
            'private_network' => $this->t('endpoint_problem_private'),
            'ipv6_literal' => $this->t('endpoint_problem_ipv6'),
            'port' => $this->t('endpoint_problem_port', array($port)),
            'dns' => $this->t('endpoint_problem_dns'),
            'host_not_allowed' => $this->t('endpoint_problem_host'),
        );

        return $messages[$code] ?? $this->t('custom_endpoint_invalid');
    }

    /**
     * Network-free endpoint check used when reading settings and before sending; the WordPress HTTP API
     * performs the DNS and port checks for public endpoints at send time.
     */
    private function is_allowed_api_endpoint($url, $provider = '', $strict_provider_hosts = null) {
        $provider = sanitize_key((string) $provider);
        $url = esc_url_raw(trim((string) $url), $provider === 'custom' ? array('http', 'https') : array('https'));
        if ($url === '') {
            return false;
        }
        if ($strict_provider_hosts === null) {
            $strict_provider_hosts = $this->option('strict_provider_hosts', '1');
        }

        return LinguaRank_AI_Security::endpoint_check($url, $provider, (string) $strict_provider_hosts, false)[0] === '';
    }

    private function is_provider_host_allowed($host, $provider = '') {
        $provider = sanitize_key($provider);
        $hosts = LinguaRank_AI_Security::provider_hosts($provider);
        $hosts = apply_filters('linguarank_ai_allowed_provider_hosts', $hosts, $provider);

        return LinguaRank_AI_Security::is_provider_host_allowed($host, $hosts);
    }

    private function is_private_api_host($host) {
        return LinguaRank_AI_Security::is_private_api_host($host);
    }

    public function sanitize_options($input) {
        $old = $this->get_options();
        $input = is_array($input) ? $input : array();
        $raw_input = $input;
        // Every form posts only its own fields; checkboxes post a hidden "0" first. A field that is not in
        // the request keeps its saved value, so saving one tab (or importing a partial file) never resets
        // the glossary, models or switches of another tab.
        $input = wp_parse_args($input, $old);
        foreach (array('api_key', 'gemini_api_key', 'deepseek_api_key', 'openrouter_api_key', 'custom_provider_api_key') as $key_name) {
            if (!empty($raw_input['remove_' . $key_name])) {
                $input[$key_name] = '';
                $old[$key_name] = '';
            }
        }

        $api_key = isset($input['api_key']) ? trim((string) $input['api_key']) : '';
        if ($api_key === '' && !empty($old['api_key'])) {
            $api_key = $old['api_key'];
        }

        $gemini_api_key = isset($input['gemini_api_key']) ? trim((string) $input['gemini_api_key']) : '';
        if ($gemini_api_key === '' && !empty($old['gemini_api_key'])) {
            $gemini_api_key = $old['gemini_api_key'];
        }

        $deepseek_api_key = isset($input['deepseek_api_key']) ? trim((string) $input['deepseek_api_key']) : '';
        if ($deepseek_api_key === '' && !empty($old['deepseek_api_key'])) {
            $deepseek_api_key = $old['deepseek_api_key'];
        }

        $openrouter_api_key = isset($input['openrouter_api_key']) ? trim((string) $input['openrouter_api_key']) : '';
        if ($openrouter_api_key === '' && !empty($old['openrouter_api_key'])) {
            $openrouter_api_key = $old['openrouter_api_key'];
        }

        $custom_provider_api_key = isset($input['custom_provider_api_key']) ? trim((string) $input['custom_provider_api_key']) : '';
        if ($custom_provider_api_key === '' && !empty($old['custom_provider_api_key'])) {
            $custom_provider_api_key = $old['custom_provider_api_key'];
        }

        $strict_provider_hosts = !empty($input['strict_provider_hosts']) ? '1' : '0';
        $endpoint = $this->sanitize_api_endpoint($input['endpoint'] ?? self::defaults()['endpoint'], self::defaults()['endpoint'], 'OpenAI endpoint', 'openai', $strict_provider_hosts, $old['endpoint'] ?? '');
        $gemini_endpoint = $this->sanitize_api_endpoint($input['gemini_endpoint'] ?? self::defaults()['gemini_endpoint'], self::defaults()['gemini_endpoint'], 'Gemini endpoint', 'gemini', $strict_provider_hosts, $old['gemini_endpoint'] ?? '');
        $deepseek_endpoint = $this->sanitize_api_endpoint($input['deepseek_endpoint'] ?? self::defaults()['deepseek_endpoint'], self::defaults()['deepseek_endpoint'], 'DeepSeek endpoint', 'deepseek', $strict_provider_hosts, $old['deepseek_endpoint'] ?? '');
        $openrouter_endpoint = $this->sanitize_api_endpoint($input['openrouter_endpoint'] ?? self::defaults()['openrouter_endpoint'], self::defaults()['openrouter_endpoint'], 'OpenRouter endpoint', 'openrouter', $strict_provider_hosts, $old['openrouter_endpoint'] ?? '');
        $custom_provider_endpoint = $this->sanitize_custom_endpoint($input['custom_provider_endpoint'] ?? '', (string) ($old['custom_provider_endpoint'] ?? ''));
        $provider_mode = $this->sanitize_provider_mode($input['provider_mode'] ?? ($old['provider_mode'] ?? self::defaults()['provider_mode']));
        $provider_fallback = !empty($input['provider_fallback']) ? '1' : '0';
        $glossary = $this->safe_substr(sanitize_textarea_field((string) ($input['glossary'] ?? '')), 0, 12000);
        if (array_key_exists('custom_language_codes', $raw_input) || array_key_exists('custom_languages_text', $raw_input) || array_key_exists('custom_languages', $raw_input)) {
            $legacy_custom_languages = $this->clean_custom_languages($raw_input['custom_languages_text'] ?? ($raw_input['custom_languages'] ?? array()));
            $selected_custom_languages = $this->custom_languages_from_codes(array_filter((array) ($raw_input['custom_language_codes'] ?? array())));
            $custom_languages = array_merge($legacy_custom_languages, $selected_custom_languages);
        } else {
            $custom_languages = $this->clean_custom_languages($old['custom_languages'] ?? array());
        }
        $this->ensure_polylang_languages($custom_languages);
        $enabled_languages = $this->clean_languages(array_filter((array) ($input['enabled_languages'] ?? array())), $custom_languages);
        $new_custom_languages = array_values(array_diff(array_keys($custom_languages), array_keys($old['custom_languages'] ?? array())));
        if ($new_custom_languages) {
            $enabled_languages = $this->clean_languages(array_merge($enabled_languages, $new_custom_languages), $custom_languages);
        }

        $sanitized_options = array(
            'api_key' => $this->protect_api_key(sanitize_text_field($api_key)),
            'model' => $this->sanitize_model_choice('openai', $input['model'] ?? 'gpt-5.4', 'gpt-5.4'),
            'endpoint' => $endpoint ?: self::defaults()['endpoint'],
            'gemini_api_key' => $this->protect_api_key(sanitize_text_field($gemini_api_key)),
            'gemini_model' => $this->sanitize_model_choice('gemini', $input['gemini_model'] ?? self::defaults()['gemini_model'], self::defaults()['gemini_model']),
            'gemini_endpoint' => $gemini_endpoint ?: self::defaults()['gemini_endpoint'],
            'deepseek_api_key' => $this->protect_api_key(sanitize_text_field($deepseek_api_key)),
            'deepseek_model' => $this->sanitize_model_choice('deepseek', $input['deepseek_model'] ?? self::defaults()['deepseek_model'], self::defaults()['deepseek_model']),
            'deepseek_endpoint' => $deepseek_endpoint ?: self::defaults()['deepseek_endpoint'],
            'openrouter_api_key' => $this->protect_api_key(sanitize_text_field($openrouter_api_key)),
            'openrouter_model' => $this->sanitize_model_choice('openrouter', $input['openrouter_model'] ?? self::defaults()['openrouter_model'], self::defaults()['openrouter_model']),
            'openrouter_endpoint' => $openrouter_endpoint ?: self::defaults()['openrouter_endpoint'],
            'custom_provider_enabled' => !empty($input['custom_provider_enabled']) ? '1' : '0',
            'custom_provider_api_key' => $this->protect_api_key(sanitize_text_field($custom_provider_api_key)),
            'custom_provider_model' => $this->sanitize_model_id($input['custom_provider_model'] ?? self::defaults()['custom_provider_model'], self::defaults()['custom_provider_model']),
            'custom_provider_endpoint' => $custom_provider_endpoint,
            'provider_mode' => $provider_mode,
            'provider_fallback' => $provider_fallback,
            'enabled_languages' => $enabled_languages,
            'custom_languages' => $custom_languages,
            'post_types' => $this->clean_post_types(array_filter((array) ($input['post_types'] ?? array()))),
            'auto_generate' => !empty($input['auto_generate']) ? '1' : '0',
            'timeout' => min(300, max(20, absint($input['timeout'] ?? 120))),
            'temperature' => max(0, min(1, (float) ($input['temperature'] ?? 0.2))),
            'max_output_tokens' => min(30000, max(1000, absint($input['max_output_tokens'] ?? 12000))),
            'batch_size' => min(20, max(1, absint($input['batch_size'] ?? 10))),
            'translation_mode' => $this->sanitize_translation_mode($input['translation_mode'] ?? 'full'),
            'token_usage_mode' => $this->sanitize_token_usage_mode($input['token_usage_mode'] ?? 'balanced'),
            'translation_memory' => !empty($input['translation_memory']) ? '1' : '0',
            'translate_acf' => !empty($input['translate_acf']) ? '1' : '0',
            'translate_elementor' => !empty($input['translate_elementor']) ? '1' : '0',
            'translate_custom_meta' => !empty($input['translate_custom_meta']) ? '1' : '0',
            'custom_meta_keys_text' => LinguaRank_AI_Modules::normalize_meta_keys_text($input['custom_meta_keys_text'] ?? ''),
            'translate_media_meta' => !empty($input['translate_media_meta']) ? '1' : '0',
            'translate_woocommerce_meta' => !empty($input['translate_woocommerce_meta']) ? '1' : '0',
            'translate_woocommerce_variations' => !empty($input['translate_woocommerce_variations']) ? '1' : '0',
            'translate_polylang_strings' => !empty($input['translate_polylang_strings']) ? '1' : '0',
            'review_required' => !empty($input['review_required']) ? '1' : '0',
            'manual_edit_lock' => !empty($input['manual_edit_lock']) ? '1' : '0',
            'translated_post_status' => $this->sanitize_translated_post_status($input['translated_post_status'] ?? 'same'),
            'auto_retranslate_glossary' => !empty($input['auto_retranslate_glossary']) ? '1' : '0',
            'translate_reusable_blocks' => !empty($input['translate_reusable_blocks']) ? '1' : '0',
            'localize_internal_links' => !empty($input['localize_internal_links']) ? '1' : '0',
            'translate_taxonomy_terms' => !empty($input['translate_taxonomy_terms']) ? '1' : '0',
            'strict_provider_hosts' => $strict_provider_hosts,
            'glossary_preset' => $this->sanitize_glossary_preset($input['glossary_preset'] ?? 'crypto_tax'),
            'glossary' => $glossary,
            'glossary_entries' => LinguaRank_AI_Glossary::sanitize_entries($input['glossary_entries'] ?? ($old['glossary_entries'] ?? LinguaRank_AI_Glossary::defaults())),
            'cost_input_per_million' => max(0, min(10000, (float) ($input['cost_input_per_million'] ?? 0))),
            'cost_output_per_million' => max(0, min(10000, (float) ($input['cost_output_per_million'] ?? 0))),
            'cost_currency' => strtoupper(substr(sanitize_key((string) ($input['cost_currency'] ?? 'USD')), 0, 6)),
            'settings_version' => LINGUARANK_AI_VERSION,
        );

        $old_glossary_hash = hash('sha256', (string) ($old['glossary_preset'] ?? 'crypto_tax') . (string) ($old['glossary'] ?? '') . wp_json_encode($old['glossary_entries'] ?? array()));
        $new_glossary_hash = hash('sha256', (string) ($sanitized_options['glossary_preset'] ?? 'crypto_tax') . (string) ($sanitized_options['glossary'] ?? '') . wp_json_encode($sanitized_options['glossary_entries'] ?? array()));
        if ($sanitized_options['auto_retranslate_glossary'] === '1' && $old_glossary_hash !== $new_glossary_hash) {
            $this->mark_completed_translations_for_review($this->t('auto_retranslate_glossary'));
        }

        return $sanitized_options;
    }

    private function sanitize_translation_mode($mode) {
        $mode = sanitize_key((string) $mode);

        return in_array($mode, array('full', 'content', 'seo'), true) ? $mode : 'full';
    }

    private function sanitize_token_usage_mode($mode) {
        $mode = sanitize_key((string) $mode);

        return in_array($mode, array('economy', 'balanced', 'quality'), true) ? $mode : 'balanced';
    }

    private function sanitize_translated_post_status($status) {
        $status = sanitize_key((string) $status);

        return in_array($status, array('same', 'draft', 'pending', 'private'), true) ? $status : 'same';
    }

    private function translated_post_status($source_status) {
        $mode = $this->sanitize_translated_post_status($this->option('translated_post_status', 'same'));
        if ($mode === 'same') {
            return sanitize_key((string) $source_status);
        }

        return $mode;
    }

    private function sanitize_provider_mode($mode) {
        $mode = sanitize_key((string) $mode);

        if (in_array($mode, array('openai', 'gemini'), true)) {
            $mode = 'wordpress_ai';
        }

        return in_array($mode, array('auto', 'wordpress_ai', 'deepseek', 'openrouter', 'custom'), true) ? $mode : 'auto';
    }

    private function provider_mode_choices() {
        return array(
            'auto' => $this->t('provider_mode_auto'),
            'wordpress_ai' => $this->t('provider_mode_wordpress_ai'),
            'deepseek' => $this->t('provider_mode_deepseek'),
            'openrouter' => $this->t('provider_mode_openrouter'),
            'custom' => $this->t('provider_mode_custom'),
        );
    }

    private function glossary_presets() {
        return array(
            'none' => '',
            'crypto_tax' => "Crypto tax: keep legal precision. FOB/FOP must follow the target-language convention. ESW/E-SW stays as the official abbreviation unless the source defines it.\nDiia City: keep as Diia City unless the target language has a stable official spelling.",
            'legal' => "Legal content: keep official institution names, article numbers, law numbers, deadlines, tax rates, and liability terms exact. Translate legal role names by established usage.",
            'business' => "Business content: keep brand names, product names, CRM names, tariff names, and contract identifiers unchanged unless there is an official localized name.",
            'it' => "IT content: keep code identifiers, API names, CLI commands, package names, CSS classes, environment variables, placeholders, and error codes unchanged.",
        );
    }

    private function sanitize_glossary_preset($preset) {
        $preset = sanitize_key((string) $preset);

        return array_key_exists($preset, $this->glossary_presets()) ? $preset : 'crypto_tax';
    }

    private function post_source_language($post) {
        $post = is_object($post) ? $post : get_post($post);
        if (!$post) {
            return 'uk';
        }

        $saved = $this->normalize_language_code((string) get_post_meta($post->ID, '_linguarank_ai_source_language', true));
        if ($saved && $saved !== 'auto' && in_array($saved, $this->language_codes(), true)) {
            return $saved;
        }

        $polylang_language = $this->polylang_post_language($post->ID);
        if ($polylang_language) {
            return $polylang_language;
        }

        return $this->detect_source_language($post);
    }

    private function detect_source_language($post) {
        $text = wp_strip_all_tags(trim((string) $post->post_title . "\n" . (string) $post->post_excerpt . "\n" . (string) $post->post_content));
        $sample = $this->safe_substr($text, 0, 8000);

        if ($sample === '') {
            return 'uk';
        }

        $cyrillic_count = $this->count_matches('/[А-Яа-яЁёІіЇїЄєҐґ]/u', $sample);
        $latin_count = $this->count_matches('/[A-Za-zĄĆĘŁŃÓŚŹŻąćęłńóśźż]/u', $sample);
        $pl_score = $this->count_matches('/[ąćęłńóśźż]/iu', $sample) * 3;
        $pl_score += $this->count_matches('/\b(oraz|dla|jest|nie|przez|jak|czy|moze|może|strona|usluga|usługa|polsk\w*)\b/iu', $sample);
        $en_score = $this->count_matches('/\b(the|and|for|with|from|this|that|what|how|why|can|will|service|page|business)\b/iu', $sample);

        if ($latin_count > 150 && $latin_count > ($cyrillic_count * 4)) {
            return $pl_score > $en_score ? 'pl' : 'en';
        }

        if ($cyrillic_count > 0) {
            $uk_score = $this->count_matches('/[ІіЇїЄєҐґ]/u', $sample) * 3;
            $uk_score += $this->count_matches('/\b(що|для|та|це|як|після|під|може|буде|або|якщо|україн\w*)\b/iu', $sample);
            $ru_score = $this->count_matches('/[ЁёЫыЭэЪъ]/u', $sample) * 3;
            $ru_score += $this->count_matches('/\b(что|для|это|как|после|под|может|будет|или|если|росси\w*)\b/iu', $sample);

            if ($uk_score >= $ru_score) {
                return 'uk';
            }

            return 'ru';
        }

        return $pl_score > $en_score ? 'pl' : 'en';
    }

    private function count_matches($pattern, $text) {
        $result = preg_match_all($pattern, (string) $text, $matches);

        return $result ? (int) $result : 0;
    }

    private function post_language_codes($post) {
        $codes = $this->option('enabled_languages', array('uk', 'ru', 'en', 'pl'));
        $polylang_codes = $this->polylang_language_codes();
        if ($this->polylang_active()) {
            $codes = array_values(array_intersect($codes, $polylang_codes));
        }

        $source = $this->post_source_language($post);

        if (!in_array($source, $codes, true)) {
            array_unshift($codes, $source);
        }

        return array_values(array_unique(array_intersect($this->language_codes(), $codes)));
    }

    private function target_languages_for_post($post, $languages = null) {
        $source = $this->post_source_language($post);
        $languages = $languages === null ? $this->post_language_codes($post) : $this->clean_languages($languages);
        $polylang_codes = $this->polylang_language_codes();
        if ($this->polylang_active()) {
            $languages = array_values(array_intersect($languages, $polylang_codes));
        }

        return array_values(array_filter($languages, function ($language) use ($source) {
            return $language !== $source;
        }));
    }

    private function polylang_active() {
        return LinguaRank_AI_Language_Bridge::available();
    }

    private function raw_polylang_language_codes() {
        return array_values(array_filter(array_map(array($this, 'normalize_language_code'), LinguaRank_AI_Language_Bridge::language_codes())));
    }

    private function polylang_language_codes() {
        return array_values(array_intersect($this->language_codes(), $this->raw_polylang_language_codes()));
    }

    private function polylang_post_language($post_id) {
        $language = $this->normalize_language_code(LinguaRank_AI_Language_Bridge::post_language($post_id));

        return in_array($language, $this->language_codes(), true) ? $language : '';
    }

    private function polylang_post_translations($post_id) {
        $translations = LinguaRank_AI_Language_Bridge::post_translations($post_id);
        if (!is_array($translations)) {
            return array();
        }

        $clean = array();
        foreach ($translations as $language => $translation_id) {
            $language = $this->normalize_language_code((string) $language);
            if (in_array($language, $this->language_codes(), true) && get_post($translation_id)) {
                $clean[$language] = absint($translation_id);
            }
        }

        return $clean;
    }

    private function translation_source_post_id($post_id) {
        $source_post_id = absint(get_post_meta(absint($post_id), '_linguarank_ai_source_post_id', true));
        if (!$source_post_id) {
            return 0;
        }

        if (get_post($source_post_id)) {
            return $source_post_id;
        }

        $this->clear_orphan_translation_marker($post_id);

        return 0;
    }

    private function is_translation_post($post_id) {
        return $this->translation_source_post_id($post_id) > 0;
    }

    private function clear_orphan_translation_marker($post_id) {
        $post_id = absint($post_id);
        if (!$post_id) {
            return;
        }

        delete_post_meta($post_id, '_linguarank_ai_source_post_id');
        delete_post_meta($post_id, '_linguarank_ai_translation_language');
        delete_post_meta($post_id, '_linguarank_ai_source_hash');
    }

    private function sync_polylang_source_language($post_id, $source_language) {
        if (!$this->polylang_active() || !in_array($source_language, $this->polylang_language_codes(), true)) {
            return;
        }

        $current = $this->polylang_post_language($post_id);
        if ($current !== $source_language) {
            LinguaRank_AI_Language_Bridge::set_post_language($post_id, $source_language);
        }
    }

    public function enqueue_admin_assets($hook) {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $is_plugin_screen = $hook === 'toplevel_page_linguarank-ai';
        $is_post_screen = $screen && in_array($screen->base, array('post', 'post-new'), true)
            && in_array($screen->post_type, $this->option('post_types', array('post', 'page')), true);

        if ($is_plugin_screen || $is_post_screen) {
            $admin_css_version = is_readable(LINGUARANK_AI_PLUGIN_DIR . 'assets/linguarank-ai-admin.css') ? (string) filemtime(LINGUARANK_AI_PLUGIN_DIR . 'assets/linguarank-ai-admin.css') : LINGUARANK_AI_VERSION;
            $design_css_version = is_readable(LINGUARANK_AI_PLUGIN_DIR . 'assets/linguarank-ai-design-system.css') ? (string) filemtime(LINGUARANK_AI_PLUGIN_DIR . 'assets/linguarank-ai-design-system.css') : LINGUARANK_AI_VERSION;
            $admin_js_version = is_readable(LINGUARANK_AI_PLUGIN_DIR . 'assets/linguarank-ai-admin.js') ? (string) filemtime(LINGUARANK_AI_PLUGIN_DIR . 'assets/linguarank-ai-admin.js') : LINGUARANK_AI_VERSION;
            wp_enqueue_style('linguarank-ai-admin', LINGUARANK_AI_PLUGIN_URL . 'assets/linguarank-ai-admin.css', array(), $admin_css_version);
            wp_enqueue_style('linguarank-ai-design-system', LINGUARANK_AI_PLUGIN_URL . 'assets/linguarank-ai-design-system.css', array('linguarank-ai-admin'), $design_css_version);
            wp_enqueue_script('linguarank-ai-admin', LINGUARANK_AI_PLUGIN_URL . 'assets/linguarank-ai-admin.js', array('jquery'), $admin_js_version, true);
            if (function_exists('wp_set_script_translations')) {
                wp_set_script_translations('linguarank-ai-admin', 'linguarank-ai', LINGUARANK_AI_PLUGIN_DIR . 'languages');
            }
            wp_localize_script('linguarank-ai-admin', 'LinguaRankAIAdmin', array(
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('linguarank_ai_ajax'),
                'strings' => array(
                    'working' => $this->t('working'),
                    'done' => $this->t('done'),
                    'cleared' => $this->t('cleared'),
                    'failed' => $this->t('failed'),
                    'testing' => $this->t('testing'),
                    'memoryFragments' => $this->t('memory_fragments', array(0)),
                    'choosePost' => $this->t('choose_post_js'),
                    'chainReady' => $this->t('chain_ready'),
                    'healthChecking' => $this->t('health_checking'),
                    'confirmDeleteTranslations' => $this->t('confirm_delete_translations'),
                    'bulkQueueEmpty' => $this->t('bulk_queue_empty'),
                    'bulkQueueDone' => $this->t('bulk_queue_done'),
                    'queueStatusRunning' => $this->t('queue_status_running'),
                    'queueStatusDone' => $this->t('queue_status_done'),
                    'reviewSaved' => $this->t('review_saved'),
                    'benchmarkReady' => $this->t('benchmark_ready'),
                    'estimateHint' => $this->t('estimate_hint'),
                    'testRunning' => $this->t('test_running'),
                    'testSaveFirst' => $this->t('test_next_save_first'),
                ),
            ));
        }
    }

    public function add_settings_page() {
        add_menu_page(
            'LinguaRank AI',
            'LinguaRank AI',
            'linguarank_ai_translate_posts',
            'linguarank-ai',
            array($this, 'render_settings_page'),
            $this->admin_menu_icon(),
            58
        );
    }

    private function admin_menu_icon() {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" width="20" height="20" aria-hidden="true" focusable="false"><path fill="#fff" fill-opacity=".95" d="M4.25 3.25h8.25c1.8 0 3.25 1.46 3.25 3.25v2.25h.5c.83 0 1.5.67 1.5 1.5v3.5c0 .83-.67 1.5-1.5 1.5h-2.82l-2.08 1.74a.6.6 0 0 1-.98-.46v-1.28H7.5a3.25 3.25 0 0 1-3.25-3.25V3.25Zm1.5 1.5V12a1.75 1.75 0 0 0 1.75 1.75h4.37v1.5l1.02-.86a.6.6 0 0 1 .39-.14h2.97v-3.5h-2V6.5a1.75 1.75 0 0 0-1.75-1.75H5.75Z"/><path fill="#fff" d="M7.2 7.3c0-.44.36-.8.8-.8h3.25a.8.8 0 0 1 0 1.6H8.8v4.1a.8.8 0 0 1-1.6 0V7.3Zm6.1 1.55a.8.8 0 0 1 1.13 0l1.15 1.15 1.15-1.15a.8.8 0 1 1 1.13 1.13l-1.15 1.15 1.15 1.15a.8.8 0 0 1-1.13 1.13l-1.15-1.15-1.15 1.15a.8.8 0 1 1-1.13-1.13l1.15-1.15-1.15-1.15a.8.8 0 0 1 0-1.13Z"/></svg>';

        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }
    public function register_settings() {
        register_setting('linguarank_ai_settings', self::OPTION_KEY, array(
            'sanitize_callback' => array($this, 'sanitize_options'),
        ));
    }

    public function admin_notices() {
        if (!is_admin()) {
            return;
        }

        if (!$this->polylang_active() && current_user_can('manage_options')) {
            echo '<div class="notice notice-warning"><p>' . esc_html($this->t('polylang_notice')) . '</p></div>';
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin redirect marker.
        $linguarank_ai_translated = isset($_GET['linguarank_ai_translated']) ? sanitize_key(wp_unslash($_GET['linguarank_ai_translated'])) : '';
        if ($linguarank_ai_translated !== '') {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($this->t('translated_notice')) . '</p></div>';
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin redirect marker.
        $linguarank_ai_cleared = isset($_GET['linguarank_ai_cleared']) ? sanitize_key(wp_unslash($_GET['linguarank_ai_cleared'])) : '';
        if ($linguarank_ai_cleared !== '') {
            echo '<div class="notice notice-info is-dismissible"><p>' . esc_html($this->t('cleared_notice')) . '</p></div>';
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin redirect marker.
        $linguarank_ai_imported = isset($_GET['linguarank_ai_imported']) ? sanitize_key(wp_unslash($_GET['linguarank_ai_imported'])) : '';
        if ($linguarank_ai_imported !== '') {
            $message = $linguarank_ai_imported === '1' ? $this->t('settings_imported') : $this->t('failed');
            $class = $linguarank_ai_imported === '1' ? 'notice-success' : 'notice-error';
            echo '<div class="notice ' . esc_attr($class) . ' is-dismissible"><p>' . esc_html($message) . '</p></div>';
        }
    }

    private function dashboard_posts($limit = 30) {
        $post_types = $this->option('post_types', array('post', 'page'));
        $limit = min(100, max(10, absint($limit)));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only dashboard pagination and search.
        $paged = max(1, absint($_GET['linguarank_ai_page'] ?? 1));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only dashboard pagination and search.
        $search = sanitize_text_field(wp_unslash($_GET['linguarank_ai_search'] ?? ''));
        $query = new WP_Query(array(
            'post_type' => $post_types,
            'post_status' => array('publish', 'draft', 'future', 'private'),
            'posts_per_page' => $limit,
            'paged' => $paged,
            's' => $search,
            'lang' => '',
            'orderby' => array('modified' => 'DESC', 'ID' => 'DESC'),
            'order' => 'DESC',
            'ignore_sticky_posts' => true,
            'update_post_term_cache' => false,
            'no_found_rows' => false,
            // Plugin-created translations are not source materials and should not fill dashboard pages.
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- A keyed NOT EXISTS check keeps large dashboards bounded.
            'meta_query' => array(
                array(
                    'key' => '_linguarank_ai_source_post_id',
                    'compare' => 'NOT EXISTS',
                ),
            ),
        ));
        $posts = array_values(array_filter((array) $query->posts, function ($post) {
            return !$this->is_translation_post($post->ID);
        }));

        $this->dashboard_query_info = array(
            'page' => $paged,
            'pages' => max(1, absint($query->max_num_pages)),
            'total' => absint($query->found_posts),
            'search' => $search,
        );

        return $posts;
    }

    private function render_dashboard_material_navigation() {
        $info = wp_parse_args($this->dashboard_query_info, array(
            'page' => 1,
            'pages' => 1,
            'total' => 0,
            'search' => '',
        ));
        $base_url = admin_url('admin.php?page=linguarank-ai');
        $page_links = paginate_links(array(
            'base' => add_query_arg('linguarank_ai_page', '%#%', $base_url),
            'format' => '',
            'current' => absint($info['page']),
            'total' => absint($info['pages']),
            'type' => 'array',
            'prev_text' => '&lsaquo;',
            'next_text' => '&rsaquo;',
            'add_args' => $info['search'] !== '' ? array('linguarank_ai_search' => $info['search']) : false,
        ));

        ob_start();
        ?>
        <div class="linguarank-ai-material-navigation">
            <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" role="search">
                <input type="hidden" name="page" value="linguarank-ai">
                <label class="screen-reader-text" for="linguarank_ai_search"><?php echo esc_html($this->t('search_materials')); ?></label>
                <input id="linguarank_ai_search" name="linguarank_ai_search" type="search" value="<?php echo esc_attr($info['search']); ?>" placeholder="<?php echo esc_attr($this->t('search_materials_placeholder')); ?>">
                <button class="button" type="submit"><?php echo esc_html($this->t('search_materials')); ?></button>
                <?php if ($info['search'] !== '') : ?>
                    <a class="button button-link" href="<?php echo esc_url($base_url); ?>"><?php echo esc_html($this->t('clear_search')); ?></a>
                <?php endif; ?>
            </form>
            <div class="linguarank-ai-material-page-state">
                <span><?php echo esc_html($this->t('materials_found', array(absint($info['total'])))); ?></span>
                <?php if ($page_links) : ?>
                    <nav class="linguarank-ai-pagination" aria-label="<?php echo esc_attr($this->t('materials_pagination')); ?>">
                        <?php foreach ($page_links as $page_link) : ?>
                            <?php echo wp_kses_post($page_link); ?>
                        <?php endforeach; ?>
                    </nav>
                <?php endif; ?>
            </div>
        </div>
        <?php
        return trim(ob_get_clean());
    }

    private function translation_status_data($post_id) {
        $post_id = absint($post_id);
        if ($this->dashboard_rendering && isset($this->dashboard_status_cache[$post_id])) {
            return $this->dashboard_status_cache[$post_id];
        }

        $post = get_post($post_id);
        if (!$post) {
            return array();
        }

        $languages = $this->languages_config();
        $source_language = $this->post_source_language($post);
        $hash = $this->source_hash($post);
        $polylang_translations = $this->polylang_post_translations($post->ID);
        $items = array();

        foreach ($this->post_language_codes($post) as $language) {
            $info = $languages[$language] ?? array(
                'flag' => '',
                'native' => strtoupper($language),
            );
            $translation_post_id = 0;
            $error = '';

            if ($language === $source_language) {
                $status = 'source';
                $status_label = $this->t('source');
                $status_class = 'linguarank-ai-source';
                $translation_post_id = absint($post->ID);
            } else {
                $stored_status = (string) get_post_meta($post->ID, $this->meta_key('status', $language), true);
                $saved_hash = (string) get_post_meta($post->ID, $this->meta_key('hash', $language), true);
                $is_fresh = false;
                $error = (string) get_post_meta($post->ID, $this->meta_key('error', $language), true);
                $translation_post_id = absint(get_post_meta($post->ID, $this->meta_key('post', $language), true));

                if (!$translation_post_id && !empty($polylang_translations[$language])) {
                    $translation_post_id = absint($polylang_translations[$language]);
                }

                if ($translation_post_id === absint($post->ID) || ($translation_post_id && !get_post($translation_post_id))) {
                    $translation_post_id = 0;
                }

                $is_fresh = $translation_post_id && $saved_hash && hash_equals($hash, $saved_hash);

                if ($stored_status === 'error') {
                    $status = 'error';
                    $status_label = $this->t('error');
                    $status_class = 'linguarank-ai-error';
                } elseif ($is_fresh && $stored_status !== 'pending') {
                    $status = 'completed';
                    $status_label = $this->t('ready');
                    $status_class = 'linguarank-ai-ok';
                } elseif ($stored_status === 'pending') {
                    $status = 'pending';
                    $status_label = $this->t('pending');
                    $status_class = 'linguarank-ai-warn';
                } else {
                    $status = 'stale';
                    $status_label = $translation_post_id ? $this->t('update') : $this->t('create');
                    $status_class = 'linguarank-ai-warn';
                }
            }

            $items[] = array(
                'language' => $language,
                'flag' => $info['flag'],
                'flag_code' => $info['flag_code'] ?? '',
                'locale' => $info['locale'] ?? '',
                'native' => $info['native'],
                'status' => $status,
                'label' => $status_label,
                'class' => $status_class,
                'error' => $error,
                'translation_post_id' => $translation_post_id,
                'edit_link' => $translation_post_id ? get_edit_post_link($translation_post_id, 'raw') : '',
            );
        }

        if ($this->dashboard_rendering) {
            $this->dashboard_status_cache[$post_id] = $items;
        }

        return $items;
    }

    private function render_status_badges($post_id) {
        $items = $this->translation_status_data($post_id);
        if (!$items) {
            return '';
        }

        ob_start();
        ?>
        <ul class="linguarank-ai-status-list">
            <?php foreach ($items as $item) : ?>
                <li class="<?php echo esc_attr($item['class']); ?>">
                    <?php echo wp_kses($this->render_language_inline($item['language'], $item, true, 'linguarank-ai-language-name'), $this->allowed_admin_html()); ?>
                    <strong class="linguarank-ai-status-pill <?php echo esc_attr($item['class']); ?>"><?php echo esc_html($item['label']); ?></strong>
                    <?php if (!empty($item['edit_link']) && $item['status'] !== 'source') : ?>
                        <a class="linguarank-ai-post-link" href="<?php echo esc_url($item['edit_link']); ?>">#<?php echo esc_html($item['translation_post_id']); ?></a>
                    <?php endif; ?>
                    <?php if (!empty($item['error'])) : ?>
                        <small title="<?php echo esc_attr($item['error']); ?>"><?php echo esc_html($this->safe_substr($item['error'], 0, 120)); ?></small>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php
        return trim(ob_get_clean());
    }

    private function progress_meta_key() {
        return '_linguarank_ai_progress_state';
    }

    private function progress_data($post_id) {
        $progress = get_post_meta($post_id, $this->progress_meta_key(), true);
        $progress = is_array($progress) ? $progress : array();

        return wp_parse_args($progress, array(
            'percent' => 0,
            'message' => $this->t('waiting'),
            'language' => '',
            'stage' => '',
            'running' => false,
            'done' => false,
            'updated' => 0,
        ));
    }

    private function set_translation_progress($post_id, $percent, $message, $language = '', $stage = '', $done = false) {
        $progress = array(
            'percent' => min(100, max(0, absint($percent))),
            'message' => sanitize_text_field((string) $message),
            'language' => sanitize_key((string) $language),
            'stage' => sanitize_key((string) $stage),
            'running' => !$done,
            'done' => (bool) $done,
            'updated' => time(),
        );

        update_post_meta($post_id, $this->progress_meta_key(), $progress);
    }

    private function render_progress_bar($post_id) {
        $progress = $this->progress_data($post_id);
        $percent = min(100, max(0, absint($progress['percent'] ?? 0)));
        $is_running = !empty($progress['running']);
        $message = trim((string) ($progress['message'] ?? ''));

        ob_start();
        ?>
        <div class="linguarank-ai-progress <?php echo esc_attr($is_running ? 'is-running' : ''); ?>" data-linguarank-ai-progress="<?php echo esc_attr($post_id); ?>">
            <div class="linguarank-ai-progress-top">
                <span class="linguarank-ai-progress-message"><?php echo esc_html($message ?: $this->t('waiting')); ?></span>
                <strong><?php echo esc_html($percent); ?>%</strong>
            </div>
            <div class="linguarank-ai-progress-track" aria-hidden="true">
                <span style="width: <?php echo esc_attr($percent); ?>%;"></span>
            </div>
        </div>
        <?php
        return trim(ob_get_clean());
    }

    private function has_status_errors($post_id) {
        foreach ($this->translation_status_data($post_id) as $item) {
            if ($item['status'] === 'error') {
                return true;
            }
        }

        return false;
    }

    private function failed_languages_for_post($post_id) {
        $languages = array();
        foreach ($this->translation_status_data($post_id) as $item) {
            if (($item['status'] ?? '') === 'error' && !empty($item['language'])) {
                $languages[] = sanitize_key($item['language']);
            }
        }

        return array_values(array_unique($languages));
    }

    private function render_health_check() {
        $wordpress_ai_core_available = function_exists('wp_ai_client_prompt');
        $wordpress_ai_ready = $this->wordpress_ai_text_supported();
        $wordpress_ai_note = $wordpress_ai_ready
            ? $this->t('ai_client_available')
            : ($wordpress_ai_core_available ? $this->t('ai_client_connector_missing') : $this->t('ai_client_unavailable'));
        $checks = array(
            array('label' => $this->t('health_polylang'), 'ok' => $this->polylang_active(), 'note' => $this->polylang_active() ? implode(', ', $this->polylang_language_codes()) : $this->t('check_languages')),
            array('label' => $this->t('health_ai_client'), 'ok' => $wordpress_ai_ready, 'note' => $wordpress_ai_note),
            array('label' => $this->t('health_ai_keys'), 'ok' => (bool) $this->provider_chain(), 'note' => implode(' -> ', array_map(array($this, 'provider_label'), $this->provider_chain()))),
            array('label' => $this->t('health_provider_hosts'), 'ok' => $this->is_allowed_api_endpoint($this->option('deepseek_endpoint'), 'deepseek') && $this->is_allowed_api_endpoint($this->option('openrouter_endpoint'), 'openrouter'), 'note' => $this->option('strict_provider_hosts') === '1' ? $this->t('strict_hosts_on') : $this->t('strict_hosts_off')),
            array('label' => $this->t('health_memory_table'), 'ok' => $this->translation_memory_table_exists(), 'note' => $this->translation_memory_table_exists() ? self::memory_table_name() : $this->t('memory_table_missing')),
            array('label' => $this->t('health_openssl'), 'ok' => function_exists('openssl_encrypt'), 'note' => function_exists('openssl_encrypt') ? $this->t('keys_encrypted') : $this->t('keys_plain_fallback')),
            array('label' => $this->t('health_wp_cron'), 'ok' => !defined('DISABLE_WP_CRON') || !DISABLE_WP_CRON, 'note' => (!defined('DISABLE_WP_CRON') || !DISABLE_WP_CRON) ? $this->t('enabled') : 'DISABLE_WP_CRON'),
        );

        ob_start();
        ?>
        <ul class="linguarank-ai-health-check-list">
            <?php foreach ($checks as $check) : ?>
                <li class="<?php echo esc_attr(!empty($check['ok']) ? 'is-ok' : 'is-error'); ?>">
                    <strong><?php echo esc_html($check['label']); ?></strong>
                    <span><?php echo esc_html(!empty($check['ok']) ? $this->t('health_ok') : $this->t('health_problem')); ?></span>
                    <small><?php echo esc_html((string) ($check['note'] ?? '')); ?></small>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php
        return trim(ob_get_clean());
    }

    private function render_usage_report() {
        $usage = $this->usage_stats();
        $diagnostics = $this->api_diagnostics();
        $providers = array('wordpress_ai', 'deepseek', 'openrouter');

        ob_start();
        ?>
        <div class="linguarank-ai-usage-report">
            <strong><?php echo esc_html($this->t('usage_report')); ?> <?php echo wp_kses($this->admin_help('usage_report'), $this->allowed_admin_html()); ?></strong>
            <div class="linguarank-ai-usage-grid">
                <?php foreach ($providers as $provider) : ?>
                    <?php
                    $item = $usage[$provider] ?? array();
                    $diag = $diagnostics[$provider] ?? array();
                    ?>
                    <div class="linguarank-ai-usage-card <?php echo esc_attr(isset($diag['ok']) ? (!empty($diag['ok']) ? 'is-ok' : 'is-error') : 'is-neutral'); ?>">
                        <span><?php echo esc_html($this->provider_label($provider)); ?></span>
                        <strong><?php echo esc_html($this->t('usage_requests', array(absint($item['requests'] ?? 0), absint($item['estimated_tokens'] ?? 0)))); ?></strong>
                        <small><?php echo esc_html($diag ? $this->t('usage_last', array($diag['message'] ?? '', $diag['duration'] ?? 0)) : $this->t('usage_none')); ?></small>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php
        return trim(ob_get_clean());
    }

    private function dashboard_stats($posts) {
        $stats = array(
            'posts' => count($posts),
            'completed' => 0,
            'stale' => 0,
            'errors' => 0,
            'pending' => 0,
        );

        foreach ($posts as $post) {
            foreach ($this->translation_status_data($post->ID) as $item) {
                if ($item['status'] === 'source') {
                    continue;
                }

                if (isset($stats[$item['status']])) {
                    $stats[$item['status']]++;
                }
            }
        }

        $stats['memory'] = $this->translation_memory_count();

        return $stats;
    }

    private function record_log($level, $message, $post_id = 0, $language = '') {
        $items = get_option(self::LOG_KEY, array());
        $items = is_array($items) ? $items : array();
        $post = $post_id ? get_post($post_id) : null;

        array_unshift($items, array(
            'time' => time(),
            'level' => sanitize_key($level),
            'message' => $this->safe_substr(wp_strip_all_tags((string) $message), 0, 300),
            'post_id' => absint($post_id),
            'post_title' => $post ? $this->safe_substr($post->post_title ?: '(untitled)', 0, 120) : '',
            'language' => sanitize_key($language),
        ));

        $items = array_slice($items, 0, 60);
        update_option(self::LOG_KEY, $items, false);
    }

    private function recent_log($limit = 10) {
        $items = get_option(self::LOG_KEY, array());
        $items = is_array($items) ? $items : array();

        return array_slice($items, 0, absint($limit));
    }

    private function admin_help_locale() {
        if (is_admin() && function_exists('get_user_locale')) {
            $locale = get_user_locale();
        } elseif (function_exists('determine_locale')) {
            $locale = determine_locale();
        } elseif (function_exists('get_locale')) {
            $locale = get_locale();
        } else {
            $locale = 'en';
        }

        $locale = strtolower((string) $locale);
        if (strpos($locale, 'ru') === 0) {
            return 'ru';
        }
        if (strpos($locale, 'uk') === 0 || strpos($locale, 'ua') === 0) {
            return 'uk';
        }

        return 'en';
    }

    private function t($key, $replace = array()) {
        $texts = array(
            'ru' => array(
                'menu_title' => 'LinguaRank AI',
                'polylang_notice' => 'LinguaRank AI: активируйте Polylang, чтобы переводы создавались как отдельные языковые записи и отображались под флажками в админке.',
                'translated_notice' => 'LinguaRank AI: генерация завершена. Проверьте статусы языков в блоке "Irbis перевод страницы".',
                'cleared_notice' => 'LinguaRank AI: кеш переводов очищен.',
                'working' => 'Перевожу...',
                'done' => 'Готово. Переводы обновлены.',
                'cleared' => 'Переводы очищены.',
                'failed' => 'Не удалось выполнить действие.',
                'testing' => 'Проверяю...',
                'memory_fragments' => '%d фрагм.',
                'choose_post_js' => 'Выберите страницу или запись.',
                'waiting' => 'Ожидание запуска.',
                'source' => 'оригинал',
                'ready' => 'готово',
                'pending' => 'в работе',
                'error' => 'ошибка',
                'update' => 'обновить',
                'create' => 'создать',
                'connected_key' => 'ключ подключен',
                'need_api_key' => 'нужен API key',
                'backup_connected' => 'резерв подключен',
                'no_key' => 'нет ключа',
                'seo_found' => 'SEO-поля найдены',
                'optional' => 'опционально',
                'languages_configured' => 'языки настроены',
                'check_languages' => 'проверьте языки',
                'enabled' => 'включен',
                'manual_mode' => 'ручной режим',
                'materials_count' => '%d в обзоре',
                'header_lead' => 'Пульт переводов by Irbis: Polylang-дубликаты, Gutenberg-структура, Yoast SEO и резервная AI-цепочка OpenAI -> Gemini -> DeepSeek.',
                'quick_translate_title' => 'Быстрый перевод',
                'quick_translate_subtitle' => 'по одной кнопке',
                'post_or_page' => 'Страница или запись',
                'choose_material' => 'Выберите материал',
                'translate_selected' => 'Перевести выбранное',
                'control_center' => 'Центр управления',
                'control_subtitle' => 'ключи, языковая карта и правила',
                'api_keys_title' => 'Подключения AI и резервные ключи',
                'api_keys_intro' => 'OpenAI и Google настраиваются в WordPress: Настройки > Connectors. Здесь можно добавить прямые резервы DeepSeek и OpenRouter.',
                'api_keys_secure' => 'Ключи DeepSeek и OpenRouter хранятся только в базе этого сайта. LinguaRank AI не получает и не хранит ключи из WordPress Connectors.',
                'provider_primary' => '1-й провайдер',
                'provider_backup_1' => 'резерв 1',
                'provider_backup_2' => 'резерв 2',
                'provider_mode_label' => 'AI-провайдер',
                'provider_mode_note' => 'Авто использует стандартную резервную цепочку. Ручной режим ставит выбранного провайдера первым.',
                'provider_fallback' => 'Использовать другие сохраненные провайдеры, если выбранный не ответил',
                'provider_chain_current' => 'Текущая цепочка: %s',
                'provider_mode_auto' => 'Авто: OpenAI -> Gemini -> DeepSeek',
                'provider_mode_openai' => 'Сначала OpenAI',
                'provider_mode_gemini' => 'Сначала Gemini',
                'provider_mode_deepseek' => 'Сначала DeepSeek',
                'key_saved_openai' => 'Сохранен. Оставьте пустым, чтобы не менять.',
                'key_missing_openai' => 'Не сохранен. Нужен для основного перевода.',
                'key_saved_gemini' => 'Сохранен. Используется после OpenAI.',
                'key_missing_gemini' => 'Не сохранен. Добавьте как резерв.',
                'key_saved_deepseek' => 'Сохранен. Используется третьим.',
                'key_missing_deepseek' => 'Не сохранен. Можно добавить для надежности.',
                'models_endpoints' => 'Модели и endpoints',
                'models_note' => 'Модель выбирается из списка, чтобы случайная опечатка не ломала перевод. Endpoint обычно оставляйте без изменений.',
                'openai_model' => 'Модель OpenAI',
                'responses_endpoint' => 'Адрес Responses API',
                'gemini_model' => 'Модель Gemini',
                'gemini_endpoint' => 'Базовый адрес Gemini API',
                'deepseek_model' => 'Модель DeepSeek',
                'deepseek_endpoint' => 'Адрес DeepSeek API',
                'polylang_targets' => 'Цели перевода из Polylang',
                'polylang_targets_note' => 'Отмеченные языки будут создаваться как отдельные записи Polylang. Язык оригинала автоматически пропускается.',
                'no_polylang_targets' => 'Пока нет доступных целей. Создайте языки в Polylang и сохраните настройки.',
                'no_targets_selected' => 'цели не выбраны',
                'search_materials' => 'Найти',
                'search_materials_placeholder' => 'Название или фраза...',
                'clear_search' => 'Сбросить',
                'materials_found' => 'Материалов: %d',
                'materials_pagination' => 'Страницы материалов',
                'worker_busy' => 'Другой перевод уже обрабатывается. Эта задача продолжится автоматически.',
                'unsupported_polylang' => 'В Polylang есть slugs без описания в плагине: %s. Добавьте их ниже в "Дополнительные языки".',
                'custom_languages' => 'Дополнительные языки',
                'custom_languages_note' => 'Откройте каталог, выберите дополнительные языки и сохраните. LinguaRank сам добавит выбранные языки в Polylang, если их ещё нет.',
                'missing_custom_languages' => 'В Polylang пока не найдены: %s. Перевод начнет создаваться после добавления этих языков в Polylang.',
                'post_types' => 'Типы записей',
                'post_types_note' => 'Выбирайте только материалы с текстом редактора: записи, страницы и нужные публичные CPT. Media/Attachment не переводятся здесь: плагин не меняет файлы, картинки, PDF и не создает медиа-дубликаты.',
                'timeout' => 'Таймаут API, сек',
                'max_tokens' => 'Максимум токенов ответа',
                'batch_size' => 'Блоков в одном запросе',
                'use_memory' => 'Использовать память переводов',
                'auto_generate' => 'Автоматически переводить после публикации или обновления',
                'auto_translate_label' => 'Автоперевод',
                'completed_translations' => 'Готовые переводы',
                'errors_label' => 'Ошибки',
                'needs_update_label' => 'Нужно создать/обновить',
                'translation_memory_label' => 'Память переводов',
                'glossary' => 'Глоссарий и правила терминов',
                'glossary_note' => 'Это рабочие инструкции для AI, а не визуальная заметка. Каждая строка добавляется в промпт перевода Gutenberg, обычного текста и SEO. Пишите правила коротко: "FOB = не переводить" или "ФОП -> sole proprietor в английском".',
                'glossary_placeholder' => "Diia City = Diia City\nФОП -> ФОП / Sole Proprietor / JDG по контексту\nНазвания брендов не переводить",
                'save_settings' => 'Сохранить настройки',
                'test_chain' => 'Проверить AI-цепочку',
                'clear_memory' => 'Очистить память переводов',
                'materials' => 'Материалы',
                'title' => 'Название',
                'no_content' => 'Пока нет записей или страниц для перевода.',
                'recent_changes' => 'последние изменения',
                'type' => 'Тип',
                'source_language' => 'Язык оригинала',
                'translations' => 'Переводы',
                'progress' => 'Прогресс',
                'action' => 'Действие',
                'translate' => 'Перевести',
                'log' => 'Журнал',
                'recent_events' => 'последние события',
                'empty_log' => 'Пока нет событий перевода.',
                'translated_post_notice' => 'Это переведенная запись Polylang, созданная LinguaRank AI.',
                'metabox_title' => 'Irbis перевод страницы',
                'open_original' => 'Открыть оригинал #%d',
                'original_language' => 'Язык оригинала',
                'auto_detect' => 'Автоопределение',
                'detected_as' => 'Сейчас определяется как:',
                'source_change_note' => 'После смены языка оригинала сохраните страницу, затем запускайте генерацию.',
                'source_snapshot' => 'Слепок оригинала',
                'generate_translations' => 'Сгенерировать переводы',
                'clear_translations' => 'Очистить переводы',
                'not_allowed' => 'Недостаточно прав.',
                'not_allowed_translate' => 'Недостаточно прав для перевода этой записи.',
                'post_not_found' => 'Запись не найдена или ее тип не включен в настройках.',
                'already_translation' => 'Это уже переведенная версия. Запускайте перевод из оригинала.',
                'translation_done_with_errors' => 'Перевод завершен с ошибками. Проверьте статусы языков.',
                'not_allowed_clear' => 'Недостаточно прав для очистки переводов.',
                'translations_cleared' => 'Переводы очищены.',
                'not_allowed_memory' => 'Недостаточно прав для очистки памяти переводов.',
                'memory_cleared' => 'Память переводов очищена.',
                'not_allowed_test' => 'Недостаточно прав для проверки AI-цепочки.',
                'chain_ready' => 'AI-цепочка подключена. Можно запускать перевод.',
                'chain_failed' => 'AI-провайдеры не ответили: %s',
                'invalid_endpoint' => '%s должен быть публичным HTTPS URL. Локальные и private-сети заблокированы для безопасности.',
                'unexpected_test_response' => 'AI-провайдер вернул неожиданный тестовый ответ.',
                'ai_chain_test_failed' => 'Проверка AI-цепочки не прошла: %s',
                'provider_answered' => '%s ответил на запрос.',
                'provider_skipped' => '%s пропущен: %s',
                'provider_returned_json' => '%s вернул JSON.',
                'provider_json_fallback' => '%1$s JSON fallback: %2$s',
                'missing_all_api_keys' => 'Не задан ни один API key для OpenAI, Gemini или DeepSeek.',
                'all_providers_unavailable' => 'Все AI-провайдеры недоступны. %s',
                'all_json_unavailable' => 'Все AI-провайдеры недоступны для JSON. %s',
                'not_allowed_progress' => 'Недостаточно прав для просмотра прогресса.',
                'started_translation' => 'Запущен перевод.',
                'prepare_translation' => 'Подготовка перевода.',
                'polylang_inactive_log' => 'Polylang не активен или недоступен.',
                'polylang_inactive_progress' => 'Ошибка: Polylang не активен.',
                'polylang_empty_log' => 'В Polylang не настроены языки.',
                'polylang_empty_progress' => 'Ошибка: в Polylang не настроены языки.',
                'no_targets_progress' => 'Нет языков для перевода.',
                'missing_keys_log' => 'Не указан ни один AI API key.',
                'missing_keys_progress' => 'Ошибка: не указан ни один AI API key.',
                'already_fresh' => 'Свежий перевод уже есть: %s.',
                'translate_content' => 'Перевожу Gutenberg-блоки: %s.',
                'translate_title' => 'Перевожу заголовок: %s.',
                'translate_excerpt' => 'Перевожу excerpt: %s.',
                'translate_seo' => 'Адаптирую SEO и Yoast-поля: %s.',
                'save_polylang' => 'Сохраняю Polylang-версию: %s.',
                'language_done' => 'Готово: %s.',
                'created_updated_log' => 'Перевод создан или обновлен.',
                'language_error' => 'Ошибка на языке %s: %s',
                'final_error' => 'Перевод завершен с ошибками.',
                'final_done' => 'Готово. Переводы обновлены.',
            ),
            'uk' => array(
                'menu_title' => 'LinguaRank AI',
                'polylang_notice' => 'LinguaRank AI: активуйте Polylang, щоб переклади створювалися як окремі мовні записи й відображалися під прапорцями в адмінці.',
                'translated_notice' => 'LinguaRank AI: генерацію завершено. Перевірте статуси мов у блоці "Irbis переклад сторінки".',
                'cleared_notice' => 'LinguaRank AI: кеш перекладів очищено.',
                'working' => 'Перекладаю...',
                'done' => 'Готово. Переклади оновлено.',
                'cleared' => 'Переклади очищено.',
                'failed' => 'Не вдалося виконати дію.',
                'testing' => 'Перевіряю...',
                'memory_fragments' => '%d фрагм.',
                'choose_post_js' => 'Виберіть сторінку або запис.',
                'waiting' => 'Очікування запуску.',
                'source' => 'оригінал',
                'ready' => 'готово',
                'pending' => 'у роботі',
                'error' => 'помилка',
                'update' => 'оновити',
                'create' => 'створити',
                'connected_key' => 'ключ підключено',
                'need_api_key' => 'потрібен API key',
                'backup_connected' => 'резерв підключено',
                'no_key' => 'немає ключа',
                'seo_found' => 'SEO-поля знайдено',
                'optional' => 'опційно',
                'languages_configured' => 'мови налаштовано',
                'check_languages' => 'перевірте мови',
                'enabled' => 'увімкнено',
                'manual_mode' => 'ручний режим',
                'materials_count' => '%d в огляді',
                'header_lead' => 'Пульт перекладів by Irbis: Polylang-дублікати, Gutenberg-структура, Yoast SEO і резервний AI-ланцюжок OpenAI -> Gemini -> DeepSeek.',
                'quick_translate_title' => 'Швидкий переклад',
                'quick_translate_subtitle' => 'однією кнопкою',
                'post_or_page' => 'Сторінка або запис',
                'choose_material' => 'Виберіть матеріал',
                'translate_selected' => 'Перекласти вибране',
                'control_center' => 'Центр керування',
                'control_subtitle' => 'ключі, мовна карта і правила',
                'api_keys_title' => 'Підключення AI та резервні ключі',
                'api_keys_intro' => 'OpenAI та Google налаштовуються у WordPress: Налаштування > Connectors. Тут можна додати прямі резерви DeepSeek і OpenRouter.',
                'api_keys_secure' => 'Ключі DeepSeek і OpenRouter зберігаються лише в базі цього сайту. LinguaRank AI не отримує й не зберігає ключі з WordPress Connectors.',
                'provider_primary' => '1-й провайдер',
                'provider_backup_1' => 'резерв 1',
                'provider_backup_2' => 'резерв 2',
                'provider_mode_label' => 'AI-провайдер',
                'provider_mode_note' => 'Авто використовує стандартний резервний ланцюжок. Ручний режим ставить вибраного провайдера першим.',
                'provider_fallback' => 'Використовувати інших збережених провайдерів, якщо вибраний не відповів',
                'provider_chain_current' => 'Поточний ланцюжок: %s',
                'provider_mode_auto' => 'Авто: OpenAI -> Gemini -> DeepSeek',
                'provider_mode_openai' => 'Спочатку OpenAI',
                'provider_mode_gemini' => 'Спочатку Gemini',
                'provider_mode_deepseek' => 'Спочатку DeepSeek',
                'key_saved_openai' => 'Збережено. Залиште порожнім, щоб не змінювати.',
                'key_missing_openai' => 'Не збережено. Потрібен для основного перекладу.',
                'key_saved_gemini' => 'Збережено. Використовується після OpenAI.',
                'key_missing_gemini' => 'Не збережено. Додайте як резерв.',
                'key_saved_deepseek' => 'Збережено. Використовується третім.',
                'key_missing_deepseek' => 'Не збережено. Можна додати для надійності.',
                'models_endpoints' => 'Моделі та endpoints',
                'models_note' => 'Модель вибирається зі списку, щоб випадкова помилка не ламала переклад. Endpoint зазвичай залишайте без змін.',
                'openai_model' => 'Модель OpenAI',
                'responses_endpoint' => 'Адреса Responses API',
                'gemini_model' => 'Модель Gemini',
                'gemini_endpoint' => 'Базова адреса Gemini API',
                'deepseek_model' => 'Модель DeepSeek',
                'deepseek_endpoint' => 'Адреса DeepSeek API',
                'polylang_targets' => 'Цілі перекладу з Polylang',
                'polylang_targets_note' => 'Позначені мови створюватимуться як окремі записи Polylang. Мова оригіналу автоматично пропускається.',
                'no_polylang_targets' => 'Поки немає доступних цілей. Створіть мови в Polylang і збережіть налаштування.',
                'no_targets_selected' => 'цілі не вибрано',
                'search_materials' => 'Знайти',
                'search_materials_placeholder' => 'Назва або фраза...',
                'clear_search' => 'Скинути',
                'materials_found' => 'Матеріалів: %d',
                'materials_pagination' => 'Сторінки матеріалів',
                'worker_busy' => 'Інший переклад уже обробляється. Це завдання продовжиться автоматично.',
                'unsupported_polylang' => 'У Polylang є slugs без опису в плагіні: %s. Додайте їх нижче в "Додаткові мови".',
                'custom_languages' => 'Додаткові мови',
                'custom_languages_note' => 'Відкрийте каталог, виберіть додаткові мови та збережіть. LinguaRank сам додасть вибрані мови в Polylang, якщо їх ще немає.',
                'missing_custom_languages' => 'У Polylang поки не знайдено: %s. Переклад почне створюватися після додавання цих мов у Polylang.',
                'post_types' => 'Типи записів',
                'post_types_note' => 'Вибирайте тільки матеріали з текстом редактора: записи, сторінки й потрібні публічні CPT. Media/Attachment тут не перекладаються: плагін не змінює файли, картинки, PDF і не створює медіа-дублікати.',
                'timeout' => 'Таймаут API, сек',
                'max_tokens' => 'Максимум токенів відповіді',
                'batch_size' => 'Блоків в одному запиті',
                'use_memory' => 'Використовувати памʼять перекладів',
                'auto_generate' => 'Автоматично перекладати після публікації або оновлення',
                'auto_translate_label' => 'Автопереклад',
                'completed_translations' => 'Готові переклади',
                'errors_label' => 'Помилки',
                'needs_update_label' => 'Потрібно створити/оновити',
                'translation_memory_label' => 'Памʼять перекладів',
                'glossary' => 'Глосарій і правила термінів',
                'glossary_note' => 'Це робочі інструкції для AI, а не візуальна нотатка. Кожен рядок додається в промпт перекладу Gutenberg, звичайного тексту та SEO. Пишіть правила коротко: "FOB = не перекладати" або "ФОП -> sole proprietor англійською".',
                'glossary_placeholder' => "Diia City = Diia City\nФОП -> ФОП / Sole Proprietor / JDG за контекстом\nНазви брендів не перекладати",
                'save_settings' => 'Зберегти налаштування',
                'test_chain' => 'Перевірити AI-ланцюжок',
                'clear_memory' => 'Очистити памʼять перекладів',
                'materials' => 'Матеріали',
                'title' => 'Назва',
                'no_content' => 'Поки немає записів або сторінок для перекладу.',
                'recent_changes' => 'останні зміни',
                'type' => 'Тип',
                'source_language' => 'Мова оригіналу',
                'translations' => 'Переклади',
                'progress' => 'Прогрес',
                'action' => 'Дія',
                'translate' => 'Перекласти',
                'log' => 'Журнал',
                'recent_events' => 'останні події',
                'empty_log' => 'Поки немає подій перекладу.',
                'translated_post_notice' => 'Це перекладений запис Polylang, створений LinguaRank AI.',
                'metabox_title' => 'Irbis переклад сторінки',
                'open_original' => 'Відкрити оригінал #%d',
                'original_language' => 'Мова оригіналу',
                'auto_detect' => 'Автовизначення',
                'detected_as' => 'Зараз визначається як:',
                'source_change_note' => 'Після зміни мови оригіналу збережіть сторінку, потім запускайте генерацію.',
                'source_snapshot' => 'Відбиток оригіналу',
                'generate_translations' => 'Згенерувати переклади',
                'clear_translations' => 'Очистити переклади',
                'not_allowed' => 'Недостатньо прав.',
                'not_allowed_translate' => 'Недостатньо прав для перекладу цього запису.',
                'post_not_found' => 'Запис не знайдено або його тип не ввімкнено в налаштуваннях.',
                'already_translation' => 'Це вже перекладена версія. Запускайте переклад з оригіналу.',
                'translation_done_with_errors' => 'Переклад завершено з помилками. Перевірте статуси мов.',
                'not_allowed_clear' => 'Недостатньо прав для очищення перекладів.',
                'translations_cleared' => 'Переклади очищено.',
                'not_allowed_memory' => 'Недостатньо прав для очищення памʼяті перекладів.',
                'memory_cleared' => 'Памʼять перекладів очищено.',
                'not_allowed_test' => 'Недостатньо прав для перевірки AI-ланцюжка.',
                'chain_ready' => 'AI-ланцюжок підключено. Можна запускати переклад.',
                'chain_failed' => 'AI-провайдери не відповіли: %s',
                'invalid_endpoint' => '%s має бути публічним HTTPS URL. Локальні та private-мережі заблоковано для безпеки.',
                'unexpected_test_response' => 'AI-провайдер повернув неочікувану тестову відповідь.',
                'ai_chain_test_failed' => 'Перевірка AI-ланцюжка не пройшла: %s',
                'provider_answered' => '%s відповів на запит.',
                'provider_skipped' => '%s пропущено: %s',
                'provider_returned_json' => '%s повернув JSON.',
                'provider_json_fallback' => '%1$s JSON fallback: %2$s',
                'missing_all_api_keys' => 'Не задано жоден API key для OpenAI, Gemini або DeepSeek.',
                'all_providers_unavailable' => 'Усі AI-провайдери недоступні. %s',
                'all_json_unavailable' => 'Усі AI-провайдери недоступні для JSON. %s',
                'not_allowed_progress' => 'Недостатньо прав для перегляду прогресу.',
                'started_translation' => 'Переклад запущено.',
                'prepare_translation' => 'Підготовка перекладу.',
                'polylang_inactive_log' => 'Polylang не активний або недоступний.',
                'polylang_inactive_progress' => 'Помилка: Polylang не активний.',
                'polylang_empty_log' => 'У Polylang не налаштовано мови.',
                'polylang_empty_progress' => 'Помилка: у Polylang не налаштовано мови.',
                'no_targets_progress' => 'Немає мов для перекладу.',
                'missing_keys_log' => 'Не вказано жодного AI API key.',
                'missing_keys_progress' => 'Помилка: не вказано жодного AI API key.',
                'already_fresh' => 'Свіжий переклад уже є: %s.',
                'translate_content' => 'Перекладаю Gutenberg-блоки: %s.',
                'translate_title' => 'Перекладаю заголовок: %s.',
                'translate_excerpt' => 'Перекладаю excerpt: %s.',
                'translate_seo' => 'Адаптую SEO і Yoast-поля: %s.',
                'save_polylang' => 'Зберігаю Polylang-версію: %s.',
                'language_done' => 'Готово: %s.',
                'created_updated_log' => 'Переклад створено або оновлено.',
                'language_error' => 'Помилка мовою %s: %s',
                'final_error' => 'Переклад завершено з помилками.',
                'final_done' => 'Готово. Переклади оновлено.',
            ),
            'en' => array(
                'menu_title' => 'LinguaRank AI',
                'polylang_notice' => 'LinguaRank AI: activate Polylang so translations can be created as separate language posts in the admin.',
                'translated_notice' => 'LinguaRank AI: generation is complete. Check language statuses in the "Irbis page translation" box.',
                'cleared_notice' => 'LinguaRank AI: translated pages deleted and statuses cleared.',
                'working' => 'Translating...',
                'done' => 'Done. Translations updated.',
                'cleared' => 'Translations deleted.',
                'failed' => 'The action failed.',
                'testing' => 'Testing...',
                'memory_fragments' => '%d fragments',
                'choose_post_js' => 'Choose a page or post.',
                'waiting' => 'Waiting to start.',
                'source' => 'original',
                'ready' => 'ready',
                'pending' => 'running',
                'error' => 'error',
                'update' => 'update',
                'create' => 'create',
                'connected_key' => 'key connected',
                'need_api_key' => 'API key needed',
                'backup_connected' => 'backup connected',
                'no_key' => 'no key',
                'seo_found' => 'SEO fields found',
                'optional' => 'optional',
                'languages_configured' => 'languages configured',
                'check_languages' => 'check languages',
                'enabled' => 'enabled',
                'manual_mode' => 'manual mode',
                'materials_count' => '%d in review',
                'header_lead' => 'Translation control by Irbis: Polylang duplicates, Gutenberg structure, SEO, and an OpenAI -> Gemini -> DeepSeek -> OpenRouter fallback chain.',

                'tab_queue' => 'Queue',
                'tab_review' => 'Review',
                'tab_seo_audit' => 'SEO Audit',
                'tab_glossary' => 'Glossary',
                'tab_media' => 'Media',
                'tab_strings' => 'Strings',
                'onboarding_title' => 'Setup Guide',
                'onboarding_subtitle' => 'The shortest path to a clean first translation.',
                'onboarding_step_keys' => 'Add at least one AI key.',
                'onboarding_step_languages' => 'Enable Polylang languages.',
                'onboarding_step_content' => 'Choose content types and translate a page.',
                'onboarding_step_review' => 'Open Review and approve the result.',
                'queue_title' => 'Bulk Translation Queue',
                'queue_subtitle' => 'Run many pages one by one without clicking each page manually.',
                'bulk_select_all' => 'Select all visible',
                'bulk_translate' => 'Translate checked',
                'bulk_retry' => 'Retry checked errors',
                'bulk_pause' => 'Pause bulk run',
                'bulk_resume' => 'Resume bulk run',
                'bulk_queue_empty' => 'Select at least one row first.',
                'bulk_queue_done' => 'Bulk queue finished.',
                'queue_status_idle' => 'Idle',
                'queue_status_running' => 'Running',
                'queue_status_done' => 'Done',
                'review_title' => 'Translation Review',
                'review_subtitle' => 'Approve completed versions or send them back for retranslation.',
                'review_needed' => 'needs review',
                'review_approved' => 'approved',
                'review_needs_work' => 'needs work',
                'approve_review' => 'Approve',
                'mark_needs_work' => 'Needs work',
                'review_saved' => 'Review status saved.',
                'visual_review_title' => 'Visual Frontend Review',
                'visual_review_subtitle' => 'Open source and translated pages in real page view without adding buttons to visitors.',
                'open_source' => 'Open source',
                'open_translation' => 'Open translation',
                'seo_audit_title' => 'Multilingual SEO Audit',
                'seo_audit_subtitle' => 'Checks titles, descriptions, slugs, hreflang links, internal links, and translated SEO fields.',
                'seo_audit_ok' => 'No SEO issues found in visible content.',
                'seo_issue_missing_title' => '%s: SEO title is missing.',
                'seo_issue_missing_desc' => '%s: meta description is missing.',
                'seo_issue_same_slug' => '%s: translated slug is identical to source slug.',
                'seo_issue_short_desc' => '%s: meta description is very short.',
                'seo_issue_internal_links' => '%s: internal links still point to source-language posts when translations exist.',
                'media_title' => 'Media Text Helper',
                'media_subtitle' => 'Images are reused, but alt/title/caption text is checked so you know what should be localized manually.',
                'media_no_items' => 'No attached/featured media text found in visible content.',
                'media_same_file_note' => 'Image files stay the same. LinguaRank does not generate heavy translated image files automatically.',
                'strings_title' => 'Polylang Strings',
                'strings_subtitle' => 'Translate registered Polylang strings when Polylang exposes its string table in admin.',
                'strings_translate' => 'Translate missing strings',
                'strings_open_polylang' => 'Open Polylang strings',
                'strings_unavailable' => 'Polylang string API is not available on this screen.',
                'strings_done' => 'Polylang strings translated: %d.',
                'benchmark_title' => 'Provider Benchmark',
                'benchmark_subtitle' => 'Send a tiny test to each saved provider and compare availability and response time.',
                'run_benchmark' => 'Run benchmark',
                'benchmark_ready' => 'Provider benchmark finished.',
                'restore_snapshot' => 'Restore snapshot',
                'snapshot_restored' => 'Latest translation snapshot restored.',
                'no_snapshot' => 'No snapshot is available for this translation.',
                'translated_post_status' => 'Translated post status',
                'status_same' => 'Same as source',
                'status_draft' => 'Draft',
                'status_pending' => 'Pending review',
                'status_private' => 'Private',
                'review_required' => 'Require review after translation',
                'translate_media_meta' => 'Check media alt/caption text',
                'translate_woocommerce_meta' => 'Copy WooCommerce product data safely',
                'translate_polylang_strings' => 'Allow Polylang string translation',
                'auto_retranslate_glossary' => 'Mark translations for review after glossary changes',
                'advanced_features' => 'Advanced translation coverage',
                'advanced_features_note' => 'Rules for protecting manual edits, media, and WooCommerce data.',
                'coverage_badge_quality' => 'QUALITY',
                'coverage_badge_protection' => 'PROTECTION',
                'coverage_badge_media' => 'MEDIA',
                'coverage_badge_woo' => 'WOO',
                'coverage_badge_strings' => 'STRINGS',
                'dashboard_tabs' => 'LinguaRank AI sections',
                'tab_overview' => 'Start',
                'tab_materials' => 'Content',
                'tab_settings' => 'Settings',
                'tab_log' => 'Log',
                'advanced_mode' => 'Advanced mode',
                'advanced_mode_note' => 'Models, API endpoints, and developer options. Usually you can leave this closed.',
                'language_search_placeholder' => 'Search a language, for example Turkish, German, French...',
                'language_exists_polylang' => 'Already in Polylang',
                'language_will_add_polylang' => 'Will be added to Polylang',
                'language_picker_empty' => 'No languages found.',
                'language_added_polylang' => 'Language added to Polylang: %s.',
                'language_add_failed' => '%1$s could not be added to Polylang: %2$s',
                'custom_languages_note' => 'Open the catalog, choose extra languages, and save. LinguaRank will add missing selected languages to Polylang automatically.',
                'polylang_targets_note' => 'Checked languages will be created as separate Polylang posts. The original language is skipped automatically.',
                'quick_translate_title' => 'Quick Translate',
                'quick_translate_subtitle' => 'one-button run',
                'post_or_page' => 'Page or post',
                'choose_material' => 'Choose content',
                'translate_selected' => 'Translate selected',
                'control_center' => 'Control Center',
                'control_subtitle' => 'keys, language map, and rules',
                'api_keys_title' => 'AI Connections And Backup Keys',
                'api_keys_intro' => 'Configure OpenAI and Google in WordPress Settings > Connectors. Optional DeepSeek and OpenRouter backups can be added here.',
                'api_keys_secure' => 'DeepSeek and OpenRouter keys stay in this site database. LinguaRank AI does not receive or store keys managed by WordPress Connectors.',
                'provider_primary' => '1st provider',
                'provider_backup_1' => 'backup 1',
                'provider_backup_2' => 'backup 2',
                'key_saved_openai' => 'Saved. Leave empty to keep it unchanged.',
                'key_missing_openai' => 'Not saved. Needed for primary translation.',
                'key_saved_gemini' => 'Saved. Used after OpenAI.',
                'key_missing_gemini' => 'Not saved. Add it as backup.',
                'key_saved_deepseek' => 'Saved. Used third.',
                'key_missing_deepseek' => 'Not saved. Add it for extra reliability.',
                'models_endpoints' => 'Models And Endpoints',
                'models_note' => 'Models are selected from a list so typos cannot break translation. Usually leave endpoints unchanged.',
                'provider_mode_label' => 'AI Provider',
                'provider_mode_note' => 'Auto keeps the default fallback chain. Manual mode moves the selected provider to the first place.',
                'provider_fallback' => 'Use other saved providers if the selected provider fails',
                'provider_chain_current' => 'Current chain: %s',
                'provider_mode_auto' => 'Auto: OpenAI -> Gemini -> DeepSeek -> OpenRouter',
                'provider_mode_openai' => 'OpenAI first',
                'provider_mode_gemini' => 'Gemini first',
                'provider_mode_deepseek' => 'DeepSeek first',
                'openai_model' => 'OpenAI Model',
                'responses_endpoint' => 'Responses Endpoint',
                'gemini_model' => 'Gemini Model',
                'gemini_endpoint' => 'Gemini Endpoint Base',
                'deepseek_model' => 'DeepSeek Model',
                'deepseek_endpoint' => 'DeepSeek Endpoint',
                'polylang_targets' => 'Translation Targets From Polylang',
                'polylang_targets_note' => 'Checked languages will be created as separate Polylang posts. The original language is skipped automatically.',
                'no_polylang_targets' => 'No available targets yet. Create languages in Polylang and save settings.',
                'no_targets_selected' => 'no targets selected',
                'search_materials' => 'Search',
                'search_materials_placeholder' => 'Title or phrase...',
                'clear_search' => 'Clear',
                'materials_found' => 'Materials: %d',
                'materials_pagination' => 'Material pages',
                'worker_busy' => 'Another translation is being processed. This job will continue automatically.',
                'unsupported_polylang' => 'Polylang has slugs not described in the plugin: %s. Add them below in "Additional Languages".',
                'custom_languages' => 'Additional Languages',
                'custom_languages_note' => 'Open the catalog, choose extra languages, and save. LinguaRank will add missing selected languages to Polylang automatically.',
                'missing_custom_languages' => 'Not found in Polylang yet: %s. Translation will start after these languages are added in Polylang.',
                'post_types' => 'Post Types',
                'post_types_note' => 'Choose only editor-text content: posts, pages, and needed public CPTs. Media/Attachment is not translated here: the plugin does not change files, images, PDFs, or create media duplicates.',
                'timeout' => 'API Timeout, sec',
                'max_tokens' => 'Max Output Tokens',
                'batch_size' => 'Blocks Per Request',
                'use_memory' => 'Use Translation Memory',
                'auto_generate' => 'Translate automatically after publish or update',
                'auto_translate_label' => 'Auto-translate',
                'completed_translations' => 'Ready translations',
                'errors_label' => 'Errors',
                'needs_update_label' => 'Need create/update',
                'translation_memory_label' => 'Translation memory',
                'glossary' => 'Glossary And Term Rules',
                'glossary_note' => 'These are real AI instructions, not a visual note. Every line is added to the prompt for Gutenberg, plain text, and SEO translation. Keep rules short: "FOB = do not translate" or "ФОП -> sole proprietor in English".',
                'glossary_placeholder' => "Diia City = Diia City\nФОП -> sole proprietor / private entrepreneur / JDG by context\nDo not translate brand names",
                'save_settings' => 'Save Settings',
                'test_chain' => 'Test AI Chain',
                'clear_memory' => 'Clear Translation Memory',
                'materials' => 'Content',
                'title' => 'Title',
                'no_content' => 'There are no posts or pages to translate yet.',
                'recent_changes' => 'recent changes',
                'type' => 'Type',
                'source_language' => 'Original Language',
                'translations' => 'Translations',
                'progress' => 'Progress',
                'action' => 'Action',
                'translate' => 'Translate',
                'log' => 'Log',
                'recent_events' => 'recent events',
                'empty_log' => 'No translation events yet.',
                'translated_post_notice' => 'This is a translated Polylang post created by LinguaRank AI.',
                'metabox_title' => 'Irbis Page Translation',
                'open_original' => 'Open original #%d',
                'original_language' => 'Original Language',
                'auto_detect' => 'Auto-detect',
                'detected_as' => 'Currently detected as:',
                'source_change_note' => 'After changing the original language, save the page and then run generation.',
                'source_snapshot' => 'Original Snapshot',
                'generate_translations' => 'Generate Translations',
                'clear_translations' => 'Clear Translations',
                'not_allowed' => 'Not allowed.',
                'not_allowed_translate' => 'You do not have permission to translate this post.',
                'post_not_found' => 'Post not found or its post type is not enabled in settings.',
                'already_translation' => 'This is already a translated version. Run translation from the original.',
                'translation_done_with_errors' => 'Translation finished with errors. Check language statuses.',
                'not_allowed_clear' => 'You do not have permission to clear translations.',
                'translations_cleared' => 'Translated pages deleted and statuses cleared.',
                'not_allowed_memory' => 'You do not have permission to clear translation memory.',
                'memory_cleared' => 'Translation memory cleared.',
                'not_allowed_test' => 'You do not have permission to test the AI chain.',
                'chain_ready' => 'AI chain is connected. You can start translation.',
                'chain_failed' => 'AI providers did not respond: %s',
                'invalid_endpoint' => '%s must be a public HTTPS URL. Local and private networks are blocked for security.',
                'unexpected_test_response' => 'The AI provider returned an unexpected test response.',
                'ai_chain_test_failed' => 'AI chain test failed: %s',
                'provider_answered' => '%s answered the request.',
                'provider_skipped' => '%1$s skipped: %2$s',
                'provider_returned_json' => '%s returned JSON.',
                'provider_json_fallback' => '%1$s JSON fallback: %2$s',
                'missing_all_api_keys' => 'No API key is configured for OpenAI, Gemini, DeepSeek, or OpenRouter.',
                'all_providers_unavailable' => 'All AI providers are unavailable. %s',
                'all_json_unavailable' => 'All AI providers are unavailable for JSON. %s',
                'not_allowed_progress' => 'You do not have permission to view progress.',
                'started_translation' => 'Translation started.',
                'prepare_translation' => 'Preparing translation.',
                'polylang_inactive_log' => 'Polylang is inactive or unavailable.',
                'polylang_inactive_progress' => 'Error: Polylang is inactive.',
                'polylang_empty_log' => 'No languages are configured in Polylang.',
                'polylang_empty_progress' => 'Error: no languages are configured in Polylang.',
                'no_targets_progress' => 'No languages to translate.',
                'missing_keys_log' => 'No AI API key is configured.',
                'missing_keys_progress' => 'Error: no AI API key is configured.',
                'already_fresh' => 'Fresh translation already exists: %s.',
                'translate_content' => 'Translating Gutenberg blocks: %s.',
                'translate_title' => 'Translating title: %s.',
                'translate_excerpt' => 'Translating excerpt: %s.',
                'translate_seo' => 'Adapting SEO and Yoast fields: %s.',
                'save_polylang' => 'Saving Polylang version: %s.',
                'language_done' => 'Done: %s.',
                'created_updated_log' => 'Translation created or updated.',
                'language_error' => 'Error for %1$s: %2$s',
                'final_error' => 'Translation finished with errors.',
                'final_done' => 'Done. Translations updated.',
            ),
        );

        $extra_texts = array(
            'en' => array(
                'translation_mode' => 'Translation Mode',
                'mode_full' => 'Full: content + SEO',
                'mode_content' => 'Content only',
                'mode_seo' => 'SEO only',
                'translate_reusable_blocks' => 'Translate synced patterns',
                'translate_elementor' => 'Translate Elementor widgets and templates',
                'translate_elementor_progress' => 'Translating Elementor widgets: %s.',
                'localize_internal_links' => 'Localize internal links',
                'translate_taxonomy_terms' => 'Translate taxonomy terms',
                'strict_provider_hosts' => 'Strict provider hosts',
                'translate_acf' => 'Translate ACF fields and blocks automatically',
                'translate_custom_meta' => 'Translate selected custom fields',
                'custom_meta_keys' => 'Custom field keys',
                'custom_meta_keys_note' => 'One meta key per line. Use only text fields, for example ACF subtitles, FAQ answers, intro text, or legal notes.',
                'glossary_preset' => 'Glossary Preset',
                'preset_none' => 'No preset',
                'preset_crypto_tax' => 'Crypto tax',
                'preset_legal' => 'Legal',
                'preset_business' => 'Business',
                'preset_it' => 'IT and code',
                'glossary_active_preset_rules' => 'Active preset rules',
                'glossary_preset_empty_rules' => 'No additional preset rules. Base and custom glossary rules remain active.',
                'health_check' => 'Health Check',
                'health_checking' => 'Checking...',
                'health_ready' => 'Health check complete.',
                'health_ok' => 'ok',
                'health_problem' => 'check',
                'strict_hosts_on' => 'Only official provider API hosts are allowed.',
                'strict_hosts_off' => 'Custom public HTTPS provider hosts are allowed.',
                'memory_table_missing' => 'Table missing. Deactivate and activate the plugin once, or reinstall it.',
                'keys_encrypted' => 'Stored API keys are encrypted in the database.',
                'keys_plain_fallback' => 'OpenSSL is unavailable, so WordPress stores keys without plugin-level encryption.',
                'usage_report' => 'Usage And API Diagnostics',
                'usage_requests' => '%1$d requests, about %2$d tokens',
                'usage_last' => 'Last: %1$s, %2$ss',
                'usage_none' => 'No requests yet.',
                'export_settings' => 'Export Settings',
                'import_settings' => 'Import Settings',
                'retry_errors' => 'Retry Errors',
                'no_failed_languages' => 'There are no failed languages to retry.',
                'translate_custom_fields' => 'Translating custom fields: %s.',
                'settings_imported' => 'Settings imported.',
                'translation_queued' => 'Translation queued. Keep this page open while Irbis processes the chunks.',
                'provider_backup_3' => 'backup 3',
                'provider_recommended' => 'recommended',
                'provider_mode_auto' => 'Auto: WordPress AI Client -> DeepSeek -> OpenRouter',
                'provider_mode_wordpress_ai' => 'WordPress AI Client first',
                'provider_mode_openrouter' => 'OpenRouter first',
                'ai_client_available' => 'connector configured',
                'ai_client_connector_missing' => 'No text-generation connector is configured. Open Settings > Connectors.',
                'ai_client_unavailable' => 'not available on this WordPress install',
                'ai_client_key_managed' => 'Keys are managed by WordPress in Settings > Connectors. No key is stored by LinguaRank AI.',
                'ai_client_requires_wp70' => 'Requires WordPress 7.0+ and a configured AI connector.',
                'key_saved_openrouter' => 'Saved. Used as an additional backup.',
                'key_missing_openrouter' => 'Not saved. Add it for access to models through OpenRouter.',
                'openrouter_model' => 'OpenRouter Model',
                'openrouter_endpoint' => 'OpenRouter Endpoint',
                'health_polylang' => 'Polylang',
                'health_ai_client' => 'WordPress AI Client',
                'health_ai_keys' => 'AI providers',
                'health_provider_hosts' => 'Provider hosts',
                'health_memory_table' => 'Memory table',
                'health_openssl' => 'OpenSSL',
                'health_wp_cron' => 'WP-Cron',
                'cancel_translation' => 'Cancel Job',
                'translation_cancelled' => 'Translation job cancelled.',
                'translations_deleted' => '%d translated pages deleted. Statuses cleared.',
                'translation_delete_failed' => 'Some translations could not be deleted: %s',
                'confirm_delete_translations' => 'Delete generated translated pages for this original? This cannot be undone.',
                'qa_title' => 'Quality Check',
                'qa_ok' => 'OK: %d translated versions checked.',
                'qa_warn' => '%1$d issues found across %2$d translated versions.',
                'qa_structure_issue' => '%1$s: structure check failed - %2$s',
                'qa_missing_title' => '%s: title is empty.',
                'qa_missing_seo' => '%1$s: SEO field is missing: %2$s.',
                'qa_slug_same' => '%s: slug matches the original.',
                'cleared_notice' => 'LinguaRank AI: translated pages deleted and statuses cleared.',
                'cleared' => 'Translations deleted.',
                'translations_cleared' => 'Translated pages deleted and statuses cleared.',
                'missing_all_api_keys' => 'No WordPress AI Client connector, DeepSeek key, or OpenRouter key is configured.',
                'header_lead' => 'Translation control by Irbis: Polylang duplicates, Gutenberg structure, SEO, and a WordPress AI Client -> DeepSeek -> OpenRouter fallback chain.',
                'untitled' => '(untitled)',
                'strings_detected' => '%d strings detected.',
                'media_text_summary' => 'ALT: %1$s | Caption: %2$s',
            ),
            'ru' => array(

                'tab_queue' => 'Очередь',
                'tab_review' => 'Проверка',
                'tab_seo_audit' => 'SEO-аудит',
                'tab_glossary' => 'Глоссарий',
                'tab_media' => 'Медиа',
                'tab_strings' => 'Строки',
                'onboarding_title' => 'Быстрый старт',
                'onboarding_subtitle' => 'Короткий путь к первому чистому переводу.',
                'onboarding_step_keys' => 'Добавьте хотя бы один AI-ключ.',
                'onboarding_step_languages' => 'Включите языки Polylang.',
                'onboarding_step_content' => 'Выберите типы материалов и переведите страницу.',
                'onboarding_step_review' => 'Откройте проверку и подтвердите результат.',
                'queue_title' => 'Массовая очередь переводов',
                'queue_subtitle' => 'Переводите много страниц по очереди без ручного запуска каждой страницы.',
                'bulk_select_all' => 'Выбрать все видимые',
                'bulk_translate' => 'Перевести отмеченные',
                'bulk_retry' => 'Повторить ошибки',
                'bulk_pause' => 'Пауза',
                'bulk_resume' => 'Продолжить',
                'bulk_queue_empty' => 'Сначала отметьте хотя бы одну строку.',
                'bulk_queue_done' => 'Массовая очередь завершена.',
                'queue_status_idle' => 'Ожидание',
                'queue_status_running' => 'В работе',
                'queue_status_done' => 'Готово',
                'review_title' => 'Проверка переводов',
                'review_subtitle' => 'Подтверждайте готовые версии или отправляйте их обратно на доработку.',
                'review_needed' => 'нужна проверка',
                'review_approved' => 'подтверждено',
                'review_needs_work' => 'нужна доработка',
                'approve_review' => 'Подтвердить',
                'mark_needs_work' => 'На доработку',
                'review_saved' => 'Статус проверки сохранен.',
                'visual_review_title' => 'Визуальная проверка сайта',
                'visual_review_subtitle' => 'Открывайте оригинал и переводы на сайте без добавления кнопок посетителям.',
                'open_source' => 'Открыть оригинал',
                'open_translation' => 'Открыть перевод',
                'seo_audit_title' => 'Мультиязычный SEO-аудит',
                'seo_audit_subtitle' => 'Проверяет title, description, slug, hreflang, внутренние ссылки и SEO-поля переводов.',
                'seo_audit_ok' => 'SEO-проблем в видимых материалах не найдено.',
                'seo_issue_missing_title' => '%s: не заполнен SEO title.',
                'seo_issue_missing_desc' => '%s: не заполнено meta description.',
                'seo_issue_same_slug' => '%s: slug совпадает с оригиналом.',
                'seo_issue_short_desc' => '%s: meta description слишком короткое.',
                'seo_issue_internal_links' => '%s: внутренние ссылки ведут на исходный язык, хотя переводы существуют.',
                'media_title' => 'Медиа и alt-тексты',
                'media_subtitle' => 'Файлы переиспользуются, но alt/title/caption проверяются, чтобы было понятно, что стоит локализовать вручную.',
                'media_no_items' => 'Медиа-тексты в видимых материалах не найдены.',
                'media_same_file_note' => 'Файлы изображений остаются теми же. LinguaRank не создает тяжелые переведенные картинки автоматически.',
                'strings_title' => 'Строки Polylang',
                'strings_subtitle' => 'Переводит зарегистрированные строки Polylang, если Polylang открывает таблицу строк в админке.',
                'strings_translate' => 'Перевести недостающие строки',
                'strings_open_polylang' => 'Открыть строки Polylang',
                'strings_unavailable' => 'API строк Polylang сейчас недоступен.',
                'strings_done' => 'Строк Polylang переведено: %d.',
                'benchmark_title' => 'Проверка провайдеров',
                'benchmark_subtitle' => 'Отправляет маленький тест каждому сохраненному провайдеру и сравнивает доступность и скорость.',
                'run_benchmark' => 'Запустить проверку',
                'benchmark_ready' => 'Проверка провайдеров завершена.',
                'restore_snapshot' => 'Восстановить слепок',
                'snapshot_restored' => 'Последний слепок перевода восстановлен.',
                'no_snapshot' => 'Для этого перевода нет доступного слепка.',
                'translated_post_status' => 'Статус переведенной записи',
                'status_same' => 'Как у оригинала',
                'status_draft' => 'Черновик',
                'status_pending' => 'На утверждении',
                'status_private' => 'Приватно',
                'review_required' => 'Требовать проверку после перевода',
                'translate_media_meta' => 'Проверять alt/caption медиа',
                'translate_woocommerce_meta' => 'Безопасно копировать данные WooCommerce',
                'translate_polylang_strings' => 'Разрешить перевод строк Polylang',
                'auto_retranslate_glossary' => 'Отправлять переводы на проверку после изменения глоссария',
                'advanced_features' => 'Расширенное покрытие перевода',
                'advanced_features_note' => 'Правила защиты ручных правок, медиа и данных WooCommerce.',
                'coverage_badge_quality' => 'КАЧЕСТВО',
                'coverage_badge_protection' => 'ЗАЩИТА',
                'coverage_badge_media' => 'МЕДИА',
                'coverage_badge_woo' => 'WOO',
                'coverage_badge_strings' => 'СТРОКИ',
                'translation_mode' => 'Режим перевода',
                'mode_full' => 'Полный: контент + SEO',
                'mode_content' => 'Только контент',
                'mode_seo' => 'Только SEO',
                'translate_reusable_blocks' => 'Переводить синхронизированные паттерны',
                'translate_elementor' => 'Переводить виджеты и шаблоны Elementor',
                'translate_elementor_progress' => 'Перевожу виджеты Elementor: %s.',
                'localize_internal_links' => 'Локализовать внутренние ссылки',
                'translate_taxonomy_terms' => 'Переводить категории и теги',
                'strict_provider_hosts' => 'Строгие хосты провайдеров',
                'translate_acf' => 'Автоматически переводить ACF-поля и блоки',
                'translate_custom_meta' => 'Переводить выбранные custom fields',
                'custom_meta_keys' => 'Ключи custom fields',
                'custom_meta_keys_note' => 'Один meta key на строку. Добавляйте только текстовые поля: ACF subtitle, FAQ, intro, legal notes.',
                'glossary_preset' => 'Пресет глоссария',
                'preset_none' => 'Без пресета',
                'preset_crypto_tax' => 'Крипто-налоги',
                'preset_legal' => 'Юридический',
                'preset_business' => 'Бизнес',
                'preset_it' => 'IT и код',
                'glossary_active_preset_rules' => 'Правила выбранного пресета',
                'glossary_preset_empty_rules' => 'Дополнительных правил пресета нет. Базовые и пользовательские правила остаются активными.',
                'health_check' => 'Health Check',
                'health_checking' => 'Проверяю...',
                'health_ready' => 'Проверка завершена.',
                'health_ok' => 'ок',
                'health_problem' => 'проверить',
                'strict_hosts_on' => 'Разрешены только официальные API-хосты провайдеров.',
                'strict_hosts_off' => 'Разрешены кастомные публичные HTTPS API-хосты.',
                'memory_table_missing' => 'Таблица не найдена. Один раз деактивируйте и активируйте плагин или переустановите его.',
                'keys_encrypted' => 'Сохраненные API-ключи шифруются в базе данных.',
                'keys_plain_fallback' => 'OpenSSL недоступен, поэтому WordPress хранит ключи без шифрования на уровне плагина.',
                'usage_report' => 'Расход и диагностика API',
                'usage_requests' => '%d запросов, около %d токенов',
                'usage_last' => 'Последний: %s, %s сек',
                'usage_none' => 'Запросов пока нет.',
                'export_settings' => 'Экспорт настроек',
                'import_settings' => 'Импорт настроек',
                'retry_errors' => 'Повторить ошибки',
                'no_failed_languages' => 'Нет языков с ошибкой для повтора.',
                'translate_custom_fields' => 'Перевожу custom fields: %s.',
                'settings_imported' => 'Настройки импортированы.',
                'translation_queued' => 'Перевод поставлен в очередь. Оставьте страницу открытой, пока Irbis обрабатывает части.',
                'provider_backup_3' => 'резерв 3',
                'provider_recommended' => 'рекомендуется',
                'provider_mode_auto' => 'Авто: WordPress AI Client -> DeepSeek -> OpenRouter',
                'provider_mode_wordpress_ai' => 'Сначала WordPress AI Client',
                'provider_mode_openrouter' => 'Сначала OpenRouter',
                'ai_client_available' => 'коннектор настроен',
                'ai_client_connector_missing' => 'Коннектор для генерации текста не настроен. Откройте Настройки > Connectors.',
                'ai_client_unavailable' => 'недоступен в этой версии WordPress',
                'ai_client_key_managed' => 'Ключи хранятся в WordPress: Настройки > Connectors. LinguaRank AI их не сохраняет.',
                'ai_client_requires_wp70' => 'Нужен WordPress 7.0+ и настроенный AI-коннектор.',
                'key_saved_openrouter' => 'Сохранен. Используется как дополнительный резерв.',
                'key_missing_openrouter' => 'Не сохранен. Добавьте для доступа к моделям через OpenRouter.',
                'openrouter_model' => 'Модель OpenRouter',
                'openrouter_endpoint' => 'Адрес OpenRouter API',
                'health_ai_client' => 'WordPress AI Client',
                'openrouter_model' => 'Модель OpenRouter',
                'models_endpoints' => 'Модели и адреса резервных API',
                'models_note' => 'Здесь настраиваются только прямые резервы DeepSeek и OpenRouter. OpenAI и Google подключаются в WordPress: Настройки > Connectors.',
                'openai_model' => 'Модель OpenAI',
                'responses_endpoint' => 'Адрес OpenAI Responses API',
                'gemini_model' => 'Модель Gemini',
                'gemini_endpoint' => 'Базовый адрес Gemini API',
                'deepseek_model' => 'Модель DeepSeek',
                'deepseek_endpoint' => 'Адрес DeepSeek API',
                'max_tokens' => 'Максимум токенов ответа',
                'batch_size' => 'Блоков за запрос',
                'health_polylang' => 'Polylang',
                'health_ai_keys' => 'AI-ключи',
                'health_provider_hosts' => 'Хосты провайдеров',
                'health_memory_table' => 'Таблица памяти',
                'health_openssl' => 'OpenSSL',
                'health_wp_cron' => 'WP-Cron',
                'cancel_translation' => 'Отменить задачу',
                'translation_cancelled' => 'Задача перевода отменена.',
                'translations_deleted' => 'Удалено страниц перевода: %d. Статусы очищены.',
                'translation_delete_failed' => 'Не удалось удалить часть переводов: %s',
                'confirm_delete_translations' => 'Удалить страницы переводов для этого оригинала? Действие нельзя отменить.',
                'qa_title' => 'Проверка качества',
                'qa_ok' => 'OK: проверено переводов: %d.',
                'qa_warn' => 'Найдено проблем: %d. Проверено переводов: %d.',
                'qa_structure_issue' => '%s: проверка структуры не прошла - %s',
                'qa_missing_title' => '%s: пустой заголовок.',
                'qa_missing_seo' => '%s: SEO-поле не заполнено: %s.',
                'qa_slug_same' => '%s: URL slug совпадает с оригиналом.',
                'cleared_notice' => 'LinguaRank AI: страницы переводов удалены, статусы очищены.',
                'cleared' => 'Переводы удалены.',
                'translations_cleared' => 'Страницы переводов удалены, статусы очищены.',
                'missing_all_api_keys' => 'Не настроен WordPress AI Client и не задан ключ DeepSeek или OpenRouter.',
                'header_lead' => 'Пульт переводов by Irbis: Polylang-дубликаты, Gutenberg-структура, SEO и цепочка WordPress AI Client -> DeepSeek -> OpenRouter.',
                'dashboard_tabs' => 'Разделы LinguaRank AI',
                'tab_overview' => 'Старт',
                'tab_materials' => 'Материалы',
                'tab_settings' => 'Настройки',
                'tab_log' => 'Журнал',
                'advanced_mode' => 'Расширенный режим',
                'advanced_mode_note' => 'Модели, адреса API и настройки для разработчика. Обычно это можно не открывать.',
                'language_search_placeholder' => 'Найдите язык, например Turkish, German, French...',
                'language_exists_polylang' => 'Уже есть в Polylang',
                'language_will_add_polylang' => 'Добавится в Polylang',
                'language_picker_empty' => 'Языки не найдены.',
                'language_added_polylang' => 'Язык добавлен в Polylang: %s.',
                'language_add_failed' => '%s не удалось добавить в Polylang: %s',
                'custom_languages_note' => 'Откройте каталог, выберите дополнительные языки и сохраните. LinguaRank сам добавит выбранные языки в Polylang, если их ещё нет.',
                'polylang_targets_note' => 'Отмеченные языки будут создаваться как отдельные записи Polylang. Язык оригинала автоматически пропускается.',
                'untitled' => '(без названия)',
                'strings_detected' => 'Найдено строк: %d.',
                'media_text_summary' => 'ALT: %1$s | Подпись: %2$s',
            ),
            'uk' => array(

                'tab_queue' => 'Черга',
                'tab_review' => 'Перевірка',
                'tab_seo_audit' => 'SEO-аудит',
                'tab_glossary' => 'Глосарій',
                'tab_media' => 'Медіа',
                'tab_strings' => 'Рядки',
                'onboarding_title' => 'Швидкий старт',
                'onboarding_subtitle' => 'Найкоротший шлях до першого чистого перекладу.',
                'onboarding_step_keys' => 'Додайте хоча б один AI-ключ.',
                'onboarding_step_languages' => 'Увімкніть мови Polylang.',
                'onboarding_step_content' => 'Виберіть типи матеріалів і перекладіть сторінку.',
                'onboarding_step_review' => 'Відкрийте перевірку й підтвердьте результат.',
                'queue_title' => 'Масова черга перекладів',
                'queue_subtitle' => 'Перекладайте багато сторінок по черзі без ручного запуску кожної сторінки.',
                'bulk_select_all' => 'Вибрати всі видимі',
                'bulk_translate' => 'Перекласти позначені',
                'bulk_retry' => 'Повторити помилки',
                'bulk_pause' => 'Пауза',
                'bulk_resume' => 'Продовжити',
                'bulk_queue_empty' => 'Спочатку позначте хоча б один рядок.',
                'bulk_queue_done' => 'Масову чергу завершено.',
                'queue_status_idle' => 'Очікування',
                'queue_status_running' => 'У роботі',
                'queue_status_done' => 'Готово',
                'review_title' => 'Перевірка перекладів',
                'review_subtitle' => 'Підтверджуйте готові версії або відправляйте їх назад на доопрацювання.',
                'review_needed' => 'потрібна перевірка',
                'review_approved' => 'підтверджено',
                'review_needs_work' => 'потрібне доопрацювання',
                'approve_review' => 'Підтвердити',
                'mark_needs_work' => 'На доопрацювання',
                'review_saved' => 'Статус перевірки збережено.',
                'visual_review_title' => 'Візуальна перевірка сайту',
                'visual_review_subtitle' => 'Відкривайте оригінал і переклади на сайті без додавання кнопок відвідувачам.',
                'open_source' => 'Відкрити оригінал',
                'open_translation' => 'Відкрити переклад',
                'seo_audit_title' => 'Багатомовний SEO-аудит',
                'seo_audit_subtitle' => 'Перевіряє title, description, slug, hreflang, внутрішні посилання та SEO-поля перекладів.',
                'seo_audit_ok' => 'SEO-проблем у видимих матеріалах не знайдено.',
                'seo_issue_missing_title' => '%s: не заповнено SEO title.',
                'seo_issue_missing_desc' => '%s: не заповнено meta description.',
                'seo_issue_same_slug' => '%s: slug збігається з оригіналом.',
                'seo_issue_short_desc' => '%s: meta description занадто короткий.',
                'seo_issue_internal_links' => '%s: внутрішні посилання ведуть на вихідну мову, хоча переклади існують.',
                'media_title' => 'Медіа та alt-тексти',
                'media_subtitle' => 'Файли перевикористовуються, але alt/title/caption перевіряються, щоб було зрозуміло, що варто локалізувати вручну.',
                'media_no_items' => 'Медіа-тексти у видимих матеріалах не знайдено.',
                'media_same_file_note' => 'Файли зображень залишаються тими самими. LinguaRank не створює важкі перекладені картинки автоматично.',
                'strings_title' => 'Рядки Polylang',
                'strings_subtitle' => 'Перекладає зареєстровані рядки Polylang, якщо Polylang відкриває таблицю рядків в адмінці.',
                'strings_translate' => 'Перекласти відсутні рядки',
                'strings_open_polylang' => 'Відкрити рядки Polylang',
                'strings_unavailable' => 'API рядків Polylang зараз недоступний.',
                'strings_done' => 'Рядків Polylang перекладено: %d.',
                'benchmark_title' => 'Перевірка провайдерів',
                'benchmark_subtitle' => 'Надсилає маленький тест кожному збереженому провайдеру й порівнює доступність та швидкість.',
                'run_benchmark' => 'Запустити перевірку',
                'benchmark_ready' => 'Перевірку провайдерів завершено.',
                'restore_snapshot' => 'Відновити знімок',
                'snapshot_restored' => 'Останній знімок перекладу відновлено.',
                'no_snapshot' => 'Для цього перекладу немає доступного знімка.',
                'translated_post_status' => 'Статус перекладеного запису',
                'status_same' => 'Як в оригіналу',
                'status_draft' => 'Чернетка',
                'status_pending' => 'На затвердженні',
                'status_private' => 'Приватно',
                'review_required' => 'Вимагати перевірку після перекладу',
                'translate_media_meta' => 'Перевіряти alt/caption медіа',
                'translate_woocommerce_meta' => 'Безпечно копіювати дані WooCommerce',
                'translate_polylang_strings' => 'Дозволити переклад рядків Polylang',
                'auto_retranslate_glossary' => 'Відправляти переклади на перевірку після зміни глосарія',
                'advanced_features' => 'Розширене покриття перекладу',
                'advanced_features_note' => 'Правила захисту ручних правок, медіа та даних WooCommerce.',
                'coverage_badge_quality' => 'ЯКІСТЬ',
                'coverage_badge_protection' => 'ЗАХИСТ',
                'coverage_badge_media' => 'МЕДІА',
                'coverage_badge_woo' => 'WOO',
                'coverage_badge_strings' => 'РЯДКИ',
                'translation_mode' => 'Режим перекладу',
                'mode_full' => 'Повний: контент + SEO',
                'mode_content' => 'Лише контент',
                'mode_seo' => 'Лише SEO',
                'translate_reusable_blocks' => 'Перекладати синхронізовані патерни',
                'translate_elementor' => 'Перекладати віджети й шаблони Elementor',
                'translate_elementor_progress' => 'Перекладаю віджети Elementor: %s.',
                'localize_internal_links' => 'Локалізувати внутрішні посилання',
                'translate_taxonomy_terms' => 'Перекладати категорії та теги',
                'strict_provider_hosts' => 'Суворі хости провайдерів',
                'translate_acf' => 'Автоматично перекладати ACF-поля та блоки',
                'translate_custom_meta' => 'Перекладати вибрані custom fields',
                'custom_meta_keys' => 'Ключі custom fields',
                'custom_meta_keys_note' => 'Один meta key на рядок. Додавайте лише текстові поля: ACF subtitle, FAQ, intro, legal notes.',
                'glossary_preset' => 'Пресет глосарія',
                'preset_none' => 'Без пресета',
                'preset_crypto_tax' => 'Крипто-податки',
                'preset_legal' => 'Юридичний',
                'preset_business' => 'Бізнес',
                'preset_it' => 'IT і код',
                'glossary_active_preset_rules' => 'Правила вибраного пресета',
                'glossary_preset_empty_rules' => 'Додаткових правил пресета немає. Базові та користувацькі правила залишаються активними.',
                'health_check' => 'Health Check',
                'health_checking' => 'Перевіряю...',
                'health_ready' => 'Перевірку завершено.',
                'health_ok' => 'ок',
                'health_problem' => 'перевірити',
                'strict_hosts_on' => 'Дозволено лише офіційні API-хости провайдерів.',
                'strict_hosts_off' => 'Дозволено кастомні публічні HTTPS API-хости.',
                'memory_table_missing' => 'Таблицю не знайдено. Один раз деактивуйте й активуйте плагін або перевстановіть його.',
                'keys_encrypted' => 'Збережені API-ключі шифруються в базі даних.',
                'keys_plain_fallback' => 'OpenSSL недоступний, тому WordPress зберігає ключі без шифрування на рівні плагіна.',
                'usage_report' => 'Витрати та діагностика API',
                'usage_requests' => '%d запитів, близько %d токенів',
                'usage_last' => 'Останній: %s, %s сек',
                'usage_none' => 'Запитів ще немає.',
                'export_settings' => 'Експорт налаштувань',
                'import_settings' => 'Імпорт налаштувань',
                'retry_errors' => 'Повторити помилки',
                'no_failed_languages' => 'Немає мов із помилкою для повтору.',
                'translate_custom_fields' => 'Перекладаю custom fields: %s.',
                'settings_imported' => 'Налаштування імпортовано.',
                'translation_queued' => 'Переклад поставлено в чергу. Залиште сторінку відкритою, поки Irbis обробляє частини.',
                'provider_backup_3' => 'резерв 3',
                'provider_recommended' => 'рекомендовано',
                'provider_mode_auto' => 'Авто: WordPress AI Client -> DeepSeek -> OpenRouter',
                'provider_mode_wordpress_ai' => 'Спочатку WordPress AI Client',
                'provider_mode_openrouter' => 'Спочатку OpenRouter',
                'ai_client_available' => 'конектор налаштовано',
                'ai_client_connector_missing' => 'Конектор для генерації тексту не налаштовано. Відкрийте Налаштування > Connectors.',
                'ai_client_unavailable' => 'недоступний у цій версії WordPress',
                'ai_client_key_managed' => 'Ключі зберігаються у WordPress: Налаштування > Connectors. LinguaRank AI їх не зберігає.',
                'ai_client_requires_wp70' => 'Потрібен WordPress 7.0+ і налаштований AI-конектор.',
                'key_saved_openrouter' => 'Збережено. Використовується як додатковий резерв.',
                'key_missing_openrouter' => 'Не збережено. Додайте для доступу до моделей через OpenRouter.',
                'openrouter_model' => 'Модель OpenRouter',
                'openrouter_endpoint' => 'Адреса OpenRouter API',
                'health_ai_client' => 'WordPress AI Client',
                'openrouter_model' => 'Модель OpenRouter',
                'models_endpoints' => 'Моделі та адреси резервних API',
                'models_note' => 'Тут налаштовуються лише прямі резерви DeepSeek і OpenRouter. OpenAI та Google підключаються у WordPress: Налаштування > Connectors.',
                'openai_model' => 'Модель OpenAI',
                'responses_endpoint' => 'Адреса OpenAI Responses API',
                'gemini_model' => 'Модель Gemini',
                'gemini_endpoint' => 'Базова адреса Gemini API',
                'deepseek_model' => 'Модель DeepSeek',
                'deepseek_endpoint' => 'Адреса DeepSeek API',
                'max_tokens' => 'Максимум токенів відповіді',
                'batch_size' => 'Блоків за запит',
                'health_polylang' => 'Polylang',
                'health_ai_keys' => 'AI-ключі',
                'health_provider_hosts' => 'Хости провайдерів',
                'health_memory_table' => 'Таблиця пам’яті',
                'health_openssl' => 'OpenSSL',
                'health_wp_cron' => 'WP-Cron',
                'cancel_translation' => 'Скасувати завдання',
                'translation_cancelled' => 'Завдання перекладу скасовано.',
                'translations_deleted' => 'Видалено сторінок перекладу: %d. Статуси очищено.',
                'translation_delete_failed' => 'Не вдалося видалити частину перекладів: %s',
                'confirm_delete_translations' => 'Видалити сторінки перекладів для цього оригіналу? Дію не можна скасувати.',
                'qa_title' => 'Перевірка якості',
                'qa_ok' => 'OK: перевірено перекладів: %d.',
                'qa_warn' => 'Знайдено проблем: %d. Перевірено перекладів: %d.',
                'qa_structure_issue' => '%s: перевірка структури не пройшла - %s',
                'qa_missing_title' => '%s: порожній заголовок.',
                'qa_missing_seo' => '%s: SEO-поле не заповнено: %s.',
                'qa_slug_same' => '%s: URL slug збігається з оригіналом.',
                'cleared_notice' => 'LinguaRank AI: сторінки перекладів видалено, статуси очищено.',
                'cleared' => 'Переклади видалено.',
                'translations_cleared' => 'Сторінки перекладів видалено, статуси очищено.',
                'missing_all_api_keys' => 'Не налаштовано WordPress AI Client і не задано ключ DeepSeek або OpenRouter.',
                'header_lead' => 'Пульт перекладів by Irbis: Polylang-дублікати, Gutenberg-структура, SEO і ланцюжок WordPress AI Client -> DeepSeek -> OpenRouter.',
                'dashboard_tabs' => 'Розділи LinguaRank AI',
                'tab_overview' => 'Старт',
                'tab_materials' => 'Матеріали',
                'tab_settings' => 'Налаштування',
                'tab_log' => 'Журнал',
                'advanced_mode' => 'Розширений режим',
                'advanced_mode_note' => 'Моделі, адреси API та налаштування для розробника. Зазвичай це можна не відкривати.',
                'language_search_placeholder' => 'Знайдіть мову, наприклад Turkish, German, French...',
                'language_exists_polylang' => 'Уже є в Polylang',
                'language_will_add_polylang' => 'Додасться в Polylang',
                'language_picker_empty' => 'Мови не знайдено.',
                'language_added_polylang' => 'Мову додано в Polylang: %s.',
                'language_add_failed' => '%s не вдалося додати в Polylang: %s',
                'custom_languages_note' => 'Відкрийте каталог, виберіть додаткові мови та збережіть. LinguaRank сам додасть вибрані мови в Polylang, якщо їх ще немає.',
                'polylang_targets_note' => 'Позначені мови створюватимуться як окремі записи Polylang. Мова оригіналу автоматично пропускається.',
                'untitled' => '(без назви)',
                'strings_detected' => 'Знайдено рядків: %d.',
                'media_text_summary' => 'ALT: %1$s | Підпис: %2$s',
            ),
        );

        $feature_texts = array(
            'en' => array(
                'tab_compatibility' => 'Compatibility',
                'header_api_ready' => 'AI ready',
                'header_api_setup' => 'Set up AI',
                'dashboard_connections' => 'Connections',
                'dashboard_translation' => 'Translation',
                'dashboard_configure' => 'Configure',
                'dashboard_open' => 'Open',
                'dashboard_ready_ratio' => '%1$d of %2$d',
                'material_filter_all' => 'All',
                'material_filter_need' => 'Needs translation',
                'material_filter_errors' => 'With errors',
                'material_filter_ready' => 'Ready',
                'material_state_running' => 'Translation in progress',
                'material_state_waiting' => 'Waiting to start',
                'material_state_ready' => 'Ready for review',
                'material_state_error' => 'Provider error',
                'material_more_actions' => 'More actions',
                'material_open_site' => 'Open on site',
                'queue_activity_summary' => '%1$d active, %2$d errors',
                'settings_changes' => 'Changes:',
                'settings_chain' => 'Provider chain',
                'settings_sub_providers' => 'AI providers',
                'settings_sub_providers_hint' => 'keys, fallback chain, local endpoint',
                'settings_sub_languages' => 'Languages',
                'settings_sub_languages_hint' => 'Polylang targets and translated status',
                'settings_sub_content' => 'Content',
                'settings_sub_content_hint' => 'post types and translation mode',
                'settings_sub_coverage' => 'Coverage and review',
                'settings_sub_coverage_hint' => 'manual edits, media, WooCommerce',
                'settings_sub_advanced' => 'Advanced',
                'settings_sub_advanced_hint' => 'models, API endpoints, request limits',
                'structured_glossary' => 'Structured glossary',
                'structured_glossary_note' => 'Exact terms can apply to every language or only one target language. Preserve rules are also protected before the AI request.',
                'source_term' => 'Source term',
                'target_term' => 'Required translation',
                'target_language' => 'Target language',
                'rule_mode' => 'Rule',
                'rule_translate' => 'Translate as',
                'rule_preserve' => 'Preserve exactly',
                'rule_note' => 'Context note',
                'add_glossary_rule' => 'Add rule',
                'export_glossary' => 'Export CSV',
                'import_glossary' => 'Import CSV',
                'estimate_title' => 'Preflight estimate',
                'estimate_hint' => 'Choose a material to see approximate tokens and API requests before translation.',
                'estimate_summary' => 'About %1$s tokens, %2$s requests, %3$s target languages.',
                'estimate_cost' => 'Estimated cost: %1$s %2$s.',
                'estimate_unavailable' => 'The estimate could not be calculated.',
                'reviewer' => 'Reviewer',
                'reviewer_unassigned' => 'Anyone with review access',
                'reviewer_assigned' => 'Reviewer assigned.',
                'reviewer_assign_failed' => 'This user cannot review translations.',
                'lock_translation' => 'Protect manual edits',
                'unlock_translation' => 'Allow AI overwrite',
                'translation_locked' => 'Manual edits are protected.',
                'translation_unlocked' => 'AI overwrite is allowed.',
                'manual_edit_locked_error' => 'This translation contains protected manual edits. Unlock it in Review before generating again.',
                'manual_edit_lock' => 'Automatically protect manually edited translations',
                'woocommerce_variations' => 'Sync WooCommerce variations and product data',
                'custom_provider' => 'Local / OpenAI-compatible provider',
                'custom_provider_note' => 'For Ollama on this server or a trusted LiteLLM-compatible HTTPS endpoint. The API key is optional for local Ollama.',
                'custom_provider_enable' => 'Enable the custom provider',
                'custom_provider_endpoint' => 'Chat Completions endpoint',
                'custom_provider_model' => 'Model ID',
                'custom_provider_key' => 'Optional API key',
                'custom_endpoint_invalid' => 'Use HTTPS for a public custom endpoint, or HTTP only with localhost/127.0.0.1/::1.',
                'provider_mode_custom' => 'Local / OpenAI-compatible first',
                'token_rates' => 'Optional cost rates',
                'token_rates_note' => 'Enter your provider price per one million input/output tokens. Leave zero to show tokens without money.',
                'input_rate' => 'Input price / 1M',
                'output_rate' => 'Output price / 1M',
                'currency' => 'Currency',
                'diagnostics' => 'Support diagnostics',
                'diagnostics_note' => 'Downloads environment, queue, and recent error data. API keys and glossary text are redacted.',
                'download_diagnostics' => 'Download diagnostics',
                'elementor_matrix' => 'Elementor compatibility matrix',
                'elementor_matrix_note' => 'Registered widgets are inspected locally. Reader-facing controls and repeaters are supported; technical controls remain unchanged.',
                'widget' => 'Widget',
                'reader_controls' => 'Text controls',
                'adapter' => 'Adapter',
                'supported' => 'Supported',
                'no_text_controls' => 'No text controls',
                'qa_score' => 'Quality score: %d/100',
                'all_languages' => 'All languages',
                'delete' => 'Delete',
                'status' => 'Status',
                'elementor_not_active' => 'Elementor is not active, so there are no registered widgets to inspect.',
                'key_saved' => 'Saved',
                'repeaters' => 'repeaters',
                'load_matrix' => 'Load widget matrix',
            ),
            'ru' => array(
                'tab_compatibility' => 'Совместимость',
                'header_api_ready' => 'AI подключен',
                'header_api_setup' => 'Настройте AI',
                'dashboard_connections' => 'Подключения',
                'dashboard_translation' => 'Перевод',
                'dashboard_configure' => 'Настроить',
                'dashboard_open' => 'Открыть',
                'dashboard_ready_ratio' => '%1$d из %2$d',
                'material_filter_all' => 'Все',
                'material_filter_need' => 'Нужен перевод',
                'material_filter_errors' => 'С ошибками',
                'material_filter_ready' => 'Готовы',
                'material_state_running' => 'Перевод идёт',
                'material_state_waiting' => 'Ожидание запуска',
                'material_state_ready' => 'Готово к проверке',
                'material_state_error' => 'Ошибка провайдера',
                'material_more_actions' => 'Другие действия',
                'material_open_site' => 'Открыть на сайте',
                'queue_activity_summary' => 'Активно: %1$d, ошибок: %2$d',
                'settings_changes' => 'Изменений:',
                'settings_chain' => 'Цепочка провайдеров',
                'settings_sub_providers' => 'Провайдеры AI',
                'settings_sub_providers_hint' => 'ключи, резервная цепочка, локальный endpoint',
                'settings_sub_languages' => 'Языки',
                'settings_sub_languages_hint' => 'цели Polylang и статус переводов',
                'settings_sub_content' => 'Контент',
                'settings_sub_content_hint' => 'типы записей и режим перевода',
                'settings_sub_coverage' => 'Покрытие и проверка',
                'settings_sub_coverage_hint' => 'ручные правки, медиа, WooCommerce',
                'settings_sub_advanced' => 'Расширенное',
                'settings_sub_advanced_hint' => 'модели, адреса API и лимиты',
                'structured_glossary' => 'Структурированный глоссарий',
                'structured_glossary_note' => 'Точное правило действует для всех языков или только для выбранного. Термины «не переводить» защищаются еще до запроса к AI.',
                'source_term' => 'Исходный термин',
                'target_term' => 'Обязательный перевод',
                'target_language' => 'Язык перевода',
                'rule_mode' => 'Правило',
                'rule_translate' => 'Переводить как',
                'rule_preserve' => 'Оставлять без изменений',
                'rule_note' => 'Пояснение контекста',
                'add_glossary_rule' => 'Добавить правило',
                'export_glossary' => 'Экспорт CSV',
                'import_glossary' => 'Импорт CSV',
                'estimate_title' => 'Оценка до запуска',
                'estimate_hint' => 'Выберите материал, чтобы увидеть примерное число токенов и API-запросов до перевода.',
                'estimate_summary' => 'Примерно %1$s токенов, %2$s запросов, %3$s целевых языков.',
                'estimate_cost' => 'Ориентировочная стоимость: %1$s %2$s.',
                'estimate_unavailable' => 'Не удалось рассчитать оценку.',
                'reviewer' => 'Проверяющий',
                'reviewer_unassigned' => 'Любой пользователь с доступом',
                'reviewer_assigned' => 'Проверяющий назначен.',
                'reviewer_assign_failed' => 'Этот пользователь не может проверять переводы.',
                'lock_translation' => 'Защитить ручные правки',
                'unlock_translation' => 'Разрешить перезапись AI',
                'translation_locked' => 'Ручные правки защищены.',
                'translation_unlocked' => 'Перезапись AI разрешена.',
                'manual_edit_locked_error' => 'В переводе есть защищенные ручные правки. Сначала разрешите перезапись в разделе «Проверка».',
                'manual_edit_lock' => 'Автоматически защищать переводы с ручными правками',
                'woocommerce_variations' => 'Синхронизировать вариации и данные WooCommerce',
                'custom_provider' => 'Локальный / OpenAI-совместимый провайдер',
                'custom_provider_note' => 'Для Ollama на этом сервере или доверенного LiteLLM-совместимого HTTPS endpoint. Для локальной Ollama ключ необязателен.',
                'custom_provider_enable' => 'Включить пользовательский провайдер',
                'custom_provider_endpoint' => 'Адрес Chat Completions',
                'custom_provider_model' => 'ID модели',
                'custom_provider_key' => 'Необязательный API-ключ',
                'custom_endpoint_invalid' => 'Для внешнего endpoint используйте HTTPS, а HTTP разрешен только для localhost/127.0.0.1/::1.',
                'provider_mode_custom' => 'Сначала локальный / OpenAI-совместимый',
                'token_rates' => 'Необязательный расчет стоимости',
                'token_rates_note' => 'Укажите цену провайдера за миллион входных и выходных токенов. Нули покажут только токены, без суммы.',
                'input_rate' => 'Цена входа / 1 млн',
                'output_rate' => 'Цена выхода / 1 млн',
                'currency' => 'Валюта',
                'diagnostics' => 'Диагностика для поддержки',
                'diagnostics_note' => 'Скачивает данные окружения, очереди и последних ошибок. API-ключи и текст глоссария скрываются.',
                'download_diagnostics' => 'Скачать диагностику',
                'elementor_matrix' => 'Матрица совместимости Elementor',
                'elementor_matrix_note' => 'Плагин локально проверяет зарегистрированные виджеты. Текстовые поля и повторители переводятся, технические настройки сохраняются.',
                'widget' => 'Виджет',
                'reader_controls' => 'Текстовые поля',
                'adapter' => 'Адаптер',
                'supported' => 'Поддерживается',
                'no_text_controls' => 'Нет текстовых полей',
                'qa_score' => 'Оценка качества: %d/100',
                'all_languages' => 'Все языки',
                'delete' => 'Удалить',
                'status' => 'Статус',
                'elementor_not_active' => 'Elementor не активен, поэтому зарегистрированные виджеты недоступны для проверки.',
                'key_saved' => 'Сохранен',
                'repeaters' => 'повторители',
                'load_matrix' => 'Загрузить матрицу виджетов',
            ),
            'uk' => array(
                'tab_compatibility' => 'Сумісність',
                'header_api_ready' => 'AI підключено',
                'header_api_setup' => 'Налаштуйте AI',
                'dashboard_connections' => 'Підключення',
                'dashboard_translation' => 'Переклад',
                'dashboard_configure' => 'Налаштувати',
                'dashboard_open' => 'Відкрити',
                'dashboard_ready_ratio' => '%1$d з %2$d',
                'material_filter_all' => 'Усі',
                'material_filter_need' => 'Потрібен переклад',
                'material_filter_errors' => 'З помилками',
                'material_filter_ready' => 'Готові',
                'material_state_running' => 'Переклад триває',
                'material_state_waiting' => 'Очікування запуску',
                'material_state_ready' => 'Готово до перевірки',
                'material_state_error' => 'Помилка провайдера',
                'material_more_actions' => 'Інші дії',
                'material_open_site' => 'Відкрити на сайті',
                'queue_activity_summary' => 'Активно: %1$d, помилок: %2$d',
                'settings_changes' => 'Змін:',
                'settings_chain' => 'Ланцюжок провайдерів',
                'settings_sub_providers' => 'Провайдери AI',
                'settings_sub_providers_hint' => 'ключі, резервний ланцюжок, локальний endpoint',
                'settings_sub_languages' => 'Мови',
                'settings_sub_languages_hint' => 'цілі Polylang і статус перекладів',
                'settings_sub_content' => 'Контент',
                'settings_sub_content_hint' => 'типи записів і режим перекладу',
                'settings_sub_coverage' => 'Покриття і перевірка',
                'settings_sub_coverage_hint' => 'ручні правки, медіа, WooCommerce',
                'settings_sub_advanced' => 'Розширене',
                'settings_sub_advanced_hint' => 'моделі, адреси API та ліміти',
                'structured_glossary' => 'Структурований глосарій',
                'structured_glossary_note' => 'Точне правило діє для всіх мов або лише для вибраної. Терміни «не перекладати» захищаються ще до запиту до AI.',
                'source_term' => 'Вихідний термін',
                'target_term' => 'Обов’язковий переклад',
                'target_language' => 'Мова перекладу',
                'rule_mode' => 'Правило',
                'rule_translate' => 'Перекладати як',
                'rule_preserve' => 'Залишати без змін',
                'rule_note' => 'Пояснення контексту',
                'add_glossary_rule' => 'Додати правило',
                'export_glossary' => 'Експорт CSV',
                'import_glossary' => 'Імпорт CSV',
                'estimate_title' => 'Оцінка до запуску',
                'estimate_hint' => 'Виберіть матеріал, щоб побачити приблизну кількість токенів і API-запитів до перекладу.',
                'estimate_summary' => 'Приблизно %1$s токенів, %2$s запитів, %3$s цільових мов.',
                'estimate_cost' => 'Орієнтовна вартість: %1$s %2$s.',
                'estimate_unavailable' => 'Не вдалося розрахувати оцінку.',
                'reviewer' => 'Перевіряльник',
                'reviewer_unassigned' => 'Будь-який користувач із доступом',
                'reviewer_assigned' => 'Перевіряльника призначено.',
                'reviewer_assign_failed' => 'Цей користувач не може перевіряти переклади.',
                'lock_translation' => 'Захистити ручні правки',
                'unlock_translation' => 'Дозволити перезапис AI',
                'translation_locked' => 'Ручні правки захищено.',
                'translation_unlocked' => 'Перезапис AI дозволено.',
                'manual_edit_locked_error' => 'У перекладі є захищені ручні правки. Спочатку дозвольте перезапис у розділі «Перевірка».',
                'manual_edit_lock' => 'Автоматично захищати переклади з ручними правками',
                'woocommerce_variations' => 'Синхронізувати варіації та дані WooCommerce',
                'custom_provider' => 'Локальний / OpenAI-сумісний провайдер',
                'custom_provider_note' => 'Для Ollama на цьому сервері або довіреного LiteLLM-сумісного HTTPS endpoint. Для локальної Ollama ключ необов’язковий.',
                'custom_provider_enable' => 'Увімкнути користувацький провайдер',
                'custom_provider_endpoint' => 'Адреса Chat Completions',
                'custom_provider_model' => 'ID моделі',
                'custom_provider_key' => 'Необов’язковий API-ключ',
                'custom_endpoint_invalid' => 'Для зовнішнього endpoint використовуйте HTTPS, а HTTP дозволено лише для localhost/127.0.0.1/::1.',
                'provider_mode_custom' => 'Спочатку локальний / OpenAI-сумісний',
                'token_rates' => 'Необов’язковий розрахунок вартості',
                'token_rates_note' => 'Вкажіть ціну провайдера за мільйон вхідних і вихідних токенів. Нулі покажуть лише токени, без суми.',
                'input_rate' => 'Ціна входу / 1 млн',
                'output_rate' => 'Ціна виходу / 1 млн',
                'currency' => 'Валюта',
                'diagnostics' => 'Діагностика для підтримки',
                'diagnostics_note' => 'Завантажує дані середовища, черги та останніх помилок. API-ключі й текст глосарія приховуються.',
                'download_diagnostics' => 'Завантажити діагностику',
                'elementor_matrix' => 'Матриця сумісності Elementor',
                'elementor_matrix_note' => 'Плагін локально перевіряє зареєстровані віджети. Текстові поля й повторювачі перекладаються, технічні налаштування зберігаються.',
                'widget' => 'Віджет',
                'reader_controls' => 'Текстові поля',
                'adapter' => 'Адаптер',
                'supported' => 'Підтримується',
                'no_text_controls' => 'Немає текстових полів',
                'qa_score' => 'Оцінка якості: %d/100',
                'all_languages' => 'Усі мови',
                'delete' => 'Видалити',
                'status' => 'Статус',
                'elementor_not_active' => 'Elementor не активний, тому зареєстровані віджети недоступні для перевірки.',
                'key_saved' => 'Збережено',
                'repeaters' => 'повторювачі',
                'load_matrix' => 'Завантажити матрицю віджетів',
            ),
        );
        $design_texts = array(
            'en' => array(
                'queue_processing' => 'Processing',
                'queue_work_metrics' => '%1$d active · %2$d materials',
                'glossary_coverage' => 'What the rules cover',
                'glossary_prompt_rules' => 'Prompt rules',
                'glossary_coverage_terms' => 'Terms and abbreviations',
                'glossary_coverage_brands' => 'Brands and programs',
                'glossary_coverage_seo' => 'SEO and meta tags',
                'glossary_coverage_output' => 'Response format',
                'glossary_ai_instructions' => 'Instructions for AI',
                'glossary_insert_example' => 'Insert example',
                'glossary_col_term' => 'Term',
                'glossary_col_translation' => 'Translation',
                'glossary_col_language' => 'Language',
                'glossary_col_rule' => 'Rule',
                'glossary_col_context' => 'Context',
                'glossary_context_placeholder' => 'why this rule is needed',
                'rule_preferred' => 'Preferred variant',
                'glossary_line_summary' => '%d lines · one instruction per line',
                'glossary_short_hint' => 'Keep each rule short and explicit, for example: "FOB = preserve" or "FOP -> sole proprietor in English".',
                'glossary_usage_summary' => '%1$d rules · applied to %2$d materials',
                'token_mode_title' => 'Token usage mode',
                'token_mode_note' => 'All modes keep glossary rules and structure validation. They differ mainly in safe batch size and the number of repeated AI requests.',
                'token_mode_economy' => 'Economy',
                'token_mode_economy_note' => 'Larger safe batches and fewer repeated prompts. Best for many standard pages.',
                'token_mode_balanced' => 'Balanced',
                'token_mode_balanced_note' => 'Recommended balance of token use, speed, and resilience.',
                'token_mode_quality' => 'Maximum reliability',
                'token_mode_quality_note' => 'Smaller batches for complex layouts. Uses more tokens but isolates failures better.',
            ),
            'ru' => array(
                'queue_processing' => 'Обработка идет',
                'queue_work_metrics' => '%1$d активно · %2$d материалов',
                'glossary_coverage' => 'Что покрывают правила',
                'glossary_prompt_rules' => 'Правила промпта',
                'glossary_coverage_terms' => 'Термины и аббревиатуры',
                'glossary_coverage_brands' => 'Бренды и программы',
                'glossary_coverage_seo' => 'SEO и мета-теги',
                'glossary_coverage_output' => 'Формат ответа',
                'glossary_ai_instructions' => 'Инструкции для AI',
                'glossary_insert_example' => 'Вставить пример',
                'glossary_col_term' => 'Термин',
                'glossary_col_translation' => 'Перевод',
                'glossary_col_language' => 'Язык',
                'glossary_col_rule' => 'Правило',
                'glossary_col_context' => 'Контекст',
                'glossary_context_placeholder' => 'зачем это правило',
                'rule_preserve' => 'Не переводить',
                'rule_translate' => 'Точный перевод',
                'rule_preferred' => 'Предпочтительный вариант',
                'glossary_line_summary' => '%d строк · одна инструкция на строку',
                'glossary_short_hint' => 'Пишите коротко и однозначно, например: «FOB = не переводить» или «ФОП -> sole proprietor в английском».',
                'glossary_usage_summary' => 'Правил: %1$d · применяются к %2$d материалам',
                'token_mode_title' => 'Режим расхода токенов',
                'token_mode_note' => 'Во всех режимах сохраняются глоссарий и проверка структуры. Отличается размер безопасных пакетов и число повторяющихся AI-запросов.',
                'token_mode_economy' => 'Экономный',
                'token_mode_economy_note' => 'Более крупные безопасные пакеты и меньше повторов промпта. Для большого числа обычных страниц.',
                'token_mode_balanced' => 'Сбалансированный',
                'token_mode_balanced_note' => 'Рекомендуемый баланс расхода токенов, скорости и надежности.',
                'token_mode_quality' => 'Максимальная надежность',
                'token_mode_quality_note' => 'Небольшие пакеты для сложной верстки. Токенов больше, но ошибки лучше изолируются.',
            ),
            'uk' => array(
                'queue_processing' => 'Обробка триває',
                'queue_work_metrics' => '%1$d активно · %2$d матеріалів',
                'glossary_coverage' => 'Що охоплюють правила',
                'glossary_prompt_rules' => 'Правила промпту',
                'glossary_coverage_terms' => 'Терміни й абревіатури',
                'glossary_coverage_brands' => 'Бренди й програми',
                'glossary_coverage_seo' => 'SEO та метатеги',
                'glossary_coverage_output' => 'Формат відповіді',
                'glossary_ai_instructions' => 'Інструкції для AI',
                'glossary_insert_example' => 'Вставити приклад',
                'glossary_col_term' => 'Термін',
                'glossary_col_translation' => 'Переклад',
                'glossary_col_language' => 'Мова',
                'glossary_col_rule' => 'Правило',
                'glossary_col_context' => 'Контекст',
                'glossary_context_placeholder' => 'навіщо це правило',
                'rule_preserve' => 'Не перекладати',
                'rule_translate' => 'Точний переклад',
                'rule_preferred' => 'Бажаний варіант',
                'glossary_line_summary' => '%d рядків · одна інструкція на рядок',
                'glossary_short_hint' => 'Пишіть коротко й однозначно, наприклад: «FOB = не перекладати» або «ФОП -> sole proprietor англійською».',
                'glossary_usage_summary' => 'Правил: %1$d · застосовуються до %2$d матеріалів',
                'token_mode_title' => 'Режим витрати токенів',
                'token_mode_note' => 'В усіх режимах зберігаються глосарій і перевірка структури. Відрізняється розмір безпечних пакетів і кількість повторних AI-запитів.',
                'token_mode_economy' => 'Економний',
                'token_mode_economy_note' => 'Більші безпечні пакети й менше повторів промпту. Для великої кількості звичайних сторінок.',
                'token_mode_balanced' => 'Збалансований',
                'token_mode_balanced_note' => 'Рекомендований баланс витрати токенів, швидкості та надійності.',
                'token_mode_quality' => 'Максимальна надійність',
                'token_mode_quality_note' => 'Менші пакети для складної верстки. Токенів більше, але помилки краще ізолюються.',
            ),
        );
        $net_texts = array(
            'en' => array(
                'endpoint_kept_previous' => 'The previous working address was kept.',
                'endpoint_not_saved' => 'Nothing was saved for this field.',
                'endpoint_path_added' => 'Added %s to the base URL.',
                'endpoint_saved_as' => 'Saved Chat Completions address: %s.',
                'endpoint_problem_empty' => 'The address is empty.',
                'endpoint_problem_syntax' => 'This is not a complete URL. Example: https://llm.example.com/v1/chat/completions',
                'endpoint_problem_scheme' => 'Use HTTPS for a server that is not on this machine. Plain HTTP is accepted only for localhost, 127.0.0.1 or ::1, or for the address set in LINGUARANK_AI_TRUSTED_ENDPOINT in wp-config.php.',
                'endpoint_problem_credentials' => 'Remove the user name and password from the URL. Put the token into the API key field instead.',
                'endpoint_problem_private' => 'The host is in a private or reserved network (for example 10.x, 172.16-31.x, 192.168.x, 100.64-127.x). WordPress blocks such destinations from the web form. Use a public HTTPS reverse proxy, or let the server owner define LINGUARANK_AI_TRUSTED_ENDPOINT in wp-config.php.',
                'endpoint_problem_ipv6' => 'The WordPress HTTP API does not accept IPv6 literal addresses for external servers. Use a host name.',
                'endpoint_problem_port' => 'WordPress allows external requests only to ports 80, 443 and 8080; port %s is blocked. Publish the server on 443 behind a reverse proxy, or let the server owner define LINGUARANK_AI_TRUSTED_ENDPOINT in wp-config.php.',
                'endpoint_problem_dns' => 'This server cannot resolve the host name right now. Check the spelling and the server DNS, then save again.',
                'endpoint_problem_host' => 'Strict provider hosts is on, so only the official host of this provider is accepted.',
                'custom_endpoint_missing' => 'No Chat Completions address is saved for the custom provider.',
                'provider_empty_body' => 'the server returned an empty response.',
                'provider_html_body' => 'the server returned an HTML page instead of JSON (wrong path, login page, or a proxy error).',
                'provider_bad_json' => 'the response is not valid JSON (%s). It may be truncated.',
                'provider_no_choices' => 'the response has no "choices"; this does not look like a Chat Completions answer.',
                'provider_truncated' => 'the answer was cut off (finish_reason=length, max_tokens=%d). Increase Max output tokens or lower the batch size.',
                'provider_content_filter' => 'the provider stopped the answer with its content filter.',
                'provider_no_text' => 'the response has no message text.',
                'http_auth' => 'the API key was rejected or has no access to this model.',
                'http_not_found' => 'route or model not found. Check that the path %1$s is the Chat Completions route and that the model "%2$s" exists on this server.',
                'http_rate_limit' => 'rate limit or quota reached.',
                'http_retry_after' => 'The server asks to retry after %s.',
                'http_bad_request' => 'the server rejected the request parameters.',
                'http_server_error' => 'the server reported an internal or gateway error.',
                'http_unexpected' => 'unexpected response.',
                'server_said' => 'Server message: %s',
                'transport_blocked_prefix' => 'Request not sent:',
                'transport_blocked' => 'the WordPress HTTP API refused this destination.',
                'transport_dns' => 'DNS: the host name could not be resolved from this server.',
                'transport_tcp' => 'TCP: the connection was refused or the host is unreachable (wrong port, firewall, or the service is not running).',
                'transport_timeout' => 'Timeout: the server did not answer in time. Increase the timeout or reduce the batch size.',
                'transport_tls' => 'TLS: the certificate could not be verified or the secure connection failed.',
                'transport_empty' => 'The server closed the connection without an answer.',
                'transport_reset' => 'The connection was reset while reading the answer.',
                'use_ollama_address' => 'Use the local Ollama address',
                'endpoint_example' => 'Example: http://127.0.0.1:11434/v1/chat/completions (Ollama on this server) or https://llm.example.com/v1/chat/completions',
                'custom_status_incomplete' => 'Setup is not finished: enter the Chat Completions address.',
                'custom_status_mode_local' => 'Local server on this machine',
                'custom_status_mode_public' => 'Public HTTPS server (WordPress HTTP API checks apply)',
                'custom_status_mode_trusted' => 'Trusted address from wp-config.php',
                'custom_status_invalid' => 'The saved address is not usable now:',
                'custom_status_will_send' => 'Requests go to %s',
                'endpoint_modes_help' => 'Supported: a public HTTPS server (ports 443, 80, 8080); a local server on this machine (localhost, 127.0.0.1, ::1, any port, HTTP allowed); a private network or another port only through a public HTTPS reverse proxy, or when the server owner adds define( \'LINGUARANK_AI_TRUSTED_ENDPOINT\', \'http://10.0.0.5:8000/v1/chat/completions\' ); to wp-config.php. A base URL ending in /v1 gets /chat/completions added once.',
                'endpoint_rejected_inline' => 'Not saved:',
                'endpoint_modes_title' => 'Which addresses are accepted?',
                'remove_saved_key' => 'Remove saved key',
                'remove_key_confirm' => 'Remove the saved API key when settings are saved?',
                'test_connection' => 'Test connection',
                'test_connection_note' => 'Sends one short neutral test request with the saved settings of this provider only (no fallback). It may use quota.',
                'test_running' => 'Testing the connection...',
                'test_ok' => '%1$s answered with model %2$s in %3$d ms. The answer follows the translation format.',
                'test_failed' => '%1$s: test failed after %2$d ms. %3$s',
                'test_bad_format' => 'The server answered, but not in the format needed for translation: %s',
                'test_next_save_first' => 'Save the settings first, then run the test.',
                'test_not_configured' => 'This provider is not configured.',
                'test_endpoint' => 'Address: %s',
            ),
            'ru' => array(
                'endpoint_kept_previous' => 'Сохранён прежний рабочий адрес.',
                'endpoint_not_saved' => 'Для этого поля ничего не сохранено.',
                'endpoint_path_added' => 'К базовому адресу добавлено %s.',
                'endpoint_saved_as' => 'Сохранён адрес Chat Completions: %s.',
                'endpoint_problem_empty' => 'Адрес пустой.',
                'endpoint_problem_syntax' => 'Это неполный URL. Пример: https://llm.example.com/v1/chat/completions',
                'endpoint_problem_scheme' => 'Для сервера не на этой машине нужен HTTPS. HTTP допускается только для localhost, 127.0.0.1 или ::1 либо для адреса из LINGUARANK_AI_TRUSTED_ENDPOINT в wp-config.php.',
                'endpoint_problem_credentials' => 'Уберите логин и пароль из URL. Токен укажите в поле API-ключа.',
                'endpoint_problem_private' => 'Хост находится в частной или зарезервированной сети (например 10.x, 172.16-31.x, 192.168.x, 100.64-127.x). WordPress не разрешает такие адреса из веб-формы. Используйте публичный HTTPS reverse proxy или попросите владельца сервера задать LINGUARANK_AI_TRUSTED_ENDPOINT в wp-config.php.',
                'endpoint_problem_ipv6' => 'WordPress HTTP API не принимает IPv6-адреса внешних серверов в виде чисел. Укажите имя хоста.',
                'endpoint_problem_port' => 'WordPress разрешает внешние запросы только на порты 80, 443 и 8080; порт %s заблокирован. Опубликуйте сервер на 443 через reverse proxy или попросите владельца сервера задать LINGUARANK_AI_TRUSTED_ENDPOINT в wp-config.php.',
                'endpoint_problem_dns' => 'Сервер сайта сейчас не может разрешить имя хоста. Проверьте написание и DNS сервера и сохраните ещё раз.',
                'endpoint_problem_host' => 'Включены «Строгие хосты провайдеров», поэтому принимается только официальный хост этого провайдера.',
                'custom_endpoint_missing' => 'Для пользовательского провайдера не сохранён адрес Chat Completions.',
                'provider_empty_body' => 'сервер вернул пустой ответ.',
                'provider_html_body' => 'сервер вернул HTML-страницу вместо JSON (неверный путь, страница входа или ошибка прокси).',
                'provider_bad_json' => 'ответ не является корректным JSON (%s). Возможно, он обрезан.',
                'provider_no_choices' => 'в ответе нет «choices»; это не похоже на ответ Chat Completions.',
                'provider_truncated' => 'ответ обрезан (finish_reason=length, max_tokens=%d). Увеличьте «Макс. токенов ответа» или уменьшите размер пакета.',
                'provider_content_filter' => 'провайдер остановил ответ своим фильтром содержимого.',
                'provider_no_text' => 'в ответе нет текста сообщения.',
                'http_auth' => 'API-ключ отклонён или у него нет доступа к этой модели.',
                'http_not_found' => 'маршрут или модель не найдены. Проверьте, что путь %1$s — это маршрут Chat Completions, а модель «%2$s» есть на этом сервере.',
                'http_rate_limit' => 'достигнут лимит запросов или квоты.',
                'http_retry_after' => 'Сервер просит повторить через %s.',
                'http_bad_request' => 'сервер отклонил параметры запроса.',
                'http_server_error' => 'сервер сообщил о внутренней ошибке или ошибке шлюза.',
                'http_unexpected' => 'неожиданный ответ.',
                'server_said' => 'Сообщение сервера: %s',
                'transport_blocked_prefix' => 'Запрос не отправлен:',
                'transport_blocked' => 'WordPress HTTP API отклонил этот адрес.',
                'transport_dns' => 'DNS: имя хоста не разрешается с этого сервера.',
                'transport_tcp' => 'TCP: соединение отклонено или хост недоступен (неверный порт, файрвол или служба не запущена).',
                'transport_timeout' => 'Таймаут: сервер не ответил вовремя. Увеличьте таймаут или уменьшите пакет.',
                'transport_tls' => 'TLS: не удалось проверить сертификат или установить защищённое соединение.',
                'transport_empty' => 'Сервер закрыл соединение без ответа.',
                'transport_reset' => 'Соединение сброшено во время чтения ответа.',
                'use_ollama_address' => 'Подставить адрес локальной Ollama',
                'endpoint_example' => 'Пример: http://127.0.0.1:11434/v1/chat/completions (Ollama на этом сервере) или https://llm.example.com/v1/chat/completions',
                'custom_status_incomplete' => 'Настройка не завершена: укажите адрес Chat Completions.',
                'custom_status_mode_local' => 'Локальный сервер на этой машине',
                'custom_status_mode_public' => 'Публичный HTTPS-сервер (действуют проверки WordPress HTTP API)',
                'custom_status_mode_trusted' => 'Доверенный адрес из wp-config.php',
                'custom_status_invalid' => 'Сохранённый адрес сейчас нельзя использовать:',
                'custom_status_will_send' => 'Запросы уходят на %s',
                'endpoint_modes_help' => 'Поддерживается: публичный HTTPS-сервер (порты 443, 80, 8080); локальный сервер на этой машине (localhost, 127.0.0.1, ::1, любой порт, можно HTTP); частная сеть или другой порт — только через публичный HTTPS reverse proxy или если владелец сервера добавит в wp-config.php define( \'LINGUARANK_AI_TRUSTED_ENDPOINT\', \'http://10.0.0.5:8000/v1/chat/completions\' );. К базовому адресу, оканчивающемуся на /v1, один раз добавляется /chat/completions.',
                'endpoint_rejected_inline' => 'Не сохранено:',
                'endpoint_modes_title' => 'Какие адреса принимаются?',
                'remove_saved_key' => 'Удалить сохранённый ключ',
                'remove_key_confirm' => 'Удалить сохранённый API-ключ при сохранении настроек?',
                'test_connection' => 'Проверить подключение',
                'test_connection_note' => 'Отправляет один короткий нейтральный тестовый запрос с сохранёнными настройками только этого провайдера (без резервных). Может расходовать квоту.',
                'test_running' => 'Проверяю подключение...',
                'test_ok' => '%1$s ответил моделью %2$s за %3$d мс. Ответ подходит для перевода.',
                'test_failed' => '%1$s: проверка не прошла за %2$d мс. %3$s',
                'test_bad_format' => 'Сервер ответил, но не в формате, нужном для перевода: %s',
                'test_next_save_first' => 'Сначала сохраните настройки, затем запустите проверку.',
                'test_not_configured' => 'Этот провайдер не настроен.',
                'test_endpoint' => 'Адрес: %s',
            ),
            'uk' => array(
                'endpoint_kept_previous' => 'Збережено попередню робочу адресу.',
                'endpoint_not_saved' => 'Для цього поля нічого не збережено.',
                'endpoint_path_added' => 'До базової адреси додано %s.',
                'endpoint_saved_as' => 'Збережено адресу Chat Completions: %s.',
                'endpoint_problem_empty' => 'Адреса порожня.',
                'endpoint_problem_syntax' => 'Це неповний URL. Приклад: https://llm.example.com/v1/chat/completions',
                'endpoint_problem_scheme' => 'Для сервера не на цій машині потрібен HTTPS. HTTP дозволено лише для localhost, 127.0.0.1 або ::1 чи для адреси з LINGUARANK_AI_TRUSTED_ENDPOINT у wp-config.php.',
                'endpoint_problem_credentials' => 'Приберіть логін і пароль з URL. Токен вкажіть у полі API-ключа.',
                'endpoint_problem_private' => 'Хост у приватній або зарезервованій мережі (наприклад 10.x, 172.16-31.x, 192.168.x, 100.64-127.x). WordPress не дозволяє такі адреси з веб-форми. Використайте публічний HTTPS reverse proxy або попросіть власника сервера задати LINGUARANK_AI_TRUSTED_ENDPOINT у wp-config.php.',
                'endpoint_problem_ipv6' => 'WordPress HTTP API не приймає числові IPv6-адреси зовнішніх серверів. Вкажіть ім’я хоста.',
                'endpoint_problem_port' => 'WordPress дозволяє зовнішні запити лише на порти 80, 443 і 8080; порт %s заблоковано. Опублікуйте сервер на 443 через reverse proxy або попросіть власника сервера задати LINGUARANK_AI_TRUSTED_ENDPOINT у wp-config.php.',
                'endpoint_problem_dns' => 'Сервер сайту зараз не може визначити ім’я хоста. Перевірте написання та DNS сервера і збережіть ще раз.',
                'endpoint_problem_host' => 'Увімкнено «Суворі хости провайдерів», тому приймається лише офіційний хост цього провайдера.',
                'custom_endpoint_missing' => 'Для користувацького провайдера не збережено адресу Chat Completions.',
                'provider_empty_body' => 'сервер повернув порожню відповідь.',
                'provider_html_body' => 'сервер повернув HTML-сторінку замість JSON (неправильний шлях, сторінка входу або помилка проксі).',
                'provider_bad_json' => 'відповідь не є коректним JSON (%s). Можливо, її обрізано.',
                'provider_no_choices' => 'у відповіді немає «choices»; це не схоже на відповідь Chat Completions.',
                'provider_truncated' => 'відповідь обрізано (finish_reason=length, max_tokens=%d). Збільште «Макс. токенів відповіді» або зменште розмір пакета.',
                'provider_content_filter' => 'провайдер зупинив відповідь своїм фільтром вмісту.',
                'provider_no_text' => 'у відповіді немає тексту повідомлення.',
                'http_auth' => 'API-ключ відхилено або він не має доступу до цієї моделі.',
                'http_not_found' => 'маршрут або модель не знайдено. Перевірте, що шлях %1$s — це маршрут Chat Completions, а модель «%2$s» є на цьому сервері.',
                'http_rate_limit' => 'досягнуто ліміту запитів або квоти.',
                'http_retry_after' => 'Сервер просить повторити через %s.',
                'http_bad_request' => 'сервер відхилив параметри запиту.',
                'http_server_error' => 'сервер повідомив про внутрішню помилку або помилку шлюзу.',
                'http_unexpected' => 'неочікувана відповідь.',
                'server_said' => 'Повідомлення сервера: %s',
                'transport_blocked_prefix' => 'Запит не надіслано:',
                'transport_blocked' => 'WordPress HTTP API відхилив цю адресу.',
                'transport_dns' => 'DNS: ім’я хоста не визначається з цього сервера.',
                'transport_tcp' => 'TCP: з’єднання відхилено або хост недоступний (неправильний порт, файрвол або служба не запущена).',
                'transport_timeout' => 'Тайм-аут: сервер не відповів вчасно. Збільште тайм-аут або зменште пакет.',
                'transport_tls' => 'TLS: не вдалося перевірити сертифікат або встановити захищене з’єднання.',
                'transport_empty' => 'Сервер закрив з’єднання без відповіді.',
                'transport_reset' => 'З’єднання скинуто під час читання відповіді.',
                'use_ollama_address' => 'Підставити адресу локальної Ollama',
                'endpoint_example' => 'Приклад: http://127.0.0.1:11434/v1/chat/completions (Ollama на цьому сервері) або https://llm.example.com/v1/chat/completions',
                'custom_status_incomplete' => 'Налаштування не завершено: вкажіть адресу Chat Completions.',
                'custom_status_mode_local' => 'Локальний сервер на цій машині',
                'custom_status_mode_public' => 'Публічний HTTPS-сервер (діють перевірки WordPress HTTP API)',
                'custom_status_mode_trusted' => 'Довірена адреса з wp-config.php',
                'custom_status_invalid' => 'Збережену адресу зараз не можна використати:',
                'custom_status_will_send' => 'Запити надсилаються на %s',
                'endpoint_modes_help' => 'Підтримується: публічний HTTPS-сервер (порти 443, 80, 8080); локальний сервер на цій машині (localhost, 127.0.0.1, ::1, будь-який порт, можна HTTP); приватна мережа або інший порт — лише через публічний HTTPS reverse proxy або якщо власник сервера додасть у wp-config.php define( \'LINGUARANK_AI_TRUSTED_ENDPOINT\', \'http://10.0.0.5:8000/v1/chat/completions\' );. До базової адреси, що закінчується на /v1, один раз додається /chat/completions.',
                'endpoint_rejected_inline' => 'Не збережено:',
                'endpoint_modes_title' => 'Які адреси приймаються?',
                'remove_saved_key' => 'Видалити збережений ключ',
                'remove_key_confirm' => 'Видалити збережений API-ключ під час збереження налаштувань?',
                'test_connection' => 'Перевірити підключення',
                'test_connection_note' => 'Надсилає один короткий нейтральний тестовий запит зі збереженими налаштуваннями лише цього провайдера (без резервних). Може витрачати квоту.',
                'test_running' => 'Перевіряю підключення...',
                'test_ok' => '%1$s відповів моделлю %2$s за %3$d мс. Відповідь підходить для перекладу.',
                'test_failed' => '%1$s: перевірка не вдалася за %2$d мс. %3$s',
                'test_bad_format' => 'Сервер відповів, але не у форматі, потрібному для перекладу: %s',
                'test_next_save_first' => 'Спершу збережіть налаштування, потім запустіть перевірку.',
                'test_not_configured' => 'Цей провайдер не налаштовано.',
                'test_endpoint' => 'Адреса: %s',
            ),
        );
        foreach ($net_texts as $locale_key => $net_locale_texts) {
            $design_texts[$locale_key] = array_merge($design_texts[$locale_key] ?? array(), $net_locale_texts);
        }
        foreach ($design_texts as $locale_key => $design_locale_texts) {
            $feature_texts[$locale_key] = array_merge($feature_texts[$locale_key] ?? array(), $design_locale_texts);
        }

        foreach ($feature_texts as $locale_key => $feature_locale_texts) {
            $extra_texts[$locale_key] = array_merge($extra_texts[$locale_key] ?? array(), $feature_locale_texts);
        }

        foreach ($extra_texts as $locale_key => $extra_locale_texts) {
            $texts[$locale_key] = array_merge($texts[$locale_key] ?? array(), $extra_locale_texts);
        }

        $locale = $this->admin_help_locale();
        $text = $texts[$locale][$key] ?? $texts['en'][$key] ?? $key;
        $source_text = $texts['en'][$key] ?? '';
        if ($source_text !== '') {
            // phpcs:ignore WordPress.WP.I18n.LowLevelTranslationFunction,WordPress.WP.I18n.NonSingularStringLiteralText -- Runtime key lookup is mirrored by includes/i18n-catalog.php for extraction.
            $gettext_text = translate($source_text, 'linguarank-ai');
            if ($gettext_text !== $source_text) {
                $text = $gettext_text;
            }
        }

        $text = (string) apply_filters('linguarank_ai_text', $text, (string) $key, $locale);

        if ($replace) {
            $text = vsprintf($text, array_values($replace));
        }

        return $text;
    }

    private function admin_help_text($key) {
        $texts = array(
            'ru' => array(
                'openai_status' => 'Основной провайдер перевода. Если ключ сохранен, плагин сначала пробует OpenAI.',
                'gemini_status' => 'Резервный провайдер. Если OpenAI недоступен или закончился лимит, плагин пробует Gemini.',
                'deepseek_status' => 'Третий провайдер в цепочке. Используется после OpenAI и Gemini, если они не ответили.',
                'yoast_status' => 'Yoast SEO не обязателен, но если он активен, плагин переводит title, description, keywords, social-поля и slug.',
                'polylang_status' => 'Polylang нужен обязательно: через него создаются отдельные языковые записи и связи между флажками.',
                'auto_status' => 'Если включено, после публикации или обновления оригинала перевод запускается автоматически через WP-Cron.',
                'languages_status' => 'Языки, для которых плагин будет создавать версии. Оригинальный язык пропускается.',
                'materials_status' => 'Последние записи и страницы, которые сейчас видны в таблице управления.',
                'completed_status' => 'Сколько языковых версий уже создано и соответствует текущему оригиналу.',
                'errors_status' => 'Сколько переводов завершилось ошибкой. Подробности видны в статусах языков и журнале.',
                'stale_status' => 'Переводы, которые нужно создать или обновить после изменения оригинала или SEO-полей.',
                'memory_status' => 'Кеш одинаковых фрагментов. Ускоряет повторный перевод и снижает расход API.',
                'quick_translate' => 'Выберите материал и нажмите кнопку - плагин создаст все недостающие языковые версии.',
                'quick_post' => 'Здесь отображаются последние оригинальные записи и страницы из выбранных типов.',
                'settings_panel' => 'Настройте AI-цепочку, языковую карту, типы записей, лимиты и глоссарий терминов.',
                'api_keys_panel' => 'Настройте OpenAI или Google в WordPress: Настройки > Connectors. Здесь можно сохранить необязательные прямые резервы DeepSeek и OpenRouter.',
                'openai_key' => 'Вставьте OpenAI API key. Пустое поле при сохранении не удаляет уже сохраненный ключ.',
                'openai_model' => 'ID модели OpenAI. Оставьте значение по умолчанию, если не уверены.',
                'openai_endpoint' => 'Публичный HTTPS endpoint OpenAI Responses API. Локальные адреса блокируются.',
                'gemini_key' => 'Вставьте Gemini API key. Используется как резерв после OpenAI.',
                'gemini_model' => 'Основная модель Gemini. Если она недоступна, плагин попробует встроенный список резервных моделей.',
                'gemini_endpoint' => 'Базовый публичный HTTPS-адрес Gemini Models API без имени модели в конце.',
                'deepseek_key' => 'Вставьте DeepSeek API key. Используется как дополнительный резерв.',
                'deepseek_model' => 'ID модели DeepSeek. Оставьте стандартное значение, если нет точной причины менять.',
                'deepseek_endpoint' => 'Публичный HTTPS endpoint DeepSeek chat completions API.',
                'polylang_languages' => 'Отметьте языки Polylang, под которые нужно создавать дубликаты.',
                'custom_languages' => 'Добавьте языки сверх базовых из каталога. Выбранные языки будут добавлены в Polylang при сохранении настроек.',
                'post_types' => 'Типы материалов, где появится блок перевода и которые будут доступны в таблице.',
                'timeout' => 'Сколько секунд ждать ответ API на один запрос. Для длинных статей лучше 120-300.',
                'max_tokens' => 'Общий лимит на один ответ, включая WordPress AI Client, DeepSeek, OpenRouter и свой сервер. Фактический предел зависит от модели и провайдера.',
                'batch_size' => 'Сколько блоков отправлять в один запрос. Меньше - надежнее, больше - быстрее.',
                'translation_memory' => 'Повторно использует уже переведенные одинаковые фрагменты.',
                'auto_generate' => 'Автоматически запускает перевод после сохранения опубликованного материала.',
                'glossary' => 'Сюда добавляйте правила терминов: бренды, аббревиатуры, FOB/FOP, ESW, визы, юридические слова.',
                'content_table' => 'Таблица показывает оригиналы, текущий язык, статусы переводов и кнопку запуска.',
                'log' => 'Последние события перевода: успешные запросы, резервные провайдеры и ошибки.',
                'source_language' => 'Можно оставить автоопределение или явно выбрать язык оригинала.',
                'source_hash' => 'Короткий слепок текста и SEO-полей. По нему плагин понимает, устарел ли перевод.',
                'status_badges' => 'Показывает по каждому языку: оригинал, готово, нужно обновить или ошибка.',
                'progress' => 'Процент и текущий этап: Gutenberg, заголовок, excerpt, SEO/Yoast или сохранение.',
                'generate_button' => 'Создает или обновляет языковые версии с той же структурой Gutenberg и переведенным SEO.',
                'clear_button' => 'Удаляет созданные страницы переводов для этого оригинала и очищает внутренние статусы.',
            ),
            'uk' => array(
                'openai_status' => 'Основний провайдер перекладу. Якщо ключ збережено, плагін спочатку пробує OpenAI.',
                'gemini_status' => 'Резервний провайдер. Якщо OpenAI недоступний або закінчився ліміт, плагін пробує Gemini.',
                'deepseek_status' => 'Третій провайдер у ланцюжку. Використовується після OpenAI та Gemini, якщо вони не відповіли.',
                'yoast_status' => 'Yoast SEO не обовязковий, але якщо він активний, плагін перекладає title, description, keywords, social-поля і slug.',
                'polylang_status' => 'Polylang потрібен обовязково: через нього створюються окремі мовні записи і звязки між прапорцями.',
                'auto_status' => 'Якщо увімкнено, після публікації або оновлення оригіналу переклад запускається автоматично через WP-Cron.',
                'languages_status' => 'Мови, для яких плагін створюватиме версії. Мова оригіналу пропускається.',
                'materials_status' => 'Останні записи і сторінки, які зараз видно в таблиці керування.',
                'completed_status' => 'Скільки мовних версій уже створено і вони відповідають поточному оригіналу.',
                'errors_status' => 'Скільки перекладів завершилися помилкою. Деталі видно в статусах мов і журналі.',
                'stale_status' => 'Переклади, які потрібно створити або оновити після зміни оригіналу чи SEO-полів.',
                'memory_status' => 'Кеш однакових фрагментів. Прискорює повторний переклад і зменшує витрати API.',
                'quick_translate' => 'Виберіть матеріал і натисніть кнопку - плагін створить усі відсутні мовні версії.',
                'quick_post' => 'Тут відображаються останні оригінальні записи і сторінки з вибраних типів.',
                'settings_panel' => 'Налаштуйте AI-ланцюжок, мовну карту, типи записів, ліміти і глосарій термінів.',
                'api_keys_panel' => 'Налаштуйте OpenAI або Google у WordPress: Налаштування > Connectors. Тут можна зберегти необов’язкові прямі резерви DeepSeek і OpenRouter.',
                'openai_key' => 'Вставте OpenAI API key. Порожнє поле під час збереження не видаляє вже збережений ключ.',
                'openai_model' => 'ID моделі OpenAI. Залиште типове значення, якщо не впевнені.',
                'openai_endpoint' => 'Публічний HTTPS endpoint OpenAI Responses API. Локальні адреси блокуються.',
                'gemini_key' => 'Вставте Gemini API key. Використовується як резерв після OpenAI.',
                'gemini_model' => 'Основна модель Gemini. Якщо вона недоступна, плагін спробує вбудований список резервних моделей.',
                'gemini_endpoint' => 'Базова публічна HTTPS-адреса Gemini Models API без назви моделі наприкінці.',
                'deepseek_key' => 'Вставте DeepSeek API key. Використовується як додатковий резерв.',
                'deepseek_model' => 'ID моделі DeepSeek. Залиште стандартне значення, якщо немає точної причини змінювати.',
                'deepseek_endpoint' => 'Публічний HTTPS endpoint DeepSeek chat completions API.',
                'polylang_languages' => 'Позначте мови Polylang, для яких потрібно створювати дублікати.',
                'custom_languages' => 'Додайте мови понад базові з каталогу. Вибрані мови буде додано в Polylang під час збереження налаштувань.',
                'post_types' => 'Типи матеріалів, де зявиться блок перекладу і які будуть доступні в таблиці.',
                'timeout' => 'Скільки секунд чекати відповідь API на один запит. Для довгих статей краще 120-300.',
                'max_tokens' => 'Спільний ліміт на одну відповідь, зокрема для WordPress AI Client, DeepSeek, OpenRouter і власного сервера. Фактична межа залежить від моделі та провайдера.',
                'batch_size' => 'Скільки блоків надсилати в один запит. Менше - надійніше, більше - швидше.',
                'translation_memory' => 'Повторно використовує вже перекладені однакові фрагменти.',
                'auto_generate' => 'Автоматично запускає переклад після збереження опублікованого матеріалу.',
                'glossary' => 'Сюди додавайте правила термінів: бренди, абревіатури, FOB/FOP, ESW, візи, юридичні слова.',
                'content_table' => 'Таблиця показує оригінали, поточну мову, статуси перекладів і кнопку запуску.',
                'log' => 'Останні події перекладу: успішні запити, резервні провайдери і помилки.',
                'source_language' => 'Можна залишити автовизначення або явно вибрати мову оригіналу.',
                'source_hash' => 'Короткий зліпок тексту і SEO-полів. За ним плагін розуміє, чи застарів переклад.',
                'status_badges' => 'Показує для кожної мови: оригінал, готово, потрібно оновити або помилка.',
                'progress' => 'Відсоток і поточний етап: Gutenberg, заголовок, excerpt, SEO/Yoast або збереження.',
                'generate_button' => 'Створює або оновлює мовні версії з тією ж структурою Gutenberg і перекладеним SEO.',
                'clear_button' => 'Видаляє створені сторінки перекладів для цього оригіналу та очищає внутрішні статуси.',
            ),
            'en' => array(
                'openai_status' => 'Primary translation provider. When the key is saved, the plugin tries OpenAI first.',
                'gemini_status' => 'Backup provider. If OpenAI is unavailable or over quota, the plugin tries Gemini.',
                'deepseek_status' => 'Third provider in the chain. Used after OpenAI and Gemini if they fail.',
                'yoast_status' => 'Yoast SEO is optional, but when active the plugin translates title, description, keywords, social fields, and slug.',
                'polylang_status' => 'Polylang is required: it creates separate language posts and connects them to admin flags.',
                'auto_status' => 'When enabled, publishing or updating the original starts translation through WP-Cron.',
                'languages_status' => 'Languages the plugin creates versions for. The original language is skipped.',
                'materials_status' => 'Recent posts and pages currently shown in the management table.',
                'completed_status' => 'How many language versions are created and match the current original.',
                'errors_status' => 'How many translations ended with an error. Details are in language statuses and the log.',
                'stale_status' => 'Translations that need creation or refresh after source or SEO changes.',
                'memory_status' => 'Cache for identical fragments. It speeds up repeat translations and lowers API usage.',
                'quick_translate' => 'Select content and press the button to create all missing language versions.',
                'quick_post' => 'Shows recent original posts and pages from the selected post types.',
                'settings_panel' => 'Configure the AI chain, language map, post types, limits, and glossary.',
                'api_keys_panel' => 'Configure OpenAI or Google in WordPress Settings > Connectors. Optional DeepSeek and OpenRouter keys can be stored here as direct backups.',
                'openai_key' => 'Paste your OpenAI API key. Leaving this empty does not delete an already saved key.',
                'openai_model' => 'OpenAI model ID. Keep the default unless you know you need another model.',
                'openai_endpoint' => 'Public HTTPS endpoint for the OpenAI Responses API. Local addresses are blocked.',
                'gemini_key' => 'Paste your Gemini API key. It is used as backup after OpenAI.',
                'gemini_model' => 'Primary Gemini model. If unavailable, the plugin tries its built-in fallback model list.',
                'gemini_endpoint' => 'Public HTTPS base endpoint for the Gemini models API, without the model name at the end.',
                'deepseek_key' => 'Paste your DeepSeek API key. It is used as an additional backup.',
                'deepseek_model' => 'DeepSeek model ID. Keep the default unless you have a specific reason to change it.',
                'deepseek_endpoint' => 'Public HTTPS endpoint for the DeepSeek chat completions API.',
                'polylang_languages' => 'Select the Polylang languages that should receive duplicated translations.',
                'custom_languages' => 'Add languages beyond the defaults from the catalog. Missing selected languages are created in Polylang when settings are saved.',
                'post_types' => 'Post types where the translation box appears and that are listed in the table.',
                'timeout' => 'Seconds to wait for one API response. For long articles, 120-300 is safer.',
                'max_tokens' => 'Shared limit per response, including WordPress AI Client, DeepSeek, OpenRouter, and custom endpoints. The effective limit depends on the model and provider.',
                'batch_size' => 'How many blocks to send in one request. Smaller is safer; larger is faster.',
                'translation_memory' => 'Reuses identical fragments that were already translated.',
                'auto_generate' => 'Automatically starts translation after saving published content.',
                'glossary' => 'Add terminology rules here: brands, abbreviations, FOB/FOP, ESW, visas, and legal terms.',
                'content_table' => 'Shows originals, current language, translation statuses, and the run button.',
                'log' => 'Recent translation events: successful requests, fallback providers, and errors.',
                'source_language' => 'Leave auto-detect enabled or explicitly choose the original language.',
                'source_hash' => 'Short fingerprint of text and SEO fields. It tells the plugin when a translation is outdated.',
                'status_badges' => 'Shows each language as original, ready, needs update, or error.',
                'progress' => 'Percent and current step: Gutenberg, title, excerpt, SEO/Yoast, or saving.',
                'generate_button' => 'Creates or updates language versions with the same Gutenberg structure and translated SEO.',
                'clear_button' => 'Deletes generated translated pages for this original and clears internal statuses.',
            ),
        );

        $extra_help = array(
            'en' => array(
                'deepseek_status' => 'Optional direct backup used after WordPress AI Client when its configured connector is unavailable.',
                'provider_mode' => 'Choose which AI provider is tried first. Auto uses WordPress AI Client, then the optional DeepSeek and OpenRouter backups.',
                'provider_fallback' => 'When enabled, Irbis tries the remaining saved providers if the selected provider fails. Disable it to force only the selected provider.',
                'translation_mode' => 'Full translates content and SEO. Content mode skips AI SEO adaptation. SEO mode updates SEO fields and keeps existing translated content when it exists.',
                'translate_reusable_blocks' => 'If the page uses WordPress synced patterns or reusable blocks, the plugin creates translated block versions and points translated pages to them.',
                'translate_elementor' => 'Translates reader-facing controls in standard and third-party Elementor widgets, repeaters, nested containers, Atomic widgets, and referenced saved templates. Layout, CSS, links, media, IDs, and dynamic tags stay unchanged.',
                'localize_internal_links' => 'Internal links in translated content are replaced with links to the corresponding Polylang translation when that translation exists.',
                'translate_taxonomy_terms' => 'Categories, tags, and public taxonomy terms are translated and linked in Polylang when a translated term does not already exist.',
                'strict_provider_hosts' => 'Blocks direct API requests to anything except official DeepSeek and OpenRouter hosts. Disable only for a trusted proxy endpoint.',
                'translate_acf' => 'Detects ACF field types automatically. Text, textarea, WYSIWYG, repeater, group, flexible content, and link labels are translated; URLs, media, IDs, field keys, and layout values stay unchanged.',
                'translate_custom_meta' => 'Enables translation for the meta keys listed below. This is useful for ACF text fields and custom SEO/text fields.',
                'custom_meta_keys' => 'Write exact post meta keys, one per line. Do not include IDs, colors, layout settings, image fields, or technical flags.',
                'glossary_preset' => 'Adds a compact built-in rule set to the AI prompt. Your custom glossary is still included too.',
                'usage_report' => 'Shows approximate plugin-side request and token counts plus the last provider response. Provider billing dashboards are still the source of truth.',
                'retry_button' => 'Runs translation only for languages currently marked as error.',
                'wordpress_ai_status' => 'Recommended WordPress 7.0+ provider-agnostic AI path. Site owners configure connectors once in WordPress settings, and LinguaRank AI does not store those credentials.',
                'wordpress_ai_key' => 'No API key is entered here. Configure an AI provider in Settings > Connectors, then choose WordPress AI Client as the first provider or leave Auto enabled.',
                'openrouter_status' => 'Optional direct backup used after DeepSeek. One OpenRouter key can route requests to several model vendors.',
                'openrouter_key' => 'Paste your OpenRouter API key. It is stored like the other keys and can be used as backup or the first provider.',
                'openrouter_model' => 'OpenRouter model ID selected from the list. Keep the default unless you intentionally route through another model.',
                'openrouter_endpoint' => 'Public HTTPS OpenRouter chat completions endpoint. Usually leave it unchanged.',
                'cancel_button' => 'Stops the current progressive translation job and clears pending language statuses. Already saved translations remain untouched.',
                'clear_button' => 'Deletes generated translated pages for this original and clears plugin statuses. It does not delete the original page.',
                'provider_mode' => 'Choose which AI provider is tried first. Auto uses WordPress AI Client, then the optional DeepSeek and OpenRouter backups.',
                'strict_provider_hosts' => 'Blocks direct API requests to anything except official DeepSeek and OpenRouter hosts. Disable only for a trusted proxy endpoint.',
            ),
            'ru' => array(
                'deepseek_status' => 'Необязательный прямой резерв после WordPress AI Client, если настроенный коннектор недоступен.',
                'provider_mode' => 'Выберите, какой AI-провайдер будет первым. Авто использует WordPress AI Client, затем необязательные резервы DeepSeek и OpenRouter.',
                'provider_fallback' => 'Если включено, Irbis попробует остальные сохраненные провайдеры при ошибке выбранного. Выключите, чтобы принудительно использовать только выбранного провайдера.',
                'translation_mode' => 'Полный режим переводит контент и SEO. Контент-режим пропускает AI SEO. SEO-режим обновляет SEO и сохраняет существующий переведенный контент, если он уже есть.',
                'translate_reusable_blocks' => 'Если страница использует synced patterns или reusable blocks, плагин создаст переведенные версии этих блоков и подставит их в переводы.',
                'translate_elementor' => 'Переводит видимые текстовые поля стандартных и сторонних виджетов Elementor, повторители, вложенные контейнеры, Atomic-виджеты и связанные сохраненные шаблоны. Макет, CSS, ссылки, медиа, ID и динамические теги не меняются.',
                'localize_internal_links' => 'Внутренние ссылки в переводе будут заменяться на ссылки соответствующих Polylang-переводов, если они уже существуют.',
                'translate_taxonomy_terms' => 'Категории, теги и публичные таксономии будут переводиться и связываться в Polylang, если перевода термина еще нет.',
                'strict_provider_hosts' => 'Блокирует прямые API-запросы ко всем хостам, кроме официальных DeepSeek и OpenRouter. Отключайте только для доверенного прокси-адреса.',
                'translate_acf' => 'Автоматически определяет типы полей ACF. Переводит text, textarea, WYSIWYG, repeater, group, flexible content и подписи ссылок; URL, медиа, ID, ключи полей и настройки макета не меняет.',
                'translate_custom_meta' => 'Включает перевод мета-ключей из списка ниже. Полезно для текстовых ACF-полей и кастомных SEO/текстовых полей.',
                'custom_meta_keys' => 'Укажите точные мета-ключи записи, по одному на строку. Не добавляйте ID, цвета, настройки макета, изображения и технические флаги.',
                'glossary_preset' => 'Добавляет короткий встроенный набор правил в AI-промпт. Ваш глоссарий ниже тоже используется.',
                'usage_report' => 'Показывает примерное число запросов/токенов и последний ответ провайдера. Точный биллинг смотрите в кабинетах провайдеров.',
                'retry_button' => 'Запускает перевод только для языков, которые сейчас отмечены ошибкой.',
                'wordpress_ai_status' => 'Рекомендуемый независимый от провайдера способ для WordPress 7.0+. Владелец сайта один раз настраивает коннектор в WordPress, а LinguaRank AI не хранит его ключ.',
                'wordpress_ai_key' => 'Ключ здесь не вводится. Настройте AI-провайдера в Настройки > Connectors, затем выберите WordPress AI Client первым или оставьте режим Авто.',
                'openrouter_status' => 'Необязательный прямой резерв после DeepSeek. Один ключ OpenRouter может направлять запросы к разным моделям.',
                'openrouter_key' => 'Вставьте API-ключ OpenRouter. Он хранится как остальные ключи и может быть резервом или первым провайдером.',
                'openrouter_model' => 'ID модели OpenRouter из списка. Оставьте дефолт, если не нужна другая модель.',
                'openrouter_endpoint' => 'Публичный HTTPS-адрес OpenRouter Chat Completions API. Обычно его не нужно менять.',
                'cancel_button' => 'Останавливает текущую пошаговую задачу и снимает статусы ожидания. Уже сохраненные переводы не трогает.',
                'clear_button' => 'Удаляет созданные страницы переводов этого оригинала и очищает статусы плагина. Оригинал не удаляется.',
                'provider_mode' => 'Выберите, какой AI-провайдер будет первым. Авто использует WordPress AI Client, затем необязательные резервы DeepSeek и OpenRouter.',
                'strict_provider_hosts' => 'Блокирует прямые API-запросы ко всем хостам, кроме официальных DeepSeek и OpenRouter. Отключайте только для доверенного прокси-адреса.',
            ),
            'uk' => array(
                'deepseek_status' => 'Необов’язковий прямий резерв після WordPress AI Client, якщо налаштований конектор недоступний.',
                'provider_mode' => 'Виберіть, який AI-провайдер буде першим. Авто використовує WordPress AI Client, потім необов’язкові резерви DeepSeek і OpenRouter.',
                'provider_fallback' => 'Якщо увімкнено, Irbis спробує інших збережених провайдерів при помилці вибраного. Вимкніть, щоб примусово використовувати лише вибраного провайдера.',
                'translation_mode' => 'Повний режим перекладає контент і SEO. Контент-режим пропускає AI SEO. SEO-режим оновлює SEO й залишає наявний перекладений контент, якщо він уже є.',
                'translate_reusable_blocks' => 'Якщо сторінка використовує synced patterns або reusable blocks, плагін створить перекладені версії цих блоків і підставить їх у переклади.',
                'translate_elementor' => 'Перекладає видимі текстові поля стандартних і сторонніх віджетів Elementor, повторювачі, вкладені контейнери, Atomic-віджети та пов’язані збережені шаблони. Макет, CSS, посилання, медіа, ID і динамічні теги не змінюються.',
                'localize_internal_links' => 'Внутрішні посилання в перекладі замінюються на посилання відповідних Polylang-перекладів, якщо вони вже існують.',
                'translate_taxonomy_terms' => 'Категорії, теги й публічні таксономії перекладаються та зв’язуються в Polylang, якщо перекладу терміна ще немає.',
                'strict_provider_hosts' => 'Блокує прямі API-запити до всіх хостів, крім офіційних DeepSeek і OpenRouter. Вимикайте лише для довіреної проксі-адреси.',
                'translate_acf' => 'Автоматично визначає типи полів ACF. Перекладає text, textarea, WYSIWYG, repeater, group, flexible content і підписи посилань; URL, медіа, ID, ключі полів та налаштування макета не змінює.',
                'translate_custom_meta' => 'Вмикає переклад мета-ключів зі списку нижче. Корисно для текстових ACF-полів і кастомних SEO/текстових полів.',
                'custom_meta_keys' => 'Вкажіть точні мета-ключі запису, по одному на рядок. Не додавайте ID, кольори, налаштування макета, зображення й технічні прапорці.',
                'glossary_preset' => 'Додає короткий вбудований набір правил в AI-промпт. Ваш глосарій нижче теж використовується.',
                'usage_report' => 'Показує приблизну кількість запитів/токенів і останню відповідь провайдера. Точний білінг дивіться в кабінетах провайдерів.',
                'retry_button' => 'Запускає переклад лише для мов, які зараз позначені помилкою.',
                'wordpress_ai_status' => 'Рекомендований незалежний від провайдера спосіб для WordPress 7.0+. Власник сайту один раз налаштовує конектор у WordPress, а LinguaRank AI не зберігає його ключ.',
                'wordpress_ai_key' => 'Ключ тут не вводиться. Налаштуйте AI-провайдера в Налаштування > Connectors, потім виберіть WordPress AI Client першим або залиште режим Авто.',
                'openrouter_status' => 'Необов’язковий прямий резерв після DeepSeek. Один ключ OpenRouter може спрямовувати запити до різних моделей.',
                'openrouter_key' => 'Вставте API-ключ OpenRouter. Він зберігається як інші ключі і може бути резервом або першим провайдером.',
                'openrouter_model' => 'ID моделі OpenRouter зі списку. Залиште дефолт, якщо не потрібна інша модель.',
                'openrouter_endpoint' => 'Публічна HTTPS-адреса OpenRouter Chat Completions API. Зазвичай її не потрібно міняти.',
                'cancel_button' => 'Зупиняє поточне поетапне завдання і знімає статуси очікування. Вже збережені переклади не чіпає.',
                'clear_button' => 'Видаляє створені сторінки перекладів цього оригіналу і очищає статуси плагіна. Оригінал не видаляється.',
                'provider_mode' => 'Виберіть, який AI-провайдер буде першим. Авто використовує WordPress AI Client, потім необов’язкові резерви DeepSeek і OpenRouter.',
                'strict_provider_hosts' => 'Блокує прямі API-запити до всіх хостів, крім офіційних DeepSeek і OpenRouter. Вимикайте лише для довіреної проксі-адреси.',
            ),
        );

        foreach ($extra_help as $locale_key => $extra_locale_texts) {
            $texts[$locale_key] = array_merge($texts[$locale_key] ?? array(), $extra_locale_texts);
        }

        $locale = $this->admin_help_locale();
        $text = $texts[$locale][$key] ?? $texts['en'][$key] ?? '';
        $source_text = $texts['en'][$key] ?? '';
        if ($source_text !== '') {
            // phpcs:ignore WordPress.WP.I18n.LowLevelTranslationFunction,WordPress.WP.I18n.NonSingularStringLiteralText -- Runtime key lookup is mirrored by includes/i18n-catalog.php for extraction.
            $gettext_text = translate($source_text, 'linguarank-ai');
            if ($gettext_text !== $source_text) {
                $text = $gettext_text;
            }
        }

        return $text;
    }

    private function admin_help($key) {
        $text = $this->admin_help_text($key);
        if ($text === '') {
            return '';
        }

        return '<span class="linguarank-ai-help" tabindex="0" role="note" aria-label="' . esc_attr($text) . '" data-linguarank-ai-tooltip="' . esc_attr($text) . '">?</span>';
    }

    private function allowed_admin_html() {
        $global_attributes = array(
            'id'                                      => true,
            'class'                                   => true,
            'style'                                   => true,
            'title'                                   => true,
            'role'                                    => true,
            'tabindex'                                => true,
            'hidden'                                  => true,
            'aria-hidden'                             => true,
            'aria-label'                              => true,
            'data-language'                           => true,
            'data-linguarank-ai-benchmark-output'     => true,
            'data-linguarank-ai-bulk-action'          => true,
            'data-linguarank-ai-bulk-post'            => true,
            'data-linguarank-ai-bulk-state'           => true,
            'data-linguarank-ai-global-result'        => true,
            'data-linguarank-ai-health-output'        => true,
            'data-linguarank-ai-language-card'        => true,
            'data-linguarank-ai-language-empty'       => true,
            'data-linguarank-ai-language-grid'        => true,
            'data-linguarank-ai-language-search'      => true,
            'data-linguarank-ai-memory-count'         => true,
            'data-linguarank-ai-memory-result'        => true,
            'data-linguarank-ai-progress'             => true,
            'data-linguarank-ai-progress-for'         => true,
            'data-linguarank-ai-progress-global'      => true,
            'data-linguarank-ai-qa-for'               => true,
            'data-linguarank-ai-queue-card'           => true,
            'data-linguarank-ai-result-for'            => true,
            'data-linguarank-ai-review-card'          => true,
            'data-linguarank-ai-review-status'        => true,
            'data-linguarank-ai-row'                  => true,
            'data-linguarank-ai-search'               => true,
            'data-linguarank-ai-select-visible'       => true,
            'data-linguarank-ai-status-shell'         => true,
            'data-linguarank-ai-strings-result'       => true,
            'data-linguarank-ai-tab'                  => true,
            'data-linguarank-ai-tab-panel'            => true,
            'data-linguarank-ai-tooltip'              => true,
            'data-post-id'                            => true,
            'data-review-action'                      => true,
            'data-translation-id'                     => true,
            'data-language'                           => true,
            'data-locked'                             => true,
            'data-linguarank-ai-estimate'             => true,
            'data-linguarank-ai-glossary'             => true,
            'data-linguarank-ai-glossary-row'         => true,
            'data-linguarank-ai-glossary-rows'        => true,
            'data-linguarank-ai-glossary-template'    => true,
            'data-linguarank-ai-reviewer'             => true,
            'data-linguarank-ai-test-output'          => true,
            'data-provider'                           => true,
            'data-endpoint'                           => true,
            'data-target'                             => true,
            'data-confirm'                            => true,
            'aria-describedby'                        => true,
            'aria-invalid'                            => true,
            'aria-live'                               => true,
        );
        $allowed = wp_kses_allowed_html('post');

        foreach ($allowed as $tag => $attributes) {
            $allowed[$tag] = array_merge($attributes, $global_attributes);
        }

        $control_tags = array(
            'form' => array(
                'method' => true,
                'action' => true,
                'enctype' => true,
            ),
            'button' => array(
                'type'     => true,
                'name'     => true,
                'value'    => true,
                'disabled' => true,
            ),
            'input' => array(
                'type'         => true,
                'name'         => true,
                'value'        => true,
                'checked'      => true,
                'disabled'     => true,
                'readonly'     => true,
                'required'     => true,
                'min'          => true,
                'max'          => true,
                'step'         => true,
                'placeholder'  => true,
                'autocomplete' => true,
                'spellcheck'   => true,
                'inputmode'    => true,
                'accept'       => true,
                'maxlength'    => true,
            ),
            'option' => array(
                'value'    => true,
                'selected' => true,
                'disabled' => true,
            ),
            'select' => array(
                'name'     => true,
                'multiple' => true,
                'disabled' => true,
                'required' => true,
            ),
            'textarea' => array(
                'name'         => true,
                'rows'         => true,
                'cols'         => true,
                'placeholder'  => true,
                'disabled'     => true,
                'readonly'     => true,
                'required'     => true,
                'autocomplete' => true,
                'spellcheck'   => true,
            ),
            'template' => array(
                'data-linguarank-ai-glossary-template' => true,
            ),
        );

        foreach ($control_tags as $tag => $attributes) {
            $allowed[$tag] = array_merge($global_attributes, $attributes);
        }

        return $allowed;
    }

    private function yoast_active() {
        return defined('WPSEO_VERSION') || class_exists('WPSEO_Options') || function_exists('YoastSEO');
    }

    private function can_translate_post($post_id) {
        return current_user_can('manage_options')
            || (current_user_can('linguarank_ai_translate_posts') && current_user_can('edit_post', absint($post_id)));
    }

    private function can_review_translation($post_id, $language = '') {
        if (current_user_can('manage_options')) {
            return true;
        }
        if (!current_user_can('linguarank_ai_review_translations') || !current_user_can('edit_post', absint($post_id))) {
            return false;
        }
        $assigned = $language ? LinguaRank_AI_Workflow::reviewer($post_id, $language) : 0;

        return !$assigned || $assigned === get_current_user_id();
    }

    private function review_status_meta_key($language) {
        return $this->meta_key('review', $language);
    }

    private function review_status_for_language($post_id, $language) {
        $status = sanitize_key((string) get_post_meta(absint($post_id), $this->review_status_meta_key($language), true));
        return in_array($status, array('needs_review', 'approved', 'needs_work'), true) ? $status : 'needs_review';
    }

    private function review_status_label($status) {
        $status = sanitize_key((string) $status);
        if ($status === 'approved') {
            return $this->t('review_approved');
        }
        if ($status === 'needs_work') {
            return $this->t('review_needs_work');
        }
        return $this->t('review_needed');
    }

    private function set_review_status($post_id, $language, $status) {
        $post_id = absint($post_id);
        $language = $this->normalize_language_code($language);
        $status = sanitize_key((string) $status);
        if (!$post_id || !in_array($language, $this->language_codes(), true) || !in_array($status, array('needs_review', 'approved', 'needs_work'), true)) {
            return false;
        }
        update_post_meta($post_id, $this->review_status_meta_key($language), $status);
        $translation_id = absint(get_post_meta($post_id, $this->meta_key('post', $language), true));
        if ($translation_id) {
            update_post_meta($translation_id, '_linguarank_ai_review_status', $status);
        }
        return true;
    }

    private function mark_completed_translations_for_review($reason = '') {
        update_option(self::REVIEW_QUEUE_KEY, array(
            'offset' => 0,
            'reason' => $this->safe_substr(wp_strip_all_tags((string) $reason), 0, 200),
            'updated' => time(),
        ), false);
        if (!wp_next_scheduled(self::REVIEW_CRON_HOOK)) {
            wp_schedule_single_event(time() + 5, self::REVIEW_CRON_HOOK);
        }
    }

    public function process_review_marking_batch() {
        $state = get_option(self::REVIEW_QUEUE_KEY, array());
        if (!is_array($state) || !$state) {
            return;
        }

        $batch_size = 25;
        $offset = absint($state['offset'] ?? 0);
        $posts = get_posts(array(
            'post_type' => $this->option('post_types', array('post', 'page')),
            'post_status' => array('publish', 'draft', 'future', 'private', 'pending'),
            'numberposts' => $batch_size,
            'offset' => $offset,
            'fields' => 'all',
            'orderby' => 'ID',
            'order' => 'ASC',
            'update_post_term_cache' => false,
            'no_found_rows' => true,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Keeps translated copies out of a bounded maintenance batch.
            'meta_query' => array(
                array(
                    'key' => '_linguarank_ai_source_post_id',
                    'compare' => 'NOT EXISTS',
                ),
            ),
            'suppress_filters' => false,
        ));
        foreach ($posts as $post) {
            if ($this->is_translation_post($post->ID)) {
                continue;
            }
            foreach ($this->translation_status_data($post->ID) as $item) {
                if (($item['status'] ?? '') === 'completed' && !empty($item['language'])) {
                    $this->set_review_status($post->ID, $item['language'], 'needs_review');
                }
            }
        }

        if (count($posts) >= $batch_size) {
            $state['offset'] = $offset + count($posts);
            $state['updated'] = time();
            update_option(self::REVIEW_QUEUE_KEY, $state, false);
            if (!wp_next_scheduled(self::REVIEW_CRON_HOOK)) {
                wp_schedule_single_event(time() + 10, self::REVIEW_CRON_HOOK);
            }
            return;
        }

        delete_option(self::REVIEW_QUEUE_KEY);
        $reason = (string) ($state['reason'] ?? '');
        if ($reason !== '') {
            $this->record_log('info', $reason);
        }
    }

    private function translation_snapshot_meta_key() {
        return '_linguarank_ai_translation_snapshots';
    }

    private function seo_meta_keys_for_snapshot() {
        return array(
            '_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_yoast_wpseo_focuskw', '_yoast_wpseo_metakeywords', '_yoast_wpseo_focuskeywords', '_yoast_wpseo_keywordsynonyms',
            'rank_math_title', 'rank_math_description', 'rank_math_focus_keyword', '_seopress_titles_title', '_seopress_titles_desc', '_seopress_analysis_target_kw',
            '_aioseo_title', '_aioseo_description', '_aioseo_keywords', 'aioseo_title', 'aioseo_description', 'aioseo_keywords',
            'uas_seo_title', '_uas_seo_title', 'uas_seo_description', '_uas_seo_description', 'uas_seo_keywords', '_uas_seo_keywords', 'uas_seo_slug', '_uas_seo_slug',
        );
    }

    private function save_translation_snapshot($source_post_id, $translation_post_id, $language) {
        $translation = get_post(absint($translation_post_id));
        if (!$translation || $translation->post_status === 'auto-draft') {
            return;
        }
        $meta = array();
        foreach ($this->seo_meta_keys_for_snapshot() as $meta_key) {
            $value = get_post_meta($translation->ID, $meta_key, true);
            if ($value !== '') {
                $meta[$meta_key] = $value;
            }
        }
        foreach (array('_elementor_data', '_elementor_edit_mode', '_elementor_template_type', '_elementor_page_settings', '_elementor_version', '_elementor_pro_version') as $meta_key) {
            $value = get_post_meta($translation->ID, $meta_key, true);
            if ($value !== '') {
                $meta[$meta_key] = $value;
            }
        }
        $snapshots = get_post_meta($translation->ID, $this->translation_snapshot_meta_key(), true);
        $snapshots = is_array($snapshots) ? $snapshots : array();
        array_unshift($snapshots, array(
            'time' => time(),
            'source_post_id' => absint($source_post_id),
            'language' => sanitize_key($language),
            'post_title' => $translation->post_title,
            'post_content' => $translation->post_content,
            'post_excerpt' => $translation->post_excerpt,
            'post_name' => $translation->post_name,
            'post_status' => $translation->post_status,
            'meta' => $meta,
        ));
        update_post_meta($translation->ID, $this->translation_snapshot_meta_key(), wp_slash(array_slice($snapshots, 0, 5)));
    }

    private function latest_translation_snapshot($translation_post_id) {
        $snapshots = get_post_meta(absint($translation_post_id), $this->translation_snapshot_meta_key(), true);
        $snapshots = is_array($snapshots) ? $snapshots : array();
        return isset($snapshots[0]) && is_array($snapshots[0]) ? $snapshots[0] : array();
    }

    private function restore_latest_translation_snapshot($translation_post_id) {
        $translation_post_id = absint($translation_post_id);
        $snapshot = $this->latest_translation_snapshot($translation_post_id);
        if (!$translation_post_id || !$snapshot || !current_user_can('edit_post', $translation_post_id)) {
            return false;
        }
        $post_data = array(
            'ID' => $translation_post_id,
            'post_title' => (string) ($snapshot['post_title'] ?? ''),
            'post_content' => (string) ($snapshot['post_content'] ?? ''),
            'post_excerpt' => (string) ($snapshot['post_excerpt'] ?? ''),
            'post_name' => (string) ($snapshot['post_name'] ?? ''),
            'post_status' => sanitize_key((string) ($snapshot['post_status'] ?? 'draft')),
        );
        $result = wp_update_post(wp_slash($post_data), true);
        if (is_wp_error($result)) {
            return false;
        }
        foreach ((array) ($snapshot['meta'] ?? array()) as $meta_key => $value) {
            $meta_key = sanitize_key($meta_key) === $meta_key ? $meta_key : preg_replace('/[^A-Za-z0-9_\-:]/', '', (string) $meta_key);
            if ($meta_key !== '') {
                update_post_meta($translation_post_id, $meta_key, wp_slash($value));
            }
        }
        delete_post_meta($translation_post_id, '_elementor_css');
        delete_post_meta($translation_post_id, '_elementor_element_cache');
        return true;
    }

    private function source_language_label($post) {
        $languages = $this->languages_config();
        $source_language = $this->post_source_language($post);
        $info = $languages[$source_language] ?? array('flag' => '', 'native' => strtoupper($source_language));
        return trim((string) ($info['native'] ?? strtoupper($source_language)));
    }

    private function queue_items($posts) {
        $items = array();
        foreach ($posts as $post) {
            $progress = $this->progress_data($post->ID);
            $job = $this->translation_job_state($post->ID);
            $items[] = array('post' => $post, 'progress' => $progress, 'running' => !empty($job) || !empty($progress['running']), 'errors' => $this->has_status_errors($post->ID));
        }
        return $items;
    }

    private function review_items($posts) {
        if ($this->dashboard_rendering && is_array($this->dashboard_review_cache)) {
            return $this->dashboard_review_cache;
        }

        $items = array();
        foreach ($posts as $post) {
            foreach ($this->translation_status_data($post->ID) as $status_item) {
                if (($status_item['status'] ?? '') !== 'completed' || empty($status_item['translation_post_id'])) {
                    continue;
                }
                $language = sanitize_key($status_item['language'] ?? '');
                if (!$this->can_review_translation($post->ID, $language)) {
                    continue;
                }
                $translation_id = absint($status_item['translation_post_id']);
                $translation = $translation_id ? get_post($translation_id) : null;
                if (!$translation) {
                    continue;
                }
                $items[] = array(
                    'source' => $post,
                    'translation' => $translation,
                    'language' => $language,
                    'language_label' => trim((string) ($status_item['native'] ?? strtoupper($language))),
                    'review_status' => $this->review_status_for_language($post->ID, $language),
                    'has_snapshot' => (bool) $this->latest_translation_snapshot($translation_id),
                    'reviewer_id' => LinguaRank_AI_Workflow::reviewer($post->ID, $language),
                    'manual_lock' => LinguaRank_AI_Workflow::is_locked($translation_id),
                );
            }
        }
        if ($this->dashboard_rendering) {
            $this->dashboard_review_cache = $items;
        }

        return $items;
    }

    private function render_onboarding_panel($stats, $polylang_ready) {
        $steps = array(
            array('ok' => (bool) $this->provider_chain(), 'text' => $this->t('onboarding_step_keys')),
            array('ok' => (bool) $polylang_ready, 'text' => $this->t('onboarding_step_languages')),
            array('ok' => !empty($stats['posts']), 'text' => $this->t('onboarding_step_content')),
            array('ok' => !empty($stats['completed']), 'text' => $this->t('onboarding_step_review')),
        );
        ob_start();
        ?>
        <section class="linguarank-ai-panel linguarank-ai-onboarding-panel">
            <div class="linguarank-ai-panel-heading"><h2><?php echo esc_html($this->t('onboarding_title')); ?></h2><span><?php echo esc_html($this->t('onboarding_subtitle')); ?></span></div>
            <ol class="linguarank-ai-onboarding-steps">
                <?php foreach ($steps as $index => $step) : ?>
                    <li class="<?php echo esc_attr(!empty($step['ok']) ? 'is-ok' : 'is-warn'); ?>"><strong><?php echo esc_html((string) ($index + 1)); ?></strong><span><?php echo esc_html($step['text']); ?></span></li>
                <?php endforeach; ?>
            </ol>
        </section>
        <?php
        return trim(ob_get_clean());
    }

    private function render_queue_panel($posts) {
        $queue_items = $this->queue_items($posts);
        $languages = $this->languages_config();
        $queue_percent = $queue_items ? (int) round(array_sum(array_map(static function ($item) {
            return absint($item['progress']['percent'] ?? 0);
        }, $queue_items)) / count($queue_items)) : 0;
        $queue_running = count(array_filter($queue_items, static function ($item) {
            return !empty($item['running']);
        }));
        $queue_errors = count(array_filter($queue_items, static function ($item) {
            return !empty($item['errors']);
        }));
        ob_start();
        ?>
        <section class="linguarank-ai-queue-hero">
            <div class="linguarank-ai-queue-ring" style="--linguarank-ai-queue-progress: <?php echo esc_attr($queue_percent); ?>%;"><span><?php echo esc_html($queue_percent); ?>%</span></div>
            <div><small><?php echo esc_html($this->t('queue_title')); ?></small><h2><?php echo esc_html($this->t('materials_found', array(count($queue_items)))); ?></h2><p><?php echo esc_html($this->t('queue_subtitle')); ?></p></div>
            <strong><?php echo esc_html($this->t('queue_activity_summary', array($queue_running, $queue_errors))); ?></strong>
        </section>
        <section class="linguarank-ai-panel linguarank-ai-queue-panel">
            <div class="linguarank-ai-bulk-toolbar">
                <label class="linguarank-ai-checkbox"><input type="checkbox" data-linguarank-ai-select-visible> <?php echo esc_html($this->t('bulk_select_all')); ?></label>
                <button type="button" class="button button-primary linguarank-ai-run-bulk" data-linguarank-ai-bulk-action="linguarank_ai_generate_post_translations"><?php echo esc_html($this->t('bulk_translate')); ?></button>
                <button type="button" class="button linguarank-ai-run-bulk" data-linguarank-ai-bulk-action="linguarank_ai_retry_failed_translations"><?php echo esc_html($this->t('bulk_retry')); ?></button>
                <button type="button" class="button linguarank-ai-bulk-pause"><?php echo esc_html($this->t('bulk_pause')); ?></button>
                <button type="button" class="button linguarank-ai-bulk-resume"><?php echo esc_html($this->t('bulk_resume')); ?></button>
                <div class="linguarank-ai-bulk-activity <?php echo esc_attr($queue_running ? 'is-active' : ''); ?>" data-linguarank-ai-bulk-state>
                    <span class="linguarank-ai-bulk-state"><i aria-hidden="true"></i><span class="linguarank-ai-bulk-state-label"><?php echo esc_html($this->t($queue_running ? 'queue_processing' : 'queue_status_idle')); ?></span></span>
                    <span class="linguarank-ai-bulk-metrics"><?php echo esc_html($this->t('queue_work_metrics', array($queue_running, count($queue_items)))); ?></span>
                </div>
            </div>
            <div class="linguarank-ai-queue-list">
                <?php foreach ($queue_items as $queue_index => $item) : ?>
                    <?php
                    $post = $item['post'];
                    $queue_state = $item['errors'] ? 'error' : ($item['running'] ? 'running' : 'waiting');
                    $source_language = $this->post_source_language($post);
                    $source_info = $languages[$source_language] ?? array('native' => strtoupper($source_language));
                    ?>
                    <article class="linguarank-ai-queue-card is-<?php echo esc_attr($queue_state); ?>" data-linguarank-ai-queue-card="<?php echo esc_attr($post->ID); ?>">
                        <input type="checkbox" data-linguarank-ai-bulk-post value="<?php echo esc_attr($post->ID); ?>">
                        <span class="linguarank-ai-queue-position"><?php echo esc_html($queue_index + 1); ?></span>
                        <div class="linguarank-ai-queue-copy"><strong><?php echo esc_html($post->post_title ?: $this->t('untitled')); ?></strong><small>#<?php echo esc_html($post->ID); ?> <i aria-hidden="true"></i> <?php echo wp_kses($this->render_language_inline($source_language, $source_info), $this->allowed_admin_html()); ?></small></div>
                        <div class="linguarank-ai-progress-holder" data-linguarank-ai-progress-for="<?php echo esc_attr($post->ID); ?>"><?php echo wp_kses($this->render_progress_bar($post->ID), $this->allowed_admin_html()); ?></div>
                        <?php if ($queue_state === 'error') : ?>
                            <button type="button" class="button button-primary linguarank-ai-retry-errors" data-post-id="<?php echo esc_attr($post->ID); ?>"><?php echo esc_html($this->t('retry_errors')); ?></button>
                        <?php elseif ($queue_state === 'running') : ?>
                            <button type="button" class="button linguarank-ai-cancel-job" data-post-id="<?php echo esc_attr($post->ID); ?>"><?php echo esc_html($this->t('cancel_translation')); ?></button>
                        <?php else : ?>
                            <button type="button" class="button linguarank-ai-run-translate" data-post-id="<?php echo esc_attr($post->ID); ?>"><?php echo esc_html($this->t('translate')); ?></button>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
            <footer><span><?php echo esc_html($this->t('queue_subtitle')); ?></span><strong><?php echo esc_html($this->t('queue_activity_summary', array($queue_running, $queue_errors))); ?></strong></footer>
        </section>
        <?php
        return trim(ob_get_clean());
    }

    private function render_review_panel($posts) {
        $items = $this->review_items($posts);
        $languages = $this->languages_config();
        $reviewers = get_users(array(
            'capability' => 'linguarank_ai_review_translations',
            'orderby' => 'display_name',
            'order' => 'ASC',
            'fields' => array('ID', 'display_name'),
        ));
        ob_start();
        ?>
        <section class="linguarank-ai-panel linguarank-ai-review-panel">
            <div class="linguarank-ai-panel-heading"><h2><?php echo esc_html($this->t('review_title')); ?></h2><span><?php echo esc_html($this->t('review_subtitle')); ?></span></div>
            <?php if (!$items) : ?>
                <p class="linguarank-ai-empty-log"><?php echo esc_html($this->t('no_content')); ?></p>
            <?php else : ?>
                <div class="linguarank-ai-review-grid">
                    <?php foreach ($items as $item) : ?>
                        <article class="linguarank-ai-review-card" data-linguarank-ai-review-card="<?php echo esc_attr($item['source']->ID . '-' . $item['language']); ?>">
                            <div><strong><?php echo esc_html($item['translation']->post_title ?: $this->t('untitled')); ?></strong><small><?php echo wp_kses($this->render_language_inline($item['language'], $languages[$item['language']] ?? array('native' => $item['language_label'])), $this->allowed_admin_html()); ?> <i aria-hidden="true"></i> #<?php echo esc_html($item['translation']->ID); ?></small></div>
                            <span class="linguarank-ai-review-status is-<?php echo esc_attr($item['review_status']); ?>" data-linguarank-ai-review-status><?php echo esc_html($this->review_status_label($item['review_status'])); ?></span>
                            <p><?php echo esc_html($this->safe_substr(wp_strip_all_tags($item['translation']->post_content), 0, 180)); ?></p>
                            <?php if (current_user_can('manage_options')) : ?><label class="linguarank-ai-reviewer-field">
                                <span><?php echo esc_html($this->t('reviewer')); ?></span>
                                <select data-linguarank-ai-reviewer data-post-id="<?php echo esc_attr($item['source']->ID); ?>" data-language="<?php echo esc_attr($item['language']); ?>">
                                    <option value="0"><?php echo esc_html($this->t('reviewer_unassigned')); ?></option>
                                    <?php foreach ($reviewers as $reviewer) : ?>
                                        <option value="<?php echo esc_attr($reviewer->ID); ?>" <?php selected($item['reviewer_id'], $reviewer->ID); ?>><?php echo esc_html($reviewer->display_name); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label><?php endif; ?>
                            <div class="linguarank-ai-review-actions">
                                <a class="button" href="<?php echo esc_url(get_edit_post_link($item['translation']->ID)); ?>"><?php echo esc_html($this->t('open_translation')); ?></a>
                                <button type="button" class="button button-primary linguarank-ai-review-action" data-review-action="linguarank_ai_approve_translation_review" data-post-id="<?php echo esc_attr($item['source']->ID); ?>" data-language="<?php echo esc_attr($item['language']); ?>"><?php echo esc_html($this->t('approve_review')); ?></button>
                                <button type="button" class="button linguarank-ai-review-action" data-review-action="linguarank_ai_mark_translation_needs_work" data-post-id="<?php echo esc_attr($item['source']->ID); ?>" data-language="<?php echo esc_attr($item['language']); ?>"><?php echo esc_html($this->t('mark_needs_work')); ?></button>
                                <?php if ($item['has_snapshot']) : ?><button type="button" class="button linguarank-ai-restore-snapshot" data-translation-id="<?php echo esc_attr($item['translation']->ID); ?>"><?php echo esc_html($this->t('restore_snapshot')); ?></button><?php endif; ?>
                                <button type="button" class="button linguarank-ai-toggle-lock <?php echo esc_attr($item['manual_lock'] ? 'is-locked' : ''); ?>" data-translation-id="<?php echo esc_attr($item['translation']->ID); ?>" data-locked="<?php echo esc_attr($item['manual_lock'] ? '1' : '0'); ?>"><?php echo esc_html($item['manual_lock'] ? $this->t('unlock_translation') : $this->t('lock_translation')); ?></button>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
        <?php
        return trim(ob_get_clean());
    }

    private function render_visual_review_panel($posts) {
        $items = array_slice($this->review_items($posts), 0, 12);
        $languages = $this->languages_config();
        ob_start();
        ?>
        <section class="linguarank-ai-panel linguarank-ai-visual-panel">
            <div class="linguarank-ai-panel-heading"><h2><?php echo esc_html($this->t('visual_review_title')); ?></h2><span><?php echo esc_html($this->t('visual_review_subtitle')); ?></span></div>
            <div class="linguarank-ai-visual-grid">
                <?php foreach ($items as $item) : ?>
                    <article class="linguarank-ai-visual-card"><strong><?php echo esc_html($item['source']->post_title ?: $this->t('untitled')); ?></strong><small><?php echo wp_kses($this->render_language_inline($item['language'], $languages[$item['language']] ?? array('native' => $item['language_label'])), $this->allowed_admin_html()); ?></small><div><a class="button" target="_blank" rel="noopener" href="<?php echo esc_url(get_permalink($item['source']->ID)); ?>"><?php echo esc_html($this->t('open_source')); ?></a> <a class="button button-primary" target="_blank" rel="noopener" href="<?php echo esc_url(get_permalink($item['translation']->ID)); ?>"><?php echo esc_html($this->t('open_translation')); ?></a></div></article>
                <?php endforeach; ?>
            </div>
        </section>
        <?php
        return trim(ob_get_clean());
    }

    private function seo_audit_items($posts) {
        $issues = array();
        foreach ($posts as $post) {
            $source_seo = $this->source_seo_context($post);
            foreach ($this->translation_status_data($post->ID) as $item) {
                if (($item['status'] ?? '') === 'source' || empty($item['translation_post_id'])) {
                    continue;
                }
                $translation = get_post(absint($item['translation_post_id']));
                if (!$translation) {
                    continue;
                }
                $language_label = trim((string) ($item['native'] ?? strtoupper((string) ($item['language'] ?? ''))));
                $target_seo = $this->source_seo_context($translation);
                if (trim((string) ($target_seo['title'] ?? '')) === '') {
                    $issues[] = sprintf($this->t('seo_issue_missing_title'), $language_label);
                }
                if (trim((string) ($target_seo['meta_description'] ?? '')) === '') {
                    $issues[] = sprintf($this->t('seo_issue_missing_desc'), $language_label);
                } elseif ($this->safe_strlen((string) $target_seo['meta_description']) < 80) {
                    $issues[] = sprintf($this->t('seo_issue_short_desc'), $language_label);
                }
                if (!empty($source_seo['slug']) && !empty($target_seo['slug']) && (string) $source_seo['slug'] === (string) $target_seo['slug']) {
                    $issues[] = sprintf($this->t('seo_issue_same_slug'), $language_label);
                }
                if ($this->translated_content_has_source_internal_links($translation->post_content, sanitize_key((string) ($item['language'] ?? '')))) {
                    $issues[] = sprintf($this->t('seo_issue_internal_links'), $language_label);
                }
            }
        }
        return array_values(array_unique(array_filter($issues)));
    }

    private function translated_content_has_source_internal_links($content, $language) {
        if (strpos((string) $content, 'href=') === false || !function_exists('url_to_postid') || !$this->polylang_active()) {
            return false;
        }
        preg_match_all('/href=(["\'])(.*?)\1/i', (string) $content, $matches);
        foreach ((array) ($matches[2] ?? array()) as $url) {
            $linked_id = url_to_postid(html_entity_decode((string) $url, ENT_QUOTES, get_bloginfo('charset') ?: 'UTF-8'));
            if (!$linked_id) {
                continue;
            }
            $translated_id = LinguaRank_AI_Language_Bridge::translated_post($linked_id, $language);
            if ($translated_id && $translated_id !== $linked_id) {
                return true;
            }
        }
        return false;
    }

    private function render_seo_audit_panel($posts) {
        $issues = $this->seo_audit_items($posts);
        ob_start();
        ?>
        <section class="linguarank-ai-panel linguarank-ai-audit-panel">
            <div class="linguarank-ai-panel-heading"><h2><?php echo esc_html($this->t('seo_audit_title')); ?></h2><span><?php echo esc_html($this->t('seo_audit_subtitle')); ?></span></div>
            <?php if (!$issues) : ?><p class="linguarank-ai-success-note"><?php echo esc_html($this->t('seo_audit_ok')); ?></p><?php else : ?>
                <ul class="linguarank-ai-issue-list"><?php foreach ($issues as $issue) : ?><li><?php echo esc_html($issue); ?></li><?php endforeach; ?></ul>
            <?php endif; ?>
        </section>
        <?php
        return trim(ob_get_clean());
    }

    private function media_audit_items($posts) {
        $items = array();
        foreach ($posts as $post) {
            $media_ids = array();
            $thumbnail_id = absint(get_post_thumbnail_id($post->ID));
            if ($thumbnail_id) {
                $media_ids[] = $thumbnail_id;
            }
            if (preg_match_all('/wp-image-(\d+)/', (string) $post->post_content, $matches)) {
                $media_ids = array_merge($media_ids, array_map('absint', $matches[1]));
            }
            foreach (array_values(array_unique(array_filter($media_ids))) as $media_id) {
                $alt = (string) get_post_meta($media_id, '_wp_attachment_image_alt', true);
                $attachment = get_post($media_id);
                if (!$attachment || ($alt === '' && $attachment->post_title === '' && $attachment->post_excerpt === '')) {
                    continue;
                }
                $items[] = array('post' => $post, 'media_id' => $media_id, 'title' => $attachment->post_title, 'caption' => $attachment->post_excerpt, 'alt' => $alt, 'edit_link' => get_edit_post_link($media_id, 'raw'));
            }
        }
        return array_slice($items, 0, 40);
    }

    private function render_media_panel($posts) {
        $items = $this->media_audit_items($posts);
        ob_start();
        ?>
        <section class="linguarank-ai-panel linguarank-ai-media-panel">
            <div class="linguarank-ai-panel-heading"><h2><?php echo esc_html($this->t('media_title')); ?></h2><span><?php echo esc_html($this->t('media_subtitle')); ?></span></div>
            <p class="linguarank-ai-secure-note"><?php echo esc_html($this->t('media_same_file_note')); ?></p>
            <?php if (!$items) : ?><p class="linguarank-ai-empty-log"><?php echo esc_html($this->t('media_no_items')); ?></p><?php else : ?>
                <div class="linguarank-ai-media-list">
                    <?php foreach ($items as $item) : ?>
                        <article><strong><?php echo esc_html($item['post']->post_title ?: $this->t('untitled')); ?></strong><small>#<?php echo esc_html($item['media_id']); ?></small><p><?php echo esc_html($this->t('media_text_summary', array($item['alt'], $item['caption']))); ?></p><?php if ($item['edit_link']) : ?><a href="<?php echo esc_url($item['edit_link']); ?>"><?php echo esc_html($this->t('open_translation')); ?></a><?php endif; ?></article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
        <?php
        return trim(ob_get_clean());
    }

    private function polylang_strings_admin_url() {
        return admin_url('admin.php?page=mlang&tab=strings');
    }

    private function polylang_registered_strings() {
        if (!class_exists('PLL_Admin_Strings') || !method_exists('PLL_Admin_Strings', 'get_strings')) {
            return array();
        }
        $strings = PLL_Admin_Strings::get_strings();
        return is_array($strings) ? $strings : array();
    }

    private function polylang_language_object($slug) {
        if (!function_exists('PLL') || !is_object(PLL()) || empty(PLL()->model) || !method_exists(PLL()->model, 'get_language')) {
            return null;
        }
        return PLL()->model->get_language($slug);
    }

    private function render_strings_panel() {
        $strings = $this->polylang_registered_strings();
        ob_start();
        ?>
        <section class="linguarank-ai-panel linguarank-ai-strings-panel">
            <div class="linguarank-ai-panel-heading"><h2><?php echo esc_html($this->t('strings_title')); ?></h2><span><?php echo esc_html($this->t('strings_subtitle')); ?></span></div>
            <div class="linguarank-ai-tools-row"><button type="button" class="button button-primary linguarank-ai-translate-strings"><?php echo esc_html($this->t('strings_translate')); ?></button><a class="button" href="<?php echo esc_url($this->polylang_strings_admin_url()); ?>"><?php echo esc_html($this->t('strings_open_polylang')); ?></a><span class="linguarank-ai-ajax-result" data-linguarank-ai-strings-result><?php echo esc_html(count($strings) ? $this->t('strings_detected', array(count($strings))) : $this->t('strings_unavailable')); ?></span></div>
        </section>
        <?php
        return trim(ob_get_clean());
    }

    private function render_provider_benchmark_panel() {
        ob_start();
        ?>
        <section class="linguarank-ai-panel linguarank-ai-benchmark-panel">
            <div class="linguarank-ai-panel-heading"><h2><?php echo esc_html($this->t('benchmark_title')); ?></h2><span><?php echo esc_html($this->t('benchmark_subtitle')); ?></span></div>
            <button type="button" class="button button-primary linguarank-ai-run-benchmark"><?php echo esc_html($this->t('run_benchmark')); ?></button>
            <div class="linguarank-ai-health-check-output" data-linguarank-ai-benchmark-output></div>
        </section>
        <?php
        return trim(ob_get_clean());
    }

    private function render_dashboard_page() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $this->dashboard_rendering = true;
        $this->dashboard_status_cache = array();
        $this->dashboard_review_cache = null;
            $this->options = $this->get_options();
        $languages = $this->languages_config();
        $posts = $this->dashboard_posts(35);
        $stats = $this->dashboard_stats($posts);
        $ready_materials = 0;
        foreach ($posts as $dashboard_post) {
            $dashboard_target_statuses = array_values(array_filter($this->translation_status_data($dashboard_post->ID), static function ($item) {
                return ($item['status'] ?? '') !== 'source';
            }));
            if ($dashboard_target_statuses && count(array_filter($dashboard_target_statuses, static function ($item) {
                return ($item['status'] ?? '') === 'completed';
            })) === count($dashboard_target_statuses)) {
                $ready_materials++;
            }
        }
        $log_items = $this->recent_log(10);
        $public_post_types = $this->translatable_post_type_objects();
        $raw_polylang_codes = $this->raw_polylang_language_codes();
        $polylang_codes = $this->polylang_language_codes();
        $polylang_ready = $this->polylang_active() && !empty($polylang_codes);
        $yoast_ready = $this->yoast_active();
        $wordpress_ai_core_available = function_exists('wp_ai_client_prompt');
        $wordpress_ai_ready = $this->wordpress_ai_connector_configured();
        $enabled_languages = $this->option('enabled_languages', array());
        $custom_languages = $this->option('custom_languages', array());
        $language_catalog = $this->language_preset_catalog($custom_languages);
        $base_language_codes = array_keys(self::languages());
        $missing_custom_languages = array_values(array_diff(array_keys($custom_languages), $polylang_codes));
        $unknown_polylang_codes = array_values(array_diff($raw_polylang_codes, $this->language_codes()));
        $visible_language_codes = $polylang_codes;
        $enabled_language_codes = array_values(array_intersect($enabled_languages, $polylang_codes));
        $settings_sections = array(
            'providers' => array(
                'title' => $this->t('settings_sub_providers'),
                'hint' => $this->t('settings_sub_providers_hint'),
                'count' => 3,
            ),
            'languages' => array(
                'title' => $this->t('settings_sub_languages'),
                'hint' => $this->t('settings_sub_languages_hint'),
                'count' => count($visible_language_codes),
            ),
            'content' => array(
                'title' => $this->t('settings_sub_content'),
                'hint' => $this->t('settings_sub_content_hint'),
                'count' => count($public_post_types),
            ),
            'coverage' => array(
                'title' => $this->t('settings_sub_coverage'),
                'hint' => $this->t('settings_sub_coverage_hint'),
                'count' => 6,
            ),
            'advanced' => array(
                'title' => $this->t('settings_sub_advanced'),
                'hint' => $this->t('settings_sub_advanced_hint'),
                'count' => 7,
            ),
        );
        ?>
        <div class="wrap linguarank-ai-admin linguarank-ai-dashboard">
            <?php settings_errors(); ?>
            <div class="linguarank-ai-header">
                <div class="linguarank-ai-brand">
                    <span class="linguarank-ai-brand-mark" aria-hidden="true">
                        <img src="<?php echo esc_url(LINGUARANK_AI_PLUGIN_URL . 'assets/brand-icon-256.png'); ?>" alt="">
                    </span>
                    <div class="linguarank-ai-brand-copy">
                        <div class="linguarank-ai-brand-title">
                            <h1>LinguaRank AI</h1>
                            <span class="linguarank-ai-release-badge">v<?php echo esc_html(LINGUARANK_AI_VERSION); ?></span>
                        </div>
                        <p class="linguarank-ai-lead"><?php echo esc_html($this->t('header_lead')); ?></p>
                    </div>
                </div>
                <div class="linguarank-ai-header-actions">
                    <span class="linguarank-ai-connection-state <?php echo esc_attr($wordpress_ai_ready ? 'is-ready' : 'is-setup'); ?>"><i aria-hidden="true"></i><?php echo esc_html($this->t($wordpress_ai_ready ? 'header_api_ready' : 'header_api_setup')); ?></span>
                    <span class="linguarank-ai-version"><a href="<?php echo esc_url('https://profiles.wordpress.org/irbiscss/'); ?>" target="_blank" rel="noopener noreferrer">by irbiscss</a></span>
                </div>
            </div>

            <nav class="linguarank-ai-section-tabs" aria-label="<?php echo esc_attr($this->t('dashboard_tabs')); ?>">
                <a class="is-active" href="#linguarank-ai-overview" data-linguarank-ai-tab="overview"><?php echo esc_html($this->t('tab_overview')); ?></a>
                <a href="#linguarank-ai-queue" data-linguarank-ai-tab="queue"><?php echo esc_html($this->t('tab_queue')); ?></a>
                <a href="#linguarank-ai-review" data-linguarank-ai-tab="review"><?php echo esc_html($this->t('tab_review')); ?></a>
                <a href="#linguarank-ai-seo-audit" data-linguarank-ai-tab="seo-audit"><?php echo esc_html($this->t('tab_seo_audit')); ?></a>
                <a href="#linguarank-ai-media" data-linguarank-ai-tab="media"><?php echo esc_html($this->t('tab_media')); ?></a>
                <a href="#linguarank-ai-strings" data-linguarank-ai-tab="strings"><?php echo esc_html($this->t('tab_strings')); ?></a>
                <a href="#linguarank-ai-glossary" data-linguarank-ai-tab="glossary"><?php echo esc_html($this->t('tab_glossary')); ?></a>
                <a href="#linguarank-ai-compatibility" data-linguarank-ai-tab="compatibility"><?php echo esc_html($this->t('tab_compatibility')); ?></a>
                <a href="#linguarank-ai-materials" data-linguarank-ai-tab="materials"><?php echo esc_html($this->t('tab_materials')); ?></a>
                <a href="#linguarank-ai-settings" data-linguarank-ai-tab="settings"><?php echo esc_html($this->t('tab_settings')); ?></a>
                <a href="#linguarank-ai-log" data-linguarank-ai-tab="log"><?php echo esc_html($this->t('tab_log')); ?></a>
            </nav>

            <section id="linguarank-ai-overview" class="linguarank-ai-tab-panel is-active" data-linguarank-ai-tab-panel="overview">
            <div class="linguarank-ai-status-overview">
                <section class="linguarank-ai-status-group">
                    <header>
                        <h2><?php echo esc_html($this->t('dashboard_connections')); ?></h2>
                        <a href="#linguarank-ai-settings" data-linguarank-ai-tab="settings"><?php echo esc_html($this->t('dashboard_configure')); ?></a>
                    </header>
                    <div class="linguarank-ai-status-rows">
                        <div class="linguarank-ai-status-row">
                            <span>WordPress AI Client</span>
                            <strong class="<?php echo esc_attr($wordpress_ai_ready ? 'is-good' : 'is-warning'); ?>"><i aria-hidden="true"></i><?php echo esc_html($wordpress_ai_ready ? $this->t('ai_client_available') : ($wordpress_ai_core_available ? $this->t('ai_client_connector_missing') : $this->t('ai_client_unavailable'))); ?></strong>
                        </div>
                        <div class="linguarank-ai-status-row">
                            <span>DeepSeek</span>
                            <strong class="<?php echo esc_attr($this->option('deepseek_api_key') ? 'is-good' : 'is-warning'); ?>"><i aria-hidden="true"></i><?php echo esc_html($this->option('deepseek_api_key') ? $this->t('backup_connected') : $this->t('no_key')); ?></strong>
                        </div>
                        <div class="linguarank-ai-status-row">
                            <span>OpenRouter</span>
                            <strong class="<?php echo esc_attr($this->option('openrouter_api_key') ? 'is-good' : 'is-warning'); ?>"><i aria-hidden="true"></i><?php echo esc_html($this->option('openrouter_api_key') ? $this->t('backup_connected') : $this->t('no_key')); ?></strong>
                        </div>
                        <div class="linguarank-ai-status-row">
                            <span>Yoast SEO</span>
                            <strong class="<?php echo esc_attr($yoast_ready ? 'is-good' : 'is-muted'); ?>"><i aria-hidden="true"></i><?php echo esc_html($yoast_ready ? $this->t('seo_found') : $this->t('optional')); ?></strong>
                        </div>
                    </div>
                </section>
                <section class="linguarank-ai-status-group">
                    <header>
                        <h2><?php echo esc_html($this->t('dashboard_translation')); ?></h2>
                        <a href="#linguarank-ai-materials" data-linguarank-ai-tab="materials"><?php echo esc_html($this->t('dashboard_open')); ?></a>
                    </header>
                    <div class="linguarank-ai-status-rows">
                        <div class="linguarank-ai-status-row">
                            <span><?php echo esc_html($this->t('polylang_targets')); ?></span>
                            <strong class="<?php echo esc_attr($polylang_ready && $enabled_language_codes ? 'is-good' : 'is-warning'); ?>">
                                <i aria-hidden="true"></i>
                                <?php if ($enabled_language_codes) : ?>
                                    <span class="linguarank-ai-target-flags">
                                        <?php foreach ($enabled_language_codes as $language) : ?>
                                            <?php echo wp_kses($this->render_language_flag($language, $languages[$language] ?? array()), $this->allowed_admin_html()); ?>
                                        <?php endforeach; ?>
                                    </span>
                                <?php else : ?>
                                    <?php echo esc_html($this->t('no_targets_selected')); ?>
                                <?php endif; ?>
                            </strong>
                        </div>
                        <div class="linguarank-ai-status-row">
                            <span><?php echo esc_html($this->t('auto_translate_label')); ?></span>
                            <strong class="<?php echo esc_attr($this->option('auto_generate') === '1' ? 'is-good' : 'is-warning'); ?>"><i aria-hidden="true"></i><?php echo esc_html($this->option('auto_generate') === '1' ? $this->t('enabled') : $this->t('manual_mode')); ?></strong>
                        </div>
                        <div class="linguarank-ai-status-row">
                            <span><?php echo esc_html($this->t('completed_translations')); ?></span>
                            <strong class="is-muted"><i aria-hidden="true"></i><?php echo esc_html($this->t('dashboard_ready_ratio', array($ready_materials, $stats['posts']))); ?></strong>
                        </div>
                        <div class="linguarank-ai-status-row">
                            <span><?php echo esc_html($this->t('translation_memory_label')); ?></span>
                            <strong class="is-muted" data-linguarank-ai-memory-count><i aria-hidden="true"></i><?php echo esc_html($this->t('memory_fragments', array($stats['memory']))); ?></strong>
                        </div>
                    </div>
                </section>
            </div>

            <?php echo wp_kses($this->render_onboarding_panel($stats, $polylang_ready), $this->allowed_admin_html()); ?>

            <div class="linguarank-ai-dashboard-grid">
                <section class="linguarank-ai-panel linguarank-ai-quick-panel">
                    <div class="linguarank-ai-panel-heading">
                        <h2><?php echo esc_html($this->t('quick_translate_title')); ?></h2>
                        <span><?php echo esc_html($this->t('quick_translate_subtitle')); ?> <?php echo wp_kses($this->admin_help('quick_translate'), $this->allowed_admin_html()); ?></span>
                    </div>
                    <label for="linguarank_ai_quick_post"><?php echo esc_html($this->t('post_or_page')); ?> <?php echo wp_kses($this->admin_help('quick_post'), $this->allowed_admin_html()); ?></label>
                    <select id="linguarank_ai_quick_post" class="linguarank-ai-select">
                        <option value=""><?php echo esc_html($this->t('choose_material')); ?></option>
                        <?php foreach ($posts as $post) : ?>
                            <?php
                            $post_type_object = get_post_type_object($post->post_type);
                            $post_type_label = $post_type_object ? $post_type_object->labels->singular_name : $post->post_type;
                            ?>
                            <option value="<?php echo esc_attr($post->ID); ?>">
                                <?php echo esc_html(($post->post_title ?: $this->t('untitled')) . ' - ' . $post_type_label . ' #' . $post->ID); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="linguarank-ai-estimate" data-linguarank-ai-estimate><strong><?php echo esc_html($this->t('estimate_title')); ?></strong><span><?php echo esc_html($this->t('estimate_hint')); ?></span></div>
                    <button type="button" class="button button-primary linguarank-ai-run-selected"><?php echo esc_html($this->t('translate_selected')); ?></button>
                    <div class="linguarank-ai-ajax-result" data-linguarank-ai-global-result role="status"></div>
                    <div class="linguarank-ai-progress-holder" data-linguarank-ai-progress-global></div>
                    <div class="linguarank-ai-quick-translations" data-linguarank-ai-quick-translations data-open-label="<?php echo esc_attr($this->t('open_translation')); ?>"></div>
                </section>
                </div>
            </section>

            <section id="linguarank-ai-queue" class="linguarank-ai-tab-panel" data-linguarank-ai-tab-panel="queue" hidden>
                <?php echo wp_kses($this->render_queue_panel($posts), $this->allowed_admin_html()); ?>
            </section>

            <section id="linguarank-ai-review" class="linguarank-ai-tab-panel" data-linguarank-ai-tab-panel="review" hidden>
                <?php echo wp_kses($this->render_review_panel($posts), $this->allowed_admin_html()); ?>
                <?php echo wp_kses($this->render_visual_review_panel($posts), $this->allowed_admin_html()); ?>
            </section>

            <section id="linguarank-ai-seo-audit" class="linguarank-ai-tab-panel" data-linguarank-ai-tab-panel="seo-audit" hidden>
                <?php echo wp_kses($this->render_seo_audit_panel($posts), $this->allowed_admin_html()); ?>
            </section>

            <section id="linguarank-ai-media" class="linguarank-ai-tab-panel" data-linguarank-ai-tab-panel="media" hidden>
                <?php echo wp_kses($this->render_media_panel($posts), $this->allowed_admin_html()); ?>
            </section>

            <section id="linguarank-ai-strings" class="linguarank-ai-tab-panel" data-linguarank-ai-tab-panel="strings" hidden>
                <?php echo wp_kses($this->render_strings_panel(), $this->allowed_admin_html()); ?>
            </section>

            <section id="linguarank-ai-glossary" class="linguarank-ai-tab-panel" data-linguarank-ai-tab-panel="glossary" hidden>
                <?php
                $glossary_entries = $this->option('glossary_entries', array());
                $glossary_rules = array_values(array_filter(preg_split('/\R/u', (string) $this->option('glossary', ''))));
                $glossary_presets = $this->glossary_presets();
                $active_glossary_preset = $this->sanitize_glossary_preset($this->option('glossary_preset', 'crypto_tax'));
                $active_glossary_preset_rules = (string) ($glossary_presets[$active_glossary_preset] ?? '');
                $glossary_coverage = array('terms' => 0, 'brands' => 0, 'seo' => 0, 'output' => 0);
                foreach ($glossary_rules as $glossary_rule) {
                    if (preg_match('/^\s*SEO\s*:/iu', $glossary_rule)) {
                        ++$glossary_coverage['seo'];
                    } elseif (preg_match('/^\s*(?:Output|Response|Format)\s*:/iu', $glossary_rule)) {
                        ++$glossary_coverage['output'];
                    } elseif (preg_match('/(?:brand|product|visa|program)/iu', $glossary_rule)) {
                        ++$glossary_coverage['brands'];
                    } else {
                        ++$glossary_coverage['terms'];
                    }
                }
                ?>
                <div class="linguarank-ai-glossary-heading">
                    <div><h2><?php echo esc_html($this->t('glossary')); ?></h2><p><?php echo esc_html($this->t('glossary_note')); ?></p></div>
                    <div class="linguarank-ai-glossary-heading-actions">
                        <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=linguarank_ai_export_glossary'), 'linguarank_ai_export_glossary')); ?>"><?php echo esc_html($this->t('export_glossary')); ?></a>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" enctype="multipart/form-data" class="linguarank-ai-glossary-import-form">
                            <input type="hidden" name="action" value="linguarank_ai_import_glossary"><?php wp_nonce_field('linguarank_ai_import_glossary'); ?>
                            <label><?php echo esc_html($this->t('import_glossary')); ?><input type="file" name="linguarank_ai_glossary_file" accept=".csv,text/csv" required></label>
                        </form>
                        <button type="submit" form="linguarank-ai-glossary-form" class="button button-primary"><?php echo esc_html($this->t('save_settings')); ?></button>
                    </div>
                </div>
                <form id="linguarank-ai-glossary-form" method="post" action="options.php" class="linguarank-ai-settings-form linguarank-ai-glossary-form">
                        <?php settings_fields('linguarank_ai_settings'); ?>
                        <input type="hidden" name="<?php echo esc_attr(self::OPTION_KEY); ?>[_partial]" value="1">
                        <input type="hidden" name="<?php echo esc_attr(self::OPTION_KEY); ?>[auto_retranslate_glossary]" value="0">
                        <input type="hidden" name="<?php echo esc_attr(self::OPTION_KEY); ?>[glossary_entries]" value="">
                    <section class="linguarank-ai-glossary-editor-card">
                        <aside>
                            <label><span><?php echo esc_html($this->t('glossary_preset')); ?> <?php echo wp_kses($this->admin_help('glossary'), $this->allowed_admin_html()); ?></span><select name="<?php echo esc_attr(self::OPTION_KEY); ?>[glossary_preset]" class="linguarank-ai-select" data-linguarank-ai-glossary-preset><?php foreach ($glossary_presets as $preset_key => $preset_rules) : ?><option value="<?php echo esc_attr($preset_key); ?>" data-preset-rules="<?php echo esc_attr($preset_rules); ?>" <?php selected($active_glossary_preset, $preset_key); ?>><?php echo esc_html($this->t('preset_' . $preset_key)); ?></option><?php endforeach; ?></select></label>
                            <div class="linguarank-ai-glossary-preset-preview<?php echo $active_glossary_preset_rules === '' ? ' is-empty' : ''; ?>" data-linguarank-ai-glossary-preset-preview data-empty-text="<?php echo esc_attr($this->t('glossary_preset_empty_rules')); ?>">
                                <div><small><?php echo esc_html($this->t('glossary_active_preset_rules')); ?></small><strong data-linguarank-ai-glossary-preset-label><?php echo esc_html($this->t('preset_' . $active_glossary_preset)); ?></strong></div>
                                <p data-linguarank-ai-glossary-preset-rules><?php echo esc_html($active_glossary_preset_rules !== '' ? $active_glossary_preset_rules : $this->t('glossary_preset_empty_rules')); ?></p>
                            </div>
                            <div class="linguarank-ai-glossary-coverage">
                                <small><?php echo esc_html($this->t('glossary_coverage')); ?></small>
                                <span><b><?php echo esc_html($this->t('glossary_coverage_terms')); ?></b><code><?php echo esc_html($glossary_coverage['terms']); ?></code></span>
                                <span><b><?php echo esc_html($this->t('glossary_coverage_brands')); ?></b><code><?php echo esc_html($glossary_coverage['brands']); ?></code></span>
                                <span><b><?php echo esc_html($this->t('glossary_coverage_seo')); ?></b><code><?php echo esc_html($glossary_coverage['seo']); ?></code></span>
                                <span><b><?php echo esc_html($this->t('glossary_coverage_output')); ?></b><code><?php echo esc_html($glossary_coverage['output']); ?></code></span>
                            </div>
                        </aside>
                        <div class="linguarank-ai-glossary-instructions">
                            <div class="linguarank-ai-glossary-instructions-heading"><strong><?php echo esc_html($this->t('glossary_ai_instructions')); ?></strong><span><?php echo esc_html($this->t('glossary_line_summary', array(count($glossary_rules)))); ?></span></div>
                            <label class="linguarank-ai-glossary-code-editor"><span>prompt rules <button type="button" class="linguarank-ai-insert-glossary-example"><?php echo esc_html($this->t('glossary_insert_example')); ?></button></span><textarea name="<?php echo esc_attr(self::OPTION_KEY); ?>[glossary]" rows="11"><?php echo esc_textarea($this->option('glossary', '')); ?></textarea></label>
                            <p><?php echo esc_html($this->t('glossary_short_hint')); ?></p>
                        </div>
                    </section>
                        <?php echo wp_kses($this->render_structured_glossary(), $this->allowed_admin_html()); ?>
                    <div class="linguarank-ai-glossary-footer"><label class="linguarank-ai-toggle"><input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[auto_retranslate_glossary]" value="1" <?php checked($this->option('auto_retranslate_glossary'), '1'); ?>> <span><?php echo esc_html($this->t('auto_retranslate_glossary')); ?></span></label><span><?php echo esc_html($this->t('glossary_usage_summary', array(count($glossary_entries), count($posts)))); ?></span></div>
                </form>
            </section>

            <section id="linguarank-ai-compatibility" class="linguarank-ai-tab-panel" data-linguarank-ai-tab-panel="compatibility" hidden>
                <section class="linguarank-ai-panel"><div class="linguarank-ai-panel-heading"><h2><?php echo esc_html($this->t('elementor_matrix')); ?></h2><span><?php echo esc_html($this->t('elementor_matrix_note')); ?></span></div><button type="button" class="button button-primary linguarank-ai-load-compatibility"><?php echo esc_html($this->t('load_matrix')); ?></button><div data-linguarank-ai-compatibility-output></div></section>
            </section>

            <section id="linguarank-ai-settings" class="linguarank-ai-tab-panel" data-linguarank-ai-tab-panel="settings" hidden>
                <section class="linguarank-ai-panel linguarank-ai-settings-panel">
                    <div class="linguarank-ai-panel-heading linguarank-ai-settings-heading">
                        <div class="linguarank-ai-settings-heading-copy">
                            <h2><?php echo esc_html($this->t('control_center')); ?></h2>
                            <span><?php echo esc_html($this->t('control_subtitle')); ?> <?php echo wp_kses($this->admin_help('settings_panel'), $this->allowed_admin_html()); ?></span>
                        </div>
                        <div class="linguarank-ai-settings-heading-actions">
                            <span><?php echo esc_html($this->t('settings_changes')); ?> <strong data-linguarank-ai-settings-dirty-count>0</strong></span>
                            <button type="submit" form="linguarank-ai-settings-form" class="button button-primary"><?php echo esc_html($this->t('save_settings')); ?></button>
                        </div>
                    </div>
                    <form id="linguarank-ai-settings-form" method="post" action="options.php" class="linguarank-ai-settings-form">
                        <?php settings_fields('linguarank_ai_settings'); ?>
                        <?php foreach (array('custom_provider_enabled', 'provider_fallback', 'translation_memory', 'auto_generate', 'translate_reusable_blocks', 'localize_internal_links', 'translate_taxonomy_terms', 'strict_provider_hosts', 'translate_acf', 'translate_elementor', 'translate_custom_meta', 'review_required', 'manual_edit_lock', 'translate_media_meta', 'translate_woocommerce_meta', 'translate_woocommerce_variations', 'translate_polylang_strings') as $linguarank_ai_checkbox) : ?>
                            <input type="hidden" name="<?php echo esc_attr(self::OPTION_KEY . '[' . $linguarank_ai_checkbox . ']'); ?>" value="0">
                        <?php endforeach; ?>
                        <?php foreach (array('enabled_languages', 'post_types', 'custom_language_codes') as $linguarank_ai_list) : ?>
                            <input type="hidden" name="<?php echo esc_attr(self::OPTION_KEY . '[' . $linguarank_ai_list . '][]'); ?>" value="">
                        <?php endforeach; ?>
                        <div class="linguarank-ai-settings-workspace" data-linguarank-ai-settings-workspace hidden>
                            <aside class="linguarank-ai-settings-nav" role="tablist" aria-label="<?php echo esc_attr($this->t('control_center')); ?>">
                                <?php foreach ($settings_sections as $settings_section => $settings_section_data) : ?>
                                    <button type="button" role="tab" aria-controls="linguarank-ai-settings-<?php echo esc_attr($settings_section); ?>" aria-selected="false" data-linguarank-ai-settings-tab="<?php echo esc_attr($settings_section); ?>">
                                        <i aria-hidden="true"></i>
                                        <span><strong><?php echo esc_html($settings_section_data['title']); ?></strong><small><?php echo esc_html($settings_section_data['hint']); ?></small></span>
                                        <em><?php echo esc_html($settings_section_data['count']); ?></em>
                                    </button>
                                <?php endforeach; ?>
                                <div class="linguarank-ai-settings-chain">
                                    <strong><?php echo esc_html($this->t('settings_chain')); ?></strong>
                                    <span><?php echo esc_html(implode(' -> ', array_map(array($this, 'provider_label'), $this->provider_chain())) ?: $this->t('no_key')); ?></span>
                                </div>
                            </aside>
                            <div class="linguarank-ai-settings-sections">
                                <?php foreach ($settings_sections as $settings_section => $settings_section_data) : ?>
                                    <section id="linguarank-ai-settings-<?php echo esc_attr($settings_section); ?>" class="linguarank-ai-settings-section" role="tabpanel" data-linguarank-ai-settings-panel="<?php echo esc_attr($settings_section); ?>" hidden>
                                        <header>
                                            <h3><?php echo esc_html($settings_section_data['title']); ?></h3>
                                            <p><?php echo esc_html($settings_section_data['hint']); ?></p>
                                        </header>
                                        <div class="linguarank-ai-settings-section-fields" data-linguarank-ai-settings-target="<?php echo esc_attr($settings_section); ?>"></div>
                                    </section>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div class="linguarank-ai-api-zone" data-linguarank-ai-settings-section="providers">
                            <p class="linguarank-ai-secure-note"><?php echo esc_html($this->t('api_keys_secure')); ?></p>
                            <div class="linguarank-ai-provider-grid">
                                <div class="linguarank-ai-provider-row <?php echo esc_attr($wordpress_ai_ready ? 'is-ok' : 'is-warn'); ?>">
                                    <span class="linguarank-ai-provider-title">
                                        <strong>WordPress AI Client</strong>
                                        <em><?php echo esc_html($this->t('provider_recommended')); ?></em>
                                        <?php echo wp_kses($this->admin_help('wordpress_ai_key'), $this->allowed_admin_html()); ?>
                                    </span>
                                    <small class="linguarank-ai-key-state"><?php echo esc_html($wordpress_ai_ready ? $this->t('ai_client_key_managed') : ($wordpress_ai_core_available ? $this->t('ai_client_connector_missing') : $this->t('ai_client_requires_wp70'))); ?></small>
                                </div>
                                <label class="linguarank-ai-provider-row <?php echo esc_attr($this->option('deepseek_api_key') ? 'is-ok' : 'is-warn'); ?>">
                                    <span class="linguarank-ai-provider-title">
                                        <strong>DeepSeek</strong>
                                        <em><?php echo esc_html($this->t('provider_backup_1')); ?></em>
                                        <?php echo wp_kses($this->admin_help('deepseek_key'), $this->allowed_admin_html()); ?>
                                    </span>
                                    <input name="<?php echo esc_attr(self::OPTION_KEY); ?>[deepseek_api_key]" type="password" value="" autocomplete="new-password" spellcheck="false" inputmode="text" placeholder="<?php echo esc_attr($this->option('deepseek_api_key') ? $this->t('key_saved_deepseek') : 'sk-...'); ?>">
                                    <small class="linguarank-ai-key-state"><?php echo esc_html($this->option('deepseek_api_key') ? $this->t('key_saved_deepseek') : $this->t('key_missing_deepseek')); ?></small>
                                </label>
                                <label class="linguarank-ai-provider-row <?php echo esc_attr($this->option('openrouter_api_key') ? 'is-ok' : 'is-warn'); ?>">
                                    <span class="linguarank-ai-provider-title">
                                        <strong>OpenRouter</strong>
                                        <em><?php echo esc_html($this->t('provider_backup_2')); ?></em>
                                        <?php echo wp_kses($this->admin_help('openrouter_key'), $this->allowed_admin_html()); ?>
                                    </span>
                                    <input name="<?php echo esc_attr(self::OPTION_KEY); ?>[openrouter_api_key]" type="password" value="" autocomplete="new-password" spellcheck="false" inputmode="text" placeholder="<?php echo esc_attr($this->option('openrouter_api_key') ? $this->t('key_saved_openrouter') : 'OpenRouter API key'); ?>">
                                    <small class="linguarank-ai-key-state"><?php echo esc_html($this->option('openrouter_api_key') ? $this->t('key_saved_openrouter') : $this->t('key_missing_openrouter')); ?></small>
                                </label>
                            </div>
                            <div class="linguarank-ai-provider-checks">
                                <?php foreach (array('wordpress_ai' => '', 'deepseek' => 'deepseek_api_key', 'openrouter' => 'openrouter_api_key') as $linguarank_ai_provider => $linguarank_ai_key_option) : ?>
                                    <div class="linguarank-ai-provider-check-row">
                                        <strong><?php echo esc_html($this->provider_label($linguarank_ai_provider)); ?></strong>
                                        <?php if ($linguarank_ai_key_option !== '' && $this->option($linguarank_ai_key_option) && !defined($this->api_key_constants()[$linguarank_ai_key_option] ?? '')) : ?>
                                            <label class="linguarank-ai-remove-key"><input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY . '[remove_' . $linguarank_ai_key_option . ']'); ?>" value="1" data-confirm="<?php echo esc_attr($this->t('remove_key_confirm')); ?>"><span><?php echo esc_html($this->t('remove_saved_key')); ?></span></label>
                                        <?php endif; ?>
                                        <?php echo wp_kses($this->render_provider_test_button($linguarank_ai_provider, false), $this->allowed_admin_html()); ?>
                                    </div>
                                <?php endforeach; ?>
                                <small class="linguarank-ai-field-note"><?php echo esc_html($this->t('test_connection_note')); ?></small>
                            </div>
                            <?php echo wp_kses($this->render_custom_provider_settings(), $this->allowed_admin_html()); ?>
                            <div class="linguarank-ai-provider-control">
                                <label>
                                    <span><?php echo esc_html($this->t('provider_mode_label')); ?> <?php echo wp_kses($this->admin_help('provider_mode'), $this->allowed_admin_html()); ?></span>
                                    <select name="<?php echo esc_attr(self::OPTION_KEY); ?>[provider_mode]" class="linguarank-ai-select">
                                        <?php foreach ($this->provider_mode_choices() as $provider_mode => $provider_label) : ?>
                                            <option value="<?php echo esc_attr($provider_mode); ?>" <?php selected($this->option('provider_mode', 'auto'), $provider_mode); ?>><?php echo esc_html($provider_label); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <small class="linguarank-ai-field-note"><?php echo esc_html($this->t('provider_chain_current', array(implode(' -> ', array_map(array($this, 'provider_label'), $this->provider_chain())) ?: $this->t('no_key')))); ?></small>
                                </label>
                                <label class="linguarank-ai-toggle">
                                    <input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[provider_fallback]" value="1" <?php checked($this->option('provider_fallback', '1'), '1'); ?>>
                                    <span><?php echo esc_html($this->t('provider_fallback')); ?> <?php echo wp_kses($this->admin_help('provider_fallback'), $this->allowed_admin_html()); ?></span>
                                </label>
                                <small class="linguarank-ai-field-note"><?php echo esc_html($this->t('provider_mode_note')); ?></small>
                            </div>
                        </div>
                        <div class="linguarank-ai-form-grid linguarank-ai-settings-source" data-linguarank-ai-settings-source>
                            <details class="linguarank-ai-advanced-settings linguarank-ai-wide-field" data-linguarank-ai-settings-section="advanced">
                                <summary>
                                    <span><?php echo esc_html($this->t('advanced_mode')); ?></span>
                                    <small><?php echo esc_html($this->t('advanced_mode_note')); ?></small>
                                </summary>
                                <div class="linguarank-ai-form-grid linguarank-ai-advanced-grid">
                                    <div class="linguarank-ai-fieldset linguarank-ai-wide-field">
                                        <span><?php echo esc_html($this->t('models_endpoints')); ?></span>
                                        <small class="linguarank-ai-field-note"><?php echo esc_html($this->t('models_note')); ?></small>
                                    </div>
                            <label>
                                <span><?php echo esc_html($this->t('deepseek_model')); ?> <?php echo wp_kses($this->admin_help('deepseek_model'), $this->allowed_admin_html()); ?></span>
                                <?php echo wp_kses($this->render_model_select('deepseek', 'deepseek_model', $this->option('deepseek_model', 'deepseek-v4-pro')), $this->allowed_admin_html()); ?>
                            </label>
                            <label class="linguarank-ai-wide-field">
                                <span><?php echo esc_html($this->t('deepseek_endpoint')); ?> <?php echo wp_kses($this->admin_help('deepseek_endpoint'), $this->allowed_admin_html()); ?></span>
                                <input name="<?php echo esc_attr(self::OPTION_KEY); ?>[deepseek_endpoint]" type="url" value="<?php echo esc_url($this->option('deepseek_endpoint', self::defaults()['deepseek_endpoint'])); ?>">
                            </label>
                            <label>
                                <span><?php echo esc_html($this->t('openrouter_model')); ?> <?php echo wp_kses($this->admin_help('openrouter_model'), $this->allowed_admin_html()); ?></span>
                                <?php echo wp_kses($this->render_model_select('openrouter', 'openrouter_model', $this->option('openrouter_model', self::defaults()['openrouter_model'])), $this->allowed_admin_html()); ?>
                            </label>
                            <label class="linguarank-ai-wide-field">
                                <span><?php echo esc_html($this->t('openrouter_endpoint')); ?> <?php echo wp_kses($this->admin_help('openrouter_endpoint'), $this->allowed_admin_html()); ?></span>
                                <input name="<?php echo esc_attr(self::OPTION_KEY); ?>[openrouter_endpoint]" type="url" value="<?php echo esc_url($this->option('openrouter_endpoint', self::defaults()['openrouter_endpoint'])); ?>">
                            </label>
                                </div>
                            </details>
                            <div class="linguarank-ai-fieldset" data-linguarank-ai-settings-section="languages">
                                <span><?php echo esc_html($this->t('polylang_targets')); ?> <?php echo wp_kses($this->admin_help('polylang_languages'), $this->allowed_admin_html()); ?></span>
                                <small class="linguarank-ai-field-note"><?php echo esc_html($this->t('polylang_targets_note')); ?></small>
                                <?php if (!$visible_language_codes) : ?>
                                    <small class="linguarank-ai-field-note is-warn"><?php echo esc_html($this->t('no_polylang_targets')); ?></small>
                                <?php endif; ?>
                                <?php foreach ($visible_language_codes as $code) : ?>
                                    <label class="linguarank-ai-checkbox">
                                        <input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[enabled_languages][]" value="<?php echo esc_attr($code); ?>" <?php checked(in_array($code, $enabled_languages, true)); ?>>
                                        <?php echo wp_kses($this->render_language_flag($code, $languages[$code] ?? array()), $this->allowed_admin_html()); ?>
                                        <span><?php echo esc_html($languages[$code]['native'] ?? strtoupper($code)); ?></span>
                                    </label>
                                <?php endforeach; ?>
                                <?php if ($unknown_polylang_codes) : ?>
                                    <small class="linguarank-ai-field-note is-warn"><?php echo esc_html($this->t('unsupported_polylang', array(implode(', ', $unknown_polylang_codes)))); ?></small>
                                <?php endif; ?>
                            </div>
                            <details class="linguarank-ai-language-picker linguarank-ai-wide-field" data-linguarank-ai-settings-section="languages">
                                <summary>
                                    <span><?php echo esc_html($this->t('custom_languages')); ?> <?php echo wp_kses($this->admin_help('custom_languages'), $this->allowed_admin_html()); ?></span>
                                    <small><?php echo esc_html($this->t('custom_languages_note')); ?></small>
                                </summary>
                                <div class="linguarank-ai-language-picker-body">
                                    <input type="search" class="linguarank-ai-language-search" data-linguarank-ai-language-search placeholder="<?php echo esc_attr($this->t('language_search_placeholder')); ?>">
                                    <div class="linguarank-ai-language-grid" data-linguarank-ai-language-grid>
                                        <?php foreach ($language_catalog as $code => $info) : ?>
                                            <?php
                                            if (in_array($code, $base_language_codes, true)) {
                                                continue;
                                            }
                                            $exists_in_polylang = in_array($code, $raw_polylang_codes, true);
                                            $is_custom_enabled = isset($custom_languages[$code]);
                                            $search_text = strtolower($code . ' ' . ($info['native'] ?? '') . ' ' . ($info['target'] ?? '') . ' ' . ($info['locale'] ?? ''));
                                            ?>
                                            <label class="linguarank-ai-language-card <?php echo esc_attr($is_custom_enabled ? 'is-selected' : ''); ?> <?php echo esc_attr($exists_in_polylang ? 'is-ready' : 'is-new'); ?>" data-linguarank-ai-language-card data-linguarank-ai-search="<?php echo esc_attr($search_text); ?>">
                                                <span class="linguarank-ai-language-flag"><?php echo wp_kses($this->render_language_flag($code, $info, 'is-picker'), $this->allowed_admin_html()); ?></span>
                                                <span class="linguarank-ai-language-main">
                                                    <span class="linguarank-ai-language-title">
                                                        <strong><?php echo esc_html($info['native'] ?? strtoupper($code)); ?></strong>
                                                        <small><?php echo esc_html(strtoupper($code)); ?></small>
                                                    </span>
                                                    <small class="linguarank-ai-language-meta"><?php echo esc_html(($info['target'] ?? strtoupper($code)) . ' · ' . ($info['locale'] ?? str_replace('-', '_', $code))); ?></small>
                                                </span>
                                                <input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[custom_language_codes][]" value="<?php echo esc_attr($code); ?>" <?php checked($is_custom_enabled); ?>>
                                                <em><?php echo esc_html($exists_in_polylang ? $this->t('language_exists_polylang') : $this->t('language_will_add_polylang')); ?></em>
                                            </label>
                                        <?php endforeach; ?>
                                    </div>
                                    <p class="linguarank-ai-language-empty" data-linguarank-ai-language-empty hidden><?php echo esc_html($this->t('language_picker_empty')); ?></p>
                                    <?php if ($missing_custom_languages) : ?>
                                        <small class="linguarank-ai-field-note is-warn"><?php echo esc_html($this->t('missing_custom_languages', array(implode(', ', $missing_custom_languages)))); ?></small>
                                    <?php endif; ?>
                                </div>
                            </details>
                            <div class="linguarank-ai-fieldset" data-linguarank-ai-settings-section="content">
                                <span><?php echo esc_html($this->t('post_types')); ?> <?php echo wp_kses($this->admin_help('post_types'), $this->allowed_admin_html()); ?></span>
                                <small class="linguarank-ai-field-note"><?php echo esc_html($this->t('post_types_note')); ?></small>
                                <?php foreach ($public_post_types as $post_type => $object) : ?>
                                    <label class="linguarank-ai-checkbox">
                                        <input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[post_types][]" value="<?php echo esc_attr($post_type); ?>" <?php checked(in_array($post_type, $this->option('post_types'), true)); ?>>
                                        <?php echo esc_html($object->labels->name); ?>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                            <label data-linguarank-ai-settings-section="advanced">
                                <span><?php echo esc_html($this->t('timeout')); ?> <?php echo wp_kses($this->admin_help('timeout'), $this->allowed_admin_html()); ?></span>
                                <input name="<?php echo esc_attr(self::OPTION_KEY); ?>[timeout]" type="number" min="20" max="300" value="<?php echo esc_attr($this->option('timeout')); ?>">
                            </label>
                            <label data-linguarank-ai-settings-section="advanced">
                                <span><?php echo esc_html($this->t('max_tokens')); ?></span>
                                <input name="<?php echo esc_attr(self::OPTION_KEY); ?>[max_output_tokens]" type="number" min="1000" max="30000" step="500" value="<?php echo esc_attr($this->option('max_output_tokens')); ?>" aria-describedby="linguarank-ai-max-tokens-note">
                                <small id="linguarank-ai-max-tokens-note" class="description"><?php echo esc_html($this->admin_help_text('max_tokens')); ?></small>
                            </label>
                            <label data-linguarank-ai-settings-section="advanced">
                                <span><?php echo esc_html($this->t('batch_size')); ?> <?php echo wp_kses($this->admin_help('batch_size'), $this->allowed_admin_html()); ?></span>
                                <input name="<?php echo esc_attr(self::OPTION_KEY); ?>[batch_size]" type="number" min="1" max="20" value="<?php echo esc_attr($this->option('batch_size', 10)); ?>">
                            </label>
                            <label data-linguarank-ai-settings-section="content">
                                <span><?php echo esc_html($this->t('translation_mode')); ?> <?php echo wp_kses($this->admin_help('translation_mode'), $this->allowed_admin_html()); ?></span>
                                <select name="<?php echo esc_attr(self::OPTION_KEY); ?>[translation_mode]" class="linguarank-ai-select">
                                    <option value="full" <?php selected($this->option('translation_mode'), 'full'); ?>><?php echo esc_html($this->t('mode_full')); ?></option>
                                    <option value="content" <?php selected($this->option('translation_mode'), 'content'); ?>><?php echo esc_html($this->t('mode_content')); ?></option>
                                    <option value="seo" <?php selected($this->option('translation_mode'), 'seo'); ?>><?php echo esc_html($this->t('mode_seo')); ?></option>
                                </select>
                            </label>
                            <fieldset class="linguarank-ai-token-mode linguarank-ai-wide-field" data-linguarank-ai-settings-section="content">
                                <legend><?php echo esc_html($this->t('token_mode_title')); ?></legend>
                                <p><?php echo esc_html($this->t('token_mode_note')); ?></p>
                                <div>
                                    <?php foreach (array('economy', 'balanced', 'quality') as $token_mode) : ?>
                                        <label class="<?php echo esc_attr($this->option('token_usage_mode', 'balanced') === $token_mode ? 'is-selected' : ''); ?>">
                                            <input type="radio" name="<?php echo esc_attr(self::OPTION_KEY); ?>[token_usage_mode]" value="<?php echo esc_attr($token_mode); ?>" <?php checked($this->option('token_usage_mode', 'balanced'), $token_mode); ?>>
                                            <span><strong><?php echo esc_html($this->t('token_mode_' . $token_mode)); ?></strong><small><?php echo esc_html($this->t('token_mode_' . $token_mode . '_note')); ?></small></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </fieldset>
                            <label class="linguarank-ai-toggle" data-linguarank-ai-settings-section="content">
                                <input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[translation_memory]" value="1" <?php checked($this->option('translation_memory'), '1'); ?>>
                                <span><?php echo esc_html($this->t('use_memory')); ?> <?php echo wp_kses($this->admin_help('translation_memory'), $this->allowed_admin_html()); ?></span>
                            </label>
                            <label class="linguarank-ai-toggle linguarank-ai-wide-field" data-linguarank-ai-settings-section="content">
                                <input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[auto_generate]" value="1" <?php checked($this->option('auto_generate'), '1'); ?>>
                                <span><?php echo esc_html($this->t('auto_generate')); ?> <?php echo wp_kses($this->admin_help('auto_generate'), $this->allowed_admin_html()); ?></span>
                            </label>
                            <label class="linguarank-ai-toggle" data-linguarank-ai-settings-section="content">
                                <input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[translate_reusable_blocks]" value="1" <?php checked($this->option('translate_reusable_blocks'), '1'); ?>>
                                <span><?php echo esc_html($this->t('translate_reusable_blocks')); ?> <?php echo wp_kses($this->admin_help('translate_reusable_blocks'), $this->allowed_admin_html()); ?></span>
                            </label>
                            <label class="linguarank-ai-toggle" data-linguarank-ai-settings-section="languages">
                                <input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[localize_internal_links]" value="1" <?php checked($this->option('localize_internal_links'), '1'); ?>>
                                <span><?php echo esc_html($this->t('localize_internal_links')); ?> <?php echo wp_kses($this->admin_help('localize_internal_links'), $this->allowed_admin_html()); ?></span>
                            </label>
                            <label class="linguarank-ai-toggle" data-linguarank-ai-settings-section="content">
                                <input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[translate_taxonomy_terms]" value="1" <?php checked($this->option('translate_taxonomy_terms'), '1'); ?>>
                                <span><?php echo esc_html($this->t('translate_taxonomy_terms')); ?> <?php echo wp_kses($this->admin_help('translate_taxonomy_terms'), $this->allowed_admin_html()); ?></span>
                            </label>
                            <label class="linguarank-ai-toggle" data-linguarank-ai-settings-section="advanced">
                                <input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[strict_provider_hosts]" value="1" <?php checked($this->option('strict_provider_hosts'), '1'); ?>>
                                <span><?php echo esc_html($this->t('strict_provider_hosts')); ?> <?php echo wp_kses($this->admin_help('strict_provider_hosts'), $this->allowed_admin_html()); ?></span>
                            </label>
                            <label class="linguarank-ai-toggle linguarank-ai-wide-field" data-linguarank-ai-settings-section="content">
                                <input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[translate_acf]" value="1" <?php checked($this->option('translate_acf', '1'), '1'); ?>>
                                <span><?php echo esc_html($this->t('translate_acf')); ?> <?php echo wp_kses($this->admin_help('translate_acf'), $this->allowed_admin_html()); ?></span>
                            </label>
                            <label class="linguarank-ai-toggle linguarank-ai-wide-field" data-linguarank-ai-settings-section="content">
                                <input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[translate_elementor]" value="1" <?php checked($this->option('translate_elementor', '1'), '1'); ?>>
                                <span><?php echo esc_html($this->t('translate_elementor')); ?> <?php echo wp_kses($this->admin_help('translate_elementor'), $this->allowed_admin_html()); ?></span>
                            </label>
                            <label class="linguarank-ai-toggle linguarank-ai-wide-field" data-linguarank-ai-settings-section="content">
                                <input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[translate_custom_meta]" value="1" <?php checked($this->option('translate_custom_meta'), '1'); ?>>
                                <span><?php echo esc_html($this->t('translate_custom_meta')); ?> <?php echo wp_kses($this->admin_help('translate_custom_meta'), $this->allowed_admin_html()); ?></span>
                            </label>
                            <label class="linguarank-ai-wide-field" data-linguarank-ai-settings-section="content">
                                <span><?php echo esc_html($this->t('custom_meta_keys')); ?> <?php echo wp_kses($this->admin_help('custom_meta_keys'), $this->allowed_admin_html()); ?></span>
                                <textarea name="<?php echo esc_attr(self::OPTION_KEY); ?>[custom_meta_keys_text]" rows="3" placeholder="acf_subtitle&#10;faq_items&#10;landing_intro"><?php echo esc_textarea($this->option('custom_meta_keys_text', '')); ?></textarea>
                                <small class="linguarank-ai-field-note"><?php echo esc_html($this->t('custom_meta_keys_note')); ?></small>
                            </label>
                            <div class="linguarank-ai-fieldset linguarank-ai-wide-field linguarank-ai-feature-switches linguarank-ai-coverage-card" data-linguarank-ai-settings-section="coverage">
                                <div class="linguarank-ai-coverage-heading">
                                    <strong><?php echo esc_html($this->t('advanced_features')); ?></strong>
                                    <small><?php echo esc_html($this->t('advanced_features_note')); ?></small>
                                </div>
                                <div class="linguarank-ai-coverage-options">
                                    <label class="linguarank-ai-coverage-option"><input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[review_required]" value="1" <?php checked($this->option('review_required'), '1'); ?>><span><?php echo esc_html($this->t('review_required')); ?></span><em><?php echo esc_html($this->t('coverage_badge_quality')); ?></em></label>
                                    <label class="linguarank-ai-coverage-option"><input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[manual_edit_lock]" value="1" <?php checked($this->option('manual_edit_lock', '1'), '1'); ?>><span><?php echo esc_html($this->t('manual_edit_lock')); ?></span><em><?php echo esc_html($this->t('coverage_badge_protection')); ?></em></label>
                                    <label class="linguarank-ai-coverage-option"><input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[translate_media_meta]" value="1" <?php checked($this->option('translate_media_meta'), '1'); ?>><span><?php echo esc_html($this->t('translate_media_meta')); ?></span><em><?php echo esc_html($this->t('coverage_badge_media')); ?></em></label>
                                    <label class="linguarank-ai-coverage-option"><input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[translate_woocommerce_meta]" value="1" <?php checked($this->option('translate_woocommerce_meta'), '1'); ?>><span><?php echo esc_html($this->t('translate_woocommerce_meta')); ?></span><em><?php echo esc_html($this->t('coverage_badge_woo')); ?></em></label>
                                    <label class="linguarank-ai-coverage-option"><input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[translate_woocommerce_variations]" value="1" <?php checked($this->option('translate_woocommerce_variations', '1'), '1'); ?>><span><?php echo esc_html($this->t('woocommerce_variations')); ?></span><em><?php echo esc_html($this->t('coverage_badge_woo')); ?></em></label>
                                    <label class="linguarank-ai-coverage-option"><input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[translate_polylang_strings]" value="1" <?php checked($this->option('translate_polylang_strings'), '1'); ?>><span><?php echo esc_html($this->t('translate_polylang_strings')); ?></span><em class="is-muted"><?php echo esc_html($this->t('coverage_badge_strings')); ?></em></label>
                                </div>
                            </div>
                            <label data-linguarank-ai-settings-section="languages">
                                <span><?php echo esc_html($this->t('translated_post_status')); ?></span>
                                <select name="<?php echo esc_attr(self::OPTION_KEY); ?>[translated_post_status]" class="linguarank-ai-select">
                                    <option value="same" <?php selected($this->option('translated_post_status'), 'same'); ?>><?php echo esc_html($this->t('status_same')); ?></option>
                                    <option value="draft" <?php selected($this->option('translated_post_status'), 'draft'); ?>><?php echo esc_html($this->t('status_draft')); ?></option>
                                    <option value="pending" <?php selected($this->option('translated_post_status'), 'pending'); ?>><?php echo esc_html($this->t('status_pending')); ?></option>
                                    <option value="private" <?php selected($this->option('translated_post_status'), 'private'); ?>><?php echo esc_html($this->t('status_private')); ?></option>
                                </select>
                            </label>
                            <div class="linguarank-ai-wide-field" data-linguarank-ai-settings-section="advanced"><?php echo wp_kses($this->render_cost_settings(), $this->allowed_admin_html()); ?></div>
                        </div>
                        <div class="linguarank-ai-settings-footer-actions">
                            <?php submit_button($this->t('save_settings'), 'primary', 'submit', false); ?>
                            <button type="button" class="button linguarank-ai-test-openai"><?php echo esc_html($this->t('test_chain')); ?></button>
                            <button type="button" class="button linguarank-ai-health-check"><?php echo esc_html($this->t('health_check')); ?></button>
                            <button type="button" class="button linguarank-ai-clear-memory"><?php echo esc_html($this->t('clear_memory')); ?></button>
                        </div>
                        <div class="linguarank-ai-ajax-result" data-linguarank-ai-memory-result></div>
                        <div class="linguarank-ai-health-check-output" data-linguarank-ai-health-output></div>
                    </form>
                    <div class="linguarank-ai-tools-row">
                        <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=linguarank_ai_export_settings'), 'linguarank_ai_export_settings')); ?>"><?php echo esc_html($this->t('export_settings')); ?></a>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" enctype="multipart/form-data" class="linguarank-ai-import-form">
                            <input type="hidden" name="action" value="linguarank_ai_import_settings">
                            <?php wp_nonce_field('linguarank_ai_import_settings'); ?>
                            <input type="file" name="linguarank_ai_settings_file" accept="application/json">
                            <button type="submit" class="button"><?php echo esc_html($this->t('import_settings')); ?></button>
                        </form>
                    </div>
                    <?php echo wp_kses($this->render_diagnostics_panel(), $this->allowed_admin_html()); ?>
                </section>
            </section>

            <section id="linguarank-ai-materials" class="linguarank-ai-tab-panel" data-linguarank-ai-tab-panel="materials" hidden>
                <?php
                $material_rows = array();
                $material_counts = array('all' => count($posts), 'need' => 0, 'error' => 0, 'ready' => 0);
                foreach ($posts as $material_post) {
                    $material_statuses = $this->translation_status_data($material_post->ID);
                    $material_progress = $this->progress_data($material_post->ID);
                    $target_statuses = array_values(array_filter($material_statuses, static function ($item) {
                        return ($item['status'] ?? '') !== 'source';
                    }));
                    $status_names = array_column($target_statuses, 'status');
                    $has_error = in_array('error', $status_names, true);
                    $is_running = !empty($material_progress['running']) || in_array('pending', $status_names, true);
                    $is_ready = !empty($target_statuses) && count(array_filter($status_names, static function ($status) {
                        return $status === 'completed';
                    })) === count($target_statuses);
                    $material_state = $has_error ? 'error' : ($is_running ? 'running' : ($is_ready ? 'ready' : 'need'));
                    if ($material_state === 'error') {
                        $material_counts['error']++;
                    } elseif ($material_state === 'ready') {
                        $material_counts['ready']++;
                    } else {
                        $material_counts['need']++;
                    }
                    $material_rows[] = array(
                        'post' => $material_post,
                        'statuses' => $material_statuses,
                        'progress' => $material_progress,
                        'state' => $material_state,
                    );
                }
                ?>
                <section class="linguarank-ai-panel linguarank-ai-content-panel">
                <div class="linguarank-ai-materials-heading">
                    <div class="linguarank-ai-materials-title">
                        <h2><?php echo esc_html($this->t('materials')); ?></h2>
                        <span><?php echo esc_html($material_counts['all']); ?></span>
                        <?php echo wp_kses($this->admin_help('content_table'), $this->allowed_admin_html()); ?>
                    </div>
                    <div class="linguarank-ai-material-filters" role="group" aria-label="<?php echo esc_attr($this->t('materials')); ?>">
                        <?php foreach (array('all', 'need', 'error', 'ready') as $filter_key) : ?>
                            <button type="button" class="<?php echo esc_attr($filter_key === 'all' ? 'is-active' : ''); ?>" data-linguarank-ai-material-filter="<?php echo esc_attr($filter_key); ?>">
                                <?php echo esc_html($this->t('material_filter_' . ($filter_key === 'error' ? 'errors' : $filter_key))); ?>
                                <strong><?php echo esc_html($material_counts[$filter_key]); ?></strong>
                            </button>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php echo wp_kses($this->render_dashboard_material_navigation(), $this->allowed_admin_html()); ?>
                <table class="widefat linguarank-ai-content-table">
                    <thead>
                        <tr>
                            <th class="linguarank-ai-check-col"><input type="checkbox" data-linguarank-ai-select-visible></th>
                            <th><?php echo esc_html($this->t('materials')); ?></th>
                            <th><?php echo esc_html($this->t('translations')); ?> <?php echo wp_kses($this->admin_help('status_badges'), $this->allowed_admin_html()); ?></th>
                            <th><?php echo esc_html($this->t('status')); ?></th>
                            <th><?php echo esc_html($this->t('action')); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$posts) : ?>
                            <tr>
                                <td colspan="5"><?php echo esc_html($this->t('no_content')); ?></td>
                            </tr>
                        <?php endif; ?>
                        <?php foreach ($material_rows as $material_row) : ?>
                            <?php
                            $post = $material_row['post'];
                            $material_state = $material_row['state'];
                            $material_progress = $material_row['progress'];
                            $source_language = $this->post_source_language($post);
                            $source_info = $languages[$source_language] ?? array('flag' => '', 'native' => strtoupper($source_language));
                            $post_type_object = get_post_type_object($post->post_type);
                            $post_type_label = $post_type_object ? $post_type_object->labels->singular_name : $post->post_type;
                            ?>
                            <tr data-linguarank-ai-row="<?php echo esc_attr($post->ID); ?>" data-linguarank-ai-material-state="<?php echo esc_attr($material_state); ?>">
                                <td class="linguarank-ai-check-col"><input type="checkbox" data-linguarank-ai-bulk-post value="<?php echo esc_attr($post->ID); ?>"></td>
                                <td class="linguarank-ai-material-cell">
                                    <strong><a href="<?php echo esc_url(get_edit_post_link($post->ID)); ?>"><?php echo esc_html($post->post_title ?: $this->t('untitled')); ?></a></strong>
                                    <div class="linguarank-ai-row-meta">#<?php echo esc_html($post->ID); ?> <i aria-hidden="true"></i> <?php echo esc_html($post_type_label); ?> <i aria-hidden="true"></i> <span class="linguarank-ai-source-language"><?php echo wp_kses($this->render_language_flag($source_language, $source_info), $this->allowed_admin_html()); ?><span><?php echo esc_html($source_info['native']); ?></span></span></div>
                                </td>
                                <td class="linguarank-ai-translations-cell">
                                    <div class="linguarank-ai-status-shell" data-linguarank-ai-status-shell="<?php echo esc_attr($post->ID); ?>">
                                        <?php echo wp_kses($this->render_status_badges($post->ID), $this->allowed_admin_html()); ?>
                                    </div>
                                    <div class="linguarank-ai-ajax-result" data-linguarank-ai-result-for="<?php echo esc_attr($post->ID); ?>"></div>
                                </td>
                                <td class="linguarank-ai-material-progress-cell">
                                    <div class="linguarank-ai-progress-holder" data-linguarank-ai-progress-for="<?php echo esc_attr($post->ID); ?>">
                                        <?php echo wp_kses($this->render_progress_bar($post->ID), $this->allowed_admin_html()); ?>
                                    </div>
                                </td>
                                <td class="linguarank-ai-row-actions">
                                    <div class="linguarank-ai-row-actions-inner">
                                        <?php if ($material_state === 'running') : ?>
                                            <button type="button" class="button linguarank-ai-cancel-job" data-post-id="<?php echo esc_attr($post->ID); ?>"><?php echo esc_html($this->t('cancel_translation')); ?></button>
                                        <?php elseif ($material_state === 'error') : ?>
                                            <button type="button" class="button button-primary linguarank-ai-retry-errors" data-post-id="<?php echo esc_attr($post->ID); ?>"><?php echo esc_html($this->t('retry_errors')); ?></button>
                                        <?php elseif ($material_state === 'ready') : ?>
                                            <a class="button button-primary" href="#linguarank-ai-review" data-linguarank-ai-tab="review"><?php echo esc_html($this->t('tab_review')); ?></a>
                                        <?php else : ?>
                                            <button type="button" class="button button-primary linguarank-ai-run-translate" data-post-id="<?php echo esc_attr($post->ID); ?>"><?php echo esc_html($this->t('translate')); ?></button>
                                        <?php endif; ?>
                                        <details class="linguarank-ai-row-menu">
                                            <summary aria-label="<?php echo esc_attr($this->t('material_more_actions')); ?>">...</summary>
                                            <div>
                                                <a href="<?php echo esc_url(get_permalink($post->ID)); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html($this->t('material_open_site')); ?></a>
                                                <button type="button" class="linguarank-ai-retry-errors" data-post-id="<?php echo esc_attr($post->ID); ?>"><?php echo esc_html($this->t('retry_errors')); ?></button>
                                                <button type="button" class="linguarank-ai-cancel-job" data-post-id="<?php echo esc_attr($post->ID); ?>"><?php echo esc_html($this->t('cancel_translation')); ?></button>
                                                <button type="button" class="is-danger linguarank-ai-clear-translations" data-post-id="<?php echo esc_attr($post->ID); ?>"><?php echo esc_html($this->t('clear_translations')); ?></button>
                                            </div>
                                        </details>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                </section>
            </section>

            <section id="linguarank-ai-log" class="linguarank-ai-tab-panel" data-linguarank-ai-tab-panel="log" hidden>
                <section class="linguarank-ai-panel linguarank-ai-log-panel">
                <div class="linguarank-ai-panel-heading">
                    <h2><?php echo esc_html($this->t('log')); ?></h2>
                    <span><?php echo esc_html($this->t('recent_events')); ?> <?php echo wp_kses($this->admin_help('log'), $this->allowed_admin_html()); ?></span>
                </div>
                <?php if (!$log_items) : ?>
                    <p class="linguarank-ai-empty-log"><?php echo esc_html($this->t('empty_log')); ?></p>
                <?php else : ?>
                    <ol class="linguarank-ai-log-list">
                        <?php foreach ($log_items as $item) : ?>
                            <?php
                            $level = sanitize_key($item['level'] ?? 'info');
                            $language = sanitize_key($item['language'] ?? '');
                            $language_info = $language && isset($languages[$language]) ? $languages[$language] : array();
                            $post_id = absint($item['post_id'] ?? 0);
                            $edit_link = $post_id ? get_edit_post_link($post_id, 'raw') : '';
                            ?>
                            <li class="<?php echo esc_attr('is-' . $level); ?>">
                                <time><?php echo esc_html(date_i18n('d.m.Y H:i', absint($item['time'] ?? time()))); ?></time>
                                <strong><?php echo esc_html($item['message'] ?? ''); ?></strong>
                                <?php if ($language_info) : ?>
                                    <?php echo wp_kses($this->render_language_inline($language, $language_info), $this->allowed_admin_html()); ?>
                                <?php endif; ?>
                                <?php if ($post_id && $edit_link) : ?>
                                    <a href="<?php echo esc_url($edit_link); ?>">#<?php echo esc_html($post_id); ?> <?php echo esc_html($item['post_title'] ?? ''); ?></a>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                <?php endif; ?>
                </section>
                <section class="linguarank-ai-panel linguarank-ai-usage-panel">
                    <?php echo wp_kses($this->render_usage_report(), $this->allowed_admin_html()); ?>
                </section>
                <?php echo wp_kses($this->render_provider_benchmark_panel(), $this->allowed_admin_html()); ?>
            </section>
        </div>
        <?php
        $this->dashboard_rendering = false;
        $this->dashboard_status_cache = array();
        $this->dashboard_review_cache = null;
    }

    public function render_settings_page() {
        if (current_user_can('manage_options')) {
            $this->render_dashboard_page();
            return;
        }
        $this->render_reviewer_dashboard_page();
    }

    private function render_reviewer_dashboard_page() {
        if (!current_user_can('linguarank_ai_review_translations')) {
            wp_die(esc_html($this->t('not_allowed')));
        }
        $this->dashboard_rendering = true;
        $this->dashboard_review_cache = null;
        $posts = $this->dashboard_posts(100);
        ?>
        <div class="wrap linguarank-ai-admin linguarank-ai-dashboard linguarank-ai-reviewer-dashboard">
            <div class="linguarank-ai-header">
                <div class="linguarank-ai-brand"><span class="linguarank-ai-brand-mark" aria-hidden="true"><img src="<?php echo esc_url(LINGUARANK_AI_PLUGIN_URL . 'assets/brand-icon-256.png'); ?>" alt=""></span><div class="linguarank-ai-brand-copy"><h1>LinguaRank AI</h1><p class="linguarank-ai-lead"><?php echo esc_html($this->t('review_subtitle')); ?></p></div></div>
            </div>
            <?php echo wp_kses($this->render_review_panel($posts), $this->allowed_admin_html()); ?>
            <?php echo wp_kses($this->render_visual_review_panel($posts), $this->allowed_admin_html()); ?>
        </div>
        <?php
        $this->dashboard_rendering = false;
        $this->dashboard_review_cache = null;
    }

    public function add_meta_box() {
        foreach ($this->option('post_types', array('post', 'page')) as $post_type) {
            add_meta_box(
                'linguarank_ai_translation_box',
                $this->t('metabox_title'),
                array($this, 'render_meta_box'),
                $post_type,
                'side',
                'default'
            );
        }
    }

    public function render_meta_box($post) {
        $source_post_id = $this->translation_source_post_id($post->ID);
        if ($source_post_id) {
            $source_link = get_edit_post_link($source_post_id);
            ?>
            <div class="linguarank-ai-meta-box">
                <p><?php echo esc_html($this->t('translated_post_notice')); ?></p>
                <?php if ($source_link) : ?>
                    <p><a class="button" href="<?php echo esc_url($source_link); ?>"><?php echo esc_html($this->t('open_original', array($source_post_id))); ?></a></p>
                <?php endif; ?>
            </div>
            <?php
            return;
        }

        $languages = $this->languages_config();
        $saved_source = $this->normalize_language_code((string) get_post_meta($post->ID, '_linguarank_ai_source_language', true));
        $saved_source = $saved_source ?: 'auto';
        $source_language = $this->post_source_language($post);
        $language_codes = $this->post_language_codes($post);
        $hash = $this->source_hash($post);
        wp_nonce_field('linguarank_ai_meta_box_' . $post->ID, 'linguarank_ai_meta_box_nonce');
        ?>
        <div class="linguarank-ai-meta-box">
            <p><strong><?php echo esc_html($this->t('original_language')); ?> <?php echo wp_kses($this->admin_help('source_language'), $this->allowed_admin_html()); ?></strong></p>
            <select name="linguarank_ai_source_language" class="widefat">
                <option value="auto" <?php selected($saved_source, 'auto'); ?>><?php echo esc_html($this->t('auto_detect')); ?></option>
                <?php foreach ($this->language_codes() as $code) : ?>
                    <option value="<?php echo esc_attr($code); ?>" <?php selected($saved_source, $code); ?>>
                        <?php echo esc_html($languages[$code]['native']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <p class="description">
                <?php echo esc_html($this->t('detected_as')); ?> <strong><?php echo wp_kses($this->render_language_inline($source_language, $languages[$source_language] ?? array('native' => strtoupper($source_language))), $this->allowed_admin_html()); ?></strong>
            </p>
            <p class="description"><?php echo esc_html($this->t('source_change_note')); ?></p>
            <p><strong><?php echo esc_html($this->t('source_snapshot')); ?> <?php echo wp_kses($this->admin_help('source_hash'), $this->allowed_admin_html()); ?>:</strong><br><code><?php echo esc_html(substr($hash, 0, 12)); ?></code></p>

            <div class="linguarank-ai-status-shell" data-linguarank-ai-status-shell="<?php echo esc_attr($post->ID); ?>">
                <?php echo wp_kses($this->render_status_badges($post->ID), $this->allowed_admin_html()); ?>
            </div>
            <div class="linguarank-ai-ajax-result" data-linguarank-ai-result-for="<?php echo esc_attr($post->ID); ?>"></div>
            <div class="linguarank-ai-progress-holder" data-linguarank-ai-progress-for="<?php echo esc_attr($post->ID); ?>">
                <?php echo wp_kses($this->render_progress_bar($post->ID), $this->allowed_admin_html()); ?>
            </div>
            <div class="linguarank-ai-qa-holder" data-linguarank-ai-qa-for="<?php echo esc_attr($post->ID); ?>">
                <?php echo wp_kses($this->render_quality_report($post->ID), $this->allowed_admin_html()); ?>
            </div>

            <p class="linguarank-ai-metabox-action">
                <a class="button button-primary linguarank-ai-run-translate" data-post-id="<?php echo esc_attr($post->ID); ?>" href="<?php echo esc_url($this->admin_action_url('linguarank_ai_generate_translations', $post->ID)); ?>"><?php echo esc_html($this->t('generate_translations')); ?></a>
                <?php echo wp_kses($this->admin_help('generate_button'), $this->allowed_admin_html()); ?>
            </p>
            <p class="linguarank-ai-metabox-action">
                <a class="button linguarank-ai-retry-errors" data-post-id="<?php echo esc_attr($post->ID); ?>" href="#"><?php echo esc_html($this->t('retry_errors')); ?></a>
                <?php echo wp_kses($this->admin_help('retry_button'), $this->allowed_admin_html()); ?>
            </p>
            <p class="linguarank-ai-metabox-action">
                <a class="button linguarank-ai-cancel-job" data-post-id="<?php echo esc_attr($post->ID); ?>" href="#"><?php echo esc_html($this->t('cancel_translation')); ?></a>
                <?php echo wp_kses($this->admin_help('cancel_button'), $this->allowed_admin_html()); ?>
            </p>
            <p class="linguarank-ai-metabox-action">
                <a class="button linguarank-ai-clear-translations" data-post-id="<?php echo esc_attr($post->ID); ?>" href="<?php echo esc_url($this->admin_action_url('linguarank_ai_clear_translations', $post->ID)); ?>"><?php echo esc_html($this->t('clear_translations')); ?></a>
                <?php echo wp_kses($this->admin_help('clear_button'), $this->allowed_admin_html()); ?>
            </p>
        </div>
        <?php
    }

    private function admin_action_url($action, $post_id) {
        return wp_nonce_url(
            admin_url('admin-post.php?action=' . rawurlencode($action) . '&post_id=' . absint($post_id)),
            $action . '_' . absint($post_id)
        );
    }

    public function handle_generate_translations() {
        $post_id = absint($_GET['post_id'] ?? 0);
        if (!$post_id || !$this->can_translate_post($post_id)) {
            wp_die(esc_html($this->t('not_allowed')));
        }

        check_admin_referer('linguarank_ai_generate_translations_' . $post_id);

        $post = get_post($post_id);
        $this->options = $this->get_options();
        $this->start_translation_job($post_id, $post ? $this->target_languages_for_post($post) : $this->option('enabled_languages'), true);

        wp_safe_redirect(add_query_arg('linguarank_ai_translated', '1', get_edit_post_link($post_id, 'url')));
        exit;
    }

    public function handle_clear_translations() {
        $post_id = absint($_GET['post_id'] ?? 0);
        if (!$post_id || !$this->can_translate_post($post_id)) {
            wp_die(esc_html($this->t('not_allowed')));
        }

        check_admin_referer('linguarank_ai_clear_translations_' . $post_id);

        $this->clear_translations_for_source($post_id);

        wp_safe_redirect(add_query_arg('linguarank_ai_cleared', '1', get_edit_post_link($post_id, 'url')));
        exit;
    }

    public function handle_export_settings() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html($this->t('not_allowed')));
        }

        check_admin_referer('linguarank_ai_export_settings');

        $options = $this->get_options();
        foreach (array_keys($this->api_key_constants()) as $key) {
            unset($options[$key]);
        }

        $payload = array(
            'plugin' => 'linguarank-ai',
            'version' => LINGUARANK_AI_VERSION,
            'exported_at' => gmdate('c'),
            'settings' => $options,
        );

        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename=linguarank-ai-settings-' . gmdate('Ymd-His') . '.json');
        wp_send_json($payload, 200, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    public function handle_import_settings() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html($this->t('not_allowed')));
        }

        check_admin_referer('linguarank_ai_import_settings');

        $file = null;
        if (isset($_FILES['linguarank_ai_settings_file']) && is_array($_FILES['linguarank_ai_settings_file'])) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Upload array is unslashed, then every used field is sanitized below.
            $raw_file = wp_unslash($_FILES['linguarank_ai_settings_file']);
            $file = array(
                'tmp_name' => isset($raw_file['tmp_name']) ? sanitize_text_field($raw_file['tmp_name']) : '',
                'size' => isset($raw_file['size']) ? absint($raw_file['size']) : 0,
                'error' => isset($raw_file['error']) ? absint($raw_file['error']) : UPLOAD_ERR_NO_FILE,
            );
        }
        if (!$file || $file['error'] !== UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            wp_safe_redirect(add_query_arg('linguarank_ai_imported', '0', admin_url('admin.php?page=linguarank-ai')));
            exit;
        }

        if (!empty($file['size']) && absint($file['size']) > 524288) {
            wp_safe_redirect(add_query_arg('linguarank_ai_imported', '0', admin_url('admin.php?page=linguarank-ai')));
            exit;
        }

        $raw = file_get_contents($file['tmp_name']);
        $data = json_decode((string) $raw, true);
        $settings = is_array($data) && isset($data['settings']) && is_array($data['settings']) ? $data['settings'] : (is_array($data) ? $data : array());
        foreach (array_keys($this->api_key_constants()) as $key) {
            unset($settings[$key]);
        }

        update_option(self::OPTION_KEY, $this->sanitize_options($settings), false);
        wp_safe_redirect(add_query_arg('linguarank_ai_imported', '1', admin_url('admin.php?page=linguarank-ai')));
        exit;
    }

    public function handle_export_glossary() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html($this->t('not_allowed')));
        }
        check_admin_referer('linguarank_ai_export_glossary');
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=linguarank-ai-glossary-' . gmdate('Ymd-His') . '.csv');
        echo "\xEF\xBB\xBF" . LinguaRank_AI_Glossary::csv($this->option('glossary_entries', array())); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Downloaded CSV is sanitized by the glossary service.
        exit;
    }

    public function handle_import_glossary() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html($this->t('not_allowed')));
        }
        check_admin_referer('linguarank_ai_import_glossary');
        $tmp = isset($_FILES['linguarank_ai_glossary_file']['tmp_name']) ? sanitize_text_field(wp_unslash($_FILES['linguarank_ai_glossary_file']['tmp_name'])) : '';
        $size = isset($_FILES['linguarank_ai_glossary_file']['size']) ? absint($_FILES['linguarank_ai_glossary_file']['size']) : 0;
        $error = isset($_FILES['linguarank_ai_glossary_file']['error']) ? absint($_FILES['linguarank_ai_glossary_file']['error']) : UPLOAD_ERR_NO_FILE;
        if (!$tmp || $size > 1048576 || $error !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
            wp_safe_redirect(add_query_arg(array('page' => 'linguarank-ai', 'tab' => 'glossary', 'glossary_imported' => 0), admin_url('admin.php')));
            exit;
        }
        $entries = LinguaRank_AI_Glossary::parse_csv((string) file_get_contents($tmp));
        if ($entries) {
            $options = $this->get_options();
            $options['glossary_entries'] = $entries;
            $options['settings_version'] = LINGUARANK_AI_VERSION;
            update_option(self::OPTION_KEY, $options, false);
            if ($this->option('auto_retranslate_glossary', '0') === '1') {
                $this->mark_completed_translations_for_review($this->t('auto_retranslate_glossary'));
            }
        }
        wp_safe_redirect(add_query_arg(array('page' => 'linguarank-ai', 'tab' => 'glossary', 'glossary_imported' => $entries ? 1 : 0), admin_url('admin.php')));
        exit;
    }

    public function handle_export_diagnostics() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html($this->t('not_allowed')));
        }
        check_admin_referer('linguarank_ai_export_diagnostics');
        $report = LinguaRank_AI_Diagnostics::report(LINGUARANK_AI_VERSION, $this->get_options(), $this->recent_log(20), array(
            'memory_entries' => $this->translation_memory_count(),
            'provider_chain' => array_map(array($this, 'provider_label'), $this->provider_chain()),
            'memory_table' => $this->translation_memory_table_exists(),
            'elementor_widgets' => count(LinguaRank_AI_Elementor::compatibility_report()),
        ));
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename=linguarank-ai-diagnostics-' . gmdate('Ymd-His') . '.json');
        echo wp_json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download only.
        exit;
    }

    public function ajax_estimate_translation() {
        check_ajax_referer('linguarank_ai_ajax', 'nonce');
        $post_id = absint($_POST['post_id'] ?? 0);
        if (!$post_id || !$this->can_translate_post($post_id)) {
            wp_send_json_error(array('message' => $this->t('not_allowed')), 403);
        }
        $post = get_post($post_id);
        $languages = $post ? $this->target_languages_for_post($post) : array();
        $estimate = LinguaRank_AI_Estimator::estimate_post($post_id, $languages, $this->effective_translation_batch_size(), $this->get_options());
        if (!$estimate) {
            wp_send_json_error(array('message' => $this->t('estimate_unavailable')), 404);
        }
        $cost = (float) ($estimate['estimated_cost'] ?? 0);
        $message = $this->t('estimate_summary', array(
            number_format_i18n($estimate['total_tokens']),
            number_format_i18n($estimate['requests']),
            number_format_i18n($estimate['languages']),
        ));
        if ($cost > 0) {
            $message .= ' ' . $this->t('estimate_cost', array($estimate['currency'], number_format_i18n($cost, 4)));
        }
        wp_send_json_success(array('estimate' => $estimate, 'message' => $message));
    }

    public function ajax_assign_reviewer() {
        check_ajax_referer('linguarank_ai_ajax', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => $this->t('not_allowed')), 403);
        }
        $post_id = absint($_POST['post_id'] ?? 0);
        $language = $this->normalize_language_code(sanitize_text_field(wp_unslash($_POST['language'] ?? '')));
        $user_id = absint($_POST['user_id'] ?? 0);
        if (!$post_id || !LinguaRank_AI_Workflow::assign_reviewer($post_id, $language, $user_id)) {
            wp_send_json_error(array('message' => $this->t('reviewer_assign_failed')), 400);
        }
        wp_send_json_success(array('message' => $this->t('reviewer_assigned')));
    }

    public function ajax_toggle_translation_lock() {
        check_ajax_referer('linguarank_ai_ajax', 'nonce');
        $translation_id = absint($_POST['translation_id'] ?? 0);
        if (!$translation_id || !current_user_can('edit_post', $translation_id)) {
            wp_send_json_error(array('message' => $this->t('not_allowed')), 403);
        }
        $locked = !empty($_POST['locked']);
        if ($locked) {
            LinguaRank_AI_Workflow::lock($translation_id, 'manual');
        } else {
            LinguaRank_AI_Workflow::unlock($translation_id);
            LinguaRank_AI_Workflow::save_generated_fingerprint($translation_id, $this->source_hash(get_post($translation_id)));
        }
        wp_send_json_success(array(
            'locked' => $locked,
            'message' => $locked ? $this->t('translation_locked') : $this->t('translation_unlocked'),
            'label' => $locked ? $this->t('unlock_translation') : $this->t('lock_translation'),
        ));
    }

    public function ajax_elementor_matrix() {
        check_ajax_referer('linguarank_ai_ajax', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => $this->t('not_allowed')), 403);
        }
        wp_send_json_success(array('matrixHtml' => $this->render_elementor_compatibility_panel()));
    }

    public function ajax_generate_post_translations() {
        check_ajax_referer('linguarank_ai_ajax', 'nonce');

        $post_id = absint($_POST['post_id'] ?? 0);
        if (!$post_id || !$this->can_translate_post($post_id)) {
            wp_send_json_error(array('message' => $this->t('not_allowed_translate')), 403);
        }

        $post = get_post($post_id);
        if (!$post || !in_array($post->post_type, $this->option('post_types'), true)) {
            wp_send_json_error(array('message' => $this->t('post_not_found')), 404);
        }

        if ($this->is_translation_post($post_id)) {
            wp_send_json_error(array('message' => $this->t('already_translation')), 400);
        }

        $this->options = $this->get_options();
        $job = $this->start_translation_job($post_id, $this->target_languages_for_post($post), true);

        wp_send_json_success(array(
            'message' => $job['message'] ?? $this->t('translation_queued'),
            'jobRunning' => empty($job['done']),
            'done' => !empty($job['done']),
            'statusesHtml' => $this->render_status_badges($post_id),
            'progressHtml' => $this->render_progress_bar($post_id),
            'qaHtml' => $this->render_quality_report($post_id),
        ));
    }

    public function ajax_retry_failed_translations() {
        check_ajax_referer('linguarank_ai_ajax', 'nonce');

        $post_id = absint($_POST['post_id'] ?? 0);
        if (!$post_id || !$this->can_translate_post($post_id)) {
            wp_send_json_error(array('message' => $this->t('not_allowed_translate')), 403);
        }

        $post = get_post($post_id);
        if (!$post || !in_array($post->post_type, $this->option('post_types'), true)) {
            wp_send_json_error(array('message' => $this->t('post_not_found')), 404);
        }

        $languages = $this->failed_languages_for_post($post_id);
        if (!$languages) {
            wp_send_json_success(array(
                'message' => $this->t('no_failed_languages'),
                'statusesHtml' => $this->render_status_badges($post_id),
                'progressHtml' => $this->render_progress_bar($post_id),
                'qaHtml' => $this->render_quality_report($post_id),
            ));
        }

        $this->options = $this->get_options();
        $job = $this->start_translation_job($post_id, $languages, true);

        wp_send_json_success(array(
            'message' => $job['message'] ?? $this->t('translation_queued'),
            'jobRunning' => empty($job['done']),
            'done' => !empty($job['done']),
            'statusesHtml' => $this->render_status_badges($post_id),
            'progressHtml' => $this->render_progress_bar($post_id),
            'qaHtml' => $this->render_quality_report($post_id),
        ));
    }

    public function ajax_clear_post_translations() {
        check_ajax_referer('linguarank_ai_ajax', 'nonce');

        $post_id = absint($_POST['post_id'] ?? 0);
        if (!$post_id || !$this->can_translate_post($post_id)) {
            wp_send_json_error(array('message' => $this->t('not_allowed_clear')), 403);
        }

        $post = get_post($post_id);
        if (!$post || !in_array($post->post_type, $this->option('post_types'), true)) {
            wp_send_json_error(array('message' => $this->t('post_not_found')), 404);
        }

        $result = $this->clear_translations_for_source($post_id);
        if (!empty($result['busy'])) {
            wp_send_json_error(array('message' => $result['message']), 409);
        }

        wp_send_json_success(array(
            'message' => $result['message'],
            'deleted' => absint($result['deleted'] ?? 0),
            'statusesHtml' => $this->render_status_badges($post_id),
            'progressHtml' => $this->render_progress_bar($post_id),
            'qaHtml' => $this->render_quality_report($post_id),
        ));
    }

    public function ajax_cancel_translation_job() {
        check_ajax_referer('linguarank_ai_ajax', 'nonce');

        $post_id = absint($_POST['post_id'] ?? 0);
        if (!$post_id || !$this->can_translate_post($post_id)) {
            wp_send_json_error(array('message' => $this->t('not_allowed_translate')), 403);
        }

        $post = get_post($post_id);
        if (!$post || !in_array($post->post_type, $this->option('post_types'), true)) {
            wp_send_json_error(array('message' => $this->t('post_not_found')), 404);
        }

        $state = $this->translation_job_state($post_id);
        $languages = array_values(array_filter(array_map(array($this, 'normalize_language_code'), (array) ($state['languages'] ?? $this->target_languages_for_post($post)))));
        foreach ($languages as $language) {
            if (get_post_meta($post_id, $this->meta_key('status', $language), true) === 'pending') {
                delete_post_meta($post_id, $this->meta_key('status', $language));
                delete_post_meta($post_id, $this->meta_key('error', $language));
            }
        }

        if (function_exists('wp_clear_scheduled_hook')) {
            wp_clear_scheduled_hook(self::CRON_HOOK, array($post_id));
        }
        $this->delete_translation_job_state($post_id);
        $this->set_translation_progress($post_id, 100, $this->t('translation_cancelled'), '', 'cancelled', true);
        $this->record_log('info', $this->t('translation_cancelled'), $post_id);

        wp_send_json_success(array(
            'message' => $this->t('translation_cancelled'),
            'statusesHtml' => $this->render_status_badges($post_id),
            'progressHtml' => $this->render_progress_bar($post_id),
            'qaHtml' => $this->render_quality_report($post_id),
        ));
    }

    public function ajax_clear_translation_memory() {
        check_ajax_referer('linguarank_ai_ajax', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => $this->t('not_allowed_memory')), 403);
        }

        $this->clear_translation_memory();
        $this->record_log('info', $this->t('memory_cleared'));

        wp_send_json_success(array(
            'message' => $this->t('memory_cleared'),
            'memoryCount' => 0,
        ));
    }

    public function ajax_test_openai_connection() {
        check_ajax_referer('linguarank_ai_ajax', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => $this->t('not_allowed_test')), 403);
        }

        $this->options = $this->get_options();

        try {
            $result = trim((string) $this->ai_text(
                'Return exactly OK. No punctuation. No Markdown.',
                'Connection test'
            ));

            if ($result !== 'OK') {
                throw new RuntimeException(esc_html($this->t('unexpected_test_response')));
            }

            $this->record_log('success', $this->t('chain_ready'));
            wp_send_json_success(array('message' => $this->t('chain_ready')));
        } catch (Exception $exception) {
            $this->record_log('error', $this->t('ai_chain_test_failed', array($exception->getMessage())));
            wp_send_json_error(array('message' => $this->t('chain_failed', array($exception->getMessage()))), 500);
        }
    }

    /**
     * Test exactly one provider with its saved settings (no fallback): one short neutral request in the same
     * segment format the translator uses, checked for the JSON contract and marker preservation.
     */
    public function ajax_test_provider_connection() {
        check_ajax_referer('linguarank_ai_ajax', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => $this->t('not_allowed_test')), 403);
        }

        $provider = sanitize_key(wp_unslash($_POST['provider'] ?? ''));
        if (!in_array($provider, $this->provider_base_order(), true)) {
            wp_send_json_error(array('message' => $this->t('failed')), 400);
        }

        $this->options = $this->get_options();
        $label = $this->provider_label($provider);
        if (!$this->provider_has_key($provider)) {
            $message = $this->t('test_not_configured');
            if ($provider === 'custom') {
                $saved = (string) $this->option('custom_provider_endpoint', '');
                $check = LinguaRank_AI_Security::endpoint_check($saved, 'custom', '0', false);
                $message .= ' ' . ($saved === '' ? $this->t('custom_status_incomplete') : $this->endpoint_problem_text($check[0], $saved));
            }
            wp_send_json_error(array('message' => $label . ': ' . $message), 400);
        }

        $split = LinguaRank_AI_Segmenter::split('<p>Good morning, <strong>dear</strong> reader.</p>');
        $segment = $split['segments']['s0'];
        $target = 'uk';
        foreach ((array) $this->option('enabled_languages', array()) as $code) {
            if ($code !== 'en') {
                $target = $code;
                break;
            }
        }
        $languages = $this->languages_config();
        $target_name = $languages[$target]['target'] ?? strtoupper($target);
        $instructions = implode("\n", array(
            'Connection test for a website translation plugin.',
            'Source language: English. Target language: ' . $target_name . '.',
            'Translate the text of every item. Keep every marker such as <x1>…</x1> exactly once.',
            'Return JSON only: {"translations":[{"id":"<id>","text":"<translated text>"}]}',
        ));
        $schema = array(
            'type' => 'object',
            'additionalProperties' => false,
            'required' => array('translations'),
            'properties' => array('translations' => array('type' => 'array', 'items' => array('type' => 'object', 'additionalProperties' => false, 'required' => array('id', 'text'), 'properties' => array('id' => array('type' => 'string'), 'text' => array('type' => 'string'))))),
        );
        $started = microtime(true);
        $endpoint_line = $provider === 'custom' ? ' ' . $this->t('test_endpoint', array(LinguaRank_AI_Security::strip_url_credentials((string) $this->option('custom_provider_endpoint', '')))) : '';

        try {
            $json = $this->provider_json($provider, $instructions, wp_json_encode(array('items' => array(array('id' => '1', 'text' => $segment['text']))), JSON_UNESCAPED_UNICODE), $schema, 'connection_test');
            $elapsed = (int) round((microtime(true) - $started) * 1000);
            $text = '';
            foreach ((array) ($json['translations'] ?? array()) as $item) {
                if (is_array($item) && (string) ($item['id'] ?? '') === '1' && isset($item['text']) && is_string($item['text'])) {
                    $text = $item['text'];
                }
            }
            $check = $text === '' ? array('valid' => false, 'message' => 'no item with id 1') : LinguaRank_AI_Segmenter::validate($segment, $text);
            $this->record_api_diagnostic($provider, $check['valid'], $check['valid'] ? 'Connection test OK' : 'Connection test: ' . $check['message'], $elapsed / 1000, 40);
            if (!$check['valid']) {
                wp_send_json_error(array('message' => $label . ': ' . $this->t('test_bad_format', array($check['message'])) . $endpoint_line), 422);
            }
            $this->record_log('success', $this->t('test_ok', array($label, $this->provider_model_label($provider), $elapsed)));
            wp_send_json_success(array('message' => $this->t('test_ok', array($label, $this->provider_model_label($provider), $elapsed)) . $endpoint_line, 'ms' => $elapsed));
        } catch (Exception $exception) {
            $elapsed = (int) round((microtime(true) - $started) * 1000);
            $message = $this->redact_secrets($exception->getMessage());
            $this->record_api_diagnostic($provider, false, $message, $elapsed / 1000, 40);
            $this->record_log('error', $this->t('test_failed', array($label, $elapsed, $message)));
            wp_send_json_error(array('message' => $this->t('test_failed', array($label, $elapsed, html_entity_decode($message, ENT_QUOTES, 'UTF-8'))) . $endpoint_line), 502);
        }
    }

    private function provider_model_label($provider) {
        $models = array(
            'deepseek' => $this->option('deepseek_model', self::defaults()['deepseek_model']),
            'openrouter' => $this->option('openrouter_model', self::defaults()['openrouter_model']),
            'custom' => $this->option('custom_provider_model', self::defaults()['custom_provider_model']),
            'wordpress_ai' => 'WordPress AI Client',
        );

        return (string) ($models[$provider] ?? $provider);
    }

    public function ajax_run_health_check() {
        check_ajax_referer('linguarank_ai_ajax', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => $this->t('not_allowed_test')), 403);
        }

        wp_send_json_success(array(
            'message' => $this->t('health_ready'),
            'healthHtml' => $this->render_health_check(),
        ));
    }

    public function ajax_get_translation_progress() {
        check_ajax_referer('linguarank_ai_ajax', 'nonce');

        $post_id = absint($_POST['post_id'] ?? 0);
        if (!$post_id || !$this->can_translate_post($post_id)) {
            wp_send_json_error(array('message' => $this->t('not_allowed_progress')), 403);
        }

        $progress = $this->progress_data($post_id);

        wp_send_json_success(array(
            'progress' => $progress,
            'progressHtml' => $this->render_progress_bar($post_id),
        ));
    }

    public function ajax_process_translation_job() {
        check_ajax_referer('linguarank_ai_ajax', 'nonce');

        $post_id = absint($_POST['post_id'] ?? 0);
        if (!$post_id || !$this->can_translate_post($post_id)) {
            wp_send_json_error(array('message' => $this->t('not_allowed_translate')), 403);
        }

        $this->options = $this->get_options();
        if (function_exists('set_time_limit')) {
            // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Large progressive translation jobs need a wider execution window.
            @set_time_limit(max(60, absint($this->option('timeout', 120)) + 45));
        }

        $lock_token = $this->acquire_translation_worker_lock($post_id);
        if ($lock_token === '') {
            wp_send_json_success(array(
                'message' => $this->t('worker_busy'),
                'jobRunning' => true,
                'done' => false,
                'statusesHtml' => $this->render_status_badges($post_id),
                'progressHtml' => $this->render_progress_bar($post_id),
                'qaHtml' => $this->render_quality_report($post_id),
            ));
        }

        $response = array();
        $response_error = false;
        try {
            $result = $this->process_translation_job_step($post_id);
            $response = array(
                'message' => $result['message'] ?? ($this->has_status_errors($post_id) ? $this->t('translation_done_with_errors') : $this->t('done')),
                'jobRunning' => empty($result['done']),
                'done' => !empty($result['done']),
                'hasErrors' => !empty($result['done']) && $this->has_status_errors($post_id),
                'statusesHtml' => $this->render_status_badges($post_id),
                'progressHtml' => $this->render_progress_bar($post_id),
                'qaHtml' => $this->render_quality_report($post_id),
            );
        } catch (Exception $exception) {
            $message = 'Translation job failed: ' . $exception->getMessage();
            $this->record_log('error', $message, $post_id);
            $this->set_translation_progress($post_id, 100, $this->safe_substr($message, 0, 180), '', 'error', true);
            $response_error = true;
            $response = array(
                'message' => $this->safe_substr($message, 0, 240),
                'statusesHtml' => $this->render_status_badges($post_id),
                'progressHtml' => $this->render_progress_bar($post_id),
                'qaHtml' => $this->render_quality_report($post_id),
            );
        } finally {
            $this->release_translation_worker_lock($lock_token);
        }

        if ($response_error) {
            wp_send_json_error($response, 500);
        }
        wp_send_json_success($response);
    }

    public function ajax_approve_translation_review() {
        check_ajax_referer('linguarank_ai_ajax', 'nonce');
        $post_id = absint($_POST['post_id'] ?? 0);
        $language = $this->normalize_language_code(sanitize_text_field(wp_unslash($_POST['language'] ?? '')));
        if (!$post_id || !$this->can_review_translation($post_id, $language)) {
            wp_send_json_error(array('message' => $this->t('not_allowed')), 403);
        }
        $this->set_review_status($post_id, $language, 'approved');
        wp_send_json_success(array('message' => $this->t('review_saved'), 'statusLabel' => $this->review_status_label('approved')));
    }

    public function ajax_mark_translation_needs_work() {
        check_ajax_referer('linguarank_ai_ajax', 'nonce');
        $post_id = absint($_POST['post_id'] ?? 0);
        $language = $this->normalize_language_code(sanitize_text_field(wp_unslash($_POST['language'] ?? '')));
        if (!$post_id || !$this->can_review_translation($post_id, $language)) {
            wp_send_json_error(array('message' => $this->t('not_allowed')), 403);
        }
        $this->set_review_status($post_id, $language, 'needs_work');
        update_post_meta($post_id, $this->meta_key('status', $language), 'error');
        update_post_meta($post_id, $this->meta_key('error', $language), $this->t('review_needs_work'));
        wp_send_json_success(array('message' => $this->t('review_saved'), 'statusLabel' => $this->review_status_label('needs_work'), 'statusesHtml' => $this->render_status_badges($post_id)));
    }

    public function ajax_restore_translation_snapshot() {
        check_ajax_referer('linguarank_ai_ajax', 'nonce');
        $translation_post_id = absint($_POST['translation_id'] ?? 0);
        if (!$translation_post_id || !current_user_can('edit_post', $translation_post_id)) {
            wp_send_json_error(array('message' => $this->t('not_allowed')), 403);
        }
        if (!$this->restore_latest_translation_snapshot($translation_post_id)) {
            wp_send_json_error(array('message' => $this->t('no_snapshot')), 404);
        }
        $this->record_log('success', $this->t('snapshot_restored'), $translation_post_id);
        wp_send_json_success(array('message' => $this->t('snapshot_restored')));
    }

    public function ajax_benchmark_providers() {
        check_ajax_referer('linguarank_ai_ajax', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => $this->t('not_allowed_test')), 403);
        }
        $this->options = $this->get_options();
        $rows = array();
        foreach ($this->provider_base_order() as $provider) {
            if (!$this->provider_has_key($provider)) {
                $rows[] = array('provider' => $this->provider_label($provider), 'ok' => false, 'message' => $this->t('no_key'), 'duration' => 0);
                continue;
            }
            $started = microtime(true);
            try {
                $result = trim((string) $this->provider_text($provider, 'Return exactly OK. No punctuation. No Markdown.', 'Provider benchmark'));
                $rows[] = array('provider' => $this->provider_label($provider), 'ok' => $result === 'OK', 'message' => $result === 'OK' ? 'OK' : $this->t('unexpected_test_response'), 'duration' => microtime(true) - $started);
            } catch (Exception $exception) {
                $rows[] = array('provider' => $this->provider_label($provider), 'ok' => false, 'message' => $exception->getMessage(), 'duration' => microtime(true) - $started);
            }
        }
        ob_start();
        ?>
        <ul class="linguarank-ai-health-check-list">
            <?php foreach ($rows as $row) : ?>
                <li class="<?php echo esc_attr(!empty($row['ok']) ? 'is-ok' : 'is-error'); ?>"><strong><?php echo esc_html($row['provider']); ?></strong><span><?php echo esc_html(!empty($row['ok']) ? $this->t('health_ok') : $this->t('health_problem')); ?></span><small><?php echo esc_html(sprintf('%s ? %.2fs', $row['message'], (float) $row['duration'])); ?></small></li>
            <?php endforeach; ?>
        </ul>
        <?php
        wp_send_json_success(array('message' => $this->t('benchmark_ready'), 'benchmarkHtml' => trim(ob_get_clean())));
    }

    public function ajax_translate_polylang_strings() {
        check_ajax_referer('linguarank_ai_ajax', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => $this->t('not_allowed_translate')), 403);
        }
        if ($this->option('translate_polylang_strings') !== '1' || !class_exists('PLL_Admin_Strings') || !class_exists('PLL_MO')) {
            wp_send_json_error(array('message' => $this->t('strings_unavailable')), 400);
        }
        $this->options = $this->get_options();
        $strings = $this->polylang_registered_strings();
        if (!$strings) {
            wp_send_json_error(array('message' => $this->t('strings_unavailable')), 400);
        }
        $translated_count = 0;
        $source_language = $this->raw_polylang_language_codes()[0] ?? $this->admin_help_locale();
        foreach ($this->polylang_language_codes() as $language) {
            $lang_object = $this->polylang_language_object($language);
            if (!$lang_object) {
                continue;
            }
            $mo = new PLL_MO();
            $mo->import_from_db($lang_object);
            foreach ($strings as $string) {
                $source = (string) ($string['string'] ?? '');
                if ($source === '' || trim((string) $mo->translate_if_any($source)) !== '') {
                    continue;
                }
                $translation = $this->translate_plain_text($source, $source_language, $language, 'Polylang string');
                $mo->add_entry($mo->make_entry($source, $translation));
                $translated_count++;
            }
            $mo->export_to_db($lang_object);
        }
        $this->record_log('success', $this->t('strings_done', array($translated_count)));
        wp_send_json_success(array('message' => $this->t('strings_done', array($translated_count))));
    }

    public function save_post_meta($post_id, $post, $update) {
        if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) {
            return;
        }

        if ($this->is_translation_post($post_id)) {
            if (!$this->rendering_translation && $this->option('manual_edit_lock', '1') === '1') {
                $generated = LinguaRank_AI_Workflow::generated_fingerprint($post_id);
                if ($generated && $post && !hash_equals($generated, $this->source_hash($post))) {
                    LinguaRank_AI_Workflow::lock($post_id, 'manual-edit-detected');
                }
            }
            return;
        }

        if (!$post || !in_array($post->post_type, $this->option('post_types'), true)) {
            return;
        }

        if (!isset($_POST['linguarank_ai_meta_box_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['linguarank_ai_meta_box_nonce'])), 'linguarank_ai_meta_box_' . $post_id)) {
            return;
        }

        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        $source = isset($_POST['linguarank_ai_source_language']) ? $this->normalize_language_code(sanitize_text_field(wp_unslash($_POST['linguarank_ai_source_language']))) : 'auto';
        if ($source !== 'auto' && !in_array($source, $this->language_codes(), true)) {
            $source = 'auto';
        }

        $old_source = $this->normalize_language_code((string) get_post_meta($post_id, '_linguarank_ai_source_language', true));
        update_post_meta($post_id, '_linguarank_ai_source_language', $source);
        $this->sync_polylang_source_language($post_id, $this->post_source_language($post));

        if ($old_source && $old_source !== $source) {
            $this->clear_translation_meta($post_id);
        }
    }

    public function schedule_translation_on_save($post_id, $post, $update) {
        if ($this->rendering_translation) {
            return;
        }

        if ($this->option('auto_generate') !== '1') {
            return;
        }

        if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) {
            return;
        }

        if ($this->is_translation_post($post_id)) {
            return;
        }

        if (!$post || !in_array($post->post_type, $this->option('post_types'), true)) {
            return;
        }

        if (!in_array($post->post_status, array('publish', 'future', 'private'), true)) {
            return;
        }

        if (!wp_next_scheduled(self::CRON_HOOK, array($post_id))) {
            wp_schedule_single_event(time() + 20, self::CRON_HOOK, array($post_id));
        }
    }

    /**
     * Lock lifetime: longer than one step can take (request timeout, one timeout retry and a short back-off).
     */
    private function translation_worker_lock_ttl() {
        return max(360, (2 * absint($this->option('timeout', 120))) + 90);
    }

    private function acquire_translation_worker_lock($post_id) {
        global $wpdb;

        wp_cache_delete(self::WORKER_LOCK_KEY, 'options');
        $existing = get_option(self::WORKER_LOCK_KEY, array());
        if (is_array($existing) && !empty($existing['created']) && (time() - absint($existing['created'])) < $this->translation_worker_lock_ttl()) {
            return '';
        }
        if ($existing) {
            // Remove only the expired lock we just read; a worker that replaced it in the meantime keeps its lock.
            $deleted = $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::WORKER_LOCK_KEY, maybe_serialize($existing))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional delete is the compare-and-swap for the worker lock.
            wp_cache_delete(self::WORKER_LOCK_KEY, 'options');
            wp_cache_delete('notoptions', 'options');
            if (!$deleted) {
                return '';
            }
        }

        $token = wp_generate_uuid4();
        $created = add_option(self::WORKER_LOCK_KEY, array(
            'token' => $token,
            'post_id' => absint($post_id),
            'created' => time(),
        ), '', false);

        return $created ? $token : '';
    }

    private function release_translation_worker_lock($token) {
        global $wpdb;

        wp_cache_delete(self::WORKER_LOCK_KEY, 'options');
        $lock = get_option(self::WORKER_LOCK_KEY, array());
        if (is_array($lock) && $token !== '' && hash_equals((string) ($lock['token'] ?? ''), (string) $token)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Release only the lock this worker owns.
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::WORKER_LOCK_KEY, maybe_serialize($lock)));
            wp_cache_delete(self::WORKER_LOCK_KEY, 'options');
            wp_cache_delete('notoptions', 'options');
        }
    }

    private function reschedule_translation_event($post_id, $delay = 12, $job_id = '') {
        $post_id = absint($post_id);
        $args = $job_id === '' ? array($post_id) : array($post_id, $job_id);
        if ($post_id && !wp_next_scheduled(self::CRON_HOOK, $args)) {
            wp_schedule_single_event(time() + max(5, absint($delay)), self::CRON_HOOK, $args);
        }
    }

    public function translate_post_event($post_id, $job_id = '') {
        $post_id = absint($post_id);
        if (!$post_id) {
            return;
        }

        $post = get_post($post_id);
        if (!$post || !in_array($post->post_type, $this->option('post_types'), true)) {
            return;
        }

        if ($job_id !== '' && !$this->translation_job_is_current($post_id, $job_id)) {
            return;
        }

        if (get_transient(self::WORKER_COOLDOWN_KEY)) {
            $this->reschedule_translation_event($post_id, 12 + wp_rand(0, 8), $job_id);
            return;
        }

        $lock_token = $this->acquire_translation_worker_lock($post_id);
        if ($lock_token === '') {
            $this->reschedule_translation_event($post_id, 15 + wp_rand(0, 10), $job_id);
            return;
        }

        $previous_user_id = get_current_user_id();
        try {
            if ($job_id !== '' && !$this->translation_job_is_current($post_id, $job_id)) {
                return;
            }
            $state = $this->translation_job_state($post_id);
            if (!$state) {
                $started = $this->start_translation_job($post_id, $this->target_languages_for_post($post), false);
                $state = $started['state'] ?? array();
            }
            $job_id = (string) ($state['job_id'] ?? '');
            if (!empty($state['requested_by'])) {
                wp_set_current_user(absint($state['requested_by']));
                if (!$this->can_translate_post($post_id)) {
                    $message = $this->t('not_allowed_translate');
                    foreach (array_slice((array) $state['languages'], absint($state['language_index'] ?? 0)) as $language) {
                        update_post_meta($post_id, $this->meta_key('status', $language), 'error');
                        update_post_meta($post_id, $this->meta_key('error', $language), $message);
                    }
                    $this->delete_translation_job_state($post_id);
                    $this->set_translation_progress($post_id, 100, $message, '', 'error', true);
                    return;
                }
            }

            $result = $this->process_translation_job_step($post_id);
            set_transient(self::WORKER_COOLDOWN_KEY, '1', 3);
            if (empty($result['done'])) {
                $this->reschedule_translation_event($post_id, 8, $job_id);
            }
        } catch (Throwable $exception) {
            $this->record_log('error', 'Background translation step failed: ' . $exception->getMessage(), $post_id);
            if ($job_id !== '' && $this->translation_job_is_current($post_id, $job_id)) {
                $this->reschedule_translation_event($post_id, 30, $job_id);
            }
        } finally {
            if (get_current_user_id() !== $previous_user_id) {
                wp_set_current_user($previous_user_id);
            }
            $this->release_translation_worker_lock($lock_token);
        }
    }

    private function translation_job_state($post_id) {
        $state = get_post_meta(absint($post_id), self::JOB_META_KEY, true);

        return is_array($state) ? $state : array();
    }

    private function save_translation_job_state($post_id, $state) {
        $state = is_array($state) ? $state : array();
        $state['updated'] = time();
        // Post meta APIs unslash values; slash first so block JSON escapes (\u003c) and literal backslashes survive.
        update_post_meta(absint($post_id), self::JOB_META_KEY, wp_slash($state));
    }

    /**
     * True while the job that a worker started with is still the stored job. A worker whose job was cancelled
     * or replaced during a long provider request must not write its results.
     */
    private function translation_job_is_current($post_id, $job_id) {
        if ((string) $job_id === '') {
            return true;
        }
        wp_cache_delete(absint($post_id), 'post_meta');
        $stored = $this->translation_job_state($post_id);

        return $stored && hash_equals((string) ($stored['job_id'] ?? ''), (string) $job_id);
    }

    private function delete_translation_job_state($post_id) {
        $state = $this->translation_job_state($post_id);
        if (!empty($state['job_id'])) {
            wp_clear_scheduled_hook(self::CRON_HOOK, array(absint($post_id), (string) $state['job_id']));
        }
        delete_post_meta(absint($post_id), self::JOB_META_KEY);
    }

    private function start_translation_job($post_id, $languages, $force) {
        $post_id = absint($post_id);
        $post = get_post($post_id);
        if (!$post || !in_array($post->post_type, $this->option('post_types'), true) || $this->is_translation_post($post_id)) {
            $this->delete_translation_job_state($post_id);
            $this->set_translation_progress($post_id, 100, $this->t('post_not_found'), '', 'error', true);

            return array('done' => true, 'message' => $this->t('post_not_found'));
        }

        $source_language = $this->post_source_language($post);
        $this->sync_polylang_source_language($post_id, $source_language);
        if (function_exists('wp_clear_scheduled_hook')) {
            wp_clear_scheduled_hook(self::CRON_HOOK, array($post_id));
        }
        $this->delete_translation_job_state($post_id);
        delete_post_meta($post_id, self::QA_META_KEY);
        $this->record_log('info', $this->t('started_translation'), $post_id);
        $this->set_translation_progress($post_id, 1, $this->t('prepare_translation'), '', 'prepare');

        $requested_languages = $languages === null ? $this->option('enabled_languages', array()) : $this->clean_languages($languages);
        $requested_targets = array_values(array_filter($requested_languages, function ($language) use ($source_language) {
            return $language !== $source_language;
        }));

        if (!$this->polylang_active()) {
            foreach ($requested_targets as $language) {
                update_post_meta($post_id, $this->meta_key('status', $language), 'error');
                update_post_meta($post_id, $this->meta_key('error', $language), 'A language provider is required to create translation posts.');
                $this->record_log('error', $this->t('polylang_inactive_log'), $post_id, $language);
            }
            $this->set_translation_progress($post_id, 100, $this->t('polylang_inactive_progress'), '', 'error', true);

            return array('done' => true, 'message' => $this->t('polylang_inactive_progress'));
        }

        if (!$this->polylang_language_codes()) {
            foreach ($requested_targets as $language) {
                update_post_meta($post_id, $this->meta_key('status', $language), 'error');
                update_post_meta($post_id, $this->meta_key('error', $language), 'No Polylang languages are configured.');
                $this->record_log('error', $this->t('polylang_empty_log'), $post_id, $language);
            }
            $this->set_translation_progress($post_id, 100, $this->t('polylang_empty_progress'), '', 'error', true);

            return array('done' => true, 'message' => $this->t('polylang_empty_progress'));
        }

        $target_languages = $this->target_languages_for_post($post, $languages);
        if (!$target_languages) {
            $this->set_translation_progress($post_id, 100, $this->t('no_targets_progress'), '', 'done', true);

            return array('done' => true, 'message' => $this->t('no_targets_progress'));
        }

        if (!$this->provider_chain()) {
            foreach ($target_languages as $language) {
                update_post_meta($post_id, $this->meta_key('status', $language), 'error');
                update_post_meta($post_id, $this->meta_key('error', $language), 'Missing AI API key.');
                $this->record_log('error', $this->t('missing_keys_log'), $post_id, $language);
            }
            $this->set_translation_progress($post_id, 100, $this->t('missing_keys_progress'), '', 'error', true);

            return array('done' => true, 'message' => $this->t('missing_keys_progress'));
        }

        $state = array(
            'version' => LINGUARANK_AI_VERSION,
            'job_id' => function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : md5((string) microtime(true) . ':' . $post_id),
            'post_id' => $post_id,
            'source_language' => $source_language,
            'requested_by' => $force ? get_current_user_id() : 0,
            'source_hash' => $this->source_hash($post),
            'languages' => array_values($target_languages),
            'language_index' => 0,
            'force' => (bool) $force,
            'mode' => $this->option('translation_mode', 'full'),
            'current' => array(),
            'errors' => array(),
            'started' => time(),
            'updated' => time(),
            'done' => false,
        );

        foreach ($target_languages as $language) {
            update_post_meta($post_id, $this->meta_key('status', $language), 'pending');
            delete_post_meta($post_id, $this->meta_key('error', $language));
        }

        $this->save_translation_job_state($post_id, $state);
        $this->reschedule_translation_event($post_id, 12, $state['job_id']);
        $this->set_translation_progress($post_id, 1, $this->t('translation_queued'), '', 'queued');

        return array('done' => false, 'message' => $this->t('translation_queued'), 'state' => $state);
    }

    private function process_translation_job_step($post_id) {
        $post_id = absint($post_id);
        $state = $this->translation_job_state($post_id);
        if (!$state || !empty($state['done'])) {
            return array('done' => true, 'message' => $this->progress_data($post_id)['message']);
        }

        $post = get_post($post_id);
        if (!$post || !in_array($post->post_type, $this->option('post_types'), true) || $this->is_translation_post($post_id)) {
            $this->delete_translation_job_state($post_id);
            $this->set_translation_progress($post_id, 100, $this->t('post_not_found'), '', 'error', true);

            return array('done' => true, 'message' => $this->t('post_not_found'));
        }

        if (!empty($state['source_hash']) && !hash_equals((string) $state['source_hash'], $this->source_hash($post))) {
            $message = 'The source changed while translation was running. Save the page and start translation again.';
            foreach ((array) ($state['languages'] ?? array()) as $language) {
                if (get_post_meta($post_id, $this->meta_key('status', $language), true) === 'pending') {
                    update_post_meta($post_id, $this->meta_key('status', $language), 'error');
                    update_post_meta($post_id, $this->meta_key('error', $language), $message);
                }
            }
            $this->delete_translation_job_state($post_id);
            $this->record_log('error', $message, $post_id);
            $this->set_translation_progress($post_id, 100, $message, '', 'error', true);

            return array('done' => true, 'message' => $message);
        }

        $languages = array_values((array) ($state['languages'] ?? array()));
        $language_index = absint($state['language_index'] ?? 0);
        if ($language_index >= count($languages)) {
            return $this->finish_translation_job($post_id);
        }

        $language = $this->normalize_language_code((string) $languages[$language_index]);
        $job_id = (string) ($state['job_id'] ?? '');
        try {
            $this->process_translation_job_language_step($post, $state, $language);
        } catch (Throwable $exception) {
            if (!$this->translation_job_is_current($post_id, $job_id)) {
                return array('done' => true, 'message' => $this->t('translation_cancelled'));
            }
            update_post_meta($post_id, $this->meta_key('status', $language), 'error');
            update_post_meta($post_id, $this->meta_key('error', $language), $exception->getMessage());
            $state['errors'][$language] = $exception->getMessage();
            $state['language_index'] = $language_index + 1;
            $state['current'] = array();
            $this->record_log('error', $exception->getMessage(), $post_id, $language);
            $this->set_job_progress($post_id, $state, $language, 'error', 0.98, $this->t('language_error', array($this->job_language_name($language), $this->safe_substr($exception->getMessage(), 0, 120))));
        }

        if (!$this->translation_job_is_current($post_id, $job_id)) {
            $this->record_log('info', 'A cancelled or replaced translation job finished a step; its result was discarded.', $post_id, $language);

            return array('done' => true, 'message' => $this->t('translation_cancelled'));
        }

        if (absint($state['language_index'] ?? 0) >= count($languages)) {
            return $this->finish_translation_job($post_id);
        }

        $this->save_translation_job_state($post_id, $state);

        return array('done' => false, 'message' => $this->progress_data($post_id)['message'] ?? $this->t('working'));
    }

    private function finish_translation_job($post_id) {
        $message = $this->has_status_errors($post_id) ? $this->t('final_error') : $this->t('final_done');
        $this->delete_translation_job_state($post_id);
        $this->set_translation_progress($post_id, 100, $message, '', 'done', true);
        $this->update_quality_report($post_id);

        return array('done' => true, 'message' => $message);
    }

    private function process_translation_job_language_step($post, &$state, $language) {
        $post_id = absint($post->ID);
        $current = isset($state['current']) && is_array($state['current']) ? $state['current'] : array();
        if (!$current || ($current['language'] ?? '') !== $language) {
            $this->initialize_translation_job_language($post, $state, $language);
            return;
        }

        $stage = (string) ($current['stage'] ?? 'content_prepare');
        $source_language = (string) ($state['source_language'] ?? $this->post_source_language($post));
        $mode = (string) ($state['mode'] ?? 'full');
        $language_name = $this->job_language_name($language);

        if ($stage === 'content_prepare') {
            if ($mode === 'seo') {
                $current['content'] = $post->post_content;
                $current['stage'] = 'title';
                $state['current'] = $current;
                $this->set_job_progress($post_id, $state, $language, 'content', 0.45, $this->t('translate_title', array($language_name)));
                return;
            }

            $prepared = $this->prepare_translation_job_content($post->post_content, $source_language, $language, $post_id);
            $current = array_merge($current, $prepared);
            if (($current['content_strategy'] ?? '') === 'static') {
                $current['stage'] = $this->has_elementor_document($post_id) ? 'elementor_prepare' : 'title';
                $state['current'] = $current;
                $message = $current['stage'] === 'elementor_prepare' ? $this->t('translate_elementor_progress', array($language_name)) : $this->t('translate_title', array($language_name));
                $this->set_job_progress($post_id, $state, $language, 'content', 0.45, $message);
                return;
            }

            $current['stage'] = 'content_translate_chunk';
            $state['current'] = $current;
            $total = max(1, absint($current['content_chunk_total'] ?? 1));
            $this->set_job_progress($post_id, $state, $language, 'content', 0.05, sprintf('Gutenberg chunk 1/%d: %s', $total, $language_name));
            return;
        }

        if ($stage === 'content_translate_chunk') {
            $chunks = isset($current['content_chunks']) && is_array($current['content_chunks']) ? $current['content_chunks'] : array();
            $fragments = isset($current['content_fragments']) && is_array($current['content_fragments']) ? $current['content_fragments'] : array();
            $chunk_index = absint($current['content_chunk_index'] ?? 0);
            $total = count($chunks);

            if (!$total || $chunk_index >= $total) {
                $current['stage'] = 'content_assemble';
                $state['current'] = $current;
                return;
            }

            $ids = (array) $chunks[$chunk_index];
            $chunk = array();
            foreach ($ids as $id) {
                if (array_key_exists($id, $fragments)) {
                    $chunk[$id] = $fragments[$id];
                }
            }

            if ($chunk) {
                $labels = isset($current['content_labels']) && is_array($current['content_labels']) ? $current['content_labels'] : array();
                $translations = $this->translate_gutenberg_fragment_map($chunk, $source_language, $language, $labels);
                $translated = isset($current['content_translated']) && is_array($current['content_translated']) ? $current['content_translated'] : array();
                foreach ($translations as $id => $value) {
                    $translated[$id] = $value;
                }
                $current['content_translated'] = $translated;
            }

            $current['content_chunk_index'] = $chunk_index + 1;
            $current['stage'] = ($chunk_index + 1) >= $total ? 'content_assemble' : 'content_translate_chunk';
            $state['current'] = $current;
            $stage_progress = 0.05 + (0.40 * (($chunk_index + 1) / max(1, $total)));
            $this->set_job_progress($post_id, $state, $language, 'content', $stage_progress, sprintf('Gutenberg chunk %d/%d: %s', $chunk_index + 1, $total, $language_name));
            return;
        }

        if ($stage === 'content_assemble') {
            $content = $this->assemble_translation_job_content($post->post_content, $current, $source_language, $language);
            $content = $this->localize_reusable_block_refs($content, $source_language, $language);
            $content = $this->localize_internal_links($content, $language);
            $current['content'] = $content;
            unset($current['content_fragments'], $current['content_chunks'], $current['content_translated'], $current['content_plan'], $current['content_labels']);
            $current['stage'] = $this->has_elementor_document($post_id) ? 'elementor_prepare' : 'title';
            $state['current'] = $current;
            $message = $current['stage'] === 'elementor_prepare' ? $this->t('translate_elementor_progress', array($language_name)) : $this->t('translate_title', array($language_name));
            $this->set_job_progress($post_id, $state, $language, $current['stage'], 0.46, $message);
            return;
        }

        if ($stage === 'elementor_prepare') {
            $prepared = $this->prepare_translation_job_elementor($post_id, $language);
            $current = array_merge($current, $prepared);
            if (empty($current['elementor_fragments'])) {
                $current['custom_meta']['__linguarank_ai_elementor_documents'] = (array) ($current['elementor_documents'] ?? array());
                $current['custom_meta']['__linguarank_ai_elementor_language'] = $language;
                unset($current['elementor_documents']);
                $current['stage'] = 'title';
                $state['current'] = $current;
                $this->set_job_progress($post_id, $state, $language, 'title', 0.60, $this->t('translate_title', array($language_name)));
                return;
            }

            $current['stage'] = 'elementor_translate_chunk';
            $state['current'] = $current;
            $total = max(1, absint($current['elementor_chunk_total'] ?? 1));
            $this->set_job_progress($post_id, $state, $language, 'elementor', 0.46, sprintf('Elementor chunk 1/%d: %s', $total, $language_name));
            return;
        }

        if ($stage === 'elementor_translate_chunk') {
            $chunks = isset($current['elementor_chunks']) && is_array($current['elementor_chunks']) ? $current['elementor_chunks'] : array();
            $fragments = isset($current['elementor_fragments']) && is_array($current['elementor_fragments']) ? $current['elementor_fragments'] : array();
            $chunk_index = absint($current['elementor_chunk_index'] ?? 0);
            $total = count($chunks);
            if (!$total || $chunk_index >= $total) {
                $current['stage'] = 'elementor_assemble';
                $state['current'] = $current;
                return;
            }

            $chunk = array();
            foreach ((array) $chunks[$chunk_index] as $id) {
                if (array_key_exists($id, $fragments)) {
                    $chunk[$id] = $fragments[$id];
                }
            }
            if ($chunk) {
                $translations = $this->translate_gutenberg_fragment_map($chunk, $source_language, $language);
                $translated = isset($current['elementor_translated']) && is_array($current['elementor_translated']) ? $current['elementor_translated'] : array();
                foreach ($translations as $id => $value) {
                    $translated[$id] = $value;
                }
                $current['elementor_translated'] = $translated;
            }

            $current['elementor_chunk_index'] = $chunk_index + 1;
            $current['stage'] = ($chunk_index + 1) >= $total ? 'elementor_assemble' : 'elementor_translate_chunk';
            $state['current'] = $current;
            $progress = 0.46 + (0.13 * (($chunk_index + 1) / max(1, $total)));
            $this->set_job_progress($post_id, $state, $language, 'elementor', $progress, sprintf('Elementor chunk %d/%d: %s', $chunk_index + 1, $total, $language_name));
            return;
        }

        if ($stage === 'elementor_assemble') {
            $documents = isset($current['elementor_documents']) && is_array($current['elementor_documents']) ? $current['elementor_documents'] : array();
            $translated = isset($current['elementor_translated']) && is_array($current['elementor_translated']) ? $current['elementor_translated'] : array();
            $documents = LinguaRank_AI_Elementor::apply_translation_map($documents, $translated);
            foreach ($documents as $document_id => $document) {
                if (isset($documents[$document_id]['translated_data'])) {
                    $documents[$document_id]['data'] = $documents[$document_id]['translated_data'];
                }
                unset($documents[$document_id]['translated_data']);
                unset($documents[$document_id]['fragments']);
            }
            $current['custom_meta']['__linguarank_ai_elementor_documents'] = $documents;
            $current['custom_meta']['__linguarank_ai_elementor_language'] = $language;
            unset($current['elementor_documents'], $current['elementor_fragments'], $current['elementor_chunks'], $current['elementor_translated']);
            $current['stage'] = 'title';
            $state['current'] = $current;
            $this->set_job_progress($post_id, $state, $language, 'title', 0.60, $this->t('translate_title', array($language_name)));
            return;
        }

        if ($stage === 'title') {
            $current['title'] = $this->translate_plain_text($post->post_title, $source_language, $language, 'post title');
            $current['stage'] = 'excerpt';
            $state['current'] = $current;
            $this->set_job_progress($post_id, $state, $language, 'excerpt', 0.64, $this->t('translate_excerpt', array($language_name)));
            return;
        }

        if ($stage === 'excerpt') {
            $current['excerpt'] = $post->post_excerpt ? $this->translate_plain_text($post->post_excerpt, $source_language, $language, 'post excerpt') : '';
            $current['stage'] = 'seo';
            $state['current'] = $current;
            $this->set_job_progress($post_id, $state, $language, 'seo', 0.74, $this->t('translate_seo', array($language_name)));
            return;
        }

        if ($stage === 'seo') {
            $title = (string) ($current['title'] ?? $post->post_title);
            $excerpt = (string) ($current['excerpt'] ?? $post->post_excerpt);
            $content = (string) ($current['content'] ?? $post->post_content);
            $current['seo'] = $mode === 'content'
                ? $this->fallback_seo_payload($title, $excerpt, $language)
                : $this->adapt_seo($post, $source_language, $language, $title, $excerpt, $content);
            $current['stage'] = ($mode !== 'seo' && $this->has_translatable_custom_fields($post_id)) ? 'custom_fields' : 'save';
            $state['current'] = $current;
            $this->set_job_progress($post_id, $state, $language, $current['stage'], 0.86, $current['stage'] === 'custom_fields' ? $this->t('translate_custom_fields', array($language_name)) : $this->t('save_polylang', array($language_name)));
            return;
        }

        if ($stage === 'custom_fields') {
            $current['custom_meta'] = array_merge(
                isset($current['custom_meta']) && is_array($current['custom_meta']) ? $current['custom_meta'] : array(),
                $this->translate_custom_meta_values($post_id, $source_language, $language)
            );
            $current['stage'] = 'save';
            $state['current'] = $current;
            $this->set_job_progress($post_id, $state, $language, 'save', 0.92, $this->t('save_polylang', array($language_name)));
            return;
        }

        if ($stage === 'save') {
            if (!$this->translation_job_is_current($post_id, (string) ($state['job_id'] ?? ''))) {
                return;
            }
            $content = (string) ($current['content'] ?? $post->post_content);
            $title = (string) ($current['title'] ?? $post->post_title);
            $excerpt = (string) ($current['excerpt'] ?? '');
            $seo = isset($current['seo']) && is_array($current['seo']) ? $current['seo'] : $this->fallback_seo_payload($title, $excerpt, $language);
            $hash = (string) ($state['source_hash'] ?? $this->source_hash($post));
            $custom_meta = isset($current['custom_meta']) && is_array($current['custom_meta']) ? $current['custom_meta'] : array();

            $translation_post_id = $this->upsert_polylang_translation($post, $source_language, $language, $title, $content, $excerpt, $seo, $hash, $custom_meta);
            if (!$translation_post_id) {
                throw new RuntimeException(esc_html($this->t('polylang_inactive_progress')));
            }
            update_post_meta($post_id, $this->meta_key('content', $language), wp_slash($content));
            update_post_meta($post_id, $this->meta_key('title', $language), wp_slash($title));
            update_post_meta($post_id, $this->meta_key('excerpt', $language), wp_slash($excerpt));
            update_post_meta($post_id, $this->meta_key('seo', $language), wp_slash(wp_json_encode($seo, JSON_UNESCAPED_UNICODE)));
            update_post_meta($post_id, $this->meta_key('hash', $language), $hash);

            update_post_meta($post_id, $this->meta_key('post', $language), $translation_post_id);

            update_post_meta($post_id, $this->meta_key('status', $language), 'completed');
            delete_post_meta($post_id, $this->meta_key('error', $language));
            if ($this->option('review_required', '1') === '1') {
                $this->set_review_status($post_id, $language, 'needs_review');
            }
            $state['language_index'] = absint($state['language_index'] ?? 0) + 1;
            $state['current'] = array();
            $this->set_job_progress($post_id, $state, $language, 'completed', 0.99, $this->t('language_done', array($language_name)));
            $this->record_log('success', $this->t('created_updated_log'), $post_id, $language);
            return;
        }

        $current['stage'] = 'content_prepare';
        $state['current'] = $current;
    }

    private function initialize_translation_job_language($post, &$state, $language) {
        $post_id = absint($post->ID);
        $hash = (string) ($state['source_hash'] ?? $this->source_hash($post));
        $language_name = $this->job_language_name($language);

        $existing_translation = $this->existing_translation_post($post, $language);
        if ($existing_translation && $this->option('manual_edit_lock', '1') === '1' && LinguaRank_AI_Workflow::is_locked($existing_translation->ID)) {
            throw new RuntimeException(esc_html($this->t('manual_edit_locked_error')));
        }
        $saved_hash = get_post_meta($post_id, $this->meta_key('hash', $language), true);
        $saved_content = get_post_meta($post_id, $this->meta_key('content', $language), true);
        if (empty($state['force']) && $existing_translation && $saved_content && $saved_hash && hash_equals($hash, (string) $saved_hash)) {
            update_post_meta($post_id, $this->meta_key('status', $language), 'completed');
            $state['language_index'] = absint($state['language_index'] ?? 0) + 1;
            $state['current'] = array();
            $this->set_job_progress($post_id, $state, $language, 'skip', 0.99, $this->t('already_fresh', array($language_name)));
            return;
        }

        update_post_meta($post_id, $this->meta_key('status', $language), 'pending');
        delete_post_meta($post_id, $this->meta_key('error', $language));

        $mode = (string) ($state['mode'] ?? 'full');
        $current = array(
            'language' => $language,
            'stage' => 'content_prepare',
            'language_name' => $language_name,
        );

        if ($mode === 'seo' && $existing_translation) {
            $current['content'] = $existing_translation->post_content;
            $current['title'] = $existing_translation->post_title;
            $current['excerpt'] = $existing_translation->post_excerpt;
            $current['stage'] = 'seo';
        }

        $state['current'] = $current;
        $this->set_job_progress($post_id, $state, $language, 'prepare', 0.02, $this->t('translate_content', array($language_name)));
    }

    private function has_elementor_document($post_id) {
        return $this->option('translate_elementor', '1') === '1'
            && class_exists('LinguaRank_AI_Elementor')
            && LinguaRank_AI_Elementor::post_has_data(absint($post_id));
    }

    private function prepare_translation_job_elementor($post_id, $language) {
        if (!$this->has_elementor_document($post_id)) {
            return array();
        }

        $documents = LinguaRank_AI_Elementor::collect_document_tree(absint($post_id));
        $fragments = LinguaRank_AI_Elementor::fragment_map($documents);
        $chunks = $fragments ? $this->segment_aware_fragment_chunks($fragments, $language) : array();
        $this->record_log('info', sprintf(
            'Elementor preflight: %d documents, %d text fragments, %d safe batches.',
            count($documents),
            count($fragments),
            count($chunks)
        ), absint($post_id), $language);

        return array(
            'elementor_documents' => $documents,
            'elementor_fragments' => $fragments,
            'elementor_chunks' => $this->translation_job_chunk_keys($chunks),
            'elementor_chunk_index' => 0,
            'elementor_chunk_total' => count($chunks),
            'elementor_translated' => array(),
        );
    }

    private function translate_elementor_documents_now($post_id, $source_language, $language) {
        if (!$this->has_elementor_document($post_id)) {
            return array();
        }

        $documents = LinguaRank_AI_Elementor::collect_document_tree(absint($post_id));
        $fragments = LinguaRank_AI_Elementor::fragment_map($documents);
        $translated = array();
        foreach ($this->gutenberg_safe_batch_chunks($fragments) as $chunk) {
            foreach ($this->translate_gutenberg_fragment_map($chunk, $source_language, $language) as $id => $value) {
                $translated[$id] = $value;
            }
        }
        if ($fragments) {
            $documents = LinguaRank_AI_Elementor::apply_translation_map($documents, $translated);
        }
        foreach ($documents as $document_id => $document) {
            if (isset($documents[$document_id]['translated_data'])) {
                $documents[$document_id]['data'] = $documents[$document_id]['translated_data'];
            }
            unset($documents[$document_id]['translated_data']);
            unset($documents[$document_id]['fragments']);
        }

        return array(
            '__linguarank_ai_elementor_documents' => $documents,
            '__linguarank_ai_elementor_language' => $language,
        );
    }

    private function prepare_translation_job_content($content, $source_language, $language, $post_id = 0) {
        $content = (string) $content;
        if (trim($content) === '') {
            return array(
                'content_strategy' => 'static',
                'content' => $content,
                'content_chunk_total' => 0,
            );
        }

        if (function_exists('parse_blocks') && function_exists('serialize_block')) {
            $blocks = parse_blocks($content);
            $has_named_block = false;
            foreach ($blocks as $block) {
                if (!empty($block['blockName'])) {
                    $has_named_block = true;
                    break;
                }
            }

            if ($has_named_block) {
                $fragments = array();
                $this->collect_gutenberg_inner_content_fragments($blocks, array(), $fragments);
                $source_fragments = array();
                foreach ($fragments as $id => $fragment) {
                    $source_fragments[$id] = $fragment['content'];
                }

                if (!$source_fragments) {
                    return array(
                        'content_strategy' => 'static',
                        'content' => $content,
                        'content_chunk_total' => 0,
                    );
                }

                $plan = $this->gutenberg_translation_plan($source_fragments);
                $this->record_log('info', sprintf(
                    'Gutenberg preflight: %d fragments, %d safe batches, largest fragment about %d tokens, mode %s.',
                    $plan['fragment_count'],
                    $plan['batch_count'],
                    $plan['largest_fragment_tokens'],
                    $plan['mode']
                ), $post_id, $language);

                $chunks = $this->segment_aware_fragment_chunks($source_fragments, $language);

                return array(
                    'content_strategy' => 'parsed_gutenberg',
                    'content_fragments' => $source_fragments,
                    'content_labels' => $this->gutenberg_fragment_labels($blocks, $fragments),
                    'content_chunks' => $this->translation_job_chunk_keys($chunks),
                    'content_chunk_index' => 0,
                    'content_chunk_total' => count($chunks),
                    'content_translated' => array(),
                    'content_plan' => $plan,
                );
            }
        }

        $fragments = $this->content_fragments($content);
        if (!$fragments) {
            $fragments = array($content);
        }

        if (!$this->fragments_have_translatable_text($fragments)) {
            return array(
                'content_strategy' => 'static',
                'content' => $content,
                'content_chunk_total' => 0,
            );
        }

        $chunks = $this->segment_aware_fragment_chunks($fragments, $language);

        return array(
            'content_strategy' => 'legacy_fragments',
            'content_fragments' => $fragments,
            'content_chunks' => $this->translation_job_chunk_keys($chunks),
            'content_chunk_index' => 0,
            'content_chunk_total' => count($chunks),
            'content_translated' => array(),
        );
    }

    private function translation_job_chunk_keys($chunks) {
        $keys = array();
        foreach ((array) $chunks as $chunk) {
            $keys[] = array_values(array_keys((array) $chunk));
        }

        return $keys;
    }

    private function fragments_have_translatable_text($fragments) {
        foreach ((array) $fragments as $fragment) {
            if ($this->has_translatable_text($fragment)) {
                return true;
            }
        }

        return false;
    }

    private function assemble_translation_job_content($source_content, $current, $source_language, $language) {
        $strategy = (string) ($current['content_strategy'] ?? 'static');
        if ($strategy === 'static') {
            return (string) ($current['content'] ?? $source_content);
        }

        $translated = isset($current['content_translated']) && is_array($current['content_translated']) ? $current['content_translated'] : array();

        if ($strategy === 'parsed_gutenberg') {
            if (!function_exists('parse_blocks') || !function_exists('serialize_block')) {
                throw new RuntimeException('WordPress block parser is unavailable.');
            }

            $blocks = parse_blocks((string) $source_content);
            $fragments = array();
            $this->collect_gutenberg_inner_content_fragments($blocks, array(), $fragments);
            foreach ($fragments as $id => $fragment) {
                if (!array_key_exists($id, $translated)) {
                    throw new RuntimeException('Gutenberg translation assembled incomplete content.');
                }

                $this->set_gutenberg_fragment_value($blocks, $fragment, $translated[$id]);
            }

            $translated_content = $this->serialize_gutenberg_blocks($blocks);
            $validation = $this->validate_fragment_shape($source_content, $translated_content, true);
            if (!$validation['valid']) {
                throw new RuntimeException('Gutenberg validation failed: ' . esc_html((string) $validation['message']));
            }

            return $translated_content;
        }

        $fragments = isset($current['content_fragments']) && is_array($current['content_fragments']) ? $current['content_fragments'] : array();
        $assembled = array();
        foreach ($fragments as $id => $fragment) {
            if (!array_key_exists($id, $translated)) {
                throw new RuntimeException('Gutenberg translation assembled incomplete content.');
            }

            $assembled[$id] = $translated[$id];
        }

        ksort($assembled);
        $translated_content = implode('', $assembled);
        $validation = $this->validate_fragment_shape($source_content, $translated_content, true);
        if (!$validation['valid']) {
            throw new RuntimeException('Gutenberg validation failed: ' . esc_html((string) $validation['message']));
        }

        return $translated_content;
    }

    private function set_job_progress($post_id, $state, $language, $stage, $stage_progress, $message) {
        if (!$this->translation_job_is_current($post_id, (string) ($state['job_id'] ?? ''))) {
            return;
        }
        $languages = array_values((array) ($state['languages'] ?? array()));
        $total = max(1, count($languages));
        $language_index = min($total - 1, absint($state['language_index'] ?? 0));
        $stage_progress = max(0.0, min(0.999, (float) $stage_progress));
        $percent = (int) floor((($language_index + $stage_progress) / $total) * 100);
        $percent = max(1, min(99, $percent));
        $this->set_translation_progress($post_id, $percent, $message, $language, $stage, false);
    }

    private function job_language_name($language) {
        $language_info = $this->languages_config();

        return $language_info[$language]['native'] ?? strtoupper((string) $language);
    }

    private function translate_post($post_id, $languages, $force) {
        $post = get_post($post_id);
        if (!$post || !in_array($post->post_type, $this->option('post_types'), true)) {
            return;
        }

        if ($this->is_translation_post($post_id)) {
            return;
        }

        $source_language = $this->post_source_language($post);
        $this->sync_polylang_source_language($post_id, $source_language);
        $this->record_log('info', $this->t('started_translation'), $post_id);
        $this->set_translation_progress($post_id, 1, $this->t('prepare_translation'), '', 'prepare');

        $requested_languages = $languages === null ? $this->option('enabled_languages', array()) : $this->clean_languages($languages);
        $requested_targets = array_values(array_filter($requested_languages, function ($language) use ($source_language) {
            return $language !== $source_language;
        }));

        if (!$this->polylang_active()) {
            foreach ($requested_targets as $language) {
                update_post_meta($post_id, $this->meta_key('status', $language), 'error');
                update_post_meta($post_id, $this->meta_key('error', $language), 'A language provider is required to create translation posts.');
                $this->record_log('error', $this->t('polylang_inactive_log'), $post_id, $language);
            }
            $this->set_translation_progress($post_id, 100, $this->t('polylang_inactive_progress'), '', 'error', true);
            return;
        }

        if (!$this->polylang_language_codes()) {
            foreach ($requested_targets as $language) {
                update_post_meta($post_id, $this->meta_key('status', $language), 'error');
                update_post_meta($post_id, $this->meta_key('error', $language), 'No Polylang languages are configured.');
                $this->record_log('error', $this->t('polylang_empty_log'), $post_id, $language);
            }
            $this->set_translation_progress($post_id, 100, $this->t('polylang_empty_progress'), '', 'error', true);
            return;
        }

        $target_languages = $this->target_languages_for_post($post, $languages);
        if (!$target_languages) {
            $this->set_translation_progress($post_id, 100, $this->t('no_targets_progress'), '', 'done', true);
            return;
        }

        if (!$this->provider_chain()) {
            foreach ($target_languages as $language) {
                update_post_meta($post_id, $this->meta_key('status', $language), 'error');
                update_post_meta($post_id, $this->meta_key('error', $language), 'Missing AI API key.');
                $this->record_log('error', $this->t('missing_keys_log'), $post_id, $language);
            }
            $this->set_translation_progress($post_id, 100, $this->t('missing_keys_progress'), '', 'error', true);
            return;
        }

        $hash = $this->source_hash($post);
        $mode = $this->option('translation_mode', 'full');
        $steps_per_language = $mode === 'seo' ? 3 : 5;
        if ($mode !== 'seo' && $this->has_elementor_document($post_id)) {
            $steps_per_language++;
        }
        if ($mode !== 'seo' && $this->has_translatable_custom_fields($post_id)) {
            $steps_per_language++;
        }
        $total_steps = max(1, count($target_languages) * $steps_per_language);
        $progress_step = 0;
        foreach ($target_languages as $language) {
            $saved_hash = get_post_meta($post_id, $this->meta_key('hash', $language), true);
            $saved_content = get_post_meta($post_id, $this->meta_key('content', $language), true);
            $existing_translation = $this->existing_translation_post($post, $language);
            $language_info = $this->languages_config();
            $language_name = $language_info[$language]['native'] ?? strtoupper($language);

            if (!$force && $existing_translation && $saved_content && $saved_hash && hash_equals($hash, $saved_hash)) {
                $progress_step += $steps_per_language;
                $this->set_translation_progress($post_id, floor(($progress_step / $total_steps) * 100), $this->t('already_fresh', array($language_name)), $language, 'skip');
                continue;
            }

            update_post_meta($post_id, $this->meta_key('status', $language), 'pending');
            delete_post_meta($post_id, $this->meta_key('error', $language));

            try {
                if ($mode === 'seo' && $existing_translation) {
                    $content = $existing_translation->post_content;
                    $title = $existing_translation->post_title;
                    $excerpt = $existing_translation->post_excerpt;
                } else {
                    $this->set_translation_progress($post_id, floor(($progress_step / $total_steps) * 100), $this->t('translate_content', array($language_name)), $language, 'content');
                    $content = $mode === 'seo' ? $post->post_content : $this->translate_gutenberg_content($post->post_content, $source_language, $language, $post_id);
                    if ($mode !== 'seo') {
                        $content = $this->localize_reusable_block_refs($content, $source_language, $language);
                        $content = $this->localize_internal_links($content, $language);
                    }
                    $progress_step++;
                    $this->set_translation_progress($post_id, floor(($progress_step / $total_steps) * 100), $this->t('translate_title', array($language_name)), $language, 'title');

                    $title = $this->translate_plain_text($post->post_title, $source_language, $language, 'post title');
                    $progress_step++;
                    $this->set_translation_progress($post_id, floor(($progress_step / $total_steps) * 100), $this->t('translate_excerpt', array($language_name)), $language, 'excerpt');

                    $excerpt = $post->post_excerpt ? $this->translate_plain_text($post->post_excerpt, $source_language, $language, 'post excerpt') : '';
                    $progress_step++;
                }

                $this->set_translation_progress($post_id, floor(($progress_step / $total_steps) * 100), $this->t('translate_seo', array($language_name)), $language, 'seo');
                $seo = $mode === 'content'
                    ? $this->fallback_seo_payload($title, $excerpt, $language)
                    : $this->adapt_seo($post, $source_language, $language, $title, $excerpt, $content);
                $progress_step++;

                $custom_meta = array();
                if ($mode !== 'seo' && $this->has_elementor_document($post_id)) {
                    $this->set_translation_progress($post_id, floor(($progress_step / $total_steps) * 100), $this->t('translate_elementor_progress', array($language_name)), $language, 'elementor');
                    $custom_meta = $this->translate_elementor_documents_now($post_id, $source_language, $language);
                    $progress_step++;
                }
                if ($mode !== 'seo' && $this->has_translatable_custom_fields($post_id)) {
                    $this->set_translation_progress($post_id, floor(($progress_step / $total_steps) * 100), $this->t('translate_custom_fields', array($language_name)), $language, 'custom-fields');
                    $custom_meta = array_merge($custom_meta, $this->translate_custom_meta_values($post_id, $source_language, $language));
                    $progress_step++;
                }

                $this->set_translation_progress($post_id, floor(($progress_step / $total_steps) * 100), $this->t('save_polylang', array($language_name)), $language, 'save');

                update_post_meta($post_id, $this->meta_key('content', $language), wp_slash($content));
                update_post_meta($post_id, $this->meta_key('title', $language), wp_slash($title));
                update_post_meta($post_id, $this->meta_key('excerpt', $language), wp_slash($excerpt));
                update_post_meta($post_id, $this->meta_key('seo', $language), wp_slash(wp_json_encode($seo, JSON_UNESCAPED_UNICODE)));
                update_post_meta($post_id, $this->meta_key('hash', $language), $hash);

                $translation_post_id = $this->upsert_polylang_translation($post, $source_language, $language, $title, $content, $excerpt, $seo, $hash, $custom_meta);
                if ($translation_post_id) {
                    update_post_meta($post_id, $this->meta_key('post', $language), $translation_post_id);
                }

                update_post_meta($post_id, $this->meta_key('status', $language), 'completed');
                delete_post_meta($post_id, $this->meta_key('error', $language));
                if ($this->option('review_required', '1') === '1') {
                    $this->set_review_status($post_id, $language, 'needs_review');
                }
                $progress_step++;
                $this->set_translation_progress($post_id, floor(($progress_step / $total_steps) * 100), $this->t('language_done', array($language_name)), $language, 'completed');
                $this->record_log('success', $this->t('created_updated_log'), $post_id, $language);
            } catch (Exception $exception) {
                update_post_meta($post_id, $this->meta_key('status', $language), 'error');
                update_post_meta($post_id, $this->meta_key('error', $language), $exception->getMessage());
                $progress_step += $steps_per_language;
                $this->set_translation_progress($post_id, floor(($progress_step / $total_steps) * 100), $this->t('language_error', array($language_name, $this->safe_substr($exception->getMessage(), 0, 120))), $language, 'error');
                $this->record_log('error', $exception->getMessage(), $post_id, $language);
            }
        }

        $this->update_quality_report($post_id);
        $this->set_translation_progress($post_id, 100, $this->has_status_errors($post_id) ? $this->t('final_error') : $this->t('final_done'), '', 'done', true);
    }

    private function clear_translation_meta($post_id) {
        foreach ($this->language_codes() as $language) {
            foreach (array('content', 'title', 'excerpt', 'seo', 'hash', 'status', 'error', 'post') as $kind) {
                delete_post_meta($post_id, $this->meta_key($kind, $language));
            }
        }
        delete_post_meta($post_id, $this->progress_meta_key());
        delete_post_meta($post_id, self::QA_META_KEY);
        if (function_exists('wp_clear_scheduled_hook')) {
            wp_clear_scheduled_hook(self::CRON_HOOK, array(absint($post_id)));
        }
        $this->delete_translation_job_state($post_id);
    }

    private function translation_belongs_to_source($translation_post_id, $source_post_id, $language = '') {
        $translation_post_id = absint($translation_post_id);
        $source_post_id = absint($source_post_id);
        if (!$translation_post_id || !$source_post_id || $translation_post_id === $source_post_id) {
            return false;
        }
        if (absint(get_post_meta($translation_post_id, '_linguarank_ai_source_post_id', true)) === $source_post_id) {
            return true;
        }
        if ($language !== '' && absint(get_post_meta($source_post_id, $this->meta_key('post', $language), true)) === $translation_post_id) {
            return true;
        }
        return false;
    }

    private function translation_post_ids_for_source($post_id) {
        $post_id = absint($post_id);
        $post = get_post($post_id);
        if (!$post) {
            return array();
        }
        $ids = array();
        $source_language = $this->post_source_language($post);
        foreach ($this->language_codes() as $language) {
            if ($language === $source_language) {
                continue;
            }
            $stored = absint(get_post_meta($post_id, $this->meta_key('post', $language), true));
            if ($stored && $this->translation_belongs_to_source($stored, $post_id, $language) && get_post($stored)) {
                $ids[] = $stored;
            }
        }
        foreach ($this->polylang_post_translations($post_id) as $language => $translation_post_id) {
            if ($language === $source_language) {
                continue;
            }
            $translation_post_id = absint($translation_post_id);
            if ($this->translation_belongs_to_source($translation_post_id, $post_id, $language) && get_post($translation_post_id)) {
                $ids[] = $translation_post_id;
            }
        }
        // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key,WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Backup lookup is scoped to this plugin's source marker and runs only on explicit cleanup.
        $linked = get_posts(array(
            'post_type' => 'any',
            'post_status' => 'any',
            'numberposts' => -1,
            'fields' => 'ids',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Backup lookup is scoped to this plugin's source marker and runs only on explicit cleanup.
            'meta_key' => '_linguarank_ai_source_post_id',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Backup lookup is scoped to this plugin's source marker and runs only on explicit cleanup.
            'meta_value' => $post_id,
            'suppress_filters' => false,
        ));
        foreach ((array) $linked as $linked_post_id) {
            $linked_post_id = absint($linked_post_id);
            if ($linked_post_id && $linked_post_id !== $post_id && get_post($linked_post_id)) {
                $ids[] = $linked_post_id;
            }
        }
        return array_values(array_unique(array_filter(array_map('absint', $ids))));
    }

    private function delete_translation_posts_for_source($post_id) {
        $deleted = array();
        $errors = array();
        foreach ($this->translation_post_ids_for_source($post_id) as $translation_post_id) {
            if (!current_user_can('delete_post', $translation_post_id)) {
                $errors[] = '#' . $translation_post_id . ': ' . $this->t('not_allowed_clear');
                continue;
            }
            $result = wp_delete_post($translation_post_id, true);
            if ($result) {
                $deleted[] = $translation_post_id;
            } else {
                $errors[] = '#' . $translation_post_id;
            }
        }
        return array('deleted' => count($deleted), 'deleted_ids' => $deleted, 'errors' => $errors);
    }

    private function clear_translations_for_source($post_id) {
        $token = $this->acquire_translation_worker_lock($post_id);
        if ($token === '') {
            return array('deleted' => 0, 'busy' => true, 'message' => $this->t('worker_busy'));
        }
        try {
            $result = $this->delete_translation_posts_for_source($post_id);
            if (empty($result['errors'])) {
                $this->clear_translation_meta($post_id);
            }
        } finally {
            $this->release_translation_worker_lock($token);
        }
        $message = $this->t('translations_deleted', array(absint($result['deleted'] ?? 0)));
        if (!empty($result['errors'])) {
            $message .= ' ' . $this->t('translation_delete_failed', array(implode('; ', $result['errors'])));
        }
        $this->set_translation_progress($post_id, 100, $message, '', empty($result['errors']) ? 'deleted' : 'error', true);
        $this->record_log(empty($result['errors']) ? 'success' : 'error', $message, $post_id);
        return array_merge($result, array('message' => $message));
    }

    private function build_quality_report($post_id) {
        $post_id = absint($post_id);
        $source = get_post($post_id);
        if (!$source) {
            return array('checked' => 0, 'issues' => array(), 'updated' => time());
        }

        $issues = array();
        $scores = array();
        $checked = 0;
        $source_seo = $this->source_seo_context($source);
        foreach ($this->translation_status_data($post_id) as $item) {
            if (($item['status'] ?? '') === 'source') {
                continue;
            }

            $language = sanitize_key($item['language'] ?? '');
            $translation_post_id = absint($item['translation_post_id'] ?? 0);
            $translation = $translation_post_id ? get_post($translation_post_id) : null;
            if (!$translation) {
                continue;
            }

            $checked++;
            $validation = $this->validate_fragment_shape($source->post_content, $translation->post_content, true, array('href'));
            if (!$validation['valid']) {
                $issues[] = array('language' => $language, 'post_id' => $translation_post_id, 'message' => $this->t('qa_structure_issue', array($this->job_language_name($language), $validation['message'])));
            }

            if (trim((string) $translation->post_title) === '') {
                $issues[] = array('language' => $language, 'post_id' => $translation_post_id, 'message' => $this->t('qa_missing_title', array($this->job_language_name($language))));
            }

            $target_seo = $this->source_seo_context($translation);
            foreach (array('title', 'meta_description', 'focus_keyphrase') as $seo_key) {
                if (trim((string) ($source_seo[$seo_key] ?? '')) !== '' && trim((string) ($target_seo[$seo_key] ?? '')) === '') {
                    $issues[] = array('language' => $language, 'post_id' => $translation_post_id, 'message' => $this->t('qa_missing_seo', array($this->job_language_name($language), $seo_key)));
                }
            }

            if ((string) $source->post_name !== '' && (string) $translation->post_name === (string) $source->post_name) {
                $issues[] = array('language' => $language, 'post_id' => $translation_post_id, 'message' => $this->t('qa_slug_same', array($this->job_language_name($language))));
            }

            $quality = LinguaRank_AI_Quality::score(
                $source,
                $translation,
                $language,
                !empty($validation['valid']),
                $this->option('glossary_entries', array()),
                $target_seo
            );
            $scores[$language] = absint($quality['score'] ?? 0);
        }

        $average_score = $scores ? (int) round(array_sum($scores) / count($scores)) : 0;

        return array('checked' => $checked, 'issues' => array_slice($issues, 0, 12), 'issue_count' => count($issues), 'scores' => $scores, 'score' => $average_score, 'updated' => time());
    }

    private function update_quality_report($post_id) {
        $report = $this->build_quality_report($post_id);
        update_post_meta(absint($post_id), self::QA_META_KEY, $report);
        return $report;
    }

    private function render_quality_report($post_id) {
        $report = get_post_meta(absint($post_id), self::QA_META_KEY, true);
        if (!is_array($report) || empty($report['updated'])) {
            return '';
        }

        $issues = isset($report['issues']) && is_array($report['issues']) ? $report['issues'] : array();
        $issue_count = absint($report['issue_count'] ?? count($issues));
        $checked = absint($report['checked'] ?? 0);
        $score = absint($report['score'] ?? 0);
        $is_ok = $issue_count === 0;

        ob_start();
        ?>
        <div class="linguarank-ai-qa-report <?php echo esc_attr($is_ok ? 'is-ok' : 'is-warn'); ?>">
            <strong><?php echo esc_html($this->t('qa_title')); ?></strong>
            <b class="linguarank-ai-qa-score"><?php echo esc_html($this->t('qa_score', array($score))); ?></b>
            <span><?php echo esc_html($is_ok ? $this->t('qa_ok', array($checked)) : $this->t('qa_warn', array($issue_count, $checked))); ?></span>
            <?php if ($issues) : ?>
                <ul class="linguarank-ai-qa-list">
                    <?php foreach ($issues as $issue) : ?>
                        <li><?php echo esc_html((string) ($issue['message'] ?? '')); ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
        <?php
        return trim(ob_get_clean());
    }

    private function protect_gutenberg_comments($html) {
        $comments = array();
        $index = 0;
        $content = preg_replace_callback('/<!--\s*\/?wp:[\s\S]*?-->/i', function ($match) use (&$comments, &$index) {
            $token = '{{LINGUARANK_AI_WP_COMMENT_' . str_pad((string) $index, 4, '0', STR_PAD_LEFT) . '}}';
            $comments[$token] = $match[0];
            $index++;

            return $token;
        }, (string) $html);

        return array(
            'content' => is_string($content) ? $content : (string) $html,
            'comments' => $comments,
        );
    }

    private function restore_gutenberg_comments($html, $comments) {
        $html = (string) $html;
        if (empty($comments) || !is_array($comments)) {
            return $html;
        }

        foreach ($comments as $token => $comment) {
            $html = str_replace((string) $token, (string) $comment, $html);

            if (preg_match('/LINGUARANK_AI_WP_COMMENT_(\d+)/', (string) $token, $match)) {
                $number = preg_quote($match[1], '/');
                $html = preg_replace('/\{\{\s*LINGUARANK[\s_-]*AI[\s_-]*WP[\s_-]*COMMENT[\s_-]*' . $number . '\s*\}\}/i', (string) $comment, $html);
            }
        }

        return $html;
    }

    private function repair_gutenberg_comments($original, $translated) {
        if ($this->gutenberg_comment_signature($original) === $this->gutenberg_comment_signature($translated)) {
            return (string) $translated;
        }

        $original_tokens = $this->gutenberg_repair_tokens($original, true);
        $translated_clean = $this->strip_gutenberg_comment_like_tokens($translated);
        $translated_tokens = $this->gutenberg_repair_tokens($translated_clean, false);
        $original_non_comments = array_values(array_filter($original_tokens, function ($token) {
            return $token['type'] !== 'comment';
        }));

        if (count($original_non_comments) !== count($translated_tokens)) {
            return (string) $translated;
        }

        $rebuilt = '';
        $translated_index = 0;
        foreach ($original_tokens as $token) {
            if ($token['type'] === 'comment') {
                $rebuilt .= $token['value'];
                continue;
            }

            if (!isset($translated_tokens[$translated_index])) {
                return (string) $translated;
            }

            $translated_token = $translated_tokens[$translated_index];
            if ($token['type'] !== $translated_token['type']) {
                return (string) $translated;
            }

            if ($token['type'] === 'tag' && $this->html_tag_token_name($token['value']) !== $this->html_tag_token_name($translated_token['value'])) {
                return (string) $translated;
            }

            $rebuilt .= $translated_token['value'];
            $translated_index++;
        }

        return $this->gutenberg_comment_signature($original) === $this->gutenberg_comment_signature($rebuilt)
            ? $rebuilt
            : (string) $translated;
    }

    private function strip_gutenberg_comment_like_tokens($html) {
        $html = preg_replace('/<!--\s*\/?wp:[\s\S]*?-->/i', '', (string) $html);
        $html = preg_replace('/\{\{\s*LINGUARANK[\s_-]*AI[\s_-]*WP[\s_-]*COMMENT[\s_-]*\d+\s*\}\}/i', '', is_string($html) ? $html : '');

        return is_string($html) ? $html : '';
    }

    private function gutenberg_repair_tokens($html, $include_comments) {
        $parts = preg_split('/(<!--\s*\/?wp:[\s\S]*?-->|<[^>]+>)/i', (string) $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        $tokens = array();

        foreach ($parts as $part) {
            if ($part === '' || $part === null) {
                continue;
            }

            if (preg_match('/^<!--\s*\/?wp:[\s\S]*?-->$/i', $part)) {
                if ($include_comments) {
                    $tokens[] = array('type' => 'comment', 'value' => $part);
                }
                continue;
            }

            $tokens[] = array(
                'type' => $part[0] === '<' ? 'tag' : 'text',
                'value' => $part,
            );
        }

        return $tokens;
    }

    private function html_tag_token_name($tag) {
        if (preg_match('/^<\s*(\/?)\s*([a-z][a-z0-9:-]*)\b/i', (string) $tag, $match)) {
            return strtolower(($match[1] ? '/' : '') . $match[2]);
        }

        return '';
    }

    private function strip_code_fences($text) {
        $text = trim((string) $text);
        if (preg_match('/^```(?:html|php|json|text|wordpress|wp)?\s*(.*?)\s*```$/is', $text, $match)) {
            return trim($match[1]);
        }

        return $text;
    }

    private function safe_substr($text, $start, $length) {
        if (function_exists('mb_substr')) {
            return mb_substr((string) $text, $start, $length);
        }

        return substr((string) $text, $start, $length);
    }

    private function safe_strlen($text) {
        if (function_exists('mb_strlen')) {
            return mb_strlen((string) $text);
        }

        return strlen((string) $text);
    }

    /**
     * Compare the structure of a source and a translated fragment.
     *
     * @param bool  $structure_only Skip text-level token checks. Use for content rebuilt from validated text
     *                              segments, where protected literals were already checked per segment and
     *                              entities may be re-encoded.
     * @param array $ignore_attrs   Protected attribute names whose values may differ (for example localized href).
     */
    private function validate_fragment_shape($original, $translated, $structure_only = false, $ignore_attrs = array()) {
        if (trim((string) $translated) === '') {
            return array('valid' => false, 'message' => 'empty translation');
        }

        $original_comments = $this->gutenberg_comment_signature($original);
        $translated_comments = $this->gutenberg_comment_signature($translated);
        if ($original_comments !== $translated_comments) {
            return array('valid' => false, 'message' => 'Gutenberg comment signature changed: ' . $this->first_signature_difference($original_comments, $translated_comments));
        }

        if (function_exists('parse_blocks')) {
            $original_blocks = parse_blocks($original);
            $translated_blocks = parse_blocks($translated);
            $difference = $this->block_shape_difference($original_blocks, $translated_blocks, array());
            if ($difference !== '') {
                return array('valid' => false, 'message' => 'block tree changed: ' . $difference);
            }
        }

        if (!$structure_only) {
            $original_tokens = $this->protected_text_token_signature($original);
            $translated_tokens = $this->protected_text_token_signature($translated);
            if ($original_tokens !== $translated_tokens) {
                return array('valid' => false, 'message' => 'protected text tokens changed: ' . $this->first_signature_difference($original_tokens, $translated_tokens));
            }
        }

        $original_tags = $this->html_tag_signature($original);
        $translated_tags = $this->html_tag_signature($translated);
        if ($original_tags !== $translated_tags) {
            return array('valid' => false, 'message' => 'HTML tag order changed: ' . $this->first_signature_difference($original_tags, $translated_tags));
        }

        $original_attr_names = $this->html_attribute_name_signature($original);
        $translated_attr_names = $this->html_attribute_name_signature($translated);
        if ($original_attr_names !== $translated_attr_names) {
            return array('valid' => false, 'message' => 'HTML attribute set changed: ' . $this->first_signature_difference($original_attr_names, $translated_attr_names));
        }

        $original_attrs = $this->html_protected_attribute_signature($original, $ignore_attrs);
        $translated_attrs = $this->html_protected_attribute_signature($translated, $ignore_attrs);
        if ($original_attrs !== $translated_attrs) {
            return array('valid' => false, 'message' => 'protected HTML attributes changed: ' . $this->first_signature_difference($original_attrs, $translated_attrs));
        }

        return array('valid' => true, 'message' => '');
    }

    /**
     * Describe the first position where two signatures differ, e.g. "#4 expected br, got /p".
     */
    private function first_signature_difference($expected, $actual) {
        $expected = array_values((array) $expected);
        $actual = array_values((array) $actual);
        $count = max(count($expected), count($actual));
        for ($i = 0; $i < $count; $i++) {
            $left = $expected[$i] ?? '(nothing)';
            $right = $actual[$i] ?? '(nothing)';
            if ($left !== $right) {
                return sprintf('#%d expected %s, got %s', $i + 1, $this->safe_substr((string) $left, 0, 80), $this->safe_substr((string) $right, 0, 80));
            }
        }

        return 'order differs';
    }

    /**
     * Return '' when two parsed block trees have the same shape, otherwise a short description with the block path.
     */
    private function block_shape_difference($left, $right, $path) {
        if (count($left) !== count($right)) {
            return sprintf('%s has %d blocks instead of %d', $path ? 'block ' . implode('.', $path) : 'top level', count($right), count($left));
        }

        foreach ($left as $index => $left_block) {
            $right_block = $right[$index] ?? array();
            $here = array_merge($path, array((int) $index));
            $left_name = $left_block['blockName'] ?? null;
            $right_name = $right_block['blockName'] ?? null;
            if ($left_name !== $right_name) {
                return sprintf('block %s is %s instead of %s', implode('.', $here), $right_name ?: 'freeform', $left_name ?: 'freeform');
            }
            if ($this->recursive_keys($left_block['attrs'] ?? array()) !== $this->recursive_keys($right_block['attrs'] ?? array())) {
                return sprintf('attributes of %s %s changed', $left_name ?: 'freeform', implode('.', $here));
            }
            $inner = $this->block_shape_difference($left_block['innerBlocks'] ?? array(), $right_block['innerBlocks'] ?? array(), $here);
            if ($inner !== '') {
                return $inner;
            }
        }

        return '';
    }

    private function gutenberg_comment_signature($html) {
        preg_match_all('/<!--\s*(\/?)wp:([a-z0-9\-\/]+)\b[\s\S]*?-->/i', (string) $html, $matches, PREG_SET_ORDER);
        $signature = array();
        foreach ($matches as $match) {
            $signature[] = ($match[1] ? '/' : '') . strtolower($match[2]);
        }

        return $signature;
    }

    private function html_tag_signature($html) {
        $html = $this->strip_gutenberg_comment_like_tokens($html);
        preg_match_all('/<\/?\s*([a-z][a-z0-9:-]*)\b/i', (string) $html, $matches, PREG_SET_ORDER);
        $signature = array();
        foreach ($matches as $match) {
            $signature[] = strtolower($match[0][1] === '/' ? '/' . $match[1] : $match[1]);
        }

        return $signature;
    }

    private function html_attribute_name_signature($html) {
        $html = $this->strip_gutenberg_comment_like_tokens($html);
        preg_match_all('/<\s*(?!\/|!)([a-z][a-z0-9:-]*)([^<>]*?)>/i', (string) $html, $tags, PREG_SET_ORDER);
        $signature = array();

        foreach ($tags as $tag_index => $tag) {
            $tag_name = strtolower($tag[1]);
            preg_match_all('/\s([a-z_:][a-z0-9_:\.-]*)\s*=\s*("[^"]*"|\'[^\']*\')/i', $tag[2], $attrs, PREG_SET_ORDER);

            foreach ($attrs as $attr) {
                $name = strtolower($attr[1]);
                $signature[] = $tag_index . ':' . $tag_name . ':' . $name;
            }
        }

        return $signature;
    }

    private function protected_text_token_signature($text) {
        $patterns = array(
            'url' => '/\b(?:https?:\/\/|mailto:|tel:)[^\s<>"\']+/iu',
            'email' => '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu',
            'printf' => '/%(?:\d+\$)?[bcdeEfFgGosuxX]/u',
            'brace' => '/\{\{[^{}]+\}\}|\{[A-Za-z0-9_.:\-]+\}/u',
            'colon' => '/(?<!\w):[A-Za-z_][A-Za-z0-9_\-]*/u',
            'entity' => '/&(?:#[0-9]+|#x[0-9a-f]+|[a-z][a-z0-9]+);/iu',
            'shortcode' => '/\[(?:\/?[A-Za-z][A-Za-z0-9_\-:]*)(?:\s+[^\]]*)?\]/u',
        );
        $signature = array();

        foreach ($patterns as $name => $pattern) {
            preg_match_all($pattern, (string) $text, $matches);
            foreach ($matches[0] as $match) {
                $signature[] = $name . ':' . $match;
            }
        }

        return $signature;
    }

    private function html_protected_attribute_signature($html, $ignore_attrs = array()) {
        $ignore_attrs = array_map('strtolower', (array) $ignore_attrs);
        $html = $this->strip_gutenberg_comment_like_tokens($html);
        preg_match_all('/<\s*(?!\/|!)([a-z][a-z0-9:-]*)([^<>]*?)>/i', (string) $html, $tags, PREG_SET_ORDER);
        $signature = array();

        foreach ($tags as $tag_index => $tag) {
            $tag_name = strtolower($tag[1]);
            preg_match_all('/\s([a-z_:][a-z0-9_:\.-]*)\s*=\s*("[^"]*"|\'[^\']*\')/i', $tag[2], $attrs, PREG_SET_ORDER);

            foreach ($attrs as $attr) {
                $name = strtolower($attr[1]);
                if (!$this->is_protected_html_attribute($name) || in_array($name, $ignore_attrs, true)) {
                    continue;
                }

                $value = substr($attr[2], 1, -1);
                $signature[] = $tag_index . ':' . $tag_name . ':' . $name . '=' . $value;
            }
        }

        return $signature;
    }

    private function is_protected_html_attribute($name) {
        if (strpos($name, 'data-') === 0) {
            return true;
        }

        return in_array($name, array(
            'class',
            'id',
            'href',
            'src',
            'srcset',
            'style',
            'rel',
            'target',
            'type',
            'name',
            'role',
            'width',
            'height',
        ), true);
    }

    private function recursive_keys($array, $prefix = '') {
        if (!is_array($array)) {
            return array();
        }

        $keys = array();
        foreach ($array as $key => $value) {
            $path = $prefix . (string) $key;
            $keys[] = $path;
            if (is_array($value)) {
                $keys = array_merge($keys, $this->recursive_keys($value, $path . '.'));
            }
        }

        sort($keys);
        return $keys;
    }

    private function source_hash($post) {
        $terms = array();
        foreach (get_object_taxonomies($post->post_type) as $taxonomy) {
            if (in_array($taxonomy, array('language', 'post_translations'), true)) {
                continue;
            }
            $taxonomy_terms = wp_get_object_terms($post->ID, $taxonomy, array('fields' => 'names'));
            if (!is_wp_error($taxonomy_terms)) {
                $terms[$taxonomy] = array_values(array_map('strval', $taxonomy_terms));
            }
        }

        return hash('sha256', implode("\n---\n", array(
            'source:' . $this->post_source_language($post),
            (string) $post->post_title,
            (string) $post->post_excerpt,
            (string) $post->post_content,
            wp_json_encode($this->source_seo_context($post), JSON_UNESCAPED_UNICODE),
            wp_json_encode($this->custom_meta_source_values($post->ID), JSON_UNESCAPED_UNICODE),
            class_exists('LinguaRank_AI_Elementor') ? LinguaRank_AI_Elementor::fingerprint($post->ID) : '',
            wp_json_encode($terms, JSON_UNESCAPED_UNICODE),
        )));
    }

    private function meta_key($kind, $language) {
        return '_linguarank_ai_' . sanitize_key($kind) . '_' . sanitize_key($language);
    }
}

register_activation_hook(__FILE__, array('LinguaRank_AI_Plugin', 'activate'));

register_deactivation_hook(__FILE__, function () {
    if (function_exists('wp_unschedule_hook')) {
        wp_unschedule_hook(LinguaRank_AI_Plugin::CRON_HOOK);
        wp_unschedule_hook(LinguaRank_AI_Plugin::REVIEW_CRON_HOOK);
    } else {
        wp_clear_scheduled_hook(LinguaRank_AI_Plugin::CRON_HOOK);
        wp_clear_scheduled_hook(LinguaRank_AI_Plugin::REVIEW_CRON_HOOK);
    }
    delete_option(LinguaRank_AI_Plugin::WORKER_LOCK_KEY);
    delete_transient(LinguaRank_AI_Plugin::WORKER_COOLDOWN_KEY);
});

LinguaRank_AI_Plugin::instance();
