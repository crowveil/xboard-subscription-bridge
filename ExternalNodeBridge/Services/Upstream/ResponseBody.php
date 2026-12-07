<?php

namespace Plugin\ExternalNodeBridge\Services\Upstream;

use Illuminate\Http\Client\Response;

/** Bound streamed responses independently of Content-Length and always release the stream. */
final class ResponseBody
{
    public static function read(Response $response, float $deadline, int $limit = 1048576): string
    {
        $stream = $response->toPsrResponse()->getBody();
        $text = '';
        try {
            while (!$stream->eof()) {
                if (microtime(true) > $deadline) {
                    throw new Failure('UPSTREAM_NETWORK_ERROR');
                }
                $chunk = $stream->read(32768);
                if ($chunk === '' && !$stream->eof()) {
                    throw new Failure('UPSTREAM_NETWORK_ERROR');
                }
                $text .= $chunk;
                if (strlen($text) > $limit) {
                    throw new Failure('UPSTREAM_RESPONSE_TOO_LARGE', $response->status(), true);
                }
            }
            return $text;
        } finally {
            $stream->close();
        }
    }
}
