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

    /**
     * Host without IPv6 brackets or trailing dot, lowercase. Used for both validation and sending.
     */
    public static function normalize_host($host) {
        return strtolower(trim(trim((string) $host), "[]. \t\n\r\0\x0B"));
    }

    public static function is_loopback_host($host) {
        $host = self::normalize_host($host);
        if ($host === 'localhost' || $host === '::1' || $host === '0:0:0:0:0:0:0:1') {
            return true;
        }

        return (bool) filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && strpos($host, '127.') === 0;
    }

    /**
     * Owner-trusted endpoint from wp-config.php (LINGUARANK_AI_TRUSTED_ENDPOINT). Only an exact
     * scheme + host + port match is trusted; the web form cannot widen it.
     */
    public static function trusted_endpoint_parts() {
        if (!defined('LINGUARANK_AI_TRUSTED_ENDPOINT')) {
            return array();
        }
        $parts = wp_parse_url((string) constant('LINGUARANK_AI_TRUSTED_ENDPOINT'));
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return array();
        }
        $scheme = strtolower((string) $parts['scheme']);
        if (!in_array($scheme, array('http', 'https'), true)) {
            return array();
        }

        return array(
            'scheme' => $scheme,
            'host' => self::normalize_host($parts['host']),
            'port' => isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80),
        );
    }

    public static function is_trusted_endpoint($url) {
        $trusted = self::trusted_endpoint_parts();
        $parts = wp_parse_url((string) $url);
        if (!$trusted || !is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        $scheme = strtolower((string) $parts['scheme']);
        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);

        return $scheme === $trusted['scheme'] && self::normalize_host($parts['host']) === $trusted['host'] && $port === $trusted['port'];
    }

    /**
     * Classify an API endpoint. Returns array(code, mode) where code is '' when the URL is acceptable.
     *
     * Modes: local (loopback, any port), trusted (wp-config constant), public (HTTPS through the
     * WordPress HTTP API safety rules). With $check_dns the public rules are checked now, exactly as
     * WordPress will check them when sending; without it only rules that need no network are checked,
     * so a temporary DNS problem never changes a saved address.
     *
     * Codes: empty, syntax, scheme, credentials, private_network, ipv6_literal, port, dns, host_not_allowed.
     */
    public static function endpoint_check($url, $provider, $strict_hosts, $check_dns) {
        $url = trim((string) $url);
        if ($url === '') {
            return array('empty', '');
        }
        $parts = wp_parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host']) || preg_match('/\s/', $url)) {
            return array('syntax', '');
        }
        $scheme = strtolower((string) $parts['scheme']);
        if (!in_array($scheme, array('http', 'https'), true)) {
            return array('scheme', '');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return array('credentials', '');
        }
        $host = self::normalize_host($parts['host']);
        $provider = sanitize_key((string) $provider);

        if ($provider === 'custom') {
            if (self::is_loopback_host($host)) {
                return array('', 'local');
            }
            if (self::is_trusted_endpoint($url)) {
                return array('', 'trusted');
            }
        }

        if ($scheme !== 'https') {
            return array('scheme', 'public');
        }
        if ($provider !== 'custom' && (string) $strict_hosts === '1' && !self::is_provider_host_allowed($host, apply_filters('linguarank_ai_allowed_provider_hosts', self::provider_hosts($provider), $provider))) {
            return array('host_not_allowed', 'public');
        }
        if (strpos($host, ':') !== false) {
            return array('ipv6_literal', 'public');
        }
        if ($host === 'localhost' || substr($host, -6) === '.local' || (filter_var($host, FILTER_VALIDATE_IP) && self::is_private_api_host($host))) {
            return array('private_network', 'public');
        }
        if ($check_dns && function_exists('wp_http_validate_url') && !wp_http_validate_url($url)) {
            // Same rules WordPress applies when sending (DNS, private ranges, safe ports, site filters).
            // Name the most likely reason without re-implementing those filters here.
            if (isset($parts['port']) && !in_array((int) $parts['port'], array(80, 443, 8080), true)) {
                return array('port', 'public');
            }
            if (!filter_var($host, FILTER_VALIDATE_IP) && gethostbyname($host) === $host) {
                return array('dns', 'public');
            }

            return array('private_network', 'public');
        }

        return array('', 'public');
    }

    /**
     * Remove user:password from a URL before showing or storing it.
     */
    public static function strip_url_credentials($url) {
        return (string) preg_replace('#^([a-z][a-z0-9+.-]*://)[^/@\s]*@#i', '$1', trim((string) $url));
    }

    /**
     * Mask secrets in diagnostic text: configured keys, bearer tokens, sk-... style keys, URL credentials.
     */
    public static function redact($text, $secrets = array()) {
        $text = (string) $text;
        foreach ((array) $secrets as $secret) {
            $secret = trim((string) $secret);
            if (strlen($secret) >= 6) {
                $text = str_replace($secret, '[redacted]', $text);
            }
        }
        $text = preg_replace('/\b(Bearer\s+)[A-Za-z0-9._\-]{6,}/i', '$1[redacted]', $text);
        $text = preg_replace('/\b(sk|rk|pk|or|ds)-[A-Za-z0-9_\-]{8,}/', '$1-[redacted]', (string) $text);
        $text = preg_replace('#([a-z][a-z0-9+.-]*://)[^/@\s]+@#i', '$1[redacted]@', (string) $text);

        return (string) $text;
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
