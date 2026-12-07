<?php

namespace Plugin\ExternalNodeBridge\Services\Upstream;

use Illuminate\Support\Facades\Http;
use Plugin\ExternalNodeBridge\Services\{BridgeException, Settings};

/**
 * Sends upstream requests through a FlareSolverr-compatible container.
 *
 * The container owns the browser and the challenge, so the request itself is
 * performed there and only the response comes back.
 */
final class CloudflareHelper
{
    private const MAX_COOKIES = 32;
    private const MAX_COOKIE_HEADER = 8192;
    /** Cloudflare challenges routinely need 10-30s; the panel request timeout is unrelated. */
    private const SOLVE_TIMEOUT_MS = 60000;
    /** Container-side response cap, independent of the caller's own limits. */
    private const MAX_BODY = 8388608;

    /**
     * Perform the request through the container.
     *
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    public static function request(array $config, string $method, string $url, ?array $form = null): array
    {
        $base = self::base($config);
        $solution = self::solve($base, $method, $url, $form);
        $status = (int) ($solution['status'] ?? 0);
        $body = (string) ($solution['response'] ?? '');
        if (strlen($body) > self::MAX_BODY) {
            throw new BridgeException('CF_HELPER_RESPONSE_INVALID');
        }
        // Chrome wraps rendered JSON in an HTML shell; unwrap so callers see the payload.
        return ['status' => $status, 'body' => self::unwrap($body), 'headers' => self::headers($solution['headers'] ?? null)];
    }

    /** @return array{user_agent: ?string, cookie: string} */
    public static function clearance(array $config, string $url): array
    {
        $base = self::base($config);
        $solution = self::solve($base, 'GET', $url, null);
        $cookies = self::cookies($solution['cookies'] ?? null, $url);
        if (!isset($cookies['cf_clearance']) || $cookies['cf_clearance'] === '') {
            throw new BridgeException('CF_HELPER_NO_CLEARANCE');
        }
        $parts = [];
        foreach ($cookies as $name => $value) {
            $parts[] = $name.'='.$value;
        }
        $cookie = implode('; ', $parts);
        if (strlen($cookie) > self::MAX_COOKIE_HEADER) {
            throw new BridgeException('CF_HELPER_RESPONSE_INVALID');
        }
        $agent = $solution['userAgent'] ?? null;
        return [
            'user_agent' => is_string($agent) && $agent !== '' && strlen($agent) <= 512 && !preg_match('/[\r\n\x00]/', $agent) ? $agent : null,
            'cookie' => $cookie,
        ];
    }

    private static function base(array $config): string
    {
        if (empty($config['cf_helper_enabled'])) {
            throw new BridgeException('CF_HELPER_DISABLED');
        }
        $base = rtrim((string) ($config['cf_helper_url'] ?? ''), '/');
        if ($base === '' || !Settings::httpUrl($base)) {
            throw new BridgeException('CF_HELPER_URL_INVALID');
        }
        return $base;
    }

    /** Reachability check used by the settings page. Never throws for a bad protocol. */
    public static function probe(string $url): array
    {
        $base = rtrim(trim($url), '/');
        if ($base === '' || !Settings::httpUrl($base)
            || parse_url($base, PHP_URL_QUERY)
            || !in_array(parse_url($base, PHP_URL_PATH) ?: '', ['', '/'], true)) {
            throw new BridgeException('CF_HELPER_URL_INVALID');
        }
        try {
            $response = Http::acceptJson()->asJson()->connectTimeout(3)->timeout(10)
                ->withOptions(['allow_redirects' => false])
                ->post($base.'/v1', ['cmd' => 'sessions.list']);
        } catch (\Throwable) {
            throw new BridgeException('CF_HELPER_UNAVAILABLE');
        }
        try {
            $data = $response->json();
        } catch (\Throwable) {
            $data = null;
        }
        return ['reachable' => true, 'compatible' => is_array($data) && ($data['status'] ?? null) === 'ok'];
    }

