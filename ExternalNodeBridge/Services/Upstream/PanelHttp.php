<?php

namespace Plugin\ExternalNodeBridge\Services\Upstream;

use Illuminate\Support\Facades\Http;
use Plugin\ExternalNodeBridge\Services\{BridgeException, Settings};

/**
 * Account transport that solves a Cloudflare challenge at most once per
 * operation: the clearance outlives the request that triggered it so probe,
 * login and subscription each replay locally instead of asking the container
 * to repeat the whole browser round trip.
 */
final class PanelHttp
{
    /** @var array{user_agent: ?string, cookie: string}|null */
    private ?array $clearance = null;
    private bool $helperUsed = false;

    public function __construct(private string $baseUrl, private int $timeout = 10, private ?\Closure $observe = null, private string $sourceId = '')
    {
    }

    public function usedHelper(): bool
    {
        return $this->helperUsed;
    }

    public function json(string $method, string $path, array $body = [], string $authorization = '', string $cookie = ''): array
    {
        $config = Settings::load();
        if ($this->observe) {
            ($this->observe)($path);
        }
        try {
            return $this->attempt($method, $path, $body, $authorization, $cookie, $this->clearance);
        } catch (Failure $error) {
            if (!in_array($error->reason, ['UPSTREAM_SECURITY_CHALLENGE', 'UPSTREAM_SECURITY_BLOCKED'], true)) {
                throw $error;
            }
            // A reset may already have taken effect upstream; never send it twice.
            if ($path === '/user/resetSecurity') {
                throw new Failure('CF_HELPER_RESET_NOT_RETRIED', $error->httpStatus, true);
            }
            // One container solve yields a clearance cookie and the matching UA;
            // every later request in this operation replays locally with them.
            try {
                $this->clearance = CloudflareHelper::clearance($config, $this->baseUrl.$path);
                $this->helperUsed = true;
            } catch (BridgeException $helper) {
                $this->clearance = null;
                if ($authorization === '' && $cookie === '') {
                    // Without a clearance the container can still carry the request.
                    return $this->decode($this->throughHelper($config, $method, $path, $body, $error), $path);
                }
                throw new Failure($helper->reason, $error->httpStatus, true);
            }
            try {
                return $this->attempt($method, $path, $body, $authorization, $cookie, $this->clearance);
            } catch (Failure $retry) {
                $this->clearance = null;
                if (in_array($retry->reason, ['UPSTREAM_SECURITY_CHALLENGE', 'UPSTREAM_SECURITY_BLOCKED'], true)) {
                    if ($authorization === '' && $cookie === '') {
                        return $this->decode($this->throughHelper($config, $method, $path, $body, $error), $path);
                    }
                    throw new Failure('CF_HELPER_STILL_BLOCKED', $retry->httpStatus ?: $error->httpStatus, true);
                }
                if ($retry->reason === 'UPSTREAM_NETWORK_ERROR') {
                    throw new Failure('CF_HELPER_RETRY_FAILED');
                }
                throw $retry;
            }
        }
    }

    /** The helper performs the request itself and returns the panel's response. */
    private function throughHelper(array $config, string $method, string $path, array $body, Failure $original): array
    {
        try {
            $result = CloudflareHelper::request($config, $method, $this->baseUrl.$path, $method === 'POST' ? $body : null);
        } catch (BridgeException $helper) {
            throw new Failure($helper->reason, $original->httpStatus, true);
        }
        if (ResponseGuard::cloudflareEdge($result['status'], $result['headers'], $result['body'])) {
            throw new Failure('CF_HELPER_STILL_BLOCKED', $result['status'] ?: $original->httpStatus, true);
        }
        $this->helperUsed = true;
        return $result;
    }

    private function decode(array $result, string $path): array
    {
        $status = (int) $result['status'];
        if ($status < 200 || $status >= 300) {
            throw new Failure($path === '/passport/auth/login' ? 'UPSTREAM_LOGIN_INVALID' : 'UPSTREAM_UNRECOGNIZED', $status);
        }
        $data = json_decode($result['body'], true);
        if (!is_array($data)) {
            throw new Failure('UPSTREAM_UNRECOGNIZED', $status);
        }
        return $data;
    }

    private function attempt(string $method, string $path, array $body, string $authorization, string $cookie, ?array $clearance): array
    {
        $deadline = microtime(true) + $this->timeout;
        $headers = [];
        if ($clearance !== null && $clearance['cookie'] !== '') {
            $headers['Cookie'] = $cookie !== '' ? $cookie.'; '.$clearance['cookie'] : $clearance['cookie'];
        } elseif ($cookie !== '') {
            $headers['Cookie'] = $cookie;
        }
        if ($clearance !== null && $clearance['user_agent'] !== null) {
            $headers['User-Agent'] = $clearance['user_agent'];
        }
        if ($authorization !== '') {
            $headers['Authorization'] = $authorization;
        }
        try {
            $client = Http::acceptJson()->connectTimeout(3)->timeout($this->timeout)
                ->withOptions(['allow_redirects' => false, 'stream' => true, 'read_timeout' => $this->timeout]);
            if ($headers) {
                $client = $client->withHeaders($headers);
            }
            $url = $this->baseUrl.$path;
            $response = $method === 'POST' ? $client->post($url, $body) : $client->get($url);
            $content = ResponseBody::read($response, $deadline);
        } catch (Failure $e) {
            throw $e;
        } catch (\Throwable) {
            throw new Failure('UPSTREAM_NETWORK_ERROR');
        }
        ResponseGuard::check($response->status(), ['Content-Type' => $response->header('Content-Type'), 'cf-mitigated' => $response->header('cf-mitigated')], $content);
        if (!$response->successful()) {
            throw new Failure($path === '/passport/auth/login' ? 'UPSTREAM_LOGIN_INVALID' : 'UPSTREAM_UNRECOGNIZED', $response->status());
        }
        $data = json_decode($content, true);
        if (!is_array($data)) {
            throw new Failure('UPSTREAM_UNRECOGNIZED');
        }
        return $data;
    }
}
