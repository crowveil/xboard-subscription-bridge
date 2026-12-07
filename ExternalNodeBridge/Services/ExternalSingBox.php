<?php

namespace Plugin\ExternalNodeBridge\Services;

use App\Protocols\SingBox;

/**
 * XBoard d826a3b passes the subscriber's UUID to these outbound builders.
 * Each marked node carries the credential supplied by its own upstream.
 */
final class ExternalSingBox extends SingBox
{
    private function credential($nativeCredential, array $server)
    {
        return ($server[ExternalNodeMapper::MARKER] ?? false) === true
            ? $server['password']
            : $nativeCredential;
    }

    protected function buildVless($password, $server)
    {
        return parent::buildVless($this->credential($password, $server), $server);
    }

    protected function buildVmess($uuid, $server)
    {
        return parent::buildVmess($this->credential($uuid, $server), $server);
    }

    protected function buildTrojan($password, $server)
    {
        return parent::buildTrojan($this->credential($password, $server), $server);
    }

    protected function buildHysteria($password, $server): array
    {
        if (($server['protocol_settings']['version'] ?? null) === 2) {
            $password = $this->credential($password, $server);
        }

        return parent::buildHysteria($password, $server);
    }

    protected function buildAnyTLS($password, $server): array
    {
        return parent::buildAnyTLS($this->credential($password, $server), $server);
    }
}
