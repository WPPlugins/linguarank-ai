<?php
/**
 * Security helpers: API key protection, endpoint host checks, and HTTP header
 * normalization.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class LinguaRank_AI_Security {
    public static function api_key_cipher_key() {
        $keys = self::api_key_cipher_keys();

        return (string) reset($keys);
    }

    private static function api_key_cipher_keys() {
        $materials = array();

        if (defined('AUTH_KEY') && defined('AUTH_SALT')) {
            $materials[] = (string) AUTH_KEY . (string) AUTH_SALT;
        }

        if (function_exists('wp_salt')) {
            $materials[] = wp_salt('auth');
        }

        if (defined('AUTH_KEY')) {
            $materials[] = AUTH_KEY;
        }

        if (defined('ABSPATH')) {
            $materials[] = ABSPATH;
        }

        $keys = array();
        foreach (array_unique(array_filter(array_map('strval', $materials))) as $material) {
            $keys[] = hash('sha256', $material, true);
        }

        return $keys ?: array(hash('sha256', __DIR__, true));
    }

    public static function protect_api_key($value) {
        $value = trim((string) $value);
        if ($value === '' || strpos($value, 'enc:v1:') === 0 || !function_exists('openssl_encrypt')) {
            return $value;
        }

        $iv = function_exists('random_bytes') ? random_bytes(16) : substr(hash('sha256', wp_rand() . microtime(true), true), 0, 16);
        $cipher = openssl_encrypt($value, 'AES-256-CBC', self::api_key_cipher_key(), OPENSSL_RAW_DATA, $iv);

        return $cipher === false ? $value : 'enc:v1:' . base64_encode($iv . $cipher);
    }

    public static function unprotect_api_key($value) {
        $value = trim((string) $value);
        if (strpos($value, 'enc:v1:') !== 0 || !function_exists('openssl_decrypt')) {
            return $value;
        }

        $raw = base64_decode(substr($value, 7), true);
        if (!is_string($raw) || strlen($raw) <= 16) {
            return '';
        }

        $iv = substr($raw, 0, 16);
        $cipher = substr($raw, 16);
        foreach (self::api_key_cipher_keys() as $key) {
            $plain = openssl_decrypt($cipher, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
            if (is_string($plain) && $plain !== '') {
                return $plain;
            }
        }

        return '';
    }

    public static function provider_hosts($provider = '') {
        $allowed = array(
            'openai' => array('api.openai.com'),
            'gemini' => array('generativelanguage.googleapis.com'),
            'deepseek' => array('api.deepseek.com'),
            'openrouter' => array('openrouter.ai'),
        );

        $provider = sanitize_key($provider);
        if ($provider && isset($allowed[$provider])) {
            return $allowed[$provider];
        }

        return array_merge($allowed['openai'], $allowed['gemini'], $allowed['deepseek'], $allowed['openrouter']);
    }

    public static function is_provider_host_allowed($host, $allowed_hosts) {
        $host = strtolower(trim((string) $host, '.'));
        $allowed_hosts = array_map('strtolower', (array) $allowed_hosts);

        return in_array($host, $allowed_hosts, true);
    }

    public static function is_private_api_host($host) {
        $host = strtolower(trim((string) $host, "[] \t\n\r\0\x0B."));
        if ($host === '' || $host === 'localhost' || substr($host, -6) === '.local') {
            return true;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        }

        return false;
    }

    public static function clean_http_headers($headers) {
        $clean = array();
        foreach ((array) $headers as $name => $value) {
            $name = trim((string) $name);
            if ($name === '' || !preg_match('/^[A-Za-z0-9\-]+$/', $name)) {
                continue;
            }

            $clean[$name] = str_replace(array("\r", "\n"), '', (string) $value);
        }

        return $clean;
    }
}