    /** @return array<string, mixed> */
    private static function solve(string $base, string $method, string $url, ?array $form): array
    {
        // Retry once: the container occasionally times out on a warm browser.
        $last = null;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                return self::solveOnce($base, $method, $url, $form);
            } catch (BridgeException $error) {
                $last = $error;
                if (!in_array($error->reason, ['CF_HELPER_FAILED', 'CF_HELPER_UNAVAILABLE'], true)) {
                    throw $error;
                }
                usleep(500000);
            }
        }
        throw $last;
    }

    /** @return array<string, mixed> */
    private static function solveOnce(string $base, string $method, string $url, ?array $form): array
    {
        $payload = ['url' => $url, 'maxTimeout' => self::SOLVE_TIMEOUT_MS];
        if ($method === 'POST') {
            // FlareSolverr submits a form, which V2Board-compatible panels accept.
            $payload['cmd'] = 'request.post';
            $payload['postData'] = http_build_query($form ?? []);
        } else {
            $payload['cmd'] = 'request.get';
        }
        try {
            $response = Http::acceptJson()->asJson()->connectTimeout(3)
                ->timeout((int) (self::SOLVE_TIMEOUT_MS / 1000) + 20)
                ->withOptions(['allow_redirects' => false])
                ->post($base.'/v1', $payload);
        } catch (\Throwable) {
            throw new BridgeException('CF_HELPER_UNAVAILABLE');
        }
        if (!$response->successful()) {
            throw new BridgeException('CF_HELPER_FAILED', $response->status());
        }
        try {
            $data = $response->json();
        } catch (\Throwable) {
            $data = null;
        }
        if (!is_array($data) || !is_array($data['solution'] ?? null)) {
            throw new BridgeException('CF_HELPER_RESPONSE_INVALID');
        }
        if (($data['status'] ?? null) !== 'ok') {
            throw new BridgeException('CF_HELPER_FAILED');
        }
        return $data['solution'];
    }

    /** Chrome renders plain-text payloads (JSON, YAML) in an HTML shell; return the document text. */
    private static function unwrap(string $body): string
    {
        $trimmed = ltrim($body);
        if ($trimmed === '' || $trimmed[0] !== '<') {
            return $body;
        }
        if (preg_match('/<pre[^>]*>(.*?)<\/pre>/is', $body, $match)) {
            $text = ltrim(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($text !== '') {
                return $text;
            }
        }
        return $body;
    }

    /** @return array<string, string> */
    private static function headers(mixed $raw): array
    {
        $headers = [];
        if (is_array($raw)) {
            foreach ($raw as $key => $value) {
                // FlareSolverr returns either a map or a list of {name, value}.
                if (is_string($key) && (is_string($value) || is_numeric($value))) {
                    $headers[strtolower($key)] = (string) $value;
                } elseif (is_array($value) && isset($value['name'], $value['value']) && is_string($value['name'])) {
                    $headers[strtolower($value['name'])] = (string) $value['value'];
                }
            }
        }
        return $headers;
    }

    /** @return array<string, string> */
    private static function cookies(mixed $list, string $url): array
    {
        if (!is_array($list) || !array_is_list($list)) {
            throw new BridgeException('CF_HELPER_RESPONSE_INVALID');
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $cookies = [];
        foreach (array_slice($list, 0, self::MAX_COOKIES) as $cookie) {
            if (!is_array($cookie)) {
                continue;
            }
            $name = $cookie['name'] ?? null;
            $value = $cookie['value'] ?? null;
            if (!is_string($name) || !is_string($value) || $name === ''
                || !preg_match('/^[A-Za-z0-9_\-]+$/D', $name)
                || preg_match('/[;\r\n\x00]/', $value) || strlen($value) > 4096) {
                continue;
            }
            $domain = strtolower(ltrim((string) ($cookie['domain'] ?? ''), '.'));
            if ($domain !== '' && $host !== '' && $domain !== $host && !str_ends_with($host, '.'.$domain)) {
                continue;
            }
            $cookies[$name] = $value;
        }
        return $cookies;
    }
}
