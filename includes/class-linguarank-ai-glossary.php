<?php
/**
 * Structured, language-aware glossary storage and prompt formatting.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class LinguaRank_AI_Glossary {
    const MAX_ENTRIES = 500;

    public static function defaults() {
        return array(
            array('source' => 'ESW', 'translation' => 'ESW', 'language' => '*', 'mode' => 'preserve', 'note' => 'Official abbreviation'),
            array('source' => 'E-SW', 'translation' => 'E-SW', 'language' => '*', 'mode' => 'preserve', 'note' => 'Official abbreviation'),
            array('source' => 'Diia City', 'translation' => 'Diia City', 'language' => '*', 'mode' => 'preserve', 'note' => 'Official program name'),
            array('source' => 'FOB', 'translation' => 'FOB', 'language' => '*', 'mode' => 'preserve', 'note' => 'Preserve when used as an official abbreviation'),
        );
    }

    public static function sanitize_entries($entries) {
        $clean = array();
        foreach (array_slice((array) $entries, 0, self::MAX_ENTRIES) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $source = self::clean_cell($entry['source'] ?? '', 180);
            $translation = self::clean_cell($entry['translation'] ?? '', 240);
            $language = strtolower(str_replace('_', '-', self::clean_cell($entry['language'] ?? '*', 20)));
            $mode = sanitize_key((string) ($entry['mode'] ?? 'translate'));
            $note = self::clean_cell($entry['note'] ?? '', 300);
            if ($source === '') {
                continue;
            }
            if ($language === '' || !preg_match('/^(?:\*|[a-z]{2,3}(?:-[a-z0-9]{2,8})?)$/', $language)) {
                $language = '*';
            }
            if (!in_array($mode, array('translate', 'preserve', 'preferred'), true)) {
                $mode = 'translate';
            }
            if ($mode === 'preserve' && $translation === '') {
                $translation = $source;
            }
            if (in_array($mode, array('translate', 'preferred'), true) && $translation === '') {
                continue;
            }
            $clean[] = array(
                'source' => $source,
                'translation' => $translation,
                'language' => $language,
                'mode' => $mode,
                'note' => $note,
            );
        }

        return array_values($clean);
    }

    private static function clean_cell($value, $limit) {
        $value = trim(wp_strip_all_tags((string) $value));
        $value = preg_replace('/[\r\n\t]+/u', ' ', $value);
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $limit);
        }

        return substr($value, 0, $limit);
    }

    public static function for_language($entries, $language = '') {
        $language = strtolower(str_replace('_', '-', sanitize_text_field((string) $language)));
        $base = strtok($language, '-');

        $rules = array();
        $priorities = array();
        foreach (self::sanitize_entries($entries) as $entry) {
            $target = $entry['language'];
            if ($target !== '*' && $target !== $language && $target !== $base) {
                continue;
            }
            $priority = $target === '*' ? 0 : ($target === $language ? 2 : 1);
            $source = $entry['source'];
            if (!isset($priorities[$source]) || $priority >= $priorities[$source]) {
                $rules[$source] = $entry;
                $priorities[$source] = $priority;
            }
        }

        return array_values($rules);
    }

    public static function instruction($entries, $language = '') {
        $lines = array();
        foreach (self::for_language($entries, $language) as $entry) {
            if ($entry['mode'] === 'preserve') {
                $line = $entry['source'] . ' = preserve exactly as ' . $entry['translation'];
            } elseif ($entry['mode'] === 'preferred') {
                $line = $entry['source'] . ' -> prefer ' . $entry['translation'] . ' when context permits';
            } else {
                $line = $entry['source'] . ' -> ' . $entry['translation'];
            }
            if ($entry['note'] !== '') {
                $line .= ' (' . $entry['note'] . ')';
            }
            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    public static function fixed_terms($entries, $language = '') {
        $terms = array();
        foreach (self::for_language($entries, $language) as $entry) {
            if ($entry['mode'] === 'preserve' && $entry['source'] === $entry['translation']) {
                $terms[] = $entry['source'];
            }
        }

        return array_values(array_unique($terms));
    }

    public static function hash($entries, $language = '') {
        return hash('sha256', wp_json_encode(self::for_language($entries, $language), JSON_UNESCAPED_UNICODE));
    }

    public static function parse_csv($contents) {
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', (string) $contents);
        $lines = preg_split('/\R/u', $contents) ?: array();
        $rows = array();
        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                continue;
            }
            $row = str_getcsv($line);
            if ($index === 0 && strtolower(trim((string) ($row[0] ?? ''))) === 'source') {
                continue;
            }
            $rows[] = array(
                'source' => $row[0] ?? '',
                'translation' => $row[1] ?? '',
                'language' => $row[2] ?? '*',
                'mode' => $row[3] ?? 'translate',
                'note' => $row[4] ?? '',
            );
        }

        return self::sanitize_entries($rows);
    }

    public static function csv($entries) {
        $rows = array(array('source', 'translation', 'language', 'mode', 'note'));
        foreach (self::sanitize_entries($entries) as $entry) {
            $rows[] = array($entry['source'], $entry['translation'], $entry['language'], $entry['mode'], $entry['note']);
        }

        $lines = array();
        foreach ($rows as $row) {
            $fields = array();
            foreach ($row as $value) {
                $fields[] = '"' . str_replace('"', '""', (string) $value) . '"';
            }
            $lines[] = implode(',', $fields);
        }

        return implode("\r\n", $lines) . "\r\n";
    }
}
