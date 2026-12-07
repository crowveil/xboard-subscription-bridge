<?php

namespace Plugin\ExternalNodeBridge\Services;

use GuzzleHttp\Psr7\{Uri, UriResolver};
use Illuminate\Support\Facades\Http;
use Plugin\ExternalNodeBridge\Services\Upstream\{CloudflareHelper, ResponseGuard};

final class SourceFetcher
{
    public const USER_AGENT = 'clash-verge/v2.5.10';

    /** @return array{nodes: list<array>, skipped: int, userinfo: ?array, http_status: int, via_helper: bool} */
    public static function fetch(array $source, array $config): array
    {
        $response = self::direct($source['url'], $config);
        $viaHelper = false;
        if (self::challenged($response)) {
            $response = self::throughHelper($source['url'], $config, $response['http_status']);
            $viaHelper = true;
        }
        if ($response['http_status'] < 200 || $response['http_status'] >= 300) {
            throw new BridgeException('SOURCE_HTTP_ERROR', $response['http_status']);
        }
        return Merger::parseSource($response['body'], $response['http_status']) + [
            'userinfo' => $response['userinfo'], 'http_status' => $response['http_status'], 'via_helper' => $viaHelper,
        ];
    }

    private static function challenged(array $response): bool
    {
        return ResponseGuard::cloudflareEdge($response['http_status'], $response['headers'], $response['body']);
    }

    /** The helper performs the download itself and returns the body. */
    private static function throughHelper(string $url, array $config, int $status): array
    {
        try {
            $result = CloudflareHelper::request($config, 'GET', $url);
        } catch (BridgeException $error) {
            if ($error->reason === 'SOURCE_UNREACHABLE') {
                throw new BridgeException('CF_HELPER_RETRY_FAILED', $status);
            }
            // Keep the upstream status so callers can still classify the failure.
            throw new BridgeException($error->reason, $error->httpStatus ?: $status);
        }
        if (ResponseGuard::cloudflareEdge($result['status'], $result['headers'], $result['body'])) {
            throw new BridgeException('CF_HELPER_STILL_BLOCKED', $result['status'] ?: $status);
        }
        return [
            'body' => $result['body'],
            'userinfo' => self::userinfo($result['headers']['subscription-userinfo'] ?? ''),
            'http_status' => $result['status'],
            'headers' => $result['headers'],
        ];
    }

    /** @return array{body: string, userinfo: ?array, http_status: int, headers: array} */
    private static function direct(string $url, array $config): array
    {
        $deadline = microtime(true) + $config['timeout'];
        // A source the administrator pointed at a private address may stay on that host;
        // a public source may never be redirected to loopback, private or reserved ranges.
        $initialHost = strtolower((string) parse_url($url, PHP_URL_HOST));
        $initialPrivate = !self::allPublic(self::resolve($initialHost));
        try {
            for ($redirects = 0; ; $redirects++) {
                $remaining = self::remaining($deadline);
                if (!Settings::httpUrl($url)) {
                    throw new BridgeException('SOURCE_UNREACHABLE');
                }
                $host = strtolower((string) parse_url($url, PHP_URL_HOST));
                $addresses = self::resolve($host);
                if (!$addresses) {
                    throw new BridgeException('SOURCE_UNREACHABLE');
                }
                if (!self::allPublic($addresses) && !($initialPrivate && $host === $initialHost)) {
                    throw new BridgeException('SOURCE_REDIRECT_BLOCKED');
                }
                $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
                $port = (int) (parse_url($url, PHP_URL_PORT) ?: ($scheme === 'https' ? 443 : 80));
                $pin = filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) ? [] : ['curl' => [CURLOPT_RESOLVE => [$host.':'.$port.':'.$addresses[0]]]];
                $response = Http::withOptions(['stream' => true, 'allow_redirects' => false, 'read_timeout' => $remaining] + $pin)
                    ->connectTimeout(min(3, $remaining))->timeout($remaining)
                    ->withHeaders(['User-Agent' => self::USER_AGENT, 'Accept' => '*/*'])
                    ->get($url);
                $status = $response->status();
                $stream = $response->toPsrResponse()->getBody();
                try {
                    self::remaining($deadline);
                    if (in_array($status, [301, 302, 303, 307, 308], true) && $redirects < 3) {
                        $location = trim($response->header('Location'));
                        if ($location !== '' && !preg_match('/[\x00-\x20\x7f]/', $location)) {
                            $next = (string) UriResolver::resolve(new Uri($url), new Uri($location));
                            if (Settings::httpUrl($next)) {
                                $url = $next;
                                continue;
                            }
                        }
                    }
                    $body = '';
                    while (!$stream->eof()) {
                        self::remaining($deadline);
                        $chunk = $stream->read(65536);
                        self::remaining($deadline);
                        if ($chunk === '' && !$stream->eof()) {
                            throw new BridgeException('SOURCE_UNREACHABLE');
                        }
                        $body .= $chunk;
                        if (strlen($body) > Merger::MAX_BYTES) {
                            throw new BridgeException('RESPONSE_TOO_LARGE', $status);
                        }
                    }
                    return [
                        'body' => $body,
                        'userinfo' => self::userinfo($response->header('subscription-userinfo')),
                        'http_status' => $status,
                        'headers' => [
                            'content-type' => (string) $response->header('Content-Type'),
                            'cf-mitigated' => (string) $response->header('cf-mitigated'),
                        ],
                    ];
                } finally {
                    $stream->close();
                }
            }
        } catch (BridgeException $e) {
            throw $e;
        } catch (\Throwable) {
            throw new BridgeException('SOURCE_UNREACHABLE');
        }
    }

    /** @return list<string> IPv4/IPv6 addresses for a host or IP literal. */
    private static function resolve(string $host): array
    {
        $host = trim($host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }
        $ips = gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (isset($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }
        return array_values(array_unique($ips));
    }

    private static function allPublic(array $addresses): bool
    {
        foreach ($addresses as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return false;
            }
        }
        return $addresses !== [];
    }

    private static function remaining(float $deadline): float
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            throw new BridgeException('SOURCE_UNREACHABLE');
        }
        return $remaining;
    }

    private static function userinfo(string $header): ?array
    {
        $values = array_fill_keys(['upload', 'download', 'total', 'expire'], 0);
        $found = false;
        foreach (explode(';', $header) as $part) {
            if (preg_match('/^\s*(upload|download|total|expire)\s*=\s*([0-9]+)\s*$/iD', $part, $match)) {
                $values[strtolower($match[1])] = (int) $match[2];
                $found = true;
            }
        }
        return $found ? $values : null;
    }
}
