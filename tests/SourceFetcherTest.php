<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Plugin\ExternalNodeBridge\Services\{BridgeException, Merger, Refresher, SourceFetcher};
use Symfony\Component\Yaml\Yaml;

final class SourceFetcherTest extends BridgeTestCase
{
    // An IP literal avoids real DNS lookups; Http::fake intercepts every request.
    private const URL = 'https://1.1.1.1/subscription';

    public function testDirectFetchUsesClashVergeAndParsesUserInfo(): void
    {
        $nodes = [self::node()];
        $body = Yaml::dump(['proxies' => $nodes]);
        Http::preventStrayRequests();
        Http::fake([self::URL => Http::response($body, 200, [
            'Subscription-Userinfo' => ' Upload = 12 ; download=34; total = 4096; EXPIRE=2000000000; invalid=99',
        ])]);
        $result = SourceFetcher::fetch(['url' => self::URL], $this->settings);
        $this->assertSame(['nodes' => $nodes, 'skipped' => 0, 'userinfo' => ['upload' => 12, 'download' => 34, 'total' => 4096, 'expire' => 2000000000], 'http_status' => 200, 'via_helper' => false], $result);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && $r->url() === self::URL && $r->hasHeader('User-Agent', 'clash-verge/v2.5.10'));
    }

    public function testRejectsNonMihomoOutput(): void
    {
        $this->assertDirectFailure(base64_encode('trojan://synthetic@node.example:443#HK'), 'SOURCE_NOT_MIHOMO', 200);
    }

    public function testEmptyProvidersPermitInlineNodes(): void
    {
        $body = Yaml::dump(['proxies' => [self::node()], 'proxy-providers' => []]);
        $this->assertSame(['nodes' => [self::node()], 'skipped' => 0], Merger::parseSource($body, 200));
    }

    public static function invalidSourceShapes(): array
    {
        return [
            'provider without proxies list' => [['proxy-providers' => ['upstream' => []]], 'SOURCE_NOT_MIHOMO'],
            'provider with inline nodes' => [['proxy-providers' => ['upstream' => []], 'proxies' => [self::node()]], 'PROVIDER_OUTPUT_REJECTED'],
            'empty list' => [['proxies' => []], 'NO_COMPATIBLE_NODES'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidSourceShapes')]
    public function testInvalidSourceShapePreservesReasonAndStatus(array $config, string $reason): void
    {
        $this->assertDirectFailure(Yaml::dump($config), $reason, 200);
    }

    public function testRejectsOversizeResponseWithoutContentLength(): void
    {
        $this->assertDirectFailure(str_repeat('x', Merger::MAX_BYTES + 1), 'RESPONSE_TOO_LARGE', 200);
    }

    public function testPublicSourceCannotRedirectToPrivateAddress(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::URL => Http::response('', 302, ['Location' => 'http://10.0.0.1/subscription'])]);
        try {
            SourceFetcher::fetch(['url' => self::URL], $this->settings);
            $this->fail('Expected the private redirect to be blocked');
        } catch (BridgeException $e) {
            $this->assertSame('SOURCE_REDIRECT_BLOCKED', $e->reason);
        }
        Http::assertSentCount(1);
    }

    public function testExtractKeepsValidNodesAndCountsMalformedNodesByRequiredFields(): void
    {
        $valid = self::node();
        $missingPassword = array_diff_key($valid, ['password' => true]);
        $missingUuid = array_replace($missingPassword, ['type' => 'vless']);
        $missingPrivateKey = array_replace($missingPassword, ['type' => 'wireguard']);
        $badPort = array_replace($valid, ['port' => 65536]);
        $body = Yaml::dump(['proxies' => [$valid, $missingPassword, $missingUuid, $missingPrivateKey, $badPort]]);
        $this->assertSame(['nodes' => [$valid], 'skipped' => 4], Merger::parseSource($body, 200));
    }

    public function testCloudflareChallengeIsDownloadedThroughTheHelper(): void
    {
        $body = Yaml::dump(['proxies' => [self::node()]]);
        $requests = [];
        Http::preventStrayRequests();
        Http::fake(function ($request) use (&$requests, $body) {
            $requests[] = $request;
            if ($request->url() === 'http://flaresolverr:8191/v1') {
                return Http::response(['status' => 'ok', 'solution' => [
                    'url' => self::URL,
                    'status' => 200,
                    'response' => $body,
                    'headers' => ['content-type' => 'application/yaml', 'subscription-userinfo' => 'upload=1; download=2; total=3; expire=4'],
                    'userAgent' => 'SyntheticBrowser',
                    'cookies' => [[
                        'name' => 'cf_clearance', 'value' => 'synthetic-clearance',
                        'domain' => '1.1.1.1', 'path' => '/',
                    ]],
                ]]);
            }

            return Http::response('<html>/cdn-cgi/challenge-platform</html>', 403, [
                'Content-Type' => 'text/html', 'cf-mitigated' => 'challenge',
            ]);
        });

        $result = SourceFetcher::fetch(['url' => self::URL], $this->settings);
        $this->assertSame([self::node()], $result['nodes']);
        $this->assertSame(200, $result['http_status']);
        $this->assertTrue($result['via_helper']);
        $this->assertSame(['upload' => 1, 'download' => 2, 'total' => 3, 'expire' => 4], $result['userinfo']);
        $this->assertCount(2, $requests);
        // The whole request is performed by the container.
        $this->assertSame('request.get', $requests[1]->data()['cmd']);
        $this->assertSame(self::URL, $requests[1]->data()['url']);
    }

    public function testRefreshRemembersWhetherNodesCameThroughTheHelper(): void
    {
        $body = Yaml::dump(['proxies' => [self::node()]]);
        $challenged = false;
        $direct = 0;
        Http::preventStrayRequests();
        Http::fake(function ($request) use (&$challenged, &$direct, $body) {
            if ($request->url() === 'http://flaresolverr:8191/v1') {
                $challenged = true;
                return Http::response(['status' => 'ok', 'solution' => [
                    'url' => self::URL, 'status' => 200, 'response' => $body,
                    'headers' => ['content-type' => 'application/yaml'],
                    'userAgent' => 'SyntheticBrowser',
                    'cookies' => [['name' => 'cf_clearance', 'value' => 'synthetic-clearance', 'domain' => '1.1.1.1', 'path' => '/']],
                ]]);
            }
            return $direct++ === 0
                ? Http::response($body, 200, ['Content-Type' => 'application/yaml'])
                : Http::response('<html>/cdn-cgi/challenge-platform</html>', 403, ['Content-Type' => 'text/html', 'cf-mitigated' => 'challenge']);
        });
        $source = array_replace($this->settings['sources'][0], ['url' => self::URL]);
        $refresher = Refresher::create($this->settings);
        $this->assertFalse($refresher->refresh($source, 'mihomo', true)['via_helper']);
        $this->assertTrue($refresher->refresh($source, 'mihomo', true)['via_helper']);
        $this->assertTrue($challenged);
    }

    public function testHelperReturnsRawJsonWhenChromeWrapsItInHtml(): void
    {
        $body = Yaml::dump(['proxies' => [self::node()]]);
        Http::preventStrayRequests();
        Http::fake(function ($request) use ($body) {
            if ($request->url() === 'http://flaresolverr:8191/v1') {
                return Http::response(['status' => 'ok', 'solution' => [
                    'status' => 200,
                    'response' => '<html><head></head><body><pre>'.htmlspecialchars($body, ENT_QUOTES).'</pre></body></html>',
                ]]);
            }

            return Http::response('<html>checking your browser</html>', 403, ['Content-Type' => 'text/html']);
        });

        $result = SourceFetcher::fetch(['url' => self::URL], $this->settings);
        $this->assertSame([self::node()], $result['nodes']);
    }

    public function testChallengeWithoutHelperIsReportedAsDisabled(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::URL => Http::response('<html>challenge</html>', 403, [
            'Content-Type' => 'text/html', 'cf-mitigated' => 'challenge',
        ])]);
        $config = array_replace($this->settings, ['cf_helper_enabled' => false]);
        try {
            SourceFetcher::fetch(['url' => self::URL], $config);
            $this->fail('Expected the challenge to be reported');
        } catch (BridgeException $e) {
            $this->assertSame('CF_HELPER_DISABLED', $e->reason);
            $this->assertSame(403, $e->httpStatus);
        }
        Http::assertSentCount(1);
    }

    private function assertDirectFailure(string $body, string $reason, int $status): void
    {
        Http::preventStrayRequests();
        Http::fake([self::URL => Http::response($body)]);
        try {
            SourceFetcher::fetch(['url' => self::URL], $this->settings);
            $this->fail('Expected the source response to be rejected');
        } catch (BridgeException $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertSame($status, $e->httpStatus);
        }
        Http::assertSentCount(1);
    }
}
