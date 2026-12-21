<?php

use Illuminate\Support\Facades\Http;
use Plugin\ExternalNodeBridge\Services\Upstream\PqjcAdapter;
use Symfony\Component\Yaml\Yaml;

trait PqjcFixture
{
    // RFC 6238 附录 B 的公开 SHA-1 测试向量。
    private const TOTP_KEY = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
    private array $pqjcLogins = [];
    private bool $tamperPqjc = false;
    private array $pqjcInfo = [];
    private int $staleStatus = 401;
    private array $staleError = [];
    private ?string $pqjcLoginError = null;
    private int $pqjcPageStatus = 200;

    private function fakePqjc(int $infoStatus = 200, int $loginStatus = 200): void
    {
        $server = sodium_crypto_box_keypair();
        $mark = str_repeat('t', 20);
        $html = '<script>"Client-Mark","'.$mark.'"</script><script>loginWithKEX getSharedSecret "'.bin2hex(sodium_crypto_box_publickey($server)).'"</script>';
        Http::preventStrayRequests();
        Http::fake(function ($request) use ($server, $html, $mark, $infoStatus, $loginStatus) {
            if ($request->url() === PqjcAdapter::SITE.'/login' && $request->method() === 'GET') {
                return Http::response($html, $this->pqjcPageStatus, ['Content-Type' => 'text/html']);
            }
            if ($request->url() === 'https://1.1.1.1/sub') {
                return Http::response(Yaml::dump(['proxies' => [self::node('pqjc-node')]], 6));
            }
            if (!$request->hasHeader('Client-Mark', $mark)) {
                return Http::response([], 400);
            }
            if ($request->url() === PqjcAdapter::API.'/passport/auth/loginWithKEX' && $request->method() === 'POST') {
                $shared = sodium_crypto_scalarmult(sodium_crypto_box_secretkey($server), hex2bin($request['key']));
                $bytes = base64_decode($request['data'], true);
                $plain = openssl_decrypt(substr($bytes, 0, -16), 'aes-256-gcm', $shared, OPENSSL_RAW_DATA, hex2bin($request['iv']), substr($bytes, -16));
                $this->pqjcLogins[] = json_decode($plain, true, 32, JSON_THROW_ON_ERROR);
                if ($this->pqjcLoginError !== null) {
                    return Http::response(['message' => $this->pqjcLoginError], $loginStatus);
                }
                $iv = random_bytes(12);
                $data = openssl_encrypt('{"auth_data":"synthetic-session"}', 'aes-256-gcm', $shared, OPENSSL_RAW_DATA, $iv, $tag);
                if ($this->tamperPqjc) {
                    $tag[0] = $tag[0] ^ "\x01";
                }
                return Http::response(['data' => ['iv' => bin2hex($iv), 'data' => base64_encode($data.$tag)]], $loginStatus);
            }
            if ($request->url() === PqjcAdapter::API.'/user/info' && $request->hasHeader('Authorization', 'stale-session')) {
                return Http::response($this->staleError, $this->staleStatus);
            }
            if ($request->url() === PqjcAdapter::API.'/user/info' && $request->method() === 'GET' && $request->hasHeader('Authorization', 'synthetic-session')) {
                return Http::response(['data' => $this->pqjcInfo + [
                    'subscribe_url' => 'https://1.1.1.1/sub', 'expired_at' => null, 'u' => 10, 'd' => 24,
                    'transfer_enable' => 1000, 'plan' => ['name' => 'Synthetic'], 'reset_day' => 5,
                ]], $infoStatus);
            }
            return Http::response([], 404);
        });
    }
}
