<?php

use Illuminate\Support\Facades\{Crypt, DB};
use Plugin\ExternalNodeBridge\Services\{BridgeException, PrivateStore};

final class StorageTest extends BridgeTestCase
{
    public function testPrivateStateIsEncryptedInTheDatabase(): void
    {
        $name = 'storage-test';
        $data = ['credential' => 'synthetic-private-state'];
        PrivateStore::write($name, $data);
        $payload = DB::table(PrivateStore::TABLE)->where('name', $name)->value('payload');
        $this->assertIsString($payload);
        $this->assertStringNotContainsString($data['credential'], $payload);
        $this->assertSame($data, json_decode(Crypt::decryptString($payload), true));
        $this->assertSame($data, PrivateStore::read($name));
        $this->assertSame([$name], PrivateStore::names('storage-'));
        PrivateStore::delete($name);
        $this->assertSame([], PrivateStore::read($name));
    }

    public function testExclusiveCacheLockIsReleasedEvenWhenCallbackThrows(): void
    {
        try {
            PrivateStore::locked('storage-test', function () {
                $this->assertNull(PrivateStore::tryLocked('storage-test', fn () => 'duplicate'));
                $this->assertSame('other', PrivateStore::tryLocked('other', fn () => 'other'));
                throw new BridgeException('TEST_CALLBACK_FAILED');
            });
            $this->fail('The exception must propagate to the caller');
        } catch (BridgeException $error) {
            $this->assertSame('TEST_CALLBACK_FAILED', $error->reason);
        }
        $this->assertSame('reacquired', PrivateStore::tryLocked('storage-test', fn () => 'reacquired'));
    }
}
