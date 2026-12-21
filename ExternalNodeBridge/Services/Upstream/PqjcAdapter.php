<?php

namespace Plugin\ExternalNodeBridge\Services\Upstream;

use Illuminate\Support\Facades\Http;

/** Fixed-origin PQJC account API. The one-time code never enters account storage. */
final class PqjcAdapter implements PanelAdapter
{
    public const SITE = 'https://www.xn--mes358aby2apfg.com';
    public const API = 'https://interface.pqjc.site/api/v1';
    private const LOGIN = '/passport/auth/loginWithKEX';
    private const INFO = '/user/info';

    private ?array $config = null;

    public function __construct(#[\SensitiveParameter] private string $totpSecret = '', private ?\Closure $observe = null)
    {
    }

    public function usedHelper(): bool
    {
        return false;
    }

    public function probe(): array
    {
        if (!function_exists('sodium_crypto_scalarmult') || !function_exists('sodium_crypto_box_keypair')
            || !function_exists('openssl_encrypt') || !function_exists('openssl_decrypt')
            || !in_array('aes-256-gcm', openssl_get_cipher_methods(), true)) {
            throw new Failure('UPSTREAM_PQJC_UNAVAILABLE', 0, true);
        }
        $this->config ??= $this->publicConfig();
        return ['adapter' => 'pqjc', 'family' => 'pqjc'];
    }

    /** Only read the two public parameters. Never evaluate any upstream JavaScript. */
    private function publicConfig(): array
    {
        $html = $this->request('/login');
        $keys = $marks = [];
        foreach (explode('</script>', $html) as $part) {
            $start = strrpos($part, '<script');
            if ($start === false) {
                continue;
            }
            $script = substr($part, $start);
            if (str_contains($script, 'loginWithKEX') && str_contains($script, 'getSharedSecret')) {
                preg_match_all('/"([0-9a-fA-F]{64})"/', $script, $matches);
                $keys = array_merge($keys, $matches[1]);
            }
            if (str_contains($script, 'Client-Mark')) {
                preg_match_all('/"([A-Za-z0-9]{20})"/', $script, $matches);
                $marks = array_merge($marks, $matches[1]);
            }
        }
        if (count(array_unique($keys)) !== 1 || count(array_unique($marks)) !== 1) {
            throw new Failure('UPSTREAM_PQJC_UNAVAILABLE', 200, true);
        }
        return ['key' => hex2bin($keys[0]), 'mark' => $marks[0]];
    }

    private function request(string $path, #[\SensitiveParameter] ?array $payload = null, #[\SensitiveParameter] string $auth = ''): string
    {
        $page = $path === '/login';
        $url = ($page ? self::SITE : self::API).$path;
        $headers = $page ? ['Accept' => 'text/html'] : [
            'Client-Mark' => $this->config['mark'], 'Origin' => self::SITE,
            'Referer' => self::SITE.'/', 'Accept' => 'application/json',
        ];
        if ($auth !== '') {
            $headers['Authorization'] = $auth;
        }
        if ($this->observe) {
            ($this->observe)(match ($path) {
                self::LOGIN => 'pqjc_login', self::INFO => 'pqjc_info', default => 'pqjc_page',
            });
        }
        $deadline = microtime(true) + 15;
        try {
            $client = Http::withHeaders($headers)->connectTimeout(5)->timeout(15)
                ->withOptions(['allow_redirects' => false, 'stream' => true, 'read_timeout' => 15]);
            $response = $payload === null ? $client->get($url) : $client->post($url, $payload);
            $body = ResponseBody::read($response, $deadline, $page ? 8388608 : 1048576);
        } catch (Failure $e) {
            throw $e;
        } catch (\Throwable) {
            throw new Failure('UPSTREAM_NETWORK_ERROR');
        }

        $status = $response->status();
        if (!$page || $status !== 200 || $response->header('cf-mitigated') === 'challenge') {
            try {
                ResponseGuard::check($status, [
                    'Content-Type' => $response->header('Content-Type'),
                    'cf-mitigated' => $response->header('cf-mitigated'),
                ], $body);
            } catch (Failure $e) {
                if ($e->reason === 'UPSTREAM_ACCESS_DENIED' && $path === self::INFO
                    && str_contains(strtolower($response->header('Content-Type')), 'application/json')) {
                    $error = json_decode($body, true, 16);
                    // 只识别该面板的明确未登录响应。普通 403 和安全验证不能触发重登。
                    if (($error['message'] ?? null) === '未登录或登陆已过期' && empty($error['data'])) {
                        throw new Failure('UPSTREAM_PQJC_SESSION_EXPIRED', $status, true);
                    }
                }
                if ($e->reason === 'UPSTREAM_UNAVAILABLE' && $path === self::LOGIN && $status === 500) {
                    $this->checkLoginError($body, $status);
                }
                if ($e->reason !== 'UPSTREAM_AUTH_EXPIRED') {
                    throw $e;
                }
                throw new Failure($path === self::INFO ? 'UPSTREAM_PQJC_SESSION_EXPIRED' : 'UPSTREAM_LOGIN_INVALID', $status, true);
            }
        }
        if ($status !== 200) {
            if ($path === self::LOGIN && in_array($status, [400, 422], true)) {
                $this->checkLoginError($body, $status);
            }
            throw new Failure($path === self::LOGIN ? 'UPSTREAM_LOGIN_INVALID' : 'UPSTREAM_PQJC_UNAVAILABLE', $status, true);
        }
        return $body;
    }

    /** 部分面板把业务错误也放在 HTTP 500 中。原文可能含身份信息，不记录也不转发。 */
    private function checkLoginError(#[\SensitiveParameter] string $body, int $status): void
    {
        $message = json_decode($body, true, 16)['message'] ?? null;
        if (!is_string($message) || trim($message) === '') {
            return;
        }
        $reason = match (true) {
            (bool) preg_match('/频繁|次数过多|too many requests/iu', $message) => 'UPSTREAM_RATE_LIMITED',
            (bool) preg_match('/T?OTP|2FA|两步验证|二步验证|动态码|双重验证|二次验证/iu', $message) => 'UPSTREAM_PQJC_OTP_REJECTED',
            (bool) preg_match('/验证码|人机验证|captcha/iu', $message) => 'UPSTREAM_PQJC_VERIFICATION_FAILED',
            (bool) preg_match('/密码|password|invalid credentials/iu', $message) => 'UPSTREAM_PQJC_CREDENTIALS_REJECTED',
            default => 'UPSTREAM_PQJC_LOGIN_ERROR',
        };
        throw new Failure($reason, $status, $reason !== 'UPSTREAM_RATE_LIMITED');
    }

    public function login(#[\SensitiveParameter] string $email, #[\SensitiveParameter] string $password): string
    {
        $totp = PqjcTotp::parse($this->totpSecret);
        $this->totpSecret = '';
        if ($totp === null) {
            throw new Failure('UPSTREAM_PQJC_TOTP_REQUIRED', 0, true);
        }
        $this->probe();
        try {
            $pair = sodium_crypto_box_keypair();
            $shared = sodium_crypto_scalarmult(sodium_crypto_box_secretkey($pair), $this->config['key']);
            $iv = random_bytes(12);
            $message = json_encode(compact('email', 'password'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $data = openssl_encrypt($message, 'aes-256-gcm', $shared, OPENSSL_RAW_DATA, $iv, $tag);
            if ($data === false) {
                throw new Failure('UPSTREAM_PQJC_UNAVAILABLE', 0, true);
            }
            $body = $this->request(self::LOGIN, [
                'key' => bin2hex(sodium_crypto_box_publickey($pair)), 'iv' => bin2hex($iv),
                'data' => base64_encode($data.$tag), 'captcha_type' => 'otp', 'captcha_token' => $totp->code(now()->getTimestamp()),
            ]);
            $box = json_decode($body, true, 32, JSON_THROW_ON_ERROR)['data'] ?? null;
            $encoded = $box['data'] ?? null;
            $nonce = $box['iv'] ?? null;
            $bytes = is_string($encoded) ? base64_decode($encoded, true) : false;
            if ($bytes === false || strlen($bytes) <= 16 || !is_string($nonce) || !preg_match('/^[a-fA-F0-9]{24}$/D', $nonce)) {
                throw new Failure('UPSTREAM_LOGIN_INVALID', 200, true);
            }
            $plain = openssl_decrypt(substr($bytes, 0, -16), 'aes-256-gcm', $shared, OPENSSL_RAW_DATA, hex2bin($nonce), substr($bytes, -16));
            $auth = $plain === false ? null : (json_decode($plain, true, 32, JSON_THROW_ON_ERROR)['auth_data'] ?? null);
            if (!is_string($auth) || !self::validSession($auth)) {
                throw new Failure('UPSTREAM_LOGIN_INVALID', 200, true);
            }
            return $auth;
        } catch (\SodiumException|\JsonException|\ValueError) {
            throw new Failure('UPSTREAM_PQJC_UNAVAILABLE', 0, true);
        }
    }

    private static function validSession(#[\SensitiveParameter] string $value): bool
    {
        return trim($value) !== '' && strlen($value) <= 8192 && !preg_match('/[\x00-\x1f\x7f]/', $value);
    }

    public function subscription(#[\SensitiveParameter] string $authorization, #[\SensitiveParameter] string $cookie = ''): array
    {
        if (!self::validSession($authorization)) {
            throw new Failure('UPSTREAM_PQJC_SESSION_EXPIRED', 0, true);
        }
        $this->probe();
        $body = json_decode($this->request(self::INFO, null, $authorization), true, 64);
        $data = $body['data'] ?? null;
        if (!is_array($data) || !is_string($data['subscribe_url'] ?? null)
            || !AccountStore::publicUrl($data['subscribe_url'], true) || !array_key_exists('expired_at', $data)) {
            throw new Failure('UPSTREAM_SUBSCRIPTION_INVALID', 200, true);
        }
        foreach (['u', 'd', 'transfer_enable', 'expired_at'] as $key) {
            if ($key === 'expired_at' && $data[$key] === null) {
                continue;
            }
            if (!is_numeric($data[$key] ?? null) || $data[$key] < 0) {
                throw new Failure('UPSTREAM_SUBSCRIPTION_INVALID', 200, true);
            }
        }
        $used = (int) $data['u'] + (int) $data['d'];
        $total = (int) $data['transfer_enable'];
        return [
            'family' => 'pqjc', 'response_style' => 'data_envelope', 'subscribe_url' => $data['subscribe_url'],
            'plan_name' => is_string($data['plan']['name'] ?? null) ? mb_substr(trim($data['plan']['name']), 0, 160) : null,
            'credential_fingerprint' => null, 'expired_at' => $data['expired_at'] === null ? null : (int) $data['expired_at'],
            'used_bytes' => $used, 'total_bytes' => $total, 'remaining_bytes' => max(0, $total - $used),
            'reset_day' => is_numeric($data['reset_day'] ?? null) ? (int) $data['reset_day'] : null,
            'next_reset_at' => is_numeric($data['next_reset_at'] ?? null) ? (int) $data['next_reset_at'] : null,
        ];
    }

    public function reset(#[\SensitiveParameter] string $authorization, #[\SensitiveParameter] string $cookie = ''): void
    {
        throw new Failure('UPSTREAM_PQJC_RESET_UNSUPPORTED', 0, true);
    }
}
