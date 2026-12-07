<?php

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Plugin\ExternalNodeBridge\Services\{Diagnostics, NodeCache, PrivateStore, Settings};
use Plugin\ExternalNodeBridge\Services\Upstream\{AccountManager, AccountStore, Notifier};

final class UpstreamRecoveryTest extends BridgeTestCase
{
    public function testSchedulerPreservesPendingRefreshOnPausedAccounts(): void
    {
        $this->account();
        $state = AccountStore::read('a');
        $state['refresh_pending'] = ['mihomo'];
        $state['paused'] = true;
        $state['error'] = 'UPSTREAM_SECURITY_CHALLENGE';
        AccountStore::write('a', $state);
        Http::fake();
        AccountManager::due();
        $current = AccountStore::read('a');
        $this->assertSame(['mihomo'], $current['refresh_pending']);
        $this->assertTrue($current['paused']);
        $this->assertSame($state['error'], $current['error']);
        Http::assertNothingSent();
    }

    private function account(string $adapter = 'auto'): void
    {
        AccountStore::save('a', ['adapter' => $adapter, 'enabled' => true, 'panel_url' => 'https://panel.example', 'auth_mode' => 'token', 'authorization' => 'synthetic-auth'], null);
    }

    private function scheduleAccount(int $start): void
    {
        $this->account('airport');
        $state = AccountStore::read('a');
        $state['rotation_policy_started_at'] = $start;
        $state['expiry_cursor'] = $start;
        $state['next_check_at'] = time() + 3600;
        AccountStore::write('a', $state);

        $sourceUrl = $this->settings['sources'][0]['url'];
        $resets = 0;
        Http::fake(function ($request) use (&$resets, $sourceUrl) {
            if (str_contains($request->url(), '/resetSecurity')) {
                $resets++;
                return Http::response(['data' => true]);
            }
            $url = $resets ? 'https://upstream.example/rotated/'.$resets : $sourceUrl;
            return Http::response($this->subscriptionData($url, 'credential-'.$resets));
        });
    }

    private function assertResetCount(int $expected): void
    {
        $requests = Http::recorded(fn ($request) => str_contains($request->url(), '/resetSecurity'));
        $this->assertCount($expected, $requests);
    }

    public function testAuthorizedUserExpiryRotatesOnceAndSkipsOtherGroups(): void
    {
        $now = time();
        $this->scheduleAccount($now - 86400);
        $state = AccountStore::read('a');
        $state['config']['rotation_interval_days'] = 365;
        AccountStore::write('a', $state);
        User::where('id', 2)->update(['expired_at' => $now - 10]);
        User::where('id', 1)->update(['expired_at' => $now - 86401]);
        AccountManager::due();
        Http::assertNothingSent();

        User::where('id', 1)->update(['expired_at' => $now - 10]);
        $this->cache('a', 'mihomo', [self::node()]);
        AccountManager::due();
        $this->assertResetCount(1);
        $state = AccountStore::read('a');
        $this->assertSame('complete', $state['rotation']['phase']);
        $this->assertSame('https://upstream.example/rotated/1', Settings::load()['sources'][0]['url']);
        $this->assertSame([], (new NodeCache($this->settings, new Diagnostics($this->settings)))->read($this->settings['sources'][0], 'mihomo'));
        // Put the rotation outside cooldown; the same expiry still cannot trigger it again.
        $state['rotation_at'] = $now - 7200;
        AccountStore::write('a', $state);
        AccountManager::due();
        $this->assertResetCount(1);
    }

    public function testIntervalStartsWithAccountAndRestartsAfterAnySuccessfulRotation(): void
    {
        $now = time();
        $day = 86400;
        $this->scheduleAccount($now - 29 * $day);
        AccountManager::due();
        Http::assertNothingSent();
        $state = AccountStore::read('a');
        $state['rotation_policy_started_at'] = $now - 30 * $day;
        AccountStore::write('a', $state);
        AccountManager::due();
        $this->assertResetCount(1);

        $state = AccountStore::read('a');
        $state['rotation_policy_started_at'] = $now - 60 * $day;
        $state['rotation_at'] = $now - 29 * $day;
        $state['expiry_cursor'] = $state['rotation_at'];
        AccountStore::write('a', $state);
        AccountManager::due();
        $this->assertResetCount(1);

        // Both triggers are due at once; each scheduler tick must see the persisted result.
        $state['rotation_at'] = $now - 30 * $day;
        $state['expiry_cursor'] = $state['rotation_at'];
        AccountStore::write('a', $state);
        User::where('id', 1)->update(['expired_at' => $now - 300]);
        AccountManager::due();
        AccountManager::due();
        $this->assertResetCount(2);
        $this->assertSame('https://upstream.example/rotated/2', Settings::load()['sources'][0]['url']);
    }

