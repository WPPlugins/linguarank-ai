# Elementor widget adapters

LinguaRank AI automatically discovers reader-facing Elementor controls, including
repeaters and nested data. A widget adapter is only needed when a third-party
widget stores readable text in a custom structure that cannot be inferred from
its registered controls.

Register the adapter after plugins load:

```php
add_action('plugins_loaded', function () {
    LinguaRank_AI_Elementor::register_adapter(
        'vendor-special-widget',
        function (array $element, array $context) {
            return array(
                array(
                    'path'  => array('settings', 'custom_payload', 'headline'),
                    'value' => $element['settings']['custom_payload']['headline'] ?? '',
                ),
            );
        }
    );
});
```

The callback receives the Elementor element and translation context. Return
reader-facing string fragments with their exact setting paths. Do not return
URLs, CSS, IDs, dynamic tags, media references, or layout values.

Available extension points:

* `linguarank_ai/elementor/fragments`
* `linguarank_ai/elementor/adapter`
* `linguarank_ai/elementor/widget_controls`
* `linguarank_ai/elementor/is_technical_key`
* `linguarank_ai/elementor/is_reader_text`
* `linguarank_ai/elementor/adapter_error`

Use the Compatibility screen in LinguaRank AI to inspect the widgets registered
on the current site. The matrix is calculated locally and loaded only on demand.
