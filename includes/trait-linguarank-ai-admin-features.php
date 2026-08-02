<?php
/**
 * Admin renderers for advanced LinguaRank AI features.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait LinguaRank_AI_Admin_Features_Trait {
    private function render_structured_glossary() {
        $entries = $this->option('glossary_entries', array());
        $entries = $entries ?: array(array('source' => '', 'translation' => '', 'language' => '*', 'mode' => 'translate', 'note' => ''));
        $languages = $this->languages_config();
        ob_start();
        ?>
        <section class="linguarank-ai-structured-glossary" data-linguarank-ai-glossary>
            <header>
                <div><h3><?php echo esc_html($this->t('structured_glossary')); ?></h3><p><?php echo esc_html($this->t('structured_glossary_note')); ?></p></div>
                <button type="button" class="button linguarank-ai-add-glossary-row"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span><?php echo esc_html($this->t('add_glossary_rule')); ?></button>
            </header>
            <div class="linguarank-ai-glossary-columns" aria-hidden="true">
                <span><?php echo esc_html($this->t('glossary_col_term')); ?></span>
                <span><?php echo esc_html($this->t('glossary_col_translation')); ?></span>
                <span><?php echo esc_html($this->t('glossary_col_language')); ?></span>
                <span><?php echo esc_html($this->t('glossary_col_rule')); ?></span>
                <span><?php echo esc_html($this->t('glossary_col_context')); ?></span>
                <span></span>
            </div>
            <div class="linguarank-ai-glossary-table" data-linguarank-ai-glossary-rows>
                <?php foreach ($entries as $index => $entry) : ?>
                    <?php echo wp_kses($this->render_glossary_row($index, $entry, $languages), $this->allowed_admin_html()); ?>
                <?php endforeach; ?>
            </div>
            <template data-linguarank-ai-glossary-template><?php echo wp_kses($this->render_glossary_row('__INDEX__', array('source' => '', 'translation' => '', 'language' => '*', 'mode' => 'translate', 'note' => ''), $languages), $this->allowed_admin_html()); ?></template>
        </section>
        <?php
        return trim(ob_get_clean());
    }

    private function render_glossary_row($index, $entry, $languages) {
        $prefix = self::OPTION_KEY . '[glossary_entries][' . $index . ']';
        ob_start();
        ?>
        <div class="linguarank-ai-glossary-row" data-linguarank-ai-glossary-row>
            <label><span><?php echo esc_html($this->t('glossary_col_term')); ?></span><input type="text" name="<?php echo esc_attr($prefix . '[source]'); ?>" value="<?php echo esc_attr($entry['source'] ?? ''); ?>" maxlength="180"></label>
            <label><span><?php echo esc_html($this->t('glossary_col_translation')); ?></span><input type="text" name="<?php echo esc_attr($prefix . '[translation]'); ?>" value="<?php echo esc_attr($entry['translation'] ?? ''); ?>" maxlength="240"></label>
            <label><span><?php echo esc_html($this->t('glossary_col_language')); ?></span><select name="<?php echo esc_attr($prefix . '[language]'); ?>"><option value="*" <?php selected(($entry['language'] ?? '*'), '*'); ?>><?php echo esc_html($this->t('all_languages')); ?></option><?php foreach ($languages as $code => $info) : ?><option value="<?php echo esc_attr($code); ?>" <?php selected(($entry['language'] ?? '*'), $code); ?>><?php echo esc_html($info['native'] ?? strtoupper($code)); ?></option><?php endforeach; ?></select></label>
            <label><span><?php echo esc_html($this->t('glossary_col_rule')); ?></span><select name="<?php echo esc_attr($prefix . '[mode]'); ?>"><option value="preserve" <?php selected(($entry['mode'] ?? ''), 'preserve'); ?>><?php echo esc_html($this->t('rule_preserve')); ?></option><option value="translate" <?php selected(($entry['mode'] ?? 'translate'), 'translate'); ?>><?php echo esc_html($this->t('rule_translate')); ?></option><option value="preferred" <?php selected(($entry['mode'] ?? ''), 'preferred'); ?>><?php echo esc_html($this->t('rule_preferred')); ?></option></select></label>
            <label class="linguarank-ai-glossary-note"><span><?php echo esc_html($this->t('glossary_col_context')); ?></span><input type="text" name="<?php echo esc_attr($prefix . '[note]'); ?>" value="<?php echo esc_attr($entry['note'] ?? ''); ?>" maxlength="300" placeholder="<?php echo esc_attr($this->t('glossary_context_placeholder')); ?>"></label>
            <button type="button" class="button-link-delete linguarank-ai-remove-glossary-row" title="<?php echo esc_attr($this->t('delete')); ?>" aria-label="<?php echo esc_attr($this->t('delete')); ?>"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button>
        </div>
        <?php
        return trim(ob_get_clean());
    }

    private function render_elementor_compatibility_panel() {
        $report = LinguaRank_AI_Elementor::compatibility_report();
        $supported = count(array_filter($report, static function ($item) { return ($item['status'] ?? '') === 'supported'; }));
        ob_start();
        ?>
        <section class="linguarank-ai-panel linguarank-ai-compatibility-panel">
            <div class="linguarank-ai-panel-heading"><h2><?php echo esc_html($this->t('elementor_matrix')); ?></h2><span><?php echo esc_html($this->t('elementor_matrix_note')); ?></span></div>
            <div class="linguarank-ai-compatibility-summary"><strong><?php echo esc_html($supported); ?></strong><span>/ <?php echo esc_html(count($report)); ?> <?php echo esc_html($this->t('supported')); ?></span></div>
            <?php if (!$report) : ?>
                <p class="linguarank-ai-empty-log"><?php echo esc_html($this->t('elementor_not_active')); ?></p>
            <?php else : ?>
                <div class="linguarank-ai-table-scroll"><table class="widefat striped"><thead><tr><th><?php echo esc_html($this->t('widget')); ?></th><th><?php echo esc_html($this->t('reader_controls')); ?></th><th><?php echo esc_html($this->t('adapter')); ?></th><th><?php echo esc_html($this->t('status')); ?></th></tr></thead><tbody>
                <?php foreach (array_slice($report, 0, 250) as $item) : ?><tr><td><strong><?php echo esc_html($item['label']); ?></strong><small><?php echo esc_html($item['widget']); ?></small></td><td><?php echo esc_html(absint($item['reader_controls'])); ?><?php if (!empty($item['repeaters'])) : ?> / <?php echo esc_html(absint($item['repeaters'])); ?> <?php echo esc_html($this->t('repeaters')); ?><?php endif; ?></td><td><?php echo esc_html(!empty($item['adapter']) ? $this->t('enabled') : '-'); ?></td><td><span class="linguarank-ai-compat-status is-<?php echo esc_attr($item['status']); ?>"><?php echo esc_html($this->t($item['status'])); ?></span></td></tr><?php endforeach; ?>
                </tbody></table></div>
            <?php endif; ?>
        </section>
        <?php
        return trim(ob_get_clean());
    }

    private function render_custom_provider_settings() {
        ob_start();
        ?>
        <div class="linguarank-ai-custom-provider linguarank-ai-wide-field">
            <div class="linguarank-ai-section-heading"><h3><?php echo esc_html($this->t('custom_provider')); ?></h3><p><?php echo esc_html($this->t('custom_provider_note')); ?></p></div>
            <label class="linguarank-ai-toggle"><input type="checkbox" name="<?php echo esc_attr(self::OPTION_KEY); ?>[custom_provider_enabled]" value="1" <?php checked($this->option('custom_provider_enabled', '0'), '1'); ?>><span><?php echo esc_html($this->t('custom_provider_enable')); ?></span></label>
            <div class="linguarank-ai-form-grid">
                <label><span><?php echo esc_html($this->t('custom_provider_endpoint')); ?></span><input type="url" name="<?php echo esc_attr(self::OPTION_KEY); ?>[custom_provider_endpoint]" value="<?php echo esc_attr($this->option('custom_provider_endpoint', self::defaults()['custom_provider_endpoint'])); ?>" spellcheck="false"></label>
                <label><span><?php echo esc_html($this->t('custom_provider_model')); ?></span><input type="text" name="<?php echo esc_attr(self::OPTION_KEY); ?>[custom_provider_model]" value="<?php echo esc_attr($this->option('custom_provider_model', self::defaults()['custom_provider_model'])); ?>" spellcheck="false"></label>
                <label><span><?php echo esc_html($this->t('custom_provider_key')); ?></span><input type="password" name="<?php echo esc_attr(self::OPTION_KEY); ?>[custom_provider_api_key]" value="" placeholder="<?php echo esc_attr($this->option('custom_provider_api_key') ? $this->t('key_saved') : $this->t('optional')); ?>" autocomplete="new-password"></label>
            </div>
        </div>
        <?php
        return trim(ob_get_clean());
    }

    private function render_cost_settings() {
        ob_start();
        ?>
        <div class="linguarank-ai-cost-settings linguarank-ai-wide-field">
            <div class="linguarank-ai-section-heading"><h3><?php echo esc_html($this->t('token_rates')); ?></h3><p><?php echo esc_html($this->t('token_rates_note')); ?></p></div>
            <div class="linguarank-ai-form-grid">
                <label><span><?php echo esc_html($this->t('input_rate')); ?></span><input type="number" min="0" max="10000" step="0.0001" name="<?php echo esc_attr(self::OPTION_KEY); ?>[cost_input_per_million]" value="<?php echo esc_attr($this->option('cost_input_per_million', 0)); ?>"></label>
                <label><span><?php echo esc_html($this->t('output_rate')); ?></span><input type="number" min="0" max="10000" step="0.0001" name="<?php echo esc_attr(self::OPTION_KEY); ?>[cost_output_per_million]" value="<?php echo esc_attr($this->option('cost_output_per_million', 0)); ?>"></label>
                <label><span><?php echo esc_html($this->t('currency')); ?></span><input type="text" maxlength="6" name="<?php echo esc_attr(self::OPTION_KEY); ?>[cost_currency]" value="<?php echo esc_attr($this->option('cost_currency', 'USD')); ?>"></label>
            </div>
        </div>
        <?php
        return trim(ob_get_clean());
    }

    private function render_diagnostics_panel() {
        $url = wp_nonce_url(admin_url('admin-post.php?action=linguarank_ai_export_diagnostics'), 'linguarank_ai_export_diagnostics');
        ob_start();
        ?>
        <div class="linguarank-ai-diagnostics-card">
            <div><strong><?php echo esc_html($this->t('diagnostics')); ?></strong><span><?php echo esc_html($this->t('diagnostics_note')); ?></span></div>
            <a class="button" href="<?php echo esc_url($url); ?>"><span class="dashicons dashicons-download" aria-hidden="true"></span><?php echo esc_html($this->t('download_diagnostics')); ?></a>
        </div>
        <?php
        return trim(ob_get_clean());
    }
}