    public function testNewExpiryDuringCooldownIsHandledWhenCooldownEnds(): void
    {
        $now = time();
        $this->scheduleAccount($now - 2 * 86400);
        $state = AccountStore::read('a');
        $state['rotation_at'] = $state['expiry_cursor'] = $now - 600;
        AccountStore::write('a', $state);
        User::where('id', 1)->update(['expired_at' => $now - 60]);
        AccountManager::due();
        Http::assertNothingSent();
        $state = AccountStore::read('a');
        $state['rotation_at'] = $now - 3600;
        AccountStore::write('a', $state);
        AccountManager::due();
        $this->assertResetCount(1);
    }

    public function testIntervalEditsUseTheExistingClockOnTheNextSchedulerTick(): void
    {
        $now = time();
        $start = $now - 100 * 86400;
        $lastRotation = $now - 40 * 86400;
        $this->scheduleAccount($start);
        $state = AccountStore::read('a');
        $state['rotation_at'] = $state['expiry_cursor'] = $lastRotation;
        AccountStore::write('a', $state);

        $long = AccountStore::save('a', ['rotation_interval_days' => 45], $state['revision']);
        AccountManager::due();
        $this->assertResetCount(0);
        $state = AccountStore::read('a');
        $this->assertSame($start, $state['rotation_policy_started_at']);
        $this->assertSame($lastRotation, $state['rotation_at']);
        $this->assertSame($lastRotation, $state['expiry_cursor']);

        AccountStore::save('a', ['rotation_interval_days' => 40], $long['revision']);
        $this->assertResetCount(0);
        AccountManager::due();
        AccountManager::due();
        $this->assertResetCount(1);
        $this->assertSame('complete', AccountStore::summary('a')['rotation_phase']);
    }

    public function testCheckAdoptsChangedUrlAndRecordsExpiry(): void
    {
        $this->account('airport');
        $newUrl = 'https://upstream.example/changed';
        $info = $this->subscriptionData($newUrl);
        $info['data']['expired_at'] = time() + 86400;
        Http::fake(fn () => Http::response($info));

        $summary = AccountManager::run('a', 'check');
        $this->assertNull($summary['error']);
        $this->assertSame('direct', $summary['access_via']);
        $this->assertSame($newUrl, Settings::load()['sources'][0]['url']);
        $this->assertSame(['mihomo'], $summary['refresh_pending']);
        $this->assertSame($info['data']['expired_at'], $summary['info']['expired_at']);
        $this->assertEmpty(PrivateStore::read('upstream-outbox'));
        $this->assertResetCount(0);
    }

    public function testAccountCheckRecordsWhenItUsedTheHelper(): void
    {
        $this->account();
        $data = $this->subscriptionData($this->settings['sources'][0]['url']);
        $solved = false;
        Http::fake(function ($request) use (&$solved, $data) {
            if ($request->url() === 'http://flaresolverr:8191/v1') {
                $solved = true;
                return Http::response(['status' => 'ok', 'solution' => [
                    'url' => $request->data()['url'] ?? '', 'status' => 200, 'response' => '',
                    'headers' => ['content-type' => 'text/html'], 'userAgent' => 'SyntheticBrowser',
                    'cookies' => [['name' => 'cf_clearance', 'value' => 'synthetic-clearance', 'domain' => 'panel.example', 'path' => '/']],
                ]]);
            }
            return $solved
                ? Http::response($data, 200, ['Content-Type' => 'application/json'])
                : Http::response('<html>/cdn-cgi/challenge-platform</html>', 403, ['Content-Type' => 'text/html', 'cf-mitigated' => 'challenge']);
        });
        $summary = AccountManager::run('a', 'check');
        $this->assertNull($summary['error']);
        $this->assertSame('cf_helper', $summary['access_via']);
        $this->assertGreaterThanOrEqual(time() - 5, $summary['access_at']);
        Http::assertSent(fn ($request) => $request->url() === 'http://flaresolverr:8191/v1');
    }

