<?php
/**
 * Splits HTML or plain-text fragments into translatable text segments.
 *
 * The model never receives HTML structure: each segment is readable text in
 * which inline tags, line breaks and protected literals are replaced by short
 * markers (<x1>…</x1>, <x2/>). The original markup is rebuilt byte-for-byte
 * around the translated text, so tags, attributes, comments and block
 * delimiters cannot be changed by the model.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class LinguaRank_AI_Segmenter {
    const FORMAT_VERSION = 'seg-1';

    /** Phrasing elements that stay inside a segment as paired markers. */
    private static $inline_tags = array(
        'a', 'abbr', 'acronym', 'b', 'bdi', 'bdo', 'big', 'cite', 'data', 'del', 'dfn', 'em', 'font', 'i', 'ins',
        'mark', 'q', 'rp', 'rt', 'ruby', 's', 'small', 'span', 'strike', 'strong', 'sub', 'sup', 'time', 'tt', 'u',
    );

    /** Void phrasing elements that stay inside a segment as void markers. */
    private static $inline_void_tags = array('br', 'img', 'wbr');

    /** Phrasing elements whose whole content is technical and is never sent for translation. */
    private static $inline_protected_tags = array('code', 'kbd', 'samp', 'var', 'svg', 'math');

    /** Elements whose content is copied verbatim and never segmented. */
    private static $raw_tags = array('script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes', 'noscript', 'plaintext', 'template', 'svg', 'math', 'object', 'select');

    /** Attributes with reader-facing text. */
    private static $text_attributes = array('alt', 'title', 'aria-label', 'placeholder');

    /** Entities that encode invisible or spacing characters; kept as entities when the source used them. */
    private static $sticky_entities = array('&nbsp;', '&#160;', '&#xa0;', '&shy;', '&#173;', '&zwj;', '&zwnj;', '&thinsp;', '&ensp;', '&emsp;', '&lrm;', '&rlm;', '&#8203;');

    /**
     * Split a fragment.
     *
     * @param string $fragment Fragment content (innerContent part, Elementor value, ACF value, classic content).
     * @param array  $options  protected_terms: literal strings that must not be translated.
     * @return array {mode, parts, segments}
     */
    public static function split($fragment, $options = array()) {
        $fragment = (string) $fragment;
        $terms = isset($options['protected_terms']) && is_array($options['protected_terms']) ? array_values(array_filter(array_map('strval', $options['protected_terms']))) : array();
        $tokens = self::tokenize($fragment);
        $has_markup = false;
        foreach ($tokens as $token) {
            if ($token['type'] !== 'text' || preg_match('/&(?:#[0-9]+|#x[0-9a-f]+|[a-z][a-z0-9]+);/i', $token['raw'])) {
                $has_markup = true;
                break;
            }
        }

        $state = array(
            'mode' => $has_markup ? 'html' : 'plain',
            'parts' => array(),
            'segments' => array(),
            'terms' => $terms,
        );

        if (!$has_markup) {
            self::emit_run($state, $tokens, false);

            return self::finish($state);
        }

        $run = array();
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token['type'] === 'text') {
                $run[] = $token;
                continue;
            }

            if ($token['type'] === 'tag') {
                $name = $token['name'];
                if (in_array($name, self::$inline_protected_tags, true) && !$token['closing']) {
                    // Swallow the whole element (up to its matching close) as one protected literal.
                    $end = self::matching_close($tokens, $i);
                    if ($end !== null) {
                        $raw = '';
                        for ($j = $i; $j <= $end; $j++) {
                            $raw .= $tokens[$j]['raw'];
                        }
                        $run[] = array('type' => 'protected', 'raw' => $raw);
                        $i = $end;
                        continue;
                    }
                }
                if (in_array($name, self::$inline_tags, true) || in_array($name, self::$inline_void_tags, true)) {
                    $run[] = $token;
                    continue;
                }
            }

            self::emit_run($state, $run, true);
            $run = array();
            self::emit_raw_token($state, $token);
        }
        self::emit_run($state, $run, true);

        return self::finish($state);
    }

    /**
     * Rebuild the fragment from translated segment texts.
     *
     * @param array $split        Result of split().
     * @param array $translations segment id => translated text with markers. Missing ids keep the source text.
     * @return string
     */
    public static function join($split, $translations) {
        $out = '';
        foreach ((array) $split['parts'] as $part) {
            if (isset($part['raw'])) {
                $out .= $part['raw'];
                continue;
            }
            if (isset($part['tag_template'])) {
                $out .= self::fill_template($part['tag_template'], $split, $translations);
                continue;
            }
            $sid = $part['seg'];
            $segment = $split['segments'][$sid];
            $text = array_key_exists($sid, (array) $translations) ? (string) $translations[$sid] : $segment['text'];
            $out .= self::render_segment($segment, $text, $split, $translations);
        }

        return $out;
    }

    /**
     * Validate a translated segment against its source markers.
     *
     * @return array {valid: bool, message: string}
     */
    public static function validate($segment, $translated) {
        $translated = (string) $translated;
        if (trim($translated) === '') {
            return array('valid' => false, 'message' => 'empty translation');
        }

        $expected = $segment['markers'];
        $seen = array();
        $stack = array();
        preg_match_all('/<(\/?)x(\d+)(\/?)>/', $translated, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $id = 'x' . $match[2];
            if (!isset($expected[$id])) {
                return array('valid' => false, 'message' => 'unknown marker ' . $id);
            }
            $is_void = $expected[$id]['kind'] !== 'pair';
            if ($is_void) {
                if ($match[1] !== '' || $match[3] !== '/') {
                    return array('valid' => false, 'message' => 'marker ' . $id . ' changed form');
                }
                $seen[$id] = ($seen[$id] ?? 0) + 1;
                continue;
            }
            if ($match[3] === '/') {
                return array('valid' => false, 'message' => 'paired marker ' . $id . ' was returned as a single marker');
            }
            if ($match[1] === '') {
                $stack[] = $id;
                $seen[$id] = ($seen[$id] ?? 0) + 1;
                continue;
            }
            $top = array_pop($stack);
            if ($top !== $id) {
                return array('valid' => false, 'message' => 'markers are not properly nested near closing ' . $id);
            }
        }
        if ($stack) {
            return array('valid' => false, 'message' => 'marker ' . end($stack) . ' is not closed');
        }
        foreach ($expected as $id => $marker) {
            $count = $seen[$id] ?? 0;
            if ($count !== 1) {
                return array('valid' => false, 'message' => ($count === 0 ? 'missing marker ' : 'duplicated marker ') . $id . ' (' . $marker['label'] . ')');
            }
        }

        $plain = preg_replace('/<\/?x\d+\/?>/', '', $translated);
        if (preg_match('/<\/?[a-z][a-z0-9-]*(?:\s[^<>]*)?\/?>/i', (string) $plain) && !preg_match('/<\/?[a-z][a-z0-9-]*(?:\s[^<>]*)?\/?>/i', (string) preg_replace('/<\/?x\d+\/?>/', '', $segment['text']))) {
            return array('valid' => false, 'message' => 'model returned HTML tags instead of markers');
        }
        if ($segment['mode'] === 'plain' && preg_match('/[<>]/', (string) $plain) && !preg_match('/[<>]/', (string) preg_replace('/<\/?x\d+\/?>/', '', $segment['text']))) {
            return array('valid' => false, 'message' => 'unexpected markup characters in plain text');
        }
        if (self::mb_len($translated) > (6 * self::mb_len($segment['text'])) + 400) {
            return array('valid' => false, 'message' => 'translation is much longer than the source');
        }
        if (preg_match('/\p{L}{2,}/u', (string) preg_replace('/<\/?x\d+\/?>/', ' ', $segment['text'])) && !preg_match('/\p{L}/u', (string) $plain)) {
            return array('valid' => false, 'message' => 'translation lost all readable text');
        }

        return array('valid' => true, 'message' => '');
    }

    /** Human-readable marker legend for the prompt. */
    public static function marker_legend($segment) {
        $lines = array();
        foreach ($segment['markers'] as $id => $marker) {
            $lines[] = ($marker['kind'] === 'pair' ? '<' . $id . '>…</' . $id . '>' : '<' . $id . '/>') . ' = ' . $marker['label'];
        }

        return implode('; ', $lines);
    }

    public static function segment_count($split) {
        return count((array) ($split['segments'] ?? array()));
    }

    // ------------------------------------------------------------------
    // Tokenizer
    // ------------------------------------------------------------------

    /**
     * Tokenize HTML into text, tag, comment and raw tokens. Concatenating raw values returns the input.
     */
    public static function tokenize($html) {
        $html = (string) $html;
        $tokens = array();
        $length = strlen($html);
        $offset = 0;
        $tag_re = '/\G<(\/?)([A-Za-z][A-Za-z0-9:._-]*)((?:\s+[^\s"\'>\/=]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?)*)\s*(\/?)>/';
        $text = '';

        while ($offset < $length) {
            $lt = strpos($html, '<', $offset);
            if ($lt === false) {
                $text .= substr($html, $offset);
                break;
            }
            $text .= substr($html, $offset, $lt - $offset);
            $offset = $lt;

            if (substr($html, $offset, 4) === '<!--') {
                $end = strpos($html, '-->', $offset + 4);
                $end = $end === false ? $length : $end + 3;
                self::push_text($tokens, $text);
                $tokens[] = array('type' => 'comment', 'raw' => substr($html, $offset, $end - $offset));
                $offset = $end;
                continue;
            }
            if (preg_match('/\G<[!?][^>]*>/', $html, $m, 0, $offset)) {
                self::push_text($tokens, $text);
                $tokens[] = array('type' => 'comment', 'raw' => $m[0]);
                $offset += strlen($m[0]);
                continue;
            }
            if (preg_match($tag_re, $html, $m, 0, $offset)) {
                self::push_text($tokens, $text);
                $name = strtolower($m[2]);
                $closing = $m[1] === '/';
                $tokens[] = array(
                    'type' => 'tag',
                    'raw' => $m[0],
                    'name' => $name,
                    'closing' => $closing,
                    'self_closing' => $m[4] === '/',
                    'attrs' => $m[3],
                );
                $offset += strlen($m[0]);

                if (!$closing && in_array($name, self::$raw_tags, true) && $m[4] !== '/') {
                    $close_re = '/<\/' . preg_quote($name, '/') . '\s*>/i';
                    if (preg_match($close_re, $html, $cm, PREG_OFFSET_CAPTURE, $offset)) {
                        $inner_end = $cm[0][1];
                        if ($inner_end > $offset) {
                            $tokens[] = array('type' => 'rawtext', 'raw' => substr($html, $offset, $inner_end - $offset));
                        }
                        $tokens[] = array('type' => 'tag', 'raw' => $cm[0][0], 'name' => $name, 'closing' => true, 'self_closing' => false, 'attrs' => '');
                        $offset = $inner_end + strlen($cm[0][0]);
                    } else {
                        $tokens[] = array('type' => 'rawtext', 'raw' => substr($html, $offset));
                        $offset = $length;
                    }
                }
                continue;
            }

            // A lone "<" is text.
            $text .= '<';
            $offset++;
        }
        self::push_text($tokens, $text);

        return self::mark_code_pre($tokens);
    }

    private static function push_text(&$tokens, &$text) {
        if ($text !== '') {
            $tokens[] = array('type' => 'text', 'raw' => $text);
            $text = '';
        }
    }

    /** Content of <pre> that holds code is copied verbatim; other <pre> keeps line breaks as markers. */
    private static function mark_code_pre($tokens) {
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token['type'] !== 'tag' || $token['name'] !== 'pre' || $token['closing']) {
                continue;
            }
            $end = self::matching_close($tokens, $i);
            if ($end === null) {
                continue;
            }
            $is_code = (bool) preg_match('/\bclass\s*=\s*(["\'])[^"\']*\bwp-block-code\b/i', $token['raw']);
            for ($j = $i + 1; $j < $end && !$is_code; $j++) {
                if ($tokens[$j]['type'] === 'tag' && $tokens[$j]['name'] === 'code') {
                    $is_code = true;
                }
            }
            for ($j = $i + 1; $j < $end; $j++) {
                if ($is_code) {
                    $tokens[$j]['type'] = 'rawtext';
                } elseif ($tokens[$j]['type'] === 'text') {
                    $tokens[$j]['pre'] = true;
                }
            }
            $i = $end;
        }

        return $tokens;
    }

    private static function matching_close($tokens, $open_index) {
        $name = $tokens[$open_index]['name'];
        if (!empty($tokens[$open_index]['self_closing'])) {
            return $open_index;
        }
        $depth = 0;
        $count = count($tokens);
        for ($j = $open_index; $j < $count; $j++) {
            if ($tokens[$j]['type'] !== 'tag' || $tokens[$j]['name'] !== $name) {
                continue;
            }
            if ($tokens[$j]['closing']) {
                $depth--;
                if ($depth === 0) {
                    return $j;
                }
            } elseif (empty($tokens[$j]['self_closing'])) {
                $depth++;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------
    // Segment building
    // ------------------------------------------------------------------

    private static function emit_raw_token(&$state, $token) {
        if ($token['type'] === 'tag' && !$token['closing']) {
            $template = self::tag_template($state, $token['raw']);
            if ($template !== null) {
                $state['parts'][] = array('tag_template' => $template);
                return;
            }
        }
        $state['parts'][] = array('raw' => $token['raw']);
    }

    /**
     * Split a start tag into raw pieces and attribute segments for reader-facing attributes.
     * Returns null when the tag has no translatable attribute.
     */
    private static function tag_template(&$state, $raw) {
        $attr_re = '/(\s(' . implode('|', array_map(function ($name) { return preg_quote($name, '/'); }, self::$text_attributes)) . ')\s*=\s*)("([^"]*)"|\'([^\']*)\')/i';
        if (!preg_match_all($attr_re, $raw, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $pieces = array();
        $cursor = 0;
        $made = false;
        foreach ($matches as $match) {
            $value = isset($match[5]) && $match[5][1] >= 0 ? $match[5][0] : $match[4][0];
            $value_offset = isset($match[5]) && $match[5][1] >= 0 ? $match[5][1] : $match[4][1];
            $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (!preg_match('/\p{L}{2,}/u', $decoded)) {
                continue;
            }
            $quote = $raw[$value_offset - 1];
            $sid = self::add_segment($state, array(array('type' => 'text', 'raw' => $value)), 'attr', $quote);
            if ($sid === null) {
                continue;
            }
            $state['segments'][$sid]['attr'] = strtolower($match[2][0]);
            $pieces[] = substr($raw, $cursor, $value_offset - $cursor);
            $pieces[] = array('seg' => $sid);
            $cursor = $value_offset + strlen($value);
            $made = true;
        }
        if (!$made) {
            return null;
        }
        $pieces[] = substr($raw, $cursor);

        return $pieces;
    }

    private static function fill_template($template, $split, $translations) {
        $out = '';
        foreach ($template as $piece) {
            if (is_string($piece)) {
                $out .= $piece;
                continue;
            }
            $sid = $piece['seg'];
            $segment = $split['segments'][$sid];
            $text = array_key_exists($sid, (array) $translations) ? (string) $translations[$sid] : $segment['text'];
            $out .= self::render_segment($segment, $text, $split, $translations);
        }

        return $out;
    }

    /**
     * Turn a run of inline tokens into raw parts plus at most one segment.
     */
    private static function emit_run(&$state, $run, $html_mode) {
        if (!$run) {
            return;
        }

        if (!self::run_has_text($run, $html_mode)) {
            foreach ($run as $token) {
                self::emit_raw_token($state, $token);
            }
            return;
        }

        // Keep leading and trailing whitespace, void tags and wrapping inline tags outside the segment.
        $lead = array();
        $trail = array();
        $changed = true;
        while ($changed && $run) {
            $changed = false;
            $first = $run[0];
            $last = $run[count($run) - 1];
            if ($first['type'] === 'text' && preg_match('/^\s+/u', $first['raw'], $ws)) {
                $lead[] = array('type' => 'text', 'raw' => $ws[0]);
                $rest = substr($first['raw'], strlen($ws[0]));
                if ($rest === '') {
                    array_shift($run);
                } else {
                    $run[0]['raw'] = $rest;
                }
                $changed = true;
                continue;
            }
            if ($last['type'] === 'text' && preg_match('/\s+$/u', $last['raw'], $ws)) {
                array_unshift($trail, array('type' => 'text', 'raw' => $ws[0]));
                $rest = substr($last['raw'], 0, strlen($last['raw']) - strlen($ws[0]));
                if ($rest === '') {
                    array_pop($run);
                } else {
                    $run[count($run) - 1]['raw'] = $rest;
                }
                $changed = true;
                continue;
            }
            if ($first['type'] === 'tag' && in_array($first['name'], self::$inline_void_tags, true) && !self::tag_has_text_attribute($first)) {
                $lead[] = array_shift($run);
                $changed = true;
                continue;
            }
            if ($last['type'] === 'tag' && in_array($last['name'], self::$inline_void_tags, true) && !self::tag_has_text_attribute($last)) {
                array_unshift($trail, array_pop($run));
                $changed = true;
                continue;
            }
            if (count($run) >= 2 && $first['type'] === 'tag' && !$first['closing'] && in_array($first['name'], self::$inline_tags, true)
                && $last['type'] === 'tag' && $last['closing'] && $last['name'] === $first['name']
                && self::matching_close($run, 0) === count($run) - 1) {
                $lead[] = array_shift($run);
                array_unshift($trail, array_pop($run));
                $changed = true;
                continue;
            }
        }

        foreach ($lead as $token) {
            self::emit_raw_token($state, $token);
        }
        if ($run) {
            if (self::run_has_text($run, $html_mode)) {
                $sid = self::add_segment($state, $run, $html_mode ? 'html' : 'plain', '');
                if ($sid !== null) {
                    $state['parts'][] = array('seg' => $sid);
                }
            } else {
                foreach ($run as $token) {
                    self::emit_raw_token($state, $token);
                }
            }
        }
        foreach ($trail as $token) {
            self::emit_raw_token($state, $token);
        }
    }

    private static function tag_has_text_attribute($token) {
        return (bool) preg_match('/\s(?:' . implode('|', self::$text_attributes) . ')\s*=\s*("[^"]*\p{L}{2,}[^"]*"|\'[^\']*\p{L}{2,}[^\']*\')/iu', (string) $token['raw']);
    }

    private static function run_has_text($run, $html_mode) {
        foreach ($run as $token) {
            if ($token['type'] !== 'text') {
                continue;
            }
            $text = $html_mode ? html_entity_decode($token['raw'], ENT_QUOTES | ENT_HTML5, 'UTF-8') : $token['raw'];
            if (preg_match('/\p{L}{2,}/u', $text)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Create a segment from inline tokens. Returns the segment id.
     *
     * @param string $kind  html | plain | attr
     * @param string $quote Attribute quote character for attr segments.
     */
    private static function add_segment(&$state, $run, $kind, $quote) {
        $markers = array();
        $text = '';
        $sticky = array();
        $n = 0;
        $html_mode = $kind !== 'plain';

        // Pair inline open/close tags inside the run.
        $pairs = array();
        $stack = array();
        foreach ($run as $index => $token) {
            if ($token['type'] !== 'tag' || in_array($token['name'], self::$inline_void_tags, true) || !empty($token['self_closing'])) {
                continue;
            }
            if (!$token['closing']) {
                $stack[] = $index;
                continue;
            }
            for ($k = count($stack) - 1; $k >= 0; $k--) {
                if ($run[$stack[$k]]['name'] === $token['name']) {
                    $pairs[$stack[$k]] = $index;
                    $pairs[$index] = $stack[$k];
                    array_splice($stack, $k);
                    break;
                }
            }
        }

        $pair_marker = array();
        foreach ($run as $index => $token) {
            if ($token['type'] === 'text') {
                $text .= self::protect_text($state, $token, $html_mode, $markers, $n, $sticky);
                continue;
            }
            if ($token['type'] === 'protected') {
                $id = 'x' . (++$n);
                $markers[$id] = array('kind' => 'void', 'open' => $token['raw'], 'label' => 'protected code');
                $text .= '<' . $id . '/>';
                continue;
            }
            if ($token['type'] !== 'tag') {
                $id = 'x' . (++$n);
                $markers[$id] = array('kind' => 'void', 'open' => $token['raw'], 'label' => 'protected markup');
                $text .= '<' . $id . '/>';
                continue;
            }
            if (isset($pairs[$index]) && !$token['closing']) {
                $id = 'x' . (++$n);
                $template = self::tag_template($state, $token['raw']);
                $markers[$id] = array('kind' => 'pair', 'open' => $token['raw'], 'open_template' => $template, 'close' => $run[$pairs[$index]]['raw'], 'label' => $token['name']);
                $pair_marker[$index] = $id;
                $pair_marker[$pairs[$index]] = $id;
                $text .= '<' . $id . '>';
                continue;
            }
            if (isset($pairs[$index]) && $token['closing']) {
                $text .= '</' . $pair_marker[$index] . '>';
                continue;
            }
            $id = 'x' . (++$n);
            $template = !$token['closing'] ? self::tag_template($state, $token['raw']) : null;
            $markers[$id] = array('kind' => 'void', 'open' => $token['raw'], 'open_template' => $template, 'label' => $token['name'] === 'br' ? 'line break' : $token['name']);
            $text .= '<' . $id . '/>';
        }

        $sid = 's' . count($state['segments']);
        $state['segments'][$sid] = array(
            'text' => $text,
            'markers' => $markers,
            'mode' => $kind === 'plain' ? 'plain' : 'html',
            'kind' => $kind,
            'quote' => $quote,
            'sticky' => array_values(array_unique($sticky)),
        );

        return $sid;
    }

    /**
     * Convert a raw text token into segment text: decode entities and replace protected literals with void markers.
     */
    private static function protect_text($state, $token, $html_mode, &$markers, &$n, &$sticky) {
        $raw = $token['raw'];
        $is_pre = !empty($token['pre']);
        if ($html_mode) {
            foreach (self::$sticky_entities as $entity) {
                if (stripos($raw, $entity) !== false) {
                    $sticky[] = strtolower($entity);
                }
            }
            $decoded = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        } else {
            $decoded = $raw;
        }

        $patterns = array(
            'url' => '(?:https?:\/\/|mailto:|tel:)[^\s<>"\']+',
            'email' => '[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}',
            'placeholder' => '\{\{[^{}]+\}\}|\{[A-Za-z0-9_.:\-]+\}|%(?:\d+\$)?[bcdeEfFgGosuxX]',
            'shortcode' => '\[(?:\/?[A-Za-z][A-Za-z0-9_\-:]*)(?:\s+[^\]]*)?\]',
            'marker_like' => '<\/?x\d+\/?>',
        );
        $alternatives = array();
        foreach ($state['terms'] as $term) {
            $alternatives[] = '(?<![\p{L}\p{N}_])' . preg_quote($term, '/') . '(?![\p{L}\p{N}_])';
        }
        $alternatives = array_merge($alternatives, array_values($patterns));
        if ($is_pre || !$html_mode) {
            $alternatives[] = '\r?\n';
        }
        $re = '/' . implode('|', $alternatives) . '/u';

        $out = '';
        $cursor = 0;
        if (preg_match_all($re, $decoded, $found, PREG_OFFSET_CAPTURE)) {
            foreach ($found[0] as $hit) {
                $out .= self::escape_marker_text(substr($decoded, $cursor, $hit[1] - $cursor));
                $id = 'x' . (++$n);
                $is_newline = (bool) preg_match('/^\r?\n$/', $hit[0]);
                $literal = $html_mode ? self::encode_text($hit[0], array()) : $hit[0];
                $markers[$id] = array('kind' => 'void', 'open' => $literal, 'label' => $is_newline ? 'line break' : 'keep exactly: ' . $hit[0]);
                $out .= '<' . $id . '/>';
                $cursor = $hit[1] + strlen($hit[0]);
            }
        }
        $out .= self::escape_marker_text(substr($decoded, $cursor));

        return $out;
    }

    /** Text is shown to the model as plain text; nothing to escape except marker-like sequences, which are protected above. */
    private static function escape_marker_text($text) {
        return (string) $text;
    }

    private static function render_segment($segment, $text, $split, $translations) {
        $out = '';
        $parts = preg_split('/(<\/?x\d+\/?>)/', (string) $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $piece) {
            if ($piece === '') {
                continue;
            }
            if (preg_match('/^<(\/?)(x\d+)(\/?)>$/', $piece, $m) && isset($segment['markers'][$m[2]])) {
                $marker = $segment['markers'][$m[2]];
                if ($m[1] === '/') {
                    $out .= $marker['close'] ?? '';
                } elseif (!empty($marker['open_template'])) {
                    $out .= self::fill_template($marker['open_template'], $split, $translations);
                } else {
                    $out .= $marker['open'];
                }
                continue;
            }
            if ($segment['mode'] === 'plain') {
                $out .= $piece;
            } elseif ($segment['kind'] === 'attr') {
                $out .= self::encode_attribute($piece, $segment['quote'], $segment['sticky']);
            } else {
                $out .= self::encode_text($piece, $segment['sticky']);
            }
        }

        return $out;
    }

    private static function encode_text($text, $sticky) {
        $encoded = htmlspecialchars((string) $text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8', false);

        return self::apply_sticky($encoded, $sticky);
    }

    private static function encode_attribute($text, $quote, $sticky) {
        $encoded = htmlspecialchars((string) $text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
        $encoded = $quote === "'" ? str_replace("'", '&#039;', $encoded) : str_replace('"', '&quot;', $encoded);

        return self::apply_sticky($encoded, $sticky);
    }

    private static function apply_sticky($encoded, $sticky) {
        foreach ((array) $sticky as $entity) {
            $char = html_entity_decode($entity, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($char !== '' && $char !== $entity) {
                $encoded = str_replace($char, $entity, $encoded);
            }
        }

        return $encoded;
    }

    private static function finish($state) {
        unset($state['terms']);

        return $state;
    }

    private static function mb_len($text) {
        return function_exists('mb_strlen') ? mb_strlen((string) $text, 'UTF-8') : strlen((string) $text);
    }
}
