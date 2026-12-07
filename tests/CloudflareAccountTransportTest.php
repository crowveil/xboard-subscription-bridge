<?php

use Illuminate\Support\Facades\Http;
use Plugin\ExternalNodeBridge\Services\Upstream\{Adapters, Failure};

final class CloudflareAccountTransportTest extends BridgeTestCase
{
    private const CLEARANCE_COOKIE = ['name' => 'cf_clearance', 'value' => 'synthetic-clearance',
        'domain' => 'panel.example', 'path' => '/'];

    private static function helperSolution(string $url, mixed $response, int $status = 200, array $cookies = [self::CLEARANCE_COOKIE]): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response(['status' => 'ok', 'solution' => [
            'url' => $url,
            'status' => $status,
            'response' => is_string($response) ? $response : json_encode($response),
            'headers' => ['content-type' => 'application/json'],
            'userAgent' => 'SyntheticBrowser',
            'cookies' => $cookies,
        ]]);
    }

    private static function challenge(): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response('<html>/cdn-cgi/challenge-platform</html>', 403, [
            'Content-Type' => 'text/html', 'cf-mitigated' => 'challenge',
        ]);
    }

    public function testCredentialFreeRequestSolvesOnceThenReplaysLocally(): void
    {
        $requests = [];
        Http::fake(function ($request) use (&$requests) {
            $requests[] = $request;
            if ($request->url() === 'http://flaresolverr:8191/v1') {
                return self::helperSolution('https://panel.example/api/v1/guest/comm/config', ['data' => ['app_name' => 'Synthetic']]);
            }
            if (count($requests) === 1) {
                return self::challenge();
            }

            return Http::response(['data' => ['app_name' => 'Synthetic']], 200, ['Content-Type' => 'application/json']);
        });

        $adapter = Adapters::make([
            'adapter' => 'airport', 'api_url' => 'https://panel.example/api/v1',
        ], null, 'a');
        $this->assertSame(['adapter' => 'v2board', 'family' => 'v2board_compatible'], $adapter->probe());
        $this->assertTrue($adapter->usedHelper());
        $this->assertCount(3, $requests);
        $this->assertSame('request.get', $requests[1]->data()['cmd']);
        $this->assertSame('https://panel.example/api/v1/guest/comm/config', $requests[1]->data()['url']);
        $this->assertSame('https://panel.example/api/v1/guest/comm/config', $requests[2]->url());
        $this->assertSame('cf_clearance=synthetic-clearance', $requests[2]->header('Cookie')[0]);
        $this->assertSame('SyntheticBrowser', $requests[2]->header('User-Agent')[0]);
    }

    public function testDirectRequestsReportNoHelperUse(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://panel.example/api/v1/guest/comm/config' => Http::response(['data' => ['app_name' => 'Synthetic']], 200, ['Content-Type' => 'application/json']),
        ]);
        $adapter = Adapters::make([
            'adapter' => 'airport', 'api_url' => 'https://panel.example/api/v1',
        ], null, 'a');
        $adapter->probe();
        $this->assertFalse($adapter->usedHelper());
        Http::assertSentCount(1);
    }

    public function testLoginReplaysLocallyWithTheClearanceFromTheChallengeSolve(): void
    {
        $requests = [];
        Http::fake(function ($request) use (&$requests) {
            $requests[] = $request;
            if ($request->url() === 'http://flaresolverr:8191/v1') {
                return self::helperSolution('https://panel.example/api/v1/passport/auth/login', '', 405);
            }
            if (count($requests) === 1) {
                return self::challenge();
            }

            return Http::response(['data' => ['auth_data' => 'synthetic-session']], 200, ['Content-Type' => 'application/json']);
        });

        $adapter = Adapters::make([
            'adapter' => 'airport', 'api_url' => 'https://panel.example/api/v1',
        ], null, 'a');
        $this->assertSame('synthetic-session', $adapter->login('someone@example.test', 'synthetic-password'));
        $this->assertCount(3, $requests);
        $this->assertSame('request.get', $requests[1]->data()['cmd']);
        $this->assertSame('https://panel.example/api/v1/passport/auth/login', $requests[2]->url());
        $this->assertSame('cf_clearance=synthetic-clearance', $requests[2]->header('Cookie')[0]);
        $this->assertSame('synthetic-password', $requests[2]->data()['password']);
    }

    public function testLoginFallsBackToTheContainerFormWhenNoClearanceCookieArrives(): void
    {
        $requests = [];
        Http::fake(function ($request) use (&$requests) {
            $requests[] = $request;
            if ($request->url() === 'http://flaresolverr:8191/v1') {
                return ($request->data()['cmd'] ?? '') === 'request.post'
                    ? self::helperSolution('https://panel.example/api/v1/passport/auth/login', ['data' => ['auth_data' => 'synthetic-session']])
                    : self::helperSolution('https://panel.example/api/v1/passport/auth/login', '', 200, []);
            }

            return self::challenge();
        });

        $adapter = Adapters::make([
            'adapter' => 'airport', 'api_url' => 'https://panel.example/api/v1',
        ], null, 'a');
        $this->assertSame('synthetic-session', $adapter->login('someone@example.test', 'synthetic-password'));
        $this->assertCount(3, $requests);
        $this->assertSame('request.post', $requests[2]->data()['cmd']);
        parse_str($requests[2]->data()['postData'], $form);
        $this->assertSame('someone@example.test', $form['email']);
        $this->assertSame('synthetic-password', $form['password']);
    }

    public function testTheWholeOperationSolvesTheChallengeOnlyOnce(): void
    {
        $requests = [];
        Http::fake(function ($request) use (&$requests) {
            $requests[] = $request;
            $url = $request->url();
            if ($url === 'http://flaresolverr:8191/v1') {
                return self::helperSolution('https://panel.example/api/v1/guest/comm/config', '');
            }
            $clearance = ($request->header('Cookie')[0] ?? '') !== '';
            if ($url === 'https://panel.example/api/v1/guest/comm/config') {
                return $clearance
                    ? Http::response(['data' => ['app_name' => 'Synthetic']], 200, ['Content-Type' => 'application/json'])
                    : self::challenge();
            }
            if ($url === 'https://panel.example/api/v1/passport/auth/login') {
                return $clearance
                    ? Http::response(['data' => ['auth_data' => 'synthetic-session']], 200, ['Content-Type' => 'application/json'])
                    : self::challenge();
            }
            if ($url === 'https://panel.example/api/v1/user/getSubscribe') {
                return $clearance
                    ? Http::response(['data' => ['expired_at' => null, 'transfer_enable' => 1, 'u' => 0, 'd' => 0,
                        'subscribe_url' => 'https://panel.example/sub/synthetic', 'uuid' => 'synthetic-uuid']], 200, ['Content-Type' => 'application/json'])
                    : self::challenge();
            }

            return self::challenge();
        });

        $adapter = Adapters::make([
            'adapter' => 'airport', 'api_url' => 'https://panel.example/api/v1',
        ], null, 'a');
        $adapter->probe();
        $this->assertSame('synthetic-session', $adapter->login('someone@example.test', 'synthetic-password'));
        $adapter->subscription('synthetic-session');
        $helperCalls = array_filter($requests, fn ($request) => $request->url() === 'http://flaresolverr:8191/v1');
        $this->assertCount(1, $helperCalls);
        $this->assertCount(5, $requests);
        $replay = end($requests);
        $this->assertSame('synthetic-session', $replay->header('Authorization')[0]);
        $this->assertSame('cf_clearance=synthetic-clearance', $replay->header('Cookie')[0]);
    }

    public function testAuthenticatedEndpointFallsBackOnlyWhenThePanelDemandsTheSession(): void
    {
        $requests = [];
        Http::fake(function ($request) use (&$requests) {
            $requests[] = $request;
            if ($request->url() === 'http://flaresolverr:8191/v1') {
                // The container has no Authorization header, so the panel answers 401.
                return Http::response(['status' => 'ok', 'solution' => [
                    'status' => 401,
                    'response' => json_encode(['message' => 'Unauthenticated.']),
                    'userAgent' => 'SyntheticBrowser',
                    'cookies' => [[
                        'name' => 'cf_clearance', 'value' => 'synthetic-clearance',
                        'domain' => 'panel.example', 'path' => '/',
                    ]],
                ]]);
            }
            if (count($requests) === 1) {
                return Http::response('<html>/cdn-cgi/challenge-platform</html>', 403, [
                    'Content-Type' => 'text/html', 'cf-mitigated' => 'challenge',
                ]);
            }

            return Http::response(['data' => ['expired_at' => null, 'transfer_enable' => 1, 'u' => 0, 'd' => 0,
                'subscribe_url' => 'https://panel.example/sub/synthetic', 'uuid' => 'synthetic-uuid']], 200, [
                'Content-Type' => 'application/json',
            ]);
        });

        $adapter = Adapters::make([
            'adapter' => 'airport', 'api_url' => 'https://panel.example/api/v1',
        ], null, 'a');
        $adapter->subscription('synthetic-session');
        // Direct attempt, container attempt, then one local replay with the token.
        $replay = end($requests);
        $this->assertSame('https://panel.example/api/v1/user/getSubscribe', $replay->url());
        $this->assertSame('synthetic-session', $replay->header('Authorization')[0]);
        $this->assertStringContainsString('cf_clearance=synthetic-clearance', $replay->header('Cookie')[0]);
        foreach ($requests as $request) {
            if ($request->url() === 'http://flaresolverr:8191/v1') {
                $this->assertStringNotContainsString('synthetic-session', $request->body());
            }
        }
    }

    public function testResetWithAmbiguousChallengeDoesNotRepeatTheRequest(): void
    {
        Http::fake(fn () => Http::response('<html>/cdn-cgi/challenge-platform</html>', 403, [
            'Content-Type' => 'text/html',
        ]));

        $adapter = Adapters::make([
            'adapter' => 'airport', 'api_url' => 'https://panel.example/api/v1',
        ], null, 'a');
        try {
            $adapter->reset('synthetic-session');
            $this->fail('Ambiguous reset response must not be repeated');
        } catch (Failure $error) {
            $this->assertSame('CF_HELPER_RESET_NOT_RETRIED', $error->reason);
        }
        Http::assertSentCount(1);
    }
}