    public function testEditingKeepsRotationClockAndReenablingSkipsOldExpiries(): void
    {
        $now = time();
        $start = $now - 31 * 86400;
        $this->scheduleAccount($start);
        $current = AccountStore::summary('a');
        $edited = AccountStore::save('a', ['check_interval' => 3600], $current['revision']);
        $this->assertSame($start, AccountStore::read('a')['rotation_policy_started_at']);
        $disabled = AccountStore::save('a', ['enabled' => false], $edited['revision']);
        User::where('id', 1)->update(['expired_at' => $now - 600]);
        AccountManager::due();
        Http::assertNothingSent();

        AccountStore::save('a', ['enabled' => true], $disabled['revision']);
        AccountManager::due();
        $state = AccountStore::read('a');
        $this->assertGreaterThanOrEqual($now, $state['rotation_policy_started_at']);
        $this->assertGreaterThanOrEqual($now, $state['checked_at']);
        $this->assertResetCount(0);
    }

    public function testFlushDeliversOperationalNotice(): void
    {
        $token = '12345:'.str_repeat('x', 24);
        Notifier::save(['enabled' => true, 'bot_token' => $token, 'chat_id' => '1']);
        Notifier::enqueue('a', 'failure:test', '账户检查失败');
        Http::fake(fn () => Http::response(['ok' => true]));
        Notifier::flush();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => ($request['text'] ?? '') === '账户检查失败');
    }

    private function subscriptionData(string $url, string $uuid = 'old-credential'): array
    {
        return ['data' => ['subscribe_url' => $url, 'uuid' => $uuid, 'expired_at' => null, 'transfer_enable' => 1000, 'u' => 1, 'd' => 2]];
    }

    public function testChallengePausesAccountWithoutRetryingOrSendingReset(): void
    {
        $this->saveSettings(array_replace($this->settings, ['cf_helper_enabled' => false]));
        $this->account();
        Http::fake(fn () => Http::response('<html>challenge-platform</html>', 403, ['Content-Type' => 'text/html', 'cf-mitigated' => 'challenge']));
        $result = AccountManager::run('a', 'check');
        $this->assertSame('CF_HELPER_DISABLED', $result['error']);
        $this->assertTrue($result['paused']);
        AccountManager::run('a', 'check', true);
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'resetSecurity'));
    }

    public function testLostResetResponseOnlyQueriesOnResumeAndInvalidatesOldCache(): void
    {
        $this->account();
        $source = $this->settings['sources'][0];
        $this->cache('a', 'mihomo', [self::node('old cached node')]);
        $new = false;
        $resets = 0;
        Http::fake(function ($request) use (&$new, &$resets, $source) {
            if (str_contains($request->url(), '/resetSecurity')) {
                $resets++;
                throw new Illuminate\Http\Client\ConnectionException('synthetic lost response');
            }
            return Http::response($this->subscriptionData($new ? 'https://upstream.example/new' : $source['url'], $new ? 'new-credential' : 'old-credential'));
        });
        $first = AccountManager::run('a', 'rotate');
        $this->assertTrue($first['suspended']);
        $this->assertSame('reset_requested', $first['rotation_phase']);
        $this->assertStringNotContainsString('old cached node', $this->subscribe('user-a-token')->getContent());
        $second = AccountManager::run('a', 'resume');
        $this->assertSame('UPSTREAM_RESET_UNCONFIRMED', $second['error']);
        $this->assertSame(1, $resets);
        $new = true;
        $third = AccountManager::run('a', 'resume');
        $this->assertFalse($third['suspended']);
        $this->assertSame('complete', $third['rotation_phase']);
        $this->assertSame(1, $resets);
        $this->assertSame('https://upstream.example/new', Settings::load()['sources'][0]['url']);
        $this->assertSame($source['targets'], $third['refresh_pending']);
        $cache = new NodeCache($this->settings, new Diagnostics($this->settings));
        $this->assertSame([], $cache->read($source, 'mihomo'));
    }
}
