<?php

use Illuminate\Support\Facades\Http;
use Plugin\ExternalNodeBridge\Services\Upstream\{Failure, PqjcAdapter, PqjcTotp};

require_once __DIR__.'/PqjcFixture.php';

final class PqjcAdapterTest extends BridgeTestCase
{
    use PqjcFixture;

    public function testRfc6238Sha1VectorsAndThirtySecondBoundary(): void
    {
        $totp = PqjcTotp::parse(strtolower(implode(' - ', str_split(self::TOTP_KEY, 4))));
        $this->assertSame(self::TOTP_KEY, $totp->secret());
        foreach ([29 => '755224', 30 => '287082', 59 => '287082', 60 => '359152',
            1111111109 => '081804', 1111111111 => '050471', 1234567890 => '005924',
            2000000000 => '279037', 20000000000 => '353130'] as $timestamp => $expected) {
            $this->assertSame($expected, $totp->code($timestamp));
        }
        $this->assertSame('ABCDEFGHIJKLMNOPAA', PqjcTotp::parse('abcdefghijklmnopaa======')->secret());
        foreach (['ABCDEFGHIJKLMNOPA', 'ABCDEFGHIJKLMNOPAB', 'ABCDEFGHIJKLMNOPAA=', 'ABCDEFGHIJKLMNOP========',
            'ABCDEFGHIJKLMNOP0', '123456', str_repeat('A', 129), str_repeat(' ', 256).self::TOTP_KEY] as $bad) {
            $this->assertNull(PqjcTotp::parse($bad));
        }
    }

    public function testUnusableSubscriptionIsNotFetchedOrPersisted(): void
    {
        $this->fakePqjc();
        $adapter = new PqjcAdapter();
        foreach ([null, 'http://demo.invalid/sub', 'https://127.0.0.1/sub', 'https://localhost/private'] as $url) {
            $this->pqjcInfo = ['subscribe_url' => $url];
            try {
                $adapter->subscription('synthetic-session');
                $this->fail('The account must supply a public HTTPS subscription');
            } catch (Failure $e) {
                $this->assertSame('UPSTREAM_SUBSCRIPTION_INVALID', $e->reason);
            }
        }
        Http::assertSentCount(5);
    }

    public function testChangedLoginResponseCannotBeUsed(): void
    {
        $this->fakePqjc();
        $this->tamperPqjc = true;
        try {
            (new PqjcAdapter(self::TOTP_KEY))->login('dummy@example.test', 'fixture-password');
            $this->fail('Tampered response was accepted');
        } catch (Failure $e) {
            $this->assertSame('UPSTREAM_LOGIN_INVALID', $e->reason);
        }
        Http::assertSentCount(2);
    }

    public function testPublicConfigFailsClosedBeforeSendingCredentials(): void
    {
        Http::fake([PqjcAdapter::SITE.'/login' => Http::response('<html>maintenance</html>')]);
        try {
            (new PqjcAdapter(self::TOTP_KEY))->login('dummy@example.test', 'fixture-password');
            $this->fail('Missing public parameters');
        } catch (Failure $e) {
            $this->assertSame('UPSTREAM_PQJC_UNAVAILABLE', $e->reason);
        }
        Http::assertSentCount(1);
    }

    public function testNoHelperOrOtpRetryWhenBlocked(): void
    {
        $this->fakePqjc(200, 403);
        $adapter = new PqjcAdapter(self::TOTP_KEY);
        foreach (['UPSTREAM_ACCESS_DENIED', 'UPSTREAM_PQJC_TOTP_REQUIRED'] as $reason) {
            try {
                $adapter->login('dummy@example.test', 'fixture-password');
                $this->fail('Expected failure');
            } catch (Failure $e) {
                $this->assertSame($reason, $e->reason);
            }
        }
        $this->assertFalse($adapter->usedHelper());
        Http::assertSentCount(2);
    }
}
